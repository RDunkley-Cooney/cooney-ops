/*
    19_FuelSupplierBill.sql   (2026-12-12)   Run on CnySQL1 in DBA as an admin, after 07. SQL Server 2008-compatible. Safe to re-run.

    The road-fuel payables log ("NEW Cardlock Fuel - 2025.xlsx"): what each supplier billed, invoice by invoice, one tab
    per month, loaded by Import-FuelYard.ps1 (Task 31; drop it in C:\Imports\FuelYard\Inbox). No litres, only $.
      dbo.FuelSupplierBill          one row per invoice on the log (weekly invoices; Stinson: one amount per card a month).
                                    Each load REPLACES that year's rows
      dbo.FuelSupplierBillMap       the log's supplier label -> supplier, the FuelTransaction source with its purchases,
                                    and its tag in the monthly card file (Fuel Details Location "*UL*...", "*EX*...")
      dbo.vFuelSupplierBill         the invoices with the supplier
      dbo.vFuelSupplierBillMonth    per supplier and month (the log's tab): billed $ vs purchases loaded $:
                                      CardFileAmount  the monthly card file's rows with the supplier's tag
                                      DailyAmount     the supplier's own daily / statement rows (PetroPass, Esso, Stinson)
                                      LoadedAmount    the card file where it has the supplier, else the daily rows
                                      Diff / DiffPct  billed - loaded
                                    Weekly invoices bill the week before their date, so a month can be a few days off;
                                    a gap of a whole week's bill or more is what to look at.
*/
USE [DBA];
GO

IF OBJECT_ID('dbo.FuelSupplierBill', 'U') IS NULL
CREATE TABLE dbo.FuelSupplierBill (
    FuelSupplierBillID int IDENTITY(1,1) NOT NULL CONSTRAINT PK_FuelSupplierBill PRIMARY KEY,
    FuelYear       smallint       NOT NULL,
    MonthStart     date           NOT NULL,       -- the log's tab
    SupplierLabel  nvarchar(60)   NOT NULL,       -- as on the log (Petsup, W.O Stinson, Esso ...)
    InvoiceNo      nvarchar(40)   NULL,           -- Stinson: the card number
    InvoiceDate    date           NULL,
    Amount         decimal(12, 2) NOT NULL,
    SheetName      nvarchar(31)   NULL,
    SheetRow       int            NULL,
    SourceFile     nvarchar(260)  NULL,
    LoadedAt       datetime       NOT NULL CONSTRAINT DF_FuelSupplierBill_LoadedAt DEFAULT GETDATE()
);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID('dbo.FuelSupplierBill') AND name = 'IX_FuelSupplierBill_Month')
    CREATE INDEX IX_FuelSupplierBill_Month ON dbo.FuelSupplierBill (MonthStart, SupplierLabel) INCLUDE (Amount);
GO

IF OBJECT_ID('dbo.FuelSupplierBillMap', 'U') IS NULL
CREATE TABLE dbo.FuelSupplierBillMap (
    LabelLike   nvarchar(60) NOT NULL CONSTRAINT PK_FuelSupplierBillMap PRIMARY KEY,   -- LIKE on UPPER(SupplierLabel)
    Priority    int          NOT NULL,                                                -- lowest first
    Supplier    nvarchar(40) NOT NULL,
    Source      varchar(20)  NULL,       -- FuelTransaction.Source with the supplier's own purchases
    CardTag     varchar(5)   NULL,       -- the card file's Location tag: '*UL*...' -> UL
    Kind        varchar(10)  NOT NULL    -- Road / DEF
);
GO
INSERT INTO dbo.FuelSupplierBillMap (LabelLike, Priority, Supplier, Source, CardTag, Kind)
SELECT M.LabelLike, M.Priority, M.Supplier, M.Source, M.CardTag, M.Kind
FROM (SELECT N'%FLYING J%US%' AS LabelLike, 1 AS Priority, N'Shell US' AS Supplier, CAST(NULL AS varchar(20)) AS Source, CAST(NULL AS varchar(5)) AS CardTag, 'Road' AS Kind
      UNION ALL SELECT N'%FLYING J%',  2, N'Shell',        NULL,        NULL, 'Road'
      UNION ALL SELECT N'%PETSUP%',    3, N'PetroPass',    'PetroPass', 'PC', 'Road'
      UNION ALL SELECT N'%ULTRAMAR%',  4, N'Ultramar',     'Ultramar',  'UL', 'Road'
      UNION ALL SELECT N'%STINSON%',   5, N'Stinson',      'Stinson',   NULL, 'Road'
      UNION ALL SELECT N'ESSO%',       6, N'Esso',         'Esso',      'EX', 'Road'
      UNION ALL SELECT N'%CANADA CLEAN%', 7, N'Canada Clean', NULL,     NULL, 'DEF'
      UNION ALL SELECT N'%MACEWEN%',   8, N'MacEwen',      NULL,        NULL, 'DEF') M
