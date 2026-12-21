/*
    Asset wash payables (Task 25, ImportAssetWashes) -- tables, procs, views,
    the intranet login. Run on CnySQL1 in DBA. SQL Server 2008-compatible.

      dbo.WashVendor        one row per wash vendor (address / contact / phone
                            filled in later; per-wash Truck / Trailer rates optional)
      dbo.WashVendorAlias   other spellings of a vendor name -> the vendor
      dbo.WashInvoice       one row per vendor invoice: dates, unit counts and the
                            cost (Amount, Fuel Surcharge, Tax, Total), which is
                            keyed on the intranet or read from the invoice PDF later
      dbo.WashLine          one row per unit washed (Truck / Trailer, unit, date)
      dbo.vWashLineCost     each wash line with its share of the invoice cost
      dbo.vWashInvoiceCheck each invoice with its cost checks

    Loading:
      The intranet upload reads the Truck / Trailer wash logs (Date, Unit,
      Invoice, Vendor; one sheet per year) and calls usp_WashLog_Stage (in
      chunks) then usp_WashLog_Merge. New vendors and invoices are added; lines
      already loaded are left alone; nothing is deleted. Cost comes later through
      usp_WashInvoice_SetCost (keyed, or from a PDF import).

    Safe to re-run: tables only created if missing; procs / views / grants
    recreated. Set the wash_upload password before the first run.
*/

USE [DBA];
GO

-- ---------------------------------------------------------------------------
-- Tables
-- ---------------------------------------------------------------------------

