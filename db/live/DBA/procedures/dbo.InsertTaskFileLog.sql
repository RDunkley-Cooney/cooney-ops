CREATE PROCEDURE dbo.InsertTaskFileLog
    @TaskNumber     INT,
    @ServerName     VARCHAR(100),
    @IPAddress      VARCHAR(50),
    @LogMessage     NVARCHAR(4000),
    @FileName       NVARCHAR(260),
    @FilePath       NVARCHAR(400),
    @FileDate       DATETIME,                 -- arrival time; stored as its date
    @FileSizeBytes  BIGINT       = NULL,
    @FileType       VARCHAR(10)  = NULL,
    @LogDateTime    DATETIME     = NULL,      -- back-fill: the arrival time (default: now)
    @SkipIfLogged   BIT          = 0,         -- back-fill: skip a file already logged
    @Inserted       BIT          = NULL OUTPUT
AS
BEGIN
    SET NOCOUNT ON;
    SET @Inserted = 0;

    IF @SkipIfLogged = 1 AND EXISTS (SELECT 1 FROM dbo.TaskExecutionLog
                                     WHERE TaskNumber = @TaskNumber AND FilePath = @FilePath)
        RETURN;

    -- the message cut to the LogMessage column's size, so a long one can't fail (Msg 8152)
    DECLARE @MsgLen int;
    SELECT @MsgLen = CASE WHEN c.max_length = -1 THEN 4000 WHEN t.name IN ('nvarchar', 'nchar') THEN c.max_length / 2 ELSE c.max_length END
    FROM sys.columns AS c JOIN sys.types AS t ON t.user_type_id = c.user_type_id
    WHERE c.object_id = OBJECT_ID('dbo.TaskExecutionLog') AND c.name = 'LogMessage';
    IF @MsgLen IS NOT NULL AND LEN(@LogMessage) > @MsgLen
        SET @LogMessage = LEFT(@LogMessage, @MsgLen - 3) + N'...';

    -- same route as every other log line (sets LogDateTime, ServerName ...), then the file columns
    DECLARE @NewId NUMERIC(38, 0);
    EXEC dbo.InsertTaskExecutionLog @TaskNumber, @ServerName, @IPAddress, 'INFO', @LogMessage;
    SET @NewId = @@IDENTITY;
    IF @NewId IS NULL
    BEGIN
        RAISERROR('InsertTaskFileLog: no identity returned from InsertTaskExecutionLog.', 16, 1);
        RETURN;
    END

    UPDATE dbo.TaskExecutionLog
    SET    FileName      = @FileName,
           FilePath      = @FilePath,
           FileDate      = CAST(@FileDate AS DATE),
           FileSizeBytes = @FileSizeBytes,
           FileType      = LOWER(@FileType),
           LogDateTime   = COALESCE(@LogDateTime, LogDateTime)
    WHERE  $IDENTITY = @NewId;

    SET @Inserted = 1;
END
GO
