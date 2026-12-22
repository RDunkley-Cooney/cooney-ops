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
