CREATE VIEW dbo.vFuelReconTruckDEF
AS
WITH X AS (
    SELECT VehicleNumber, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date) AS MonthStart,
           SUM(CASE WHEN ProductType = 'DEF' AND Tier = 'Monthly' THEN Litres END) AS CardFileLitres,
           SUM(CASE WHEN ProductType = 'DEF' AND Tier = 'Daily' THEN Litres END) AS DailyLitres,
           SUM(CASE WHEN ProductType = 'DEF' AND Source = 'YardPump' THEN Litres END) AS YardPumpLitres,
           SUM(CASE WHEN ProductType = 'DEF' AND Source IN ('PetroPass', 'Stinson', 'Esso') THEN Litres END) AS CardlockDailyLitres,
           SUM(CASE WHEN ProductType = 'DEF' AND Counted = 1 THEN Litres END) AS CountedLitres,
           SUM(CASE WHEN ProductType = 'DEF' AND Counted = 1 THEN Amount END) AS CountedAmount,
           SUM(CASE WHEN ProductType = 'DEF' AND Counted = 1 THEN 1 ELSE 0 END) AS Fills,
           SUM(CASE WHEN ProductType = 'Diesel' AND Counted = 1 THEN Litres END) AS CountedDieselLitres
    FROM dbo.FuelTransaction
    WHERE Direction = 'Truck' AND ProductType IN ('DEF', 'Diesel') AND VehicleNumber IS NOT NULL AND IsFraud = 0     -- fraud left out (2026-12-10, script 17)
    GROUP BY VehicleNumber, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date)
)
SELECT VehicleNumber, MonthStart, CardFileLitres, DailyLitres, YardPumpLitres, CardlockDailyLitres,
       CountedLitres, CountedAmount, Fills, CountedDieselLitres,
       CAST(ISNULL(DailyLitres, 0) - ISNULL(CardFileLitres, 0) AS decimal(12, 2)) AS DailyMinusCardFile,
       CAST(CASE WHEN CountedDieselLitres > 0 THEN ISNULL(CountedLitres, 0) * 100.0 / CountedDieselLitres END AS decimal(7, 2)) AS DefPctOfDiesel
FROM X
WHERE CardFileLitres IS NOT NULL OR DailyLitres IS NOT NULL OR CountedLitres IS NOT NULL;
GO
