CREATE VIEW dbo.vFuelSupplierBill
AS
SELECT B.FuelSupplierBillID, B.FuelYear, B.MonthStart, ISNULL(M.Supplier, B.SupplierLabel) AS Supplier, M.Kind, M.Source, M.CardTag,
       B.SupplierLabel, B.InvoiceNo, B.InvoiceDate, B.Amount, B.SheetName, B.SheetRow, B.SourceFile, B.LoadedAt
FROM dbo.FuelSupplierBill B
OUTER APPLY (SELECT TOP (1) X.Supplier, X.Kind, X.Source, X.CardTag FROM dbo.FuelSupplierBillMap X
             WHERE UPPER(B.SupplierLabel) LIKE X.LabelLike ORDER BY X.Priority) M;
GO
