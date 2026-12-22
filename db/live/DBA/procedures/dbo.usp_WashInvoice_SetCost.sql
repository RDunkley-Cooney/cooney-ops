CREATE PROCEDURE dbo.usp_WashInvoice_SetCost
    @VendorName     varchar(100),
    @InvoiceNumber  varchar(30),
    @InvoiceDate    date = NULL,
    @Amount         decimal(12,2) = NULL,
    @FuelSurcharge  decimal(12,2) = NULL,
    @Tax            decimal(12,2) = NULL,
    @Total          decimal(12,2) = NULL,
    @CostSource     varchar(10) = 'Keyed',
    @Notes          varchar(500) = NULL,
    @EnteredBy      varchar(100) = NULL,
    @RateConfirmed  bit = NULL
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @VendorID int, @InvoiceID int, @Action varchar(10);

    SELECT @VendorID = COALESCE(A.VendorID, V.VendorID)
    FROM (SELECT 1 AS k) AS K
    LEFT JOIN dbo.WashVendorAlias A ON A.AliasName = @VendorName
    LEFT JOIN dbo.WashVendor V ON V.VendorName = @VendorName;
    IF @VendorID IS NULL
    BEGIN
        RAISERROR('Unknown wash vendor "%s". Add it to the vendor list first.', 16, 1, @VendorName);
        RETURN;
    END

    SELECT @InvoiceID = InvoiceID FROM dbo.WashInvoice WHERE VendorID = @VendorID AND InvoiceNumber = LTRIM(RTRIM(@InvoiceNumber));
    IF @InvoiceID IS NULL
    BEGIN
        INSERT INTO dbo.WashInvoice (VendorID, InvoiceNumber) VALUES (@VendorID, LTRIM(RTRIM(@InvoiceNumber)));
        SET @InvoiceID = SCOPE_IDENTITY();
        SET @Action = 'Added';
    END
    ELSE SET @Action = 'Updated';

    UPDATE dbo.WashInvoice
    SET InvoiceDate = ISNULL(@InvoiceDate, InvoiceDate),
        Amount = @Amount, FuelSurcharge = @FuelSurcharge, Tax = @Tax,
        Total = ISNULL(@Total, ISNULL(@Amount, 0) + ISNULL(@FuelSurcharge, 0) + ISNULL(@Tax, 0)),
        CostSource = @CostSource, CostEnteredBy = ISNULL(@EnteredBy, SUSER_SNAME()), CostEnteredOn = GETDATE(),
        Notes = ISNULL(@Notes, Notes), RateConfirmed = ISNULL(@RateConfirmed, RateConfirmed), UpdatedDateTime = GETDATE()
    WHERE InvoiceID = @InvoiceID;

    SELECT @InvoiceID AS InvoiceID, @Action AS Action;
END
GO
