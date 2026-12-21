CREATE VIEW dbo.vFuelCardRegisterCheck
AS
WITH P AS (         -- purchases by card, last 12 months
    SELECT F.Source AS Supplier, LTRIM(RTRIM(F.CardNumber)) AS Card,
           COUNT(*) AS Purchases, MAX(F.TransDate) AS LastUsed,
           SUM(CASE WHEN F.TransDate >= DATEADD(day, -90, CAST(GETDATE() AS date)) THEN 1 ELSE 0 END) AS Purchases90d
    FROM dbo.FuelTransaction F
    WHERE F.Source IN ('PetroPass', 'Esso', 'Stinson', 'Ultramar') AND F.Direction = 'Truck' AND F.IsFraud = 0
      AND ISNULL(F.CardNumber, '') <> '' AND F.TransDate >= DATEADD(month, -12, CAST(GETDATE() AS date))
    GROUP BY F.Source, LTRIM(RTRIM(F.CardNumber))
), PM AS (          -- each purchase card -> its register row (full number, else the last digits)
    SELECT P.*, R.FuelCardRegisterID
    FROM P
    OUTER APPLY (SELECT TOP (1) R.FuelCardRegisterID FROM dbo.FuelCardRegister R
                 WHERE R.Supplier = P.Supplier
                   AND (R.CardNumber = P.Card
                        OR (LEN(REPLACE(P.Card, '.', '')) BETWEEN 4 AND 10 AND RIGHT(R.CardNumber, LEN(REPLACE(P.Card, '.', ''))) = REPLACE(P.Card, '.', '')))
                 ORDER BY CASE WHEN R.CardNumber = P.Card THEN 0 ELSE 1 END) R
), T AS (           -- Esso: the truck the card file put each card's last 90 days of fills in
    SELECT X.Card, X.VehicleNumber, X.N
    FROM (SELECT LTRIM(RTRIM(F.CardNumber)) AS Card, F.VehicleNumber, COUNT(*) AS N,
                 ROW_NUMBER() OVER (PARTITION BY LTRIM(RTRIM(F.CardNumber)) ORDER BY COUNT(*) DESC, MAX(F.TransDate) DESC) AS rn
          FROM dbo.FuelTransaction F
          WHERE F.Source = 'Esso' AND F.IsFraud = 0 AND F.VehicleNumber IS NOT NULL
            AND F.TransDate >= DATEADD(day, -90, CAST(GETDATE() AS date))
          GROUP BY LTRIM(RTRIM(F.CardNumber)), F.VehicleNumber) X
    WHERE X.rn = 1
)
SELECT CAST('Used, not in register' AS varchar(30)) AS Issue, PM.Supplier, RIGHT(PM.Card, 6) AS CardLast6,
       CAST(NULL AS nvarchar(100)) AS HolderName, CAST(NULL AS varchar(20)) AS Status, CAST(NULL AS varchar(20)) AS RegisterTruck,
       CAST(NULL AS varchar(20)) AS UsedInTruck, PM.Purchases, PM.Purchases90d, PM.LastUsed
FROM PM WHERE PM.FuelCardRegisterID IS NULL
UNION ALL
SELECT 'Inactive card used', R.Supplier, RIGHT(R.CardNumber, 6), R.HolderName, R.Status, R.VehicleNumber, NULL,
       PM.Purchases, PM.Purchases90d, PM.LastUsed
FROM PM JOIN dbo.FuelCardRegister R ON R.FuelCardRegisterID = PM.FuelCardRegisterID
WHERE R.Status = 'Inactive' AND PM.Purchases90d > 0
UNION ALL
SELECT 'Esso truck differs', R.Supplier, RIGHT(R.CardNumber, 6), R.HolderName, R.Status, R.VehicleNumber, T.VehicleNumber,
       NULL, T.N, NULL
FROM dbo.FuelCardRegister R JOIN T ON T.Card = R.CardNumber
WHERE R.Supplier = 'Esso' AND ISNULL(R.VehicleNumber, '') <> T.VehicleNumber
UNION ALL
SELECT 'Active, not used', R.Supplier, RIGHT(R.CardNumber, 6), R.HolderName, R.Status, R.VehicleNumber, NULL, 0, 0, NULL
FROM dbo.FuelCardRegister R
WHERE R.Status = 'Active' AND R.Supplier IN ('PetroPass', 'Esso', 'Stinson', 'Ultramar')
  AND NOT EXISTS (SELECT 1 FROM PM WHERE PM.FuelCardRegisterID = R.FuelCardRegisterID);
GO
