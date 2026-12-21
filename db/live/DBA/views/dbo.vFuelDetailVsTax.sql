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
