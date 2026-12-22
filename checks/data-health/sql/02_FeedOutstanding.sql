/*
    02_FeedOutstanding.sql   (2026-12-22)   Run on CnySQL1 in DBA as an admin, in SSMS. SQL Server 2008 / 2012. Safe to re-run.

    A feed that misses its agreed schedule is flagged, however often it was late before.

    Until now dbo.vFeedLastSeen judged a feed only by its own last 90 days, so a feed that is often late or skipped taught
    itself that late is normal (Esso: 10 days behind = OK). The schedule in dbo.FeedExpectation was worked out every hour
    into dbo.FeedDelivery, but nothing read it.

      1. dbo.FeedExpectation    the schedules agreed with Rob on 2026-12-22 (change them later on Data Check > Settings)
      2. dbo.vFeedOutstanding   one row per feed that is outstanding (nothing since its due time) or has missed days
      3. dbo.vFeedLastSeen      Overdue / Behind also when the feed is in vFeedOutstanding. Feed status, Exceptions,
                                Validation and the Data Health check "Feed not OK" all read this view.
      4. refreshes the feeds, runs that check, and shows what is outstanding
*/
USE [DBA];
GO
/* ===== 1. The schedules ===================================================== */
UPDATE dbo.FeedExpectation SET Frequency = 'Interval', IntervalDays = 14, WeekDay = NULL, DueDays = 2, DueTime = '17:00', UpdatedAt = GETDATE(),
       Note = N'Every two weeks: invoice dated a Monday, in by Tuesday or Wednesday (Rob 2026-12-22).'
WHERE ExpectID = 'SERVICE_DRIVER_INV';
UPDATE dbo.FeedExpectation SET Frequency = 'Interval', IntervalDays = 14, WeekDay = NULL, DueDays = 3, DueTime = '17:00', UpdatedAt = GETDATE(),
       Note = N'Every two weeks (Rob 2026-12-22).'
WHERE ExpectID IN ('BROKER_PAY', 'DRIVER_PAY_DRI', 'DRIVER_PAY_WEST', 'DRIVER_PAY_PDF');
UPDATE dbo.FeedExpectation SET Frequency = 'Weekdays', IntervalDays = NULL, WeekDay = NULL, DueDays = 0, DueTime = '12:00', UpdatedAt = GETDATE(),
       Note = N'Weekdays, by noon (Rob 2026-12-22).'
WHERE ExpectID = 'FUELYARD_PUMPS';
UPDATE dbo.FeedExpectation SET Frequency = 'Weekdays', IntervalDays = NULL, WeekDay = NULL, DueDays = 0, DueTime = '17:00', UpdatedAt = GETDATE(),
       Note = N'Weekdays (Rob 2026-12-22).'
WHERE ExpectID IN ('ESSO_TRANSACTIONS', 'GATE_BRANTFORD');

-- the weekly Yard Fuel workbook had no row of its own, only the dates of the deliveries in it
IF NOT EXISTS (SELECT 1 FROM dbo.FeedExpectation WHERE ExpectID = 'YARD_FUEL_SHEET')
    INSERT INTO dbo.FeedExpectation (ExpectID, FeedName, Category, TaskNumber, Kind, Match, Frequency, WeekDay, IntervalDays, DueDays, DueTime,
                                     MinCount, AllowEmpty, Active, StartDate, Note)
    VALUES ('YARD_FUEL_SHEET', N'Yard Fuel workbook', 'Import', 31, 'File', N'%YARD%FUEL%.XLSX', 'Interval', NULL, 7, 3, '17:00', 1, 0, 1, NULL,
            N'Weekly (Rob 2026-12-22).');
IF NOT EXISTS (SELECT 1 FROM dbo.FeedFileCoverSource WHERE FileMatch = N'%YARD%FUEL%.XLSX' AND TaskNumber = 31)
    INSERT INTO dbo.FeedFileCoverSource (FileMatch, TaskNumber, Feed, Note) VALUES (N'%YARD%FUEL%.XLSX', 31, 'Fuel: YardSheet', N'Weekly workbook');
GO

