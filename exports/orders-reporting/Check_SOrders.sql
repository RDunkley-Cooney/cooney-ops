-- Run on SRVSQL. Finds how "S" billing orders are stored and tied to their parent order.
-- Eight result grids (1, 2, 3, 3b, 4-7). Paste all of them back. Read-only.
-- Grids 2, 5 and 7 use SELECT * on purpose, to show every field (including any
-- reference / master-order field) without guessing column names.

USE Transit_Live;
GO

-- 1. S orders by status and revenue type (are they CMP / CBS?), all time
SELECT ord_status, ord_revtype1, COUNT(*) AS Orders,
       MIN(ord_completiondate) AS FirstCompleted, MAX(ord_completiondate) AS LastCompleted
FROM dbo.orderheader
WHERE ord_number LIKE 'S%'
GROUP BY ord_status, ord_revtype1
ORDER BY Orders DESC;

-- 2. Twenty recent S orders, every column (look for a parent / master / reference field)
SELECT TOP 20 *
FROM dbo.orderheader
WHERE ord_number LIKE 'S%'
ORDER BY ord_hdrnumber DESC;

-- 3. What is the view's [Order Number]: ord_number or ord_hdrnumber? (Sept 2026, export filters)
--    Text comparison only: the view's [Order Number] is varchar and holds non-numeric values.
SELECT COUNT(*) AS ViewRows,
       SUM(CASE WHEN N.Hit IS NOT NULL THEN 1 ELSE 0 END) AS Match_ord_number,
       SUM(CASE WHEN H.Hit IS NOT NULL THEN 1 ELSE 0 END) AS Match_ord_hdrnumber,
       SUM(CASE WHEN V.[Order Number] LIKE 'S%' THEN 1 ELSE 0 END) AS S_Rows,
       SUM(CASE WHEN V.[Order Number] LIKE '%[^0-9]%' THEN 1 ELSE 0 END) AS NonNumeric_Rows
FROM dbo.vTTSTMW_OrderandInvoiceInformation_Custom V
OUTER APPLY (SELECT TOP 1 1 AS Hit FROM dbo.orderheader O
             WHERE O.ord_number = V.[Order Number]) AS N
OUTER APPLY (SELECT TOP 1 1 AS Hit FROM dbo.orderheader O
             WHERE CAST(O.ord_hdrnumber AS varchar(20)) = V.[Order Number]) AS H
WHERE V.[Delivery Date Only] >= '20260901' AND V.[Delivery Date Only] < '20261001'
  AND V.[Order Status] = 'CMP' AND V.[RevType1] = 'CBS';

-- 3b. Non-numeric order numbers in the view (all dates, no filters), by status / rev type
SELECT TOP 30 V.[Order Number], V.[Order Status], V.[RevType1], V.[Delivery Date Only],
       V.[Bill To ID], V.[Total Revenue]
FROM dbo.vTTSTMW_OrderandInvoiceInformation_Custom V
WHERE V.[Order Number] LIKE '%[^0-9]%'
ORDER BY V.[Delivery Date Only] DESC;

-- 4. Charge lines on S orders billed in Sept 2026, by charge code and invoice type
SELECT D.cht_itemcode, C.cht_description, D.ivd_type, H.ivh_definition,
       COUNT(DISTINCT D.ord_hdrnumber) AS SOrders,
       COUNT(*)                        AS Lines,
       SUM(D.ivd_charge)               AS Amount
FROM dbo.invoicedetail D
JOIN dbo.orderheader O        ON O.ord_hdrnumber = D.ord_hdrnumber
LEFT JOIN dbo.invoiceheader H ON H.ivh_hdrnumber = D.ivh_hdrnumber
LEFT JOIN dbo.chargetype C    ON C.cht_itemcode = D.cht_itemcode
WHERE O.ord_number LIKE 'S%'
  AND D.ivd_billdate >= '20260901' AND D.ivd_billdate < '20261001'
GROUP BY D.cht_itemcode, C.cht_description, D.ivd_type, H.ivh_definition
ORDER BY Amount DESC;

-- 5. Twenty recent invoices for S orders, every column (ref number / apply-to / misc number)
SELECT TOP 20 H.*
FROM dbo.invoiceheader H
JOIN dbo.orderheader O ON O.ord_hdrnumber = H.ord_hdrnumber
WHERE O.ord_number LIKE 'S%'
ORDER BY H.ivh_hdrnumber DESC;

-- 6. Invoices NOT tied to any order (ord_hdrnumber 0) in Sept 2026, by type.
--    These carried large SHUNT / WAIT amounts in the first accessorial check.
SELECT ivh_definition, LEFT(ivh_invoicenumber, 1) AS InvoicePrefix,
       COUNT(*) AS Invoices, SUM(ivh_totalcharge) AS Total
FROM dbo.invoiceheader
WHERE ISNULL(ord_hdrnumber, 0) = 0
  AND ivh_billdate >= '20260901' AND ivh_billdate < '20261001'
GROUP BY ivh_definition, LEFT(ivh_invoicenumber, 1)
ORDER BY Total DESC;

-- 7. Reference numbers stored against S orders (TMW referencenumber table).
--    If this one errors, skip it and send the rest.
SELECT TOP 50 R.*
FROM dbo.referencenumber R
WHERE R.ref_table = 'orderheader'
  AND R.ref_tablekey IN (SELECT TOP 20 ord_hdrnumber FROM dbo.orderheader
                         WHERE ord_number LIKE 'S%' ORDER BY ord_hdrnumber DESC)
ORDER BY R.ref_tablekey DESC;
