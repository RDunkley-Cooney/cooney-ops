/*
    Platform Science raw purge (2026-11-04): adds a last step to the nightly job
    that deletes PARSED raw availability messages older than 14 days:
        EXEC dbo.usp_PSPurgeRaw @RetainDays = 14;
    Availability events arrive about every 15 minutes per working driver and
    the tables only keep the latest, so their raw copies are not needed for
    long. No other event type is purged.
    Run on CnySQL1 after 14_PS_Availability_Violations_Create.sql. Safe to
    re-run: does nothing if the job already has the step.

    Same method as script 08: the current last step goes on to this one.
    The job runs as reporting_svc, which got EXECUTE on usp_PSPurgeRaw in 14.
    EDIT @JobName if the job on the server has a different name.
*/

USE [msdb];
GO

DECLARE @JobName sysname = N'Nightly Annual Safety Refresh';   -- EDIT if renamed
DECLARE @JobID   uniqueidentifier;
DECLARE @Last    int;

SELECT @JobID = job_id FROM dbo.sysjobs WHERE name = @JobName;

IF @JobID IS NULL
BEGIN
    RAISERROR(N'Job "%s" not found. Set @JobName to the job''s name (see the list below).', 16, 1, @JobName);
    SELECT name AS ExistingJobs FROM dbo.sysjobs ORDER BY name;
    RETURN;
END

IF OBJECT_ID(N'DBA.dbo.usp_PSPurgeRaw', N'P') IS NULL
BEGIN
    RAISERROR(N'DBA.dbo.usp_PSPurgeRaw does not exist yet. Run 14_PS_Availability_Violations_Create.sql first.', 16, 1);
    RETURN;
END

IF EXISTS (SELECT 1 FROM dbo.sysjobsteps
           WHERE job_id = @JobID AND command LIKE N'%usp_PSPurgeRaw%')
BEGIN
    SELECT @Last = step_id FROM dbo.sysjobsteps
    WHERE job_id = @JobID AND command LIKE N'%usp_PSPurgeRaw%';
    EXEC dbo.sp_update_jobstep @job_id = @JobID, @step_id = @Last,
         @command = N'EXEC dbo.usp_PSPurgeRaw @RetainDays = 14;';
    PRINT N'The job already has the Platform Science raw purge step (step ' + CAST(@Last AS nvarchar(10)) + N').';
END
ELSE
BEGIN
    SELECT @Last = MAX(step_id) FROM dbo.sysjobsteps WHERE job_id = @JobID;

    -- the step that used to be last now continues to the new one
    EXEC dbo.sp_update_jobstep
        @job_id            = @JobID,
        @step_id           = @Last,
        @on_success_action = 3;      -- go to the next step

    SET @Last = @Last + 1;

    EXEC dbo.sp_add_jobstep
        @job_id             = @JobID,
        @step_name          = N'Platform Science Raw Purge',
        @step_id            = @Last,
        @subsystem          = N'TSQL',
        @database_name      = N'DBA',
        @command            = N'EXEC dbo.usp_PSPurgeRaw @RetainDays = 14;',
        @on_success_action  = 1,     -- quit the job reporting success
        @on_fail_action     = 2,     -- quit the job reporting failure
        @retry_attempts     = 1,
        @retry_interval     = 5;

    PRINT N'Added step ' + CAST(@Last AS nvarchar(10)) + N': Platform Science Raw Purge.';
END

-- The job's steps, in order (the last one should be the raw purge)
SELECT S.step_id, S.step_name, S.command,
       CASE S.on_success_action WHEN 1 THEN 'Quit (success)' WHEN 3 THEN 'Next step'
            ELSE CAST(S.on_success_action AS varchar(10)) END AS OnSuccess
FROM dbo.sysjobsteps S
WHERE S.job_id = @JobID
ORDER BY S.step_id;
GO
