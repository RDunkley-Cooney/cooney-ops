-- ============================================================================
-- PNetDriverData_Index.sql
-- Run once after PNetDriverData_Create.sql.
--
-- The primary key is (DriverIDAlpha, ReportDate) -- there's no per-row
-- datetime in this report the way PNetTruckData has StartDateTime, since
-- the CSV is a one-row-per-driver snapshot for a single report date.
-- Import-DriverData.ps1 dedupes on that pair and queries by ReportDate, so
-- that's the lead index; the others support common reporting filters.
-- ============================================================================

CREATE NONCLUSTERED INDEX [IX_PNetDriverData_ReportDate_DriverID]
ON [dbo].[PNetDriverData] ([ReportDate], [DriverIDAlpha])
INCLUDE ([DriverName], [Terminal], [TotalScore])
ON [PRIMARY]
GO

CREATE NONCLUSTERED INDEX [IX_PNetDriverData_DriverID]
ON [dbo].[PNetDriverData] ([DriverIDAlpha], [ReportDate])
ON [PRIMARY]
GO

CREATE NONCLUSTERED INDEX [IX_PNetDriverData_Terminal]
ON [dbo].[PNetDriverData] ([Terminal], [ReportDate])
ON [PRIMARY]
GO
