-- Run after creating dbo.FuelTaxData.
-- Speeds up the dedup lookup the import script performs (one period per
-- file) and unit-by-month reporting joins against
-- dbo.PNetTruckData.VehicleNumber.
-- Not declared UNIQUE, same reasoning as PNetTruckData: repeat rows in a bad
-- source file need to be detected and logged by the script, not rejected by
-- the engine mid-bulk-copy.

CREATE NONCLUSTERED INDEX [IX_FuelTaxData_Period_Vehicle]
ON [dbo].[FuelTaxData] ([PeriodStartDate], [VehicleNumber]);
GO
