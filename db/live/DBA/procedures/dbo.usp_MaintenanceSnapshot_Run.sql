CREATE PROCEDURE dbo.usp_MaintenanceSnapshot_Run
AS
BEGIN
    SET NOCOUNT ON;

    DECLARE @StartTime  datetime2 = SYSDATETIME();
    DECLARE @TaskNumber int = 20;      -- Task tables: see part 1
    DECLARE @TaskMsg    nvarchar(4000);
    DECLARE @ErrorMsg   nvarchar(max);

    EXEC dbo.usp_TaskLogStart @TaskNumber, 'Maintenance Snapshot';

    BEGIN TRY
        EXEC dbo.usp_MaintenanceSnapshot_Capture;

        SET @TaskMsg = 'Maintenance snapshot captured.';
        EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;
        EXEC dbo.usp_TaskLogEnd @TaskNumber, @StartTime, 'OK', @TaskMsg, 'Maintenance Snapshot';
    END TRY
    BEGIN CATCH
        IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;

        SET @ErrorMsg = ERROR_MESSAGE();
        EXEC dbo.usp_TaskLogFailed @TaskNumber, @StartTime, @ErrorMsg;

        THROW;
    END CATCH
END
GO
