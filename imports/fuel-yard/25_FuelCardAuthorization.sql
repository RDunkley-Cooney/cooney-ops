/*
    25_FuelCardAuthorization.sql   (2026-12-23)   Run on CnySQL1 / DBA, before the new Import-FuelYard.ps1.  Safe to re-run.

    Ultramar's authorization report (.xls, pulled daily): every card swipe, accepted or denied, 2 to 4 weeks before the invoice.
      1. dbo.FuelCardAuthorization           every row of the report (accepted and denied, pre-authorization and completion)
      2. dbo.usp_FuelCardAuthorizationApply  accepted completions become purchases in dbo.FuelTransaction (Source 'Ultramar', no
                                             price yet). When the invoice loads, its price, taxes and invoice number go on the
                                             same purchase (same FuelTransactionID), so a fill is never there twice. Also puts the
                                             report's odometer on purchases that were already invoiced.
      3. dbo.vFuelCardAuthorization          to read: with the station's name and who has the card
      4. Data Health: FUEL_CARD_DENIED (cards refused at the pump), FUEL_AUTH_INVOICE (report and invoices disagree)
      5. The daily schedule (weekdays by 17:00)
    A purchase is paired with an invoice line on card, product, litres (0.02 L) and time (12 hours), one to one.
*/
USE [DBA];
GO
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

