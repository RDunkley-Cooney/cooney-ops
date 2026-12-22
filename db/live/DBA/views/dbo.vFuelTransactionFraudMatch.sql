CREATE VIEW dbo.vFuelTransactionFraudMatch
AS
SELECT X.FuelTransactionID, X.FuelTransactionID AS MarkedID, X.Source, X.TransDate, X.CardNumber, X.DocumentNo, X.Litres, X.Amount, X.LinkedToID,
       COALESCE(I.FuelTransactionID, D.FuelTransactionID) AS CurrentID,
       CAST(CASE WHEN I.FuelTransactionID IS NOT NULL THEN 'ID' WHEN D.FuelTransactionID IS NOT NULL THEN 'Details' ELSE 'Not found' END AS varchar(10)) AS MatchedBy
FROM dbo.FuelTransactionFraud AS X
-- the stored ID, when it still points at the same charge
OUTER APPLY (SELECT F.FuelTransactionID FROM dbo.FuelTransaction AS F
             WHERE F.FuelTransactionID = X.FuelTransactionID
               AND (X.Source IS NULL OR F.Source = X.Source)
               AND (X.TransDate IS NULL OR F.TransDate = CAST(X.TransDate AS date))
               AND (X.Litres IS NULL OR ABS(ISNULL(F.Litres, 0) - X.Litres) < 0.01)) AS I
-- else the same charge by its details (after a full reload the IDs change)
OUTER APPLY (SELECT TOP (1) F.FuelTransactionID FROM dbo.FuelTransaction AS F
             WHERE I.FuelTransactionID IS NULL
               AND F.Source = X.Source AND F.TransDate = CAST(X.TransDate AS date)
               AND ISNULL(F.CardNumber, '') = ISNULL(X.CardNumber, '')
               AND ISNULL(F.DocumentNo, '') = ISNULL(X.DocumentNo, '')
               AND ABS(ISNULL(F.Litres, 0) - ISNULL(X.Litres, 0)) < 0.01
               AND (X.Amount IS NULL OR ABS(ISNULL(F.Amount, 0) - X.Amount) < 0.01)
             ORDER BY F.FuelTransactionID) AS D;
GO
