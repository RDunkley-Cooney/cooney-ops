/*
    TaskHeader row for the company driver pay import (task 27). Run on CnySQL1 (SQL1)
    in DBA before the first run of Import-DriverPay.ps1 (UpdateTaskHeaderStatus raises
    an error if the row is missing and the run then fails with TASK FAILED).
    Same layout as the other TaskHeader scripts. Safe to re-run.

    27 must match $TaskNumber in Import-DriverPay.ps1 (23 broker pay, 24 PTO rebate,
    25 asset washes, 26 taken). If 27 is already used by something else, the script stops.
*/
USE [DBA];
GO

DECLARE @Task int = 27;
DECLARE @Name varchar(100) = 'ImportDriverPay';
DECLARE @Desc varchar(200) = 'Import-DriverPay.ps1: tank payroll workbooks + Paymate journal PDF -> DriverPay* / PayrollJournal*';

IF EXISTS (SELECT 1 FROM dbo.TaskHeader WHERE taskNumber = @Task AND Name <> @Name)
BEGIN
    SELECT taskNumber, Name, Description FROM dbo.TaskHeader WHERE taskNumber = @Task;
    RAISERROR('Task 27 is already used by another task: pick a free number here and in Import-DriverPay.ps1.', 16, 1);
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

-- Type / server / schedule copied from the broker pay import's row (task 23).
DECLARE @Type varchar(50), @Server varchar(100), @Freq varchar(50), @Time varchar(20);
SELECT @Type = [Type], @Server = ServerName, @Freq = ScheduleFrequency, @Time = ScheduleTime
FROM dbo.TaskHeader WHERE taskNumber = 23;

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
