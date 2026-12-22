CREATE PROCEDURE dbo.usp_WashInvoice_AddLines
    @VendorName     varchar(100),
    @InvoiceNumber  varchar(30),
    @WashDate       varchar(10),            -- yyyy-mm-dd, applied to every unit passed
    @UnitsXml       varchar(max),           -- <r><l t="Truck" u="2255"/><l t="Trailer" u="298"/></r>
    @SourceFile     varchar(260) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    SET ANSI_WARNINGS ON; SET ANSI_PADDING ON; SET CONCAT_NULL_YIELDS_NULL ON; SET ARITHABORT ON;   -- the PHP (dblib) connection has these off; the XML methods and the table's indexes need them on
    DECLARE @VendorID int, @InvoiceID int, @InvoiceAdded bit = 0, @LinesAdded int = 0, @Wash date, @X xml;

    SET @Wash = CONVERT(date, @WashDate, 120);
    SET @X = CAST(@UnitsXml AS xml);
    IF @Wash IS NULL BEGIN RAISERROR('A wash date is needed to create wash records.', 16, 1); RETURN; END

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
        INSERT INTO dbo.WashInvoice (VendorID, InvoiceNumber, SourceFile) VALUES (@VendorID, LTRIM(RTRIM(@InvoiceNumber)), @SourceFile);
        SET @InvoiceID = SCOPE_IDENTITY();
        SET @InvoiceAdded = 1;
    END

    INSERT INTO dbo.WashLine (InvoiceID, AssetType, Unit, WashDate, Occurrence, SheetName, SourceFile)
    SELECT DISTINCT @InvoiceID, N.t, N.u, @Wash,
           1 + (SELECT COUNT(*) FROM dbo.WashLine P WHERE P.InvoiceID = @InvoiceID AND P.AssetType = N.t AND P.Unit = N.u), 'PDF', @SourceFile
    FROM (SELECT x.l.value('@t', 'varchar(7)') AS t, LTRIM(RTRIM(x.l.value('@u', 'varchar(10)'))) AS u FROM @X.nodes('/r/l') AS x(l)) AS N
    WHERE N.t IN ('Truck', 'Trailer') AND N.u <> ''
      AND NOT EXISTS (SELECT 1 FROM dbo.WashLine L WHERE L.InvoiceID = @InvoiceID AND L.AssetType = N.t AND L.Unit = N.u AND L.WashDate = @Wash);
    SET @LinesAdded = @@ROWCOUNT;

    UPDATE I
    SET FirstWashDate = C.FirstDate, LastWashDate = C.LastDate, TruckUnits = C.Trucks, TrailerUnits = C.Trailers, UnitCount = C.Units, UpdatedDateTime = GETDATE()
    FROM dbo.WashInvoice I
    JOIN (SELECT L.InvoiceID, MIN(L.WashDate) AS FirstDate, MAX(L.WashDate) AS LastDate,
                 SUM(CASE WHEN L.AssetType = 'Truck' THEN 1 ELSE 0 END) AS Trucks,
                 SUM(CASE WHEN L.AssetType = 'Trailer' THEN 1 ELSE 0 END) AS Trailers,
                 COUNT(*) AS Units
          FROM dbo.WashLine L WHERE L.InvoiceID = @InvoiceID GROUP BY L.InvoiceID) AS C ON C.InvoiceID = I.InvoiceID;

    SELECT @InvoiceID AS InvoiceID, @InvoiceAdded AS InvoiceAdded, @LinesAdded AS LinesAdded;
END
GO
