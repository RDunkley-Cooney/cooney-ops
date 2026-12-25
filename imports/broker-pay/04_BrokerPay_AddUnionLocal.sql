/*
    Broker pay: each broker's union local, for checking broker pay against the union contracts (2026-12-25).
    Run on CnySQL1 in DBA BEFORE copying the updated Import-BrokerPay.ps1. Safe to run again; keeps data.

    BrokerPaySettlement.UnionLocal   "879" from the "Local 879" side note on the unit's sheet. Empty when the sheet has none.
    import_svc may update that one column only (the import fills it in; it never overwrites one).

    Settlements already loaded: copy their workbooks from Processed\ back into C:\Imports\BrokerPay and run the import.
    Nothing loads twice; only the empty locals are filled in.
*/
USE [DBA];
GO
IF COL_LENGTH('dbo.BrokerPaySettlement', 'UnionLocal') IS NULL ALTER TABLE dbo.BrokerPaySettlement ADD UnionLocal varchar(10) NULL;
GO
GRANT UPDATE ON dbo.BrokerPaySettlement (UnionLocal) TO [import_svc];
GO
-- Check: the new pay periods. WithLocal is 0 until the import has run again.
SELECT PayPeriodEnd, COUNT(*) AS Units, COUNT(UnionLocal) AS WithLocal,
       SUM(CASE WHEN UnionLocal = '879' THEN 1 ELSE 0 END) AS Local879, MAX(SourceFile) AS SourceFile
FROM dbo.BrokerPaySettlement WHERE PayPeriodEnd >= '2026-11-21' GROUP BY PayPeriodEnd ORDER BY PayPeriodEnd DESC;
