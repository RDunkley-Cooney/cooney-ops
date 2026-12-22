CREATE VIEW dbo.vFuelYardMatchDetail
AS
SELECT CAST(DATEADD(month, DATEDIFF(month, 0, P.TransDate), 0) AS date) AS MonthStart,
       COALESCE(P.VehicleNumber, LTRIM(RTRIM(D.VehicleNumber))) AS VehicleNumber,
       P.ProductType,
       COALESCE(M.MatchStatus, CASE WHEN CM.MonthStart IS NULL THEN 'Card not in yet' ELSE 'No card row' END) AS MatchStatus,
       P.FuelYardTransID, P.TransDateTime AS PumpDateTime, P.Litres AS PumpLitres, P.DriverName, P.Site, P.Odometer,
       D.id AS FuelDetailID, D.PurchaseDate AS CardDate, D.Litres AS CardLitres, D.Location AS CardLocation,
       M.LitresDiff, M.MatchPass, P.Account, P.AccountDesc
FROM dbo.vFuelYardTrans AS P
LEFT JOIN dbo.FuelYardCardMatch AS M ON M.FuelYardTransID = P.FuelYardTransID
LEFT JOIN dbo.FuelDetail AS D ON D.id = M.FuelDetailID
LEFT JOIN dbo.vFuelYardCardMonth AS CM ON CM.MonthStart = DATEADD(month, DATEDIFF(month, 0, P.TransDate), 0)
UNION ALL
SELECT CAST(DATEADD(month, DATEDIFF(month, 0, D.PurchaseDate), 0) AS date),
       LTRIM(RTRIM(D.VehicleNumber)),
       CASE WHEN D.FuelType LIKE '%DEF%' OR D.FuelType LIKE '%EXHAUST%' OR D.FuelType LIKE '%UREA%' THEN 'DEF' ELSE 'Diesel' END,
       'No pump row',
       NULL, NULL, NULL, NULL, NULL, NULL,
       D.id, D.PurchaseDate, D.Litres, D.Location, NULL, NULL, NULL, NULL
FROM dbo.FuelDetail AS D
WHERE D.Location LIKE '*YF*%'
  AND D.PurchaseDate >= (SELECT MIN(TransDate) FROM dbo.vFuelYardTrans)     -- only where the pump data covers
  AND NOT EXISTS (SELECT 1 FROM dbo.FuelYardCardMatch AS M WHERE M.FuelDetailID = D.id);
GO
