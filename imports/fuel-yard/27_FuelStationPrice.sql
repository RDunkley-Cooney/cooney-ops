/*
    27_FuelStationPrice.sql   (2026-12-23)   Run on CnySQL1 / DBA, after 26 and before the new Import-FuelYard.ps1.  Safe to re-run.
    Script 34 replaced vFuelStationPrice (Petro-Canada's prices): run 34 again after re-running this one.

    Ultramar's price report (.xls): the price per litre at each station, each day. Only Ontario and Quebec are kept (Rob, 2026-12-23).
      1. dbo.FuelStationPrice       one row per station, day and product, as Ultramar lists it
      2. dbo.vFuelStationPrice      with BilledPrice: what Ultramar charges that day, and the same before HST / GST + QST
      3. dbo.vFuelPriceCheck        each Ultramar purchase against that price
      4. Data Health: FUEL_PRICE_CHECK (billed another price than the report's)

    Kept apart from dbo.FuelPrice on purpose: that table is our own rates (broker chargeback, broker pay, surcharges), one per location.

    Sunday and Monday: the report lists a higher price than Ultramar bills; Monday's fills are billed at Saturday's price. Seen on all six
    diesel fills of Mon Dec 7 and Mon Dec 21, 2026 (three stations); all other fills of Dec 1 - 22 equal the day's price to the cent. No Sunday
    fill has been seen yet: Saturday's price is assumed there too.

    No tax: 10 stations are listed for Diesel with Tax Total 0 and far too low a price (one is marked CLOSED). They are stored, but BilledPrice is
    NULL, so they are neither shown as cheap nor compared.
*/
USE [DBA];
GO
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

