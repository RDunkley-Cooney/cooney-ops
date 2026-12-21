-- Fresh install of dbo.FuelTaxData -- assumes no existing table.
-- One row per unit / fuel type / month, loaded from the monthly
-- "Unit Tax Grid" workbook (e.g. TAX_CDN_8069_2026Jun.xlsx) by
-- Import-FuelTaxData.ps1. Distance and fuel only -- the report's dollar
-- columns, Tax Type and Division are not imported.
--
-- Column precision is kept in sync with $ColumnSpec in Import-FuelTaxData.ps1
-- (used there to type the DataTable, round to scale, clamp overflow, and
-- truncate over-length text). Change both together.
--
-- SQL Server 2008 compatible (date type is 2008+; no later-version features).

CREATE TABLE [dbo].[FuelTaxData](
	[id] [int] IDENTITY(1,1) NOT NULL,

	-- Identity / classification
	[VehicleNumber]                 [varchar](10) NULL,   -- "Unit #" (stored as text in the source)
	[VehicleCompany]                [varchar](3) NULL,    -- fixed "CTL" (-VehicleCompany param), same as PNetTruckData
	[FuelType]                      [varchar](20) NULL,   -- "Diesel"

	-- Period (whole calendar month)
	[PeriodStartDate]               [date] NULL,          -- first of month
	[PeriodEndDate]                 [date] NULL,          -- last of month

	-- Distance / fuel volume
	[TotalKm]                       [decimal](10, 1) NULL,
	[TotalMiles]                    [decimal](10, 1) NULL,
	[TotalLitres]                   [decimal](10, 1) NULL,
	[TotalGallons]                  [decimal](10, 1) NULL,

	-- Fuel economy (as reported, plus derived L/100km for the portal)
	[KmPerLitre]                    [decimal](8, 2) NULL,
	[FuelEconomyMPG]                [decimal](8, 2) NULL,
	[FuelEconomyImpMPG]             [decimal](8, 2) NULL,
	[FuelEconomyL100km]             [decimal](8, 2) NULL,

	-- Misc
	[SourceFileName]                [varchar](260) NULL,
	[ImportDateTime]                [datetime] NULL
) ON [PRIMARY]
GO
