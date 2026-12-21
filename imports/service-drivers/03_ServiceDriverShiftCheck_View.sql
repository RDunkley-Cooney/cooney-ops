/*
    dbo.vServiceDriverShiftCheck -- one row per invoiced shift, with the work
    TMW and PeopleNet show for that driver, to validate the invoice.
    Run on CnySQL1 in DBA after 01 (needs dbo.OrdersReporting with the stop
    times, and dbo.vGPSPosition: platform-science sql/16). Safe to re-run.

    2026-11-04: GPS comes from dbo.vGPSPosition (Platform Science one-minute
    breadcrumbs where they exist, else the PeopleNet CSV import), not
    dbo.PNetGPSData alone. [GPS Source] says which: PS, PNet or PNet+PS.

    Matching uses dbo.ServiceDriverMap (invoice name -> TMW / PeopleNet IDs).
    A driver with no IDs there shows Check Status 'Not mapped'.

    Orders (OrdersReporting, TMW driver ID):
      Stops In Shift      pickups + deliveries the driver arrived at between
                          the invoiced start and end (first pickup / final
                          delivery of each order: OrdersReporting's legs)
      Stops Outside Shift the driver's stops on the same day outside the
                          invoiced hours
      First / Last Stop   first and last arrival inside the shift
      Tractor             tractor on the first stop in the shift
    Legs (OrderLegs, script 04i in orders-reporting -- run that first):
      Legs / Empty Legs   TMW legs (loaded and empty, every leg of an order,
                          and empty moves with no order) the driver drove
                          that overlap the invoiced shift
      First Leg Start / Last Leg End, Loaded / Empty Miles   for those legs
    GPS (vGPSPosition, driver ID = PeopleNet / ELD username), looked for from 3 hours before the
    invoiced start to 3 hours after the invoiced end:
      GPS First / Last    first and last GPS record in that window
      GPS Hours           GPS Last - GPS First
                          (GPS First / Last are any record with the driver
                          logged in: on the truck, moving or not)
      First / Last Moving first and last record with GPS speed above 0
      Pre-trip Min        GPS First -> First Moving (on the truck before it
                          rolled: pre-trip inspection, warm-up, hooking up)
      Post-trip Min       Last Moving -> GPS Last (logged in after the last
                          movement: post-trip, paperwork, parked)
      Driving Span Hours  First Moving -> Last Moving (includes stops)
      Start To Moving Min invoiced start -> first movement
      Stopped To End Min  last movement -> invoiced end
      Ignition On Records records with the ignition on
      PeopleNet records are 5-30 minutes apart (each time +/- that); Platform
      Science breadcrumbs are one a minute (parked trucks thinned to one every
      15 min), so PS times are to the minute.
      Start Gap Min       invoiced start -> first GPS (positive = no GPS yet
                          when the shift was billed to start)
      End Gap Min         last GPS -> invoiced end (positive = billed after
                          the last GPS record)
      Hours Over GPS      invoiced hours - GPS Hours (positive = billed more)
    Check Status, first that applies:
      Not mapped          no TMW or PeopleNet ID in ServiceDriverMap
      No orders or GPS    no stops, legs or GPS for the shift
      No GPS              no GPS (or no PeopleNet ID) but stops found
      Review              start or end gap over 60 minutes EITHER way:
                          billed outside the GPS (possible over-billing), or
                          on GPS well outside the billed hours (unbilled
                          time, staying logged in parked, or the wrong
                          driver / ID). [Review Reason] says which.
      No orders           GPS fits but no stops and no legs in the shift
      OK
*/

USE [DBA];
GO

-- GPS lookups by driver and time. Can take a few minutes on a large table;
-- skipped if it already exists.
IF NOT EXISTS (SELECT 1 FROM sys.indexes
               WHERE object_id = OBJECT_ID('dbo.PNetGPSData') AND name = 'IX_PNetGPSData_Driver_Time')
    CREATE INDEX IX_PNetGPSData_Driver_Time ON dbo.PNetGPSData (DriverIDAlpha, GPSDateTime)
        INCLUDE (VehicleNumber, GPSSpeed);
GO

IF OBJECT_ID('dbo.vServiceDriverShiftCheck', 'V') IS NOT NULL DROP VIEW dbo.vServiceDriverShiftCheck;
GO

