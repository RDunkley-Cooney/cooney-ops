/*
    26_FuelCardTransactionLog.sql   (2026-12-23)   Run on CnySQL1 / DBA, after 25 and before the new Import-FuelYard.ps1.  Safe to re-run.

    Ultramar's transaction log (.xls): the same fills as the authorization report, with the billed amount (tax in) and the reference
    number the invoice will carry. Checked 2026-12-23: 23 of 23 amounts equal to the invoices.
      1. dbo.FuelCardTransactionLog            every fill on the log
      2. dbo.usp_FuelCardTransactionLogApply   puts the amount, price per litre and reference number on the purchase the authorization
                                               report made. The invoice still replaces them with its own figures and adds the taxes.
                                               The log never adds a purchase itself, so a fill can't be there twice.
      3. Data Health: FUEL_LOG_CHECK (on the log but not among the purchases, or the invoice billed another amount)
    A fill is paired on its reference number once invoiced, before that on card, product, litres (0.02 L) and time (12 hours), one to one.
*/
USE [DBA];
GO
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

/* ===== 1. Table ============================================================= */
IF OBJECT_ID('dbo.FuelCardTransactionLog', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.FuelCardTransactionLog (
        FuelCardTransactionLogID int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_FuelCardTransactionLog PRIMARY KEY,
        Supplier          varchar(20)    NOT NULL,
        ReferenceNo       varchar(30)    NOT NULL,        -- without leading zeros, as on the invoice (FuelTransaction.DocumentNo)
        TransDateTime     datetime       NOT NULL,
        CardNumber        varchar(30)    NOT NULL,
        VehicleKeyed      varchar(20)    NULL,
        Site              varchar(20)    NULL,
        SiteName          varchar(100)   NULL,
        Network           varchar(60)    NULL,
        Province          varchar(10)    NULL,
        ProductType       varchar(10)    NULL,            -- Diesel / DEF / Other
        ProductName       varchar(60)    NULL,
        Litres            decimal(12, 3) NOT NULL,
        Amount            decimal(12, 2) NOT NULL,        -- billed, taxes in
        FuelTransactionID int            NULL,            -- the purchase it belongs to
        SourceFile        varchar(260)   NULL,
        LoadedAt          datetime       NOT NULL CONSTRAINT DF_FuelCardTransactionLog_LoadedAt DEFAULT (GETDATE()),
        UpdatedAt         datetime       NULL,
        CONSTRAINT UQ_FuelCardTransactionLog_Ref UNIQUE (Supplier, ReferenceNo)
    );
    CREATE INDEX IX_FuelCardTransactionLog_Trans ON dbo.FuelCardTransactionLog (FuelTransactionID);
END
GO

/* ===== 2. Amounts onto the purchases ======================================== */
IF OBJECT_ID('dbo.usp_FuelCardTransactionLogApply', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_FuelCardTransactionLogApply;
GO
CREATE PROCEDURE dbo.usp_FuelCardTransactionLogApply
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    DECLARE @inv int = 0, @priced int = 0, @open int = 0, @n int;

    BEGIN TRANSACTION;

    UPDATE L SET FuelTransactionID = NULL
    FROM dbo.FuelCardTransactionLog L
    WHERE L.FuelTransactionID IS NOT NULL AND NOT EXISTS (SELECT 1 FROM dbo.FuelTransaction F WHERE F.FuelTransactionID = L.FuelTransactionID);

    -- already invoiced: the same reference number
    UPDATE L SET FuelTransactionID = F.FuelTransactionID
    FROM dbo.FuelCardTransactionLog L
    JOIN dbo.FuelTransaction F ON F.Source = L.Supplier AND F.InvoiceNo IS NOT NULL AND F.DocumentNo = L.ReferenceNo
         AND F.CardNumber = L.CardNumber AND F.ProductType = L.ProductType
    WHERE L.FuelTransactionID IS NULL
      AND NOT EXISTS (SELECT 1 FROM dbo.FuelCardTransactionLog O WHERE O.FuelTransactionID = F.FuelTransactionID);
    SET @inv = @@ROWCOUNT;

    -- not invoiced yet: closest in time first, one to one
    SET @n = 1;
    WHILE @n > 0
    BEGIN
        UPDATE L SET FuelTransactionID = X.TransID
        FROM dbo.FuelCardTransactionLog L
        JOIN (SELECT G.FuelCardTransactionLogID AS LogID, F.FuelTransactionID AS TransID,
                     ROW_NUMBER() OVER (PARTITION BY G.FuelCardTransactionLogID ORDER BY ABS(DATEDIFF(second, G.TransDateTime, F.TransDateTime)), F.FuelTransactionID) AS rg,
                     ROW_NUMBER() OVER (PARTITION BY F.FuelTransactionID ORDER BY ABS(DATEDIFF(second, G.TransDateTime, F.TransDateTime)), G.FuelCardTransactionLogID) AS rf
              FROM dbo.FuelCardTransactionLog G
              JOIN dbo.FuelTransaction F ON F.Source = G.Supplier AND F.InvoiceNo IS NULL AND F.CardNumber = G.CardNumber
                   AND F.ProductType = G.ProductType AND ABS(F.Litres - G.Litres) <= 0.02
                   AND F.TransDateTime BETWEEN DATEADD(hour, -12, G.TransDateTime) AND DATEADD(hour, 12, G.TransDateTime)
              WHERE G.FuelTransactionID IS NULL
                AND NOT EXISTS (SELECT 1 FROM dbo.FuelCardTransactionLog O WHERE O.FuelTransactionID = F.FuelTransactionID)) X
          ON X.LogID = L.FuelCardTransactionLogID AND X.rg = 1 AND X.rf = 1;
        SET @n = @@ROWCOUNT;
    END

    -- the amount, only while there is no invoice. SubTotal and the taxes stay empty until the invoice gives them.
    UPDATE F SET Amount = L.Amount, UnitPrice = ROUND(L.Amount / L.Litres, 4), DocumentNo = L.ReferenceNo,
                 Province = ISNULL(F.Province, L.Province), UpdatedAt = GETDATE()
    FROM dbo.FuelTransaction F JOIN dbo.FuelCardTransactionLog L ON L.FuelTransactionID = F.FuelTransactionID
    WHERE F.InvoiceNo IS NULL AND L.Litres <> 0 AND (F.Amount IS NULL OR F.Amount <> L.Amount);
    SET @priced = @@ROWCOUNT;

    SELECT @open = COUNT(*) FROM dbo.FuelCardTransactionLog WHERE FuelTransactionID IS NULL;

    COMMIT TRANSACTION;

    SELECT @priced AS Priced, @inv AS AlreadyInvoiced, @open AS NoPurchase,
           (SELECT COUNT(*) FROM dbo.FuelTransaction WHERE Source = 'Ultramar' AND InvoiceNo IS NULL AND Amount IS NULL) AS StillNoPrice;
END
GO

/* ===== Grants =============================================================== */
GRANT SELECT, INSERT, UPDATE ON dbo.FuelCardTransactionLog TO import_svc;
GRANT EXECUTE ON dbo.usp_FuelCardTransactionLogApply TO import_svc;
GRANT SELECT ON dbo.FuelCardTransactionLog TO report_ro;
GO

/* ===== 3. Data Health ======================================================= */
IF OBJECT_ID('dbo.DataHealthCheck', 'U') IS NOT NULL
BEGIN
    DECLARE @sql nvarchar(max), @d nvarchar(500);
    SET @d = N'Ultramar''s transaction log against our purchases: a fill on the log that isn''t among them (load the authorization report for that day), or an invoice that billed another amount than the log.';
    SET @sql = N'SELECT ''Fuel purchase'' AS ItemType, ''Ref '' + L.ReferenceNo AS ItemID, CAST(L.TransDateTime AS date) AS ItemDate,
       ''Card '' + RIGHT(L.CardNumber, 4) + '', '' + CONVERT(varchar(16), L.TransDateTime, 120) + '', '' + ISNULL(L.ProductType, ''?'') + '' '' + CAST(L.Litres AS varchar(20)) + '' L, ref '' + L.ReferenceNo
         + CASE WHEN F.FuelTransactionID IS NULL THEN '': $'' + CAST(L.Amount AS varchar(20)) + '' on the transaction log but not among the purchases''
                ELSE '': $'' + CAST(L.Amount AS varchar(20)) + '' on the transaction log, $'' + ISNULL(CAST(F.Amount AS varchar(20)), ''?'') + '' on invoice '' + F.InvoiceNo END AS Message
FROM dbo.FuelCardTransactionLog L
LEFT JOIN dbo.FuelTransaction F ON F.FuelTransactionID = L.FuelTransactionID
WHERE F.FuelTransactionID IS NULL OR (F.InvoiceNo IS NOT NULL AND ABS(ISNULL(F.Amount, 0) - L.Amount) > 0.01)';
    IF EXISTS (SELECT 1 FROM dbo.DataHealthCheck WHERE CheckID = 'FUEL_LOG_CHECK')
        UPDATE dbo.DataHealthCheck SET CheckSql = @sql, Description = @d, UpdatedAt = GETDATE() WHERE CheckID = 'FUEL_LOG_CHECK';
    ELSE
        INSERT INTO dbo.DataHealthCheck (CheckID, Area, CheckName, CheckType, Severity, Owner, MaxItems, DetailTab, SortOrder, Description, CheckSql)
        VALUES ('FUEL_LOG_CHECK', 'Agreement', N'Ultramar transaction log and purchases differ', 'Agreement', 2, 'IT', 100, NULL, 64, @d, @sql);
END
GO

/* ===== A look: the check, and the purchases waiting for a price (50 on 2026-12-23) ===== */
SELECT 'Data Health' AS Item, CheckID AS Name, CAST(CheckName AS varchar(100)) AS Detail FROM dbo.DataHealthCheck WHERE CheckID = 'FUEL_LOG_CHECK'
UNION ALL
SELECT 'Ultramar purchases without a price', CAST(COUNT(*) AS varchar(20)), ISNULL(CONVERT(varchar(10), MIN(TransDate), 120) + ' to ' + CONVERT(varchar(10), MAX(TransDate), 120), '')
FROM dbo.FuelTransaction WHERE Source = 'Ultramar' AND InvoiceNo IS NULL AND Amount IS NULL;
GO
