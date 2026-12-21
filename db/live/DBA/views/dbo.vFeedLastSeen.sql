CREATE VIEW dbo.vFeedLastSeen
AS
SELECT X.ExpectID, X.FeedName, X.Category, X.Kind, X.TaskNumber, T.Name AS TaskName, X.Active,
       CAST(CASE WHEN D.DeclaredOverdue = 1 THEN 'Overdue' ELSE ISNULL(S.Health, 'Learning') END AS varchar(10)) AS Health,
       CAST(CASE WHEN D.DeclaredOverdue = 1
                 THEN N'Nothing new since ' + LEFT(DATENAME(month, DATEADD(day, -S.DaysSinceLastGood, CAST(GETDATE() AS date))), 3) + N' '
                      + CAST(DAY(DATEADD(day, -S.DaysSinceLastGood, CAST(GETDATE() AS date))) AS nvarchar(2))
                      + N' (' + CAST(S.DaysSinceLastGood AS nvarchar(10)) + N' days); expected '
                      + CASE X.Frequency WHEN 'Daily' THEN N'daily' WHEN 'Weekdays' THEN N'every weekday' WHEN 'Weekly' THEN N'weekly'
                                         WHEN 'Monthly' THEN N'monthly' ELSE N'every ' + CAST(X.IntervalDays AS nvarchar(10)) + N' days' END
                      + N' (still learning its usual timing)'
                      + CASE WHEN S.LatestDataDay IS NOT NULL
                             THEN N'. Data reaches ' + LEFT(DATENAME(month, S.LatestDataDay), 3) + N' ' + CAST(DAY(S.LatestDataDay) AS nvarchar(2))
                             ELSE N'' END
                 ELSE S.Reason END AS nvarchar(400)) AS Reason,
       T.LastChecked AS LastRunAt, T.LastStatus AS LastRunStatus,
       LI.ReceivedAt AS LastItemAt, LI.ItemName AS LastItemName, LI.Result AS LastItemResult, LI.Detail AS LastItemDetail,
       S.LastGoodAt, S.LastGoodDay, S.LatestDataDay,
       DATEDIFF(day, S.LatestDataDay, CAST(GETDATE() AS date)) AS DaysBehindNow,
       S.DaysSinceLastGood,
       S.UsualLagDays, S.UsualMaxDaysBehind, S.UsualMaxGapDays, S.UsualFilesPerDay, S.FilesYesterday,
       S.LagSamples, S.BehindSamples, S.GapSamples, S.FileDaySamples,
       S.CalculatedAt,
       X.Note,
       D.ExpectedGapDays                                                  -- from the feed's own expectation (2026-12-12)
FROM dbo.FeedExpectation X
LEFT JOIN dbo.FeedLastSeen S ON S.ExpectID = X.ExpectID
LEFT JOIN dbo.TaskHeader T ON T.taskNumber = X.TaskNumber
CROSS APPLY (SELECT CASE X.Frequency WHEN 'Daily' THEN 1 WHEN 'Weekdays' THEN 3 WHEN 'Weekly' THEN 7 WHEN 'Monthly' THEN 31
                                     ELSE X.IntervalDays END AS ExpectedGapDays) G
CROSS APPLY (SELECT G.ExpectedGapDays,
                    CAST(CASE WHEN X.Active = 1 AND ISNULL(S.Health, 'Learning') = 'Learning'
                               AND S.DaysSinceLastGood IS NOT NULL AND G.ExpectedGapDays IS NOT NULL
                               AND S.DaysSinceLastGood > G.ExpectedGapDays + ISNULL(X.DueDays, 0) + 1
                              THEN 1 ELSE 0 END AS bit) AS DeclaredOverdue) D
OUTER APPLY (SELECT TOP 1 I.ReceivedAt, I.ItemName, I.Result, I.Detail FROM dbo.FeedDeliveryItem I
             WHERE I.ExpectID = X.ExpectID AND I.Result <> 'Early'
             ORDER BY CASE WHEN I.ReceivedAt IS NULL THEN 1 ELSE 0 END, I.ReceivedAt DESC, I.ItemDate DESC) LI;
GO
