CREATE VIEW dbo.vFuelYardReceivedDelivery
AS
SELECT Site, ProductType, DeliveryDate, DeliveredAt, LastEntryAt, TankEntries, Tanks, Litres,
       FuelYardInvoiceID, Supplier, InvoiceNo, InvoiceDate, InvoiceLitres, LitresDiff, InvoiceStatus, RefreshedAt
FROM dbo.FuelYardReceivedDelivery;
GO
