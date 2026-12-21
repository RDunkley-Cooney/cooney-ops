CREATE PROCEDURE dbo.usp_FuelYardReceivedRefresh
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    SELECT Site, ProductType, DeliveryDate, DeliveredAt, LastEntryAt, TankEntries, LEFT(Tanks, 200) AS Tanks, Litres,
           FuelYardInvoiceID, LEFT(Supplier, 60) AS Supplier, LEFT(InvoiceNo, 30) AS InvoiceNo, InvoiceDate, InvoiceLitres, LitresDiff, InvoiceStatus
    INTO #D FROM dbo.vFuelYardReceivedDeliveryCalc;
    BEGIN TRAN;
    DELETE FROM dbo.FuelYardReceivedDelivery;
    INSERT INTO dbo.FuelYardReceivedDelivery (Site, ProductType, DeliveryDate, DeliveredAt, LastEntryAt, TankEntries, Tanks, Litres,
        FuelYardInvoiceID, Supplier, InvoiceNo, InvoiceDate, InvoiceLitres, LitresDiff, InvoiceStatus)
    SELECT Site, ProductType, DeliveryDate, DeliveredAt, LastEntryAt, TankEntries, Tanks, Litres,
           FuelYardInvoiceID, Supplier, InvoiceNo, InvoiceDate, InvoiceLitres, LitresDiff, InvoiceStatus FROM #D;
    COMMIT;
END
GO