/* ===== 2. What is outstanding =============================================== */
IF OBJECT_ID('dbo.vFeedOutstanding', 'V') IS NOT NULL DROP VIEW dbo.vFeedOutstanding;
GO
CREATE VIEW dbo.vFeedOutstanding
/*  Health   Overdue   nothing good has come since the feed was due
             Behind    later days came, but a day in between is missing
    Reason   has dates, not a count of days, so a Data Health note on it stays attached from one day to the next.
    A Data feed that is loaded from a file with its own active row (dbo.FeedFileCoverSource) is not judged as Overdue:
    the file is. Its missing days are still listed.
    Don't rely on text + NULL = NULL in here: the Intranet's connection (pdo_dblib) has CONCAT_NULL_YIELDS_NULL OFF.     */
AS
WITH P AS (
    SELECT D.ExpectID, D.SlotDate, D.DueAt, X.Kind, X.Category, X.Frequency,
           CASE WHEN X.Kind = 'Data' AND EXISTS (SELECT 1 FROM dbo.FeedFileCoverSource C
                                                 JOIN dbo.FeedExpectation F ON F.Kind = 'File' AND F.Active = 1 AND F.Match = C.FileMatch AND F.TaskNumber = C.TaskNumber
                                                 WHERE C.Active = 1 AND C.Feed = X.Match) THEN 1 ELSE 0 END AS HasFile,
           CASE WHEN EXISTS (SELECT 1 FROM dbo.FeedDeliveryItem I
                             WHERE I.ExpectID = D.ExpectID AND (I.Result = 'OK' OR (I.Result = 'Empty' AND X.AllowEmpty = 1))
                               AND (I.ItemDate > D.SlotEnd OR (X.Kind = 'File' AND I.ReceivedAt >= D.SlotDate))) THEN 1 ELSE 0 END AS CameSince
    FROM dbo.FeedDelivery D
    JOIN dbo.FeedExpectation X ON X.ExpectID = D.ExpectID
    WHERE X.Active = 1 AND D.Status IN ('Missing', 'Failed', 'Empty', 'Partial')
),
O AS (      -- outstanding: due, and nothing since. The first due time that was missed.
    SELECT ExpectID, MIN(DueAt) AS DueAt FROM P
    WHERE HasFile = 0 AND (Frequency = 'Interval' OR CameSince = 0) GROUP BY ExpectID
),
M AS (      -- missed days: one row per feed and day. A file that comes later normally holds the missed days too, so files are left out,
            -- except backups (each day counts).
    SELECT ExpectID, SlotDate FROM P
    WHERE Frequency IN ('Daily', 'Weekdays') AND CameSince = 1
      AND (   (Kind <> 'File' AND SlotDate >= DATEADD(day, -14, CAST(GETDATE() AS date)))
           OR (Category = 'Backup' AND SlotDate >= DATEADD(day, -2, CAST(GETDATE() AS date))))
)
SELECT X.ExpectID, X.FeedName,
       CAST(CASE WHEN O.ExpectID IS NOT NULL THEN 'Overdue' ELSE 'Behind' END AS varchar(10)) AS Health,
       O.DueAt,
       CAST(LEFT(CASE WHEN O.ExpectID IS NOT NULL
                      THEN CASE WHEN L.LastAt IS NULL THEN N'Nothing received on record' ELSE N'Expected by ' + LEFT(DATENAME(weekday, O.DueAt), 3) + N', ' + LEFT(DATENAME(month, O.DueAt), 3) + N' '
                           + CAST(DAY(O.DueAt) AS nvarchar(2)) + N' ' + CONVERT(nvarchar(5), O.DueAt, 108) + N', not received. '
                           + N'Last one came ' + LEFT(DATENAME(weekday, L.LastAt), 3) + N', ' + LEFT(DATENAME(month, L.LastAt), 3) + N' '
                           + CAST(DAY(L.LastAt) AS nvarchar(2)) END + CASE WHEN N.Days > N'' THEN N'. Missing or incomplete: ' + N.Days ELSE N'' END
                      ELSE N'Missing or incomplete: ' + N.Days END, 280) AS nvarchar(280)) AS Reason
FROM dbo.FeedExpectation X
LEFT JOIN O ON O.ExpectID = X.ExpectID
OUTER APPLY (SELECT MAX(COALESCE(I.ReceivedAt, CAST(I.ItemDate AS datetime))) AS LastAt FROM dbo.FeedDeliveryItem I
             WHERE I.ExpectID = X.ExpectID AND (I.Result = 'OK' OR (I.Result = 'Empty' AND X.AllowEmpty = 1))) L
