CREATE VIEW dbo.vFuelCard
AS
SELECT C.Supplier, C.CardNumber, C.VehicleNumber, C.DriverID, C.Company, C.Status, C.StatusSince, C.VehicleSince,
       C.FirstListedAt, C.LastListedAt, C.SourceFile,
       P.LastPurchase, P.LastPurchaseUnit, P.Purchases90d
FROM dbo.FuelCard AS C
OUTER APPLY (SELECT MAX(F.TransDate) AS LastPurchase,
                    (SELECT TOP 1 F2.VehicleNumber FROM dbo.FuelTransaction F2
                     WHERE F2.Supplier = C.Supplier AND F2.CardNumber = C.CardNumber AND F2.IsFraud = 0 ORDER BY F2.TransDate DESC, F2.TransDateTime DESC) AS LastPurchaseUnit,
                    SUM(CASE WHEN F.TransDate >= DATEADD(day, -90, GETDATE()) THEN 1 ELSE 0 END) AS Purchases90d
             FROM dbo.FuelTransaction AS F
             WHERE F.Supplier = C.Supplier AND F.CardNumber = C.CardNumber AND F.Direction = 'Truck' AND F.IsFraud = 0) AS P;
GO
