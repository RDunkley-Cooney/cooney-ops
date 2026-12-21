CREATE PROCEDURE dbo.usp_FeedStatusRunNow
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @start datetime = GETDATE(), @lock int, @msg nvarchar(400), @feeds int, @issues int;

    EXEC @lock = sp_getapplock @Resource = 'FeedStatusRunNow', @LockMode = 'Exclusive', @LockOwner = 'Session', @LockTimeout = 0;
    IF @lock < 0
    BEGIN
        SELECT CAST('Busy' AS varchar(10)) AS Status, @start AS StartedAt, 0 AS Seconds, CAST(NULL AS int) AS FeedsChecked,
               CAST(N'A feed refresh started from the page is still going. Try again in a minute.' AS nvarchar(400)) AS Message;
        RETURN;
    END
    -- "Run checks now" refreshes the feeds as well: don't start a second refresh beside it
    IF APPLOCK_TEST('public', 'DataHealthRunNow', 'Exclusive', 'Session') = 0
    BEGIN
        EXEC sp_releaseapplock @Resource = 'FeedStatusRunNow', @LockOwner = 'Session';
        SELECT CAST('Busy' AS varchar(10)) AS Status, @start AS StartedAt, 0 AS Seconds, CAST(NULL AS int) AS FeedsChecked,
               CAST(N'"Run checks now" is running and refreshes the feeds too. Try again in a minute.' AS nvarchar(400)) AS Message;
        RETURN;
    END

    BEGIN TRY
        IF OBJECT_ID('dbo.usp_FeedDeliveryRefresh', 'P') IS NULL
            RAISERROR('dbo.usp_FeedDeliveryRefresh is not installed (checks/feed-deliveries/sql/01_FeedDelivery.sql).', 16, 1);

        EXEC dbo.usp_FeedDeliveryRefresh;          -- ends with usp_FeedLastSeenRefresh (FeedLastSeen, CalculatedAt)

        SELECT @feeds  = COUNT(*) FROM dbo.FeedLastSeen WHERE CalculatedAt >= @start;
        SELECT @issues = COUNT(*) FROM dbo.vFeedLastSeen WHERE Active = 1 AND Health IN ('Failed', 'Overdue', 'Behind');
        EXEC sp_releaseapplock @Resource = 'FeedStatusRunNow', @LockOwner = 'Session';
        SELECT CAST('Done' AS varchar(10)) AS Status, @start AS StartedAt, DATEDIFF(second, @start, GETDATE()) AS Seconds,
               @feeds AS FeedsChecked,
               CAST(N'Feed status recalculated: ' + CAST(@feeds AS nvarchar(10)) + N' feed(s), '
                    + CASE WHEN @issues = 0 THEN N'none Failed, Overdue or Behind'
                           ELSE CAST(@issues AS nvarchar(10)) + N' Failed, Overdue or Behind' END AS nvarchar(400)) AS Message;
    END TRY
    BEGIN CATCH
        SET @msg = ERROR_MESSAGE();
        IF XACT_STATE() <> 0 ROLLBACK TRANSACTION;
        EXEC sp_releaseapplock @Resource = 'FeedStatusRunNow', @LockOwner = 'Session';
        SELECT CAST('Failed' AS varchar(10)) AS Status, @start AS StartedAt, DATEDIFF(second, @start, GETDATE()) AS Seconds,
               CAST(NULL AS int) AS FeedsChecked, CAST(@msg AS nvarchar(400)) AS Message;
    END CATCH
END
GO
