/* 295: hire date for vacation (and the company pension) on the driver list (Lists > Drivers), used by the contract check on Payroll > Driver Pay.
   A driver who moved from another division keeps the earlier hire date for vacation and the pension (Rob, 2026-12-28). Blank = the normal Hire Date is used.
   Adds dbo.DriverAssetInfo.VacationHireDate and refreshes dbo.vDriverAssetInfo, which selects every column of the table.
   Run it before copying the Intranet files. Safe to re-run: it never changes a date. */
USE [DBA];
GO
IF COL_LENGTH('dbo.DriverAssetInfo', 'VacationHireDate') IS NULL
    ALTER TABLE dbo.DriverAssetInfo ADD VacationHireDate date NULL;
GO
EXEC sp_refreshview N'dbo.vDriverAssetInfo';   -- without this the view would show its last columns (Age, Years, ...) one place off
GO
GRANT SELECT ON dbo.DriverAssetInfo TO [report_ro];
GRANT SELECT, UPDATE ON dbo.DriverAssetInfo TO [fuel_editor];
GO
-- Check: Drivers is everyone on the list, WithVacationDate is 0 the first time. The second result should show normal ages and years.
SELECT COUNT(*) AS Drivers, COUNT(VacationHireDate) AS WithVacationDate FROM dbo.vDriverAssetInfo;
SELECT TOP 5 Driver, Age, Years, [Employment Status], [Hire Date], VacationHireDate FROM dbo.vDriverAssetInfo WHERE [Employment Status] = 'Active' AND [Hire Date] IS NOT NULL ORDER BY Driver;
