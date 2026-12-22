CREATE PROCEDURE dbo.usp_FuelTransactionUnitSet
    @FuelTransactionID int, @VehicleNumber varchar(20), @Reason nvarchar(200) = NULL, @By varchar(50)
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @src varchar(20), @date date, @card varchar(30), @lit decimal(12, 2), @match int;
    SELECT @src = Source, @date = TransDate, @card = CardNumber, @lit = Litres, @match = MatchedToID
    FROM dbo.FuelTransaction WHERE FuelTransactionID = @FuelTransactionID;
    IF @src IS NULL BEGIN RAISERROR('No fuel transaction with that ID.', 16, 1); RETURN; END
    SET @VehicleNumber = NULLIF(UPPER(LTRIM(RTRIM(@VehicleNumber))), '');

    DELETE FROM dbo.FuelTransactionUnitFix WHERE FuelTransactionID = @FuelTransactionID
        OR (Source = @src AND TransDate = @date AND ISNULL(CardNumber, '') = ISNULL(@card, '') AND Litres = @lit);
    IF @VehicleNumber IS NOT NULL
    BEGIN
        INSERT INTO dbo.FuelTransactionUnitFix (FuelTransactionID, Source, TransDate, CardNumber, Litres, VehicleNumber, Reason, UpdatedBy)
        VALUES (@FuelTransactionID, @src, @date, @card, @lit, @VehicleNumber, @Reason, @By);
        UPDATE dbo.FuelTransaction
        SET PumpUnit = CASE WHEN Source = 'CardFile' THEN PumpUnit ELSE ISNULL(PumpUnit, VehicleNumber) END,
            VehicleNumber = @VehicleNumber, UpdatedAt = GETDATE()
        WHERE FuelTransactionID IN (@FuelTransactionID, @match) AND ISNULL(VehicleNumber, '') <> @VehicleNumber;
    END
    SELECT F.FuelTransactionID, F.Source, F.TransDate, F.VehicleNumber, F.PumpUnit, F.Litres, F.Location, F.MatchedToID
    FROM dbo.FuelTransaction F WHERE F.FuelTransactionID IN (@FuelTransactionID, @match);
END
GO
