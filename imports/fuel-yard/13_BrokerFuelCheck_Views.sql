/*
    13_BrokerFuelCheck_Views.sql   (2026-12-05)   Run on CnySQL1 in DBA as an admin, after 07. Safe to re-run.
    SQL Server 2008 / 2012 (DROP + CREATE, no CREATE OR ALTER).

    Three read-only views for the Intranet's Broker Pay Fuel Check (SELECT for report_ro and reporting_svc):

    dbo.vFuelPurchaseAll     one row per truck fuel purchase, every source, never counted twice
        A month whose card file has loaded (any CardFile row dated in the month):
            every CardFile row (the fuel tax company's final record), PLUS any daily row (PetroPass / YardPump /
            Stinson / Esso) that matched no card file row: a purchase the card file is missing. OnCardFile = 0 marks those.
        A month whose card file hasn't loaded yet: the daily rows.
        Same purchase in two sources = the match usp_FuelTransactionRefresh already makes (MatchedToID), not a new rule:
            PetroPass / Stinson / Esso / Ultramar <-> card file   same truck and product, litres within 1 L, same day first, then 1 day
                                                apart; one to one, closest litres first
            Stinson with no truck yet           same product, 1 day apart at most, litres within 0.05 L, and only when
                                                exactly one card file row fits
            yard pump <-> card file *YF* row    usp_FuelYardMatch (truck, date, litres)
        ProductType: Diesel / DEF / Other. Bulk deliveries into the yard tanks (Direction 'Tank') are not purchases
        and are left out.

    dbo.vFuelDetailVsTax     card file litres vs the fuel tax grid, per unit and month (diesel; DEF isn't on the grid)
        Flag = 1 when the two differ by more than 20 L or more than 1 %. Status says why; a month where one of the two
        files hasn't loaded at all is 'Waiting for file', not flagged.

    dbo.vFuelLoadedThrough   one row per source: the latest purchase date loaded, when a row was last loaded, and when
                             the import that loads it last ran (TaskHeader)
*/
USE [DBA];
GO

/* ===== 1. vFuelPurchaseAll ================================================== */
IF OBJECT_ID('dbo.vFuelPurchaseAll', 'V') IS NOT NULL DROP VIEW dbo.vFuelPurchaseAll;
GO
CREATE VIEW dbo.vFuelPurchaseAll
AS
WITH CardMonth AS (         -- months whose card file has loaded
    SELECT DISTINCT DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS MonthStart
    FROM dbo.FuelTransaction WHERE Source = 'CardFile'
)
SELECT F.FuelTransactionID,
       CASE WHEN F.Source = 'CardFile' THEN F.SourceID END  AS FuelDetailID,    -- dbo.FuelDetail.id; NULL for daily rows
       UPPER(LTRIM(RTRIM(F.VehicleNumber)))                 AS UnitNumber,
       F.TransDate                                          AS PurchaseDate,
       F.TransDateTime                                      AS PurchaseTime,
       F.Litres,
       F.Location,
       COALESCE(F.InvoiceNo, F.DocumentNo)                  AS Invoice,
       F.Source,                                            -- CardFile / PetroPass / YardPump / Stinson / Esso / Ultramar
       F.ProductType,                                       -- Diesel / DEF / Other
       F.Supplier, F.Amount, F.CardNumber, F.Site,
       CAST(CASE WHEN F.Source = 'CardFile' THEN 1 ELSE 0 END AS bit) AS OnCardFile,
       F.MatchedToID, F.MatchStatus
FROM dbo.FuelTransaction AS F
LEFT JOIN CardMonth AS CM ON CM.MonthStart = DATEADD(month, DATEDIFF(month, 0, F.TransDate), 0)
LEFT JOIN dbo.FuelTransaction AS M ON M.FuelTransactionID = F.MatchedToID
WHERE F.Direction = 'Truck' AND F.IsFraud = 0                                 -- fraud charges left out (2026-12-10, script 17)
  AND (   (F.Source = 'CardFile')                                                   -- card file loaded: always
       OR (F.Source IN ('PetroPass', 'YardPump', 'Stinson', 'Esso', 'Ultramar')       -- Ultramar invoices (2026-12-12)
           AND (CM.MonthStart IS NULL                                               -- month not on a card file yet
                OR M.FuelTransactionID IS NULL OR M.Source <> 'CardFile')));        -- missing from the card file
