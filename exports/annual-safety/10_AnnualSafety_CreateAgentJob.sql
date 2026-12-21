/*
    Annual Safety Due report -- step 4 of 4. Run on CnySQL1.

    Nightly SQL Agent job calling dbo.usp_RefreshAnnualSafety, owned by
    reporting_svc (same account as the OrdersReporting job).

    *** SCHEDULE: set to 5:30 AM as a placeholder. The TMT integration tables
    are rebuilt during the day (INTEGRATION_PMDUE rows were stamped 09:30 on
    one check and 13:30 on another), so a nightly load shows the figures as of
    the last rebuild before it runs. Move @active_start_time if you want
    different timing. ***
*/

USE msdb;
GO

IF EXISTS (SELECT 1 FROM msdb.dbo.sysjobs WHERE name = N'Nightly Annual Safety Refresh')
BEGIN
    EXEC msdb.dbo.sp_delete_job @job_name = N'Nightly Annual Safety Refresh';
END
GO

EXEC msdb.dbo.sp_add_job
    @job_name              = N'Nightly Annual Safety Refresh',
    @enabled               = 1,
    @description           = N'Truncates and reloads dbo.AnnualSafety from TMWAMS (TMT) directly (TMWAMS is on the same server).',
    @start_step_id         = 1,
    @notify_level_eventlog = 2,
    @owner_login_name      = N'reporting_svc';
GO

EXEC msdb.dbo.sp_add_jobstep
    @job_name           = N'Nightly Annual Safety Refresh',
    @step_name          = N'Refresh AnnualSafety',
    @step_id            = 1,
    @subsystem          = N'TSQL',
    @database_name      = N'DBA',
    @command            = N'EXEC dbo.usp_RefreshAnnualSafety;',
    @on_success_action  = 3,   -- go to the next step (history)
    @on_fail_action     = 2,   -- quit the job reporting failure
    @retry_attempts     = 1,
    @retry_interval     = 5;
GO

EXEC msdb.dbo.sp_add_jobstep
    @job_name           = N'Nightly Annual Safety Refresh',
    @step_name          = N'Refresh AnnualSafetyHistory',
    @step_id            = 2,
    @subsystem          = N'TSQL',
    @database_name      = N'DBA',
    @command            = N'EXEC dbo.usp_RefreshAnnualSafetyHistory;',
    @on_success_action  = 3,   -- go to the next step (trailer asset info)
    @on_fail_action     = 2,
    @retry_attempts     = 1,
    @retry_interval     = 5;
GO

-- Step 3 only works once scripts 13 and 14 have been run. If you are not
-- using TrailerAssetInfo yet, delete this block and set step 2 above back to
-- @on_success_action = 1.
EXEC msdb.dbo.sp_add_jobstep
    @job_name           = N'Nightly Annual Safety Refresh',
    @step_name          = N'Refresh TrailerAssetInfo',
    @step_id            = 3,
    @subsystem          = N'TSQL',
    @database_name      = N'DBA',
    @command            = N'EXEC dbo.usp_RefreshTrailerAssetInfo;',
    @on_success_action  = 3,   -- go to the next step (PMDue)
    @on_fail_action     = 2,
    @retry_attempts     = 1,
    @retry_interval     = 5;
GO

-- Step 4 needs scripts 16 and 17. Without them, delete this block and set
-- step 3 back to @on_success_action = 1.
EXEC msdb.dbo.sp_add_jobstep
    @job_name           = N'Nightly Annual Safety Refresh',
    @step_name          = N'Refresh PMDue',
    @step_id            = 4,
    @subsystem          = N'TSQL',
    @database_name      = N'DBA',
    @command            = N'EXEC dbo.usp_RefreshPMDue;',
    @on_success_action  = 3,   -- go to the next step (open work orders)
    @on_fail_action     = 2,
    @retry_attempts     = 1,
    @retry_interval     = 5;
GO

-- Step 5 needs scripts 19 and 20. Without them, delete this block and set
-- step 4 back to @on_success_action = 1.
EXEC msdb.dbo.sp_add_jobstep
    @job_name           = N'Nightly Annual Safety Refresh',
    @step_name          = N'Refresh OpenWorkOrders',
    @step_id            = 5,
    @subsystem          = N'TSQL',
    @database_name      = N'DBA',
    @command            = N'EXEC dbo.usp_RefreshOpenWorkOrders;',
    @on_success_action  = 3,   -- go to the next step (PM history)
    @on_fail_action     = 2,
    @retry_attempts     = 1,
    @retry_interval     = 5;
GO

-- Step 6 needs scripts 21 and 22. Without them, delete this block and set
-- step 5 back to @on_success_action = 1.
EXEC msdb.dbo.sp_add_jobstep
    @job_name           = N'Nightly Annual Safety Refresh',
    @step_name          = N'Refresh PMHistory',
    @step_id            = 6,
    @subsystem          = N'TSQL',
    @database_name      = N'DBA',
    @command            = N'EXEC dbo.usp_RefreshPMHistory;',
    @on_success_action  = 3,   -- go to the next step (maintenance snapshot)
    @on_fail_action     = 2,
    @retry_attempts     = 1,
    @retry_interval     = 5;
GO

-- Step 7 (added 2026-10-14): snapshot after all the refreshes. Needs
-- dbo.usp_MaintenanceSnapshot_Capture (with EXECUTE for reporting_svc). Without
-- it, delete this block and set step 6 back to @on_success_action = 1.
-- On an existing job, use script 28 instead of re-running this script.
-- Runs the script 29 wrapper (Task 20 logging), which calls the capture proc.
EXEC msdb.dbo.sp_add_jobstep
    @job_name           = N'Nightly Annual Safety Refresh',
    @step_name          = N'Capture Maintenance Snapshot',
    @step_id            = 7,
    @subsystem          = N'TSQL',
    @database_name      = N'DBA',
    @command            = N'EXEC dbo.usp_MaintenanceSnapshot_Run;',
    @on_success_action  = 1,
    @on_fail_action     = 2,
    @retry_attempts     = 1,
    @retry_interval     = 5;
GO

EXEC msdb.dbo.sp_add_jobserver
    @job_name    = N'Nightly Annual Safety Refresh',
    @server_name = N'(local)';
GO

EXEC msdb.dbo.sp_add_schedule
    @schedule_name      = N'Nightly AnnualSafety 5:30AM',
    @freq_type          = 4,       -- daily
    @freq_interval      = 1,
    @active_start_time  = 053000;  -- placeholder, see note above
GO

EXEC msdb.dbo.sp_attach_schedule
    @job_name      = N'Nightly Annual Safety Refresh',
    @schedule_name = N'Nightly AnnualSafety 5:30AM';
GO
