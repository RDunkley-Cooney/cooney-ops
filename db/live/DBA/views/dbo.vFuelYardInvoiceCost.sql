CREATE VIEW dbo.vFuelYardInvoiceCost
AS
SELECT V.FuelYardInvoiceID, V.Supplier, V.InvoiceNo, V.InvoiceDate,
       CAST(DATEADD(month, DATEDIFF(month, 0, V.InvoiceDate), 0) AS date) AS MonthStart,
       V.ProductType, V.Litres, V.SubTotal, V.TaxTotal, V.HST, V.TotalDue,
       V.Site AS InvoiceSite, COALESCE(S.SheetSite, V.Site) AS CostSite, S.FixKind
FROM dbo.vFuelYardInvoice AS V
OUTER APPLY (SELECT TOP (1) X.Site AS SheetSite, X.FixKind FROM dbo.vFuelYardDeliveryInvoice AS X
             WHERE X.FuelYardInvoiceID = V.FuelYardInvoiceID AND X.FixKind = 'Sheet' AND X.FuelYardDeliveryID IS NOT NULL) AS S;
GO
