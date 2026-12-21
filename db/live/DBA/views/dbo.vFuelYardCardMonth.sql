CREATE VIEW dbo.vFuelYardCardMonth
AS
SELECT DISTINCT DATEADD(month, DATEDIFF(month, 0, D.PurchaseDate), 0) AS MonthStart
FROM dbo.FuelDetail AS D
WHERE D.Location LIKE '*YF*%' AND D.PurchaseDate IS NOT NULL;
GO
