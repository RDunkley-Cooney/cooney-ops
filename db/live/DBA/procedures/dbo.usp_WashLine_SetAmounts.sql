CREATE PROCEDURE dbo.usp_WashLine_SetAmounts
    @VendorName     varchar(100),
    @InvoiceNumber  varchar(30),
    @AmountsXml     varchar(max)            -- <r><l id="123" a="45.00"/><l id="124" a="30.00"/></r>; empty = clear every amount on the invoice
AS
BEGIN
    SET NOCOUNT ON;
    SET ANSI_WARNINGS ON; SET ANSI_PADDING ON; SET CONCAT_NULL_YIELDS_NULL ON; SET ARITHABORT ON;   -- the PHP (dblib) connection has these off; the XML methods and the table's indexes need them on
    DECLARE @InvoiceID int, @X xml;
    SET @X = CAST(ISNULL(NULLIF(@AmountsXml, ''), '<r/>') AS xml);

    SELECT @InvoiceID = I.InvoiceID
    FROM dbo.WashInvoice I
    JOIN dbo.WashVendor V ON V.VendorID = I.VendorID
    WHERE V.VendorName = @VendorName AND I.InvoiceNumber = LTRIM(RTRIM(@InvoiceNumber));
    IF @InvoiceID IS NULL BEGIN RAISERROR('That invoice was not found.', 16, 1); RETURN; END

    UPDATE L SET AmountOverride = N.a
    FROM dbo.WashLine L
    LEFT JOIN (SELECT x.l.value('@id', 'int') AS id, x.l.value('@a', 'decimal(12,2)') AS a FROM @X.nodes('/r/l') AS x(l)) AS N ON N.id = L.LineID
    WHERE L.InvoiceID = @InvoiceID;
    SELECT @InvoiceID AS InvoiceID;
END
GO
