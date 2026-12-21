CREATE VIEW dbo.vFuelYardDeliveryTankCheck
AS
SELECT S.Site, S.DeliveryDate AS SheetDate, S.Litres AS SheetLitres, S.Supplier, S.TotalCost,
       T.StartTime AS TankStart, T.DeliveredGrossL AS TankGrossL, T.DeliveredNetL AS TankNetL,
       CAST(S.Litres - T.DeliveredNetL AS decimal(12, 2)) AS DiffNetL,
       CAST(CASE WHEN T.DeliveredNetL > 0 THEN (S.Litres - T.DeliveredNetL) * 100.0 / T.DeliveredNetL END AS decimal(7, 2)) AS DiffPct,
       CASE WHEN T.FuelTankDeliveryID IS NULL THEN 'No tank reading' ELSE 'Matched' END AS CheckStatus,
       S.FuelYardDeliveryID, T.FuelTankDeliveryID
FROM dbo.FuelYardDelivery AS S
OUTER APPLY (SELECT TOP (1) X.* FROM dbo.FuelTankDelivery AS X
             WHERE X.Site = S.Site AND ABS(DATEDIFF(day, X.StartTime, S.DeliveryDate)) <= 2
             ORDER BY ABS(X.DeliveredNetL - S.Litres)) AS T
WHERE S.ProductType = 'Diesel' AND S.DeliveryDate IS NOT NULL
  AND S.Site IN (SELECT DISTINCT Site FROM dbo.FuelTankDelivery)
  AND S.DeliveryDate >= (SELECT DATEADD(day, -2, MIN(StartTime)) FROM dbo.FuelTankDelivery)
UNION ALL
SELECT T.Site, NULL, NULL, NULL, NULL, T.StartTime, T.DeliveredGrossL, T.DeliveredNetL, NULL, NULL, 'Not on sheet', NULL, T.FuelTankDeliveryID
FROM dbo.FuelTankDelivery AS T
WHERE NOT EXISTS (SELECT 1 FROM dbo.FuelYardDelivery AS S
                  WHERE S.Site = T.Site AND S.ProductType = 'Diesel' AND ABS(DATEDIFF(day, T.StartTime, S.DeliveryDate)) <= 2);
GO
