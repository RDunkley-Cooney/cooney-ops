CREATE PROCEDURE dbo.usp_QueueOrderGpsStops
    @ConsigneeID varchar(30), @From date, @To date, @RequestedBy varchar(100) = NULL
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    SET @ConsigneeID = LTRIM(RTRIM(@ConsigneeID));
    IF @ConsigneeID IS NULL OR @ConsigneeID = '' OR @From IS NULL OR @To IS NULL OR @To < @From
    BEGIN
        RAISERROR('usp_QueueOrderGpsStops: give a consignee ID and a From / To range (From <= To).', 16, 1);
        RETURN;
    END

    DECLARE @ID int;
    SELECT TOP 1 @ID = QueueID FROM dbo.OrderGpsStopsQueue WITH (UPDLOCK, HOLDLOCK)
    WHERE ConsigneeID = @ConsigneeID AND Status = 'Pending' ORDER BY QueueID;

    IF @ID IS NOT NULL
        UPDATE dbo.OrderGpsStopsQueue
        SET FromDate = CASE WHEN @From < FromDate THEN @From ELSE FromDate END,
            ToDate   = CASE WHEN @To   > ToDate   THEN @To   ELSE ToDate   END,
            RequestedBy = ISNULL(@RequestedBy, RequestedBy), RequestedAt = GETDATE()
        WHERE QueueID = @ID;
    ELSE
    BEGIN
        INSERT INTO dbo.OrderGpsStopsQueue (ConsigneeID, FromDate, ToDate, RequestedBy)
        VALUES (@ConsigneeID, @From, @To, @RequestedBy);
        SET @ID = SCOPE_IDENTITY();
    END

    SELECT QueueID, ConsigneeID, FromDate, ToDate, Status, RequestedAt FROM dbo.OrderGpsStopsQueue WHERE QueueID = @ID;
END
GO
