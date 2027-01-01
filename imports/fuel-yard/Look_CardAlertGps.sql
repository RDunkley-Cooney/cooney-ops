/*
    Look_CardAlertGps.sql   (2027-01-01)   Run on CnySQL1 / DBA.  READ ONLY: it changes nothing (temp tables only).

    Was one of our trucks at the pump when a fuel card was used? Set the card, time and station below. Four grids:
      1. who the card belongs to and its last purchases
      2. where the station is, worked out from where our trucks stood at their earlier purchases there (TrucksAgree = purchases within 1 km of that spot)
      3. every truck of ours within @Km of it, from @Minutes before to @Minutes after
      4. where the trucks that used this card before were at that time
*/
USE [DBA];
GO
SET NOCOUNT ON;
DECLARE @Card char(4), @At datetime, @Station varchar(60), @Minutes int, @Km float;
SELECT @Card = '0239', @At = '20261229 10:00', @Station = '5715 STE CATHERINE%', @Minutes = 45, @Km = 3;

IF OBJECT_ID('tempdb..#P') IS NOT NULL DROP TABLE #P;
IF OBJECT_ID('tempdb..#S') IS NOT NULL DROP TABLE #S;
IF OBJECT_ID('tempdb..#T') IS NOT NULL DROP TABLE #T;
IF OBJECT_ID('tempdb..#G') IS NOT NULL DROP TABLE #G;

/* 1. The card */
SELECT '1 Card' AS Grid, CAST('Card list' AS varchar(20)) AS FromWhere, CAST(NULL AS datetime) AS At, C.VehicleNumber AS Truck, CAST(C.HolderName AS nvarchar(100)) AS Driver,
       CAST(C.Status AS varchar(100)) AS Detail, CAST(NULL AS decimal(12, 3)) AS Litres
FROM dbo.FuelCard C WHERE C.Supplier = 'PetroPass' AND RIGHT('0000' + LTRIM(RTRIM(C.CardNumber)), 4) = @Card
UNION ALL
SELECT '1 Card', 'Our register', NULL, NULL, R.HolderName, R.Status, NULL
FROM dbo.FuelCardRegister R WHERE R.Supplier = 'PetroPass' AND RIGHT('0000' + LTRIM(RTRIM(R.CardNumber)), 4) = @Card
UNION ALL
SELECT '1 Card', 'Purchase', X.At, X.VehicleNumber, X.DriverName, X.Location, X.Litres
FROM (SELECT TOP (8) ISNULL(F.TransDateTime, CAST(F.TransDate AS datetime)) AS At, F.VehicleNumber, F.DriverName, F.Location, F.Litres
      FROM dbo.FuelTransaction F WHERE F.Source = 'PetroPass' AND RIGHT('0000' + LTRIM(RTRIM(F.CardNumber)), 4) = @Card
      ORDER BY ISNULL(F.TransDateTime, CAST(F.TransDate AS datetime)) DESC) X
ORDER BY FromWhere, At DESC;

/* 2. The station: the trucks' positions at their earlier purchases there */
SELECT P.TransDateTime, P.VehicleNumber, G.Latitude, G.Longitude
INTO #P
FROM (SELECT DISTINCT TOP (40) F.TransDateTime, CAST(LTRIM(RTRIM(F.VehicleNumber)) AS varchar(10)) AS VehicleNumber
      FROM dbo.FuelTransaction F
      WHERE F.Source = 'PetroPass' AND F.Location LIKE @Station AND F.TransDateTime < DATEADD(hour, -12, @At) AND ISNULL(F.VehicleNumber, '') <> ''
      ORDER BY F.TransDateTime DESC) P
CROSS APPLY (SELECT TOP (1) V.Latitude, V.Longitude FROM dbo.vGPSPosition V
             WHERE V.VehicleNumber = P.VehicleNumber AND V.GPSDateTime >= DATEADD(minute, -15, P.TransDateTime) AND V.GPSDateTime <= DATEADD(minute, 15, P.TransDateTime)
               AND V.Latitude IS NOT NULL AND V.Longitude IS NOT NULL
             ORDER BY ABS(DATEDIFF(second, V.GPSDateTime, P.TransDateTime))) G;

