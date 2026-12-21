/*
    Adds "Refresh OrderLegs" as the last step of the Orders job. Run on
    CnySQL1. Safe to re-run (skips if a step already runs usp_RefreshOrderLegs).
    Keeps the job as it is on the server; the current last step is set to go
    on to the new one when it succeeds. EDIT @JobName if the job was renamed.
*/

USE [msdb];
GO

DECLARE @JobName sysname = N'Nightly OrdersReporting Refresh';   -- EDIT if renamed
DECLARE @JobID   uniqueidentifier;
DECLARE @Last    int;

SELECT @JobID = job_id FROM dbo.sysjobs WHERE name = @JobName;

IF @JobID IS NULL
BEGIN
    RAISERROR(N'Job "%s" not found. Set @JobName (see the list below).', 16, 1, @JobName);
    SELECT name AS ExistingJobs FROM dbo.sysjobs ORDER BY name;
    RETURN;
END

IF EXISTS (SELECT 1 FROM dbo.sysjobsteps WHERE job_id = @JobID AND command LIKE N'%usp_RefreshOrderLegs%')
    PRINT N'The job already runs usp_RefreshOrderLegs - nothing changed.';
ELSE
BEGIN
    SELECT @Last = MAX(step_id) FROM dbo.sysjobsteps WHERE job_id = @JobID;

    EXEC dbo.sp_update_jobstep @job_id = @JobID, @step_id = @Last, @on_success_action = 3;   -- go to the next step

    SET @Last = @Last + 1;
    EXEC dbo.sp_add_jobstep
        @job_id            = @JobID,
        @step_name         = N'Refresh OrderLegs',
        @step_id           = @Last,
        @subsystem         = N'TSQL',
        @database_name     = N'DBA',
        @command           = N'EXEC dbo.usp_RefreshOrderLegs;',
        @on_success_action = 1,
        @on_fail_action    = 2,
        @retry_attempts    = 1,
        @retry_interval    = 5;

    PRINT N'Added step ' + CAST(@Last AS nvarchar(10)) + N': Refresh OrderLegs.';
END

SELECT S.step_id, S.step_name, S.command,
       CASE S.on_success_action WHEN 1 THEN 'Quit (success)' WHEN 3 THEN 'Next step' ELSE CAST(S.on_success_action AS varchar(10)) END AS OnSuccess
FROM dbo.sysjobsteps S WHERE S.job_id = @JobID ORDER BY S.step_id;
GO
