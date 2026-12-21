-- Data-load rights for import_svc. Logging no longer uses dbo.ImportLog /
-- dbo.ImportLogDuplicates -- it goes through the Task procedures as
-- TaskUser, which already has EXECUTE on them (nothing to grant here).
-- SqlBulkCopy needs full-table SELECT on the destination (not just INSERT).
-- report_ro gets SELECT for the portal's future Fuel reports.

USE [DBA];
GO

GRANT SELECT, INSERT ON [dbo].[FuelTaxData] TO [import_svc];
GO

GRANT SELECT, INSERT ON [dbo].[FuelDetail] TO [import_svc];
GO

-- FCA import: maintains the Location = 'FCA' rows in dbo.FuelPrice --
-- reads them, inserts missing months, updates Price on changed months.
-- Column-level rights can't limit it to FCA rows; the script does that
-- (every SELECT/UPDATE filters on Location = 'FCA', and inserts always set
-- Location = 'FCA'). Yard rows are never read or changed by the import.
GRANT SELECT ON [dbo].[FuelPrice] ([FuelPriceID], [StartDate], [Location], [Price]) TO [import_svc];
GO

GRANT INSERT ON [dbo].[FuelPrice] TO [import_svc];
GO

GRANT UPDATE ON [dbo].[FuelPrice] ([Price]) TO [import_svc];
GO

GRANT SELECT ON [dbo].[FuelTaxData] TO [report_ro];
GO

GRANT SELECT ON [dbo].[FuelDetail] TO [report_ro];
GO
