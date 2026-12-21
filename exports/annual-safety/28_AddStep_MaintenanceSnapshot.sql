/*
    Adds a last step to the maintenance refresh job:
        EXEC dbo.usp_MaintenanceSnapshot_Capture;
    Run on CnySQL1. Safe to re-run: does nothing if the job already has a
    step that runs it.

    Adds to the job as it is now (does not recreate it, so any schedule or
    step changes made on the server are kept): the current last step is
    set to "go to the next step" on success, and the snapshot step is
    added after it. It runs after all the refreshes, so it captures the
    freshly loaded data. If the snapshot fails, the job reports failure;
    the refreshed tables are already loaded by then.

    Needs: dbo.usp_MaintenanceSnapshot_Capture in DBA. The job runs as
    reporting_svc, which gets EXECUTE on it at the bottom.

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

IF OBJECT_ID(N'DBA.dbo.usp_MaintenanceSnapshot_Capture', N'P') IS NULL
BEGIN
    RAISERROR(N'DBA.dbo.usp_MaintenanceSnapshot_Capture does not exist yet. Create it first, then re-run this script.', 16, 1);
    RETURN;
END

IF EXISTS (SELECT 1 FROM dbo.sysjobsteps
           WHERE job_id = @JobID AND command LIKE N'%usp_MaintenanceSnapshot%')   -- _Capture or the script 29 wrapper _Run
BEGIN
    PRINT N'The job already has a step that runs usp_MaintenanceSnapshot_Capture - nothing changed.';
END
ELSE
BEGIN
    SELECT @Last = MAX(step_id) FROM dbo.sysjobsteps WHERE job_id = @JobID;

    -- the step that used to be last now continues to the snapshot
    EXEC dbo.sp_update_jobstep
        @job_id            = @JobID,
        @step_id           = @Last,
        @on_success_action = 3;      -- go to the next step

    SET @Last = @Last + 1;

    EXEC dbo.sp_add_jobstep
        @job_id             = @JobID,
        @step_name          = N'Capture Maintenance Snapshot',
        @step_id            = @Last,
        @subsystem          = N'TSQL',
        @database_name      = N'DBA',
        @command            = N'EXEC dbo.usp_MaintenanceSnapshot_Capture;',
        @on_success_action  = 1,     -- quit the job reporting success
        @on_fail_action     = 2,     -- quit the job reporting failure
        @retry_attempts     = 1,
        @retry_interval     = 5;

    PRINT N'Added step ' + CAST(@Last AS nvarchar(10)) + N': Capture Maintenance Snapshot.';
END

-- The job's steps, in order (the last one should be the snapshot)
SELECT S.step_id, S.step_name, S.command,
       CASE S.on_success_action WHEN 1 THEN 'Quit (success)' WHEN 3 THEN 'Next step'
            ELSE CAST(S.on_success_action AS varchar(10)) END AS OnSuccess
FROM dbo.sysjobsteps S
WHERE S.job_id = @JobID
ORDER BY S.step_id;
GO

USE [DBA];
GO

IF OBJECT_ID(N'dbo.usp_MaintenanceSnapshot_Capture', N'P') IS NOT NULL
    GRANT EXECUTE ON dbo.usp_MaintenanceSnapshot_Capture TO [reporting_svc];
GO