/* ===== 1. Table ============================================================= */
IF OBJECT_ID('dbo.FuelCardAuthorization', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.FuelCardAuthorization (
        FuelCardAuthorizationID int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_FuelCardAuthorization PRIMARY KEY,
        Supplier          varchar(20)    NOT NULL,
        RowKey            varchar(150)   NOT NULL,        -- the row itself, so the same report can be loaded again
        AuthDateTime      datetime       NOT NULL,
        CardNumber        varchar(30)    NOT NULL,
        Site              varchar(20)    NULL,
        Status            varchar(20)    NOT NULL,        -- Accepted / Denied
        TrxType           varchar(30)    NOT NULL,        -- Pre-authorization / Completion
        ErrorCode         varchar(100)   NULL,            -- Approved / Completed, Inactive card, Invalid Secure ID, ...
        VehicleKeyed      varchar(20)    NULL,            -- what the driver typed at the pump
        ProductType       varchar(10)    NULL,            -- Diesel / DEF / Other
        ProductName       varchar(60)    NULL,
        Litres            decimal(12, 3) NULL,            -- Prod. Qty: this product (on a pre-authorization, the amount asked for)
        LitresLoaded      decimal(12, 3) NULL,            -- Product loaded: running total of the visit (diesel + DEF)
        ApprovalNo        varchar(30)    NULL,
        MerchantSubTotal  decimal(12, 2) NULL,
        MerchantAmount    decimal(12, 2) NULL,
        Odometer          int            NULL,
        JobNo             varchar(30)    NULL,
        FuelTransactionID int            NULL,            -- the purchase it became (completions only)
        SourceFile        varchar(260)   NULL,
        LoadedAt          datetime       NOT NULL CONSTRAINT DF_FuelCardAuthorization_LoadedAt DEFAULT (GETDATE()),
        CONSTRAINT UQ_FuelCardAuthorization_RowKey UNIQUE (Supplier, RowKey)
    );
    CREATE INDEX IX_FuelCardAuthorization_Card ON dbo.FuelCardAuthorization (CardNumber, AuthDateTime);
    CREATE INDEX IX_FuelCardAuthorization_Trans ON dbo.FuelCardAuthorization (FuelTransactionID);
END
GO

/* ===== 2. Purchases from the report ========================================= */
IF OBJECT_ID('dbo.usp_FuelCardAuthorizationApply', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_FuelCardAuthorizationApply;
GO
CREATE PROCEDURE dbo.usp_FuelCardAuthorizationApply
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    DECLARE @linked int = 0, @new int = 0, @priced int = 0, @odo int = 0, @n int;
    CREATE TABLE #P (AuthID int NOT NULL, InvID int NOT NULL, PendID int NULL);

    BEGIN TRANSACTION;

    UPDATE A SET FuelTransactionID = NULL
    FROM dbo.FuelCardAuthorization A
    WHERE A.FuelTransactionID IS NOT NULL AND NOT EXISTS (SELECT 1 FROM dbo.FuelTransaction F WHERE F.FuelTransactionID = A.FuelTransactionID);

    -- pair each completion that has no invoice yet with an invoice line no other completion has; closest in time first
    SET @n = 1;
    WHILE @n > 0
    BEGIN
        INSERT INTO #P (AuthID, InvID, PendID)
        SELECT X.AuthID, X.InvID, X.PendID
        FROM (SELECT A.FuelCardAuthorizationID AS AuthID, V.FuelTransactionID AS InvID, A.FuelTransactionID AS PendID,
                     ROW_NUMBER() OVER (PARTITION BY A.FuelCardAuthorizationID ORDER BY ABS(DATEDIFF(second, A.AuthDateTime, V.TransDateTime)), V.FuelTransactionID) AS ra,
                     ROW_NUMBER() OVER (PARTITION BY V.FuelTransactionID ORDER BY ABS(DATEDIFF(second, A.AuthDateTime, V.TransDateTime)), A.FuelCardAuthorizationID) AS rv
              FROM dbo.FuelCardAuthorization A
              LEFT JOIN dbo.FuelTransaction P ON P.FuelTransactionID = A.FuelTransactionID
              JOIN dbo.FuelTransaction V ON V.Source = A.Supplier AND V.InvoiceNo IS NOT NULL AND V.CardNumber = A.CardNumber
                   AND V.ProductType = A.ProductType AND ABS(V.Litres - A.Litres) <= 0.02
                   AND V.TransDateTime BETWEEN DATEADD(hour, -12, A.AuthDateTime) AND DATEADD(hour, 12, A.AuthDateTime)
              WHERE A.Status = 'Accepted' AND A.TrxType = 'Completion' AND A.Litres > 0
                AND (A.FuelTransactionID IS NULL OR P.InvoiceNo IS NULL)
                AND NOT EXISTS (SELECT 1 FROM #P Q WHERE Q.AuthID = A.FuelCardAuthorizationID OR Q.InvID = V.FuelTransactionID)
                AND NOT EXISTS (SELECT 1 FROM dbo.FuelCardAuthorization B WHERE B.FuelTransactionID = V.FuelTransactionID)) X
        WHERE X.ra = 1 AND X.rv = 1;
        SET @n = @@ROWCOUNT;
    END

    -- already invoiced when the report came: just link it
    UPDATE A SET FuelTransactionID = Q.InvID
    FROM dbo.FuelCardAuthorization A JOIN #P Q ON Q.AuthID = A.FuelCardAuthorizationID AND Q.PendID IS NULL;
    SET @linked = @@ROWCOUNT;

    -- the invoice came after the report: its details go on the purchase that is already there (which keeps its ID, truck and
    -- odometer, and any fix or fraud mark made on it), and the invoice's own row goes
    SELECT Q.PendID, V.SourceKey, V.TransDate, V.TransDateTime, V.Location, V.City, V.Province, V.ProductName, V.Litres, V.UnitPrice, V.Amount, V.SubTotal,
           V.FET, V.PRT, V.HST, V.TaxTotal, V.CarbonTax, V.UrbanTax, V.PST, V.PriceBeforeTax, V.InvoiceNo, V.DocumentNo, V.Account, V.SourceFile
    INTO #V
    FROM #P Q JOIN dbo.FuelTransaction V ON V.FuelTransactionID = Q.InvID
    WHERE Q.PendID IS NOT NULL;

    DELETE V FROM dbo.FuelTransaction V JOIN #P Q ON Q.InvID = V.FuelTransactionID AND Q.PendID IS NOT NULL;

    UPDATE F SET SourceKey = V.SourceKey, TransDate = V.TransDate, TransDateTime = V.TransDateTime, Location = V.Location, City = V.City, Province = V.Province,
                 ProductName = V.ProductName, Litres = V.Litres, UnitPrice = V.UnitPrice, Amount = V.Amount, SubTotal = V.SubTotal, FET = V.FET, PRT = V.PRT,
                 HST = V.HST, TaxTotal = V.TaxTotal, CarbonTax = V.CarbonTax, UrbanTax = V.UrbanTax, PST = V.PST, PriceBeforeTax = V.PriceBeforeTax,
                 InvoiceNo = V.InvoiceNo, DocumentNo = V.DocumentNo, Account = V.Account, SourceFile = V.SourceFile, UpdatedAt = GETDATE()
    FROM dbo.FuelTransaction F JOIN #V V ON V.PendID = F.FuelTransactionID;
    SET @priced = @@ROWCOUNT;

    -- the rest: new purchases without a price. Truck = what the driver keyed, if it is a truck the card file knows (the card's own
    -- number and slips are left empty: usp_FuelTransactionRefresh then gives the card's usual truck).
    -- Station name: the invoices' reference numbers start with the site number.
    INSERT INTO dbo.FuelTransaction (Source, Direction, SourceKey, TransDate, TransDateTime, VehicleNumber, CardNumber, Site, Location, Province,
                                     Supplier, ProductType, ProductName, Litres, Odometer, SourceFile)
    SELECT A.Supplier, 'Truck', 'AUTH|' + CAST(A.FuelCardAuthorizationID AS varchar(20)), CAST(A.AuthDateTime AS date), A.AuthDateTime, K.Unit, A.CardNumber, A.Site,
           ISNULL(L.Location, A.Supplier + ', site ' + ISNULL(A.Site, '?')), L.Province, A.Supplier, A.ProductType, A.ProductName, A.Litres, A.Odometer, A.SourceFile
    FROM dbo.FuelCardAuthorization A
    OUTER APPLY (SELECT TOP (1) C.VehicleNumber AS Unit FROM dbo.FuelTransaction C
                 WHERE C.Source = 'CardFile' AND C.VehicleNumber = A.VehicleKeyed AND RIGHT('0000' + A.VehicleKeyed, 4) <> RIGHT(A.CardNumber, 4)) K
    OUTER APPLY (SELECT TOP (1) T.Location, T.Province FROM dbo.FuelTransaction T
                 WHERE T.Source = A.Supplier AND T.InvoiceNo IS NOT NULL AND T.DocumentNo LIKE A.Site + '%' AND LEN(T.DocumentNo) = LEN(A.Site) + 5
                 ORDER BY T.TransDateTime DESC) L
    WHERE A.Status = 'Accepted' AND A.TrxType = 'Completion' AND A.Litres > 0 AND A.FuelTransactionID IS NULL;
    SET @new = @@ROWCOUNT;

    UPDATE A SET FuelTransactionID = F.FuelTransactionID
    FROM dbo.FuelCardAuthorization A
    JOIN dbo.FuelTransaction F ON F.Source = A.Supplier AND F.SourceKey = 'AUTH|' + CAST(A.FuelCardAuthorizationID AS varchar(20))
    WHERE A.FuelTransactionID IS NULL;

    UPDATE F SET Odometer = A.Odometer, UpdatedAt = GETDATE()
    FROM dbo.FuelTransaction F JOIN dbo.FuelCardAuthorization A ON A.FuelTransactionID = F.FuelTransactionID
    WHERE F.Odometer IS NULL AND A.Odometer IS NOT NULL;
    SET @odo = @@ROWCOUNT;

    COMMIT TRANSACTION;

    SELECT @new AS NewPurchases, @priced AS Priced, @linked AS AlreadyInvoiced, @odo AS Odometers;
END
GO

/* ===== 3. View ============================================================== */
IF OBJECT_ID('dbo.vFuelCardAuthorization', 'V') IS NOT NULL DROP VIEW dbo.vFuelCardAuthorization;
GO
CREATE VIEW dbo.vFuelCardAuthorization
AS
SELECT A.FuelCardAuthorizationID, A.Supplier, A.AuthDateTime, A.CardNumber, RIGHT(A.CardNumber, 4) AS CardLast4,
       COALESCE(C.HolderName, R.HolderName) AS HolderName, C.Status AS CardStatus, A.Site, L.Location, A.Status, A.TrxType, A.ErrorCode,
       A.VehicleKeyed, A.ProductType, A.Litres, A.Odometer, A.ApprovalNo, A.FuelTransactionID, F.InvoiceNo, A.SourceFile, A.LoadedAt
FROM dbo.FuelCardAuthorization A
LEFT JOIN dbo.FuelCard C ON C.Supplier = A.Supplier AND C.CardNumber = A.CardNumber
LEFT JOIN dbo.FuelTransaction F ON F.FuelTransactionID = A.FuelTransactionID
OUTER APPLY (SELECT TOP (1) G.HolderName FROM dbo.FuelCardRegister G
             WHERE G.Supplier = A.Supplier AND RIGHT(REPLICATE('0', 16) + G.CardNumber, 16) = A.CardNumber ORDER BY CASE WHEN G.Status = 'Active' THEN 0 ELSE 1 END) R
OUTER APPLY (SELECT TOP (1) T.Location FROM dbo.FuelTransaction T
             WHERE T.Source = A.Supplier AND T.InvoiceNo IS NOT NULL AND T.DocumentNo LIKE A.Site + '%' AND LEN(T.DocumentNo) = LEN(A.Site) + 5
             ORDER BY T.TransDateTime DESC) L;
GO

/* ===== Grants =============================================================== */
GRANT SELECT, INSERT ON dbo.FuelCardAuthorization TO import_svc;
GRANT EXECUTE ON dbo.usp_FuelCardAuthorizationApply TO import_svc;
GRANT SELECT ON dbo.FuelCardAuthorization TO report_ro;
GRANT SELECT ON dbo.vFuelCardAuthorization TO report_ro;
GO

/* ===== 4. Data Health ======================================================= */
IF OBJECT_ID('dbo.DataHealthCheck', 'U') IS NOT NULL
BEGIN
    DECLARE @sql nvarchar(max), @d nvarchar(500);

    SET @d = N'A fuel card was refused at the pump in the last 7 days (Ultramar''s authorization report): the reason, the truck number keyed and the station. One line per card, day and reason; it clears itself after 7 days.';
    SET @sql = N'SELECT ''Fuel card'' AS ItemType, V.CardLast4 + '' '' + CONVERT(varchar(8), V.AuthDateTime, 112) + '' '' + LEFT(ISNULL(V.ErrorCode, ''?''), 6) AS ItemID,
       CAST(MAX(V.AuthDateTime) AS date) AS ItemDate,
       V.Supplier + '' card '' + V.CardLast4 + ISNULL('' ('' + MAX(V.HolderName) + '')'', '''') + '': refused '' + CAST(COUNT(*) AS varchar(10)) + '' time(s) on ''
         + CONVERT(varchar(10), MAX(V.AuthDateTime), 120) + '', '' + ISNULL(V.ErrorCode, ''no reason given'') + ISNULL('', truck keyed '' + MAX(V.VehicleKeyed), '''')
         + '', '' + ISNULL(MAX(V.Location), ''site '' + ISNULL(MAX(V.Site), ''?'')) AS Message
FROM dbo.vFuelCardAuthorization V
WHERE V.Status = ''Denied'' AND V.AuthDateTime >= DATEADD(day, -7, CAST(GETDATE() AS date))
GROUP BY V.Supplier, V.CardLast4, CONVERT(varchar(8), V.AuthDateTime, 112), V.ErrorCode';
    IF EXISTS (SELECT 1 FROM dbo.DataHealthCheck WHERE CheckID = 'FUEL_CARD_DENIED')
        UPDATE dbo.DataHealthCheck SET CheckSql = @sql, Description = @d, UpdatedAt = GETDATE() WHERE CheckID = 'FUEL_CARD_DENIED';
    ELSE
        INSERT INTO dbo.DataHealthCheck (CheckID, Area, CheckName, CheckType, Severity, Owner, MaxItems, DetailTab, SortOrder, Description, CheckSql)
        VALUES ('FUEL_CARD_DENIED', 'Agreement', N'Fuel card refused at the pump', 'Agreement', 2, 'IT', 100, NULL, 62, @d, @sql);

    SET @d = N'Ultramar''s authorization report and invoices disagree: a completed fill that isn''t on an invoice though later ones are, or an invoiced purchase that isn''t on the report (a report day not loaded, or a charge to question).';
    SET @sql = N'SELECT ''Fuel purchase'' AS ItemType, CAST(F.FuelTransactionID AS varchar(20)) AS ItemID, F.TransDate AS ItemDate,
       ''Card '' + RIGHT(F.CardNumber, 4) + '', '' + CONVERT(varchar(16), F.TransDateTime, 120) + '', '' + ISNULL(F.ProductType, ''?'') + '' '' + CAST(F.Litres AS varchar(20)) + '' L''
         + ISNULL('', truck '' + F.VehicleNumber, '''')
         + CASE WHEN F.InvoiceNo IS NULL THEN '': on the authorization report but not on an invoice (invoiced to '' + CONVERT(varchar(10), I.LastDay, 120) + '')''
                ELSE '': on invoice '' + F.InvoiceNo + ISNULL('' ($'' + CAST(F.Amount AS varchar(20)) + '')'', '''') + '' but not on the authorization report'' END AS Message
FROM dbo.FuelTransaction F
CROSS JOIN (SELECT MAX(TransDate) AS LastDay FROM dbo.FuelTransaction WHERE Source = ''Ultramar'' AND InvoiceNo IS NOT NULL) I
CROSS JOIN (SELECT CAST(MIN(AuthDateTime) AS date) AS FirstDay, CAST(MAX(AuthDateTime) AS date) AS LastDay FROM dbo.FuelCardAuthorization WHERE Supplier = ''Ultramar'') R
WHERE F.Source = ''Ultramar'' AND F.IsFraud = 0
  AND (   (F.InvoiceNo IS NULL AND F.TransDate < I.LastDay)
       OR (F.InvoiceNo IS NOT NULL AND F.TransDate >= R.FirstDay AND F.TransDate < R.LastDay
           AND NOT EXISTS (SELECT 1 FROM dbo.FuelCardAuthorization A WHERE A.FuelTransactionID = F.FuelTransactionID)))';
    IF EXISTS (SELECT 1 FROM dbo.DataHealthCheck WHERE CheckID = 'FUEL_AUTH_INVOICE')
        UPDATE dbo.DataHealthCheck SET CheckSql = @sql, Description = @d, UpdatedAt = GETDATE() WHERE CheckID = 'FUEL_AUTH_INVOICE';
    ELSE
        INSERT INTO dbo.DataHealthCheck (CheckID, Area, CheckName, CheckType, Severity, Owner, MaxItems, DetailTab, SortOrder, Description, CheckSql)
        VALUES ('FUEL_AUTH_INVOICE', 'Agreement', N'Ultramar authorizations and invoices differ', 'Agreement', 2, 'IT', 100, NULL, 63, @d, @sql);
END
GO

/* ===== 5. The schedule: weekdays by 17:00 =================================== */
IF NOT EXISTS (SELECT 1 FROM dbo.FeedExpectation WHERE ExpectID = 'ULTRAMAR_AUTH')
    INSERT INTO dbo.FeedExpectation (ExpectID, FeedName, Category, TaskNumber, Kind, Match, Frequency, WeekDay, IntervalDays, DueDays, DueTime,
                                     MinCount, AllowEmpty, Active, StartDate, Note)
    VALUES ('ULTRAMAR_AUTH', N'Ultramar authorization report', 'Import', 31, 'File', N'ULTRAMAR_AUTH%', 'Weekdays', NULL, NULL, 0, '17:00', 1, 0, 1, '20261228',
            N'Pulled daily (Rob 2026-12-23). The import renames the file Ultramar_Authorizations_<date>.');
GO

/* ===== A look: 3 rows expected ============================================== */
SELECT 'Schedule' AS Item, ExpectID AS Name, Frequency + ' ' + DueTime AS Detail FROM dbo.FeedExpectation WHERE ExpectID = 'ULTRAMAR_AUTH'
UNION ALL
SELECT 'Data Health', CheckID, CAST(CheckName AS varchar(100)) FROM dbo.DataHealthCheck WHERE CheckID IN ('FUEL_CARD_DENIED', 'FUEL_AUTH_INVOICE');
-- station names come from the invoices' reference numbers (site number + 5 digits): these should be real station numbers and places
SELECT LEFT(DocumentNo, LEN(DocumentNo) - 5) AS Site, MAX(Location) AS Location, COUNT(*) AS Purchases, MAX(TransDate) AS LastPurchase
FROM dbo.FuelTransaction WHERE Source = 'Ultramar' AND LEN(DocumentNo) > 5
  AND LEFT(DocumentNo, LEN(DocumentNo) - 5) IN ('26123', '32773', '32857', '26316', '32492', '32512', '32771')
GROUP BY LEFT(DocumentNo, LEN(DocumentNo) - 5) ORDER BY Purchases DESC;
GO
