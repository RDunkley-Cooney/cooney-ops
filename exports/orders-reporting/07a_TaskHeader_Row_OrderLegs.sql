/*
    TaskHeader row for the OrderLegs refresh (task 22). Run on CnySQL1 in DBA
    before the first run of usp_RefreshOrderLegs. Safe to re-run.
    Type / server / schedule copied from the Orders refresh row (task 17).
    Name and description are cut to the TaskHeader column sizes.
    22 must match @TaskNumber in 07_OrderLegs_RefreshProc_Create.sql.
*/

USE [DBA];
GO

DECLARE @Task int = 22;
DECLARE @Name varchar(100) = 'OrderLegs Refresh';
DECLARE @Desc varchar(200) = 'dbo.usp_RefreshOrderLegs: TMW legs (loaded and empty) -> dbo.OrderLegs';

DECLARE @NameLen int, @DescLen int;
SELECT @NameLen = CASE WHEN c.max_length = -1 THEN 4000 WHEN t.name IN ('nvarchar', 'nchar') THEN c.max_length / 2 ELSE c.max_length END
FROM sys.columns c JOIN sys.types t ON t.user_type_id = c.user_type_id
WHERE c.object_id = OBJECT_ID('dbo.TaskHeader') AND c.name = 'Name';
SELECT @DescLen = CASE WHEN c.max_length = -1 THEN 4000 WHEN t.name IN ('nvarchar', 'nchar') THEN c.max_length / 2 ELSE c.max_length END
FROM sys.columns c JOIN sys.types t ON t.user_type_id = c.user_type_id
WHERE c.object_id = OBJECT_ID('dbo.TaskHeader') AND c.name = 'Description';
SET @Name = LEFT(@Name, ISNULL(@NameLen, 100));
SET @Desc = LEFT(@Desc, ISNULL(@DescLen, 200));

DECLARE @Type varchar(50), @Server varchar(100), @Freq varchar(50), @Time varchar(20);
SELECT @Type = [Type], @Server = ServerName, @Freq = ScheduleFrequency, @Time = ScheduleTime
FROM dbo.TaskHeader WHERE taskNumber = 17;

IF NOT EXISTS (SELECT 1 FROM dbo.TaskHeader WHERE taskNumber = @Task)
BEGIN
    IF COLUMNPROPERTY(OBJECT_ID('dbo.TaskHeader'), 'taskID', 'IsIdentity') = 1
        INSERT INTO dbo.TaskHeader (taskNumber, Name, [Type], Description, ServerName, ScheduleFrequency, ScheduleTime, Active)
        VALUES (@Task, @Name, ISNULL(@Type, 'SQL Agent Job'), @Desc, ISNULL(@Server, 'CnySQL1'), ISNULL(@Freq, 'Daily'), ISNULL(@Time, '05:00'), 1);
    ELSE
        INSERT INTO dbo.TaskHeader (taskID, taskNumber, Name, [Type], Description, ServerName, ScheduleFrequency, ScheduleTime, Active)
        SELECT ISNULL(MAX(taskID), 0) + 1, @Task, @Name, ISNULL(@Type, 'SQL Agent Job'), @Desc,
               ISNULL(@Server, 'CnySQL1'), ISNULL(@Freq, 'Daily'), ISNULL(@Time, '05:00'), 1
        FROM dbo.TaskHeader;
END

SELECT taskID, taskNumber, Name, [Type], ServerName, ScheduleFrequency, ScheduleTime, Active
FROM dbo.TaskHeader WHERE taskNumber = @Task;
GO
