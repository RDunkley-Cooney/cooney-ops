/*
    TaskHeader row for BackupSQL.ps1 (Task 18). Run on SQL1 in DBA (the
    server the PowerShell routines log to) BEFORE the first run:
    UpdateTaskHeaderStatus raises an error if the row is missing.

    Same layout as exports/annual-safety/26 and exports/orders-reporting/27.
    Safe to re-run: skipped if a row for task 18 already exists.

    EDIT @Server: the computer that runs BackupSQL.ps1 (the one with B:\SQL).
*/

USE [DBA];
GO

DECLARE @Task   int          = 18;
DECLARE @Server varchar(50)  = 'CNYSQL1';   -- EDIT: server that holds B:\SQL and runs the script

IF NOT EXISTS (SELECT 1 FROM dbo.TaskHeader WHERE taskNumber = @Task)
BEGIN
    IF COLUMNPROPERTY(OBJECT_ID('dbo.TaskHeader'), 'taskID', 'IsIdentity') = 1
        INSERT INTO dbo.TaskHeader (taskNumber, Name, [Type], Description, ServerName, ScheduleFrequency, ScheduleTime, Active)
        VALUES (@Task, 'SQL Backup', 'Scheduled Task',
                'BackupSQL.ps1: records SQL backups (*.bak / *.trn) under B:\SQL and checks each database has a recent full backup',
                @Server, 'Daily', '08:00', 1);
    ELSE
        INSERT INTO dbo.TaskHeader (taskID, taskNumber, Name, [Type], Description, ServerName, ScheduleFrequency, ScheduleTime, Active)
        SELECT ISNULL(MAX(taskID), 0) + 1, @Task, 'SQL Backup', 'Scheduled Task',
               'BackupSQL.ps1: records SQL backups (*.bak / *.trn) under B:\SQL and checks each database has a recent full backup',
               @Server, 'Daily', '08:00', 1
        FROM dbo.TaskHeader;
END

SELECT taskID, taskNumber, Name, [Type], ServerName, ScheduleFrequency, ScheduleTime, Active
FROM dbo.TaskHeader
WHERE taskNumber = @Task;
GO
