/*
    07_FuelTransaction.sql   (2026-11-24; Esso 2026-12-06; PetroPass driver from card 2026-12-10)   Run on CnySQL1 in DBA as an admin, after 01-06 (and the tank monitor's 01).
    Safe to re-run.

    ONE TABLE FOR ALL FUEL: dbo.FuelTransaction, one row per fuel transaction from every source.

      Source        Direction  Comes from                                     Loaded by
      ------------  ---------  ---------------------------------------------  ------------------------------------------
      PetroPass     Truck      PetroPass daily "Purchase Details by Card"     Import-FuelYard.ps1, straight into this table
      Stinson       Truck      Stinson monthly statement, card purchases      Import-FuelYard.ps1, straight into this table
      Esso          Truck      Esso card transactions (Transactions.xlsx,     Import-FuelYard.ps1, straight into this table
                               daily, 2026-12-06)
                               (its bulk deliveries go in as Invoice rows via dbo.FuelYardInvoice)
      CardFile      Truck      monthly Fuel Detail file (dbo.FuelDetail)      usp_FuelTransactionRefresh
      YardPump      Truck      yard pump system (dbo.FuelYardTrans)           usp_FuelTransactionRefresh
      YardSheet     Tank       Yard Fuel workbook (dbo.FuelYardDelivery)      usp_FuelTransactionRefresh
      Invoice       Tank       bulk supplier invoices (dbo.FuelYardInvoice)   usp_FuelTransactionRefresh
      TankMonitor   Tank       tank monitor deliveries (dbo.FuelTankDelivery) usp_FuelTransactionRefresh

    The other tables stay as each import's copy of its files; reports read FuelTransaction.
    usp_FuelTransactionRefresh runs at the end of every Import-FuelYard run (hourly), so changes from any import
    (including the monthly Fuel Detail file) are in within the hour. It can also be run by hand.

    The same fill often arrives twice (PetroPass daily + the monthly card file; a yard pump fill + its *YF* card
    row; a sheet delivery + its invoice + the tank monitor's reading). So each row has:
      MatchedToID   the row in the other source it is the same fill as
      MatchStatus   Match / Close / Qty differs / Unmatched ...
      Tier          Daily (suppliers / yard, provisional) or Monthly (CardFile: the fuel tax company's file, final)
      Counted       1 = include in totals. Exactly one row of each matched pair is counted:
        Truck   by the month's status in dbo.FuelMonth (2026-11-24; no row = Open):
                  Open / Reconciled: daily rows counted; a monthly row only when no daily row matches it
                                     (suppliers with no daily feed)
                  Closed:            monthly rows counted; daily rows kept as detail, not counted
        Tank    the invoice is counted (actual cost); a sheet row with no invoice is counted; tank monitor rows
                are measurements, never counted.
    ALWAYS FILTER Counted = 1 WHEN ADDING UP LITRES OR COST.

      dbo.vFuelTransaction       the table + MonthStart, CostPerLitre, the matched row's source
      dbo.vFuelTransactionMonth  counted litres / cost per month, direction, site, product and source
      dbo.FuelMonth, dbo.usp_FuelMonthSet, dbo.usp_FuelTransactionCount  month close (see below)
      Reconciliation views: script 08.
*/
USE [DBA];
GO