CREATE VIEW dbo.vServiceDriverShiftCheck
AS
SELECT
    S.ShiftID,
    S.Vendor,
    S.InvoiceNumber,
    S.WorkDate                                  AS [Work Date],
    S.DriverName                                AS [Driver],
    M.FullName                                  AS [Full Name],
    M.TMWDriverID                               AS [TMW Driver ID],
    M.PNetDriverID                              AS [PNet Driver ID],
    S.ShiftStart                                AS [Shift Start],
    S.ShiftEnd                                  AS [Shift End],
    S.Overnight,
    S.Hours,
    ISNULL(O.InShift, 0)                        AS [Stops In Shift],
    ISNULL(O.OutShift, 0)                       AS [Stops Outside Shift],
    ISNULL(O.Pickups, 0)                        AS [Pickups],
    ISNULL(O.Deliveries, 0)                     AS [Deliveries],
    O.FirstStop                                 AS [First Stop],
    O.LastStop                                  AS [Last Stop],
    T.Tractor,
    ISNULL(LG.Legs, 0)                          AS [Legs],
    ISNULL(LG.EmptyLegs, 0)                     AS [Empty Legs],
    LG.FirstLegStart                            AS [First Leg Start],
    LG.LastLegEnd                               AS [Last Leg End],
    ISNULL(LG.LoadedMiles, 0)                   AS [Loaded Miles],
    ISNULL(LG.EmptyMiles, 0)                    AS [Empty Miles],
    G.GPSFirst                                  AS [GPS First],
    G.GPSLast                                   AS [GPS Last],
    ISNULL(G.Records, 0)                        AS [GPS Records],
    G.Vehicles                                  AS [GPS Vehicles],
    G.Sources                                   AS [GPS Source],
    CAST(DATEDIFF(minute, G.GPSFirst, G.GPSLast) / 60.0 AS decimal(6, 2))                 AS [GPS Hours],
    G.FirstMoving                               AS [First Moving],
    G.LastMoving                                AS [Last Moving],
    DATEDIFF(minute, G.GPSFirst, G.FirstMoving) AS [Pre-trip Min],
    DATEDIFF(minute, G.LastMoving, G.GPSLast)   AS [Post-trip Min],
    CAST(DATEDIFF(minute, G.FirstMoving, G.LastMoving) / 60.0 AS decimal(6, 2))           AS [Driving Span Hours],
    DATEDIFF(minute, S.ShiftStart, G.FirstMoving) AS [Start To Moving Min],
    DATEDIFF(minute, G.LastMoving, S.ShiftEnd)  AS [Stopped To End Min],
    ISNULL(G.IgnitionOn, 0)                     AS [Ignition On Records],
    DATEDIFF(minute, S.ShiftStart, G.GPSFirst)  AS [Start Gap Min],
    DATEDIFF(minute, G.GPSLast, S.ShiftEnd)     AS [End Gap Min],
    CAST(S.Hours - DATEDIFF(minute, G.GPSFirst, G.GPSLast) / 60.0 AS decimal(6, 2))       AS [Hours Over GPS],
    CASE
        WHEN M.TMWDriverID IS NULL AND M.PNetDriverID IS NULL                       THEN 'Not mapped'
        WHEN ISNULL(O.InShift, 0) + ISNULL(LG.Legs, 0) = 0 AND ISNULL(G.Records, 0) = 0 THEN 'No orders or GPS'
        WHEN ISNULL(G.Records, 0) = 0                                               THEN 'No GPS'
        WHEN ABS(DATEDIFF(minute, S.ShiftStart, G.GPSFirst)) > 60
          OR ABS(DATEDIFF(minute, G.GPSLast, S.ShiftEnd)) > 60                      THEN 'Review'
        WHEN ISNULL(O.InShift, 0) + ISNULL(LG.Legs, 0) = 0                         THEN 'No orders'
        ELSE 'OK'
    END                                         AS [Check Status],
    -- why a shift is 'Review' (either direction, over 60 minutes)
    NULLIF(STUFF(
          CASE WHEN DATEDIFF(minute, S.ShiftStart, G.GPSFirst) >  60 THEN '; billed start before first GPS' ELSE '' END
        + CASE WHEN DATEDIFF(minute, G.GPSLast, S.ShiftEnd)    >  60 THEN '; billed end after last GPS' ELSE '' END
        + CASE WHEN DATEDIFF(minute, S.ShiftStart, G.GPSFirst) < -60 THEN '; on GPS before billed start' ELSE '' END
        + CASE WHEN DATEDIFF(minute, G.GPSLast, S.ShiftEnd)    < -60 THEN '; on GPS after billed end' ELSE '' END,
        1, 2, ''), '')                          AS [Review Reason]
FROM dbo.ServiceDriverShift AS S
LEFT JOIN dbo.ServiceDriverMap AS M
    ON M.Vendor = S.Vendor AND M.DriverName = S.DriverName
