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
