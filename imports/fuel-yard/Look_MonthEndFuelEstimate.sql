/*
    Look_MonthEndFuelEstimate.sql   (2027-01-01)   Run on CnySQL1 / DBA.  READ ONLY: it changes nothing (temp tables only).

    How close is a month-end fuel estimate (daily pump and card records + PeopleNet miles) to the fuel tax file?
    For each month from @From to @To, the estimate is built as if the tax file had not arrived, then put beside it. Five grids:
      1. each month: litres, cost, miles and mpg, estimate against tax file (TaxFileIn = No: nothing to compare yet)
      2. each month and daily source: how far it is loaded, litres with no truck, litres with no price
      3. purchases found in both: is the tax file's cost the supplier's amount with sales tax, or before it?
      4. tax file fuel that no daily record covers, by supplier (what the estimate cannot see)
      5. the 25 trucks furthest apart in @Detail
    The rules are the Fuel Summary's: yard fuel at the Fuel Pricing yard rate, card fuel at its own price. Diesel only, fraud and
    Cooney Transit left out. PTO rebates are left off both sides. PeopleNet starts 2026-10-31, so miles before November 2026 are blank.
*/
USE [DBA];
GO
SET NOCOUNT ON;
DECLARE @From date, @To date, @Detail date;
SELECT @From = '20260901', @To = '20261201', @Detail = '20261101';      -- first day of the month

IF OBJECT_ID('tempdb..#E') IS NOT NULL DROP TABLE #E;
IF OBJECT_ID('tempdb..#T') IS NOT NULL DROP TABLE #T;
IF OBJECT_ID('tempdb..#C') IS NOT NULL DROP TABLE #C;
IF OBJECT_ID('tempdb..#K') IS NOT NULL DROP TABLE #K;
IF OBJECT_ID('tempdb..#M') IS NOT NULL DROP TABLE #M;

/* The estimate: daily records only. A purchase moved to the tax file's truck goes back to the supplier's own (PumpUnit). */
SELECT CAST(DATEADD(month, DATEDIFF(month, 0, F.TransDate), 0) AS date) AS MonthStart, F.Source, F.TransDate, F.Litres,
       NULLIF(UPPER(LTRIM(RTRIM(CASE WHEN F.Source = 'YardPump' THEN F.VehicleNumber ELSE ISNULL(F.PumpUnit, F.VehicleNumber) END))), '') AS Unit,
       CASE WHEN F.Source = 'YardPump' THEN F.Litres * CASE WHEN F.Site LIKE '%BRAN%FORD%' THEN Y.Brantford WHEN F.Site LIKE '%BELLEVILLE%' THEN Y.Belleville
                                                            ELSE ISNULL(Y.Belleville, Y.Brantford) END
            ELSE ISNULL(NULLIF(F.Amount, 0), F.Litres * Y.Fca) END AS CostWithTax,
       CASE WHEN F.Source = 'YardPump' THEN F.Litres * CASE WHEN F.Site LIKE '%BRAN%FORD%' THEN Y.Brantford WHEN F.Site LIKE '%BELLEVILLE%' THEN Y.Belleville
                                                            ELSE ISNULL(Y.Belleville, Y.Brantford) END
            ELSE COALESCE(NULLIF(F.SubTotal, 0), NULLIF(F.Amount, 0) - ISNULL(F.TaxTotal, 0), F.Litres * Y.Fca) END AS CostBeforeTax
INTO #E
FROM dbo.FuelTransaction AS F
OUTER APPLY (SELECT (SELECT TOP (1) P.Price FROM dbo.FuelPrice AS P WHERE P.Location = 'Belleville Yard' AND P.StartDate <= F.TransDate ORDER BY P.StartDate DESC) AS Belleville,
                    (SELECT TOP (1) P.Price FROM dbo.FuelPrice AS P WHERE P.Location = 'Branford Yard'   AND P.StartDate <= F.TransDate ORDER BY P.StartDate DESC) AS Brantford,
                    (SELECT TOP (1) P.Price FROM dbo.FuelPrice AS P WHERE P.Location = 'FCA Weekly'      AND P.StartDate <= F.TransDate ORDER BY P.StartDate DESC) AS Fca) AS Y
