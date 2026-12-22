CREATE VIEW dbo.vFuelYardDeliveryMonth
AS
SELECT MonthStart, Site, ProductType, COUNT(*) AS Deliveries, SUM(Litres) AS Litres, SUM(TotalCost) AS TotalCost,
       CAST(CASE WHEN SUM(Litres) > 0 THEN SUM(TotalCost) / SUM(Litres) END AS decimal(9, 4)) AS CostPerLitre
FROM dbo.FuelYardDelivery
GROUP BY MonthStart, Site, ProductType;
GO
