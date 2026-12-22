CREATE VIEW dbo.vFuelReconDetail
AS
SELECT CAST(DATEADD(month, DATEDIFF(month, 0, F.TransDate), 0) AS date) AS MonthStart,
       CAST(CASE WHEN F.Source = 'YardPump' OR O.Source = 'YardPump' OR (F.Tier = 'Monthly' AND F.Site IS NOT NULL) THEN 'Yard pumps'
                 WHEN F.Source = 'Stinson' OR O.Source = 'Stinson' THEN 'Stinson'
                 WHEN F.Source = 'Esso' OR O.Source = 'Esso'
                      OR (F.Tier = 'Monthly' AND F.Supplier LIKE 'ESSO%') THEN 'Esso'              -- 2026-12-06: Esso daily file
                 WHEN F.Source = 'PetroPass' OR O.Source = 'PetroPass'
                      OR (F.Tier = 'Monthly' AND (F.Supplier LIKE '%PETRO%PASS%' OR F.Supplier LIKE '%PETROPASS%')) THEN 'PetroPass'
                 ELSE ISNULL(NULLIF(F.Supplier, ''), '(no supplier)') END AS varchar(60)) AS Channel,
       CAST(CASE
            WHEN O.FuelTransactionID IS NOT NULL AND ABS(ISNULL(F.Litres, 0) - ISNULL(O.Litres, 0)) > 1 THEN 'Qty differs'
            WHEN O.FuelTransactionID IS NOT NULL AND F.Amount > 0 AND O.Amount > 0 AND ABS(F.Amount - O.Amount) > 1 THEN 'Cost differs'
            WHEN O.FuelTransactionID IS NOT NULL THEN 'Matched'
            WHEN F.Tier = 'Monthly' THEN 'Monthly only'
            WHEN CF.MonthIn = 1 THEN 'Daily only'
            ELSE 'Waiting for monthly' END AS varchar(20)) AS ReconStatus,
       F.FuelTransactionID, F.Tier, F.Source, F.Counted, F.TransDate, F.TransDateTime, F.VehicleNumber, F.DriverName, F.CardNumber,
       F.ProductType, F.Litres, F.Amount, F.Supplier, F.Location, F.City, F.Site, F.Odometer, F.InvoiceNo, F.DocumentNo,
       O.FuelTransactionID AS OtherID, O.Source AS OtherSource, O.TransDate AS OtherDate, O.Litres AS OtherLitres, O.Amount AS OtherAmount,
       CAST(CASE WHEN O.FuelTransactionID IS NOT NULL THEN F.Litres - O.Litres END AS decimal(12, 2)) AS LitresDiff,
       CAST(CASE WHEN O.FuelTransactionID IS NOT NULL AND F.Amount > 0 AND O.Amount > 0 THEN F.Amount - O.Amount END AS decimal(12, 2)) AS AmountDiff,
       F.MatchStatus
FROM dbo.FuelTransaction AS F
LEFT JOIN dbo.FuelTransaction AS O ON O.FuelTransactionID = F.MatchedToID AND O.Tier <> F.Tier AND O.Direction = 'Truck' AND O.IsFraud = 0
LEFT JOIN (SELECT DATEDIFF(month, 0, C.TransDate) AS MonthNo, 1 AS MonthIn      -- months with a card file, worked out once (2026-12-06)
           FROM dbo.FuelTransaction AS C WHERE C.Tier = 'Monthly'
           GROUP BY DATEDIFF(month, 0, C.TransDate)) AS CF ON CF.MonthNo = DATEDIFF(month, 0, F.TransDate)
WHERE F.Direction = 'Truck' AND F.IsFraud = 0;
GO
