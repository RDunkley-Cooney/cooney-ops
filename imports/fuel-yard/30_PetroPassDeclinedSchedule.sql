/*
    30_PetroPassDeclinedSchedule.sql   (2026-12-23)   Run on CnySQL1 / DBA, after 29 and the new Import-FuelYard.ps1.  Safe to re-run.

    Petro-Canada's declined transaction report is pulled every weekday (Rob, 2026-12-23): flagged late when not loaded by 17:00,
    from Monday Dec 28, 2026, like the Ultramar reports (scripts 25 and 28). A report with nothing new still counts as delivered.
*/
USE [DBA];
GO
IF NOT EXISTS (SELECT 1 FROM dbo.FeedExpectation WHERE ExpectID = 'PETROPASS_DECLINED')
    INSERT INTO dbo.FeedExpectation (ExpectID, FeedName, Category, TaskNumber, Kind, Match, Frequency, WeekDay, IntervalDays, DueDays, DueTime,
                                     MinCount, AllowEmpty, Active, StartDate, Note)
    VALUES ('PETROPASS_DECLINED', N'Petro-Canada declined report', 'Import', 31, 'File', N'PETROPASS_DECLINED%', 'Weekdays', NULL, NULL, 0, '17:00', 1, 0, 1, '20261228',
            N'Pulled daily (Rob 2026-12-23). The import renames the file PetroPass_Declined_<date>.');
GO

/* ===== A look: 1 row expected =============================================== */
SELECT ExpectID, FeedName, Frequency, DueTime, StartDate FROM dbo.FeedExpectation WHERE ExpectID = 'PETROPASS_DECLINED';
GO
