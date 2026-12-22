CREATE VIEW dbo.vDataCoverageReportStatus    -- one row per report feed: is the latest one in, and complete?
AS
SELECT F.Feed, F.Kind, F.FromTable, F.ExpectRule, F.Available, F.Message,
       F.LatestPeriodEnd, F.PrevPeriodEnd, F.CadenceDays, F.Periods,
       DATEDIFF(day, F.LatestPeriodEnd, CAST(GETDATE() AS date)) AS DaysSinceLatest,
       CAST(CASE WHEN F.Available = 1 AND F.LatestPeriodEnd IS NULL THEN 1
                 WHEN DATEDIFF(day, F.LatestPeriodEnd, CAST(GETDATE() AS date)) > ISNULL(F.CadenceDays, 7) + CASE WHEN ISNULL(F.CadenceDays, 7) > 20 THEN 15 ELSE 4 END
                 THEN 1 ELSE 0 END AS bit) AS Overdue,                      -- next report later than usual (+4 days weekly, +15 monthly)
       L.Expected, L.InReport, L.Missing, L.NoActivity,
       CAST(CASE WHEN L.Expected > 0 THEN 100.0 * (L.Expected - L.Missing) / L.Expected END AS decimal(5, 1)) AS CompletePct,
       F.RefreshedAt
FROM dbo.DataCoverageReportFeed F
OUTER APPLY (SELECT SUM(CAST(R.Expected AS int)) AS Expected, SUM(CAST(R.InReport AS int)) AS InReport,
                    SUM(CASE WHEN R.Expected = 1 AND R.InReport = 0 THEN 1 ELSE 0 END) AS Missing,
                    SUM(CASE WHEN R.InReport = 1 AND R.WorkedDays = 0 THEN 1 ELSE 0 END) AS NoActivity
             FROM dbo.DataCoverageReport R WHERE R.Feed = F.Feed AND R.PeriodEnd = F.LatestPeriodEnd) L;
GO
