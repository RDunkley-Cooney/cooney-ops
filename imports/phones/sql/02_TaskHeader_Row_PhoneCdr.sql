/*
    TaskHeader row for the phone CDR import (Task 33, Import-PhoneCdr.ps1 on SYSTEMS-PC). Run on CnySQL1 in DBA
    before the first run. Safe to re-run.
    33 must match $TaskNumber in the script. If 33 is already used by another task this stops: pick a free number
    here, in the script and in 01_PhoneCall.sql's FeedExpectation row.
*/
USE [DBA];
GO

DECLARE @Task int = 33;
DECLARE @Name varchar(100) = 'ImportPhoneCdr';
DECLARE @Desc varchar(200) = 'Import-PhoneCdr.ps1 (SYSTEMS-PC, daily 05:00): UCX call records (CDR) -> PhoneCall / PhoneCallDay';

IF EXISTS (SELECT 1 FROM dbo.TaskHeader WHERE taskNumber = @Task AND Name <> @Name)
BEGIN
    SELECT taskNumber, Name, Description FROM dbo.TaskHeader WHERE taskNumber = @Task;
    RAISERROR('Task 33 is already used by another task: pick a free number here and in Import-PhoneCdr.ps1 ($TaskNumber).', 16, 1);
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
        VALUES (@Task, @Name, 'PowerShell', @Desc, 'SYSTEMS-PC', 'Daily', '05:00', 1);
    ELSE
        INSERT INTO dbo.TaskHeader (taskID, taskNumber, Name, [Type], Description, ServerName, ScheduleFrequency, ScheduleTime, Active)
        SELECT ISNULL(MAX(taskID), 0) + 1, @Task, @Name, 'PowerShell', @Desc, 'SYSTEMS-PC', 'Daily', '05:00', 1
        FROM dbo.TaskHeader;
END

SELECT taskID, taskNumber, Name, [Type], ServerName, ScheduleFrequency, ScheduleTime, Active
FROM dbo.TaskHeader WHERE taskNumber = @Task;
GO