/* ===== 1. Table ============================================================= */
IF OBJECT_ID('dbo.FuelStationPrice', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.FuelStationPrice (
        FuelStationPriceID int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_FuelStationPrice PRIMARY KEY,
        Supplier       varchar(20)   NOT NULL,
        PriceDate      date          NOT NULL,
        Site           varchar(20)   NOT NULL,        -- without leading zeros, as on the authorization report
        SiteName       varchar(100)  NULL,
        Province       varchar(10)   NOT NULL,
        ProductName    varchar(60)   NOT NULL,        -- Diesel, DEF, DieselCo, Regular, ...
        PriceBeforeTax decimal(9, 4) NOT NULL,
        TaxTotal       decimal(9, 4) NOT NULL,        -- road tax and HST / GST + QST; 0 where Ultramar gives none
        PriceAfterTax  decimal(9, 4) NOT NULL,
        SourceFile     varchar(260)  NULL,
        LoadedAt       datetime      NOT NULL CONSTRAINT DF_FuelStationPrice_LoadedAt DEFAULT (GETDATE()),
        UpdatedAt      datetime      NULL,
        CONSTRAINT UQ_FuelStationPrice UNIQUE (Supplier, PriceDate, Site, ProductName)
    );
END
GO

/* ===== 2. Prices as billed ================================================== */
IF OBJECT_ID('dbo.vFuelStationPrice', 'V') IS NOT NULL DROP VIEW dbo.vFuelStationPrice;
GO
CREATE VIEW dbo.vFuelStationPrice
AS
-- DATEDIFF(day, '19000101', date) % 7: 0 = Monday, 6 = Sunday, whatever DATEFIRST is
SELECT P.Supplier, P.PriceDate, P.Site, P.SiteName, P.Province, P.ProductName, P.PriceBeforeTax, P.TaxTotal, P.PriceAfterTax,
       B.PriceDate AS BilledFrom, B.PriceAfterTax AS BilledPrice,
       CASE WHEN B.Province = 'ON' THEN CAST(ROUND(B.PriceAfterTax / 1.13, 4) AS decimal(9, 4))
            WHEN B.Province = 'QC' THEN CAST(ROUND(B.PriceAfterTax / 1.14975, 4) AS decimal(9, 4)) END AS BilledBeforeSalesTax
FROM dbo.FuelStationPrice P
LEFT JOIN dbo.FuelStationPrice B ON B.Supplier = P.Supplier AND B.Site = P.Site AND B.ProductName = P.ProductName AND B.TaxTotal > 0
     AND B.PriceDate = DATEADD(day, CASE DATEDIFF(day, '19000101', P.PriceDate) % 7 WHEN 6 THEN -1 WHEN 0 THEN -2 ELSE 0 END, P.PriceDate);
GO

/* ===== 3. Purchases against the price ======================================= */
IF OBJECT_ID('dbo.vFuelPriceCheck', 'V') IS NOT NULL DROP VIEW dbo.vFuelPriceCheck;
GO
CREATE VIEW dbo.vFuelPriceCheck
AS
-- only purchases with an amount and a price for their day. A few cents of rounding (litres to 0.01, price to 0.0001) is a match.
SELECT F.FuelTransactionID, F.TransDate, F.TransDateTime, F.CardNumber, F.VehicleNumber, F.ProductType, F.Litres, F.Amount, F.InvoiceNo, F.DocumentNo,
       V.Site, V.SiteName, V.Province, V.BilledFrom, V.BilledPrice AS ListPrice, CAST(ROUND(F.Amount / F.Litres, 4) AS decimal(9, 4)) AS PaidPrice,
       CAST(ROUND(F.Litres * V.BilledPrice, 2) AS decimal(12, 2)) AS ListAmount,
       CAST(F.Amount - ROUND(F.Litres * V.BilledPrice, 2) AS decimal(12, 2)) AS Diff,
       CASE WHEN ABS(F.Amount - ROUND(F.Litres * V.BilledPrice, 2)) <= 0.10 THEN 'Match' WHEN F.Amount > F.Litres * V.BilledPrice THEN 'Over' ELSE 'Under' END AS PriceStatus
FROM (SELECT T.*, CASE WHEN LEN(T.DocumentNo) = 10 THEN LEFT(T.DocumentNo, 5) ELSE T.Site END AS PriceSite
      FROM dbo.FuelTransaction T WHERE T.Source = 'Ultramar' AND T.IsFraud = 0 AND T.Amount IS NOT NULL AND T.Litres > 0) F
JOIN dbo.vFuelStationPrice V ON V.Supplier = 'Ultramar' AND V.PriceDate = F.TransDate AND V.Site = F.PriceSite AND V.ProductName = F.ProductType
WHERE V.BilledPrice IS NOT NULL;
GO

/* ===== Grants =============================================================== */
GRANT SELECT, INSERT, UPDATE ON dbo.FuelStationPrice TO import_svc;
GRANT SELECT ON dbo.vFuelPriceCheck TO import_svc;
GRANT SELECT ON dbo.FuelStationPrice TO report_ro;
GRANT SELECT ON dbo.vFuelStationPrice TO report_ro;
GRANT SELECT ON dbo.vFuelPriceCheck TO report_ro;
GO

/* ===== 4. Data Health ======================================================= */
IF OBJECT_ID('dbo.DataHealthCheck', 'U') IS NOT NULL
BEGIN
    DECLARE @sql nvarchar(max), @d nvarchar(500);
    SET @d = N'An Ultramar purchase billed at another price than Ultramar''s price report gives for that station and day (Sunday and Monday: Saturday''s price). Ask Ultramar about the ones billed over.';
    SET @sql = N'SELECT ''Fuel purchase'' AS ItemType, CAST(C.FuelTransactionID AS varchar(20)) AS ItemID, C.TransDate AS ItemDate,
       ''Card '' + RIGHT(C.CardNumber, 4) + '', '' + CONVERT(varchar(16), C.TransDateTime, 120) + '', '' + C.ProductType + '' '' + CAST(C.Litres AS varchar(20)) + '' L at '' + ISNULL(C.SiteName, C.Site)
         + '': paid $'' + CAST(C.PaidPrice AS varchar(20)) + ''/L, price report $'' + CAST(C.ListPrice AS varchar(20)) + ''/L, $'' + CAST(ABS(C.Diff) AS varchar(20)) + CASE WHEN C.Diff > 0 THEN '' over'' ELSE '' under'' END AS Message
FROM dbo.vFuelPriceCheck C WHERE C.PriceStatus <> ''Match''';
    IF EXISTS (SELECT 1 FROM dbo.DataHealthCheck WHERE CheckID = 'FUEL_PRICE_CHECK')
        UPDATE dbo.DataHealthCheck SET CheckSql = @sql, Description = @d, UpdatedAt = GETDATE() WHERE CheckID = 'FUEL_PRICE_CHECK';
    ELSE
        INSERT INTO dbo.DataHealthCheck (CheckID, Area, CheckName, CheckType, Severity, Owner, MaxItems, DetailTab, SortOrder, Description, CheckSql)
        VALUES ('FUEL_PRICE_CHECK', 'Agreement', N'Ultramar billed another price than its price report', 'Agreement', 2, 'IT', 100, NULL, 65, @d, @sql);
END
GO

/* ===== A look: 1 check; prices and purchases checked stay 0 until the first report is loaded ===== */
SELECT 'Data Health' AS Item, CheckID AS Name, CAST(CheckName AS varchar(100)) AS Detail FROM dbo.DataHealthCheck WHERE CheckID = 'FUEL_PRICE_CHECK'
UNION ALL
SELECT 'Prices loaded', CAST(COUNT(*) AS varchar(20)), ISNULL(CONVERT(varchar(10), MIN(PriceDate), 120) + ' to ' + CONVERT(varchar(10), MAX(PriceDate), 120), 'none yet') FROM dbo.FuelStationPrice
UNION ALL
SELECT 'Purchases checked', CAST(COUNT(*) AS varchar(20)), CAST(ISNULL(SUM(CASE WHEN PriceStatus <> 'Match' THEN 1 ELSE 0 END), 0) AS varchar(20)) + ' at another price' FROM dbo.vFuelPriceCheck;
GO