OUTER APPLY (SELECT STUFF((SELECT N', ' + LEFT(DATENAME(month, M.SlotDate), 3) + N' ' + CAST(DAY(M.SlotDate) AS nvarchar(2))
                                                        FROM M WHERE M.ExpectID = X.ExpectID ORDER BY M.SlotDate FOR XML PATH('')), 1, 2, N'') AS Days) N
WHERE O.ExpectID IS NOT NULL OR N.Days > N'';
GO
IF DATABASE_PRINCIPAL_ID('report_ro')     IS NOT NULL GRANT SELECT ON dbo.vFeedOutstanding TO report_ro;
IF DATABASE_PRINCIPAL_ID('reporting_svc') IS NOT NULL GRANT SELECT ON dbo.vFeedOutstanding TO reporting_svc;
GO

/* ===== 3. vFeedLastSeen: the schedule counts too (ALTER keeps its grants) ==== */
ALTER VIEW dbo.vFeedLastSeen
AS
SELECT X.ExpectID, X.FeedName, X.Category, X.Kind, X.TaskNumber, T.Name AS TaskName, X.Active,
       CAST(CASE WHEN S.Health = 'Failed' THEN 'Failed'
                 WHEN O.ExpectID IS NOT NULL THEN O.Health                 -- missed its schedule (2026-12-22)
                 WHEN D.DeclaredOverdue = 1 THEN 'Overdue' ELSE ISNULL(S.Health, 'Learning') END AS varchar(10)) AS Health,
       CAST(CASE WHEN S.Health = 'Failed' THEN S.Reason
                 WHEN O.ExpectID IS NOT NULL THEN O.Reason
                 WHEN D.DeclaredOverdue = 1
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
LEFT JOIN dbo.vFeedOutstanding O ON O.ExpectID = X.ExpectID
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

/* ===== 4. Refresh, run the check, look ====================================== */
EXEC dbo.usp_FeedDeliveryRefresh;
GO
DECLARE @id varchar(40);
DECLARE c CURSOR LOCAL FAST_FORWARD FOR SELECT CheckID FROM dbo.DataHealthCheck WHERE Enabled = 1 AND CheckSql LIKE '%vFeedLastSeen%';
OPEN c; FETCH NEXT FROM c INTO @id;
WHILE @@FETCH_STATUS = 0 BEGIN EXEC dbo.usp_DataHealthRun @CheckID = @id; FETCH NEXT FROM c INTO @id; END
CLOSE c; DEALLOCATE c;
GO
-- what is outstanding right now
SELECT FeedName, Health, Reason FROM dbo.vFeedLastSeen WHERE Active = 1 AND Health IN ('Failed', 'Overdue', 'Behind') ORDER BY Health DESC, FeedName;
-- the same list as Data Health shows it (should match the grid above)
SELECT C.CheckID, C.CheckName, C.Enabled, C.MaxItems, E.ItemID, E.Message
FROM dbo.DataHealthCheck C
LEFT JOIN dbo.DataHealthException E ON E.CheckID = C.CheckID AND E.IsOpen = 1
WHERE C.CheckSql LIKE '%vFeedLastSeen%' ORDER BY C.CheckID, E.ItemID;
-- the schedules changed, and when each is due next
SELECT X.FeedName, X.Frequency, X.IntervalDays, X.DueDays, X.DueTime, D.Status, D.DueAt
FROM dbo.FeedExpectation X
OUTER APPLY (SELECT TOP 1 F.Status, F.DueAt FROM dbo.FeedDelivery F WHERE F.ExpectID = X.ExpectID ORDER BY F.SlotDate DESC) D
WHERE X.ExpectID IN ('SERVICE_DRIVER_INV', 'BROKER_PAY', 'DRIVER_PAY_DRI', 'DRIVER_PAY_WEST', 'DRIVER_PAY_PDF', 'FUELYARD_PUMPS',
                     'ESSO_TRANSACTIONS', 'GATE_BRANTFORD', 'YARD_FUEL_SHEET') ORDER BY X.FeedName;
GO
