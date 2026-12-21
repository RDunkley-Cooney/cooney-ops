CREATE VIEW dbo.vFuelTankInventory
AS
SELECT I.Site, I.TankName, I.Product, I.ReadingTime, CAST(I.ReadingTime AS date) AS ReadingDate,
       I.CapacityL, I.GrossL, I.NetL, I.UllageL, I.LevelCm, I.TempC, I.WaterL, I.WaterCm,
       CAST(CASE WHEN I.CapacityL > 0 THEN I.GrossL * 100.0 / I.CapacityL END AS decimal(5, 1)) AS PctFull,
       I.FuelTankInventoryID
FROM dbo.FuelTankInventory AS I;
GO
