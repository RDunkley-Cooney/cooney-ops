/*
    Broker pay: each broker's union local, for checking broker pay against the union contracts (2026-12-25).
    Run on CnySQL1 in DBA BEFORE copying the updated Import-BrokerPay.ps1. Safe to run again; keeps data.

    BrokerPaySettlement.UnionLocal   "879" from the "Local 879" side note on the unit's sheet. Empty when the sheet has none.
    import_svc may update that column (the import fills it in; it never overwrites one).

    Payment lines left out: until 2026-12-25 the import stopped reading a sheet's payments table at the second stop of a split load
    (a row with only a city and an amount), so the lines below it are missing. Earnings, deductions and net pay were always right.
    import_svc may also update PaymentLines and PaymentLinesTotal, so the updated import can add the missing lines.

    Settlements already loaded: copy their workbooks from Processed\ back into C:\Imports\BrokerPay and run the import.
    Nothing loads twice; only the empty locals are filled in.
*/
USE [DBA];
GO
IF COL_LENGTH('dbo.BrokerPaySettlement', 'UnionLocal') IS NULL ALTER TABLE dbo.BrokerPaySettlement ADD UnionLocal varchar(10) NULL;
GO
GRANT UPDATE ON dbo.BrokerPaySettlement (UnionLocal, PaymentLines, PaymentLinesTotal) TO [import_svc];
GO
-- Check: the new pay periods. WithLocal is 0 until the import has run again.
SELECT PayPeriodEnd, COUNT(*) AS Units, COUNT(UnionLocal) AS WithLocal,
       SUM(CASE WHEN UnionLocal = '879' THEN 1 ELSE 0 END) AS Local879, MAX(SourceFile) AS SourceFile
FROM dbo.BrokerPaySettlement WHERE PayPeriodEnd >= '2026-11-21' GROUP BY PayPeriodEnd ORDER BY PayPeriodEnd DESC;
GO
-- Check: pays whose loaded lines come to less than the sheet's earnings. Copy these workbooks back in and run the import to add the lines.
SELECT S.PayPeriodEnd, S.Unit, S.DriverName, S.PaymentLines AS LinesLoaded, ISNULL(L.T, 0) AS LinesTotal,
       S.TotalEarnings - ISNULL(S.OtherEarnings, 0) AS SheetEarnings,
       S.TotalEarnings - ISNULL(S.OtherEarnings, 0) - ISNULL(L.T, 0) AS Missing, S.SourceFile
FROM dbo.BrokerPaySettlement S
LEFT JOIN (SELECT SettlementID, SUM(Total) AS T FROM dbo.BrokerPayLine GROUP BY SettlementID) L ON L.SettlementID = S.SettlementID
WHERE S.TotalEarnings - ISNULL(S.OtherEarnings, 0) - ISNULL(L.T, 0) > 1
ORDER BY S.PayPeriodEnd DESC, S.Unit;
