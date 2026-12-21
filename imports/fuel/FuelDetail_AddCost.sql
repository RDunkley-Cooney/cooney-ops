-- Adds TotalCost and CostPerLitre to an EXISTING dbo.FuelDetail.
-- Only needed if FuelDetail was already created from an earlier package;
-- a fresh install gets both columns from FuelDetail_Create.sql.
-- Safe to re-run (each step checks first). SQL Server 2008 compatible.
--
-- Rows already in the table stay NULL for both columns -- the import skips
-- purchases it has already loaded. To fill them, delete those months'
-- rows and re-drop the Fuel_Details files (see DEPLOY_NOTES.md).

USE [DBA];
GO

IF COL_LENGTH('dbo.FuelDetail', 'TotalCost') IS NULL
    ALTER TABLE dbo.FuelDetail ADD [TotalCost] [decimal](12, 2) NULL;
GO

IF COL_LENGTH('dbo.FuelDetail', 'CostPerLitre') IS NULL
    ALTER TABLE dbo.FuelDetail ADD [CostPerLitre] [decimal](7, 4) NULL;
GO