WHERE F.Direction = 'Truck' AND F.Tier = 'Daily' AND F.ProductType = 'Diesel' AND F.IsFraud = 0
  AND F.TransDate >= @From AND F.TransDate < DATEADD(month, 1, @To)
  AND ISNULL(F.DriverName, '') NOT LIKE '%Cooney Transit%'
  AND (F.Source <> 'YardPump' OR EXISTS (SELECT 1 FROM dbo.VehicleAssetInfo AS V WHERE CAST(V.Number AS varchar(20)) = LTRIM(RTRIM(F.VehicleNumber))));

/* The tax grid (litres and miles), and its purchases priced the Fuel Summary way (Combined) */
SELECT MonthStart, VehicleNumber AS Unit, SUM(NetLitres) AS Litres, SUM(TotalMiles) AS Miles
INTO #T FROM dbo.vFuelTaxDataNet
WHERE FuelKind = 'Diesel' AND MonthStart >= @From AND MonthStart <= @To
GROUP BY MonthStart, VehicleNumber;

SELECT T.MonthStart, T.Unit, D.Litres,
       CASE WHEN X.SupplierType = 'External' THEN COALESCE(NULLIF(D.TotalCost, 0), D.Litres * COALESCE(NULLIF(D.CostPerLitre, 0), Y.Fca))
            ELSE D.Litres * CASE WHEN L.Loc LIKE '%Belleville%' THEN Y.Belleville WHEN L.Loc LIKE '%Bran%ford%' THEN Y.Brantford ELSE ISNULL(Y.Belleville, Y.Brantford) END END AS Cost
INTO #C
FROM #T AS T
JOIN dbo.vFuelDetailNet AS D ON D.VehicleNumber = T.Unit AND D.PurchaseDate >= T.MonthStart AND D.PurchaseDate < DATEADD(month, 1, T.MonthStart)
LEFT JOIN dbo.FuelLocationXref AS X ON X.RawName = D.Location
CROSS APPLY (SELECT COALESCE(NULLIF(LTRIM(RTRIM(X.StandardName)), ''), D.Location) AS Loc) AS L
OUTER APPLY (SELECT (SELECT TOP (1) P.Price FROM dbo.FuelPrice AS P WHERE P.Location = 'Belleville Yard' AND P.StartDate <= D.PurchaseDate ORDER BY P.StartDate DESC) AS Belleville,
                    (SELECT TOP (1) P.Price FROM dbo.FuelPrice AS P WHERE P.Location = 'Branford Yard'   AND P.StartDate <= D.PurchaseDate ORDER BY P.StartDate DESC) AS Brantford,
                    (SELECT TOP (1) P.Price FROM dbo.FuelPrice AS P WHERE P.Location = 'FCA Weekly'      AND P.StartDate <= D.PurchaseDate ORDER BY P.StartDate DESC) AS Fca) AS Y;

/* PeopleNet miles; October 2026 has one day only, so it is left out */
SELECT CAST(DATEADD(month, DATEDIFF(month, 0, StartDate), 0) AS date) AS MonthStart, UPPER(LTRIM(RTRIM(VehicleNumber))) AS Unit, SUM(MilesCalculated) AS Miles
INTO #K FROM dbo.vPNetPerformXTruckDay
WHERE StartDate >= @From AND StartDate >= '20261101' AND StartDate < DATEADD(month, 1, @To)
GROUP BY CAST(DATEADD(month, DATEDIFF(month, 0, StartDate), 0) AS date), UPPER(LTRIM(RTRIM(VehicleNumber)));

SELECT MonthStart INTO #M FROM (SELECT MonthStart FROM #E UNION SELECT MonthStart FROM #T UNION SELECT MonthStart FROM #K) AS A;

