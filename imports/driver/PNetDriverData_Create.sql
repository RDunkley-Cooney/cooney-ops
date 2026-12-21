-- ============================================================================
-- PNetDriverData_Create.sql
-- Creates dbo.PNetDriverData for the PNet "Driver Summary" scorecard export
-- (one row per driver per report date -- distance, fuel economy, and safety
-- event scores). Companion to Import-DriverData.ps1.
--
-- *** THIS REPLACES THE OLD PNetDriverData TABLE ***
-- The old table (DriverIDAlpha/StartDateTime/EndDateTime/MilesECM/idle+PTO+
-- top-gear+cruise breakdowns) was built for a different, trip-level PNet
-- export. Its columns do not match the Driver Summary scorecard CSV this
-- import handles. If the old table still has data you need, rename it out
-- of the way before running this script:
--
--   EXEC sp_rename 'dbo.PNetDriverData', 'PNetDriverData_Legacy';
--
-- See DEPLOY_NOTES.md for details and required GRANTs.
-- ============================================================================

IF OBJECT_ID('dbo.PNetDriverData', 'U') IS NOT NULL
BEGIN
    RAISERROR('dbo.PNetDriverData already exists. Rename or drop it before running this script -- see the header comment.', 16, 1);
    RETURN;
END

CREATE TABLE [dbo].[PNetDriverData](
	[id] [int] IDENTITY(1,1) NOT NULL,
	[DriverIDAlpha] [varchar](6) NULL,
	[DriverName] [varchar](100) NULL,
	[DriverCompany] [varchar](3) NULL,
	[Terminal] [varchar](20) NULL,
	[ReportDate] [date] NULL,
	[DistanceMiles] [decimal](8, 1) NULL,
	[DistanceKm] [decimal](8, 1) NULL,
	[FuelEconomyMPG] [decimal](8, 2) NULL,
	[FuelEconomyL100km] [decimal](8, 2) NULL,
	[FuelEconomyScore] [decimal](5, 2) NULL,
	[MovingFuelEconomyMPG] [decimal](8, 2) NULL,
	[MovingFuelEconomyL100km] [decimal](8, 2) NULL,
	[MovingFuelEconomyScore] [decimal](5, 2) NULL,
	[OverRpmPercent] [decimal](6, 2) NULL,
	[OverRpmScore] [decimal](5, 2) NULL,
	[LongIdlePercent] [decimal](6, 2) NULL,
	[LongIdleScore] [decimal](5, 2) NULL,
	[OverSpeedPercent] [decimal](6, 2) NULL,
	[OverSpeedScore] [decimal](5, 2) NULL,
	[ExcessSpeedPercent] [decimal](6, 2) NULL,
	[ExcessSpeedScore] [decimal](5, 2) NULL,
	[SuddenStartAlarms] [int] NULL,
	[SuddenStartAlarmsScore] [decimal](5, 2) NULL,
	[SuddenStopAlarms] [int] NULL,
	[SuddenStopAlarmsScore] [decimal](5, 2) NULL,
	[OverSpeedAlarms] [int] NULL,
	[OverSpeedAlarmsScore] [decimal](5, 2) NULL,
	[HosViolations] [int] NULL,
	[HosViolationsScore] [decimal](5, 2) NULL,
	[TotalScore] [decimal](5, 2) NULL,
	[ImportDateTime] [datetime] NULL
) ON [PRIMARY]
GO
