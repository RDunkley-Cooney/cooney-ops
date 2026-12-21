CREATE VIEW dbo.vFuelYardReceivedDeliveryCalc
AS
WITH R AS (SELECT FuelYardTransID, TankID, TankName, Site, ProductType, ReceivedAt, Litres FROM dbo.vFuelYardReceived),
S AS (       -- an entry starts a delivery when the same site / product has no entry in the 18 hours before it
             -- (2026-12-10: was 60 minutes; the yard keys each tank's half separately, Jun 10 at 6:15 AM and 6:15 PM)
    SELECT R.*, CASE WHEN EXISTS (SELECT 1 FROM R AS R2
                                  WHERE R2.Site = R.Site AND R2.ProductType = R.ProductType
                                    AND R2.ReceivedAt < R.ReceivedAt AND R2.ReceivedAt >= DATEADD(hour, -18, R.ReceivedAt))
                     THEN 0 ELSE 1 END AS IsStart
    FROM R
), G AS (
    SELECT S.*, (SELECT MAX(S2.ReceivedAt) FROM S AS S2
                 WHERE S2.IsStart = 1 AND S2.Site = S.Site AND S2.ProductType = S.ProductType AND S2.ReceivedAt <= S.ReceivedAt) AS DeliveredAt
    FROM S
), D AS (
    SELECT G.Site, G.ProductType, G.DeliveredAt, CAST(G.DeliveredAt AS date) AS DeliveryDate, MAX(G.ReceivedAt) AS LastEntryAt,
           COUNT(*) AS TankEntries, CAST(SUM(G.Litres) AS decimal(12, 2)) AS Litres,
           STUFF((SELECT ' + ' + X.TankName FROM G AS X
                  WHERE X.Site = G.Site AND X.ProductType = G.ProductType AND X.DeliveredAt = G.DeliveredAt
                  ORDER BY X.TankName FOR XML PATH('')), 1, 3, '') AS Tanks
    FROM G
    GROUP BY G.Site, G.ProductType, G.DeliveredAt
)
SELECT D.Site, D.ProductType, D.DeliveryDate, D.DeliveredAt, D.LastEntryAt, D.TankEntries, D.Tanks, D.Litres,
       I.FuelYardInvoiceID, I.Supplier, I.InvoiceNo, I.InvoiceDate, I.InvoiceLitres,
       CAST(D.Litres - I.InvoiceLitres AS decimal(12, 2)) AS LitresDiff,
       CAST(CASE WHEN I.FuelYardInvoiceID IS NULL THEN 'No invoice found' WHEN I.Half = 1 THEN 'Matched (1 tank)' ELSE 'Matched' END AS varchar(20)) AS InvoiceStatus
FROM D
-- a delivery keyed into one tank only (May 15: 25,103 L, the other half never entered) also matches an invoice of twice its litres
OUTER APPLY (SELECT TOP (1) FI.FuelYardInvoiceID, FI.Supplier, FI.InvoiceNo, FI.InvoiceDate, V.Litres AS InvoiceLitres,
                    CASE WHEN ABS(V.Litres - D.Litres) <= D.Litres * 0.05 THEN 0 ELSE 1 END AS Half
             FROM dbo.FuelYardInvoice AS FI
             JOIN dbo.vFuelYardInvoice AS V ON V.FuelYardInvoiceID = FI.FuelYardInvoiceID
             JOIN dbo.vFuelYardInvoiceCost AS C ON C.FuelYardInvoiceID = FI.FuelYardInvoiceID
             WHERE C.CostSite = D.Site AND V.ProductType = D.ProductType
               AND ABS(DATEDIFF(day, FI.InvoiceDate, D.DeliveryDate)) <= 2
               AND (ABS(V.Litres - D.Litres) <= D.Litres * 0.05
                    OR (D.TankEntries = 1 AND ABS(V.Litres - 2 * D.Litres) <= 2 * D.Litres * 0.05))
             ORDER BY CASE WHEN ABS(V.Litres - D.Litres) <= D.Litres * 0.05 THEN 0 ELSE 1 END,
                      ABS(DATEDIFF(day, FI.InvoiceDate, D.DeliveryDate)), ABS(V.Litres - D.Litres)) AS I;
GO
