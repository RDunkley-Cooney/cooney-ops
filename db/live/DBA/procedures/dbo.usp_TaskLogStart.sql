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
