/*
    TaskHeader row for the PeopleNet OI loader (task 30). Run on CnySQL1 (SQL1) in DBA before
    the first run of pnet_oi_loader.py. Safe to re-run.
    30 must match TASK_NUMBER in /etc/pnet-oi/env. If 30 is already used by another task the
    script stops: pick a free number here and in the env file.
*/
USE [DBA];
GO

DECLARE @Task int = 30;
DECLARE @Name varchar(100) = 'PNetOILoader';
DECLARE @Desc varchar(200) = 'pnet_oi_loader.py (Debian, every 15 min): PeopleNet OI PerformX, alarms, dispatch events -> PNetOIRawPacket';

IF EXISTS (SELECT 1 FROM dbo.TaskHeader WHERE taskNumber = @Task AND Name <> @Name)
BEGIN
    SELECT taskNumber, Name, Description FROM dbo.TaskHeader WHERE taskNumber = @Task;
    RAISERROR('Task 30 is already used by another task: pick a free number here and in /etc/pnet-oi/env (TASK_NUMBER).', 16, 1);
    RETURN;
END

DECLARE @NameLen int, @DescLen int;
SELECT @NameLen = CASE WHEN c.max_length = -1 THEN 4000 WHEN t.name IN ('nvarchar', 'nchar') THEN c.max_length / 2 ELSE c.max_length END
FROM sys.columns c JOIN sys.types t ON t.user_type_id = c.user_type_id
WHERE c.object_id = OBJECT_ID('dbo.TaskHeader') AND c.name = 'Name';
SELECT @DescLen = CASE WHEN c.max_length = -1 THEN 4000 WHEN t.name IN ('nvarchar', 'nchar') THEN c.max_length / 2 ELSE c.max_length END
FROM sys.columns c JOIN sys.types t ON t.user_type_id = c.user_type_id
WHERE c.object_id = OBJECT_ID('dbo.TaskHeader') AND c.name = 'Description';
SET @Name = LEFT(@Name, ISNULL(@NameLen, 100));
SET @Desc = LEFT(@Desc, ISNULL(@DescLen, 200));

IF NOT EXISTS (SELECT 1 FROM dbo.TaskHeader WHERE taskNumber = @Task)
BEGIN
    IF COLUMNPROPERTY(OBJECT_ID('dbo.TaskHeader'), 'taskID', 'IsIdentity') = 1
        INSERT INTO dbo.TaskHeader (taskNumber, Name, [Type], Description, ServerName, ScheduleFrequency, ScheduleTime, Active)
        VALUES (@Task, @Name, 'Python', @Desc, 'Debian', 'Every 15 min', '-', 1);
    ELSE
        INSERT INTO dbo.TaskHeader (taskID, taskNumber, Name, [Type], Description, ServerName, ScheduleFrequency, ScheduleTime, Active)
        SELECT ISNULL(MAX(taskID), 0) + 1, @Task, @Name, 'Python', @Desc, 'Debian', 'Every 15 min', '-', 1
        FROM dbo.TaskHeader;
END

SELECT taskID, taskNumber, Name, [Type], ServerName, ScheduleFrequency, ScheduleTime, Active
FROM dbo.TaskHeader WHERE taskNumber = @Task;
GO
