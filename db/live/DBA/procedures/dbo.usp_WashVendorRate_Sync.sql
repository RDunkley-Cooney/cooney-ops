CREATE PROCEDURE dbo.usp_WashVendorRate_Sync @VendorID int
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Today date = CAST(GETDATE() AS date);
    UPDATE V
    SET TruckRate = ISNULL(RT.Rate, V.TruckRate), BunkRate = ISNULL(RB.Rate, V.BunkRate), TrailerRate = ISNULL(RR.Rate, V.TrailerRate), UpdatedDateTime = GETDATE()
    FROM dbo.WashVendor V
    OUTER APPLY dbo.fnWashRateAt(V.VendorID, 'Truck', @Today) AS RT
    OUTER APPLY dbo.fnWashRateAt(V.VendorID, 'Bunk', @Today) AS RB
    OUTER APPLY dbo.fnWashRateAt(V.VendorID, 'Trailer', @Today) AS RR
    WHERE V.VendorID = @VendorID;
END
GO
