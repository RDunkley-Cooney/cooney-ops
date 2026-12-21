CREATE VIEW dbo.vFuelTaxFraud           -- each fraud purchase once: its card file row, else the daily row
AS
SELECT UPPER(LTRIM(RTRIM(F.VehicleNumber))) AS VehicleNumber,
       CAST(DATEADD(month, DATEDIFF(month, 0, F.TransDate), 0) AS date) AS MonthStart,
       CAST(CASE WHEN F.ProductType = 'DEF' THEN 'DEF' ELSE 'Diesel' END AS varchar(10)) AS FuelKind,
       F.Province, COUNT(*) AS Purchases,
       CAST(SUM(F.Litres) AS decimal(12, 2)) AS FraudLitres, CAST(SUM(F.Amount) AS decimal(12, 2)) AS FraudAmount
FROM dbo.FuelTransaction AS F
WHERE F.IsFraud = 1 AND F.Direction = 'Truck'
  AND (F.Tier = 'Monthly'
       OR NOT EXISTS (SELECT 1 FROM dbo.FuelTransaction AS C WHERE C.FuelTransactionID = F.MatchedToID AND C.Tier = 'Monthly' AND C.IsFraud = 1))
GROUP BY UPPER(LTRIM(RTRIM(F.VehicleNumber))), CAST(DATEADD(month, DATEDIFF(month, 0, F.TransDate), 0) AS date),
         CASE WHEN F.ProductType = 'DEF' THEN 'DEF' ELSE 'Diesel' END, F.Province;
GO
