CREATE VIEW dbo.vFuelDetailNet          -- card file lines without the fraud purchases (same columns as dbo.FuelDetail)
AS
SELECT D.*
FROM dbo.FuelDetail AS D
WHERE NOT EXISTS (SELECT 1 FROM dbo.FuelTransaction AS F WHERE F.Source = 'CardFile' AND F.SourceID = D.id AND F.IsFraud = 1);
GO
