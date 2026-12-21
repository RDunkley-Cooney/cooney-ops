-- Run this once against your PNetGPSData table before using the import script.
-- Adds Latitude/Longitude to hold the LATITUDE/LONGITUDE values from the CSV export.

USE [YourDatabaseName]; -- <-- change this to your actual database name
GO

IF NOT EXISTS (
    SELECT 1 FROM sys.columns
    WHERE object_id = OBJECT_ID(N'[dbo].[PNetGPSData]') AND name = 'Latitude'
)
BEGIN
    ALTER TABLE [dbo].[PNetGPSData] ADD [Latitude] [decimal](9,6) NULL;
END
GO

IF NOT EXISTS (
    SELECT 1 FROM sys.columns
    WHERE object_id = OBJECT_ID(N'[dbo].[PNetGPSData]') AND name = 'Longitude'
)
BEGIN
    ALTER TABLE [dbo].[PNetGPSData] ADD [Longitude] [decimal](10,6) NULL;
END
GO
