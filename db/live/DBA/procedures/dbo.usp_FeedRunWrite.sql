CREATE PROCEDURE dbo.usp_FeedRunWrite
    @TaskNumber     int,
    @ServerName     varchar(100)    = NULL,
    @RunGroupID     varchar(40)     = NULL,
    @SourceType     varchar(10)     = 'File',
    @ItemName       nvarchar(260),
    @StartedAt      datetime        = NULL,
    @Result         varchar(12),
    @Detail         nvarchar(1000)  = NULL,
    @RowsReceived   int             = NULL,
    @RowsInserted   int             = NULL,
    @RowsUpdated    int             = NULL,
    @RowsRejected   int             = NULL,
    @RowsDuplicate  int             = NULL,
    @RowsSkipped    int             = NULL,
    @FileHash       char(64)        = NULL,
    @FileSizeBytes  bigint          = NULL,
    @FileDate       datetime        = NULL,
    @ArchivePath    nvarchar(400)   = NULL,
    @DataFrom       date            = NULL,
    @DataTo         date            = NULL
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @parent bigint = NULL;
    SET @ItemName = LEFT(@ItemName, 260);
    IF @Detail IS NOT NULL AND LEN(@Detail) > 1000 SET @Detail = LEFT(@Detail, 997) + N'...';
    IF @FileHash IS NOT NULL
        SELECT TOP 1 @parent = RunID FROM dbo.FeedRun
        WHERE TaskNumber = @TaskNumber AND FileHash = @FileHash AND Result = 'Failed' ORDER BY RunID DESC;

    INSERT INTO dbo.FeedRun (RunGroupID, TaskNumber, ServerName, SourceType, ItemName, StartedAt, FinishedAt, RowsReceived, RowsInserted,
                             RowsUpdated, RowsRejected, RowsDuplicate, RowsSkipped, Result, Detail, FileHash, FileSizeBytes, FileDate,
                             ArchivePath, ParentRunID, DataFrom, DataTo)
    VALUES (@RunGroupID, @TaskNumber, @ServerName, ISNULL(@SourceType, 'File'), @ItemName, @StartedAt, GETDATE(), @RowsReceived, @RowsInserted,
            @RowsUpdated, @RowsRejected, @RowsDuplicate, @RowsSkipped, ISNULL(@Result, 'Success'), @Detail, LOWER(@FileHash), @FileSizeBytes,
            @FileDate, @ArchivePath, @parent, @DataFrom, ISNULL(@DataTo, @DataFrom));
    SELECT CAST(SCOPE_IDENTITY() AS bigint) AS RunID;

    DELETE FROM dbo.FeedRun WHERE FinishedAt < DATEADD(year, -2, GETDATE());     -- kept 2 years
    IF OBJECT_ID('dbo.FeedRowException', 'U') IS NOT NULL                          -- 1 year; Open kept until resolved
        DELETE FROM dbo.FeedRowException WHERE DetectedAt < DATEADD(year, -1, GETDATE()) AND ResolutionStatus <> 'Open';
END
GO
