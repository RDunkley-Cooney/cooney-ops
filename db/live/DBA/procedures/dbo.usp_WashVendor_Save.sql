CREATE PROCEDURE dbo.usp_WashVendor_Save
    @VendorID       int = NULL,
    @VendorName     varchar(100),
    @Address1       varchar(100) = NULL,
    @Address2       varchar(100) = NULL,
    @City           varchar(60) = NULL,
    @Province       varchar(20) = NULL,
    @PostalCode     varchar(10) = NULL,
    @ContactName    varchar(100) = NULL,
    @Phone          varchar(30) = NULL,
    @Email          varchar(100) = NULL,
    @TruckRate      decimal(10,2) = NULL,
    @TrailerRate    decimal(10,2) = NULL,
    @Active         bit = 1,
    @Notes          varchar(500) = NULL,
    @UpdatedBy      varchar(100) = NULL,
    @BunkRate       decimal(10,2) = NULL,
    @InvoiceStyle   varchar(20) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    IF @VendorID IS NULL
    BEGIN
        INSERT INTO dbo.WashVendor (VendorName, Address1, Address2, City, Province, PostalCode, ContactName, Phone, Email,
                                    TruckRate, BunkRate, TrailerRate, Active, Notes, UpdatedBy, InvoiceStyle)
        VALUES (LTRIM(RTRIM(@VendorName)), @Address1, @Address2, @City, @Province, @PostalCode, @ContactName, @Phone, @Email,
                @TruckRate, @BunkRate, @TrailerRate, @Active, @Notes, @UpdatedBy, NULLIF(LTRIM(RTRIM(@InvoiceStyle)), ''));
        SELECT CAST(SCOPE_IDENTITY() AS int) AS VendorID, 'Added' AS Action;
        RETURN;
    END
    UPDATE dbo.WashVendor
    SET VendorName = LTRIM(RTRIM(@VendorName)), Address1 = @Address1, Address2 = @Address2, City = @City, Province = @Province,
        PostalCode = @PostalCode, ContactName = @ContactName, Phone = @Phone, Email = @Email,
        TruckRate = @TruckRate, BunkRate = @BunkRate, TrailerRate = @TrailerRate, Active = @Active, Notes = @Notes,
        InvoiceStyle = NULLIF(LTRIM(RTRIM(@InvoiceStyle)), ''),
        UpdatedDateTime = GETDATE(), UpdatedBy = ISNULL(@UpdatedBy, SUSER_SNAME())
    WHERE VendorID = @VendorID;
    IF @@ROWCOUNT = 0 RAISERROR('No wash vendor with that VendorID.', 16, 1);
    SELECT @VendorID AS VendorID, 'Updated' AS Action;
END
GO
