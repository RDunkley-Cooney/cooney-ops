CREATE VIEW dbo.vFuelSupplierBillMonth
AS
WITH B AS (
    SELECT MonthStart, Supplier, MAX(Kind) AS Kind, MAX(Source) AS Source, MAX(CardTag) AS CardTag,
           COUNT(*) AS Bills, SUM(Amount) AS Billed
    FROM dbo.vFuelSupplierBill GROUP BY MonthStart, Supplier
), C AS (           -- monthly card file by tag
    SELECT CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date) AS MonthStart,
           CASE WHEN Location LIKE '%ULTRAMAR%' THEN 'UL' WHEN Location LIKE '%PETRO%CAN%' OR Location LIKE '%PETROPASS%' THEN 'PC' ELSE LEFT(SUBSTRING(Location, 2, CHARINDEX('*', Location, 2) - 2), 2) END AS Tag,
           COUNT(*) AS Purchases, SUM(Litres) AS Litres, SUM(Amount) AS Amount
    FROM dbo.FuelTransaction
    WHERE Source = 'CardFile' AND IsFraud = 0 AND Location LIKE '*%*%'
    GROUP BY CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date), CASE WHEN Location LIKE '%ULTRAMAR%' THEN 'UL' WHEN Location LIKE '%PETRO%CAN%' OR Location LIKE '%PETROPASS%' THEN 'PC' ELSE LEFT(SUBSTRING(Location, 2, CHARINDEX('*', Location, 2) - 2), 2) END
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
