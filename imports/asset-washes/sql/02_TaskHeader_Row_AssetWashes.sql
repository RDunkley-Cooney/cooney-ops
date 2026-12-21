/*
    TaskHeader row for the asset wash payables upload (task 25). Run on
    CnySQL1 (SQL1) in DBA before the first upload from the intranet page
    (UpdateTaskHeaderStatus raises an error if the row is missing and the
    upload then fails with TASK FAILED).
    Same layout as the other TaskHeader scripts. Safe to re-run.

    25 must match WASH_TASK_NUMBER in asset_washes_lib.php. It runs on demand
    (uploads from the intranet), not on a schedule, so a monitor
    that flags tasks with no run today should skip it.
*/

USE [DBA];
GO

DECLARE @Task int = 25;
DECLARE @Name varchar(100) = 'ImportAssetWashes';
DECLARE @Desc varchar(200) = 'Intranet upload portal/asset-washes: truck / trailer wash logs -> WashVendor / WashInvoice / WashLine';

-- Cut both to the TaskHeader column sizes (the first version ran past them:
-- Msg 8152, String or binary data would be truncated).
DECLARE @NameLen int, @DescLen int;
SELECT @NameLen = CASE WHEN c.max_length = -1 THEN 4000 WHEN t.name IN ('nvarchar', 'nchar') THEN c.max_length / 2 ELSE c.max_length END
FROM sys.columns c JOIN sys.types t ON t.user_type_id = c.user_type_id
WHERE c.object_id = OBJECT_ID('dbo.TaskHeader') AND c.name = 'Name';
SELECT @DescLen = CASE WHEN c.max_length = -1 THEN 4000 WHEN t.name IN ('nvarchar', 'nchar') THEN c.max_length / 2 ELSE c.max_length END
FROM sys.columns c JOIN sys.types t ON t.user_type_id = c.user_type_id
WHERE c.object_id = OBJECT_ID('dbo.TaskHeader') AND c.name = 'Description';
SET @Name = LEFT(@Name, ISNULL(@NameLen, 100));
SET @Desc = LEFT(@Desc, ISNULL(@DescLen, 200));

-- An on-demand upload from the intranet page, not a scheduled job.
DECLARE @Type varchar(50), @Server varchar(100), @Freq varchar(50), @Time varchar(20);
SELECT @Type = 'PHP', @Server = 'Intranet', @Freq = 'On demand', @Time = '-';

IF NOT EXISTS (SELECT 1 FROM dbo.TaskHeader WHERE taskNumber = @Task)
BEGIN
    IF COLUMNPROPERTY(OBJECT_ID('dbo.TaskHeader'), 'taskID', 'IsIdentity') = 1
        INSERT INTO dbo.TaskHeader (taskNumber, Name, [Type], Description, ServerName, ScheduleFrequency, ScheduleTime, Active)
        VALUES (@Task, @Name, ISNULL(@Type, 'PowerShell'), @Desc, ISNULL(@Server, 'CnySQL1'), ISNULL(@Freq, 'Daily'), ISNULL(@Time, '06:00'), 1);
    ELSE
        INSERT INTO dbo.TaskHeader (taskID, taskNumber, Name, [Type], Description, ServerName, ScheduleFrequency, ScheduleTime, Active)
        SELECT ISNULL(MAX(taskID), 0) + 1, @Task, @Name, ISNULL(@Type, 'PowerShell'), @Desc,
               ISNULL(@Server, 'CnySQL1'), ISNULL(@Freq, 'Daily'), ISNULL(@Time, '06:00'), 1
        FROM dbo.TaskHeader;
END

SELECT taskID, taskNumber, Name, [Type], ServerName, ScheduleFrequency, ScheduleTime, Active
FROM dbo.TaskHeader WHERE taskNumber = @Task;
GO
