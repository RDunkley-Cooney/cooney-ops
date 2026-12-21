-- Backs out sql/263 (the Excel-based lane summary): the lane summary is now worked out from the Orders data, so this table is not used.
-- Safe to run more than once. Run in the DBA database.
IF OBJECT_ID('dbo.RateLaneStat') IS NOT NULL DROP TABLE dbo.RateLaneStat;
GO
SELECT CASE WHEN OBJECT_ID('dbo.RateLaneStat') IS NULL THEN 'RateLaneStat removed' ELSE 'RateLaneStat still there' END AS Result;
GO
