CREATE PROCEDURE dbo.usp_FeedRowExceptionWrite
    @RunID          bigint,
    @SourceRow      int             = NULL,
    @RecordKey      nvarchar(100)   = NULL,
    @FieldName      nvarchar(100)   = NULL,
    @OriginalValue  nvarchar(max)   = NULL,
    @ErrorCode      varchar(40),
    @ErrorText      nvarchar(400),
    @OriginalLine   nvarchar(max)   = NULL
AS
BEGIN
    SET NOCOUNT ON;
    IF NOT EXISTS (SELECT 1 FROM dbo.FeedRun WHERE RunID = @RunID) RETURN;
    INSERT INTO dbo.FeedRowException (RunID, SourceRow, RecordKey, FieldName, OriginalValue, ErrorCode, ErrorText, OriginalLine)
    VALUES (@RunID, @SourceRow, LEFT(@RecordKey, 100), LEFT(@FieldName, 100), LEFT(@OriginalValue, 400), LEFT(@ErrorCode, 40),
            LEFT(@ErrorText, 400), LEFT(@OriginalLine, 1000));
END
GO
