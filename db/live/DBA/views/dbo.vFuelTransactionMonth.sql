CREATE VIEW dbo.vFuelTransactionMonth
AS
SELECT CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date) AS MonthStart, Direction, Site, ProductType, Source,
       COUNT(*) AS Transactions, SUM(Litres) AS Litres, SUM(Amount) AS Amount,
       CAST(CASE WHEN SUM(CASE WHEN Amount > 0 THEN Litres END) > 0
                 THEN SUM(CASE WHEN Amount > 0 THEN Amount END) / SUM(CASE WHEN Amount > 0 THEN Litres END) END AS decimal(9, 4)) AS CostPerLitre
FROM dbo.FuelTransaction
WHERE Counted = 1 AND IsFraud = 0
GROUP BY CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date), Direction, Site, ProductType, Source;
GO