IF OBJECT_ID('dbo.FuelTransaction', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.FuelTransaction (
        FuelTransactionID   int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_FuelTransaction PRIMARY KEY,
        Source              varchar(20)     NOT NULL,       -- PetroPass / Stinson / Esso / Ultramar / CardFile / YardPump / YardSheet / Invoice / TankMonitor
        Direction           varchar(5)      NOT NULL,       -- Truck / Tank
        SourceKey           varchar(100)    NOT NULL,       -- unique within Source (the landing table's ID, or PetroPass card|time|product|litres)
        SourceID            int             NULL,           -- the landing table's ID (FuelDetail.id, FuelYardTransID, ...)
        TransDate           date            NOT NULL,
        TransDateTime       datetime        NULL,           -- when the source has a time
        VehicleNumber       varchar(20)     NULL,           -- truck (Direction Truck)
        DriverName          varchar(100)    NULL,
        CardNumber          varchar(30)     NULL,
        Site                varchar(30)     NULL,           -- yard: BELLEVILLE / BRANTFORD (yard pumps, tanks, *YF* rows)
        Location            varchar(150)    NULL,           -- where (address / station)
        City                varchar(60)     NULL,
        Province            varchar(3)      NULL,
        Supplier            varchar(60)     NULL,           -- PetroPass, Esso-Crewchief, Durham, Stinson, ...
        ProductType         varchar(10)     NULL,           -- Diesel / DEF / Other
        ProductName         varchar(60)     NULL,           -- as the source names it (DSL-LS, DEF BULK, DIESEL CLR ...)
        Litres              decimal(12, 2)  NULL,
        UnitPrice           decimal(9, 4)   NULL,           -- $ / litre as given by the source
        Amount              decimal(12, 2)  NULL,           -- total $ for the transaction
        SubTotal            decimal(12, 2)  NULL,           -- invoices: before taxes
        FET                 decimal(12, 2)  NULL,
        PRT                 decimal(12, 2)  NULL,
        HST                 decimal(12, 2)  NULL,
        TaxTotal            decimal(12, 2)  NULL,
        Odometer            int             NULL,           -- as keyed / read (PetroPass km)
        InvoiceNo           varchar(30)     NULL,
        DocumentNo          varchar(30)     NULL,           -- PetroPass document #, pump transaction #
        BOL                 varchar(30)     NULL,
        Account             varchar(100)    NULL,
        Counted             bit             NOT NULL CONSTRAINT DF_FuelTransaction_Counted DEFAULT 1,
        MatchedToID         int             NULL,           -- FuelTransactionID of the same fill in another source
        MatchStatus         varchar(30)     NULL,
        SourceFile          varchar(260)    NULL,
        LoadedAt            datetime        NOT NULL CONSTRAINT DF_FuelTransaction_Loaded DEFAULT GETDATE(),
        UpdatedAt           datetime        NULL
    );
    CREATE UNIQUE INDEX UX_FuelTransaction_Source ON dbo.FuelTransaction (Source, SourceKey);
    CREATE INDEX IX_FuelTransaction_Date ON dbo.FuelTransaction (TransDate, Direction) INCLUDE (Counted, Litres, Amount);
    CREATE INDEX IX_FuelTransaction_Vehicle ON dbo.FuelTransaction (VehicleNumber, TransDate);
END
GO

-- Tier: Daily (straight from the suppliers / yard: provisional) or Monthly (fuel tax company: final)
IF COL_LENGTH('dbo.FuelTransaction', 'Tier') IS NULL
    ALTER TABLE dbo.FuelTransaction ADD Tier AS (CAST(CASE WHEN Source = 'CardFile' THEN 'Monthly' ELSE 'Daily' END AS varchar(7))) PERSISTED;
GO

-- PetroPass Fuel Pricing Report tax split (2026-11-26). FET / PRT (provincial fuel tax) / CarbonTax / UrbanTax are the
-- report's memo rates x litres (already inside the price); SubTotal = Ex GST/HST, TaxTotal = HST + PST, PricedAmount =
-- the report's Fuel $ (Amount stays as the Purchase Details report gave it), PricingFile = the report it came from.
IF COL_LENGTH('dbo.FuelTransaction', 'CarbonTax') IS NULL    ALTER TABLE dbo.FuelTransaction ADD CarbonTax decimal(12, 2) NULL;
IF COL_LENGTH('dbo.FuelTransaction', 'UrbanTax') IS NULL     ALTER TABLE dbo.FuelTransaction ADD UrbanTax decimal(12, 2) NULL;
IF COL_LENGTH('dbo.FuelTransaction', 'PST') IS NULL          ALTER TABLE dbo.FuelTransaction ADD PST decimal(12, 2) NULL;
IF COL_LENGTH('dbo.FuelTransaction', 'PricedAmount') IS NULL ALTER TABLE dbo.FuelTransaction ADD PricedAmount decimal(12, 2) NULL;
IF COL_LENGTH('dbo.FuelTransaction', 'PricingFile') IS NULL  ALTER TABLE dbo.FuelTransaction ADD PricingFile varchar(260) NULL;
-- yard pump rows (2026-11-26): which pump, the vehicle card, km since the truck's last yard fill
-- PetroPass pricing report's Price $ / L (before GST/HST, before the PFT it lists separately) (2026-11-26)
IF COL_LENGTH('dbo.FuelTransaction', 'PriceBeforeTax') IS NULL ALTER TABLE dbo.FuelTransaction ADD PriceBeforeTax decimal(9, 4) NULL;
IF COL_LENGTH('dbo.FuelTransaction', 'Pump') IS NULL         ALTER TABLE dbo.FuelTransaction ADD Pump varchar(60) NULL;
IF COL_LENGTH('dbo.FuelTransaction', 'VehicleCard') IS NULL  ALTER TABLE dbo.FuelTransaction ADD VehicleCard varchar(30) NULL;
IF COL_LENGTH('dbo.FuelTransaction', 'DriverCard') IS NULL   ALTER TABLE dbo.FuelTransaction ADD DriverCard varchar(30) NULL;
IF COL_LENGTH('dbo.FuelTransaction', 'DistanceSinceLast') IS NULL ALTER TABLE dbo.FuelTransaction ADD DistanceSinceLast int NULL;
-- PetroPass driver from the card (2026-12-10): a PetroPass card follows its driver, so a purchase whose report had no driver
-- (Purchase Details by Date, Fuel Pricing Report) gets the driver named on the same card's nearest Purchase Details by
-- Card row (within 90 days). Kept apart from DriverName, so a report that names the driver always wins; recomputed by
-- every refresh. vFuelTransaction shows DriverName = the report's, else this one, and DriverFrom = Report / Card.
IF COL_LENGTH('dbo.FuelTransaction', 'CardDriverName') IS NULL ALTER TABLE dbo.FuelTransaction ADD CardDriverName varchar(100) NULL;
-- fraud (2026-12-10): 1 = marked on the Intranet's Fraud Charges page (dbo.FuelTransactionFraud), set by usp_FuelFraudApply
-- (script 17). Left out of vFuelTransaction and every report view; never Counted.
IF COL_LENGTH('dbo.FuelTransaction', 'IsFraud') IS NULL ALTER TABLE dbo.FuelTransaction ADD IsFraud bit NOT NULL CONSTRAINT DF_FuelTransaction_IsFraud DEFAULT 0;
-- yard fob -> truck by date (2026-12-12): the unit the pump system recorded, before dbo.FuelYardCardUnit moved the fill
-- to the truck the fob was really in (a driver keeps his fob when he gets a new truck; ProFuel shows the fob's current
-- unit on every fill, old ones too). VehicleNumber = the truck after that.
IF COL_LENGTH('dbo.FuelTransaction', 'PumpUnit') IS NULL ALTER TABLE dbo.FuelTransaction ADD PumpUnit varchar(20) NULL;
GO

-- ---------------------------------------------------------------------------
-- dbo.FuelYardCardUnit: which truck a yard vehicle fob was in, by date (2026-12-12, script 18 fills it)
--   'Pay sheet' rows are learned from the broker pay sheets (yard fills matched to pay-sheet yard lines: same day,
--   same litres) and rebuilt by usp_FuelYardCardUnitLearn; 'Manual' rows are entered by hand and always win.
--   A yard pump fill whose fob and date fall in a row goes to that row's truck; otherwise to the pump's unit.
-- ---------------------------------------------------------------------------
IF OBJECT_ID('dbo.FuelYardCardUnit', 'U') IS NULL
    CREATE TABLE dbo.FuelYardCardUnit (
        FuelYardCardUnitID int IDENTITY(1,1) NOT NULL CONSTRAINT PK_FuelYardCardUnit PRIMARY KEY,
        VehicleCard     varchar(30)     NOT NULL,       -- the fob (FuelTransaction.VehicleCard, e.g. 80010155159)
        FromDate        date            NULL,           -- NULL = from the start
        ToDate          date            NULL,           -- NULL = open-ended
        UnitNumber      varchar(20)     NOT NULL,       -- the truck the fob was in
        Source          varchar(10)     NOT NULL CONSTRAINT CK_FuelYardCardUnit_Source CHECK (Source IN ('Manual', 'Pay sheet')),
        PumpUnit        varchar(20)     NULL,           -- what the pump system calls the fob now
        Matches         int             NULL,           -- Pay sheet: fills matched to the pay sheet in this range
        Note            varchar(200)    NULL,
        UpdatedBy       varchar(50)     NULL,
        UpdatedAt       datetime        NOT NULL CONSTRAINT DF_FuelYardCardUnit_Upd DEFAULT GETDATE()
    );
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_FuelTransaction_Card' AND object_id = OBJECT_ID('dbo.FuelTransaction'))
    CREATE INDEX IX_FuelTransaction_Card ON dbo.FuelTransaction (Source, CardNumber, TransDate) INCLUDE (ProductName, Litres, TransDateTime);
GO

-- ---------------------------------------------------------------------------
-- dbo.FuelMonth: month close (2026-11-24). No row = Open.
--   Open        month in progress: totals use the daily rows (monthly rows only where no daily row matches them)
--   Reconciled  the monthly files are in and matched, exceptions reviewed (same counting as Open)
--   Closed      signed off: totals use the monthly (fuel tax company) rows; daily truck rows stay as detail only
--   Set from the Intranet's Fuel Reconciliation page through dbo.usp_FuelMonthSet. Replaces FuelYardSetting.UseCardData
--   for FuelTransaction (UseCardData now only drives the older vFuelYard view).
-- ---------------------------------------------------------------------------
IF OBJECT_ID('dbo.FuelMonth', 'U') IS NULL
    CREATE TABLE dbo.FuelMonth (
        MonthStart      date            NOT NULL CONSTRAINT PK_FuelMonth PRIMARY KEY,
        Status          varchar(12)     NOT NULL CONSTRAINT CK_FuelMonth_Status CHECK (Status IN ('Open', 'Reconciled', 'Closed')),
        ReconciledBy    varchar(50)     NULL,
        ReconciledAt    datetime        NULL,
        ClosedBy        varchar(50)     NULL,
        ClosedAt        datetime        NULL,
        Notes           varchar(1000)   NULL,
        UpdatedBy       varchar(50)     NULL,
        UpdatedAt       datetime        NULL
    );
GO

-- ---------------------------------------------------------------------------
-- dbo.FuelCardVehicle: which truck a supplier's fuel card is in (2026-11-24, Stinson statement)
--   Stinson's statement lists purchases by card ("CARD 7000515662400011 UNIT - 1"), not by truck. Each purchase
--   takes its truck from the card file (FuelDetail) row it matches; the refresh then records each card's usual
--   truck here (Method 'Learned', most frequent over the last 90 days) and uses it for purchases that match
--   nothing. A 'Manual' row (entered by hand / from the Intranet) always wins and is never overwritten.
-- ---------------------------------------------------------------------------
IF OBJECT_ID('dbo.FuelCardVehicle', 'U') IS NULL
    CREATE TABLE dbo.FuelCardVehicle (
        Supplier        varchar(60)     NOT NULL,
        CardNumber      varchar(30)     NOT NULL,
        VehicleNumber   varchar(20)     NOT NULL,
        Method          varchar(10)     NOT NULL CONSTRAINT CK_FuelCardVehicle_Method CHECK (Method IN ('Manual', 'Learned')),
        Matches         int             NULL,           -- Learned: matched purchases it is based on
        UpdatedBy       varchar(50)     NULL,
        UpdatedAt       datetime        NOT NULL CONSTRAINT DF_FuelCardVehicle_Upd DEFAULT GETDATE(),
        CONSTRAINT PK_FuelCardVehicle PRIMARY KEY (Supplier, CardNumber)
    );
GO

-- Counted, per the rules in the header. Called by usp_FuelTransactionRefresh and usp_FuelMonthSet.
IF OBJECT_ID('dbo.usp_FuelTransactionCount', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_FuelTransactionCount;
GO
CREATE PROCEDURE dbo.usp_FuelTransactionCount
AS
BEGIN
    SET NOCOUNT ON;
    UPDATE F
    SET Counted = CASE
            WHEN F.IsFraud = 1 THEN 0                       -- marked as fraud (2026-12-10)
            WHEN F.Source = 'TankMonitor' THEN 0
            WHEN F.Source = 'Invoice' THEN 1
            WHEN F.Source = 'YardSheet' THEN CASE WHEN F.MatchedToID IS NULL THEN 1 ELSE 0 END
            WHEN F.Direction = 'Truck' AND F.Tier = 'Monthly' THEN CASE WHEN M.Status = 'Closed' OR F.MatchedToID IS NULL THEN 1 ELSE 0 END
            WHEN F.Direction = 'Truck' AND F.Tier = 'Daily'   THEN CASE WHEN M.Status = 'Closed' THEN 0 ELSE 1 END
            ELSE 1 END
    FROM dbo.FuelTransaction AS F
    LEFT JOIN dbo.FuelMonth AS M ON M.MonthStart = DATEADD(month, DATEDIFF(month, 0, F.TransDate), 0);
END
GO

-- set a month's status (the Intranet page calls this) and recount straight away
IF OBJECT_ID('dbo.usp_FuelMonthSet', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_FuelMonthSet;
GO
CREATE PROCEDURE dbo.usp_FuelMonthSet
    @MonthStart date, @Status varchar(12), @By varchar(50), @Notes varchar(1000) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    IF @Status NOT IN ('Open', 'Reconciled', 'Closed') BEGIN RAISERROR('Status must be Open, Reconciled or Closed.', 16, 1); RETURN; END
    SET @MonthStart = DATEADD(month, DATEDIFF(month, 0, @MonthStart), 0);

    IF NOT EXISTS (SELECT 1 FROM dbo.FuelMonth WHERE MonthStart = @MonthStart)
        INSERT INTO dbo.FuelMonth (MonthStart, Status) VALUES (@MonthStart, 'Open');

    UPDATE dbo.FuelMonth
    SET Status = @Status,
        ReconciledBy = CASE WHEN @Status IN ('Reconciled', 'Closed') AND ReconciledBy IS NULL THEN @By WHEN @Status = 'Open' THEN NULL ELSE ReconciledBy END,
        ReconciledAt = CASE WHEN @Status IN ('Reconciled', 'Closed') AND ReconciledAt IS NULL THEN GETDATE() WHEN @Status = 'Open' THEN NULL ELSE ReconciledAt END,
        ClosedBy = CASE WHEN @Status = 'Closed' THEN @By ELSE NULL END,
        ClosedAt = CASE WHEN @Status = 'Closed' THEN GETDATE() ELSE NULL END,
        Notes = COALESCE(@Notes, Notes), UpdatedBy = @By, UpdatedAt = GETDATE()
    WHERE MonthStart = @MonthStart;

    EXEC dbo.usp_FuelTransactionCount;
    SELECT * FROM dbo.FuelMonth WHERE MonthStart = @MonthStart;
END
GO

-- ---------------------------------------------------------------------------
-- usp_FuelTransactionRefresh: merge the landing tables in, then match and set Counted
-- ---------------------------------------------------------------------------
IF OBJECT_ID('dbo.usp_FuelTransactionRefresh', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_FuelTransactionRefresh;
GO
CREATE PROCEDURE dbo.usp_FuelTransactionRefresh
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;

    CREATE TABLE #S (
        Source varchar(20) NOT NULL, Direction varchar(5) NOT NULL, SourceKey varchar(100) NOT NULL, SourceID int NULL,
        TransDate date NOT NULL, TransDateTime datetime NULL, VehicleNumber varchar(20) NULL, DriverName varchar(100) NULL,
        CardNumber varchar(30) NULL, Site varchar(30) NULL, Location varchar(150) NULL, City varchar(60) NULL, Province varchar(3) NULL,
        Supplier varchar(60) NULL, ProductType varchar(10) NULL, ProductName varchar(60) NULL,
        Litres decimal(12, 2) NULL, UnitPrice decimal(9, 4) NULL, Amount decimal(12, 2) NULL,
        SubTotal decimal(12, 2) NULL, FET decimal(12, 2) NULL, PRT decimal(12, 2) NULL, HST decimal(12, 2) NULL, TaxTotal decimal(12, 2) NULL,
        Odometer int NULL, InvoiceNo varchar(30) NULL, DocumentNo varchar(30) NULL, BOL varchar(30) NULL, Account varchar(100) NULL,
        SourceFile varchar(260) NULL, Pump varchar(60) NULL, VehicleCard varchar(30) NULL, DistanceSinceLast int NULL, DriverCard varchar(30) NULL,
        PumpUnit varchar(20) NULL,
        PRIMARY KEY (Source, SourceKey)
    );

    -- yard fob -> truck by date, learned from the broker pay sheets (script 18, 2026-12-12)
    IF OBJECT_ID('dbo.usp_FuelYardCardUnitLearn', 'P') IS NOT NULL
        EXEC dbo.usp_FuelYardCardUnitLearn @Quiet = 1;

    -- CardFile: monthly Fuel Detail. Location "*EX*Esso-Crewchief,TORONTO" -> tag EX, supplier, city
    INSERT INTO #S (Source, Direction, SourceKey, SourceID, TransDate, VehicleNumber, Site, Location, City, Province, Supplier,
                    ProductType, ProductName, Litres, UnitPrice, Amount, InvoiceNo, SourceFile)
    SELECT 'CardFile', 'Truck', CAST(D.id AS varchar(20)), D.id, D.PurchaseDate, LTRIM(RTRIM(D.VehicleNumber)),
           CASE WHEN X.Tag = 'YF' THEN UPPER(LTRIM(RTRIM(X.City))) END,
           LEFT(D.Location, 150), LEFT(LTRIM(RTRIM(X.City)), 60), D.StateProvince, LEFT(LTRIM(RTRIM(X.Supp)), 60),
           CASE WHEN D.FuelType LIKE '%DEF%' OR D.FuelType LIKE '%EXHAUST%' OR D.FuelType LIKE '%UREA%' THEN 'DEF'
                WHEN D.FuelType LIKE '%DIESEL%' OR D.FuelType LIKE '%DSL%' OR D.FuelType IS NULL THEN 'Diesel' ELSE 'Other' END,
           D.FuelType, D.Litres, NULLIF(D.CostPerLitre, 0), D.TotalCost, NULLIF(LTRIM(RTRIM(D.Invoice)), ''), D.SourceFileName
    FROM dbo.FuelDetail AS D
    CROSS APPLY (SELECT CASE WHEN D.Location LIKE '*%*%' THEN SUBSTRING(D.Location, 2, CHARINDEX('*', D.Location, 2) - 2) END AS Tag,
                        CASE WHEN D.Location LIKE '*%*%' THEN SUBSTRING(D.Location, CHARINDEX('*', D.Location, 2) + 1, 300) ELSE D.Location END AS Rest) AS T
    CROSS APPLY (SELECT T.Tag,
                        LEFT(T.Rest, CHARINDEX(',', T.Rest + ',') - 1) AS Supp,
                        CASE WHEN CHARINDEX(',', T.Rest) > 0 THEN SUBSTRING(T.Rest, CHARINDEX(',', T.Rest) + 1, 100) END AS City) AS X
    WHERE D.PurchaseDate IS NOT NULL;

    -- YardPump: yard pump transactions
    INSERT INTO #S (Source, Direction, SourceKey, SourceID, TransDate, TransDateTime, VehicleNumber, DriverName, CardNumber, Site, Location,
                    Supplier, ProductType, ProductName, Litres, UnitPrice, Amount, SubTotal, TaxTotal, Odometer, DocumentNo, Account,
                    Pump, VehicleCard, DistanceSinceLast, DriverCard, PumpUnit)
    SELECT 'YardPump', 'Truck', CAST(P.FuelYardTransID AS varchar(20)), P.FuelYardTransID, P.TransDate, P.TransDateTime,
           LEFT(COALESCE(U.UnitNumber, P.VehicleNumber), 20),                        -- the fob's truck on that date (2026-12-12)
           LEFT(P.DriverName, 100), LEFT(COALESCE(P.VehicleCardLong, NULLIF(P.VehicleCardNumber, '0')), 30), UPPER(LEFT(P.Site, 30)), LEFT(P.Site, 150),
           'Yard', P.ProductType, LEFT(P.ProductName, 60), P.Litres, P.Price, P.Total,
           P.TotalBeforeTax, CASE WHEN COALESCE(P.Tax1, P.Tax2, P.Tax3) IS NOT NULL THEN ISNULL(P.Tax1, 0) + ISNULL(P.Tax2, 0) + ISNULL(P.Tax3, 0) END,
           P.Odometer, CAST(P.TransNo AS varchar(30)), LEFT(P.Account, 100),
           P.PumpLabel, LEFT(COALESCE(P.VehicleCardLong, NULLIF(P.VehicleCardNumber, '0')), 30), P.DistanceSinceLast,
           LEFT(COALESCE(P.DriverCardLong, NULLIF(P.DriverCardNumber, '0')), 30),
           CASE WHEN U.UnitNumber IS NOT NULL THEN LEFT(P.VehicleNumber, 20) END
    FROM dbo.vFuelYardTrans AS P
    OUTER APPLY (SELECT TOP (1) M.UnitNumber FROM dbo.FuelYardCardUnit AS M
                 WHERE M.VehicleCard = LEFT(COALESCE(P.VehicleCardLong, NULLIF(P.VehicleCardNumber, '0')), 30)
                   AND (M.FromDate IS NULL OR P.TransDate >= M.FromDate) AND (M.ToDate IS NULL OR P.TransDate <= M.ToDate)
                 ORDER BY CASE M.Source WHEN 'Manual' THEN 0 ELSE 1 END, M.FromDate DESC) AS U;

    -- YardSheet: bulk deliveries on the Yard Fuel workbook (DEF rows have only a month)
    INSERT INTO #S (Source, Direction, SourceKey, SourceID, TransDate, Site, Supplier, ProductType, ProductName, Litres, UnitPrice, Amount,
                    InvoiceNo, SourceFile)
    SELECT 'YardSheet', 'Tank', CAST(Y.FuelYardDeliveryID AS varchar(20)), Y.FuelYardDeliveryID, COALESCE(Y.DeliveryDate, Y.MonthStart), Y.Site,
           Y.Supplier, Y.ProductType, Y.ProductType, Y.Litres, Y.PricePerLitre, Y.TotalCost, Y.Invoice, Y.SourceFile
    FROM dbo.FuelYardDelivery AS Y;

    -- Invoice: bulk supplier invoices; Site = the yard the cost belongs to (Intranet fixes applied)
    INSERT INTO #S (Source, Direction, SourceKey, SourceID, TransDate, Site, Location, Supplier, ProductType, ProductName, Litres, UnitPrice,
                    Amount, SubTotal, FET, PRT, HST, TaxTotal, InvoiceNo, BOL, Account, SourceFile)
    SELECT 'Invoice', 'Tank', CAST(I.FuelYardInvoiceID AS varchar(20)), I.FuelYardInvoiceID, ISNULL(I.InvoiceDate, CAST(I.LoadedAt AS date)),
           C.CostSite, LEFT(I.DeliveryAddress, 150), I.Supplier, V.ProductType, V.Description, V.Litres, V.UnitPrice,
           I.TotalDue, I.SubTotal, I.FET, I.PRT, I.HST, I.TaxTotal, I.InvoiceNo, I.BOL, I.AccountNo, I.SourceFile
    FROM dbo.FuelYardInvoice AS I
    JOIN dbo.vFuelYardInvoice AS V ON V.FuelYardInvoiceID = I.FuelYardInvoiceID
    JOIN dbo.vFuelYardInvoiceCost AS C ON C.FuelYardInvoiceID = I.FuelYardInvoiceID;

    -- TankMonitor: measured deliveries into yard tanks (only if the tank monitor import is installed)
    IF OBJECT_ID('dbo.FuelTankDelivery', 'U') IS NOT NULL
        EXEC (N'INSERT INTO #S (Source, Direction, SourceKey, SourceID, TransDate, TransDateTime, Site, ProductType, ProductName, Litres, SourceFile)
                SELECT ''TankMonitor'', ''Tank'', CAST(T.FuelTankDeliveryID AS varchar(20)), T.FuelTankDeliveryID, CAST(T.StartTime AS date), T.StartTime,
                       T.Site, CASE WHEN T.Product LIKE ''%DEF%'' THEN ''DEF'' ELSE ''Diesel'' END, LEFT(T.Product, 60),
                       ISNULL(T.DeliveredNetL, T.DeliveredGrossL), T.SourceFile
                FROM dbo.FuelTankDelivery AS T;');

    BEGIN TRAN;

    -- merge the managed sources (PetroPass rows are written by the import and left alone here)
    MERGE dbo.FuelTransaction AS F
    USING #S AS S ON F.Source = S.Source AND F.SourceKey = S.SourceKey
    WHEN MATCHED AND EXISTS (
            SELECT S.TransDate, S.TransDateTime, S.VehicleNumber, S.DriverName, S.CardNumber, S.Site, S.Location, S.City, S.Province, S.Supplier,
                   S.ProductType, S.ProductName, S.Litres, S.UnitPrice, S.Amount, S.SubTotal, S.FET, S.PRT, S.HST, S.TaxTotal, S.Odometer,
                   S.InvoiceNo, S.DocumentNo, S.BOL, S.Account, S.SourceFile, S.Pump, S.VehicleCard, S.DistanceSinceLast, S.DriverCard, S.PumpUnit
            EXCEPT
            SELECT F.TransDate, F.TransDateTime, F.VehicleNumber, F.DriverName, F.CardNumber, F.Site, F.Location, F.City, F.Province, F.Supplier,
                   F.ProductType, F.ProductName, F.Litres, F.UnitPrice, F.Amount, F.SubTotal, F.FET, F.PRT, F.HST, F.TaxTotal, F.Odometer,
                   F.InvoiceNo, F.DocumentNo, F.BOL, F.Account, F.SourceFile, F.Pump, F.VehicleCard, F.DistanceSinceLast, F.DriverCard, F.PumpUnit)
        THEN UPDATE SET TransDate = S.TransDate, TransDateTime = S.TransDateTime, VehicleNumber = S.VehicleNumber, DriverName = S.DriverName,
                        CardNumber = S.CardNumber, Site = S.Site, Location = S.Location, City = S.City, Province = S.Province,
                        Supplier = S.Supplier, ProductType = S.ProductType, ProductName = S.ProductName, Litres = S.Litres,
                        UnitPrice = S.UnitPrice, Amount = S.Amount, SubTotal = S.SubTotal, FET = S.FET, PRT = S.PRT, HST = S.HST,
                        TaxTotal = S.TaxTotal, Odometer = S.Odometer, InvoiceNo = S.InvoiceNo, DocumentNo = S.DocumentNo, BOL = S.BOL,
                        Account = S.Account, SourceFile = S.SourceFile, SourceID = S.SourceID,
                        Pump = S.Pump, VehicleCard = S.VehicleCard, DistanceSinceLast = S.DistanceSinceLast, DriverCard = S.DriverCard,
                        PumpUnit = S.PumpUnit, UpdatedAt = GETDATE()
    WHEN NOT MATCHED BY TARGET
        THEN INSERT (Source, Direction, SourceKey, SourceID, TransDate, TransDateTime, VehicleNumber, DriverName, CardNumber, Site, Location,
                     City, Province, Supplier, ProductType, ProductName, Litres, UnitPrice, Amount, SubTotal, FET, PRT, HST, TaxTotal,
                     Odometer, InvoiceNo, DocumentNo, BOL, Account, SourceFile, Pump, VehicleCard, DistanceSinceLast, DriverCard, PumpUnit)
             VALUES (S.Source, S.Direction, S.SourceKey, S.SourceID, S.TransDate, S.TransDateTime, S.VehicleNumber, S.DriverName, S.CardNumber,
                     S.Site, S.Location, S.City, S.Province, S.Supplier, S.ProductType, S.ProductName, S.Litres, S.UnitPrice, S.Amount,
                     S.SubTotal, S.FET, S.PRT, S.HST, S.TaxTotal, S.Odometer, S.InvoiceNo, S.DocumentNo, S.BOL, S.Account, S.SourceFile,
                     S.Pump, S.VehicleCard, S.DistanceSinceLast, S.DriverCard, S.PumpUnit)
    WHEN NOT MATCHED BY SOURCE AND F.Source IN ('CardFile', 'YardPump', 'YardSheet', 'Invoice', 'TankMonitor')
        THEN DELETE;

    -- ---- matching ------------------------------------------------------------
    CREATE TABLE #M (A int NOT NULL, B int NOT NULL, MatchStatus varchar(30) NULL);   -- A = daily / sheet side, B = card file / invoice side

    -- yard pump <-> card file *YF* (pairs made by usp_FuelYardMatch)
    INSERT INTO #M (A, B, MatchStatus)
    SELECT P.FuelTransactionID, C.FuelTransactionID, M.MatchStatus
    FROM dbo.FuelYardCardMatch AS M
    JOIN dbo.FuelTransaction AS P ON P.Source = 'YardPump' AND P.SourceID = M.FuelYardTransID
    JOIN dbo.FuelTransaction AS C ON C.Source = 'CardFile' AND C.SourceID = M.FuelDetailID;

    -- PetroPass / Stinson / Esso / Ultramar <-> card file: same truck and product, closest litres within 1 L, one to one;
    -- same day first, then the day before / after (fills around midnight, the card file's date)
    DECLARE @n int, @days int = 0;
    WHILE @days <= 1
    BEGIN
    SET @n = 1;
    WHILE @n > 0
    BEGIN
        ;WITH Cand AS (
            SELECT P.FuelTransactionID AS A, C.FuelTransactionID AS B,
                   ROW_NUMBER() OVER (PARTITION BY P.FuelTransactionID ORDER BY ABS(P.Litres - C.Litres), C.FuelTransactionID) AS ra,
                   ROW_NUMBER() OVER (PARTITION BY C.FuelTransactionID ORDER BY ABS(P.Litres - C.Litres), P.FuelTransactionID) AS rb
            FROM dbo.FuelTransaction AS P
            JOIN dbo.FuelTransaction AS C
              ON C.Source = 'CardFile' AND C.VehicleNumber = P.VehicleNumber AND ABS(DATEDIFF(day, C.TransDate, P.TransDate)) <= @days
             AND C.ProductType = P.ProductType AND ABS(C.Litres - P.Litres) <= 1
            WHERE P.Source IN ('PetroPass', 'Stinson', 'Esso', 'Ultramar') AND P.VehicleNumber IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM #M WHERE #M.A = P.FuelTransactionID OR #M.B = P.FuelTransactionID)
              AND NOT EXISTS (SELECT 1 FROM #M WHERE #M.A = C.FuelTransactionID OR #M.B = C.FuelTransactionID)
        )
        INSERT INTO #M (A, B, MatchStatus)
        SELECT A, B, CASE WHEN @days = 0 THEN 'Match' ELSE 'Match (1 day apart)' END FROM Cand WHERE ra = 1 AND rb = 1;
        SET @n = @@ROWCOUNT;
    END
    SET @days = @days + 1;
    END

    -- supplier purchases with no truck yet (Stinson statement): same product, day +/- 1, litres within 0.05 L,
    -- and only where exactly one card file row fits (and that row fits only this purchase)
    ;WITH Cand AS (
        SELECT P.FuelTransactionID AS A, C.FuelTransactionID AS B,
               COUNT(*) OVER (PARTITION BY P.FuelTransactionID) AS na,
               COUNT(*) OVER (PARTITION BY C.FuelTransactionID) AS nb
        FROM dbo.FuelTransaction AS P
        JOIN dbo.FuelTransaction AS C
          ON C.Source = 'CardFile' AND C.ProductType = P.ProductType AND ABS(DATEDIFF(day, C.TransDate, P.TransDate)) <= 1
         AND ABS(C.Litres - P.Litres) <= 0.05
        WHERE P.Source IN ('PetroPass', 'Stinson', 'Esso', 'Ultramar') AND P.VehicleNumber IS NULL
          AND NOT EXISTS (SELECT 1 FROM #M WHERE #M.A = P.FuelTransactionID OR #M.B = P.FuelTransactionID)
          AND NOT EXISTS (SELECT 1 FROM #M WHERE #M.A = C.FuelTransactionID OR #M.B = C.FuelTransactionID)
    )
    INSERT INTO #M (A, B, MatchStatus)
    SELECT A, B, 'Match (by litres)' FROM Cand WHERE na = 1 AND nb = 1;

    -- sheet <-> invoice (with the Intranet's fixes)
    INSERT INTO #M (A, B, MatchStatus)
    SELECT S.FuelTransactionID, I.FuelTransactionID, X.InvoiceStatus
    FROM dbo.vFuelYardDeliveryInvoice AS X
    JOIN dbo.FuelTransaction AS S ON S.Source = 'YardSheet' AND S.SourceID = X.FuelYardDeliveryID
    JOIN dbo.FuelTransaction AS I ON I.Source = 'Invoice' AND I.SourceID = X.FuelYardInvoiceID
    WHERE X.FuelYardDeliveryID IS NOT NULL AND X.FuelYardInvoiceID IS NOT NULL;

    -- tank monitor -> sheet (one way: the tank row points at the sheet row)
    CREATE TABLE #T (TankID int NOT NULL, SheetID int NOT NULL, MatchStatus varchar(30) NULL);
    IF OBJECT_ID('dbo.vFuelYardDeliveryTankCheck', 'V') IS NOT NULL
        EXEC (N'INSERT INTO #T (TankID, SheetID, MatchStatus)
                SELECT T.FuelTransactionID, S.FuelTransactionID, CASE WHEN ABS(ISNULL(X.DiffPct, 0)) <= 1 THEN ''Match'' ELSE ''Qty differs'' END
                FROM dbo.vFuelYardDeliveryTankCheck AS X
                JOIN dbo.FuelTransaction AS T ON T.Source = ''TankMonitor'' AND T.SourceID = X.FuelTankDeliveryID
                JOIN dbo.FuelTransaction AS S ON S.Source = ''YardSheet'' AND S.SourceID = X.FuelYardDeliveryID
                WHERE X.CheckStatus = ''Matched'';');

    -- ---- MatchedToID / MatchStatus --------------------------------------------
    UPDATE F SET MatchedToID = NULL, MatchStatus = 'Unmatched' FROM dbo.FuelTransaction AS F;
    UPDATE F SET MatchedToID = M.B, MatchStatus = M.MatchStatus FROM dbo.FuelTransaction AS F JOIN #M AS M ON M.A = F.FuelTransactionID;
    UPDATE F SET MatchedToID = M.A, MatchStatus = M.MatchStatus FROM dbo.FuelTransaction AS F JOIN #M AS M ON M.B = F.FuelTransactionID;
    UPDATE F SET MatchedToID = T.SheetID, MatchStatus = T.MatchStatus FROM dbo.FuelTransaction AS F JOIN #T AS T ON T.TankID = F.FuelTransactionID;
    UPDATE dbo.FuelTransaction SET MatchStatus = 'Measurement' WHERE Source = 'TankMonitor' AND MatchedToID IS NULL;

    -- ---- trucks for card-only suppliers (Stinson) ------------------------------
    -- 1. from the card file row it matches (also PetroPass rows loaded from a Fuel Pricing Report, which has no truck;
    --    PetroPass cards are not learned below: they follow the driver, not the truck)
    UPDATE S SET VehicleNumber = C.VehicleNumber, UpdatedAt = GETDATE()
    FROM dbo.FuelTransaction AS S
    JOIN dbo.FuelTransaction AS C ON C.FuelTransactionID = S.MatchedToID AND C.Source = 'CardFile'
    WHERE S.Source IN ('Stinson', 'PetroPass', 'Esso', 'Ultramar') AND S.VehicleNumber IS NULL AND C.VehicleNumber IS NOT NULL;

    -- 2. learn each card's usual truck (matched purchases, last 90 days); Manual rows are left alone
    ;WITH U AS (
        SELECT S.Supplier, S.CardNumber, C.VehicleNumber, COUNT(*) AS N,
               ROW_NUMBER() OVER (PARTITION BY S.Supplier, S.CardNumber ORDER BY COUNT(*) DESC, MAX(S.TransDate) DESC) AS rn
        FROM dbo.FuelTransaction AS S
        JOIN dbo.FuelTransaction AS C ON C.FuelTransactionID = S.MatchedToID AND C.Source = 'CardFile'
        WHERE S.Source IN ('Stinson', 'Ultramar') AND S.CardNumber IS NOT NULL AND C.VehicleNumber IS NOT NULL   -- Ultramar cards too (2026-12-12)
          AND S.TransDate >= DATEADD(day, -90, GETDATE())
        GROUP BY S.Supplier, S.CardNumber, C.VehicleNumber
    )
    MERGE dbo.FuelCardVehicle AS T
    USING (SELECT Supplier, CardNumber, VehicleNumber, N FROM U WHERE rn = 1) AS X
       ON T.Supplier = X.Supplier AND T.CardNumber = X.CardNumber
    WHEN MATCHED AND T.Method = 'Learned' AND (T.VehicleNumber <> X.VehicleNumber OR ISNULL(T.Matches, -1) <> X.N)
        THEN UPDATE SET VehicleNumber = X.VehicleNumber, Matches = X.N, UpdatedAt = GETDATE()
    WHEN NOT MATCHED BY TARGET
        THEN INSERT (Supplier, CardNumber, VehicleNumber, Method, Matches) VALUES (X.Supplier, X.CardNumber, X.VehicleNumber, 'Learned', X.N);

    -- 3. purchases still without a truck: the card's truck
    UPDATE S SET VehicleNumber = V.VehicleNumber, UpdatedAt = GETDATE()
    FROM dbo.FuelTransaction AS S
    JOIN dbo.FuelCardVehicle AS V ON V.Supplier = S.Supplier AND V.CardNumber = S.CardNumber
    WHERE S.Source IN ('Stinson', 'Ultramar') AND S.VehicleNumber IS NULL;

    -- 4. still none: the card's truck on the supplier's card list (dbo.FuelCard, script 14; 2026-12-06)
    IF OBJECT_ID('dbo.FuelCard', 'U') IS NOT NULL
        EXEC (N'UPDATE S SET VehicleNumber = C.VehicleNumber, UpdatedAt = GETDATE()
                FROM dbo.FuelTransaction AS S
                JOIN dbo.FuelCard AS C ON C.Supplier = S.Supplier AND C.CardNumber = S.CardNumber
                WHERE S.Source IN (''Esso'', ''Stinson'') AND S.VehicleNumber IS NULL AND C.VehicleNumber IS NOT NULL;');

    -- ---- PetroPass driver from the card (2026-12-10) ------------------------------------
    -- a purchase with no driver on its report: the driver on the same card's nearest named purchase, within 90 days
    -- (the latest one before it wins a tie). Recomputed each run, so a card handed to another driver follows along.
    UPDATE S SET CardDriverName = X.DriverName
    FROM dbo.FuelTransaction AS S
    OUTER APPLY (SELECT TOP (1) D.DriverName FROM dbo.FuelTransaction AS D
                 WHERE D.Source = 'PetroPass' AND D.CardNumber = S.CardNumber AND D.DriverName IS NOT NULL
                   AND ABS(DATEDIFF(day, D.TransDate, S.TransDate)) <= 90
                 ORDER BY ABS(DATEDIFF(day, D.TransDate, S.TransDate)), CASE WHEN D.TransDate <= S.TransDate THEN 0 ELSE 1 END, D.TransDate DESC) AS X
    WHERE S.Source = 'PetroPass' AND S.DriverName IS NULL AND S.CardNumber IS NOT NULL
      AND ISNULL(S.CardDriverName, '') <> ISNULL(X.DriverName, '');
    UPDATE dbo.FuelTransaction SET CardDriverName = NULL WHERE CardDriverName IS NOT NULL AND (Source <> 'PetroPass' OR DriverName IS NOT NULL);

    -- ---- fraud charges (script 17, 2026-12-10): re-found by ID or details after the merge -----
    IF OBJECT_ID('dbo.usp_FuelFraudApply', 'P') IS NOT NULL
        EXEC dbo.usp_FuelFraudApply @Recount = 0;

    -- ---- Counted (month close rules) --------------------------------------------------
    EXEC dbo.usp_FuelTransactionCount;

    COMMIT;

    -- ProFuel's yard deliveries with their invoices (script 16, 2026-12-10)
    IF OBJECT_ID('dbo.usp_FuelYardReceivedRefresh', 'P') IS NOT NULL
        EXEC dbo.usp_FuelYardReceivedRefresh;

    -- each truck's measured litres per point of gauge (script 12), from the fill-ups just matched
    IF OBJECT_ID('dbo.usp_PNetTruckFuelCalRefresh', 'P') IS NOT NULL
        EXEC dbo.usp_PNetTruckFuelCalRefresh;

    SELECT Source, Direction, COUNT(*) AS [Rows], SUM(CASE WHEN Counted = 1 THEN 1 ELSE 0 END) AS Counted,
           SUM(CASE WHEN MatchedToID IS NOT NULL THEN 1 ELSE 0 END) AS Matched
    FROM dbo.FuelTransaction GROUP BY Source, Direction ORDER BY Direction, Source;
END
GO

-- ---------------------------------------------------------------------------
-- Views
-- ---------------------------------------------------------------------------
IF OBJECT_ID('dbo.vFuelTransaction', 'V') IS NOT NULL DROP VIEW dbo.vFuelTransaction;
GO
CREATE VIEW dbo.vFuelTransaction
AS
SELECT F.FuelTransactionID, F.Source, F.Tier, F.Direction, F.Counted, F.MatchStatus, F.MatchedToID, M.Source AS MatchedSource,
       F.TransDate, F.TransDateTime, CAST(DATEADD(month, DATEDIFF(month, 0, F.TransDate), 0) AS date) AS MonthStart,
       F.VehicleNumber, COALESCE(F.DriverName, F.CardDriverName) AS DriverName,
       F.CardNumber, F.Site, F.Location, F.City, F.Province, F.Supplier,
       F.ProductType, F.ProductName, F.Litres, F.UnitPrice, F.Amount,
       CAST(CASE WHEN F.Litres > 0 AND F.Amount > 0 THEN F.Amount / F.Litres END AS decimal(9, 4)) AS CostPerLitre,
       F.SubTotal, F.FET, F.PRT, F.HST, F.TaxTotal, F.Odometer, F.InvoiceNo, F.DocumentNo, F.BOL, F.Account,
       F.SourceKey, F.SourceID, F.SourceFile, F.LoadedAt, F.UpdatedAt,
       F.CarbonTax, F.UrbanTax, F.PST, F.PricedAmount, F.PricingFile,
       F.Pump, F.VehicleCard, F.DistanceSinceLast, F.PriceBeforeTax, F.DriverCard,
       CAST(CASE WHEN F.DriverName IS NOT NULL THEN 'Report' WHEN F.CardDriverName IS NOT NULL THEN 'Card' END AS varchar(6)) AS DriverFrom,
       F.PumpUnit                                   -- yard pump: the unit the pump recorded, when the fill was moved to another truck (2026-12-12)
FROM dbo.FuelTransaction AS F
LEFT JOIN dbo.FuelTransaction AS M ON M.FuelTransactionID = F.MatchedToID
WHERE F.IsFraud = 0;                                -- fraud charges left out (2026-12-10)
GO

IF OBJECT_ID('dbo.vFuelTransactionMonth', 'V') IS NOT NULL DROP VIEW dbo.vFuelTransactionMonth;
GO
CREATE VIEW dbo.vFuelTransactionMonth
AS
SELECT CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date) AS MonthStart, Direction, Site, ProductType, Source,
       COUNT(*) AS Transactions, SUM(Litres) AS Litres, SUM(Amount) AS Amount,
       CAST(CASE WHEN SUM(CASE WHEN Amount > 0 THEN Litres END) > 0
                 THEN SUM(CASE WHEN Amount > 0 THEN Amount END) / SUM(CASE WHEN Amount > 0 THEN Litres END) END AS decimal(9, 4)) AS CostPerLitre
FROM dbo.FuelTransaction
WHERE Counted = 1 AND IsFraud = 0
GROUP BY CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date), Direction, Site, ProductType, Source;
GO

-- ---------------------------------------------------------------------------
-- Grants
-- ---------------------------------------------------------------------------
GRANT SELECT, INSERT, UPDATE ON dbo.FuelTransaction TO [import_svc];      -- PetroPass rows + their odometer
GRANT EXECUTE ON dbo.usp_FuelTransactionRefresh TO [import_svc];
GRANT SELECT ON dbo.FuelCardVehicle TO [import_svc];
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'fuel_editor')
    EXEC (N'GRANT EXECUTE ON dbo.usp_FuelMonthSet TO [fuel_editor]; GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.FuelCardVehicle TO [fuel_editor];');
DECLARE @r sysname, @sql nvarchar(max);
DECLARE r CURSOR LOCAL FAST_FORWARD FOR
    SELECT name FROM sys.database_principals WHERE name IN (N'report_ro', N'reporting_svc');
OPEN r; FETCH NEXT FROM r INTO @r;
WHILE @@FETCH_STATUS = 0
BEGIN
    SET @sql = N'GRANT SELECT ON dbo.FuelTransaction TO ' + QUOTENAME(@r) + N';
                 GRANT SELECT ON dbo.vFuelTransaction TO ' + QUOTENAME(@r) + N';
                 GRANT SELECT ON dbo.vFuelTransactionMonth TO ' + QUOTENAME(@r) + N';
                 GRANT SELECT ON dbo.FuelMonth TO ' + QUOTENAME(@r) + N';
                 GRANT SELECT ON dbo.FuelCardVehicle TO ' + QUOTENAME(@r) + N';';
    EXEC (@sql);
    FETCH NEXT FROM r INTO @r;
END
CLOSE r; DEALLOCATE r;
GO

-- first fill
EXEC dbo.usp_FuelTransactionRefresh;
GO
