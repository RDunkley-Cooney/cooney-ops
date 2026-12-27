-- NOT NEEDED (2026-12-27): do not run. Its index was never added on the server and IX_FuelTransaction_Date already serves date look-ups. See imports/fuel-yard/39_FuelIndexTidy.sql.
-- Fuel Transactions page: times the queries it runs, adds one index for its date filter, then times them again. Re-runnable.
-- Run in SSMS against DBA with "Include Actual Execution Plan" OFF (it only slows the timing). Read the Messages tab: the CPU / elapsed time lines.
-- The index only helps if dbo.vFuelTransaction reads dbo.FuelTransaction directly; step 1 shows the view so that can be checked.
USE DBA;
GO
-- 1) What the page reads, and what is already indexed
SELECT COUNT(*) AS FuelTransactionRows, MIN(TransDate) AS FirstDate, MAX(TransDate) AS LastDate FROM dbo.FuelTransaction;
SELECT i.name AS IndexName, i.type_desc, STUFF((SELECT ', ' + c.name FROM sys.index_columns ic JOIN sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
       WHERE ic.object_id = i.object_id AND ic.index_id = i.index_id AND ic.is_included_column = 0 ORDER BY ic.key_ordinal FOR XML PATH('')), 1, 2, '') AS KeyColumns
FROM sys.indexes i WHERE i.object_id = OBJECT_ID('dbo.FuelTransaction') AND i.name IS NOT NULL;
SELECT OBJECT_DEFINITION(OBJECT_ID('dbo.vFuelTransaction')) AS vFuelTransaction_definition;
GO
-- 2) Timing BEFORE: the same shapes the page runs for last month (change the dates to match what you normally pick)
SET STATISTICS TIME ON;
DECLARE @a date = DATEADD(month, -1, DATEADD(month, DATEDIFF(month, 0, GETDATE()), 0)), @b date = EOMONTH(DATEADD(month, -1, GETDATE()));
SELECT DISTINCT Source, Direction, ProductType, Site FROM dbo.vFuelTransaction WHERE TransDate >= @a AND TransDate < DATEADD(day, 1, @b) AND Counted = 1;
SELECT COUNT(*), SUM(CASE WHEN Counted = 1 THEN Litres ELSE 0 END), SUM(CASE WHEN Counted = 1 THEN Amount ELSE 0 END) FROM dbo.vFuelTransaction WHERE TransDate >= @a AND TransDate < DATEADD(day, 1, @b) AND Counted = 1;
SELECT TOP (5000) * FROM dbo.vFuelTransaction WHERE TransDate >= @a AND TransDate < DATEADD(day, 1, @b) AND Counted = 1 ORDER BY TransDate DESC, TransDateTime DESC;
SELECT * FROM dbo.vFuelTransactionMonth WHERE MonthStart >= DATEADD(month, DATEDIFF(month, 0, @a), 0) AND MonthStart < DATEADD(month, 1, DATEADD(month, DATEDIFF(month, 0, @b), 0));
SET STATISTICS TIME OFF;
GO
-- 3) The index: the page always filters on a date range (and usually Counted = 1) and lists newest first.
-- The two existing indexes lead with Direction or Tier, which a date-only filter cannot use to seek.
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_FuelTransaction_TransDate' AND object_id = OBJECT_ID('dbo.FuelTransaction'))
    CREATE INDEX IX_FuelTransaction_TransDate ON dbo.FuelTransaction (TransDate, TransDateTime)
    INCLUDE (Counted, Direction, Source, ProductType, Site, VehicleNumber, DriverName, Litres, Amount);
GO
-- 4) Timing AFTER (same four queries)
SET STATISTICS TIME ON;
DECLARE @a date = DATEADD(month, -1, DATEADD(month, DATEDIFF(month, 0, GETDATE()), 0)), @b date = EOMONTH(DATEADD(month, -1, GETDATE()));
SELECT DISTINCT Source, Direction, ProductType, Site FROM dbo.vFuelTransaction WHERE TransDate >= @a AND TransDate < DATEADD(day, 1, @b) AND Counted = 1;
SELECT COUNT(*), SUM(CASE WHEN Counted = 1 THEN Litres ELSE 0 END), SUM(CASE WHEN Counted = 1 THEN Amount ELSE 0 END) FROM dbo.vFuelTransaction WHERE TransDate >= @a AND TransDate < DATEADD(day, 1, @b) AND Counted = 1;
SELECT TOP (5000) * FROM dbo.vFuelTransaction WHERE TransDate >= @a AND TransDate < DATEADD(day, 1, @b) AND Counted = 1 ORDER BY TransDate DESC, TransDateTime DESC;
SELECT * FROM dbo.vFuelTransactionMonth WHERE MonthStart >= DATEADD(month, DATEDIFF(month, 0, @a), 0) AND MonthStart < DATEADD(month, 1, DATEADD(month, DATEDIFF(month, 0, @b), 0));
SET STATISTICS TIME OFF;
