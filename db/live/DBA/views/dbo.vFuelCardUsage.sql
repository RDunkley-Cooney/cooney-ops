CREATE VIEW dbo.vFuelCardUsage
AS
SELECT C.Supplier, C.CardKind, C.CardNumber,
       C.Purchases, C.Litres, C.FirstUsed, C.LastUsed, C.Purchases90d, C.Litres90d,
       L.VehicleNumber AS LastTruck, L.DriverName AS LastDriver,
       STUFF((SELECT ', ' + ISNULL(X.VehicleNumber, '?') FROM dbo.vFuelCardUnit X
              WHERE X.Supplier = C.Supplier AND X.CardKind = C.CardKind AND X.CardNumber = C.CardNumber AND X.Purchases90d > 0
              GROUP BY X.VehicleNumber ORDER BY SUM(X.Purchases90d) DESC
              FOR XML PATH('')), 1, 2, '') AS Trucks90d,
       STUFF((SELECT ', ' + X.DriverName FROM dbo.vFuelCardUnit X
              WHERE X.Supplier = C.Supplier AND X.CardKind = C.CardKind AND X.CardNumber = C.CardNumber AND X.Purchases90d > 0 AND X.DriverName IS NOT NULL
              GROUP BY X.DriverName ORDER BY SUM(X.Purchases90d) DESC
              FOR XML PATH('')), 1, 2, '') AS Drivers90d,
       FC.Status AS CardListStatus, FC.VehicleNumber AS CardListTruck, FC.DriverID AS CardListDriver,
       CV.VehicleNumber AS AssignedTruck, CV.Method AS AssignedHow,
       RG.HolderName AS RegisterHolder, RG.DriverType AS RegisterDriverType, RG.VehicleNumber AS RegisterTruck, RG.Status AS RegisterStatus   -- our card register (script 20, 2026-12-12)
FROM (SELECT Supplier, CardKind, CardNumber, SUM(Purchases) AS Purchases, SUM(Litres) AS Litres, MIN(FirstUsed) AS FirstUsed,
             MAX(LastUsed) AS LastUsed, SUM(Purchases90d) AS Purchases90d, SUM(Litres90d) AS Litres90d
      FROM dbo.vFuelCardUnit GROUP BY Supplier, CardKind, CardNumber) C
OUTER APPLY (SELECT TOP 1 F.VehicleNumber, COALESCE(F.DriverName, F.CardDriverName) AS DriverName FROM dbo.FuelTransaction F
             WHERE F.IsFraud = 0 AND F.Source = CASE WHEN C.Supplier = 'Yard' THEN 'YardPump' ELSE C.Supplier END
               AND C.CardNumber = CASE WHEN C.Supplier <> 'Yard' THEN LTRIM(RTRIM(F.CardNumber))
                                       WHEN C.CardKind = 'Truck' THEN LTRIM(RTRIM(F.VehicleCard)) ELSE LTRIM(RTRIM(F.DriverCard)) END
             ORDER BY F.TransDate DESC, F.TransDateTime DESC) L
LEFT JOIN dbo.FuelCard FC ON FC.Supplier = C.Supplier AND FC.CardNumber = C.CardNumber
LEFT JOIN dbo.FuelCardVehicle CV ON CV.Supplier = C.Supplier AND CV.CardNumber = C.CardNumber
OUTER APPLY (SELECT TOP (1) R.HolderName, R.DriverType, R.VehicleNumber, R.Status FROM dbo.FuelCardRegister R
             WHERE C.Supplier <> 'Yard' AND R.Supplier = C.Supplier
               AND (R.CardNumber = C.CardNumber
                    OR (LEN(REPLACE(C.CardNumber, '.', '')) BETWEEN 4 AND 10 AND RIGHT(R.CardNumber, LEN(REPLACE(C.CardNumber, '.', ''))) = REPLACE(C.CardNumber, '.', '')))
             ORDER BY CASE WHEN R.CardNumber = C.CardNumber THEN 0 ELSE 1 END) RG;
GO
