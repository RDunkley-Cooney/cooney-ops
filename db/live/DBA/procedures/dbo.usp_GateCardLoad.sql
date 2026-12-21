CREATE PROCEDURE dbo.usp_GateCardLoad
    @Location       varchar(25) = 'BRANTFORD',
    @RematchAll     bit = 0,              -- 1 = redo truck / trailer for every swipe (after map changes)
    @YardLat        decimal(10, 7) = NULL,
    @YardLon        decimal(10, 7) = NULL,
    @YardRadiusM    int = 250,
    @DriverWindowMin int = 30,
    @YardWindowMin  int = 5
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Now datetime = GETDATE(), @GateRows int = 0, @Mapped int = 0, @Matched int = 0, @Copied int = 0;

    /* ---- 1. granted swipes -> GateData ---------------------------------------------------------------- */
    DECLARE @New TABLE (GateDataID int, In_DateTime datetime, Out_DateTime datetime, IDVerified varchar(20), Comment varchar(100));

    INSERT INTO dbo.GateData (In_DateTime, In_Date, In_Time, Out_DateTime, Out_Date, Out_Time,
                              Company, Truck, Trailer, Operator, Comment, IDVerified, Gate_Location, Date_Log)
    OUTPUT inserted.id, inserted.In_DateTime, inserted.Out_DateTime, inserted.IDVerified, inserted.Comment INTO @New
    SELECT CASE WHEN C.Direction = 'IN'  THEN C.EventDateTime END,
           CASE WHEN C.Direction = 'IN'  THEN CAST(C.EventDateTime AS date) END,
           CASE WHEN C.Direction = 'IN'  THEN CONVERT(varchar(5), C.EventDateTime, 108) END,
           CASE WHEN C.Direction = 'OUT' THEN C.EventDateTime END,
           CASE WHEN C.Direction = 'OUT' THEN CAST(C.EventDateTime AS date) END,
           CASE WHEN C.Direction = 'OUT' THEN CONVERT(varchar(5), C.EventDateTime, 108) END,
           'COONEY', C.Truck, C.Trailer, 'CARD', LEFT(UPPER(C.CardName), 100), UPPER(C.Credential), C.Gate_Location, @Now
    FROM dbo.GateCardEvent AS C
    WHERE C.Gate_Location = @Location AND C.Granted = 1 AND C.GateDataID IS NULL AND C.Direction IS NOT NULL
      AND NOT EXISTS (SELECT 1 FROM dbo.GateData AS G          -- already there (e.g. loaded before this table existed)
                      WHERE G.Gate_Location = C.Gate_Location AND G.Operator = 'CARD'
                        AND G.IDVerified = UPPER(C.Credential)
                        AND ISNULL(G.In_DateTime, G.Out_DateTime) = C.EventDateTime);
    SET @GateRows = @@ROWCOUNT;

    UPDATE C SET C.GateDataID = G.id
    FROM dbo.GateCardEvent AS C
    JOIN dbo.GateData AS G
      ON G.Gate_Location = C.Gate_Location AND G.Operator = 'CARD' AND G.IDVerified = UPPER(C.Credential)
     AND ISNULL(G.In_DateTime, G.Out_DateTime) = C.EventDateTime
    WHERE C.Gate_Location = @Location AND C.Granted = 1 AND C.GateDataID IS NULL;

    /* ---- 2. cardholder -> driver ID --------------------------------------------------------------------- */
    MERGE dbo.GateCardholderMap AS T
    USING (SELECT CardName, MAX(Credential) AS Credential, MIN(EventDateTime) AS FirstSeen, MAX(EventDateTime) AS LastSeen
           FROM dbo.GateCardEvent
           WHERE Granted = 1 AND CardName IS NOT NULL AND CardName LIKE '%,%'
           GROUP BY CardName) AS S
       ON T.CardName = S.CardName
    WHEN MATCHED THEN UPDATE SET Credential = S.Credential, FirstSeen = S.FirstSeen, LastSeen = S.LastSeen
    WHEN NOT MATCHED BY TARGET THEN INSERT (CardName, Credential, FirstSeen, LastSeen) VALUES (S.CardName, S.Credential, S.FirstSeen, S.LastSeen);

    -- known drivers: ELD (Platform Science) names, and TMW legs (ID + "First Last")
    DECLARE @Drv TABLE (DriverID varchar(20), FullName varchar(120), Src varchar(10));
    INSERT INTO @Drv
    SELECT DISTINCT UPPER(LTRIM(RTRIM(A.DriverUsername))),
           UPPER(LTRIM(RTRIM(A.DriverFirstName)) + ' ' + LTRIM(RTRIM(A.DriverLastName))), 'ELD'
    FROM dbo.PSDriverAvailability AS A
    WHERE A.DriverUsername IS NOT NULL;
    INSERT INTO @Drv
    SELECT DISTINCT UPPER(LTRIM(RTRIM(L.[Driver ID]))), UPPER(LTRIM(RTRIM(L.[Driver Name]))), 'TMW'
    FROM dbo.OrderLegs AS L
    WHERE L.[Driver ID] IS NOT NULL AND L.[Driver Name] IS NOT NULL;

    ;WITH N AS (   -- "Last, First Middle" -> LAST / FIRST (first word)
        SELECT M.CardName,
               UPPER(LTRIM(RTRIM(LEFT(M.CardName, CHARINDEX(',', M.CardName) - 1)))) AS LastN,
               UPPER(LTRIM(RTRIM(SUBSTRING(M.CardName, CHARINDEX(',', M.CardName) + 1, 60)))) AS FirstFull
        FROM dbo.GateCardholderMap AS M
        WHERE ISNULL(M.MatchMethod, '') <> 'Manual' AND CHARINDEX(',', M.CardName) > 1
    ), N2 AS (
        SELECT CardName, LastN, FirstFull,
               CASE WHEN CHARINDEX(' ', FirstFull) > 0 THEN LEFT(FirstFull, CHARINDEX(' ', FirstFull) - 1) ELSE FirstFull END AS FirstN
        FROM N
    ), Hit AS (
        SELECT N2.CardName,
               (SELECT CASE WHEN COUNT(DISTINCT D.DriverID) = 1 THEN MAX(D.DriverID) END FROM @Drv AS D
                WHERE D.Src = 'ELD' AND D.FullName IN (N2.FirstFull + ' ' + N2.LastN, N2.FirstN + ' ' + N2.LastN)) AS ByEld,
               (SELECT CASE WHEN COUNT(DISTINCT D.DriverID) = 1 THEN MAX(D.DriverID) END FROM @Drv AS D
                WHERE D.Src = 'TMW' AND D.FullName IN (N2.FirstFull + ' ' + N2.LastN, N2.FirstN + ' ' + N2.LastN)) AS ByTmw,
               (SELECT MAX(D.DriverID) FROM @Drv AS D       -- Cooney rule: 3 letters of the last name + 3 of the first
                WHERE D.DriverID = LEFT(REPLACE(REPLACE(N2.LastN, ' ', ''), '''', ''), 3) + LEFT(N2.FirstN, 3)) AS ByRule
        FROM N2
    )
    UPDATE M
    SET M.DriverID    = COALESCE(H.ByEld, H.ByTmw, H.ByRule),
        M.MatchMethod = CASE WHEN H.ByEld IS NOT NULL THEN 'Name (ELD)' WHEN H.ByTmw IS NOT NULL THEN 'Name (TMW)'
                             WHEN H.ByRule IS NOT NULL THEN 'ID rule' END,
        M.UpdatedAt   = @Now
    FROM dbo.GateCardholderMap AS M
    JOIN Hit AS H ON H.CardName = M.CardName
    WHERE ISNULL(M.DriverID, '') <> ISNULL(COALESCE(H.ByEld, H.ByTmw, H.ByRule), '');
    SET @Mapped = @@ROWCOUNT;

    /* ---- 3. truck / trailer per swipe -------------------------------------------------------------------- */
    IF @RematchAll = 1
        UPDATE dbo.GateCardEvent SET Truck = NULL, Trailer = NULL, MatchMethod = NULL, MatchGapMin = NULL, DriverID = NULL
        WHERE Gate_Location = @Location AND Granted = 1;

    UPDATE C SET C.DriverID = M.DriverID
    FROM dbo.GateCardEvent AS C
    JOIN dbo.GateCardholderMap AS M ON M.CardName = C.CardName
    WHERE C.Gate_Location = @Location AND C.Granted = 1 AND C.Truck IS NULL AND ISNULL(C.DriverID, '') <> ISNULL(M.DriverID, '');

    IF @YardLat IS NULL
        SELECT TOP 1 @YardLat = CAST(P.Latitude AS decimal(10, 7)), @YardLon = CAST(P.Longitude AS decimal(10, 7))
        FROM dbo.GPSPlace AS P
        WHERE P.CompanyID = 'COOBR1' OR P.PlaceName LIKE 'Brantford Yard%'      -- not CBM / Hanson Brantford (customers)
        ORDER BY CASE WHEN P.CompanyID = 'COOBR1' THEN 0 ELSE 1 END;

    DECLARE @dLat float = @YardRadiusM / 111000.0;
    DECLARE @dLon float = CASE WHEN @YardLat IS NULL THEN 0 ELSE @YardRadiusM / (111000.0 * COS(RADIANS(CAST(@YardLat AS float)))) END;

    ;WITH W AS (
        SELECT C.GateCardEventID, C.EventDateTime, C.DriverID
        FROM dbo.GateCardEvent AS C
        WHERE C.Gate_Location = @Location AND C.Granted = 1 AND C.Truck IS NULL
          AND (C.MatchMethod IS NULL OR @RematchAll = 1
               OR (C.EventDateTime >= DATEADD(day, -3, @Now)          -- GPS can arrive late: retry recent ones only
                   AND (C.MatchMethod LIKE 'No match%' OR C.MatchMethod LIKE 'Yard GPS:%')))
    ), R AS (
        SELECT W.GateCardEventID,
               PS.VehicleNumber AS PSTruck, PS.TrailerNumber AS PSTrailer, PS.GapMin AS PSGap,
               PN.VehicleNumber AS PNTruck, PN.GapMin AS PNGap,
               L.[Tractor] AS LegTruck, L.[Trailer] AS LegTrailer,
               Y.Trucks AS YardTrucks, Y.Truck AS YardTruck, Y.GapMin AS YardGap
        FROM W
        OUTER APPLY (SELECT TOP 1 P.VehicleNumber, P.TrailerNumber,
                            ABS(DATEDIFF(minute, W.EventDateTime, P.PositionLocal)) AS GapMin
                     FROM dbo.PSVehiclePosition AS P
                     WHERE W.DriverID IS NOT NULL AND P.DriverIDAlpha = W.DriverID
                       AND P.PositionLocal BETWEEN DATEADD(minute, -@DriverWindowMin, W.EventDateTime)
                                               AND DATEADD(minute,  @DriverWindowMin, W.EventDateTime)
                     ORDER BY ABS(DATEDIFF(second, W.EventDateTime, P.PositionLocal))) AS PS
        OUTER APPLY (SELECT TOP 1 G.VehicleNumber,
                            ABS(DATEDIFF(minute, W.EventDateTime, G.GPSDateTime)) AS GapMin
                     FROM dbo.PNetGPSData AS G
                     WHERE W.DriverID IS NOT NULL AND G.DriverIDAlpha = LEFT(W.DriverID, 6)
                       AND G.GPSDateTime BETWEEN DATEADD(minute, -@DriverWindowMin, W.EventDateTime)
                                             AND DATEADD(minute,  @DriverWindowMin, W.EventDateTime)
                       AND G.VehicleNumber IS NOT NULL
                     ORDER BY ABS(DATEDIFF(second, W.EventDateTime, G.GPSDateTime))) AS PN
        OUTER APPLY (SELECT TOP 1 OL.[Tractor], OL.[Trailer]
                     FROM dbo.OrderLegs AS OL
                     WHERE W.DriverID IS NOT NULL AND OL.[Driver ID] = W.DriverID
                       AND W.EventDateTime BETWEEN DATEADD(minute, -60, OL.[Leg Start]) AND DATEADD(minute, 60, OL.[Leg End])
                     ORDER BY ABS(DATEDIFF(minute, W.EventDateTime, OL.[Leg Start]))) AS L
        OUTER APPLY (SELECT COUNT(DISTINCT V.VehicleNumber) AS Trucks, MAX(V.VehicleNumber) AS Truck,
                            MIN(V.GapMin) AS GapMin
                     FROM (SELECT P.VehicleNumber, ABS(DATEDIFF(minute, W.EventDateTime, P.PositionLocal)) AS GapMin,
                                  CAST(P.Latitude AS float) AS Lat, CAST(P.Longitude AS float) AS Lon
                           FROM dbo.PSVehiclePosition AS P
                           WHERE P.PositionLocal BETWEEN DATEADD(minute, -@YardWindowMin, W.EventDateTime)
                                                     AND DATEADD(minute,  @YardWindowMin, W.EventDateTime)
                           UNION ALL
                           SELECT G.VehicleNumber, ABS(DATEDIFF(minute, W.EventDateTime, G.GPSDateTime)),
                                  CAST(G.Latitude AS float), CAST(G.Longitude AS float)
                           FROM dbo.PNetGPSData AS G
                           WHERE G.GPSDateTime BETWEEN DATEADD(minute, -@YardWindowMin, W.EventDateTime)
                                                   AND DATEADD(minute,  @YardWindowMin, W.EventDateTime)) AS V
                     WHERE @YardLat IS NOT NULL AND V.VehicleNumber IS NOT NULL
                       AND PS.VehicleNumber IS NULL AND PN.VehicleNumber IS NULL AND L.[Tractor] IS NULL   -- only when the driver gave nothing
                       AND V.Lat BETWEEN CAST(@YardLat AS float) - @dLat AND CAST(@YardLat AS float) + @dLat
                       AND V.Lon BETWEEN CAST(@YardLon AS float) - @dLon AND CAST(@YardLon AS float) + @dLon) AS Y
    )
    UPDATE C
    SET C.Truck = LEFT(COALESCE(R.PSTruck, R.PNTruck, R.LegTruck, CASE WHEN R.YardTrucks = 1 THEN R.YardTruck END), 25),
        C.Trailer = LEFT(COALESCE(NULLIF(R.PSTrailer, ''), CASE WHEN R.PSTruck IS NULL AND R.PNTruck IS NULL AND R.LegTruck IS NULL
                                                                THEN NULL ELSE R.LegTrailer END), 25),
        C.MatchMethod = CASE WHEN R.PSTruck IS NOT NULL THEN 'GPS (PS)'
                             WHEN R.PNTruck IS NOT NULL THEN 'GPS (PNet)'
                             WHEN R.LegTruck IS NOT NULL THEN 'TMW leg'
                             WHEN R.YardTrucks = 1 THEN 'Yard GPS'
                             WHEN R.YardTrucks > 1 THEN 'Yard GPS: ' + CAST(R.YardTrucks AS varchar(5)) + ' trucks'
                             WHEN C.DriverID IS NULL THEN 'No match: not a known driver'
                             ELSE 'No match: no GPS / leg' END,
        C.MatchGapMin = CASE WHEN R.PSTruck IS NOT NULL THEN R.PSGap WHEN R.PNTruck IS NOT NULL THEN R.PNGap
                             WHEN R.YardTrucks = 1 THEN R.YardGap END
    FROM dbo.GateCardEvent AS C
    JOIN R ON R.GateCardEventID = C.GateCardEventID;

    SELECT @Matched = COUNT(*) FROM dbo.GateCardEvent
    WHERE Gate_Location = @Location AND Granted = 1 AND Truck IS NOT NULL;

    -- copy to GateData: where its truck / trailer is still blank (or every card row on a rematch)
    UPDATE G
    SET G.Truck   = CASE WHEN @RematchAll = 1 THEN UPPER(C.Truck)   ELSE COALESCE(G.Truck, UPPER(C.Truck)) END,
        G.Trailer = CASE WHEN @RematchAll = 1 THEN UPPER(C.Trailer) ELSE COALESCE(G.Trailer, UPPER(C.Trailer)) END
    FROM dbo.GateData AS G
    JOIN dbo.GateCardEvent AS C ON C.GateDataID = G.id
    WHERE C.Gate_Location = @Location AND G.Operator = 'CARD'
      AND (@RematchAll = 1
           OR (G.Truck IS NULL AND C.Truck IS NOT NULL) OR (G.Trailer IS NULL AND C.Trailer IS NOT NULL));
    SET @Copied = @@ROWCOUNT;

    SELECT @GateRows AS GateRowsAdded,
           @Copied AS GateRowsGivenTruck,
           (SELECT COUNT(*) FROM dbo.GateCardEvent WHERE Gate_Location = @Location AND Granted = 1) AS GrantedSwipes,
           @Matched AS SwipesWithTruck,
           (SELECT COUNT(*) FROM dbo.GateCardholderMap WHERE DriverID IS NULL) AS CardholdersWithoutDriver,
           @Mapped AS CardholdersRematched,
           CAST(CASE WHEN @YardLat IS NULL THEN 0 ELSE 1 END AS bit) AS YardPointFound;
END
GO
