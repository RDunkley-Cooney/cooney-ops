CREATE PROCEDURE dbo.usp_Ontario511FeedStatus
    @Feed varchar(30), @Status varchar(10), @Rows int = NULL, @Message nvarchar(1000) = NULL, @ExpectedEveryMin int = NULL
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Now datetime = GETDATE();
    IF NOT EXISTS (SELECT 1 FROM dbo.Ontario511Feed WHERE Feed = @Feed)
        INSERT INTO dbo.Ontario511Feed (Feed) VALUES (@Feed);
    UPDATE dbo.Ontario511Feed
    SET LastAttemptAt = @Now,
        LastSuccessAt = CASE WHEN @Status IN ('OK', 'WARNING') THEN @Now ELSE LastSuccessAt END,
        LastRows = CASE WHEN @Status IN ('OK', 'WARNING') THEN @Rows ELSE LastRows END,
        LastStatus = @Status, LastMessage = LEFT(@Message, 1000),
        ExpectedEveryMin = ISNULL(@ExpectedEveryMin, ExpectedEveryMin)
    WHERE Feed = @Feed;
END
GO
