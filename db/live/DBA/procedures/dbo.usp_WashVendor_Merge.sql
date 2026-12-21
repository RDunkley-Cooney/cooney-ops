CREATE PROCEDURE dbo.usp_WashVendor_Merge
    @FromVendorID   int,
    @ToVendorID     int
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    DECLARE @FromName varchar(100);
    SELECT @FromName = VendorName FROM dbo.WashVendor WHERE VendorID = @FromVendorID;
    IF @FromName IS NULL OR NOT EXISTS (SELECT 1 FROM dbo.WashVendor WHERE VendorID = @ToVendorID) OR @FromVendorID = @ToVendorID
    BEGIN
        RAISERROR('Both vendors must exist and be different.', 16, 1);
        RETURN;
    END
    IF EXISTS (SELECT 1 FROM dbo.WashInvoice F JOIN dbo.WashInvoice T ON T.InvoiceNumber = F.InvoiceNumber
               WHERE F.VendorID = @FromVendorID AND T.VendorID = @ToVendorID)
    BEGIN
        RAISERROR('Both vendors have an invoice with the same number; merge those invoices by hand first.', 16, 1);
        RETURN;
    END
    BEGIN TRANSACTION;
        UPDATE dbo.WashInvoice SET VendorID = @ToVendorID, UpdatedDateTime = GETDATE() WHERE VendorID = @FromVendorID;
        UPDATE dbo.WashVendorAlias SET VendorID = @ToVendorID WHERE VendorID = @FromVendorID;
        IF NOT EXISTS (SELECT 1 FROM dbo.WashVendorAlias WHERE AliasName = @FromName)
            INSERT INTO dbo.WashVendorAlias (AliasName, VendorID) VALUES (@FromName, @ToVendorID);
        DELETE FROM dbo.WashVendor WHERE VendorID = @FromVendorID;
    COMMIT TRANSACTION;
    SELECT @ToVendorID AS VendorID, @FromName AS AliasAdded;
END
GO
