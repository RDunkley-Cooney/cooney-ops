/*
    02b_SqlLogBackup_Schedule.sql   (2026-12-22)   Run on CnySQL1 in DBA as an admin, after 02. Safe to re-run.
    SQL log backups are hourly (20 databases x 24 = 480 files a day), and a day's files are logged the next morning at about 04:00.
    So a day is judged the next morning at 09:00 (was the same day), and needs 460 files (was 400): one database missing
    for the day (456) is flagged.
*/
USE [DBA];
GO
UPDATE dbo.FeedExpectation SET DueDays = 1, DueTime = '09:00', MinCount = 460, UpdatedAt = GETDATE(),
       Note = N'20 databases, hourly = 480 files a day, logged the next morning; under 460 = a database or some hours missed.'
WHERE ExpectID = 'BACKUP_SQL_LOG';
GO
EXEC dbo.usp_FeedDeliveryRefresh;
GO
-- check: SQL log backups should not be here
SELECT FeedName, Health, Reason FROM dbo.vFeedLastSeen WHERE Active = 1 AND Health IN ('Failed', 'Overdue', 'Behind') ORDER BY Health DESC, FeedName;
GO
