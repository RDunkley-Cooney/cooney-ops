CREATE PROCEDURE dbo.usp_FeedRowExceptionResolve
    @ExceptionID    bigint,
    @Status         varchar(10),            -- Open / Reviewed / Corrected / Ignored
    @Note           nvarchar(1000) = NULL,
    @User           nvarchar(100)  = NULL
AS
BEGIN
    SET NOCOUNT ON;
    SET @Status = LTRIM(RTRIM(@Status));
    IF @Status IS NULL OR @Status NOT IN ('Open', 'Reviewed', 'Corrected', 'Ignored')
    BEGIN
        RAISERROR('Status must be Open, Reviewed, Corrected or Ignored.', 16, 1);
        RETURN;
    END
    IF NOT EXISTS (SELECT 1 FROM dbo.FeedRowException WHERE ExceptionID = @ExceptionID)
    BEGIN
        RAISERROR('Exception %I64d not found (it may have been purged).', 16, 1, @ExceptionID);
        RETURN;
    END
    UPDATE dbo.FeedRowException
    SET ResolutionStatus = @Status,
        ResolutionNote   = NULLIF(LTRIM(RTRIM(@Note)), N''),
        ResolvedBy       = CASE WHEN @Status = 'Open' THEN NULL ELSE @User END,
        ResolvedAt       = CASE WHEN @Status = 'Open' THEN NULL ELSE GETDATE() END
    WHERE ExceptionID = @ExceptionID;
    SELECT * FROM dbo.vFeedRowException WHERE ExceptionID = @ExceptionID;      -- the row as saved
END
GO
