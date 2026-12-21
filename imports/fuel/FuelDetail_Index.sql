-- Run after creating dbo.FuelDetail.
-- Speeds up the dedup lookup (the import reads existing rows for the file's
-- purchase-date range) and unit / date reporting joins to dbo.FuelTaxData /
-- dbo.PNetTruckData.
-- Not declared UNIQUE -- same reasoning as the other import tables.

CREATE NONCLUSTERED INDEX [IX_FuelDetail_PurchaseDate_Vehicle]
ON [dbo].[FuelDetail] ([PurchaseDate], [VehicleNumber]);
GO
