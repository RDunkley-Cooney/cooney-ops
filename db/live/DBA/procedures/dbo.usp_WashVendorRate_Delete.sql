CREATE PROCEDURE dbo.usp_WashVendorRate_Delete @RateID int
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @VendorID int = (SELECT VendorID FROM dbo.WashVendorRate WHERE RateID = @RateID);
    IF @VendorID IS NULL BEGIN RAISERROR('That rate no longer exists.', 16, 1); RETURN; END
    DELETE FROM dbo.WashVendorRate WHERE RateID = @RateID;
    EXEC dbo.usp_WashVendorRate_Sync @VendorID;
END
GO
