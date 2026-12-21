-- One-time migration: dbo.PNetTruckDataOLD -> dbo.PNetTruckData
-- Run manually in SSMS. Not part of the scheduled import pipeline.
--
-- What this does:
--   - Copies every column that still exists in the new schema as-is
--   - Recomputes the new metric counterpart columns (km, L, L/100km) from
--     the old table's existing imperial values, using the same formulas
--     Import-TruckData.ps1 uses, rather than leaving them at 0
--   - Drops MilesECM and TopGearDistance entirely -- no column for them
--     in the new table
--   - Zero-fills new columns that have no legacy source data (TotalIdle*,
--     PTOPercent, OverRpm*, SeatBelt*, FuelLevel*, MovingFuelUsed*),
--     matching the "no blank numeric cells" policy the import script follows
--   - Leaves Notes NULL (text field, not zero-filled -- same rule the
--     import script follows)
--   - Preserves the original ImportDateTime rather than stamping today's date
--   - Skips rows that already exist in dbo.PNetTruckData on
--     (VehicleNumber, StartDateTime), and de-duplicates the OLD table on
--     that same key first, so this is safe to run even if some of the old
--     data was already re-imported through the CSV pipeline
--
-- SQL Server 2008 compatible: ISNUMERIC() instead of TRY_CAST/TRY_CONVERT,
-- no CONCAT, ROW_NUMBER()/CTE (both available since 2005/2008).

SET NOCOUNT ON;

-- ---------------------------------------------------------------------------
-- STEP 1 (optional but recommended) -- preview how many rows will be inserted
-- before committing to the actual migration. Safe to run any number of times.
-- ---------------------------------------------------------------------------
;WITH SourceDeduped AS (
    SELECT
        *,
        ROW_NUMBER() OVER (PARTITION BY VehicleNumber, StartDateTime ORDER BY id) AS rn
    FROM [DBA].[dbo].[PNetTruckDataOLD]
),
SourceWithExistsFlag AS (
    SELECT
        CASE WHEN t.VehicleNumber IS NOT NULL THEN 1 ELSE 0 END AS AlreadyInNewTable
    FROM SourceDeduped s
    LEFT JOIN [DBA].[dbo].[PNetTruckData] t
        ON t.VehicleNumber = s.VehicleNumber
       AND t.StartDateTime = s.StartDateTime
    WHERE s.rn = 1
)
SELECT
    (SELECT COUNT(*) FROM [DBA].[dbo].[PNetTruckDataOLD]) AS RowsInOldTable,
    (SELECT COUNT(*) FROM SourceDeduped WHERE rn = 1) AS RowsAfterDedupingOldTable,
    SUM(CASE WHEN AlreadyInNewTable = 0 THEN 1 ELSE 0 END) AS RowsThatWouldActuallyInsert
FROM SourceWithExistsFlag;
GO

-- ---------------------------------------------------------------------------
-- STEP 2 -- the actual migration. Wrapped in an explicit transaction so you
-- can review @@ROWCOUNT and choose COMMIT or ROLLBACK before it's permanent.
-- Run this whole block as one batch, check the row count in the message
-- output, then run either "COMMIT TRANSACTION;" or "ROLLBACK TRANSACTION;"
-- on its own afterward.
-- ---------------------------------------------------------------------------
BEGIN TRANSACTION;

