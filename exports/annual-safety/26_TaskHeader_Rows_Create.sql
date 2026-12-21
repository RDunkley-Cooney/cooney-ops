/*
    TaskHeader rows for the TMT export tasks. Run on CnySQL1 in DBA, after
    script 25 and BEFORE the first run of the refreshes (UpdateTaskHeaderStatus
    raises an error if a task's header row is missing).

    Same layout as the Clarity Backup row (task 5). Safe to re-run: a task
    number that already has a row is skipped.

    Task numbers 8-13. Change @First below if those are taken.
*/

USE [DBA];
GO

DECLARE @First int = 8;      -- first task number used; the six tasks take @First .. @First + 5

-- NB: the numbers must match @TaskNumber in scripts 09, 12, 14, 17, 20, 22
-- (8 AnnualSafety, 9 AnnualSafetyHistory, 10 PMDue, 11 PMHistory, 12 OpenWorkOrders, 13 TrailerAssetInfo).
IF @First <> 8
    RAISERROR('Changing @First means changing @TaskNumber in the refresh procs too.', 10, 1);

DECLARE @Rows TABLE (n int, Name varchar(50), Description varchar(100));
INSERT INTO @Rows VALUES
    (@First + 0, 'Annual Safety Refresh',      'dbo.usp_RefreshAnnualSafety: TMWAMS annual safety status -> dbo.AnnualSafety'),
    (@First + 1, 'Annual Safety History',      'dbo.usp_RefreshAnnualSafetyHistory: annual safety work orders -> dbo.AnnualSafetyHistory'),
    (@First + 2, 'PM Due Refresh',             'dbo.usp_RefreshPMDue: PM schedules, all units -> dbo.PMDue'),
    (@First + 3, 'PM History',                 'dbo.usp_RefreshPMHistory: PM work orders -> dbo.PMHistory'),
    (@First + 4, 'Open Work Orders',           'dbo.usp_RefreshOpenWorkOrders: open repair orders -> dbo.OpenWorkOrders'),
    (@First + 5, 'Trailer Asset Info',         'dbo.usp_RefreshTrailerAssetInfo: add new / inactivate units in dbo.TrailerAssetInfo');

IF COLUMNPROPERTY(OBJECT_ID('dbo.TaskHeader'), 'taskID', 'IsIdentity') = 1
BEGIN
    INSERT INTO dbo.TaskHeader (taskNumber, Name, [Type], Description, ServerName, ScheduleFrequency, ScheduleTime, Active)
    SELECT R.n, R.Name, 'SQL Agent Job', R.Description, 'CnySQL1', 'Daily', '05:30', 1
    FROM @Rows AS R
    WHERE NOT EXISTS (SELECT 1 FROM dbo.TaskHeader AS T WHERE T.taskNumber = R.n);
END
ELSE
BEGIN
    -- taskID is not an identity column here: number the new rows after the current maximum
    INSERT INTO dbo.TaskHeader (taskID, taskNumber, Name, [Type], Description, ServerName, ScheduleFrequency, ScheduleTime, Active)
    SELECT (SELECT ISNULL(MAX(taskID), 0) FROM dbo.TaskHeader) + ROW_NUMBER() OVER (ORDER BY R.n),
           R.n, R.Name, 'SQL Agent Job', R.Description, 'CnySQL1', 'Daily', '05:30', 1
    FROM @Rows AS R
    WHERE NOT EXISTS (SELECT 1 FROM dbo.TaskHeader AS T WHERE T.taskNumber = R.n);
END

SELECT taskID, taskNumber, Name, [Type], ServerName, ScheduleFrequency, ScheduleTime, Active
FROM dbo.TaskHeader
WHERE taskNumber BETWEEN @First AND @First + 5
ORDER BY taskNumber;
GO
