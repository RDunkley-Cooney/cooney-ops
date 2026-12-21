-- the tax grid less the fraud litres: EVERY column of dbo.FuelTaxData, one row per FuelTaxData row (unit x fuel x month),
-- so a page can read it in place of the table. TotalLitres / TotalGallons and the economy columns are recalculated from
-- the net litres; the grid's own figure stays in GridLitres. (A unit with two grid rows for one fuel and month gets the
-- fraud taken off its latest row only.) The grid has no $ columns: FraudAmount is the fraud purchases' cost.
CREATE VIEW dbo.vFuelTaxDataNet
AS
WITH T AS (
    SELECT G.*, UPPER(LTRIM(RTRIM(G.VehicleNumber))) AS UnitKey,
           CAST(DATEADD(month, DATEDIFF(month, 0, G.PeriodStartDate), 0) AS date) AS MonthStart,
           CAST(CASE WHEN G.FuelType LIKE '%DEF%' THEN 'DEF' ELSE 'Diesel' END AS varchar(10)) AS FuelKind,
           ROW_NUMBER() OVER (PARTITION BY UPPER(LTRIM(RTRIM(G.VehicleNumber))), DATEADD(month, DATEDIFF(month, 0, G.PeriodStartDate), 0),
                                           CASE WHEN G.FuelType LIKE '%DEF%' THEN 'DEF' ELSE 'Diesel' END ORDER BY G.id DESC) AS rn
    FROM dbo.FuelTaxData AS G
    WHERE G.PeriodStartDate IS NOT NULL AND NULLIF(LTRIM(RTRIM(G.VehicleNumber)), '') IS NOT NULL
), X AS (
    SELECT VehicleNumber, MonthStart, FuelKind, SUM(FraudLitres) AS FraudLitres, SUM(FraudAmount) AS FraudAmount, SUM(Purchases) AS FraudPurchases
    FROM dbo.vFuelTaxFraud GROUP BY VehicleNumber, MonthStart, FuelKind
), N AS (
    SELECT T.*, CASE WHEN T.rn = 1 THEN ISNULL(X.FraudLitres, 0) ELSE 0 END AS FraudLitres,
           CASE WHEN T.rn = 1 THEN ISNULL(X.FraudAmount, 0) ELSE 0 END AS FraudAmount,
           CASE WHEN T.rn = 1 THEN ISNULL(X.FraudPurchases, 0) ELSE 0 END AS FraudPurchases
    FROM T LEFT JOIN X ON X.VehicleNumber = T.UnitKey AND X.MonthStart = T.MonthStart AND X.FuelKind = T.FuelKind
)
SELECT N.id, N.UnitKey AS VehicleNumber, N.VehicleCompany, N.FuelType, N.PeriodStartDate, N.PeriodEndDate,
       N.TotalKm, N.TotalMiles,
       CAST(N.TotalLitres - N.FraudLitres AS decimal(10, 1)) AS TotalLitres,
       CAST(CASE WHEN N.FraudLitres = 0 THEN N.TotalGallons ELSE (N.TotalLitres - N.FraudLitres) / 3.785411784 END AS decimal(10, 1)) AS TotalGallons,
       CAST(CASE WHEN N.FraudLitres = 0 THEN N.KmPerLitre WHEN N.TotalLitres - N.FraudLitres > 0 THEN N.TotalKm / (N.TotalLitres - N.FraudLitres) ELSE 0 END AS decimal(8, 2)) AS KmPerLitre,
       CAST(CASE WHEN N.FraudLitres = 0 THEN N.FuelEconomyMPG WHEN N.TotalLitres - N.FraudLitres > 0 THEN N.TotalMiles / ((N.TotalLitres - N.FraudLitres) / 3.785411784) ELSE 0 END AS decimal(8, 2)) AS FuelEconomyMPG,
       CAST(CASE WHEN N.FraudLitres = 0 THEN N.FuelEconomyImpMPG WHEN N.TotalLitres - N.FraudLitres > 0 THEN N.TotalMiles / ((N.TotalLitres - N.FraudLitres) / 4.54609) ELSE 0 END AS decimal(8, 2)) AS FuelEconomyImpMPG,
       CAST(CASE WHEN N.FraudLitres = 0 THEN N.FuelEconomyL100km WHEN N.TotalKm > 0 THEN (N.TotalLitres - N.FraudLitres) * 100.0 / N.TotalKm ELSE 0 END AS decimal(8, 2)) AS FuelEconomyL100km,
       N.SourceFileName, N.ImportDateTime,
       -- extras
       N.MonthStart, N.FuelKind, N.TotalLitres AS GridLitres, N.TotalKm AS GridKm,
       N.FraudPurchases, CAST(N.FraudLitres AS decimal(12, 2)) AS FraudLitres, CAST(N.FraudAmount AS decimal(12, 2)) AS FraudAmount,
       CAST(N.TotalLitres - N.FraudLitres AS decimal(12, 2)) AS NetLitres
FROM N;
GO