WHERE NOT EXISTS (SELECT 1 FROM dbo.FuelSupplierBillMap X WHERE X.LabelLike = M.LabelLike);
-- Ultramar's own invoices are loaded too (2026-12-12): shown as DailyAmount next to the card file
UPDATE dbo.FuelSupplierBillMap SET Source = 'Ultramar' WHERE Supplier = N'Ultramar' AND Source IS NULL;
GO

IF OBJECT_ID('dbo.vFuelSupplierBill', 'V') IS NOT NULL DROP VIEW dbo.vFuelSupplierBill;
GO
CREATE VIEW dbo.vFuelSupplierBill
AS
SELECT B.FuelSupplierBillID, B.FuelYear, B.MonthStart, ISNULL(M.Supplier, B.SupplierLabel) AS Supplier, M.Kind, M.Source, M.CardTag,
       B.SupplierLabel, B.InvoiceNo, B.InvoiceDate, B.Amount, B.SheetName, B.SheetRow, B.SourceFile, B.LoadedAt
FROM dbo.FuelSupplierBill B
OUTER APPLY (SELECT TOP (1) X.Supplier, X.Kind, X.Source, X.CardTag FROM dbo.FuelSupplierBillMap X
             WHERE UPPER(B.SupplierLabel) LIKE X.LabelLike ORDER BY X.Priority) M;
GO

IF OBJECT_ID('dbo.vFuelSupplierBillMonth', 'V') IS NOT NULL DROP VIEW dbo.vFuelSupplierBillMonth;
GO
CREATE VIEW dbo.vFuelSupplierBillMonth
AS
WITH B AS (
    SELECT MonthStart, Supplier, MAX(Kind) AS Kind, MAX(Source) AS Source, MAX(CardTag) AS CardTag,
           COUNT(*) AS Bills, SUM(Amount) AS Billed
    FROM dbo.vFuelSupplierBill GROUP BY MonthStart, Supplier
), C AS (           -- monthly card file by tag
    SELECT CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date) AS MonthStart,
           SUBSTRING(Location, 2, CHARINDEX('*', Location, 2) - 2) AS Tag,
           COUNT(*) AS Purchases, SUM(Litres) AS Litres, SUM(Amount) AS Amount
    FROM dbo.FuelTransaction
    WHERE Source = 'CardFile' AND IsFraud = 0 AND Location LIKE '*%*%'
    GROUP BY CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date), SUBSTRING(Location, 2, CHARINDEX('*', Location, 2) - 2)
), D AS (           -- the suppliers' own rows
    SELECT CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date) AS MonthStart, Source,
           COUNT(*) AS Purchases, SUM(Litres) AS Litres, SUM(Amount) AS Amount
    FROM dbo.FuelTransaction
    WHERE Source IN ('PetroPass', 'Esso', 'Stinson', 'Ultramar') AND Direction = 'Truck' AND IsFraud = 0
    GROUP BY CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date), Source
)
SELECT B.MonthStart, B.Supplier, B.Kind, B.Bills, B.Billed,
       C.Purchases AS CardFilePurchases, C.Litres AS CardFileLitres, C.Amount AS CardFileAmount,
       D.Purchases AS DailyPurchases, D.Litres AS DailyLitres, D.Amount AS DailyAmount,
       COALESCE(C.Amount, D.Amount) AS LoadedAmount,
       CAST(CASE WHEN C.Amount IS NOT NULL THEN 'Card file' WHEN D.Amount IS NOT NULL THEN B.Source END AS varchar(20)) AS LoadedFrom,
       CAST(B.Billed - ISNULL(COALESCE(C.Amount, D.Amount), 0) AS decimal(12, 2)) AS Diff,
       CAST(CASE WHEN B.Billed <> 0 THEN 100.0 * (B.Billed - ISNULL(COALESCE(C.Amount, D.Amount), 0)) / B.Billed END AS decimal(7, 1)) AS DiffPct
