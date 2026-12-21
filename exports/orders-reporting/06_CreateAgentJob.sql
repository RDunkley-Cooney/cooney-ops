/*
    Nightly SQL Agent job, run on CnySQL1, calling dbo.usp_RefreshOrdersReporting.

    Pure T-SQL job step -- no CmdExec, no PowerShell, no external processes,
    so none of the Task-Scheduler/console/OpenSSH issues that affected the
    old Excel pipeline apply here.
*/

USE msdb;
GO

IF EXISTS (SELECT 1 FROM msdb.dbo.sysjobs WHERE name = N'Nightly OrdersReporting Refresh')
BEGIN
    EXEC msdb.dbo.sp_delete_job @job_name = N'Nightly OrdersReporting Refresh';
END
GO

EXEC msdb.dbo.sp_add_job
    @job_name              = N'Nightly OrdersReporting Refresh',
    @enabled                = 1,
    @description            = N'Truncates and reloads dbo.OrdersReporting from SRVSQL via linked server. Replaces the old Export-QueryToExcel.ps1 -> Lamp server pipeline.',
    @start_step_id          = 1,
    @notify_level_eventlog  = 2,
    @owner_login_name       = N'reporting_svc';  -- see 00_ReportingServiceAccount_Create.sql --
                                                  -- the TSQL subsystem runs this step impersonating
                                                  -- the job owner, so reporting_svc doesn't need
                                                  -- sysadmin or a proxy, just the grants that script sets up.
GO

EXEC msdb.dbo.sp_add_jobstep
    @job_name           = N'Nightly OrdersReporting Refresh',
    @step_name          = N'Refresh OrdersReporting',
    @subsystem          = N'TSQL',
    @database_name      = N'DBA',   -- database that holds dbo.OrdersReporting
    @command            = N'EXEC dbo.usp_RefreshOrdersReporting;',
    @on_success_action  = 3,    -- go on to Refresh OrderLegs
    @on_fail_action     = 2,
    @retry_attempts     = 1,
    @retry_interval     = 5;
GO

-- Step 2 (added 2026-10-17): legs, loaded and empty (script 07, Task 22).
-- On an existing job, use script 07b instead of re-running this script.
EXEC msdb.dbo.sp_add_jobstep
    @job_name           = N'Nightly OrdersReporting Refresh',
    @step_name          = N'Refresh OrderLegs',
    @subsystem          = N'TSQL',
    @database_name      = N'DBA',
    @command            = N'EXEC dbo.usp_RefreshOrderLegs;',
    @on_success_action  = 1,
    @on_fail_action     = 2,
    @retry_attempts     = 1,
    @retry_interval     = 5;
GO

EXEC msdb.dbo.sp_add_jobserver
    @job_name    = N'Nightly OrdersReporting Refresh',
    @server_name = N'(local)';
GO

EXEC msdb.dbo.sp_add_schedule
    @schedule_name      = N'Nightly 5AM',
    @freq_type          = 4,       -- daily
    @freq_interval      = 1,
    @active_start_time  = 050000;  -- 05:00:00, same time the old Excel job ran
GO

EXEC msdb.dbo.sp_attach_schedule
    @job_name      = N'Nightly OrdersReporting Refresh',
    @schedule_name = N'Nightly 5AM';
GO
