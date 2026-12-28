/* Driver Pay: takes the "Corrected" row off the West pay of April 26, 2025. It is a label in the workbook BRADLEY April 26, 2025.xlsx
   (7.75 hours on April 15, $226.69, above METCALFE, BRADLEY), not a driver.
   Uses dbo.usp_ArchiveDriverPaySettlement: the row moves to the ...Deleted tables, is logged under Task 27 and can be put back.
   Only that one row is touched. Safe to run again. SQL Server 2008 compatible. */
USE [DBA];
GO
DECLARE @id int;
SELECT @id = SettlementID FROM dbo.DriverPaySettlement
WHERE PayPeriodEnd = '20250426' AND Workbook = 'WEST' AND DriverName = 'Corrected' AND TotalPay = 226.69;
IF @id IS NULL
    PRINT 'Nothing to remove: the row is already gone.';
ELSE
    EXEC dbo.usp_ArchiveDriverPaySettlement @SettlementID = @id, @Restore = 0,
         @Reason = N'Label on the workbook, not a driver (April 15 correction beside METCALFE, BRADLEY)', @RemovedBy = N'Rob (script 09)';
GO
-- Check: StillListed = 0, KeptInDeleted = 1. The second list is any other label read as a driver: it should be empty.
SELECT (SELECT COUNT(*) FROM dbo.DriverPaySettlement WHERE PayPeriodEnd = '20250426' AND DriverName = 'Corrected') AS StillListed,
       (SELECT COUNT(*) FROM dbo.DriverPaySettlementDeleted WHERE PayPeriodEnd = '20250426' AND DriverName = 'Corrected') AS KeptInDeleted;
SELECT PayPeriodEnd, Workbook, DriverName, TotalPay, SourceFile FROM dbo.DriverPaySettlement
WHERE DriverName LIKE 'correct%' OR DriverName LIKE 'adjust%' OR DriverName LIKE 'revis%' ORDER BY PayPeriodEnd;
