/*
    TaskHeader row for ps_consumer.py (Task 19). Run on CnySQL1 in DBA
    BEFORE the service first starts (UpdateTaskHeaderStatus raises an error
    if the row is missing). Safe to re-run: skipped if the row exists.

    Same layout as tasks/sql/TaskHeader_Row_BackupSQL.sql.
    The service is always running, so ScheduleFrequency is 'Continuous'; it
    updates TaskHeader every 60 minutes (STATUS_EVERY_MIN).
*/

USE [DBA];
GO

DECLARE @Task int = 19;

IF NOT EXISTS (SELECT 1 FROM dbo.TaskHeader WHERE taskNumber = @Task)
BEGIN
    IF COLUMNPROPERTY(OBJECT_ID('dbo.TaskHeader'), 'taskID', 'IsIdentity') = 1
        INSERT INTO dbo.TaskHeader (taskNumber, Name, [Type], Description, ServerName, ScheduleFrequency, ScheduleTime, Active)
        VALUES (@Task, 'Platform Science Consumer', 'Service',
                'ps_consumer.py on the Debian server: Platform Science messages -> dbo.PSRawMessage',
                '192.168.64.20', 'Continuous', 'Every 60 min', 1);
    ELSE
        INSERT INTO dbo.TaskHeader (taskID, taskNumber, Name, [Type], Description, ServerName, ScheduleFrequency, ScheduleTime, Active)
        SELECT ISNULL(MAX(taskID), 0) + 1, @Task, 'Platform Science Consumer', 'Service',
               'ps_consumer.py on the Debian server: Platform Science messages -> dbo.PSRawMessage',
               '192.168.64.20', 'Continuous', 'Every 60 min', 1
        FROM dbo.TaskHeader;
END

SELECT taskID, taskNumber, Name, [Type], ServerName, ScheduleFrequency, ScheduleTime, Active
FROM dbo.TaskHeader
WHERE taskNumber = @Task;
GO