FROM B
LEFT JOIN C ON C.MonthStart = B.MonthStart AND C.Tag = B.CardTag
LEFT JOIN D ON D.MonthStart = B.MonthStart AND D.Source = B.Source;
GO

/* ===== Permissions / feed ========================================================================================= */
IF DATABASE_PRINCIPAL_ID('import_svc') IS NOT NULL
    GRANT SELECT, INSERT, DELETE ON dbo.FuelSupplierBill TO import_svc;
DECLARE @r sysname, @sql nvarchar(max);
DECLARE r CURSOR LOCAL FAST_FORWARD FOR SELECT name FROM sys.database_principals WHERE name IN (N'report_ro', N'reporting_svc', N'fuel_editor');
OPEN r; FETCH NEXT FROM r INTO @r;
WHILE @@FETCH_STATUS = 0
BEGIN
    SET @sql = N'GRANT SELECT ON dbo.vFuelSupplierBill TO ' + QUOTENAME(@r) + N'; GRANT SELECT ON dbo.vFuelSupplierBillMonth TO ' + QUOTENAME(@r)
             + N'; GRANT SELECT ON dbo.FuelSupplierBillMap TO ' + QUOTENAME(@r) + N';';
    IF @r = N'fuel_editor' SET @sql = @sql + N' GRANT INSERT, UPDATE ON dbo.FuelSupplierBillMap TO [fuel_editor];';
    EXEC (@sql);
    FETCH NEXT FROM r INTO @r;
END
CLOSE r; DEALLOCATE r;
GO
IF OBJECT_ID('dbo.FeedExpectation', 'U') IS NOT NULL AND NOT EXISTS (SELECT 1 FROM dbo.FeedExpectation WHERE ExpectID = 'FUEL_SUPPLIER_BILLS')
    INSERT INTO dbo.FeedExpectation (ExpectID, FeedName, Category, TaskNumber, Kind, Match, Frequency, WeekDay, IntervalDays,
                                     DueDays, DueTime, MinCount, AllowEmpty, Active, StartDate, Note)
    VALUES ('FUEL_SUPPLIER_BILLS', N'Road fuel payables log (Cardlock Fuel workbook)', 'Import', 31, 'File', N'%CARDLOCK%FUEL%.XLSX', 'Monthly',
            NULL, NULL, 20, '17:00', 1, 0, 1, '20270101', N'Yearly workbook, one tab per month; drop it after each month is entered (2026-12-12).');
GO

/* ===== Check: the card file's tags, so the map can be put right (CardTag) ========================================= */
SELECT SUBSTRING(Location, 2, CHARINDEX('*', Location, 2) - 2) AS CardFileTag, MIN(Location) AS Example,
       COUNT(*) AS Purchases, CAST(SUM(Amount) AS decimal(12, 0)) AS Amount, MIN(TransDate) AS FirstDay, MAX(TransDate) AS LastDay
FROM dbo.FuelTransaction WHERE Source = 'CardFile' AND Location LIKE '*%*%'
GROUP BY SUBSTRING(Location, 2, CHARINDEX('*', Location, 2) - 2) ORDER BY Purchases DESC;
SELECT * FROM dbo.FuelSupplierBillMap ORDER BY Priority;
GO
