-- Vehicle Assets: the first and last day a unit could fuel. Fill in Lists > Vehicles (In Service / Terminated columns).
-- Fuel checks (Yard Fuel Check > Exceptions) flag a fill only when it is after the Terminated date or before the In Service date. Blank = unknown, never flagged.
-- Safe to run more than once; existing records are not changed.
USE DBA;
GO
IF COL_LENGTH('dbo.VehicleAssetInfo', 'InServiceDate') IS NULL ALTER TABLE dbo.VehicleAssetInfo ADD InServiceDate date NULL;
GO
IF COL_LENGTH('dbo.VehicleAssetInfo', 'TerminationDate') IS NULL ALTER TABLE dbo.VehicleAssetInfo ADD TerminationDate date NULL;
GO
-- the units already marked Terminated that still need a date
SELECT Number, Make, Model, Year, Owned, Status FROM dbo.VehicleAssetInfo WHERE Status = 'Terminated' AND TerminationDate IS NULL ORDER BY Number;
