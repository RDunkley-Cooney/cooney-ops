CREATE VIEW dbo.vFuelCardUnit
AS
WITH U AS (
    SELECT F.Source AS Supplier, CAST(CASE WHEN F.Source = 'PetroPass' THEN 'Driver' ELSE 'Truck' END AS varchar(10)) AS CardKind,
           LTRIM(RTRIM(F.CardNumber)) AS CardNumber, UPPER(LTRIM(RTRIM(F.VehicleNumber))) AS VehicleNumber, COALESCE(F.DriverName, F.CardDriverName) AS DriverName,
           F.TransDate, F.Litres, F.Amount
    FROM dbo.FuelTransaction F
    WHERE F.Source IN ('PetroPass', 'Esso', 'Stinson', 'Ultramar') AND F.Direction = 'Truck' AND ISNULL(F.CardNumber, '') <> '' AND F.IsFraud = 0
    UNION ALL
    SELECT 'Yard', 'Truck', LTRIM(RTRIM(F.VehicleCard)), UPPER(LTRIM(RTRIM(F.VehicleNumber))), F.DriverName, F.TransDate, F.Litres, F.Amount
    FROM dbo.FuelTransaction F
    WHERE F.Source = 'YardPump' AND ISNULL(F.VehicleCard, '') NOT IN ('', '0') AND F.IsFraud = 0
    UNION ALL
    SELECT 'Yard', 'Driver', LTRIM(RTRIM(F.DriverCard)), UPPER(LTRIM(RTRIM(F.VehicleNumber))), F.DriverName, F.TransDate, F.Litres, F.Amount
    FROM dbo.FuelTransaction F
    WHERE F.Source = 'YardPump' AND ISNULL(F.DriverCard, '') NOT IN ('', '0') AND F.IsFraud = 0
)
SELECT Supplier, CardKind, CardNumber, VehicleNumber, DriverName,
       COUNT(*) AS Purchases, CAST(SUM(Litres) AS decimal(12, 2)) AS Litres,
       MIN(TransDate) AS FirstUsed, MAX(TransDate) AS LastUsed,
       SUM(CASE WHEN TransDate >= DATEADD(day, -90, CAST(GETDATE() AS date)) THEN 1 ELSE 0 END) AS Purchases90d,
       CAST(SUM(CASE WHEN TransDate >= DATEADD(day, -90, CAST(GETDATE() AS date)) THEN Litres ELSE 0 END) AS decimal(12, 2)) AS Litres90d
FROM U
GROUP BY Supplier, CardKind, CardNumber, VehicleNumber, DriverName;
GO
