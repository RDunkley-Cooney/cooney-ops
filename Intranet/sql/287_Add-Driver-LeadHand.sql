/* 287: lead hand flag on the driver list (Lists > Drivers), used by the contract check on Payroll > Driver Pay.
   A lead hand is paid $1.00 an hour over the contract rate (Rob, 2026-12-25).
   Adds dbo.DriverAssetInfo.LeadHand and refreshes dbo.vDriverAssetInfo, which selects every column of the table.
   Run it before copying the Intranet files. Safe to re-run: it never clears a flag. */
USE [DBA];
GO
IF COL_LENGTH('dbo.DriverAssetInfo', 'LeadHand') IS NULL
    ALTER TABLE dbo.DriverAssetInfo ADD LeadHand bit NOT NULL CONSTRAINT DF_DriverAssetInfo_LeadHand DEFAULT (0);
GO
EXEC sp_refreshview N'dbo.vDriverAssetInfo';   -- without this the view would show its last columns (Age, Years, ...) one place off
GO
GRANT SELECT ON dbo.DriverAssetInfo TO [report_ro];
GRANT SELECT, UPDATE ON dbo.DriverAssetInfo TO [fuel_editor];
GO
-- Check: Drivers is everyone on the list, LeadHands is 0 the first time. The second result should show normal ages and years.
SELECT COUNT(*) AS Drivers, SUM(CAST(LeadHand AS int)) AS LeadHands FROM dbo.vDriverAssetInfo;
SELECT TOP 5 Driver, Age, Years, [Employment Status], LeadHand FROM dbo.vDriverAssetInfo WHERE [Employment Status] = 'Active' AND [Hire Date] IS NOT NULL ORDER BY Driver;
