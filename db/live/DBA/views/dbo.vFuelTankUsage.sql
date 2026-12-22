CREATE VIEW dbo.vFuelTankUsage
AS
WITH R AS (
    SELECT I.*, ROW_NUMBER() OVER (PARTITION BY I.Site, I.TankName ORDER BY I.ReadingTime) AS rn
    FROM dbo.FuelTankInventory AS I
)
SELECT C.Site, C.TankName, C.Product,
       P.ReadingTime AS FromTime, C.ReadingTime AS ToTime,
       CAST(DATEDIFF(minute, P.ReadingTime, C.ReadingTime) / 60.0 AS decimal(7, 1)) AS Hours,
       P.NetL AS FromNetL, C.NetL AS ToNetL,
       ISNULL(D.DeliveredNetL, 0) AS DeliveredNetL, ISNULL(D.Deliveries, 0) AS Deliveries,
       CAST(P.NetL + ISNULL(D.DeliveredNetL, 0) - C.NetL AS decimal(10, 2)) AS UsedNetL
FROM R AS C
JOIN R AS P ON P.Site = C.Site AND P.TankName = C.TankName AND P.rn = C.rn - 1
OUTER APPLY (
    SELECT SUM(X.DeliveredNetL) AS DeliveredNetL, COUNT(*) AS Deliveries
    FROM dbo.FuelTankDelivery AS X
    WHERE X.Site = C.Site AND X.TankName = C.TankName
      AND ISNULL(X.EndTime, X.StartTime) > P.ReadingTime AND ISNULL(X.EndTime, X.StartTime) <= C.ReadingTime
) AS D;
GO