OUTER APPLY (
    -- the driver's first-pickup / final-delivery stops that day. The in-shift
    -- flag is worked out per stop in Y first: SQL Server does not allow the
    -- outer shift columns inside SUM / MIN / MAX next to inner columns (Msg 8124).
    SELECT
        SUM(Y.InShift)                                          AS InShift,
        SUM(1 - Y.InShift)                                      AS OutShift,
        SUM(CASE WHEN Y.StopType = 'PUP' THEN Y.InShift ELSE 0 END) AS Pickups,
        SUM(CASE WHEN Y.StopType = 'DRP' THEN Y.InShift ELSE 0 END) AS Deliveries,
        MIN(Y.InShiftArr)                                       AS FirstStop,
        MAX(Y.InShiftArr)                                       AS LastStop
    FROM (
        SELECT X.StopType,
               CASE WHEN X.Arr >= S.ShiftStart AND X.Arr <= S.ShiftEnd THEN 1 ELSE 0 END    AS InShift,
               CASE WHEN X.Arr >= S.ShiftStart AND X.Arr <= S.ShiftEnd THEN X.Arr END       AS InShiftArr
        FROM dbo.OrdersReporting AS R
        CROSS APPLY (VALUES ('PUP', R.[Pickup DriverID],   R.[Pickup Arrival]),
                            ('DRP', R.[Delivery DriverID], R.[Delivery Arrival])) AS X (StopType, DriverID, Arr)
        WHERE M.TMWDriverID IS NOT NULL
          AND R.[Order Status] = 'CMP'          -- completed orders only (OrdersReporting has all orders since 2026-10-30)
          AND X.DriverID = M.TMWDriverID
          AND X.Arr >= CAST(S.WorkDate AS datetime)
          AND X.Arr <  CASE WHEN S.ShiftEnd > DATEADD(day, 1, CAST(S.WorkDate AS datetime))
                            THEN S.ShiftEnd ELSE DATEADD(day, 1, CAST(S.WorkDate AS datetime)) END
    ) AS Y
) AS O
OUTER APPLY (
    -- tractor on the first stop in the shift
    SELECT TOP 1 X.Tractor
    FROM dbo.OrdersReporting AS R
    CROSS APPLY (VALUES (R.[Pickup DriverID],   R.[Pickup Arrival],   R.[Pickup Tractor]),
                        (R.[Delivery DriverID], R.[Delivery Arrival], R.[Delivery Tractor])) AS X (DriverID, Arr, Tractor)
    WHERE M.TMWDriverID IS NOT NULL
      AND R.[Order Status] = 'CMP'
      AND X.DriverID = M.TMWDriverID
      AND X.Arr >= S.ShiftStart AND X.Arr <= S.ShiftEnd
    ORDER BY X.Arr
) AS T
OUTER APPLY (
    SELECT MIN(P.GPSDateTime)              AS GPSFirst,
           MAX(P.GPSDateTime)              AS GPSLast,
           MIN(CASE WHEN P.GPSSpeed > 0 THEN P.GPSDateTime END)        AS FirstMoving,
           MAX(CASE WHEN P.GPSSpeed > 0 THEN P.GPSDateTime END)        AS LastMoving,
           SUM(CASE WHEN P.Ignition = 'On' THEN 1 ELSE 0 END)          AS IgnitionOn,
           COUNT(*)                        AS Records,
           COUNT(DISTINCT P.VehicleNumber) AS Vehicles,
           CASE WHEN MIN(P.Source) = MAX(P.Source) THEN MIN(P.Source)
                WHEN MIN(P.Source) IS NOT NULL THEN 'PNet+PS' END AS Sources
    FROM dbo.vGPSPosition AS P
    WHERE M.PNetDriverID IS NOT NULL
      AND P.DriverIDAlpha = M.PNetDriverID
      AND P.GPSDateTime >= DATEADD(hour, -3, S.ShiftStart)
      AND P.GPSDateTime <  DATEADD(hour,  3, S.ShiftEnd)
) AS G
OUTER APPLY (
    -- TMW legs (loaded and empty) the driver drove that overlap the shift
    SELECT COUNT(*)                                                 AS Legs,
           SUM(CASE WHEN L.[Leg Type] = 'Empty' THEN 1 ELSE 0 END)  AS EmptyLegs,
           MIN(L.[Leg Start])                                       AS FirstLegStart,
           MAX(L.[Leg End])                                         AS LastLegEnd,
           SUM(L.[Loaded Miles])                                    AS LoadedMiles,
           SUM(L.[Empty Miles])                                     AS EmptyMiles
    FROM dbo.OrderLegs AS L
    WHERE M.TMWDriverID IS NOT NULL
      AND L.[Driver ID] = M.TMWDriverID
      AND L.[Status] IN ('STD', 'CMP')      -- driven legs only (OrderLegs has planned legs since 2026-10-30)
      AND L.[Leg Start] < S.ShiftEnd
      AND ISNULL(L.[Leg End], L.[Leg Start]) > S.ShiftStart
) AS LG;
GO

GRANT SELECT ON dbo.vServiceDriverShiftCheck TO [reporting_svc];
GO
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.vServiceDriverShiftCheck TO [report_ro];');
GO

/*  One invoice:
    SELECT * FROM dbo.vServiceDriverShiftCheck WHERE InvoiceNumber = 'AR110' ORDER BY [Work Date], [Driver];

    Per invoice and driver:
    SELECT InvoiceNumber, [Driver], COUNT(*) AS Shifts, SUM(Hours) AS [Hours Billed],
           SUM([GPS Hours]) AS [GPS Hours], SUM([Stops In Shift]) AS Stops,
           SUM(CASE WHEN [Check Status] <> 'OK' THEN 1 ELSE 0 END) AS [Shifts To Review]
    FROM dbo.vServiceDriverShiftCheck
    GROUP BY InvoiceNumber, [Driver] ORDER BY InvoiceNumber, [Driver];
*/
