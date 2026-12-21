CREATE VIEW dbo.vFuelReconMonth
AS
SELECT D.MonthStart, D.Channel,
       CAST(MAX(CASE WHEN D.Tier = 'Daily' THEN 1 ELSE 0 END) AS bit) AS HasDailyFeed,
       SUM(CASE WHEN D.Tier = 'Daily' THEN 1 ELSE 0 END) AS DailyRows,
       SUM(CASE WHEN D.Tier = 'Daily' THEN D.Litres END) AS DailyLitres,
       SUM(CASE WHEN D.Tier = 'Monthly' THEN 1 ELSE 0 END) AS MonthlyRows,
       SUM(CASE WHEN D.Tier = 'Monthly' THEN D.Litres END) AS MonthlyLitres,
       SUM(CASE WHEN D.Tier = 'Monthly' THEN D.Amount END) AS MonthlyAmount,
       SUM(CASE WHEN D.Tier = 'Monthly' AND D.ReconStatus = 'Matched' THEN 1 ELSE 0 END) AS Matched,
       SUM(CASE WHEN D.Tier = 'Monthly' AND D.ReconStatus = 'Qty differs' THEN 1 ELSE 0 END) AS QtyDiffers,
       SUM(CASE WHEN D.Tier = 'Monthly' AND D.ReconStatus = 'Cost differs' THEN 1 ELSE 0 END) AS CostDiffers,
       SUM(CASE WHEN D.ReconStatus = 'Monthly only' THEN 1 ELSE 0 END) AS MonthlyOnly,
       SUM(CASE WHEN D.ReconStatus = 'Monthly only' THEN D.Litres END) AS MonthlyOnlyLitres,
       SUM(CASE WHEN D.ReconStatus = 'Daily only' THEN 1 ELSE 0 END) AS DailyOnly,
       SUM(CASE WHEN D.ReconStatus = 'Daily only' THEN D.Litres END) AS DailyOnlyLitres,
       SUM(CASE WHEN D.ReconStatus = 'Waiting for monthly' THEN 1 ELSE 0 END) AS WaitingForMonthly,
       CAST(SUM(CASE WHEN D.Tier = 'Monthly' THEN D.Litres ELSE 0 END) - SUM(CASE WHEN D.Tier = 'Daily' THEN D.Litres ELSE 0 END) AS decimal(12, 2)) AS LitresDiff
FROM dbo.vFuelReconDetail AS D
GROUP BY D.MonthStart, D.Channel;
GO
