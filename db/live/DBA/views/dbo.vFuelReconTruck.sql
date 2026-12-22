CREATE VIEW dbo.vFuelReconTruck
AS
WITH T AS (                                         -- fuel tax grid: litres per unit per month, less the fraud litres (2026-12-10)
    SELECT VehicleNumber, MonthStart, SUM(NetLitres) AS TaxGridLitres, SUM(GridKm) AS TaxGridKm
    FROM dbo.vFuelTaxDataNet
    WHERE FuelKind = 'Diesel'
    GROUP BY VehicleNumber, MonthStart
), X AS (                                           -- transactions (fraud charges left out)
    SELECT VehicleNumber, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date) AS MonthStart,
           SUM(CASE WHEN Tier = 'Monthly' THEN Litres END) AS CardFileLitres,
           SUM(CASE WHEN Tier = 'Daily' THEN Litres END) AS DailyLitres,
           SUM(CASE WHEN Counted = 1 THEN Litres END) AS CountedLitres,
           SUM(CASE WHEN Counted = 1 THEN Amount END) AS CountedAmount,
           COUNT(DISTINCT CASE WHEN Counted = 1 THEN FuelTransactionID END) AS Fills
    FROM dbo.FuelTransaction
    WHERE Direction = 'Truck' AND ProductType = 'Diesel' AND VehicleNumber IS NOT NULL AND IsFraud = 0
    GROUP BY VehicleNumber, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date)
), B AS (SELECT LTRIM(RTRIM(VehicleNumber)) AS VehicleNumber, CAST(DATEADD(month, DATEDIFF(month, 0, StartDate), 0) AS date) AS MonthStart,
                  SUM(FuelL) AS BurnedLitres, SUM(KilometersCalculated) AS Km, COUNT(*) AS DaysReported
           FROM dbo.vPNetPerformXTruckDay
           GROUP BY LTRIM(RTRIM(VehicleNumber)), CAST(DATEADD(month, DATEDIFF(month, 0, StartDate), 0) AS date)
), K AS (
    SELECT VehicleNumber, MonthStart FROM T UNION SELECT VehicleNumber, MonthStart FROM X UNION SELECT VehicleNumber, MonthStart FROM B
)
SELECT K.VehicleNumber, K.MonthStart,
       T.TaxGridLitres, X.CardFileLitres, X.DailyLitres, X.CountedLitres, X.CountedAmount, X.Fills,
       B.BurnedLitres, B.Km, B.DaysReported, T.TaxGridKm,
       CAST(T.TaxGridLitres - X.CardFileLitres AS decimal(12, 2)) AS TaxGridVsCardFile,
       CAST(X.CountedLitres - B.BurnedLitres AS decimal(12, 2)) AS BoughtMinusBurned,
       CAST(CASE WHEN B.BurnedLitres > 0 THEN (X.CountedLitres - B.BurnedLitres) * 100.0 / B.BurnedLitres END AS decimal(7, 1)) AS BoughtVsBurnedPct,
       CAST(CASE WHEN B.Km > 0 AND B.BurnedLitres > 0 THEN B.BurnedLitres * 100.0 / B.Km END AS decimal(7, 1)) AS BurnedL100km
FROM K
LEFT JOIN T ON T.VehicleNumber = K.VehicleNumber AND T.MonthStart = K.MonthStart
LEFT JOIN X ON X.VehicleNumber = K.VehicleNumber AND X.MonthStart = K.MonthStart
LEFT JOIN B ON B.VehicleNumber = K.VehicleNumber AND B.MonthStart = K.MonthStart;
GO
