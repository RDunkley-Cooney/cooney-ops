CREATE PROCEDURE dbo.usp_FuelCardPinSet
    @Supplier varchar(20), @CardNumber varchar(30), @Pin varchar(20), @OldPin varchar(20) = NULL,
    @By varchar(50), @Source varchar(10) = 'Intranet'
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @id int, @regSource varchar(10), @cur varbinary(256), @curOld varbinary(256), @changed bit = 0;
    SELECT @id = FuelCardRegisterID, @regSource = Source FROM dbo.FuelCardRegister WHERE Supplier = @Supplier AND CardNumber = @CardNumber;
    IF @id IS NULL BEGIN SELECT 'No card' AS Result; RETURN; END
    -- the workbook load never overwrites a card the Intranet has taken over, or PINs the Intranet set
    IF @Source = 'Workbook' AND (@regSource = 'Intranet' OR EXISTS (SELECT 1 FROM dbo.FuelCardPin WHERE FuelCardRegisterID = @id AND Source = 'Intranet'))
    BEGIN SELECT 'Kept (Intranet)' AS Result; RETURN; END

    SET @Pin = NULLIF(LTRIM(RTRIM(@Pin)), ''); SET @OldPin = NULLIF(LTRIM(RTRIM(@OldPin)), '');
    OPEN SYMMETRIC KEY FuelCardPinKey DECRYPTION BY CERTIFICATE FuelCardPinCert;
    SELECT @changed = CASE WHEN ISNULL(CONVERT(varchar(20), DECRYPTBYKEY(PinEnc)), '') <> ISNULL(@Pin, '')
                             OR ISNULL(CONVERT(varchar(20), DECRYPTBYKEY(OldPinEnc)), '') <> ISNULL(@OldPin, '') THEN 1 ELSE 0 END
    FROM dbo.FuelCardPin WHERE FuelCardRegisterID = @id;
    IF @@ROWCOUNT = 0
    BEGIN
        INSERT INTO dbo.FuelCardPin (FuelCardRegisterID, PinEnc, OldPinEnc, Source, UpdatedBy)
        VALUES (@id, ENCRYPTBYKEY(KEY_GUID('FuelCardPinKey'), @Pin), ENCRYPTBYKEY(KEY_GUID('FuelCardPinKey'), @OldPin), @Source, @By);
        SET @changed = 1;
    END
    ELSE IF @changed = 1
        UPDATE dbo.FuelCardPin
        SET PinEnc = ENCRYPTBYKEY(KEY_GUID('FuelCardPinKey'), @Pin), OldPinEnc = ENCRYPTBYKEY(KEY_GUID('FuelCardPinKey'), @OldPin),
            Source = @Source, UpdatedBy = @By, UpdatedAt = GETDATE()
        WHERE FuelCardRegisterID = @id;
    CLOSE SYMMETRIC KEY FuelCardPinKey;

    IF @changed = 1
        INSERT INTO dbo.FuelCardPinLog (Action, Supplier, CardLast6, ByUser, Note) VALUES ('Changed', @Supplier, RIGHT(@CardNumber, 6), @By, @Source);
    SELECT CASE WHEN @changed = 1 THEN 'Changed' ELSE 'Same' END AS Result;
END
GO
