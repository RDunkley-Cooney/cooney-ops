CREATE PROCEDURE dbo.usp_ProcessOrderGpsStopsQueue
    @MaxRequests int = 20
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    -- a request left Running for over 2 hours (job stopped mid-run) goes back to Pending
    UPDATE dbo.OrderGpsStopsQueue SET Status = 'Pending', StartedAt = NULL
    WHERE Status = 'Running' AND StartedAt < DATEADD(hour, -2, GETDATE());

    DECLARE @n int = 0, @ID int, @Cons varchar(30), @F date, @T date, @Start datetime, @Rows int;
    WHILE @n < @MaxRequests
    BEGIN
        SET @ID = NULL;
        UPDATE TOP (1) Q
        SET @ID = QueueID, @Cons = ConsigneeID, @F = FromDate, @T = ToDate,
            Status = 'Running', StartedAt = GETDATE()
        FROM dbo.OrderGpsStopsQueue AS Q WITH (READPAST, ROWLOCK)
        WHERE Status = 'Pending'
          AND QueueID = (SELECT MIN(QueueID) FROM dbo.OrderGpsStopsQueue WHERE Status = 'Pending');
        IF @ID IS NULL BREAK;

        SET @Start = GETDATE();
        BEGIN TRY
            EXEC dbo.RefreshOrderGpsStops @From = @F, @To = @T, @ForceFull = 1, @ConsigneeID = @Cons;
            SELECT @Rows = COUNT(*) FROM dbo.OrderGpsStops
            WHERE ConsigneeID = @Cons AND DelDate >= @F AND DelDate <= @T AND MatchType <> 'none';
            UPDATE dbo.OrderGpsStopsQueue
            SET Status = 'Done', FinishedAt = GETDATE(), Seconds = DATEDIFF(second, @Start, GETDATE()), RowsPaired = @Rows
            WHERE QueueID = @ID;
        END TRY
        BEGIN CATCH
            UPDATE dbo.OrderGpsStopsQueue
            SET Status = 'Failed', FinishedAt = GETDATE(), Seconds = DATEDIFF(second, @Start, GETDATE()),
                ErrorMessage = LEFT(ERROR_MESSAGE(), 2000)
            WHERE QueueID = @ID;
        END CATCH
        SET @n = @n + 1;
    END
END
GO
