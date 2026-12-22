CREATE PROCEDURE dbo.usp_WashInvoice_Delete @VendorName varchar(100), @InvoiceNumber varchar(30)
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @InvoiceID int, @Lines int = 0;
    SELECT @InvoiceID = I.InvoiceID
    FROM dbo.WashInvoice I JOIN dbo.WashVendor V ON V.VendorID = I.VendorID
    WHERE V.VendorName = @VendorName AND I.InvoiceNumber = LTRIM(RTRIM(@InvoiceNumber));
    IF @InvoiceID IS NULL BEGIN RAISERROR('That invoice no longer exists.', 16, 1); RETURN; END
    BEGIN TRAN;
        DELETE FROM dbo.WashLine WHERE InvoiceID = @InvoiceID;
        SET @Lines = @@ROWCOUNT;
        DELETE FROM dbo.WashInvoice WHERE InvoiceID = @InvoiceID;
    COMMIT;
    SELECT @InvoiceID AS InvoiceID, @Lines AS LinesDeleted;
END
GO
