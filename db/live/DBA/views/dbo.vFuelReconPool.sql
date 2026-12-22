CREATE VIEW dbo.vFuelReconPool
AS
SELECT CAST(DATEADD(month, DATEDIFF(month, 0, F.TransDate), 0) AS date) AS MonthStart,
       ISNULL(F.Site, '') AS Site,
       F.ProductType,
       CAST(CASE WHEN F.DriverName LIKE '%Cooney Transit%' THEN 'Cooney Transit' ELSE 'Not in vehicle list' END AS varchar(30)) AS PoolGroup,
       COUNT(*) AS Fills,
       COUNT(DISTINCT ISNULL(F.VehicleNumber, '(blank)')) AS VehicleNumbers,
       CAST(SUM(ISNULL(F.Litres, 0)) AS decimal(14, 2)) AS Litres
FROM dbo.FuelTransaction AS F
WHERE F.Source = 'YardPump' AND F.Direction = 'Truck' AND F.Counted = 1
  AND (F.DriverName LIKE '%Cooney Transit%'
       OR NOT EXISTS (SELECT 1 FROM dbo.VehicleAssetInfo AS V WHERE CAST(V.Number AS varchar(20)) = LTRIM(RTRIM(F.VehicleNumber))))
GROUP BY CAST(DATEADD(month, DATEDIFF(month, 0, F.TransDate), 0) AS date), ISNULL(F.Site, ''), F.ProductType,
         CASE WHEN F.DriverName LIKE '%Cooney Transit%' THEN 'Cooney Transit' ELSE 'Not in vehicle list' END;
GO
