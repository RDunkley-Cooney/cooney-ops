CREATE VIEW dbo.vFuelMonth
AS
SELECT M.MonthStart,
       ISNULL(FM.Status, 'Open') AS Status,
       CAST(CASE WHEN M.MonthlyRows > 0 THEN 1 ELSE 0 END AS bit) AS CardFileIn,
       CAST(CASE WHEN TG.Units > 0 THEN 1 ELSE 0 END AS bit) AS TaxGridIn,
       R.Matched, R.QtyDiffers, R.CostDiffers, R.MonthlyOnly, R.DailyOnly, R.WaitingForMonthly,
       ISNULL(R.QtyDiffers, 0) + ISNULL(R.CostDiffers, 0) + ISNULL(R.DailyOnly, 0) AS ToReview,          -- Monthly only is expected for suppliers with no daily feed
       M.TruckLitresCounted, M.TruckAmountCounted, M.TankLitresCounted, M.TankAmountCounted,
       FM.ReconciledBy, FM.ReconciledAt, FM.ClosedBy, FM.ClosedAt, FM.Notes
FROM (
    SELECT CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date) AS MonthStart,
           SUM(CASE WHEN Tier = 'Monthly' THEN 1 ELSE 0 END) AS MonthlyRows,
           SUM(CASE WHEN Direction = 'Truck' AND Counted = 1 THEN Litres END) AS TruckLitresCounted,
           SUM(CASE WHEN Direction = 'Truck' AND Counted = 1 THEN Amount END) AS TruckAmountCounted,
           SUM(CASE WHEN Direction = 'Tank' AND Counted = 1 THEN Litres END) AS TankLitresCounted,
           SUM(CASE WHEN Direction = 'Tank' AND Counted = 1 THEN Amount END) AS TankAmountCounted
    FROM dbo.FuelTransaction
    WHERE IsFraud = 0
    GROUP BY CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date)
) AS M
LEFT JOIN dbo.FuelMonth AS FM ON FM.MonthStart = M.MonthStart
LEFT JOIN (SELECT X.MonthStart, SUM(X.Matched) AS Matched, SUM(X.QtyDiffers) AS QtyDiffers, SUM(X.CostDiffers) AS CostDiffers,       -- once, not per month (2026-12-06)
                  SUM(X.MonthlyOnly) AS MonthlyOnly, SUM(X.DailyOnly) AS DailyOnly, SUM(X.WaitingForMonthly) AS WaitingForMonthly
           FROM dbo.vFuelReconMonth AS X GROUP BY X.MonthStart) AS R ON R.MonthStart = M.MonthStart
LEFT JOIN (SELECT T.PeriodStartDate, COUNT(*) AS Units FROM dbo.FuelTaxData AS T GROUP BY T.PeriodStartDate) AS TG ON TG.PeriodStartDate = M.MonthStart;
GO
