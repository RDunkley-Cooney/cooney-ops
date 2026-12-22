CREATE PROCEDURE dbo.InsertTaskExecutionLog
    @TaskNumber       INT,
    @ServerName       VARCHAR(100),
    @ServerIPAddress  VARCHAR(50),
    @LogLevel         VARCHAR(20),
    @LogMessage       VARCHAR(2000)
AS
BEGIN
    SET NOCOUNT ON;

    INSERT INTO dbo.TaskExecutionLog
    (
        TaskNumber,
        ServerName,
        ServerIPAddress,
        LogDateTime,
        LogLevel,
        LogMessage
    )
    VALUES
    (
        @TaskNumber,
        @ServerName,
        @ServerIPAddress,
        GETDATE(),
        @LogLevel,
        @LogMessage
    );
END
GO
