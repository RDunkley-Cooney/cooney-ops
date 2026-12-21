-- Fresh install of dbo.FuelDetail -- assumes no existing table.
-- One row per fuel purchase, loaded from the monthly "Fuel Detail Report"
-- workbook (e.g. Fuel_Details_August2026.xlsx) by Import-FuelTaxData.ps1.
--
-- Not imported: Card #, Driver Name, Supplier, Entry Type, Tax Type.
--
-- The export has no transaction ID, so the import dedupes on
-- (VehicleNumber, PurchaseDate, Quantity, StateProvince, Location, Invoice).
--
-- Column precision is kept in sync with $DetailColumnSpec in
-- Import-FuelTaxData.ps1. Change both together.
--
-- SQL Server 2008 compatible.

CREATE TABLE [dbo].[FuelDetail](
	[id] [int] IDENTITY(1,1) NOT NULL,

	-- Identity / classification
	[VehicleNumber]                 [varchar](10) NULL,   -- "Unit" -- joins to FuelTaxData / PNetTruckData
	[VehicleCompany]                [varchar](3) NULL,    -- fixed "CTL"
	[FuelType]                      [varchar](20) NULL,   -- "Diesel"

	-- Purchase
	[PurchaseDate]                  [date] NULL,
	[Quantity]                      [decimal](10, 2) NULL, -- as reported, in Measure units
	[Measure]                       [varchar](10) NULL,    -- "Litres"
	[Litres]                        [decimal](10, 2) NULL, -- derived: Quantity converted to litres
	[TotalCost]                     [decimal](12, 2) NULL, -- "Cost" column, $ for the purchase; 0 on yard / uncosted fills
	[CostPerLitre]                  [decimal](7, 4) NULL,  -- derived: TotalCost / Litres, $ per litre; 0 when either is 0
	[Location]                      [varchar](100) NULL,   -- e.g. "*EX*Esso-Crewchief,TORONTO"
	[StateProvince]                 [varchar](3) NULL,     -- "St/Prov": ON, QC, ...
	[Invoice]                       [varchar](30) NULL,    -- often blank; shared across units on some invoices

	-- Misc
	[SourceFileName]                [varchar](260) NULL,
	[ImportDateTime]                [datetime] NULL
) ON [PRIMARY]
GO
