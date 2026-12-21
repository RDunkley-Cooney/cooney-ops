CREATE VIEW dbo.vPTORebateMonthlyNet AS
SELECT m.Unit, m.RebateMonth, m.Rebate, f.FeePct,
       CAST(m.Rebate * f.FeePct / 100.0 AS decimal(14, 6)) AS Fee,
       CAST(m.Rebate * (100.0 - f.FeePct) / 100.0 AS decimal(14, 6)) AS NetRebate
FROM dbo.PTORebateMonthly m
CROSS APPLY (SELECT ISNULL((SELECT TOP (1) FeePct FROM dbo.PTORebateFee WHERE EffectiveFrom <= m.RebateMonth ORDER BY EffectiveFrom DESC), 0) AS FeePct) f;
GO