;WITH SourceDeduped AS (
    SELECT
        *,
        ROW_NUMBER() OVER (PARTITION BY VehicleNumber, StartDateTime ORDER BY id) AS rn
    FROM [DBA].[dbo].[PNetTruckDataOLD]
)
INSERT INTO [DBA].[dbo].[PNetTruckData] (
    VehicleNumber, VehicleCompany, VehicleType,
    StartDateTime, StartDate, EndDateTime, EndDate,
    OdometerStart, OdometerStartKm, OdometerEnd, OdometerEndKm,
    MilesCalculated, KilometersCalculated,
    FuelG, FuelL,
    MovingFuelUsedGallons, MovingFuelUsedLitres,
    PTOFuelG, PTOFuelL,
    ShortIdleFuelG, ShortIdleFuelL,
    LongIdleFuelG, LongIdleFuelL,
    FuelEconomyMPG, FuelEconomyL100km,
    MovingFuelEconomyMPG, MovingFuelEconomyL100km,
    TopGearFuelEconomyMPG, TopGearFuelEconomyL100km,
    CruiseFuelEconomyMPG, CruiseFuelEconomyL100km,
    MovingTimeSeconds, MovingTimeMinutes, MovingTimePercent,
    EngineTimeSeconds, EngineTimeMinutes, EngineTimePercent,
    ShortIdleTimeSeconds, ShortIdleTimeMinutes, ShortIdlePercent,
    LongIdleTimeSeconds, LongIdleTimeMinutes, LongIdlePercent,
    TotalIdleTimeSeconds, TotalIdleTimeMinutes, TotalIdlePercent,
    PTOTimeSeconds, PTOTimeMinutes, PTOPercent,
    OverSpeedTimeSeconds, OverSpeedTimeMinutes, OverSpeedPercent,
    ExcessSpeedTimeSeconds, ExcessSpeedTimeMinutes, ExcessSpeedPercent,
    OverRpmTimeSeconds, OverRpmTimeMinutes, OverRpmPercent,
    TopGearTimeSeconds, TopGearTimeMinutes, TopGearTimePercent,
    CruiseTimePercent,
    BrakeApplications, BrakeAppliedMile, BrakeAppliedKm,
    SeatBeltPercent, SeatBeltReportedPercent,
    FuelLevel1Percent, FuelLevel2Percent, ExhaustFuelTankLevelPercent,
    Notes,
    ImportDateTime
)
SELECT
    s.VehicleNumber,
    s.VehicleCompany,
    s.VehicleType,
    s.StartDateTime,
    s.StartDate,
    s.EndDateTime,
    s.EndDate,

    -- Distance: miles direct copy, km recomputed (x 1.609344)
    s.OdometerStart,
    CASE WHEN s.OdometerStart IS NULL THEN 0 ELSE CAST(ROUND(s.OdometerStart * 1.609344, 1) AS decimal(10,1)) END,
    s.OdometerEnd,
    CASE WHEN s.OdometerEnd IS NULL THEN 0 ELSE CAST(ROUND(s.OdometerEnd * 1.609344, 1) AS decimal(10,1)) END,
    s.MilesCalculated,
    CASE WHEN s.MilesCalculated IS NULL THEN 0 ELSE CAST(ROUND(s.MilesCalculated * 1.609344, 1) AS decimal(8,1)) END,

    -- Fuel volume: gallons and litres both already exist in the old table -- direct copy
    ISNULL(s.FuelG, 0),
    ISNULL(s.FuelL, 0),

    -- MovingFuelUsed*: no legacy source column, zero-filled
    0,
    0,

    ISNULL(s.PTOFuelG, 0),
    ISNULL(s.PTOFuelL, 0),
    ISNULL(s.ShortIdleFuelG, 0),
    ISNULL(s.ShortIdleFuelL, 0),
    ISNULL(s.LongIdleFuelG, 0),
    ISNULL(s.LongIdleFuelL, 0),

    -- Fuel economy: MPG direct copy, L/100km recomputed (235.214583 / MPG)
    s.FuelEconomyMPG,
    CASE WHEN ISNULL(s.FuelEconomyMPG, 0) = 0 THEN 0
         ELSE CAST(ROUND(235.214583 / s.FuelEconomyMPG, 2) AS decimal(8,2)) END,

    s.MovingFuelEconomyMPG,
    CASE WHEN ISNUMERIC(ISNULL(s.MovingFuelEconomyMPG, '0')) = 1
              AND CAST(s.MovingFuelEconomyMPG AS decimal(18,4)) <> 0
         THEN CAST(ROUND(235.214583 / CAST(s.MovingFuelEconomyMPG AS decimal(18,4)), 2) AS decimal(8,2))
         ELSE 0 END,

    s.TopGearFuelEconomyMPG,
    CASE WHEN ISNULL(s.TopGearFuelEconomyMPG, 0) = 0 THEN 0
         ELSE CAST(ROUND(235.214583 / s.TopGearFuelEconomyMPG, 2) AS decimal(8,2)) END,

    s.CruiseFuelEconomyMPG,
    CASE WHEN ISNULL(s.CruiseFuelEconomyMPG, 0) = 0 THEN 0
         ELSE CAST(ROUND(235.214583 / s.CruiseFuelEconomyMPG, 2) AS decimal(8,2)) END,

    -- Moving / engine time -- direct copy, zero-filled if NULL
    ISNULL(s.MovingTimeSeconds, 0), ISNULL(s.MovingTimeMinutes, 0), ISNULL(s.MovingTimePercent, 0),
    ISNULL(s.EngineTimeSeconds, 0), ISNULL(s.EngineTimeMinutes, 0), ISNULL(s.EngineTimePercent, 0),

    -- Idle time -- direct copy; TotalIdle* has no legacy source, zero-filled
    ISNULL(s.ShortIdleTimeSeconds, 0), ISNULL(s.ShortIdleTimeMinutes, 0), ISNULL(s.ShortIdlePercent, 0),
    ISNULL(s.LongIdleTimeSeconds, 0), ISNULL(s.LongIdleTimeMinutes, 0), ISNULL(s.LongIdlePercent, 0),
    0, 0, 0,

    -- PTO -- time direct copy; PTOPercent has no legacy source, zero-filled
    ISNULL(s.PTOTimeSeconds, 0), ISNULL(s.PTOTimeMinutes, 0), 0,

    -- Speed -- direct copy; OverRpm* has no legacy source, zero-filled
    ISNULL(s.OverSpeedTimeSeconds, 0), ISNULL(s.OverSpeedTimeMinutes, 0), ISNULL(s.OverSpeedPercent, 0),
    ISNULL(s.ExcessSpeedTimeSeconds, 0), ISNULL(s.ExcessSpeedTimeMinutes, 0), ISNULL(s.ExcessSpeedPercent, 0),
    0, 0, 0,

    -- Top gear / cruise -- direct copy
    ISNULL(s.TopGearTimeSeconds, 0), ISNULL(s.TopGearTimeMinutes, 0), ISNULL(s.TopGearTimePercent, 0),
    ISNULL(s.CruiseTimePercent, 0),

    -- Braking: miles direct copy, per-km rate recomputed (/ 1.609344)
    ISNULL(s.BrakeApplications, 0),
    ISNULL(s.BrakeAppliedMile, 0),
    CASE WHEN ISNULL(s.BrakeAppliedMile, 0) = 0 THEN 0
         ELSE CAST(ROUND(s.BrakeAppliedMile / 1.609344, 2) AS decimal(5,2)) END,

    -- Vehicle condition / compliance -- no legacy source, zero-filled
    0, 0,
    0, 0, 0,

    -- Notes -- no legacy source; NULL, not zero-filled (text field)
    NULL,

    -- Preserve the ORIGINAL import timestamp rather than stamping today's date
    s.ImportDateTime

FROM SourceDeduped s
WHERE s.rn = 1
  AND NOT EXISTS (
      SELECT 1 FROM [DBA].[dbo].[PNetTruckData] t
      WHERE t.VehicleNumber = s.VehicleNumber
        AND t.StartDateTime = s.StartDateTime
  );

PRINT 'Rows inserted: ' + CAST(@@ROWCOUNT AS varchar(20));

-- Review the row count above, then run exactly one of the following on its
-- own (do not run both):
--   COMMIT TRANSACTION;
--   ROLLBACK TRANSACTION;
