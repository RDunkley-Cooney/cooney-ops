/*
    28_UltramarDailySchedules.sql   (2026-12-23)   Run on CnySQL1 / DBA, after 26 and 27.  Safe to re-run.

    Ultramar's transaction log and price report are pulled every weekday, with the authorization report (Rob, 2026-12-23).
    Both are flagged late when not loaded by 17:00, from Monday Dec 28, 2026, like ULTRAMAR_AUTH (script 25).
*/
USE [DBA];
GO
IF NOT EXISTS (SELECT 1 FROM dbo.FeedExpectation WHERE ExpectID = 'ULTRAMAR_LOG')
    INSERT INTO dbo.FeedExpectation (ExpectID, FeedName, Category, TaskNumber, Kind, Match, Frequency, WeekDay, IntervalDays, DueDays, DueTime,
                                     MinCount, AllowEmpty, Active, StartDate, Note)
    VALUES ('ULTRAMAR_LOG', N'Ultramar transaction log', 'Import', 31, 'File', N'ULTRAMAR_TRANSACTIONS%', 'Weekdays', NULL, NULL, 0, '17:00', 1, 0, 1, '20261228',
            N'Pulled daily (Rob 2026-12-23). The import renames the file Ultramar_Transactions_<date>.');
IF NOT EXISTS (SELECT 1 FROM dbo.FeedExpectation WHERE ExpectID = 'ULTRAMAR_PRICES')
    INSERT INTO dbo.FeedExpectation (ExpectID, FeedName, Category, TaskNumber, Kind, Match, Frequency, WeekDay, IntervalDays, DueDays, DueTime,
                                     MinCount, AllowEmpty, Active, StartDate, Note)
    VALUES ('ULTRAMAR_PRICES', N'Ultramar price report', 'Import', 31, 'File', N'ULTRAMAR_PRICES%', 'Weekdays', NULL, NULL, 0, '17:00', 1, 0, 1, '20261228',
            N'Pulled daily (Rob 2026-12-23). The import renames the file Ultramar_Prices_<date>.');
GO

/* ===== A look: 4 rows expected ============================================== */
SELECT ExpectID, FeedName, Frequency, DueTime, StartDate FROM dbo.FeedExpectation WHERE ExpectID LIKE 'ULTRAMAR[_]%' ORDER BY ExpectID;
GO