/* 1. Month by month */
SELECT '1 Month' AS Grid, CONVERT(varchar(7), M.MonthStart, 120) AS [Month], CASE WHEN T.Units > 0 THEN 'Yes' ELSE 'No' END AS TaxFileIn,
       CAST(E.Litres AS decimal(12, 0)) AS EstLitres, CAST(T.Litres AS decimal(12, 0)) AS TaxLitres,
       CAST((E.Litres - T.Litres) * 100.0 / NULLIF(T.Litres, 0) AS decimal(7, 1)) AS LitresDiffPct,
       CAST(E.CostWithTax AS decimal(12, 0)) AS EstCostWithTax, CAST(E.CostBeforeTax AS decimal(12, 0)) AS EstCostBeforeTax, CAST(C.Cost AS decimal(12, 0)) AS TaxFileCost,
       CAST((E.CostWithTax - C.Cost) * 100.0 / NULLIF(C.Cost, 0) AS decimal(7, 1)) AS WithTaxDiffPct,
       CAST((E.CostBeforeTax - C.Cost) * 100.0 / NULLIF(C.Cost, 0) AS decimal(7, 1)) AS BeforeTaxDiffPct,
       CAST(K.Miles AS decimal(12, 0)) AS PNetMiles, CAST(T.Miles AS decimal(12, 0)) AS TaxMiles,
       CAST((K.Miles - T.Miles) * 100.0 / NULLIF(T.Miles, 0) AS decimal(7, 1)) AS MilesDiffPct,
       CAST(K.Miles / NULLIF(E.Litres / 3.785411784, 0) AS decimal(7, 2)) AS EstMpg, CAST(T.Miles / NULLIF(T.Litres / 3.785411784, 0) AS decimal(7, 2)) AS TaxMpg,
       E.Units AS EstUnits, T.Units AS TaxUnits, K.Units AS PNetUnits, N.Units AS TaxUnitsNotInPNet, CAST(N.Miles AS decimal(12, 0)) AS TheirTaxMiles
