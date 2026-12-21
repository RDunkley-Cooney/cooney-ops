/*
    Task logging for the Maintenance Snapshot step (task 20).
    Run on CnySQL1. Safe to re-run.

    usp_MaintenanceSnapshot_Capture does not log to the Task tables itself,
    so script 28's job step left nothing in TaskHeader / TaskExecutionLog.
    This script:
      1. adds TaskHeader row 20 "Maintenance Snapshot" (skipped if it exists)
      2. creates dbo.usp_MaintenanceSnapshot_Run: logs Start, runs
         usp_MaintenanceSnapshot_Capture, then logs End with OK, or FAILED
         plus the error message (and the job step still fails)
      3. changes the job step "Capture Maintenance Snapshot" to run the
         wrapper instead of calling the capture procedure directly

    usp_MaintenanceSnapshot_Capture itself is not changed.

    20 is the next free task number (17 Orders, 18 BackupSQL, 19 Platform
    Science). If 20 is taken, change @Task in part 1 AND @TaskNumber in
    part 2.
*/

USE [DBA];
GO

-- 1. TaskHeader row -------------------------------------------------------
DECLARE @Task int = 20;

IF NOT EXISTS (SELECT 1 FROM dbo.TaskHeader WHERE taskNumber = @Task)
BEGIN
    IF COLUMNPROPERTY(OBJECT_ID('dbo.TaskHeader'), 'taskID', 'IsIdentity') = 1
        INSERT INTO dbo.TaskHeader (taskNumber, Name, [Type], Description, ServerName, ScheduleFrequency, ScheduleTime, Active)
        VALUES (@Task, 'Maintenance Snapshot', 'SQL Agent Job',
                'dbo.usp_MaintenanceSnapshot_Capture (last step of Nightly Annual Safety Refresh)',
                'CnySQL1', 'Daily', '05:30', 1);
    ELSE
        INSERT INTO dbo.TaskHeader (taskID, taskNumber, Name, [Type], Description, ServerName, ScheduleFrequency, ScheduleTime, Active)
        SELECT ISNULL(MAX(taskID), 0) + 1, @Task, 'Maintenance Snapshot', 'SQL Agent Job',
               'dbo.usp_MaintenanceSnapshot_Capture (last step of Nightly Annual Safety Refresh)',
               'CnySQL1', 'Daily', '05:30', 1
        FROM dbo.TaskHeader;
END

SELECT taskID, taskNumber, Name, [Type], ServerName, ScheduleFrequency, ScheduleTime, Active
FROM dbo.TaskHeader WHERE taskNumber = @Task;
GO

-- 2. Wrapper procedure ----------------------------------------------------
IF OBJECT_ID('dbo.usp_MaintenanceSnapshot_Run', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_MaintenanceSnapshot_Run;
GO

CREATE PROCEDURE dbo.usp_MaintenanceSnapshot_Run
AS
BEGIN
    SET NOCOUNT ON;

    DECLARE @StartTime  datetime2 = SYSDATETIME();
    DECLARE @TaskNumber int = 20;      -- Task tables: see part 1
    DECLARE @TaskMsg    nvarchar(4000);
    DECLARE @ErrorMsg   nvarchar(max);

    EXEC dbo.usp_TaskLogStart @TaskNumber, 'Maintenance Snapshot';

    BEGIN TRY
        EXEC dbo.usp_MaintenanceSnapshot_Capture;

        SET @TaskMsg = 'Maintenance snapshot captured.';
        EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;
        EXEC dbo.usp_TaskLogEnd @TaskNumber, @StartTime, 'OK', @TaskMsg, 'Maintenance Snapshot';
    END TRY
    BEGIN CATCH
        IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;

        SET @ErrorMsg = ERROR_MESSAGE();
        EXEC dbo.usp_TaskLogFailed @TaskNumber, @StartTime, @ErrorMsg;

        THROW;
    END CATCH
END
GO

GRANT EXECUTE ON dbo.usp_MaintenanceSnapshot_Run TO [reporting_svc];
GO

-- 3. Point the job step at the wrapper ------------------------------------
USE [msdb];
GO

DECLARE @JobName sysname = N'Nightly Annual Safety Refresh';   -- EDIT if renamed
DECLARE @JobID   uniqueidentifier;
DECLARE @StepID  int;

SELECT @JobID = job_id FROM dbo.sysjobs WHERE name = @JobName;

SELECT @StepID = step_id
FROM dbo.sysjobsteps
WHERE job_id = @JobID
  AND command LIKE N'%usp_MaintenanceSnapshot_Capture%';

IF @JobID IS NULL
    RAISERROR(N'Job "%s" not found - set @JobName.', 16, 1, @JobName);
ELSE IF @StepID IS NULL
    PRINT N'No step calls usp_MaintenanceSnapshot_Capture directly (already using the wrapper, or script 28 not run).';
ELSE
BEGIN
    EXEC dbo.sp_update_jobstep
        @job_id        = @JobID,
        @step_id       = @StepID,
        @database_name = N'DBA',
        @command       = N'EXEC dbo.usp_MaintenanceSnapshot_Run;';
    PRINT N'Step ' + CAST(@StepID AS nvarchar(10)) + N' now runs usp_MaintenanceSnapshot_Run.';
END

SELECT S.step_id, S.step_name, S.database_name, S.command
FROM dbo.sysjobsteps S
WHERE S.job_id = @JobID
ORDER BY S.step_id;
GO
