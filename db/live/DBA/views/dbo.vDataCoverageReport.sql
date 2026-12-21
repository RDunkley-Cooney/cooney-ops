CREATE VIEW dbo.vDataCoverageReport          -- one row per report period and unit / driver
AS
SELECT R.Feed, R.Kind, R.PeriodStart, R.PeriodEnd, R.K AS DriverOrUnit, R.WorkedDays, R.Expected, R.InReport,
       CAST(CASE WHEN R.Expected = 1 AND R.InReport = 0 THEN 'Missing from report'
                 WHEN R.InReport = 1 AND R.WorkedDays = 0 THEN 'In report, no activity'
                 WHEN R.InReport = 1 THEN 'OK'
                 ELSE 'Not expected' END AS varchar(30)) AS Result,   -- Not expected: worked, but never in a "seen before" feed
       CAST(CASE WHEN R.PeriodEnd = F.LatestPeriodEnd THEN 1 ELSE 0 END AS bit) AS IsLatest
FROM dbo.DataCoverageReport R
JOIN dbo.DataCoverageReportFeed F ON F.Feed = R.Feed;
GO