SELECT TOP (1) A.Latitude, A.Longitude,
       (SELECT COUNT(*) FROM #P B WHERE SQRT(SQUARE((B.Latitude - A.Latitude) * 111.2) + SQUARE((B.Longitude - A.Longitude) * 111.2 * COS(RADIANS(CAST(A.Latitude AS float))))) <= 1) AS TrucksAgree,
       (SELECT COUNT(*) FROM #P) AS PurchasesWithGps
INTO #S FROM #P A ORDER BY 3 DESC, A.TransDateTime DESC;
SELECT '2 Station' AS Grid, * FROM #S;

/* 3. Our trucks near it. Trucks with GPS that day first, then each one's own positions */
SELECT DISTINCT VehicleNumber INTO #T
FROM (SELECT D.VehicleNumber FROM dbo.PSVehiclePositionDay D WHERE D.PositionDate = CAST(@At AS date)
      UNION ALL SELECT G.VehicleNumber FROM dbo.PNetGPSData G WHERE G.GPSDateTime >= CAST(CAST(@At AS date) AS datetime) AND G.GPSDateTime < DATEADD(day, 1, CAST(CAST(@At AS date) AS datetime))) X
WHERE VehicleNumber IS NOT NULL;

SELECT T.VehicleNumber, V.DriverName, V.GPSDateTime, V.GPSSpeed, V.Location, V.Latitude, V.Longitude,
       CAST(SQRT(SQUARE((V.Latitude - S.Latitude) * 111.2) + SQUARE((V.Longitude - S.Longitude) * 111.2 * COS(RADIANS(CAST(S.Latitude AS float))))) AS decimal(9, 2)) AS Km
INTO #G
FROM #T T
CROSS APPLY (SELECT P.DriverName, P.GPSDateTime, P.GPSSpeed, P.Location, P.Latitude, P.Longitude FROM dbo.vGPSPosition P
             WHERE P.VehicleNumber = T.VehicleNumber AND P.GPSDateTime >= DATEADD(minute, -@Minutes, @At) AND P.GPSDateTime <= DATEADD(minute, @Minutes, @At)
               AND P.Latitude IS NOT NULL AND P.Longitude IS NOT NULL) V
LEFT JOIN #S S ON 1 = 1;

SELECT '3 Near' AS Grid, VehicleNumber AS Truck, MAX(DriverName) AS Driver, MIN(GPSDateTime) AS FirstNear, MAX(GPSDateTime) AS LastNear, MIN(Km) AS ClosestKm,
       SUM(CASE WHEN ISNULL(GPSSpeed, 0) < 3 THEN 1 ELSE 0 END) AS PointsStopped, COUNT(*) AS Points, (SELECT COUNT(*) FROM #T) AS TrucksWithGpsThatDay
FROM #G WHERE Km <= @Km GROUP BY VehicleNumber ORDER BY MIN(Km);

/* 4. The trucks that used this card before */
SELECT '4 Card''s trucks' AS Grid, U.Truck, CASE WHEN T.VehicleNumber IS NULL THEN 'No' ELSE 'Yes' END AS HasGpsThatDay, G.GPSDateTime AS NearestPoint, G.GPSSpeed, G.Location, G.Km AS KmFromStation, G.DriverName AS Driver
FROM (SELECT DISTINCT CAST(LTRIM(RTRIM(F.VehicleNumber)) AS varchar(10)) AS Truck FROM dbo.FuelTransaction F
      WHERE F.Source = 'PetroPass' AND RIGHT('0000' + LTRIM(RTRIM(F.CardNumber)), 4) = @Card AND ISNULL(F.VehicleNumber, '') <> '') U
LEFT JOIN #T T ON T.VehicleNumber = U.Truck
OUTER APPLY (SELECT TOP (1) X.* FROM #G X WHERE X.VehicleNumber = U.Truck ORDER BY ABS(DATEDIFF(second, X.GPSDateTime, @At))) G;

DROP TABLE #P; DROP TABLE #S; DROP TABLE #T; DROP TABLE #G;
GO
