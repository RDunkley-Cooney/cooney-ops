CREATE PROCEDURE dbo.UpsertTaskExecutionFile
    @TaskNumber     INT,
    @ServerName     VARCHAR(100),
    @IPAddress      VARCHAR(50),
    @FileName       NVARCHAR(260),
    @FilePath       NVARCHAR(400),
    @FileDate       DATE,
    @FileSizeBytes  BIGINT,
    @FileType       VARCHAR(10),
    @RunStamp       DATETIME,
    @IsNew          BIT = NULL OUTPUT            -- 1 = new row, 0 = existing row updated
AS
BEGIN
    SET NOCOUNT ON;
    SET @IsNew = 0;

    IF EXISTS (SELECT 1 FROM dbo.TaskExecutionLog
               WHERE FileName = @FileName AND FilePath = @FilePath)
    BEGIN
        UPDATE dbo.TaskExecutionLog
        SET    FileOnDisk      = 'Active',
               FileSizeBytes   = @FileSizeBytes,
               FileDate        = @FileDate,
               FileLastChecked = @RunStamp
        WHERE  FileName = @FileName
          AND  FilePath = @FilePath;
        RETURN;
    END

    DECLARE @Msg NVARCHAR(500);
    DECLARE @NewId NUMERIC(38, 0);

    SET @Msg = N'Backup file recorded: ' + @FileName;

    EXEC dbo.InsertTaskExecutionLog @TaskNumber, @ServerName, @IPAddress, 'INFO', @Msg;

    SET @NewId = @@IDENTITY;

    IF @NewId IS NULL
    BEGIN
        RAISERROR('UpsertTaskExecutionFile: no identity returned from InsertTaskExecutionLog.', 16, 1);
        RETURN;
    END

    SET @IsNew = 1;

    UPDATE dbo.TaskExecutionLog
    SET    FileName        = @FileName,
           FilePath        = @FilePath,
           FileDate        = @FileDate,
           FileSizeBytes   = @FileSizeBytes,
           FileType        = @FileType,
           FileOnDisk      = 'Active',
           FileLastChecked = @RunStamp
    WHERE  $IDENTITY = @NewId;
END
GO