GO

/* ===== 2. vFuelDetailVsTax ================================================== */
IF OBJECT_ID('dbo.vFuelDetailVsTax', 'V') IS NOT NULL DROP VIEW dbo.vFuelDetailVsTax;
GO
CREATE VIEW dbo.vFuelDetailVsTax
AS
WITH D AS (                 -- card file, diesel, per unit and month
    SELECT UPPER(LTRIM(RTRIM(VehicleNumber))) AS UnitNumber,
           DATEADD(month, DATEDIFF(month, 0, PurchaseDate), 0) AS MonthStart,
           SUM(Litres) AS Litres, COUNT(*) AS Purchases
    FROM dbo.vFuelDetailNet                                                      -- card file without fraud purchases (2026-12-10)
    WHERE PurchaseDate IS NOT NULL AND NULLIF(LTRIM(RTRIM(VehicleNumber)), '') IS NOT NULL
      AND ISNULL(FuelType, '') NOT LIKE '%DEF%' AND ISNULL(FuelType, '') NOT LIKE '%EXHAUST%' AND ISNULL(FuelType, '') NOT LIKE '%UREA%'
    GROUP BY UPPER(LTRIM(RTRIM(VehicleNumber))), DATEADD(month, DATEDIFF(month, 0, PurchaseDate), 0)
),
T AS (                      -- tax grid, per unit and month
    SELECT VehicleNumber AS UnitNumber, MonthStart, SUM(NetLitres) AS Litres    -- tax grid less the fraud litres (2026-12-10)
    FROM dbo.vFuelTaxDataNet
    WHERE FuelKind = 'Diesel'
    GROUP BY VehicleNumber, MonthStart
),
DM AS (SELECT DISTINCT MonthStart FROM D),
TM AS (SELECT DISTINCT MonthStart FROM T),
J AS (
    SELECT COALESCE(D.UnitNumber, T.UnitNumber) AS UnitNumber, COALESCE(D.MonthStart, T.MonthStart) AS MonthStart,
           D.Litres AS DetailLitres, D.Purchases AS DetailPurchases, T.Litres AS TaxLitres
    FROM D FULL OUTER JOIN T ON T.UnitNumber = D.UnitNumber AND T.MonthStart = D.MonthStart
),
X AS (
    SELECT J.*, ISNULL(J.DetailLitres, 0) - ISNULL(J.TaxLitres, 0) AS DiffLitres,
           CASE WHEN DM.MonthStart IS NULL OR TM.MonthStart IS NULL THEN 1 ELSE 0 END AS Waiting,
           CASE WHEN DM.MonthStart IS NULL THEN 'card file' ELSE 'tax grid' END AS WaitingFor
    FROM J
    LEFT JOIN DM ON DM.MonthStart = J.MonthStart
    LEFT JOIN TM ON TM.MonthStart = J.MonthStart
)
SELECT CAST(X.MonthStart AS date) AS MonthStart, X.UnitNumber,
       X.DetailLitres, X.DetailPurchases, X.TaxLitres,
       CAST(X.DiffLitres AS decimal(12, 2)) AS DiffLitres,
       CAST(CASE WHEN COALESCE(NULLIF(X.TaxLitres, 0), NULLIF(X.DetailLitres, 0)) IS NOT NULL
                 THEN 100.0 * X.DiffLitres / COALESCE(NULLIF(X.TaxLitres, 0), NULLIF(X.DetailLitres, 0)) END AS decimal(9, 2)) AS DiffPct,
       CAST(CASE WHEN X.Waiting = 1 THEN 0
                 WHEN ABS(X.DiffLitres) > 20 THEN 1
                 WHEN ABS(X.DiffLitres) > 0.01 * CASE WHEN ISNULL(X.TaxLitres, 0) > ISNULL(X.DetailLitres, 0)
                                                      THEN ISNULL(X.TaxLitres, 0) ELSE ISNULL(X.DetailLitres, 0) END THEN 1
                 ELSE 0 END AS bit) AS Flag,
       CAST(CASE WHEN X.Waiting = 1 THEN 'Waiting for file (' + X.WaitingFor + ')'
                 WHEN X.TaxLitres IS NULL THEN 'Not on the tax grid'
                 WHEN X.DetailLitres IS NULL THEN 'Not in the card file'
                 WHEN ABS(X.DiffLitres) > 20
                   OR ABS(X.DiffLitres) > 0.01 * CASE WHEN X.TaxLitres > X.DetailLitres THEN X.TaxLitres ELSE X.DetailLitres END
                 THEN CASE WHEN X.DiffLitres < 0 THEN 'Card file short' ELSE 'Card file over' END
                 ELSE 'OK' END AS varchar(40)) AS Status
