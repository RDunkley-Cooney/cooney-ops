CREATE VIEW dbo.vFuelCardCheck
AS
WITH S AS (                 -- suppliers with a card list, from the first list loaded
    SELECT Supplier, MIN(FirstListedAt) AS ListsFrom FROM dbo.FuelCard GROUP BY Supplier
),
P AS (
    SELECT F.FuelTransactionID, F.Source, F.Supplier, F.CardNumber, F.TransDate, F.TransDateTime, F.VehicleNumber,
           F.ProductType, F.Litres, F.Amount, F.Location, S.ListsFrom
    FROM dbo.FuelTransaction AS F
    JOIN S ON S.Supplier = F.Supplier
    WHERE F.Direction = 'Truck' AND F.CardNumber IS NOT NULL AND F.TransDate >= CAST(S.ListsFrom AS date) AND F.IsFraud = 0
)
SELECT P.FuelTransactionID, P.Source, P.Supplier, P.CardNumber, P.TransDate, P.TransDateTime, P.VehicleNumber AS PurchaseUnit,
       C.VehicleNumber AS CardUnit, C.Status AS CardStatus, C.StatusSince, C.VehicleSince, P.ProductType, P.Litres, P.Amount, P.Location,
       CAST(CASE WHEN C.CardNumber IS NULL THEN 'Card not on the card list'
                 ELSE 'Vehicle differs' END AS varchar(30)) AS Issue
FROM P
LEFT JOIN dbo.FuelCard AS C ON C.Supplier = P.Supplier AND C.CardNumber = P.CardNumber
WHERE C.CardNumber IS NULL
   OR (C.VehicleNumber IS NOT NULL AND P.VehicleNumber IS NOT NULL
       AND UPPER(LTRIM(RTRIM(P.VehicleNumber))) <> UPPER(LTRIM(RTRIM(C.VehicleNumber)))
       AND P.TransDate >= CAST(C.VehicleSince AS date));
GO
