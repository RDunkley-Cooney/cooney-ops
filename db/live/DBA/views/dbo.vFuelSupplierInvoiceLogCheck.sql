CREATE VIEW dbo.vFuelSupplierInvoiceLogCheck
AS
WITH I AS (
    SELECT InvoiceNo, InvoiceDate, InvoiceAmount, RIGHT(REPLACE(InvoiceNo, '-', ''), 6) AS K
    FROM dbo.FuelSupplierInvoice
    WHERE Supplier = 'Esso'
      AND EXISTS (SELECT 1 FROM dbo.FuelSupplierBill B WHERE B.FuelYear = YEAR(InvoiceDate))
), L AS (
    SELECT FuelYear, SheetName, SheetRow, CAST(InvoiceNo AS varchar(30)) AS InvoiceNo, InvoiceDate, Amount,
           NULLIF(RIGHT(REPLACE(ISNULL(CAST(InvoiceNo AS varchar(30)), ''), '-', ''), 6), '') AS K
    FROM dbo.FuelSupplierBill
    WHERE SupplierLabel LIKE '%Esso%'
), X AS (
    SELECT I.InvoiceNo, I.InvoiceDate, I.InvoiceAmount,
           COALESCE(N.InvoiceNo, A.InvoiceNo) AS LogInvoiceNo, COALESCE(N.InvoiceDate, A.InvoiceDate) AS LogDate,
           COALESCE(N.Amount, A.Amount) AS LogAmount, COALESCE(N.SheetName, A.SheetName) AS LogSheet, COALESCE(N.SheetRow, A.SheetRow) AS LogRow,
           CAST(CASE WHEN N.K IS NOT NULL AND ABS(N.Amount - I.InvoiceAmount) > 0.5 THEN 'Amount differs'
                     WHEN N.K IS NOT NULL THEN 'OK'
                     WHEN A.Amount IS NOT NULL THEN 'Invoice # differs'
                     ELSE 'Not in payables log' END AS varchar(30)) AS Issue
    FROM I
    OUTER APPLY (SELECT TOP (1) L.* FROM L WHERE L.K = I.K ORDER BY ABS(L.Amount - I.InvoiceAmount)) N
    OUTER APPLY (SELECT TOP (1) L.* FROM L
                 WHERE N.K IS NULL AND ABS(L.Amount - I.InvoiceAmount) <= 0.02
                   AND ABS(DATEDIFF(day, ISNULL(L.InvoiceDate, I.InvoiceDate), I.InvoiceDate)) <= 14
                 ORDER BY ABS(DATEDIFF(day, ISNULL(L.InvoiceDate, I.InvoiceDate), I.InvoiceDate))) A
    UNION ALL
    SELECT NULL, NULL, NULL, L.InvoiceNo, L.InvoiceDate, L.Amount, L.SheetName, L.SheetRow, 'Not on Esso invoice list'
    FROM L
    WHERE L.InvoiceDate BETWEEN (SELECT MIN(InvoiceDate) FROM I) AND (SELECT MAX(InvoiceDate) FROM I)
      AND NOT EXISTS (SELECT 1 FROM I WHERE I.K = L.K)
      AND NOT EXISTS (SELECT 1 FROM I WHERE ABS(L.Amount - I.InvoiceAmount) <= 0.02
                                        AND ABS(DATEDIFF(day, L.InvoiceDate, I.InvoiceDate)) <= 14)
)
SELECT X.*,
       CAST(CASE X.Issue
            WHEN 'Amount differs' THEN 'Esso invoice ' + X.InvoiceNo + ' is $' + CONVERT(varchar(20), CAST(X.InvoiceAmount AS money), 1)
                 + ' but the payables log (' + X.LogSheet + ' row ' + CAST(X.LogRow AS varchar(10)) + ') has $' + CONVERT(varchar(20), CAST(X.LogAmount AS money), 1)
            WHEN 'Invoice # differs' THEN 'Esso invoice ' + X.InvoiceNo + ' ($' + CONVERT(varchar(20), CAST(X.InvoiceAmount AS money), 1)
                 + ') is in the payables log as ' + ISNULL(X.LogInvoiceNo, '(no #)') + ' (' + X.LogSheet + ' row ' + CAST(X.LogRow AS varchar(10)) + ')'
            WHEN 'Not in payables log' THEN 'Esso invoice ' + X.InvoiceNo + ' of ' + CONVERT(varchar(10), X.InvoiceDate, 120) + ' ($'
                 + CONVERT(varchar(20), CAST(X.InvoiceAmount AS money), 1) + ') is not in the payables log'
            WHEN 'Not on Esso invoice list' THEN 'Payables log Esso line ' + ISNULL(X.LogInvoiceNo, '(no #)') + ' of ' + ISNULL(CONVERT(varchar(10), X.LogDate, 120), '?')
                 + ' ($' + CONVERT(varchar(20), CAST(X.LogAmount AS money), 1) + ', ' + X.LogSheet + ' row ' + CAST(X.LogRow AS varchar(10)) + ') is not on Esso''s invoice list'
            END AS nvarchar(300)) AS Message
FROM X;
GO
