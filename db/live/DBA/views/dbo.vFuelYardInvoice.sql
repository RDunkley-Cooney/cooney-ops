CREATE VIEW dbo.vFuelYardInvoice
AS
SELECT I.FuelYardInvoiceID, I.Supplier, I.SupplierName, I.AccountNo, I.InvoiceNo, I.InvoiceDate, I.BOL, I.Site,
       L.ProductType, L.Description, Q.Litres, L.UnitPrice,
       I.SubTotal, I.FET, I.PRT, I.HST, I.OtherTax, I.TaxTotal, I.TotalDue,
       CAST(CASE WHEN Q.Litres > 0 THEN I.TotalDue / Q.Litres END AS decimal(9, 4)) AS TotalPerLitre,
       CAST(CASE WHEN Q.Litres > 0 THEN (I.TotalDue - ISNULL(I.HST, 0)) / Q.Litres END AS decimal(9, 4)) AS PerLitreBeforeHST,
       Q.Lines, I.SourceFile, I.LoadedAt
FROM dbo.FuelYardInvoice AS I
-- litres = fuel lines only (Stinson's carbon tax line repeats the litres: ProductType 'Tax', 2026-11-24)
OUTER APPLY (SELECT SUM(CASE WHEN X.ProductType IN ('Diesel', 'DEF') THEN X.Quantity END) AS Litres, COUNT(*) AS Lines
             FROM dbo.FuelYardInvoiceLine AS X WHERE X.FuelYardInvoiceID = I.FuelYardInvoiceID) AS Q
OUTER APPLY (SELECT TOP (1) X.* FROM dbo.FuelYardInvoiceLine AS X WHERE X.FuelYardInvoiceID = I.FuelYardInvoiceID
             ORDER BY CASE WHEN X.ProductType IN ('Diesel', 'DEF') THEN 0 ELSE 1 END, X.LineNumber) AS L;
GO
