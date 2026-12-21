-- the check as the data says it, before anyone's fixes (vFuelYardDeliveryInvoice below adds them)
CREATE VIEW dbo.vFuelYardDeliveryInvoiceRaw
AS
SELECT D.FuelYardDeliveryID, D.DeliveryDate, D.Site, D.Supplier, D.Litres AS SheetLitres, D.TotalCost AS SheetCost,
       D.PricePerLitre AS SheetPrice,
       I.InvoiceNo, I.InvoiceDate, I.BOL, I.Litres AS InvoiceLitres, I.UnitPrice AS InvoicePrice, I.TotalDue AS InvoiceTotal,
       CAST(D.TotalCost - I.TotalDue AS decimal(12, 2)) AS CostDiff,
       CAST(D.Litres - I.Litres AS decimal(12, 2)) AS LitresDiff,
       CASE WHEN I.FuelYardInvoiceID IS NULL THEN 'No invoice'
            WHEN ISNULL(I.Supplier, '') <> ISNULL(D.Supplier, '') THEN 'Supplier differs'
            WHEN ISNULL(I.Site, '') <> D.Site THEN 'Site differs'
            WHEN ABS(ISNULL(D.TotalCost, 0) - ISNULL(I.TotalDue, 0)) <= 1 AND ABS(D.Litres - ISNULL(I.Litres, 0)) <= 1 THEN 'Match'
            ELSE 'Differs' END AS InvoiceStatus,
       I.FuelYardInvoiceID, I.Site AS InvoiceSite, I.Supplier AS InvoiceSupplier
FROM dbo.FuelYardDelivery AS D
OUTER APPLY (
    SELECT TOP (1) V.*
    FROM dbo.vFuelYardInvoice AS V
    WHERE ABS(DATEDIFF(day, V.InvoiceDate, D.DeliveryDate)) <= 7
      AND (    (V.Supplier = D.Supplier AND V.Site = D.Site
                AND (ABS(V.Litres - D.Litres) <= 0.01 * D.Litres OR ABS(V.TotalDue - ISNULL(D.TotalCost, -9)) <= 1))
            OR (ABS(V.Litres - D.Litres) <= 1 AND ABS(V.TotalDue - ISNULL(D.TotalCost, -9)) <= 1))   -- exact litres and total: match even if site / supplier differ
    ORDER BY CASE WHEN V.Supplier = D.Supplier AND V.Site = D.Site THEN 0 ELSE 1 END, ABS(ISNULL(V.TotalDue, 0) - ISNULL(D.TotalCost, 0)), ABS(DATEDIFF(day, V.InvoiceDate, D.DeliveryDate))
) AS I
WHERE D.ProductType = 'Diesel' AND D.DeliveryDate IS NOT NULL
UNION ALL
-- invoices with no delivery row on the sheet
SELECT NULL, NULL, V.Site, V.Supplier, NULL, NULL, NULL,
       V.InvoiceNo, V.InvoiceDate, V.BOL, V.Litres, V.UnitPrice, V.TotalDue, NULL, NULL, 'Not on sheet', V.FuelYardInvoiceID, V.Site, V.Supplier
FROM dbo.vFuelYardInvoice AS V
WHERE V.ProductType = 'Diesel'
  AND NOT EXISTS (SELECT 1 FROM dbo.FuelYardDelivery AS D
                  WHERE D.ProductType = 'Diesel'
                    AND ABS(DATEDIFF(day, V.InvoiceDate, D.DeliveryDate)) <= 7
                    AND (    (D.Supplier = V.Supplier AND D.Site = V.Site
                              AND (ABS(V.Litres - D.Litres) <= 0.01 * D.Litres OR ABS(V.TotalDue - ISNULL(D.TotalCost, -9)) <= 1))
                          OR (ABS(V.Litres - D.Litres) <= 1 AND ABS(V.TotalDue - ISNULL(D.TotalCost, -9)) <= 1)));
GO
