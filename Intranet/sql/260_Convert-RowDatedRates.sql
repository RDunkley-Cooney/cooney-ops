-- One-time tidy-up of the workbook import (run AFTER sql/259, once).
-- The first import turned each lane's own "Effective Date" into a separate rate column (2026-03-01, 2026-05-28, ...).
-- A lane table where every lane has exactly ONE rate and there are several date-named columns is converted: the date moves onto the lane
-- (its Effective date) and all the rates go into ONE column named for the year of the newest date, so years can be compared later.
-- Tables with shared date columns (for example a carrier sheet with 2025-05-01 and 2026-05-01 for every lane) are left alone.
-- Step 1 lists what will change; step 2 does it inside a transaction. Written for SQL Server 2008.
USE [DBA];
GO
SET NOCOUNT ON;
-- ---- step 1: preview
SELECT s.ScheduleID, c.Name AS Customer, s.Title, COUNT(DISTINCT p.Period) AS DatedColumns, COUNT(DISTINCT t.ItemID) AS Lanes,
       MIN(p.Period) AS FirstDate, MAX(p.Period) AS LastDate
FROM dbo.RateSchedule s JOIN dbo.RateCustomer c ON c.CustomerID = s.CustomerID
JOIN dbo.RateItem t ON t.ScheduleID = s.ScheduleID JOIN dbo.RatePrice p ON p.ItemID = t.ItemID
WHERE s.ScheduleID IN (
    SELECT s2.ScheduleID FROM dbo.RateSchedule s2 JOIN dbo.RateItem t2 ON t2.ScheduleID = s2.ScheduleID JOIN dbo.RatePrice p2 ON p2.ItemID = t2.ItemID
    GROUP BY s2.ScheduleID
    HAVING COUNT(DISTINCT p2.Period) > 1 AND COUNT(*) = COUNT(DISTINCT t2.ItemID)            -- exactly one price per lane
       AND SUM(CASE WHEN p2.Period LIKE '[12][0-9][0-9][0-9]-[01][0-9]-[0-3][0-9]' THEN 0 ELSE 1 END) = 0)   -- every column is named with a date
GROUP BY s.ScheduleID, c.Name, s.Title;
GO
-- ---- step 2: convert
BEGIN TRAN;
DECLARE @ids TABLE (ScheduleID int PRIMARY KEY);
INSERT INTO @ids
SELECT s2.ScheduleID FROM dbo.RateSchedule s2 JOIN dbo.RateItem t2 ON t2.ScheduleID = s2.ScheduleID JOIN dbo.RatePrice p2 ON p2.ItemID = t2.ItemID
GROUP BY s2.ScheduleID
HAVING COUNT(DISTINCT p2.Period) > 1 AND COUNT(*) = COUNT(DISTINCT t2.ItemID)
   AND SUM(CASE WHEN p2.Period LIKE '[12][0-9][0-9][0-9]-[01][0-9]-[0-3][0-9]' THEN 0 ELSE 1 END) = 0;

UPDATE t SET EffectiveDate = CONVERT(date, p.Period, 23)
FROM dbo.RateItem t JOIN dbo.RatePrice p ON p.ItemID = t.ItemID
WHERE t.ScheduleID IN (SELECT ScheduleID FROM @ids) AND t.EffectiveDate IS NULL;

DECLARE @yr TABLE (ScheduleID int PRIMARY KEY, Yr varchar(4));
INSERT INTO @yr
SELECT t3.ScheduleID, CONVERT(varchar(4), MAX(YEAR(CONVERT(date, p3.Period, 23))))
FROM dbo.RateItem t3 JOIN dbo.RatePrice p3 ON p3.ItemID = t3.ItemID WHERE t3.ScheduleID IN (SELECT ScheduleID FROM @ids) GROUP BY t3.ScheduleID;

UPDATE p SET Period = y.Yr, EffectiveDate = NULL
FROM dbo.RatePrice p JOIN dbo.RateItem t ON t.ItemID = p.ItemID JOIN @yr y ON y.ScheduleID = t.ScheduleID;

SELECT (SELECT COUNT(*) FROM @ids) AS TablesConverted;
COMMIT TRAN;
GO
