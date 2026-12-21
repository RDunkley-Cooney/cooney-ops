/*
    TaskHeader row for the Orders refresh (task 17). Run on CnySQL1 in DBA,
    after script 25 (the usp_TaskLog* wrappers) and BEFORE the next run of
    usp_RefreshOrdersReporting (UpdateTaskHeaderStatus raises an error if the
    header row is missing; the wrapper swallows it, so the status would just
    never be recorded).

    Same layout as script 26 (tasks 8-13). Safe to re-run: skipped if a row
    for task 17 already exists.

    17 must match @TaskNumber in 05_RefreshProc_Create.sql.
*/

USE [DBA];
GO

DECLARE @Task int = 17;

IF NOT EXISTS (SELECT 1 FROM dbo.TaskHeader WHERE taskNumber = @Task)
BEGIN
    IF COLUMNPROPERTY(OBJECT_ID('dbo.TaskHeader'), 'taskID', 'IsIdentity') = 1
        INSERT INTO dbo.TaskHeader (taskNumber, Name, [Type], Description, ServerName, ScheduleFrequency, ScheduleTime, Active)
        VALUES (@Task, 'Orders Reporting Refresh', 'SQL Agent Job',
                'dbo.usp_RefreshOrdersReporting: SRVSQL orders (via SRVSQL_Reporting) -> dbo.OrdersReporting',
                'CnySQL1', 'Daily', '05:00', 1);
    ELSE
        -- taskID is not an identity column here: number the new row after the current maximum
        INSERT INTO dbo.TaskHeader (taskID, taskNumber, Name, [Type], Description, ServerName, ScheduleFrequency, ScheduleTime, Active)
        SELECT ISNULL(MAX(taskID), 0) + 1, @Task, 'Orders Reporting Refresh', 'SQL Agent Job',
               'dbo.usp_RefreshOrdersReporting: SRVSQL orders (via SRVSQL_Reporting) -> dbo.OrdersReporting',
               'CnySQL1', 'Daily', '05:00', 1
        FROM dbo.TaskHeader;
END

SELECT taskID, taskNumber, Name, [Type], ServerName, ScheduleFrequency, ScheduleTime, Active
FROM dbo.TaskHeader
WHERE taskNumber = @Task;
GO

-- Optional check that logging works for this task (prints "Self test finished" or the real error):
-- EXEC dbo.usp_TaskLogSelfTest @TaskNumber = 17;
