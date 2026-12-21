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
