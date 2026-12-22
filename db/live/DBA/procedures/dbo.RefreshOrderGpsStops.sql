CREATE PROCEDURE dbo.RefreshOrderGpsStops
    @From date = NULL, @To date = NULL, @ForceFull bit = 0, @StopSec int = 60, @ConsigneeID varchar(30) = NULL, @RadiusM int = 250   -- @RadiusM: default metres around the customer's position for a position match (per customer: GpsLocationXref.MatchRadiusM); @ConsigneeID: rebuild just that customer (used by the cross-reference Save button)
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    IF @To IS NULL SET @To = CAST(GETDATE() AS date);
    IF @From IS NULL SET @From = DATEADD(day, -60, @To);

    DECLARE @a date = @From, @b date;
    WHILE @a <= @To
    BEGIN
        SET @b = DATEADD(day, 6, @a); IF @b > @To SET @b = @To;

        IF @ForceFull = 1
            DELETE FROM dbo.OrderGpsStops WHERE DelDate >= @a AND DelDate <= @b AND (@ConsigneeID IS NULL OR ConsigneeID = @ConsigneeID);

        IF OBJECT_ID('tempdb..#D') IS NOT NULL DROP TABLE #D;
        IF OBJECT_ID('tempdb..#P') IS NOT NULL DROP TABLE #P;
        IF OBJECT_ID('tempdb..#B0') IS NOT NULL DROP TABLE #B0;
        IF OBJECT_ID('tempdb..#B') IS NOT NULL DROP TABLE #B;
        IF OBJECT_ID('tempdb..#I') IS NOT NULL DROP TABLE #I;
        IF OBJECT_ID('tempdb..#S') IS NOT NULL DROP TABLE #S;
        IF OBJECT_ID('tempdb..#M') IS NOT NULL DROP TABLE #M;

        -- 1. deliveries in this chunk not yet processed
        SELECT CAST(LTRIM(RTRIM(o.[Order Number])) AS varchar(30)) AS OrderNo,
               o.[Delivery Date Only] AS DelDate,
               CAST(CASE WHEN RIGHT(LTRIM(RTRIM(o.[Delivery Tractor])), 1) IN ('T','t')
                         THEN LEFT(LTRIM(RTRIM(o.[Delivery Tractor])), LEN(LTRIM(RTRIM(o.[Delivery Tractor]))) - 1)
                         ELSE LTRIM(RTRIM(o.[Delivery Tractor])) END AS varchar(6)) AS Veh,
               CAST(LTRIM(RTRIM(o.[Consignee ID])) AS varchar(30)) AS ConsigneeID,
               CAST(o.[Consignee] AS nvarchar(100)) AS Consignee, CAST(o.[Consignee City] AS nvarchar(100)) AS ConsCity,
               s.[Arrival] AS Arr, s.[Departure] AS Dep, s.[Appt Earliest] AS ApptE, s.[Appt Latest] AS ApptL,
               (SELECT MAX(pu.[Departure]) FROM dbo.OrderStops pu
                 WHERE pu.[Order Number] = o.[Order Number] AND pu.[Stop Type] = 'PUP' AND pu.[Stop Status] = 'DNE' AND pu.[Departure] <= s.[Arrival]) AS PickDep,
               CAST(NULL AS varchar(100)) AS Geo, CAST(NULL AS datetime) AS PullFrom, CAST(NULL AS datetime) AS PullTo,
               CAST(NULLIF(o.[Consignee Lat], 0) AS float) AS CLat, CAST(NULLIF(o.[Consignee Long], 0) AS float) AS CLon, CAST(NULL AS nvarchar(100)) AS Disp, CAST(NULL AS int) AS Rad
        INTO #D
        FROM dbo.OrdersReporting o
        JOIN dbo.OrderStops s ON s.[Order Number] = o.[Order Number] AND s.[Stop Type] = 'DRP' AND s.[Stop Status] = 'DNE' AND s.[Arrival] IS NOT NULL
        WHERE o.[Order Status] = 'CMP' AND o.[Delivery Date Only] >= @a AND o.[Delivery Date Only] < DATEADD(day, 1, @b)
          AND ISNULL(LTRIM(RTRIM(o.[Delivery Tractor])), '') <> ''
          AND (@ConsigneeID IS NULL OR LTRIM(RTRIM(o.[Consignee ID])) = @ConsigneeID)
          AND NOT EXISTS (SELECT 1 FROM dbo.OrderGpsStops g WHERE g.OrderNo = LTRIM(RTRIM(o.[Order Number])) AND g.ArrivalEntered = s.[Arrival]);

        UPDATE d SET Geo = x.GeofenceName FROM #D d JOIN dbo.GpsLocationXref x ON x.ConsigneeID = d.ConsigneeID AND x.GeofenceName <> '';
        -- the customer's position: the override when set, else the position TMW sent with the order; display name and radius from the cross-reference
        UPDATE d SET Disp = NULLIF(x.DisplayName, ''), Rad = x.MatchRadiusM,
                     CLat = CASE WHEN x.OverrideLat IS NOT NULL AND x.OverrideLon IS NOT NULL THEN x.OverrideLat ELSE d.CLat END,
                     CLon = CASE WHEN x.OverrideLat IS NOT NULL AND x.OverrideLon IS NOT NULL THEN x.OverrideLon ELSE d.CLon END
        FROM #D d JOIN dbo.GpsLocationXref x ON x.ConsigneeID = d.ConsigneeID;
        UPDATE #D SET Rad = ISNULL(Rad, @RadiusM);

        IF EXISTS (SELECT 1 FROM #D)
        BEGIN
            -- ping window: from 30 min before pickup departure (at most 48 h back) to 6 h after the delivery
            UPDATE #D SET PullFrom = CASE WHEN PickDep IS NOT NULL AND PickDep > DATEADD(hour, -48, Arr) THEN DATEADD(minute, -30, PickDep) ELSE DATEADD(hour, -6, Arr) END,
                          PullTo = DATEADD(hour, 6, ISNULL(Dep, Arr));

            -- 2. pings around the deliveries: one index seek per delivery (VehicleNumber + GPSDateTime); both 2400 and 2400T.
            --    DISTINCT drops pings pulled twice when two deliveries on the same truck have overlapping windows.
            SELECT DISTINCT g.id, CAST(CASE WHEN RIGHT(g.VehicleNumber,1) IN ('T','t') THEN LEFT(g.VehicleNumber, LEN(g.VehicleNumber)-1) ELSE g.VehicleNumber END AS varchar(6)) AS Veh,
                   g.GPSDateTime, g.GPSSpeed, g.Ignition, CAST(g.Location AS nvarchar(100)) AS Location, g.Latitude, g.Longitude, COALESCE(g.GPSOdometer, g.ECMOdometer) AS Odo
            INTO #P
            FROM #D d
            CROSS APPLY (SELECT * FROM dbo.vGPSPosition g
                         WHERE g.VehicleNumber IN (d.Veh, CAST(d.Veh + 'T' AS varchar(6)))
                           AND g.GPSDateTime >= d.PullFrom AND g.GPSDateTime <= d.PullTo) g;
            CREATE CLUSTERED INDEX IX_P ON #P (Veh, GPSDateTime, id);

            -- 3. moving / stopped islands, then qualifying stops (GPS report rules)
            SELECT id, Veh, GPSDateTime, GPSSpeed, Ignition, Location, Latitude, Longitude, Odo,
                   ROW_NUMBER() OVER (PARTITION BY Veh ORDER BY GPSDateTime, id) AS rn
            INTO #B0 FROM #P;
            CREATE CLUSTERED INDEX IX_B0 ON #B0 (Veh, rn);
            -- a silent gap (3+ min with no pings) with no movement (same odometer, or same position when there is none) means the truck sat still, whatever the last ping's speed said.
            -- Platform Science stores a stationary breadcrumb run as its first and last point, which shows up here as exactly such a gap.
            SELECT a.id, a.Veh, a.GPSDateTime, a.Location, a.Latitude, a.Longitude,
                   CASE WHEN LOWER(LTRIM(RTRIM(a.Ignition))) IN ('on','y','yes','1') AND a.GPSSpeed > 0
                             AND NOT (n.rn IS NOT NULL AND DATEDIFF(second, a.GPSDateTime, n.GPSDateTime) >= CASE WHEN @StopSec > 180 THEN @StopSec ELSE 180 END
                                      AND (CASE WHEN a.Odo IS NOT NULL AND n.Odo IS NOT NULL THEN CASE WHEN a.Odo = n.Odo THEN 1 ELSE 0 END
                                                ELSE CASE WHEN ABS(a.Latitude - n.Latitude) < 0.0005 AND ABS(a.Longitude - n.Longitude) < 0.0005 THEN 1 ELSE 0 END END) = 1)
                        THEN 1 ELSE 0 END AS IsMoving,
                   CASE WHEN LOWER(LTRIM(RTRIM(a.Ignition))) IN ('on','y','yes','1') THEN 0 ELSE 1 END AS IsIgnOff,
                   a.rn
            INTO #B FROM #B0 a LEFT JOIN #B0 n ON n.Veh = a.Veh AND n.rn = a.rn + 1;
            CREATE CLUSTERED INDEX IX_B ON #B (Veh, rn);

            ;WITH grp AS (
                SELECT *, rn - ROW_NUMBER() OVER (PARTITION BY Veh, IsMoving ORDER BY GPSDateTime, id) AS gk FROM #B
            )
            SELECT Veh, IsMoving, MIN(GPSDateTime) AS IStart, MAX(GPSDateTime) AS IEnd, MAX(IsIgnOff) AS HasIgnOff, MIN(rn) AS FirstRn,
                   ROW_NUMBER() OVER (PARTITION BY Veh ORDER BY MIN(GPSDateTime)) AS Seq
            INTO #I FROM grp GROUP BY Veh, IsMoving, gk;
            CREATE CLUSTERED INDEX IX_I ON #I (Veh, Seq);

            SELECT w.Veh, w.IStart AS StopStart, ISNULL(nx.IStart, w.IEnd) AS StopEnd, b.Location, b.Latitude, b.Longitude
            INTO #S
            FROM #I w
            LEFT JOIN #I nx ON nx.Veh = w.Veh AND nx.Seq = w.Seq + 1
            JOIN #B b ON b.Veh = w.Veh AND b.rn = w.FirstRn
            WHERE w.IsMoving = 0 AND (w.HasIgnOff = 1 OR DATEDIFF(second, w.IStart, ISNULL(nx.IStart, w.IEnd)) >= @StopSec);
            CREATE CLUSTERED INDEX IX_S ON #S (Veh, StopStart);

            -- 4. match each delivery: geofence pings first, else the best overlapping GPS stop
            SELECT d.OrderNo, d.Arr,
                   CASE WHEN gf.GArr IS NOT NULL THEN 'geofence' WHEN pz.PArr IS NOT NULL THEN 'position' WHEN st.StopStart IS NOT NULL THEN 'stop' ELSE 'none' END AS MatchType,
                   CASE WHEN gf.GArr IS NOT NULL THEN d.Geo WHEN pz.PArr IS NOT NULL THEN pz.PLoc ELSE st.Location END AS Place,
                   CASE WHEN gf.GArr IS NOT NULL THEN gf.GArr WHEN pz.PArr IS NOT NULL THEN ISNULL(pz.PStopArr, pz.PArr) ELSE st.StopStart END AS GpsArrive,
                   CASE WHEN gf.GArr IS NULL AND pz.PArr IS NOT NULL THEN pz.PArr END AS NearArrive,
                   CASE WHEN gf.GArr IS NOT NULL THEN gf.GDep WHEN pz.PArr IS NOT NULL THEN pz.PDep ELSE st.StopEnd END AS GpsDepart,
                   CASE WHEN gf.GArr IS NOT NULL THEN gf.GLat WHEN pz.PArr IS NOT NULL THEN pz.PLat ELSE st.Latitude END AS GpsLat,
                   CASE WHEN gf.GArr IS NOT NULL THEN gf.GLon WHEN pz.PArr IS NOT NULL THEN pz.PLon ELSE st.Longitude END AS GpsLon
            INTO #M
            FROM #D d
            OUTER APPLY (SELECT MIN(p.GPSDateTime) AS GArr, MAX(p.GPSDateTime) AS GDep, AVG(p.Latitude) AS GLat, AVG(p.Longitude) AS GLon FROM #P p
                          WHERE d.Geo IS NOT NULL AND p.Veh = d.Veh AND p.Location = d.Geo
                            AND p.GPSDateTime >= DATEADD(hour, -4, d.Arr) AND p.GPSDateTime <= DATEADD(hour, 2, ISNULL(d.Dep, d.Arr))) gf
            -- no geofence name, or it matched nothing: pings within the radius of the customer's position (override, else TMW)
            -- PArr = first ping inside the radius ("near site"); PStopArr = first STOPPED ping inside the radius (the real arrival: a truck passing the gate is not arrived)
            OUTER APPLY (SELECT MIN(p.GPSDateTime) AS PArr, MIN(CASE WHEN p.IsMoving = 0 THEN p.GPSDateTime END) AS PStopArr, MAX(p.GPSDateTime) AS PDep, AVG(p.Latitude) AS PLat, AVG(p.Longitude) AS PLon, MIN(p.Location) AS PLoc FROM #B p
                          WHERE gf.GArr IS NULL AND d.CLat IS NOT NULL AND d.CLon IS NOT NULL AND p.Veh = d.Veh AND p.Latitude IS NOT NULL AND p.Longitude IS NOT NULL
                            AND p.GPSDateTime >= DATEADD(hour, -4, d.Arr) AND p.GPSDateTime <= DATEADD(hour, 2, ISNULL(d.Dep, d.Arr))
                            AND POWER((p.Latitude - d.CLat) * 111320.0, 2) + POWER((p.Longitude - d.CLon) * 111320.0 * COS(RADIANS(d.CLat)), 2) <= POWER(CAST(d.Rad AS float), 2)) pz
            OUTER APPLY (SELECT TOP 1 s.* FROM #S s
                          WHERE s.Veh = d.Veh AND s.StopStart <= DATEADD(minute, 30, ISNULL(d.Dep, d.Arr)) AND s.StopEnd >= DATEADD(minute, -30, d.Arr)
                          ORDER BY DATEDIFF(second, CASE WHEN s.StopEnd < ISNULL(d.Dep, d.Arr) THEN s.StopEnd ELSE ISNULL(d.Dep, d.Arr) END,
                                                    CASE WHEN s.StopStart > d.Arr THEN s.StopStart ELSE d.Arr END),
                                   DATEDIFF(second, s.StopStart, s.StopEnd) DESC) st;

            INSERT INTO dbo.OrderGpsStops
              (OrderNo, ArrivalEntered, DepartureEntered, DelDate, Veh, ConsigneeID, Consignee, ConsCity, MatchType, GeofenceName, GpsArrive, GpsDepart,
               GpsOnSiteMin, YardBeforeMin, YardAfterMin, WaitBeforeWinMin, PreStopPlace, PreStopMin, PickupDeparture, TransitMin, DrivingMin,
               EnRouteStopMin, EnRouteStopCount, LateMin, LateCause, GpsLat, GpsLon, GeofenceDisplay, RadiusM, GpsNearArrive)
            SELECT q.OrderNo, q.Arr, q.Dep, q.DelDate, q.Veh, q.ConsigneeID, q.Consignee, q.ConsCity, q.MatchType, q.Place, q.GpsArrive, q.GpsDepart,
                   q.OnSite, q.YardBefore, q.YardAfter, q.WaitBefore, q.PreStopPlace, q.PreStopMin, q.PickDep, q.Transit, q.Driving, q.EnStopMin, q.EnStopCnt, q.LateMin,
                   CASE WHEN q.LateMin IS NULL OR q.LateMin <= 0 THEN NULL
                        WHEN q.MatchType = 'none' OR q.PickDep IS NULL THEN 'No GPS / pickup data'
                        WHEN q.GpsArrive <= q.ApptL THEN 'GPS on time (entered late)'
                        WHEN DATEADD(minute, q.Driving, q.PickDep) > q.ApptL THEN 'Left pickup too late'
                        WHEN DATEADD(minute, q.Driving + ISNULL(q.EnStopMin, 0), q.PickDep) > q.ApptL THEN 'Stops en route'
                        ELSE 'Other / unexplained' END,
                   q.GpsLat, q.GpsLon, CASE WHEN q.MatchType <> 'none' THEN q.Disp END, q.Rad, q.NearArrive
            FROM (
                SELECT d.OrderNo, d.Arr, d.Dep, d.DelDate, d.Veh, d.ConsigneeID, d.Consignee, d.ConsCity, d.ApptE, d.ApptL, d.PickDep, d.Disp, d.Rad,
                       m.MatchType, m.Place, m.GpsArrive, m.GpsDepart, m.GpsLat, m.GpsLon, m.NearArrive,
                       CASE WHEN m.GpsArrive IS NOT NULL THEN DATEDIFF(minute, m.GpsArrive, m.GpsDepart) END AS OnSite,
                       CASE WHEN m.GpsArrive IS NOT NULL AND m.GpsArrive < d.Arr THEN DATEDIFF(minute, m.GpsArrive, d.Arr) END AS YardBefore,
                       CASE WHEN m.GpsArrive IS NOT NULL AND d.Dep IS NOT NULL AND m.GpsDepart > d.Dep THEN DATEDIFF(minute, d.Dep, m.GpsDepart) END AS YardAfter,
                       CASE WHEN d.ApptE IS NOT NULL AND DATEDIFF(minute, CASE WHEN m.GpsArrive IS NOT NULL AND m.GpsArrive < d.Arr THEN m.GpsArrive ELSE d.Arr END, d.ApptE) > 0
                            THEN DATEDIFF(minute, CASE WHEN m.GpsArrive IS NOT NULL AND m.GpsArrive < d.Arr THEN m.GpsArrive ELSE d.Arr END, d.ApptE) END AS WaitBefore,
                       ps.Location AS PreStopPlace, ps.Mins AS PreStopMin,
                       CASE WHEN d.PickDep IS NOT NULL AND m.GpsArrive IS NOT NULL THEN DATEDIFF(minute, d.PickDep, m.GpsArrive) END AS Transit,
                       dr.Mins AS Driving, es.Mins AS EnStopMin, es.Cnt AS EnStopCnt,
                       CASE WHEN d.ApptL IS NOT NULL THEN DATEDIFF(minute, d.ApptL, d.Arr) END AS LateMin
                FROM #D d
                JOIN #M m ON m.OrderNo = d.OrderNo AND m.Arr = d.Arr
                OUTER APPLY (SELECT TOP 1 s.Location, DATEDIFF(minute, s.StopStart, s.StopEnd) AS Mins FROM #S s
                              WHERE m.GpsArrive IS NOT NULL AND s.Veh = d.Veh AND s.StopEnd <= m.GpsArrive AND s.StopEnd >= DATEADD(hour, -3, m.GpsArrive)
                                AND ISNULL(s.Location, '') <> ISNULL(m.Place, '') AND DATEDIFF(minute, s.StopStart, s.StopEnd) >= 15
                              ORDER BY DATEDIFF(second, s.StopStart, s.StopEnd) DESC) ps
                OUTER APPLY (SELECT CAST(SUM(x.Secs) / 60.0 AS int) AS Mins
                               FROM (SELECT DATEDIFF(second, CASE WHEN i.IStart < d.PickDep THEN d.PickDep ELSE i.IStart END,
                                                             CASE WHEN i.IEnd > m.GpsArrive THEN m.GpsArrive ELSE i.IEnd END) AS Secs
                                       FROM #I i WHERE d.PickDep IS NOT NULL AND m.GpsArrive IS NOT NULL AND i.Veh = d.Veh AND i.IsMoving = 1
                                        AND i.IEnd > d.PickDep AND i.IStart < m.GpsArrive) x) dr
                OUTER APPLY (SELECT CAST(SUM(x.Secs) / 60.0 AS int) AS Mins, COUNT(x.Secs) AS Cnt
                               FROM (SELECT DATEDIFF(second, CASE WHEN s.StopStart < d.PickDep THEN d.PickDep ELSE s.StopStart END,
                                                             CASE WHEN s.StopEnd > m.GpsArrive THEN m.GpsArrive ELSE s.StopEnd END) AS Secs
                                       FROM #S s WHERE d.PickDep IS NOT NULL AND m.GpsArrive IS NOT NULL AND s.Veh = d.Veh
                                        AND s.StopStart > d.PickDep AND s.StopStart < m.GpsArrive AND s.StopEnd > d.PickDep
                                        AND ISNULL(s.Location, '') <> ISNULL(m.Place, '')) x) es
            ) q;
        END

        SET @a = DATEADD(day, 1, @b);
    END
END
GO
