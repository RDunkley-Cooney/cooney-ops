CREATE PROCEDURE dbo.usp_FuelCardPinGet
    @FuelCardRegisterID int, @ViewedBy varchar(50)
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    IF NULLIF(LTRIM(RTRIM(@ViewedBy)), '') IS NULL BEGIN RAISERROR('@ViewedBy is required (the Intranet user).', 16, 1); RETURN; END
    INSERT INTO dbo.FuelCardPinLog (Action, Supplier, CardLast6, ByUser)
    SELECT 'View', R.Supplier, RIGHT(R.CardNumber, 6), @ViewedBy FROM dbo.FuelCardRegister R WHERE R.FuelCardRegisterID = @FuelCardRegisterID;
    OPEN SYMMETRIC KEY FuelCardPinKey DECRYPTION BY CERTIFICATE FuelCardPinCert;
    SELECT R.FuelCardRegisterID, R.Supplier, RIGHT(R.CardNumber, 6) AS CardLast6, R.HolderName,
           CONVERT(varchar(20), DECRYPTBYKEY(P.PinEnc)) AS Pin, CONVERT(varchar(20), DECRYPTBYKEY(P.OldPinEnc)) AS OldPin,
           P.UpdatedBy AS PinUpdatedBy, P.UpdatedAt AS PinUpdatedAt
    FROM dbo.FuelCardRegister R LEFT JOIN dbo.FuelCardPin P ON P.FuelCardRegisterID = R.FuelCardRegisterID
    WHERE R.FuelCardRegisterID = @FuelCardRegisterID;
    CLOSE SYMMETRIC KEY FuelCardPinKey;
END
GO
