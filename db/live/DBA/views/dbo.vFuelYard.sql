CREATE VIEW dbo.vFuelYard
AS
-- pump rows: always, except months whose card file is in once UseCardData = 1
SELECT CAST('Pump' AS varchar(5)) AS Source,
       P.VehicleNumber, P.TransDate AS FillDate, P.TransDateTime AS FillDateTime, P.ProductType,
       P.Litres, CAST(P.Total AS decimal(12, 2)) AS TotalCost, P.Site, P.DriverName, P.Odometer,
       COALESCE(M.MatchStatus, CASE WHEN CM.MonthStart IS NULL THEN 'Card not in yet' ELSE 'No card row' END) AS MatchStatus,
       P.FuelYardTransID, M.FuelDetailID, P.Litres AS PumpLitres, D.Litres AS CardLitres, P.Account, P.AccountDesc
FROM dbo.vFuelYardTrans AS P
CROSS JOIN dbo.FuelYardSetting AS S
LEFT JOIN dbo.FuelYardCardMatch AS M ON M.FuelYardTransID = P.FuelYardTransID
LEFT JOIN dbo.FuelDetail AS D ON D.id = M.FuelDetailID
LEFT JOIN dbo.vFuelYardCardMonth AS CM ON CM.MonthStart = DATEADD(month, DATEDIFF(month, 0, P.TransDate), 0)
WHERE S.SettingID = 1 AND (S.UseCardData = 0 OR CM.MonthStart IS NULL)
UNION ALL
-- card rows: once UseCardData = 1 (pump time, driver, site and odometer added when matched)
SELECT 'Card',
       LTRIM(RTRIM(D.VehicleNumber)), D.PurchaseDate, P.TransDateTime,
       CASE WHEN D.FuelType LIKE '%DEF%' OR D.FuelType LIKE '%EXHAUST%' OR D.FuelType LIKE '%UREA%' THEN 'DEF' ELSE 'Diesel' END,
       D.Litres, D.TotalCost, P.Site, P.DriverName, P.Odometer,
       ISNULL(M.MatchStatus, 'No pump row'),
       M.FuelYardTransID, D.id, P.Litres, D.Litres, P.Account, P.AccountDesc
FROM dbo.FuelDetail AS D
CROSS JOIN dbo.FuelYardSetting AS S
LEFT JOIN dbo.FuelYardCardMatch AS M ON M.FuelDetailID = D.id
LEFT JOIN dbo.vFuelYardTrans AS P ON P.FuelYardTransID = M.FuelYardTransID
WHERE S.SettingID = 1 AND S.UseCardData = 1 AND D.Location LIKE '*YF*%';
GO
