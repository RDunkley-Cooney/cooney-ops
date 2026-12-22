CREATE VIEW dbo.vFuelTankDelivery
AS
SELECT D.Site, D.TankName, D.Product, D.StartTime, D.EndTime, CAST(D.StartTime AS date) AS DeliveryDate,
       DATEDIFF(minute, D.StartTime, D.EndTime) AS Minutes,
       D.DeliveredGrossL, D.DeliveredNetL, D.CapacityL,
       D.StartGrossL, D.EndGrossL,
       CAST(CASE WHEN D.CapacityL > 0 THEN D.StartGrossL * 100.0 / D.CapacityL END AS decimal(5, 1)) AS StartPctFull,
       CAST(CASE WHEN D.CapacityL > 0 THEN D.EndGrossL * 100.0 / D.CapacityL END AS decimal(5, 1)) AS EndPctFull,
       D.StartTempC, D.EndTempC, D.EndWaterL, D.EndUllageL, D.FuelTankDeliveryID
FROM dbo.FuelTankDelivery AS D;
GO
