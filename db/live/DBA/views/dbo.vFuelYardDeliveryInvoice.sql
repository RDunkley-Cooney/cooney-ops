CREATE VIEW dbo.vFuelYardDeliveryInvoice
AS
SELECT R.FuelYardDeliveryID, R.DeliveryDate, R.Site, R.Supplier, R.SheetLitres, R.SheetCost, R.SheetPrice,
       R.InvoiceNo, R.InvoiceDate, R.BOL, R.InvoiceLitres, R.InvoicePrice, R.InvoiceTotal, R.CostDiff, R.LitresDiff,
       CAST(CASE WHEN F.Kind IS NOT NULL AND R.InvoiceStatus IN ('Site differs', 'Supplier differs') THEN 'Match'
                 ELSE R.InvoiceStatus END AS varchar(20)) AS InvoiceStatus,
       R.FuelYardInvoiceID, R.InvoiceSite, R.InvoiceSupplier,
       R.InvoiceStatus AS InvoiceStatusRaw, F.Kind AS FixKind, F.FixedBy, F.FixedAt,
       CASE WHEN F.Kind = 'Sheet' THEN R.Site ELSE COALESCE(R.InvoiceSite, R.Site) END AS CostSite
FROM dbo.vFuelYardDeliveryInvoiceRaw AS R
LEFT JOIN dbo.FuelYardDeliveryFix AS F ON F.FuelYardDeliveryID = R.FuelYardDeliveryID AND F.FuelYardInvoiceID = R.FuelYardInvoiceID;
GO
