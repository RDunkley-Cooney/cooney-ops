-- Fresh install of dbo.PNetTruckData -- assumes no existing table.
-- Consolidates what was previously built up through ALTER TABLE steps
-- (base table + added columns + metric counterparts) into a single DDL.
-- Columns are grouped by topic (identity, distance, fuel, time buckets,
-- vehicle condition, misc) rather than matching the original column order.

CREATE TABLE [dbo].[PNetTruckData](
	[id] [int] IDENTITY(1,1) NOT NULL,

	-- Identity / classification
	[VehicleNumber]                [varchar](6) NULL,
	[VehicleCompany]                [varchar](3) NULL,
	[VehicleType]                   [varchar](10) NULL,

	-- Period
	[StartDateTime]                 [datetime] NULL,
	[StartDate]                     [date] NULL,
	[EndDateTime]                   [datetime] NULL,
	[EndDate]                       [date] NULL,

	-- Distance (miles from source, km derived)
	[OdometerStart]                 [decimal](10, 1) NULL,
	[OdometerStartKm]               [decimal](10, 1) NULL,
	[OdometerEnd]                   [decimal](10, 1) NULL,
	[OdometerEndKm]                 [decimal](10, 1) NULL,
	[MilesCalculated]               [decimal](8, 1) NULL,
	[KilometersCalculated]          [decimal](8, 1) NULL,

	-- Fuel used (gallons from source, litres derived)
	[FuelG]                         [decimal](8, 3) NULL,
	[FuelL]                         [decimal](8, 3) NULL,
	[MovingFuelUsedGallons]         [decimal](8, 3) NULL,
	[MovingFuelUsedLitres]          [decimal](8, 3) NULL,
	[PTOFuelG]                      [decimal](8, 3) NULL,
	[PTOFuelL]                      [decimal](8, 3) NULL,
	[ShortIdleFuelG]                [decimal](8, 3) NULL,
	[ShortIdleFuelL]                [decimal](8, 3) NULL,
	[LongIdleFuelG]                 [decimal](8, 3) NULL,
	[LongIdleFuelL]                 [decimal](8, 3) NULL,

	-- Fuel economy (MPG from source, L/100km derived)
	[FuelEconomyMPG]                [decimal](8, 2) NULL,
	[FuelEconomyL100km]             [decimal](8, 2) NULL,
	[MovingFuelEconomyMPG]          [varchar](100) NULL,
	[MovingFuelEconomyL100km]       [decimal](8, 2) NULL,
	[TopGearFuelEconomyMPG]         [decimal](8, 2) NULL,
	[TopGearFuelEconomyL100km]      [decimal](8, 2) NULL,
	[CruiseFuelEconomyMPG]          [decimal](8, 2) NULL,
	[CruiseFuelEconomyL100km]       [decimal](8, 2) NULL,

	-- Moving / engine time
	[MovingTimeSeconds]             [int] NULL,
	[MovingTimeMinutes]             [decimal](5, 0) NULL,
	[MovingTimePercent]             [decimal](6, 2) NULL,
	[EngineTimeSeconds]             [int] NULL,
	[EngineTimeMinutes]             [decimal](5, 0) NULL,
	[EngineTimePercent]             [decimal](6, 2) NULL,

	-- Idle time
	[ShortIdleTimeSeconds]          [int] NULL,
	[ShortIdleTimeMinutes]          [decimal](5, 0) NULL,
	[ShortIdlePercent]              [decimal](6, 2) NULL,
	[LongIdleTimeSeconds]           [int] NULL,
	[LongIdleTimeMinutes]           [decimal](5, 0) NULL,
	[LongIdlePercent]               [decimal](6, 2) NULL,
	[TotalIdleTimeSeconds]          [int] NULL,
	[TotalIdleTimeMinutes]          [decimal](5, 0) NULL,
	[TotalIdlePercent]              [decimal](6, 2) NULL,

	-- PTO
	[PTOTimeSeconds]                [int] NULL,
	[PTOTimeMinutes]                [decimal](5, 0) NULL,
	[PTOPercent]                    [decimal](6, 2) NULL,

	-- Speed
	[OverSpeedTimeSeconds]          [int] NULL,
	[OverSpeedTimeMinutes]          [decimal](5, 0) NULL,
	[OverSpeedPercent]              [decimal](6, 2) NULL,
	[ExcessSpeedTimeSeconds]        [int] NULL,
	[ExcessSpeedTimeMinutes]        [decimal](5, 0) NULL,
	[ExcessSpeedPercent]            [decimal](6, 2) NULL,
	[OverRpmTimeSeconds]            [int] NULL,
	[OverRpmTimeMinutes]            [decimal](5, 0) NULL,
	[OverRpmPercent]                [decimal](6, 2) NULL,

	-- Top gear / cruise
	[TopGearTimeSeconds]            [int] NULL,
	[TopGearTimeMinutes]            [decimal](5, 0) NULL,
	[TopGearTimePercent]            [decimal](6, 2) NULL,
	[CruiseTimePercent]             [decimal](6, 2) NULL,

	-- Braking
	[BrakeApplications]             [int] NULL,
	[BrakeAppliedMile]              [decimal](5, 2) NULL,
	[BrakeAppliedKm]                [decimal](5, 2) NULL,

	-- Vehicle condition / compliance
	[SeatBeltPercent]               [decimal](6, 2) NULL,
	[SeatBeltReportedPercent]       [decimal](6, 2) NULL,
	[FuelLevel1Percent]             [decimal](6, 2) NULL,
	[FuelLevel2Percent]             [decimal](6, 2) NULL,
	[ExhaustFuelTankLevelPercent]   [decimal](6, 2) NULL,

	-- Misc
	[Notes]                         [varchar](500) NULL,
	[ImportDateTime]                [datetime] NULL
) ON [PRIMARY]
GO
