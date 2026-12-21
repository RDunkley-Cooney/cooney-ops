-- Run on SRVSQL. "S" billing orders are not in orderheader (only 3 master/cancelled
-- rows), so look in the invoices. Six result grids (A-F). Read-only.

USE Transit_Live;
GO

-- A. Invoices whose number starts with S, by type / status (all time)
SELECT ivh_definition, ivh_invoicestatus,
       CASE WHEN ISNULL(ord_hdrnumber, 0) = 0 THEN 'No order' ELSE 'Has order' END AS OrderLink,
       COUNT(*) AS Invoices, SUM(ivh_totalcharge) AS Total,
       MIN(ivh_billdate) AS FirstBilled, MAX(ivh_billdate) AS LastBilled
FROM dbo.invoiceheader
WHERE ivh_invoicenumber LIKE 'S%'
GROUP BY ivh_definition, ivh_invoicestatus,
         CASE WHEN ISNULL(ord_hdrnumber, 0) = 0 THEN 'No order' ELSE 'Has order' END
ORDER BY Invoices DESC;

-- B. Twenty recent S invoices, every column (look for the parent order:
--    ivh_ref_number, ivh_misc_number, ivh_applyto, ivh_remark, ...)
SELECT TOP 20 *
FROM dbo.invoiceheader
WHERE ivh_invoicenumber LIKE 'S%'
ORDER BY ivh_hdrnumber DESC;

-- C. Their charge lines, every column, for the same 20 invoices
--    (ivd_ord_number / ivd_refnum may name the parent order)
SELECT D.*
FROM dbo.invoicedetail D
WHERE D.ivh_hdrnumber IN (SELECT TOP 20 ivh_hdrnumber FROM dbo.invoiceheader
                          WHERE ivh_invoicenumber LIKE 'S%' ORDER BY ivh_hdrnumber DESC)
ORDER BY D.ivh_hdrnumber DESC, D.ivd_sequence;

-- D. All invoices billed Sept 2026 by type, prefix and order link (sizes the gap)
SELECT ivh_definition, LEFT(ivh_invoicenumber, 1) AS InvoicePrefix,
       CASE WHEN ISNULL(ord_hdrnumber, 0) = 0 THEN 'No order' ELSE 'Has order' END AS OrderLink,
       COUNT(*) AS Invoices, SUM(ivh_totalcharge) AS Total
FROM dbo.invoiceheader
WHERE ivh_billdate >= '20260901' AND ivh_billdate < '20261001'
GROUP BY ivh_definition, LEFT(ivh_invoicenumber, 1),
         CASE WHEN ISNULL(ord_hdrnumber, 0) = 0 THEN 'No order' ELSE 'Has order' END
ORDER BY Total DESC;

-- E. What is the view's [Order Number]: ord_number or ord_hdrnumber? (Sept 2026, export filters)
SELECT COUNT(*) AS ViewRows,
       SUM(CASE WHEN N.Hit IS NOT NULL THEN 1 ELSE 0 END) AS Match_ord_number,
       SUM(CASE WHEN H.Hit IS NOT NULL THEN 1 ELSE 0 END) AS Match_ord_hdrnumber,
       SUM(CASE WHEN V.[Order Number] LIKE '%[^0-9]%' THEN 1 ELSE 0 END) AS NonNumeric_Rows
FROM dbo.vTTSTMW_OrderandInvoiceInformation_Custom V
OUTER APPLY (SELECT TOP 1 1 AS Hit FROM dbo.orderheader O
             WHERE O.ord_number = V.[Order Number]) AS N
OUTER APPLY (SELECT TOP 1 1 AS Hit FROM dbo.orderheader O
             WHERE CAST(O.ord_hdrnumber AS varchar(20)) = V.[Order Number]) AS H
WHERE V.[Delivery Date Only] >= '20260901' AND V.[Delivery Date Only] < '20261001'
  AND V.[Order Status] = 'CMP' AND V.[RevType1] = 'CBS';

-- F. Non-numeric order numbers in the view (all dates, no filters)
SELECT TOP 30 V.[Order Number], V.[Order Status], V.[RevType1], V.[Delivery Date Only],
       V.[Bill To ID], V.[Total Revenue]
FROM dbo.vTTSTMW_OrderandInvoiceInformation_Custom V
WHERE V.[Order Number] LIKE '%[^0-9]%'
ORDER BY V.[Delivery Date Only] DESC;
