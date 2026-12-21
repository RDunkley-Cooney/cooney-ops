/*
    Task-table logging for the TMT export jobs. Run on CnySQL1 in DBA, once,
    BEFORE re-running scripts 09, 12, 14, 17, 20 and 22.

    The Clarity / Degama backup tasks log to the shared Task tables through
    these existing procedures (see the Degama summary):
        InsertTaskDetailRecord   'Start Task' / 'End Task' rows (TaskDetails)
        InsertTaskExecutionLog   every log line (TaskExecutionLog)
        UpdateTaskHeaderStatus   the run result (TaskHeader)
    The refresh procs now log the same way, through four small wrappers created
    here. A logging failure NEVER stops or fails a refresh (same rule as the
    backup scripts); use usp_TaskLogSelfTest to see a logging error out loud.

    ASSUMPTIONS TO CHECK
      * The three Task procedures exist in THIS database (DBA on CnySQL1). If
        they live on another server, tell me and I will change the wrappers.
      * Parameters are passed by position, in the order listed in the Degama
        summary. The self test will show an error if that is wrong.
      * Each task number below has a TaskHeader row (script 26) before it runs.

    Task numbers (1, 2, 5, 6, 7 are taken by the cleanup and backup tasks):
        8  AnnualSafety            9  AnnualSafetyHistory     10 PMDue
        11 PMHistory               12 OpenWorkOrders          13 TrailerAssetInfo
*/

USE [DBA];
GO

-- the Agent job runs as reporting_svc
GRANT EXECUTE ON dbo.InsertTaskDetailRecord TO [reporting_svc];
GRANT EXECUTE ON dbo.InsertTaskExecutionLog TO [reporting_svc];
GRANT EXECUTE ON dbo.UpdateTaskHeaderStatus TO [reporting_svc];
GO

