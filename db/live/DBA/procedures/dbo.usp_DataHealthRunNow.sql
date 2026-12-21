CREATE PROCEDURE dbo.usp_DataHealthRunNow
    @CheckID varchar(40) = NULL,        -- NULL = every enabled check
    @Feeds   bit = 1                    -- 1 = refresh the feed deliveries first (what the hourly job does)
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @start datetime = GETDATE(), @lock int, @msg nvarchar(400), @checks int, @open int;

    EXEC @lock = sp_getapplock @Resource = 'DataHealthRunNow', @LockMode = 'Exclusive', @LockOwner = 'Session', @LockTimeout = 0;
    IF @lock < 0
    BEGIN
        SELECT CAST('Busy' AS varchar(10)) AS Status, @start AS StartedAt, 0 AS Seconds, 0 AS ChecksRun,
               CAST(NULL AS int) AS OpenProblems, N'A run started from the page is still going. Try again in a minute.' AS Message;
        RETURN;
    END

    BEGIN TRY
        IF @CheckID IS NOT NULL AND NOT EXISTS (SELECT 1 FROM dbo.DataHealthCheck WHERE CheckID = @CheckID)
            RAISERROR('No Data Health check with that CheckID.', 16, 1);

        IF @Feeds = 1 AND OBJECT_ID('dbo.usp_FeedDeliveryRefresh', 'P') IS NOT NULL
            EXEC dbo.usp_FeedDeliveryRefresh;
        IF @CheckID IS NULL EXEC dbo.usp_DataHealthRun;
        ELSE EXEC dbo.usp_DataHealthRun @CheckID = @CheckID;

        SELECT @checks = COUNT(DISTINCT CheckID) FROM dbo.DataHealthRun WHERE RunAt >= @start;
        SELECT @open = COUNT(*) FROM dbo.DataHealthException WHERE IsOpen = 1 AND (@CheckID IS NULL OR CheckID = @CheckID);
        EXEC sp_releaseapplock @Resource = 'DataHealthRunNow', @LockOwner = 'Session';
        SELECT CAST('Done' AS varchar(10)) AS Status, @start AS StartedAt, DATEDIFF(second, @start, GETDATE()) AS Seconds,
               @checks AS ChecksRun, @open AS OpenProblems,
               CAST(N'Checks run' + CASE WHEN @Feeds = 1 THEN N' (feeds refreshed first)' ELSE N'' END AS nvarchar(400)) AS Message;
    END TRY
    BEGIN CATCH
        SET @msg = ERROR_MESSAGE();
        EXEC sp_releaseapplock @Resource = 'DataHealthRunNow', @LockOwner = 'Session';
        SELECT CAST('Failed' AS varchar(10)) AS Status, @start AS StartedAt, DATEDIFF(second, @start, GETDATE()) AS Seconds,
               0 AS ChecksRun, CAST(NULL AS int) AS OpenProblems, @msg AS Message;
    END CATCH
END
GO
