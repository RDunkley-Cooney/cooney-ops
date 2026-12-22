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
