-- dbo.PNetGPSData -- reference definition, rebuilt 2026-10-09 from the live table's
-- INFORMATION_SCHEMA.COLUMNS output on CnySQL1 / DBA (supplied by Rob).
-- The table already exists; do NOT run this against DBA. Kept so the project has
-- the real schema, and so Import-GPSData.ps1's $GpsColumnSpec can be checked
-- against it (all 17 data columns match as of 2026-10-09).
--
-- Not visible in INFORMATION_SCHEMA and so not reproduced exactly: whether [id]
-- is IDENTITY(1,1) (assumed -- the import never supplies it), the primary key /
-- clustered index, and any defaults. For the exact DDL use SSMS:
-- right-click the table > Script Table as > CREATE To.
--
-- Latitude / Longitude were added later by 01_Add-LatLong-Columns.sql, which is
-- why they come after ImportDateTime.

CREATE TABLE [dbo].[PNetGPSData](
	[id]             [int] IDENTITY(1,1) NOT NULL,
	[VehicleNumber]  [varchar](6)    NULL,
	[DriverIDAlpha]  [varchar](6)    NULL,
	[DriverName]     [varchar](50)   NULL,
	[GPSDateTime]    [datetime]      NULL,
	[GPSDate]        [date]          NULL,
	[GPSTime]        [varchar](5)    NULL,
	[GPSSpeed]       [int]           NULL,
	[ECMSpeed]       [int]           NULL,
	[GPSOdometer]    [decimal](11,1) NULL,
	[ECMOdometer]    [decimal](11,1) NULL,
	[Heading]        [varchar](15)   NULL,
	[Ignition]       [varchar](3)    NULL,
	[GPSQuality]     [varchar](10)   NULL,
	[Location]       [varchar](150)  NULL,
	[ImportDateTime] [datetime]      NULL,
	[Latitude]       [decimal](9,6)  NULL,
	[Longitude]      [decimal](10,6) NULL
) ON [PRIMARY]
GO
