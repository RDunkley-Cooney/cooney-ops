CREATE VIEW dbo.vFuelPurchaseAll
AS
WITH CardMonth AS (         -- months whose card file has loaded
    SELECT DISTINCT DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS MonthStart
    FROM dbo.FuelTransaction WHERE Source = 'CardFile'
)
SELECT F.FuelTransactionID,
       CASE WHEN F.Source = 'CardFile' THEN F.SourceID END  AS FuelDetailID,    -- dbo.FuelDetail.id; NULL for daily rows
       UPPER(LTRIM(RTRIM(F.VehicleNumber)))                 AS UnitNumber,
       F.TransDate                                          AS PurchaseDate,
       F.TransDateTime                                      AS PurchaseTime,
       F.Litres,
       F.Location,
       COALESCE(F.InvoiceNo, F.DocumentNo)                  AS Invoice,
       F.Source,                                            -- CardFile / PetroPass / YardPump / Stinson / Esso / Ultramar
       F.ProductType,                                       -- Diesel / DEF / Other
       F.Supplier, F.Amount, F.CardNumber, F.Site,
       CAST(CASE WHEN F.Source = 'CardFile' THEN 1 ELSE 0 END AS bit) AS OnCardFile,
       F.MatchedToID, F.MatchStatus
FROM dbo.FuelTransaction AS F
LEFT JOIN CardMonth AS CM ON CM.MonthStart = DATEADD(month, DATEDIFF(month, 0, F.TransDate), 0)
LEFT JOIN dbo.FuelTransaction AS M ON M.FuelTransactionID = F.MatchedToID
WHERE F.Direction = 'Truck' AND F.IsFraud = 0                                 -- fraud charges left out (2026-12-10, script 17)
  AND (   (F.Source = 'CardFile')                                                   -- card file loaded: always
       OR (F.Source IN ('PetroPass', 'YardPump', 'Stinson', 'Esso', 'Ultramar')       -- Ultramar invoices (2026-12-12)
           AND (CM.MonthStart IS NULL                                               -- month not on a card file yet
                OR M.FuelTransactionID IS NULL OR M.Source <> 'CardFile')));        -- missing from the card file
GO