IF OBJECT_ID('dbo.usp_TaskLogStart', 'P')  IS NOT NULL DROP PROCEDURE dbo.usp_TaskLogStart;
IF OBJECT_ID('dbo.usp_TaskLog', 'P')       IS NOT NULL DROP PROCEDURE dbo.usp_TaskLog;
IF OBJECT_ID('dbo.usp_TaskLogEnd', 'P')    IS NOT NULL DROP PROCEDURE dbo.usp_TaskLogEnd;
IF OBJECT_ID('dbo.usp_TaskLogFailed', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_TaskLogFailed;
IF OBJECT_ID('dbo.usp_TaskLogSelfTest', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_TaskLogSelfTest;
GO

-- 'Start Task' (Duration 0)
CREATE PROCEDURE dbo.usp_TaskLogStart
    @TaskNumber int,
    @Description varchar(200) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    BEGIN TRY
        DECLARE @Server varchar(100) = CAST(SERVERPROPERTY('MachineName') AS varchar(100));
        DECLARE @IP varchar(50) = ISNULL((SELECT local_net_address FROM sys.dm_exec_connections WHERE session_id = @@SPID), '');
        EXEC dbo.InsertTaskDetailRecord @TaskNumber, @Server, @IP, 'Start Task', '0', @Description;
    END TRY
    BEGIN CATCH
    END CATCH
END
GO

-- one log line (Level: INFO / WARNING / ERROR)
CREATE PROCEDURE dbo.usp_TaskLog
    @TaskNumber int,
    @Level varchar(10),
    @Message nvarchar(4000)
AS
BEGIN
    SET NOCOUNT ON;
    BEGIN TRY
        DECLARE @Server varchar(100) = CAST(SERVERPROPERTY('MachineName') AS varchar(100));
        DECLARE @IP varchar(50) = ISNULL((SELECT local_net_address FROM sys.dm_exec_connections WHERE session_id = @@SPID), '');
        EXEC dbo.InsertTaskExecutionLog @TaskNumber, @Server, @IP, @Level, @Message;
    END TRY
    BEGIN CATCH
    END CATCH
END
GO

-- 'End Task' (Duration hh:mm:ss.cc) + TaskHeader status
CREATE PROCEDURE dbo.usp_TaskLogEnd
    @TaskNumber int,
    @Started datetime2,
    @Status varchar(10),            -- OK / WARNING / FAILED
    @Message nvarchar(4000),
    @Description varchar(200) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Server varchar(100) = CAST(SERVERPROPERTY('MachineName') AS varchar(100));
    DECLARE @IP varchar(50) = ISNULL((SELECT local_net_address FROM sys.dm_exec_connections WHERE session_id = @@SPID), '');
    DECLARE @ms int = DATEDIFF(millisecond, @Started, SYSDATETIME());
    DECLARE @Duration varchar(11) = CONVERT(char(8), DATEADD(millisecond, @ms, CAST('00:00:00' AS time(3))), 108)
                                  + '.' + RIGHT('0' + CAST((@ms % 1000) / 10 AS varchar(2)), 2);
    DECLARE @RunStamp varchar(19) = CONVERT(varchar(19), @Started, 126);   -- yyyy-MM-ddTHH:mm:ss

    BEGIN TRY
        EXEC dbo.InsertTaskDetailRecord @TaskNumber, @Server, @IP, 'End Task', @Duration, @Description;
    END TRY
    BEGIN CATCH
    END CATCH

    BEGIN TRY
        EXEC dbo.UpdateTaskHeaderStatus @TaskNumber, @Status, @Message, NULL, NULL, NULL, @RunStamp;
    END TRY
    BEGIN CATCH
    END CATCH
END
GO

-- unexpected error: log it and set the header to FAILED; no 'End Task' (same as the backup scripts)
CREATE PROCEDURE dbo.usp_TaskLogFailed
    @TaskNumber int,
    @Started datetime2,
    @Message nvarchar(4000)
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Msg nvarchar(4000) = LEFT(N'TASK FAILED: ' + ISNULL(@Message, N''), 4000);
    DECLARE @RunStamp varchar(19) = CONVERT(varchar(19), @Started, 126);

    EXEC dbo.usp_TaskLog @TaskNumber, 'ERROR', @Msg;

    BEGIN TRY
        EXEC dbo.UpdateTaskHeaderStatus @TaskNumber, 'FAILED', @Msg, NULL, NULL, NULL, @RunStamp;
    END TRY
    BEGIN CATCH
    END CATCH
END
GO

-- Shows logging errors instead of swallowing them. Run it for a task number
-- that has a TaskHeader row:   EXEC dbo.usp_TaskLogSelfTest @TaskNumber = 8;
CREATE PROCEDURE dbo.usp_TaskLogSelfTest
    @TaskNumber int
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Server varchar(100) = CAST(SERVERPROPERTY('MachineName') AS varchar(100));
    DECLARE @IP varchar(50) = ISNULL((SELECT local_net_address FROM sys.dm_exec_connections WHERE session_id = @@SPID), '');
    DECLARE @RunStamp varchar(19) = CONVERT(varchar(19), SYSDATETIME(), 126);

    EXEC dbo.InsertTaskDetailRecord @TaskNumber, @Server, @IP, 'Start Task', '0', 'Logging self test';
    EXEC dbo.InsertTaskExecutionLog @TaskNumber, @Server, @IP, 'INFO', 'Logging self test';
    EXEC dbo.InsertTaskDetailRecord @TaskNumber, @Server, @IP, 'End Task', '00:00:00.01', 'Logging self test';
    EXEC dbo.UpdateTaskHeaderStatus @TaskNumber, 'OK', 'Logging self test', NULL, NULL, NULL, @RunStamp;
    PRINT 'Self test finished with no errors.';
END
GO

GRANT EXECUTE ON dbo.usp_TaskLogStart  TO [reporting_svc];
GRANT EXECUTE ON dbo.usp_TaskLog       TO [reporting_svc];
GRANT EXECUTE ON dbo.usp_TaskLogEnd    TO [reporting_svc];
GRANT EXECUTE ON dbo.usp_TaskLogFailed TO [reporting_svc];
GO