FROM X;
GO

/* ===== 3. vFuelLoadedThrough ================================================ */
IF OBJECT_ID('dbo.vFuelLoadedThrough', 'V') IS NOT NULL DROP VIEW dbo.vFuelLoadedThrough;
GO
CREATE VIEW dbo.vFuelLoadedThrough
AS
SELECT S.Source, S.LoadedThrough, S.LastRowLoadedAt, S.TaskNumber, T.Name AS TaskName,
       T.LastChecked AS LastImportRunAt, T.LastStatus AS LastImportStatus
FROM (
    SELECT CAST('CardFile' AS varchar(20)) AS Source, MAX(PurchaseDate) AS LoadedThrough, MAX(ImportDateTime) AS LastRowLoadedAt, 3 AS TaskNumber
    FROM dbo.FuelDetail
    UNION ALL
    SELECT 'TaxGrid', MAX(CAST(PeriodEndDate AS date)), MAX(ImportDateTime), 3 FROM dbo.FuelTaxData
    UNION ALL
    SELECT F.Source, MAX(F.TransDate), MAX(COALESCE(F.UpdatedAt, F.LoadedAt)), 31
    FROM dbo.FuelTransaction AS F
    WHERE F.Source IN ('PetroPass', 'YardPump', 'Stinson', 'Esso', 'Ultramar')
    GROUP BY F.Source
) AS S
LEFT JOIN dbo.TaskHeader AS T ON T.taskNumber = S.TaskNumber;
GO

/* ===== Grants =============================================================== */
DECLARE @r sysname, @sql nvarchar(max);
DECLARE r CURSOR LOCAL FAST_FORWARD FOR SELECT name FROM sys.database_principals WHERE name IN (N'report_ro', N'reporting_svc');
OPEN r; FETCH NEXT FROM r INTO @r;
WHILE @@FETCH_STATUS = 0
BEGIN
    SET @sql = N'GRANT SELECT ON dbo.vFuelPurchaseAll TO ' + QUOTENAME(@r) + N'; GRANT SELECT ON dbo.vFuelDetailVsTax TO ' + QUOTENAME(@r) + N';
                 GRANT SELECT ON dbo.vFuelLoadedThrough TO ' + QUOTENAME(@r) + N';';
    EXEC (@sql);
    FETCH NEXT FROM r INTO @r;
END
CLOSE r; DEALLOCATE r;
GO

/* ===== A look ================================================================ */
SELECT * FROM dbo.vFuelLoadedThrough ORDER BY Source;
-- per month: rows by source, and how many daily purchases are missing from a loaded card file
SELECT DATEADD(month, DATEDIFF(month, 0, PurchaseDate), 0) AS MonthStart, Source, ProductType,
       COUNT(*) AS Purchases, SUM(Litres) AS Litres
FROM dbo.vFuelPurchaseAll WHERE PurchaseDate >= DATEADD(month, -4, GETDATE())
GROUP BY DATEADD(month, DATEDIFF(month, 0, PurchaseDate), 0), Source, ProductType
ORDER BY MonthStart DESC, Source, ProductType;
SELECT Status, COUNT(*) AS UnitMonths FROM dbo.vFuelDetailVsTax GROUP BY Status ORDER BY UnitMonths DESC;
SELECT TOP 50 * FROM dbo.vFuelDetailVsTax WHERE Flag = 1 ORDER BY MonthStart DESC, ABS(DiffLitres) DESC;
GO
