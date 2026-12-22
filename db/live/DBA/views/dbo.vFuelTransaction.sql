CREATE VIEW dbo.vFuelTransaction
AS
SELECT F.FuelTransactionID, F.Source, F.Tier, F.Direction, F.Counted, F.MatchStatus, F.MatchedToID, M.Source AS MatchedSource,
       F.TransDate, F.TransDateTime, CAST(DATEADD(month, DATEDIFF(month, 0, F.TransDate), 0) AS date) AS MonthStart,
       F.VehicleNumber, COALESCE(F.DriverName, F.CardDriverName) AS DriverName,
       F.CardNumber, F.Site, F.Location, F.City, F.Province, F.Supplier,
       F.ProductType, F.ProductName, F.Litres, F.UnitPrice, F.Amount,
       CAST(CASE WHEN F.Litres > 0 AND F.Amount > 0 THEN F.Amount / F.Litres END AS decimal(9, 4)) AS CostPerLitre,
       F.SubTotal, F.FET, F.PRT, F.HST, F.TaxTotal, F.Odometer, F.InvoiceNo, F.DocumentNo, F.BOL, F.Account,
       F.SourceKey, F.SourceID, F.SourceFile, F.LoadedAt, F.UpdatedAt,
       F.CarbonTax, F.UrbanTax, F.PST, F.PricedAmount, F.PricingFile,
       F.Pump, F.VehicleCard, F.DistanceSinceLast, F.PriceBeforeTax, F.DriverCard,
       CAST(CASE WHEN F.DriverName IS NOT NULL THEN 'Report' WHEN F.CardDriverName IS NOT NULL THEN 'Card' END AS varchar(6)) AS DriverFrom,
       F.PumpUnit                                   -- the unit the pump / supplier recorded, when the fill was moved to another truck (yard fob by date,
                                                    -- or the card file's truck on a matched purchase; 2026-12-12)
FROM dbo.FuelTransaction AS F
LEFT JOIN dbo.FuelTransaction AS M ON M.FuelTransactionID = F.MatchedToID
WHERE F.IsFraud = 0;                                -- fraud charges left out (2026-12-10)
GO
