CREATE PROCEDURE dbo.usp_PSPurgeRaw
    @RetainDays             int = 3,       -- parsed raw messages, every type
    @PositionRawRetainDays  int = NULL,    -- compatibility only: NULL = @RetainDays
    @PositionRetainDays     int = NULL     -- PSVehiclePosition rows; NULL = keep forever
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @n int, @Raw int = 0, @Pos int = 0, @Rows int = 0;
    DECLARE @Cut datetime2(3) = DATEADD(day, -@RetainDays, SYSDATETIME());
    DECLARE @PosCut datetime2(3) = DATEADD(day, -ISNULL(@PositionRawRetainDays, @RetainDays), SYSDATETIME());

    -- breadcrumbs first (own cutoff only if one was passed)
    SET @n = 1;
    WHILE @n > 0
    BEGIN
        DELETE TOP (5000) FROM dbo.PSRawMessage
        WHERE ReceivedAt < @PosCut AND Processed IN (1, 3)
          AND EventType = 'com.mobility.transportation.apiservices.vehicleposition.update.v1';
        SET @n = @@ROWCOUNT; SET @Pos = @Pos + @n;
    END

    -- every other parsed message
    SET @n = 1;
    WHILE @n > 0
    BEGIN
        DELETE TOP (5000) FROM dbo.PSRawMessage
        WHERE ReceivedAt < @Cut AND Processed IN (1, 3)
          AND EventType <> 'com.mobility.transportation.apiservices.vehicleposition.update.v1';
        SET @n = @@ROWCOUNT; SET @Raw = @Raw + @n;
    END

    IF @PositionRetainDays IS NOT NULL
    BEGIN
        DECLARE @RowCut datetime = DATEADD(day, -@PositionRetainDays, GETDATE());
        SET @n = 1;
        WHILE @n > 0
        BEGIN
            DELETE TOP (5000) FROM dbo.PSVehiclePosition WHERE PositionLocal < @RowCut;
            SET @n = @@ROWCOUNT; SET @Rows = @Rows + @n;
        END
        DELETE FROM dbo.PSVehiclePositionDay WHERE PositionDate < CAST(@RowCut AS date);
    END

    PRINT 'Purged parsed raw messages older than ' + CAST(@RetainDays AS varchar(10)) + ' days: '
          + CAST(@Pos AS varchar(20)) + ' breadcrumb, ' + CAST(@Raw AS varchar(20)) + ' other. Breadcrumb rows removed: '
          + CAST(@Rows AS varchar(20)) + '.';
END
GO
