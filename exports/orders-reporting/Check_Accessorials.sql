-- Run on SRVSQL. Two result grids: A (totals) and B (charge lines by code).

USE Transit_Live;
GO

-- A. Totals from the view, including the Tax Out columns (September 2026)
SELECT COUNT(*)                          AS Orders,
       SUM([Line Haul Revenue])           AS LineHaul,
       SUM([Fuel Surcharge])              AS Fuel,
       SUM([Accessorial Revenue])         AS Acc,
       SUM([Accessorial Revenue Tax Out]) AS AccTaxOut,
       SUM([Total Revenue])               AS Total,
       SUM([Total Revenue Tax Out])       AS TotalTaxOut,
       SUM(CASE WHEN [Order Number] = 0 THEN 1 ELSE 0 END) AS Order0Rows
FROM dbo.vTTSTMW_OrderandInvoiceInformation_Custom
WHERE [Delivery Date Only] >= '20260901' AND [Delivery Date Only] < '20261001'
  AND [Order Status] = 'CMP' AND [RevType1] = 'CBS';

-- B. Charge lines by code, real orders only (order number 0 left out)
SELECT D.cht_itemcode, C.cht_description, D.ivd_type,
       COUNT(DISTINCT D.ord_hdrnumber) AS Orders,
       COUNT(*)                        AS Lines,
       SUM(D.ivd_charge)               AS Amount
FROM dbo.invoicedetail D
LEFT JOIN dbo.chargetype C ON C.cht_itemcode = D.cht_itemcode
WHERE D.ord_hdrnumber > 0
  AND D.ord_hdrnumber IN (
        SELECT [Order Number] FROM dbo.vTTSTMW_OrderandInvoiceInformation_Custom
        WHERE [Delivery Date Only] >= '20260901' AND [Delivery Date Only] < '20261001'
          AND [Order Status] = 'CMP' AND [RevType1] = 'CBS')
GROUP BY D.cht_itemcode, C.cht_description, D.ivd_type
ORDER BY Amount DESC;
