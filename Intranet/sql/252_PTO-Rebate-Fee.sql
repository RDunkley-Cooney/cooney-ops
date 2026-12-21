-- PTO fuel rebate: the processor (Holly Transportation Services) keeps 40%, so the money Cooney keeps is 60% of the claim.
-- The imported figures stay GROSS exactly as the processor sends them (an upload can never undo this). The fee rate lives in
-- dbo.PTORebateFee with an effective-from date, and two views add the fee and the NET (what we keep):
--   dbo.vPTORebateMonthlyNet  = dbo.PTORebateMonthly + FeePct, Fee, NetRebate      (used by the PTO page and the Fuel Summary cost netting)
--   dbo.vPTORebateClaimNet    = dbo.vPTORebateClaimCheck + FeePct, Fee, Net amounts (used by the PTO page)
-- To change the rate later, add a row with a new EffectiveFrom (older periods keep the rate that applied to them).
-- Run in SSMS against DBA. Re-run safe.
USE DBA;
GO
IF OBJECT_ID('dbo.PTORebateFee', 'U') IS NULL
    CREATE TABLE dbo.PTORebateFee (
        EffectiveFrom date          NOT NULL PRIMARY KEY,   -- applies to claim periods / rebate months starting on or after this date
        FeePct        decimal(5, 2) NOT NULL,               -- the processor's share, e.g. 40.00
        Note          varchar(200)  NULL
    );
GO
IF NOT EXISTS (SELECT 1 FROM dbo.PTORebateFee) INSERT INTO dbo.PTORebateFee (EffectiveFrom, FeePct, Note) VALUES ('1900-01-01', 40.00, 'Processor keeps 40% of every claim');
GO
IF OBJECT_ID('dbo.vPTORebateMonthlyNet', 'V') IS NOT NULL DROP VIEW dbo.vPTORebateMonthlyNet;
GO
CREATE VIEW dbo.vPTORebateMonthlyNet AS
SELECT m.Unit, m.RebateMonth, m.Rebate, f.FeePct,
       CAST(m.Rebate * f.FeePct / 100.0 AS decimal(14, 6)) AS Fee,
       CAST(m.Rebate * (100.0 - f.FeePct) / 100.0 AS decimal(14, 6)) AS NetRebate
FROM dbo.PTORebateMonthly m
CROSS APPLY (SELECT ISNULL((SELECT TOP (1) FeePct FROM dbo.PTORebateFee WHERE EffectiveFrom <= m.RebateMonth ORDER BY EffectiveFrom DESC), 0) AS FeePct) f;
GO
IF OBJECT_ID('dbo.vPTORebateClaimNet', 'V') IS NOT NULL DROP VIEW dbo.vPTORebateClaimNet;
GO
CREATE VIEW dbo.vPTORebateClaimNet AS
SELECT k.*, f.FeePct,
       CAST(ISNULL(k.[Pending], 0) + ISNULL(k.[Received], 0) AS decimal(14, 2)) AS [Gross],
       CAST((ISNULL(k.[Pending], 0) + ISNULL(k.[Received], 0)) * f.FeePct / 100.0 AS decimal(14, 2)) AS [Fee],
       CAST((ISNULL(k.[Pending], 0) + ISNULL(k.[Received], 0)) * (100.0 - f.FeePct) / 100.0 AS decimal(14, 2)) AS [Net],
       CAST(ISNULL(k.[Pending], 0) * (100.0 - f.FeePct) / 100.0 AS decimal(14, 2)) AS [Net Pending],
       CAST(ISNULL(k.[Received], 0) * (100.0 - f.FeePct) / 100.0 AS decimal(14, 2)) AS [Net Received]
FROM dbo.vPTORebateClaimCheck k
CROSS APPLY (SELECT ISNULL((SELECT TOP (1) FeePct FROM dbo.PTORebateFee WHERE EffectiveFrom <= k.[Period Start] ORDER BY EffectiveFrom DESC), 0) AS FeePct) f;
GO
-- who may read them (same people who read the tables)
IF DATABASE_PRINCIPAL_ID('report_ro') IS NOT NULL BEGIN
    EXEC (N'GRANT SELECT ON dbo.PTORebateFee TO [report_ro];'); EXEC (N'GRANT SELECT ON dbo.vPTORebateMonthlyNet TO [report_ro];'); EXEC (N'GRANT SELECT ON dbo.vPTORebateClaimNet TO [report_ro];');
END
IF DATABASE_PRINCIPAL_ID('reporting_svc') IS NOT NULL BEGIN
    EXEC (N'GRANT SELECT ON dbo.PTORebateFee TO [reporting_svc];'); EXEC (N'GRANT SELECT ON dbo.vPTORebateMonthlyNet TO [reporting_svc];'); EXEC (N'GRANT SELECT ON dbo.vPTORebateClaimNet TO [reporting_svc];');
END
GO
SELECT TOP (5) [Period Start], [Period End], Status, Gross, FeePct, Fee, Net FROM dbo.vPTORebateClaimNet ORDER BY [Period Start] DESC;
