-- Run on SRVSQL. S orders = MISC invoices with no order (ord_hdrnumber 0), invoice
-- number S + ivh_hdrnumber. Tests two ways to find the parent order, for S invoices
-- billed Sept 2026. Four result grids (1-4). Read-only.
--   PRO link: number after the LAST '#' in ivh_remark (e.g. "... ORIG PRO# 790917")
--   BL link:  same ivh_ref_number (BL#) on an invoice that does have an order

USE Transit_Live;
GO

IF OBJECT_ID('tempdb..#S') IS NOT NULL DROP TABLE #S;

SELECT H.ivh_hdrnumber, H.ivh_invoicenumber, H.ivh_definition, H.ivh_billto,
       H.ivh_ref_number, H.ivh_totalcharge, H.ivh_remark,
       CASE WHEN CHARINDEX('#', H.ivh_remark) > 0
            THEN LTRIM(RIGHT(H.ivh_remark, CHARINDEX('#', REVERSE(H.ivh_remark)) - 1))
            ELSE '' END AS Tail
INTO #S
FROM dbo.invoiceheader H
WHERE H.ivh_invoicenumber LIKE 'S%'
  AND ISNULL(H.ord_hdrnumber, 0) = 0
  AND H.ivh_billdate >= '20260901' AND H.ivh_billdate < '20261001';

IF OBJECT_ID('tempdb..#L') IS NOT NULL DROP TABLE #L;

SELECT S.*,
       LEFT(S.Tail, PATINDEX('%[^0-9]%', S.Tail + 'X') - 1) AS ProNumber,
       PO.ord_hdrnumber AS Pro_ord_hdrnumber,
       PO.ord_number    AS Pro_ord_number,
       PB.ivh_billto    AS Pro_billto,
       BL.ord_hdrnumber AS BL_ord_hdrnumber,
       BL.ivh_billto    AS BL_billto
INTO #L
FROM #S S
OUTER APPLY (SELECT TOP 1 O.ord_hdrnumber, O.ord_number
             FROM dbo.orderheader O
             WHERE O.ord_number = LEFT(S.Tail, PATINDEX('%[^0-9]%', S.Tail + 'X') - 1)
               AND LEFT(S.Tail, 1) LIKE '[0-9]') AS PO
OUTER APPLY (SELECT TOP 1 P.ivh_billto
             FROM dbo.invoiceheader P
             WHERE P.ord_hdrnumber = PO.ord_hdrnumber) AS PB
OUTER APPLY (SELECT TOP 1 P.ord_hdrnumber, P.ivh_billto
             FROM dbo.invoiceheader P
             WHERE P.ivh_ref_number = S.ivh_ref_number
               AND ISNULL(P.ord_hdrnumber, 0) > 0
               AND P.ivh_hdrnumber <> S.ivh_hdrnumber
               AND ISNULL(S.ivh_ref_number, '') NOT IN ('', 'UNKNOWN')
             ORDER BY P.ivh_hdrnumber DESC) AS BL;

-- 1. How well each link works (Sept 2026 S invoices)
SELECT CASE WHEN Pro_ord_hdrnumber IS NOT NULL THEN 'Found' ELSE 'Not found' END AS ProLink,
       CASE WHEN BL_ord_hdrnumber  IS NOT NULL THEN 'Found' ELSE 'Not found' END AS BLLink,
       CASE WHEN Pro_ord_hdrnumber IS NULL OR BL_ord_hdrnumber IS NULL THEN '-'
            WHEN Pro_ord_hdrnumber = BL_ord_hdrnumber THEN 'Same order'
            ELSE 'DIFFERENT' END AS Agree,
       CASE WHEN Pro_billto IS NULL THEN '-'
            WHEN Pro_billto = ivh_billto THEN 'Same bill-to'
            ELSE 'Other bill-to' END AS ProBillTo,
       COUNT(*) AS Invoices, SUM(ivh_totalcharge) AS Total
FROM #L
GROUP BY CASE WHEN Pro_ord_hdrnumber IS NOT NULL THEN 'Found' ELSE 'Not found' END,
         CASE WHEN BL_ord_hdrnumber  IS NOT NULL THEN 'Found' ELSE 'Not found' END,
         CASE WHEN Pro_ord_hdrnumber IS NULL OR BL_ord_hdrnumber IS NULL THEN '-'
              WHEN Pro_ord_hdrnumber = BL_ord_hdrnumber THEN 'Same order'
              ELSE 'DIFFERENT' END,
         CASE WHEN Pro_billto IS NULL THEN '-'
              WHEN Pro_billto = ivh_billto THEN 'Same bill-to'
              ELSE 'Other bill-to' END
ORDER BY Invoices DESC;

-- 2. Up to 40 S invoices the PRO link missed or that disagree (to see the remark patterns)
SELECT TOP 40 ivh_invoicenumber, ivh_billto, ivh_totalcharge, ProNumber,
       Pro_ord_number, BL_ord_hdrnumber, ivh_ref_number, ivh_remark
FROM #L
WHERE Pro_ord_hdrnumber IS NULL
   OR (BL_ord_hdrnumber IS NOT NULL AND BL_ord_hdrnumber <> Pro_ord_hdrnumber)
ORDER BY ivh_totalcharge DESC;

-- 3. Charge lines on Sept 2026 S invoices by code (sizes the gap vs ~$8.6K)
SELECT D.cht_itemcode, C.cht_description, D.ivd_type,
       COUNT(DISTINCT D.ivh_hdrnumber) AS Invoices, COUNT(*) AS Lines, SUM(D.ivd_charge) AS Amount
FROM dbo.invoicedetail D
JOIN #S S ON S.ivh_hdrnumber = D.ivh_hdrnumber
LEFT JOIN dbo.chargetype C ON C.cht_itemcode = D.cht_itemcode
GROUP BY D.cht_itemcode, C.cht_description, D.ivd_type
ORDER BY Amount DESC;

-- 4. What is the export view's [Order Number]: ord_number or ord_hdrnumber? (Sept 2026, export filters)
SELECT COUNT(*) AS ViewRows,
       SUM(CASE WHEN N.Hit IS NOT NULL THEN 1 ELSE 0 END) AS Match_ord_number,
       SUM(CASE WHEN H.Hit IS NOT NULL THEN 1 ELSE 0 END) AS Match_ord_hdrnumber,
       SUM(CASE WHEN N.SameAsHdr = 1 THEN 1 ELSE 0 END)   AS ord_number_equals_hdrnumber
FROM dbo.vTTSTMW_OrderandInvoiceInformation_Custom V
OUTER APPLY (SELECT TOP 1 1 AS Hit,
                    CASE WHEN O.ord_number = CAST(O.ord_hdrnumber AS varchar(20)) THEN 1 ELSE 0 END AS SameAsHdr
             FROM dbo.orderheader O
             WHERE O.ord_number = V.[Order Number]) AS N
OUTER APPLY (SELECT TOP 1 1 AS Hit FROM dbo.orderheader O
             WHERE CAST(O.ord_hdrnumber AS varchar(20)) = V.[Order Number]) AS H
WHERE V.[Delivery Date Only] >= '20260901' AND V.[Delivery Date Only] < '20261001'
  AND V.[Order Status] = 'CMP' AND V.[RevType1] = 'CBS';
