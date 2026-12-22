CREATE PROCEDURE dbo.usp_RefreshOrdersQuick
    @QuickDays int = 7
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Start datetime2 = SYSDATETIME();
    DECLARE @Status varchar(10) = 'OK', @MsgOrders nvarchar(1000), @MsgLegs nvarchar(1000), @MsgTrl nvarchar(1000), @Msg nvarchar(2000);

    BEGIN TRY
        EXEC dbo.usp_RefreshOrdersReporting @Mode = 'Quick', @QuickDays = @QuickDays, @Msg = @MsgOrders OUTPUT;
    END TRY
    BEGIN CATCH
        SET @Status = 'FAILED';
        SET @MsgOrders = N'Orders FAILED: ' + ERROR_MESSAGE();
    END CATCH

    BEGIN TRY
        EXEC dbo.usp_RefreshOrderLegs @Mode = 'Quick', @QuickDays = @QuickDays, @Msg = @MsgLegs OUTPUT;
    END TRY
    BEGIN CATCH
        SET @Status = 'FAILED';
        SET @MsgLegs = N'Legs FAILED: ' + ERROR_MESSAGE();
    END CATCH

    BEGIN TRY
        EXEC dbo.usp_RefreshOrderTrailerEvents @Mode = 'Quick', @QuickDays = @QuickDays, @Msg = @MsgTrl OUTPUT;
    END TRY
    BEGIN CATCH
        SET @Status = 'FAILED';
        SET @MsgTrl = N'Trailer events FAILED: ' + ERROR_MESSAGE();
    END CATCH

    SET @Msg = ISNULL(@MsgOrders, N'Orders: no result.') + N' ' + ISNULL(@MsgLegs, N'Legs: no result.')
             + N' ' + ISNULL(@MsgTrl, N'Trailer events: no result.')
             + N' (' + CAST(DATEDIFF(second, @Start, SYSDATETIME()) AS nvarchar(10)) + N' s)';

    BEGIN TRY
        DECLARE @RunStamp varchar(19) = CONVERT(varchar(19), @Start, 126);
        DECLARE @HeaderMsg nvarchar(500) = LEFT(@Msg, 500);
        EXEC dbo.UpdateTaskHeaderStatus 26, @Status, @HeaderMsg, NULL, NULL, NULL, @RunStamp;
    END TRY
    BEGIN CATCH
    END CATCH

    SELECT @Status AS [Status], @Msg AS [Result];

    IF @Status = 'FAILED'
        RAISERROR(N'%s', 16, 1, @Msg);    -- so the job history shows the failure
END
GO
