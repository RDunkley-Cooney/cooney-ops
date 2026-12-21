CREATE PROCEDURE dbo.usp_FuelCardUpsert
    @Supplier varchar(30), @CardNumber varchar(30), @VehicleNumber varchar(20), @DriverID varchar(30), @Company varchar(100),
    @Status varchar(10), @ListedAt datetime, @SourceFile varchar(260)
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    DECLARE @veh varchar(20), @st varchar(10), @drv varchar(30), @last datetime, @found bit = 0, @changed bit = 0;
    SELECT @veh = VehicleNumber, @st = Status, @drv = DriverID, @last = LastListedAt, @found = 1
    FROM dbo.FuelCard WHERE Supplier = @Supplier AND CardNumber = @CardNumber;

    BEGIN TRAN;
    IF @found = 0
    BEGIN
        INSERT INTO dbo.FuelCard (Supplier, CardNumber, VehicleNumber, DriverID, Company, Status, FirstListedAt, LastListedAt,
                                  StatusSince, VehicleSince, SourceFile)
        VALUES (@Supplier, @CardNumber, @VehicleNumber, @DriverID, @Company, @Status, @ListedAt, @ListedAt, @ListedAt, @ListedAt, @SourceFile);
        INSERT INTO dbo.FuelCardHistory (Supplier, CardNumber, ChangedAt, Field, OldValue, NewValue, SourceFile)
        VALUES (@Supplier, @CardNumber, @ListedAt, 'New card', NULL, LEFT(@Status + ISNULL(', truck ' + @VehicleNumber, ''), 100), @SourceFile);
        COMMIT;
        SELECT 'New' AS Result;
        RETURN;
    END
    IF @ListedAt < @last
    BEGIN
        COMMIT;
        SELECT 'Older' AS Result;       -- an older list dropped after a newer one: ignored
        RETURN;
    END
    IF ISNULL(@veh, '') <> ISNULL(@VehicleNumber, '')
    BEGIN
        INSERT INTO dbo.FuelCardHistory (Supplier, CardNumber, ChangedAt, Field, OldValue, NewValue, SourceFile)
        VALUES (@Supplier, @CardNumber, @ListedAt, 'Vehicle', @veh, @VehicleNumber, @SourceFile);
        SET @changed = 1;
    END
    IF @st <> @Status
    BEGIN
        INSERT INTO dbo.FuelCardHistory (Supplier, CardNumber, ChangedAt, Field, OldValue, NewValue, SourceFile)
        VALUES (@Supplier, @CardNumber, @ListedAt, 'Status', @st, @Status, @SourceFile);
        SET @changed = 1;
    END
    IF ISNULL(@drv, '') <> ISNULL(@DriverID, '')
    BEGIN
        INSERT INTO dbo.FuelCardHistory (Supplier, CardNumber, ChangedAt, Field, OldValue, NewValue, SourceFile)
        VALUES (@Supplier, @CardNumber, @ListedAt, 'Driver', @drv, @DriverID, @SourceFile);
        SET @changed = 1;
    END
    UPDATE dbo.FuelCard
    SET VehicleSince = CASE WHEN ISNULL(VehicleNumber, '') <> ISNULL(@VehicleNumber, '') THEN @ListedAt ELSE VehicleSince END,
        StatusSince = CASE WHEN Status <> @Status THEN @ListedAt ELSE StatusSince END,
        VehicleNumber = @VehicleNumber, DriverID = @DriverID, Company = ISNULL(@Company, Company), Status = @Status,
        LastListedAt = @ListedAt, SourceFile = @SourceFile, UpdatedAt = GETDATE()
    WHERE Supplier = @Supplier AND CardNumber = @CardNumber;
    COMMIT;
    SELECT CASE WHEN @changed = 1 THEN 'Changed' ELSE 'Same' END AS Result;
END
GO
