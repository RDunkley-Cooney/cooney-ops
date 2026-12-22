CREATE VIEW dbo.vFuelYardDelivery
AS
SELECT D.FuelYardDeliveryID, D.FuelYear, D.MonthStart, D.DeliveryDate, D.Site, D.ProductType, D.Supplier, D.Invoice,
       D.Litres, D.TotalCost, D.PricePerLitre,
       CAST(CASE WHEN D.Litres > 0 AND D.TotalCost > 0 THEN D.TotalCost / D.Litres END AS decimal(9, 4)) AS CostPerLitre,
       D.SheetName, D.SheetRow, D.SourceFile, D.LoadedAt
FROM dbo.FuelYardDelivery AS D;
GO