IF OBJECT_ID('dbo.WashVendor', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.WashVendor (
        VendorID        int IDENTITY(1,1) NOT NULL CONSTRAINT PK_WashVendor PRIMARY KEY,
        VendorName      varchar(100)    NOT NULL,       -- as on the wash log: "HydraForce - Brantford"
        Address1        varchar(100)    NULL,
        Address2        varchar(100)    NULL,
        City            varchar(60)     NULL,
        Province        varchar(20)     NULL,
        PostalCode      varchar(10)     NULL,
        ContactName     varchar(100)    NULL,
        Phone           varchar(30)     NULL,
        Email           varchar(100)    NULL,
        TruckRate       decimal(10,2)   NULL,           -- price per truck wash, before tax / fuel (optional)
        TrailerRate     decimal(10,2)   NULL,           -- price per trailer wash (optional)
        Active          bit             NOT NULL CONSTRAINT DF_WashVendor_Active DEFAULT 1,
        Notes           varchar(500)    NULL,
        AddedDateTime   datetime        NOT NULL CONSTRAINT DF_WashVendor_Added DEFAULT GETDATE(),
        UpdatedDateTime datetime        NULL,
        UpdatedBy       varchar(100)    NULL
    );
    CREATE UNIQUE INDEX UQ_WashVendor_Name ON dbo.WashVendor (VendorName);
END
GO

IF OBJECT_ID('dbo.WashVendorAlias', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.WashVendorAlias (
        AliasName       varchar(100)    NOT NULL CONSTRAINT PK_WashVendorAlias PRIMARY KEY,
        VendorID        int             NOT NULL CONSTRAINT FK_WashVendorAlias_Vendor REFERENCES dbo.WashVendor (VendorID),
        AddedDateTime   datetime        NOT NULL CONSTRAINT DF_WashVendorAlias_Added DEFAULT GETDATE()
    );
END
GO

IF OBJECT_ID('dbo.WashInvoice', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.WashInvoice (
        InvoiceID       int IDENTITY(1,1) NOT NULL CONSTRAINT PK_WashInvoice PRIMARY KEY,
        VendorID        int             NOT NULL CONSTRAINT FK_WashInvoice_Vendor REFERENCES dbo.WashVendor (VendorID),
        InvoiceNumber   varchar(30)     NOT NULL,       -- as written; NOINV-yyyymmdd when the log had none
        NoInvoiceNumber bit             NOT NULL CONSTRAINT DF_WashInvoice_NoInv DEFAULT 0,
        InvoiceDate     date            NULL,           -- from the invoice (keyed / PDF)
        FirstWashDate   date            NULL,           -- from the lines
        LastWashDate    date            NULL,
        TruckUnits      int             NOT NULL CONSTRAINT DF_WashInvoice_Trucks DEFAULT 0,
        TrailerUnits    int             NOT NULL CONSTRAINT DF_WashInvoice_Trailers DEFAULT 0,
        UnitCount       int             NOT NULL CONSTRAINT DF_WashInvoice_Units DEFAULT 0,
        Amount          decimal(12,2)   NULL,           -- washes, before fuel surcharge and tax
        FuelSurcharge   decimal(12,2)   NULL,
        Tax             decimal(12,2)   NULL,           -- HST
        Total           decimal(12,2)   NULL,
        CostSource      varchar(10)     NULL,           -- Keyed / PDF; NULL = no cost yet
        CostEnteredBy   varchar(100)    NULL,
        CostEnteredOn   datetime        NULL,
        Notes           varchar(500)    NULL,
        SourceFile      varchar(260)    NULL,           -- the wash log that first listed it
        ImportDateTime  datetime        NOT NULL CONSTRAINT DF_WashInvoice_Import DEFAULT GETDATE(),
        UpdatedDateTime datetime        NULL
    );
    CREATE UNIQUE INDEX UQ_WashInvoice_VendorNumber ON dbo.WashInvoice (VendorID, InvoiceNumber);
    CREATE INDEX IX_WashInvoice_Dates ON dbo.WashInvoice (FirstWashDate, LastWashDate);
END
GO

IF OBJECT_ID('dbo.WashLine', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.WashLine (
        LineID          int IDENTITY(1,1) NOT NULL CONSTRAINT PK_WashLine PRIMARY KEY,
        InvoiceID       int             NOT NULL CONSTRAINT FK_WashLine_Invoice REFERENCES dbo.WashInvoice (InvoiceID),
        AssetType       varchar(7)      NOT NULL,       -- Truck / Trailer
        Unit            varchar(10)     NOT NULL,       -- as on the log: 2054, 298
        WashDate        date            NOT NULL,
        Occurrence      tinyint         NOT NULL CONSTRAINT DF_WashLine_Occ DEFAULT 1,   -- 2 = same unit, date and invoice listed twice
        SheetName       varchar(50)     NULL,
        SourceRow       int             NULL,
        SourceFile      varchar(260)    NULL,
        ImportDateTime  datetime        NOT NULL CONSTRAINT DF_WashLine_Import DEFAULT GETDATE()
    );
    CREATE UNIQUE INDEX UQ_WashLine ON dbo.WashLine (InvoiceID, AssetType, Unit, WashDate, Occurrence);
    CREATE INDEX IX_WashLine_Unit ON dbo.WashLine (AssetType, Unit, WashDate);
    CREATE INDEX IX_WashLine_Date ON dbo.WashLine (WashDate) INCLUDE (AssetType, Unit, InvoiceID);
END
GO

-- Holding area for one upload (filled in chunks, merged, then cleared)
IF OBJECT_ID('dbo.WashLogStage', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.WashLogStage (
        LoadID          uniqueidentifier NOT NULL,
        AssetType       varchar(7)      NOT NULL,
        SheetName       varchar(50)     NULL,
        SourceRow       int             NULL,
        WashDate        date            NOT NULL,
        Unit            varchar(10)     NOT NULL,
        InvoiceNumber   varchar(30)     NULL,
        VendorName      varchar(100)    NULL,
        VendorID        int             NULL,
        StagedAt        datetime        NOT NULL CONSTRAINT DF_WashLogStage_At DEFAULT GETDATE()
    );
    CREATE INDEX IX_WashLogStage_Load ON dbo.WashLogStage (LoadID);
END
GO

-- Vendors on the wash logs so far (address / contact / phone to fill in: script 03)
INSERT INTO dbo.WashVendor (VendorName, Notes)
SELECT V.Name, V.Note
FROM (VALUES
    ('Blue Beacon', NULL), ('California Sunshine', NULL), ('California Truck Wash', NULL), ('Chads Mobile', NULL),
    ('Craigs Mobile Wash', NULL), ('Done-Right Cleaners - Prescott', NULL), ('HydraForce - Brantford', NULL),
    ('Multi', 'On the truck log as "Multi"; confirm which vendor(s) this is'),
    ('Northern Touch Truck Wash', NULL), ('Prime Mobile Wash', NULL), ('Primetime Truck Shine - Kingston', NULL),
    ('Pro Pressure Wash - Kingston', NULL), ('Professional Mobile Wash - Ottawa', NULL), ('R&S Supreme Mobile Wash - Toronto', NULL),
    ('Rai Mobile Wash - Ottawa', NULL),
    ('Unknown', '2020-2021 truck washes logged without a vendor')
) AS V (Name, Note)
WHERE NOT EXISTS (SELECT 1 FROM dbo.WashVendor W WHERE W.VendorName = V.Name);
GO

-- ---------------------------------------------------------------------------
-- Loading procs (called by the intranet upload, login wash_upload)
-- ---------------------------------------------------------------------------

IF OBJECT_ID('dbo.usp_WashLog_Stage', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_WashLog_Stage;
GO
CREATE PROCEDURE dbo.usp_WashLog_Stage
    @LoadID     uniqueidentifier,
    @Xml        xml         -- <r><l t="Truck" s="2026" n="12" d="2026-09-12" u="2054" i="5523" v="Done-Right Cleaners - Prescott"/>...</r>
AS
BEGIN
    SET NOCOUNT ON;
    INSERT INTO dbo.WashLogStage (LoadID, AssetType, SheetName, SourceRow, WashDate, Unit, InvoiceNumber, VendorName)
    SELECT @LoadID,
           X.l.value('@t', 'varchar(7)'),
           X.l.value('@s', 'varchar(50)'),
           X.l.value('@n', 'int'),
           X.l.value('@d', 'date'),
           X.l.value('@u', 'varchar(10)'),
           NULLIF(LTRIM(RTRIM(X.l.value('@i', 'varchar(30)'))), ''),
           NULLIF(LTRIM(RTRIM(X.l.value('@v', 'varchar(100)'))), '')
    FROM @Xml.nodes('/r/l') AS X (l);
    SELECT @@ROWCOUNT AS Staged;
END
GO

IF OBJECT_ID('dbo.usp_WashLog_Merge', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_WashLog_Merge;
GO
CREATE PROCEDURE dbo.usp_WashLog_Merge
    @LoadID     uniqueidentifier,
    @SourceFile varchar(260) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @VendorsAdded int = 0, @InvoicesAdded int = 0, @LinesAdded int = 0, @LinesStaged int, @NewVendors varchar(2000);

    DELETE FROM dbo.WashLogStage WHERE StagedAt < DATEADD(day, -1, GETDATE());   -- abandoned uploads
    SELECT @LinesStaged = COUNT(*) FROM dbo.WashLogStage WHERE LoadID = @LoadID;

    -- No vendor -> Unknown; no invoice # -> NOINV-yyyymmdd (one per vendor per date)
    UPDATE dbo.WashLogStage SET VendorName = 'Unknown' WHERE LoadID = @LoadID AND VendorName IS NULL;

    -- New vendor names (not a vendor and not an alias)
    DECLARE @New TABLE (VendorName varchar(100));
    INSERT INTO dbo.WashVendor (VendorName)
    OUTPUT INSERTED.VendorName INTO @New
    SELECT DISTINCT S.VendorName
    FROM dbo.WashLogStage S
    WHERE S.LoadID = @LoadID
      AND NOT EXISTS (SELECT 1 FROM dbo.WashVendor V WHERE V.VendorName = S.VendorName)
      AND NOT EXISTS (SELECT 1 FROM dbo.WashVendorAlias A WHERE A.AliasName = S.VendorName);
    SET @VendorsAdded = @@ROWCOUNT;
    SET @NewVendors = STUFF((SELECT ', ' + VendorName FROM @New ORDER BY VendorName FOR XML PATH('')), 1, 2, '');

    UPDATE S SET VendorID = COALESCE(A.VendorID, V.VendorID)
    FROM dbo.WashLogStage S
    LEFT JOIN dbo.WashVendorAlias A ON A.AliasName = S.VendorName
    LEFT JOIN dbo.WashVendor V ON V.VendorName = S.VendorName
    WHERE S.LoadID = @LoadID;

    -- New invoices
    INSERT INTO dbo.WashInvoice (VendorID, InvoiceNumber, NoInvoiceNumber, SourceFile)
    SELECT X.VendorID, X.InvoiceNumber, X.NoInv, @SourceFile
    FROM (SELECT DISTINCT S.VendorID,
                 ISNULL(S.InvoiceNumber, 'NOINV-' + CONVERT(varchar(8), S.WashDate, 112)) AS InvoiceNumber,
                 CASE WHEN S.InvoiceNumber IS NULL THEN 1 ELSE 0 END AS NoInv
          FROM dbo.WashLogStage S WHERE S.LoadID = @LoadID) AS X
    WHERE NOT EXISTS (SELECT 1 FROM dbo.WashInvoice I WHERE I.VendorID = X.VendorID AND I.InvoiceNumber = X.InvoiceNumber);
    SET @InvoicesAdded = @@ROWCOUNT;

    -- Lines: the Nth listing of the same unit + date + invoice is Occurrence N,
    -- so a re-upload of the same log matches what is already there
    INSERT INTO dbo.WashLine (InvoiceID, AssetType, Unit, WashDate, Occurrence, SheetName, SourceRow, SourceFile)
    SELECT Y.InvoiceID, Y.AssetType, Y.Unit, Y.WashDate, Y.Occ, Y.SheetName, Y.SourceRow, @SourceFile
    FROM (
        SELECT I.InvoiceID, S.AssetType, S.Unit, S.WashDate, S.SheetName, S.SourceRow,
               ROW_NUMBER() OVER (PARTITION BY I.InvoiceID, S.AssetType, S.Unit, S.WashDate ORDER BY S.SheetName, S.SourceRow) AS Occ
        FROM dbo.WashLogStage S
        JOIN dbo.WashInvoice I ON I.VendorID = S.VendorID
                              AND I.InvoiceNumber = ISNULL(S.InvoiceNumber, 'NOINV-' + CONVERT(varchar(8), S.WashDate, 112))
        WHERE S.LoadID = @LoadID
    ) AS Y
    WHERE Y.Occ <= 255
      AND NOT EXISTS (SELECT 1 FROM dbo.WashLine L
                      WHERE L.InvoiceID = Y.InvoiceID AND L.AssetType = Y.AssetType AND L.Unit = Y.Unit
                        AND L.WashDate = Y.WashDate AND L.Occurrence = Y.Occ);
    SET @LinesAdded = @@ROWCOUNT;

    -- Invoice dates and unit counts from all their lines
    UPDATE I
    SET FirstWashDate = C.FirstDate, LastWashDate = C.LastDate,
        TruckUnits = C.Trucks, TrailerUnits = C.Trailers, UnitCount = C.Units
    FROM dbo.WashInvoice I
    JOIN (SELECT L.InvoiceID, MIN(L.WashDate) AS FirstDate, MAX(L.WashDate) AS LastDate,
                 SUM(CASE WHEN L.AssetType = 'Truck' THEN 1 ELSE 0 END) AS Trucks,
                 SUM(CASE WHEN L.AssetType = 'Trailer' THEN 1 ELSE 0 END) AS Trailers,
                 COUNT(*) AS Units
          FROM dbo.WashLine L
          WHERE L.InvoiceID IN (SELECT I2.InvoiceID FROM dbo.WashLogStage S
                                JOIN dbo.WashInvoice I2 ON I2.VendorID = S.VendorID
                                 AND I2.InvoiceNumber = ISNULL(S.InvoiceNumber, 'NOINV-' + CONVERT(varchar(8), S.WashDate, 112))
                                WHERE S.LoadID = @LoadID)
          GROUP BY L.InvoiceID) AS C ON C.InvoiceID = I.InvoiceID;

    DELETE FROM dbo.WashLogStage WHERE LoadID = @LoadID;

    SELECT @LinesStaged AS LinesInFile, @LinesAdded AS LinesAdded, @LinesStaged - @LinesAdded AS LinesAlreadyLoaded,
           @InvoicesAdded AS InvoicesAdded, @VendorsAdded AS VendorsAdded, @NewVendors AS NewVendors;
END
GO

-- ---------------------------------------------------------------------------
-- Cost entry (keyed on the intranet or from a PDF import). Finds the invoice
-- by vendor (name or alias) + invoice number, creating the header if the wash
-- log hasn't listed it yet. @Total defaults to Amount + Fuel + Tax.
-- ---------------------------------------------------------------------------

IF OBJECT_ID('dbo.usp_WashInvoice_SetCost', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_WashInvoice_SetCost;
GO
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
    @EnteredBy      varchar(100) = NULL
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
        Notes = ISNULL(@Notes, Notes), UpdatedDateTime = GETDATE()
    WHERE InvoiceID = @InvoiceID;

    SELECT @InvoiceID AS InvoiceID, @Action AS Action;
END
GO

-- Vendor list maintenance: add (@VendorID NULL) or update one vendor.
IF OBJECT_ID('dbo.usp_WashVendor_Save', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_WashVendor_Save;
GO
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
    @UpdatedBy      varchar(100) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    IF @VendorID IS NULL
    BEGIN
        INSERT INTO dbo.WashVendor (VendorName, Address1, Address2, City, Province, PostalCode, ContactName, Phone, Email,
                                    TruckRate, TrailerRate, Active, Notes, UpdatedBy)
        VALUES (LTRIM(RTRIM(@VendorName)), @Address1, @Address2, @City, @Province, @PostalCode, @ContactName, @Phone, @Email,
                @TruckRate, @TrailerRate, @Active, @Notes, @UpdatedBy);
        SELECT CAST(SCOPE_IDENTITY() AS int) AS VendorID, 'Added' AS Action;
        RETURN;
    END
    UPDATE dbo.WashVendor
    SET VendorName = LTRIM(RTRIM(@VendorName)), Address1 = @Address1, Address2 = @Address2, City = @City, Province = @Province,
        PostalCode = @PostalCode, ContactName = @ContactName, Phone = @Phone, Email = @Email,
        TruckRate = @TruckRate, TrailerRate = @TrailerRate, Active = @Active, Notes = @Notes,
        UpdatedDateTime = GETDATE(), UpdatedBy = ISNULL(@UpdatedBy, SUSER_SNAME())
    WHERE VendorID = @VendorID;
    IF @@ROWCOUNT = 0 RAISERROR('No wash vendor with that VendorID.', 16, 1);
    SELECT @VendorID AS VendorID, 'Updated' AS Action;
END
GO

-- Two names for one vendor (e.g. "California Sunshine" = "California Truck Wash"):
-- moves @FromVendorID's invoices to @ToVendorID, keeps the old name as an alias
-- (so later uploads go to the right vendor) and removes the old vendor row.
IF OBJECT_ID('dbo.usp_WashVendor_Merge', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_WashVendor_Merge;
GO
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

-- ---------------------------------------------------------------------------
-- Views
-- ---------------------------------------------------------------------------

-- Each wash line with its share of the invoice cost.
--   Split Method: "Vendor rate" when the vendor has a rate for every asset type
--   on the invoice (shares in proportion to the rates), else "Even split".
--   Fuel surcharge and tax are spread the same way.
IF OBJECT_ID('dbo.vWashLineCost', 'V') IS NOT NULL DROP VIEW dbo.vWashLineCost;
GO
CREATE VIEW dbo.vWashLineCost
AS
SELECT
    Z.LineID, Z.InvoiceID, Z.VendorID,
    Z.VendorName                                    AS [Vendor],
    Z.InvoiceNumber                                 AS [Invoice Number],
    Z.InvoiceDate                                   AS [Invoice Date],
    Z.AssetType                                     AS [Asset Type],
    Z.Unit,
    Z.WashDate                                      AS [Wash Date],
    Z.Occurrence,
    Z.Units                                         AS [Units On Invoice],
    Z.Rate                                          AS [Vendor Rate],
    Z.SplitMethod                                   AS [Split Method],
    CAST(ROUND(Z.Amount        * Z.Share, 2) AS decimal(12,2)) AS [Wash Amount],
    CAST(ROUND(Z.FuelSurcharge * Z.Share, 2) AS decimal(12,2)) AS [Fuel Surcharge],
    CAST(ROUND(Z.Tax           * Z.Share, 2) AS decimal(12,2)) AS [Tax],
    CAST(ROUND(Z.Total         * Z.Share, 2) AS decimal(12,2)) AS [Total],
    CASE WHEN Z.Total IS NULL THEN 0 ELSE 1 END     AS [Has Cost]
FROM (
    SELECT Y.*,
           CASE WHEN Y.SplitMethod = 'Vendor rate' THEN Y.Rate / Y.RateSum ELSE 1.0 / Y.Units END AS Share
    FROM (
        SELECT X.*,
               CASE WHEN X.RatedLines = X.Units AND X.RateSum > 0 THEN 'Vendor rate' ELSE 'Even split' END AS SplitMethod
        FROM (
            SELECT L.LineID, L.InvoiceID, I.VendorID, V.VendorName, I.InvoiceNumber, I.InvoiceDate,
                   L.AssetType, L.Unit, L.WashDate, L.Occurrence,
                   I.Amount, I.FuelSurcharge, I.Tax, I.Total,
                   CAST(CASE L.AssetType WHEN 'Truck' THEN V.TruckRate ELSE V.TrailerRate END AS decimal(18,6)) AS Rate,
                   COUNT(*) OVER (PARTITION BY L.InvoiceID) AS Units,
                   COUNT(CASE L.AssetType WHEN 'Truck' THEN V.TruckRate ELSE V.TrailerRate END) OVER (PARTITION BY L.InvoiceID) AS RatedLines,
                   SUM(CAST(CASE L.AssetType WHEN 'Truck' THEN V.TruckRate ELSE V.TrailerRate END AS decimal(18,6))) OVER (PARTITION BY L.InvoiceID) AS RateSum
            FROM dbo.WashLine L
            JOIN dbo.WashInvoice I ON I.InvoiceID = L.InvoiceID
            JOIN dbo.WashVendor V ON V.VendorID = I.VendorID
        ) AS X
    ) AS Y
) AS Z;
GO

-- Each invoice with its checks.
--   Rate Expected  vendor rate x trucks + rate x trailers (when the vendor has rates)
--   Cost Status    No cost / OK / Check (tax not 13% of amount + fuel, total not
--                  amount + fuel + tax, or amount differs from the rates by more than $1)
IF OBJECT_ID('dbo.vWashInvoiceCheck', 'V') IS NOT NULL DROP VIEW dbo.vWashInvoiceCheck;
GO
CREATE VIEW dbo.vWashInvoiceCheck
AS
SELECT
    I.InvoiceID, I.VendorID,
    V.VendorName                                AS [Vendor],
    I.InvoiceNumber                             AS [Invoice Number],
    I.NoInvoiceNumber                           AS [No Invoice Number],
    I.InvoiceDate                               AS [Invoice Date],
    I.FirstWashDate                             AS [First Wash],
    I.LastWashDate                              AS [Last Wash],
    I.TruckUnits                                AS [Trucks],
    I.TrailerUnits                              AS [Trailers],
    I.UnitCount                                 AS [Units],
    I.Amount, I.FuelSurcharge                   AS [Fuel Surcharge], I.Tax, I.Total,
    I.CostSource                                AS [Cost Source],
    CASE WHEN I.UnitCount > 0 AND I.Total IS NOT NULL THEN CAST(I.Total / I.UnitCount AS decimal(12,2)) END AS [Total Per Unit],
    R.RateExpected                              AS [Rate Expected],
    CASE WHEN R.RateExpected IS NOT NULL AND I.Amount IS NOT NULL THEN I.Amount - R.RateExpected END AS [Rate Difference],
    CASE
        WHEN I.Total IS NULL AND I.Amount IS NULL THEN 'No cost'
        WHEN I.Tax IS NOT NULL AND ABS(I.Tax - ROUND((ISNULL(I.Amount, 0) + ISNULL(I.FuelSurcharge, 0)) * 0.13, 2)) > 0.05 THEN 'Check'
        WHEN ABS(ISNULL(I.Total, 0) - (ISNULL(I.Amount, 0) + ISNULL(I.FuelSurcharge, 0) + ISNULL(I.Tax, 0))) > 0.05 THEN 'Check'
        WHEN R.RateExpected IS NOT NULL AND ABS(ISNULL(I.Amount, 0) - R.RateExpected) > 1 THEN 'Check'
        ELSE 'OK'
    END                                         AS [Cost Status],
    I.Notes, I.SourceFile                       AS [Source File]
FROM dbo.WashInvoice I
JOIN dbo.WashVendor V ON V.VendorID = I.VendorID
OUTER APPLY (
    SELECT CASE WHEN (I.TruckUnits = 0 OR V.TruckRate IS NOT NULL) AND (I.TrailerUnits = 0 OR V.TrailerRate IS NOT NULL)
                 AND (V.TruckRate IS NOT NULL OR V.TrailerRate IS NOT NULL)
                THEN I.TruckUnits * ISNULL(V.TruckRate, 0) + I.TrailerUnits * ISNULL(V.TrailerRate, 0) END AS RateExpected
) AS R;
GO

-- ---------------------------------------------------------------------------
-- Logins and grants
-- wash_upload: the intranet upload / entry pages. EXECUTE on the procs and the
-- Task logging procs, SELECT for display. No direct INSERT / UPDATE / DELETE.
-- ---------------------------------------------------------------------------

IF NOT EXISTS (SELECT 1 FROM sys.server_principals WHERE name = N'wash_upload')
    CREATE LOGIN [wash_upload] WITH PASSWORD = N'Password', DEFAULT_DATABASE = [DBA], CHECK_POLICY = ON;   -- *** REPLACE the password ***
GO
IF NOT EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'wash_upload')
    CREATE USER [wash_upload] FOR LOGIN [wash_upload];
GO

GRANT EXECUTE ON dbo.usp_WashLog_Stage          TO [wash_upload];
GRANT EXECUTE ON dbo.usp_WashLog_Merge          TO [wash_upload];
GRANT EXECUTE ON dbo.usp_WashInvoice_SetCost    TO [wash_upload];
GRANT EXECUTE ON dbo.usp_WashVendor_Save        TO [wash_upload];
GRANT EXECUTE ON dbo.usp_WashVendor_Merge       TO [wash_upload];
GRANT EXECUTE ON dbo.InsertTaskDetailRecord     TO [wash_upload];
GRANT EXECUTE ON dbo.InsertTaskExecutionLog     TO [wash_upload];
GRANT EXECUTE ON dbo.UpdateTaskHeaderStatus     TO [wash_upload];
GRANT SELECT  ON dbo.WashVendor                 TO [wash_upload];
GRANT SELECT  ON dbo.WashVendorAlias            TO [wash_upload];
GRANT SELECT  ON dbo.WashInvoice                TO [wash_upload];
GRANT SELECT  ON dbo.WashLine                   TO [wash_upload];
GRANT SELECT  ON dbo.vWashLineCost              TO [wash_upload];
GRANT SELECT  ON dbo.vWashInvoiceCheck          TO [wash_upload];
GO

IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.WashVendor TO [report_ro]; GRANT SELECT ON dbo.WashVendorAlias TO [report_ro];
            GRANT SELECT ON dbo.WashInvoice TO [report_ro]; GRANT SELECT ON dbo.WashLine TO [report_ro];
            GRANT SELECT ON dbo.vWashLineCost TO [report_ro]; GRANT SELECT ON dbo.vWashInvoiceCheck TO [report_ro];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
    EXEC (N'GRANT SELECT ON dbo.WashVendor TO [reporting_svc]; GRANT SELECT ON dbo.WashVendorAlias TO [reporting_svc];
            GRANT SELECT ON dbo.WashInvoice TO [reporting_svc]; GRANT SELECT ON dbo.WashLine TO [reporting_svc];
            GRANT SELECT ON dbo.vWashLineCost TO [reporting_svc]; GRANT SELECT ON dbo.vWashInvoiceCheck TO [reporting_svc];');
GO

-- Checks after the first upload:
-- SELECT V.VendorName, COUNT(*) AS Invoices, SUM(I.UnitCount) AS Washes, MIN(I.FirstWashDate) AS FirstWash, MAX(I.LastWashDate) AS LastWash
-- FROM dbo.WashInvoice I JOIN dbo.WashVendor V ON V.VendorID = I.VendorID GROUP BY V.VendorName ORDER BY Washes DESC;
