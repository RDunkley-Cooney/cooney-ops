-- Customer Rates: the TMW consignee (receiving company) each lane belongs to, set on the "Match to TMW" page. The Contract Audit uses it to find a load's lane exactly,
-- instead of guessing from the plant name. Run in the DBA database; safe to run twice.
IF COL_LENGTH('dbo.RateItem', 'TMWConsigneeID') IS NULL ALTER TABLE dbo.RateItem ADD TMWConsigneeID varchar(30) NULL;
GO
SELECT COUNT(*) AS Lanes, SUM(CASE WHEN TMWConsigneeID IS NOT NULL THEN 1 ELSE 0 END) AS Matched FROM dbo.RateItem WHERE ExtRef IS NOT NULL;