FROM #M AS M
OUTER APPLY (SELECT SUM(Litres) AS Litres, SUM(CostWithTax) AS CostWithTax, SUM(CostBeforeTax) AS CostBeforeTax, COUNT(DISTINCT Unit) AS Units FROM #E WHERE #E.MonthStart = M.MonthStart) AS E
OUTER APPLY (SELECT SUM(Litres) AS Litres, SUM(Miles) AS Miles, COUNT(*) AS Units FROM #T WHERE #T.MonthStart = M.MonthStart) AS T
OUTER APPLY (SELECT SUM(Cost) AS Cost FROM #C WHERE #C.MonthStart = M.MonthStart) AS C
OUTER APPLY (SELECT SUM(Miles) AS Miles, COUNT(*) AS Units FROM #K WHERE #K.MonthStart = M.MonthStart) AS K
OUTER APPLY (SELECT COUNT(*) AS Units, SUM(Miles) AS Miles FROM #T WHERE #T.MonthStart = M.MonthStart AND K.Units > 0
             AND NOT EXISTS (SELECT 1 FROM #K WHERE #K.MonthStart = #T.MonthStart AND #K.Unit = #T.Unit)) AS N
ORDER BY M.MonthStart;

/* 2. Each daily source */
SELECT '2 Source' AS Grid, CONVERT(varchar(7), MonthStart, 120) AS [Month], Source, CONVERT(varchar(10), MIN(TransDate), 120) AS FirstDay, CONVERT(varchar(10), MAX(TransDate), 120) AS LastDay,
       COUNT(*) AS Purchases, CAST(SUM(Litres) AS decimal(12, 0)) AS Litres,
       CAST(SUM(CASE WHEN Unit IS NULL THEN Litres ELSE 0 END) AS decimal(12, 0)) AS LitresNoTruck,
       CAST(SUM(CASE WHEN CostWithTax IS NULL THEN Litres ELSE 0 END) AS decimal(12, 0)) AS LitresNoPrice,
       CAST(SUM(CostWithTax) AS decimal(12, 0)) AS CostWithTax, CAST(SUM(CostBeforeTax) AS decimal(12, 0)) AS CostBeforeTax
FROM #E GROUP BY MonthStart, Source ORDER BY MonthStart, Source;

/* 3. The same purchase on both sides: which cost does the tax file carry? */
SELECT '3 Cost basis' AS Grid, F.Source, COUNT(*) AS Purchases,
       CAST(SUM(C.Amount) AS decimal(12, 0)) AS TaxFileCost, CAST(SUM(F.Amount) AS decimal(12, 0)) AS SupplierWithTax,
       CAST(SUM(COALESCE(NULLIF(F.SubTotal, 0), F.Amount - ISNULL(F.TaxTotal, 0))) AS decimal(12, 0)) AS SupplierBeforeTax,
       SUM(CASE WHEN F.SubTotal IS NULL AND F.TaxTotal IS NULL THEN 1 ELSE 0 END) AS NoTaxSplit
FROM dbo.FuelTransaction AS F
JOIN dbo.FuelTransaction AS C ON C.FuelTransactionID = F.MatchedToID AND C.Source = 'CardFile'
WHERE F.Direction = 'Truck' AND F.Tier = 'Daily' AND F.Source <> 'YardPump' AND F.ProductType = 'Diesel' AND F.IsFraud = 0
  AND F.Amount > 0 AND C.Amount > 0 AND F.TransDate >= @From AND F.TransDate < DATEADD(month, 1, @To)
GROUP BY F.Source ORDER BY F.Source;

/* 4. Tax file fuel with no daily record */
SELECT '4 Tax file only' AS Grid, CONVERT(varchar(7), F.TransDate, 120) AS [Month], ISNULL(NULLIF(F.Supplier, ''), '(none)') AS Supplier,
       COUNT(*) AS Purchases, CAST(SUM(F.Litres) AS decimal(12, 0)) AS Litres, CAST(SUM(F.Amount) AS decimal(12, 0)) AS Cost
FROM dbo.FuelTransaction AS F
LEFT JOIN dbo.FuelTransaction AS O ON O.FuelTransactionID = F.MatchedToID AND O.Tier = 'Daily'
WHERE F.Source = 'CardFile' AND F.ProductType = 'Diesel' AND F.IsFraud = 0 AND O.FuelTransactionID IS NULL
  AND F.TransDate >= @From AND F.TransDate < DATEADD(month, 1, @To)
GROUP BY CONVERT(varchar(7), F.TransDate, 120), ISNULL(NULLIF(F.Supplier, ''), '(none)')
ORDER BY [Month], Litres DESC;

/* 5. Trucks furthest apart (empty until that month's tax file is in) */
SELECT TOP (25) '5 Truck' AS Grid, CONVERT(varchar(7), @Detail, 120) AS [Month], U.Unit, V.Owned,
       CAST(E.Litres AS decimal(12, 0)) AS EstLitres, CAST(T.Litres AS decimal(12, 0)) AS TaxLitres, CAST(ISNULL(E.Litres, 0) - ISNULL(T.Litres, 0) AS decimal(12, 0)) AS LitresDiff,
       CAST(K.Miles AS decimal(12, 0)) AS PNetMiles, CAST(T.Miles AS decimal(12, 0)) AS TaxMiles, CAST(ISNULL(K.Miles, 0) - ISNULL(T.Miles, 0) AS decimal(12, 0)) AS MilesDiff
FROM (SELECT Unit FROM #E WHERE MonthStart = @Detail AND Unit IS NOT NULL UNION SELECT Unit FROM #T WHERE MonthStart = @Detail UNION SELECT Unit FROM #K WHERE MonthStart = @Detail) AS U
OUTER APPLY (SELECT SUM(Litres) AS Litres FROM #E WHERE MonthStart = @Detail AND #E.Unit = U.Unit) AS E
LEFT JOIN #T AS T ON T.MonthStart = @Detail AND T.Unit = U.Unit
LEFT JOIN #K AS K ON K.MonthStart = @Detail AND K.Unit = U.Unit
OUTER APPLY (SELECT TOP (1) A.Owned FROM dbo.VehicleAssetInfo AS A WHERE CAST(A.Number AS varchar(20)) = U.Unit) AS V
WHERE EXISTS (SELECT 1 FROM #T WHERE MonthStart = @Detail)
ORDER BY ABS(ISNULL(E.Litres, 0) - ISNULL(T.Litres, 0)) + ABS(ISNULL(K.Miles, 0) - ISNULL(T.Miles, 0)) / 2 DESC;

DROP TABLE #E; DROP TABLE #T; DROP TABLE #C; DROP TABLE #K; DROP TABLE #M;
