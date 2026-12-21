-- Fix-PNetTruckDataDurations.sql
-- One-time fix for duration values loaded by the OLD Import-TruckData.ps1.
-- Run manually in SSMS on CnySQL1 / DBA. Not part of the scheduled import.
--
-- The old script parsed H:MM:SS durations with [TimeSpan]::TryParse, which
-- reads hours of 24 or more as DAYS: "24:14:24" (24h 14m 24s = 87,264 s) was
-- stored as 24 days 14 h 24 min = 2,125,440 s. Any value it stored at or above
-- 86,400 is one of these (it could never produce a correct value that large),
-- and the original is fully recoverable:
--     days -> hours, hours -> minutes, minutes -> seconds.
-- The matching *Minutes column is recomputed from the corrected seconds.
--
-- NOT recoverable: durations like "31:49:34" (hours 24+ with minutes over 23)
-- were rejected outright and stored as 0. Those rows need the source CSV
-- re-imported (delete the affected rows first, or dedup will skip them).
--
-- SQL Server 2008 compatible.

SET NOCOUNT ON;

-- ---------------------------------------------------------------------------
-- STEP 1 -- preview: rows affected per column. Safe to run any number of times.
-- ---------------------------------------------------------------------------
SELECT
    SUM(CASE WHEN TopGearTimeSeconds >= 86400 THEN 1 ELSE 0 END) AS TopGearTimeRows,
    SUM(CASE WHEN EngineTimeSeconds >= 86400 THEN 1 ELSE 0 END) AS EngineTimeRows,
    SUM(CASE WHEN MovingTimeSeconds >= 86400 THEN 1 ELSE 0 END) AS MovingTimeRows,
    SUM(CASE WHEN LongIdleTimeSeconds >= 86400 THEN 1 ELSE 0 END) AS LongIdleTimeRows,
    SUM(CASE WHEN ShortIdleTimeSeconds >= 86400 THEN 1 ELSE 0 END) AS ShortIdleTimeRows,
    SUM(CASE WHEN TotalIdleTimeSeconds >= 86400 THEN 1 ELSE 0 END) AS TotalIdleTimeRows,
    SUM(CASE WHEN PTOTimeSeconds >= 86400 THEN 1 ELSE 0 END) AS PTOTimeRows,
    SUM(CASE WHEN OverSpeedTimeSeconds >= 86400 THEN 1 ELSE 0 END) AS OverSpeedTimeRows,
    SUM(CASE WHEN ExcessSpeedTimeSeconds >= 86400 THEN 1 ELSE 0 END) AS ExcessSpeedTimeRows,
    SUM(CASE WHEN OverRpmTimeSeconds >= 86400 THEN 1 ELSE 0 END) AS OverRpmTimeRows
FROM dbo.PNetTruckData;
GO

-- ---------------------------------------------------------------------------
-- STEP 2 -- the fix, in one transaction. Run this whole block, check the
-- 'Rows updated' messages, then run COMMIT TRANSACTION; or ROLLBACK TRANSACTION;
-- on its own afterward.
-- ---------------------------------------------------------------------------
BEGIN TRANSACTION;

UPDATE dbo.PNetTruckData
SET TopGearTimeSeconds = ((TopGearTimeSeconds / 86400) * 3600 + ((TopGearTimeSeconds % 86400) / 3600) * 60 + ((TopGearTimeSeconds % 3600) / 60)),
    TopGearTimeMinutes = ROUND(((TopGearTimeSeconds / 86400) * 3600 + ((TopGearTimeSeconds % 86400) / 3600) * 60 + ((TopGearTimeSeconds % 3600) / 60)) / 60.0, 0)
WHERE TopGearTimeSeconds >= 86400;
PRINT 'TopGearTimeSeconds: rows updated ' + CAST(@@ROWCOUNT AS varchar(20));

UPDATE dbo.PNetTruckData
SET EngineTimeSeconds = ((EngineTimeSeconds / 86400) * 3600 + ((EngineTimeSeconds % 86400) / 3600) * 60 + ((EngineTimeSeconds % 3600) / 60)),
    EngineTimeMinutes = ROUND(((EngineTimeSeconds / 86400) * 3600 + ((EngineTimeSeconds % 86400) / 3600) * 60 + ((EngineTimeSeconds % 3600) / 60)) / 60.0, 0)
WHERE EngineTimeSeconds >= 86400;
PRINT 'EngineTimeSeconds: rows updated ' + CAST(@@ROWCOUNT AS varchar(20));

UPDATE dbo.PNetTruckData
SET MovingTimeSeconds = ((MovingTimeSeconds / 86400) * 3600 + ((MovingTimeSeconds % 86400) / 3600) * 60 + ((MovingTimeSeconds % 3600) / 60)),
    MovingTimeMinutes = ROUND(((MovingTimeSeconds / 86400) * 3600 + ((MovingTimeSeconds % 86400) / 3600) * 60 + ((MovingTimeSeconds % 3600) / 60)) / 60.0, 0)
WHERE MovingTimeSeconds >= 86400;
PRINT 'MovingTimeSeconds: rows updated ' + CAST(@@ROWCOUNT AS varchar(20));

UPDATE dbo.PNetTruckData
SET LongIdleTimeSeconds = ((LongIdleTimeSeconds / 86400) * 3600 + ((LongIdleTimeSeconds % 86400) / 3600) * 60 + ((LongIdleTimeSeconds % 3600) / 60)),
    LongIdleTimeMinutes = ROUND(((LongIdleTimeSeconds / 86400) * 3600 + ((LongIdleTimeSeconds % 86400) / 3600) * 60 + ((LongIdleTimeSeconds % 3600) / 60)) / 60.0, 0)
WHERE LongIdleTimeSeconds >= 86400;
PRINT 'LongIdleTimeSeconds: rows updated ' + CAST(@@ROWCOUNT AS varchar(20));

UPDATE dbo.PNetTruckData
SET ShortIdleTimeSeconds = ((ShortIdleTimeSeconds / 86400) * 3600 + ((ShortIdleTimeSeconds % 86400) / 3600) * 60 + ((ShortIdleTimeSeconds % 3600) / 60)),
    ShortIdleTimeMinutes = ROUND(((ShortIdleTimeSeconds / 86400) * 3600 + ((ShortIdleTimeSeconds % 86400) / 3600) * 60 + ((ShortIdleTimeSeconds % 3600) / 60)) / 60.0, 0)
WHERE ShortIdleTimeSeconds >= 86400;
PRINT 'ShortIdleTimeSeconds: rows updated ' + CAST(@@ROWCOUNT AS varchar(20));

UPDATE dbo.PNetTruckData
SET TotalIdleTimeSeconds = ((TotalIdleTimeSeconds / 86400) * 3600 + ((TotalIdleTimeSeconds % 86400) / 3600) * 60 + ((TotalIdleTimeSeconds % 3600) / 60)),
    TotalIdleTimeMinutes = ROUND(((TotalIdleTimeSeconds / 86400) * 3600 + ((TotalIdleTimeSeconds % 86400) / 3600) * 60 + ((TotalIdleTimeSeconds % 3600) / 60)) / 60.0, 0)
WHERE TotalIdleTimeSeconds >= 86400;
PRINT 'TotalIdleTimeSeconds: rows updated ' + CAST(@@ROWCOUNT AS varchar(20));

UPDATE dbo.PNetTruckData
SET PTOTimeSeconds = ((PTOTimeSeconds / 86400) * 3600 + ((PTOTimeSeconds % 86400) / 3600) * 60 + ((PTOTimeSeconds % 3600) / 60)),
    PTOTimeMinutes = ROUND(((PTOTimeSeconds / 86400) * 3600 + ((PTOTimeSeconds % 86400) / 3600) * 60 + ((PTOTimeSeconds % 3600) / 60)) / 60.0, 0)
WHERE PTOTimeSeconds >= 86400;
PRINT 'PTOTimeSeconds: rows updated ' + CAST(@@ROWCOUNT AS varchar(20));

UPDATE dbo.PNetTruckData
SET OverSpeedTimeSeconds = ((OverSpeedTimeSeconds / 86400) * 3600 + ((OverSpeedTimeSeconds % 86400) / 3600) * 60 + ((OverSpeedTimeSeconds % 3600) / 60)),
    OverSpeedTimeMinutes = ROUND(((OverSpeedTimeSeconds / 86400) * 3600 + ((OverSpeedTimeSeconds % 86400) / 3600) * 60 + ((OverSpeedTimeSeconds % 3600) / 60)) / 60.0, 0)
WHERE OverSpeedTimeSeconds >= 86400;
PRINT 'OverSpeedTimeSeconds: rows updated ' + CAST(@@ROWCOUNT AS varchar(20));

UPDATE dbo.PNetTruckData
SET ExcessSpeedTimeSeconds = ((ExcessSpeedTimeSeconds / 86400) * 3600 + ((ExcessSpeedTimeSeconds % 86400) / 3600) * 60 + ((ExcessSpeedTimeSeconds % 3600) / 60)),
    ExcessSpeedTimeMinutes = ROUND(((ExcessSpeedTimeSeconds / 86400) * 3600 + ((ExcessSpeedTimeSeconds % 86400) / 3600) * 60 + ((ExcessSpeedTimeSeconds % 3600) / 60)) / 60.0, 0)
WHERE ExcessSpeedTimeSeconds >= 86400;
PRINT 'ExcessSpeedTimeSeconds: rows updated ' + CAST(@@ROWCOUNT AS varchar(20));

UPDATE dbo.PNetTruckData
SET OverRpmTimeSeconds = ((OverRpmTimeSeconds / 86400) * 3600 + ((OverRpmTimeSeconds % 86400) / 3600) * 60 + ((OverRpmTimeSeconds % 3600) / 60)),
    OverRpmTimeMinutes = ROUND(((OverRpmTimeSeconds / 86400) * 3600 + ((OverRpmTimeSeconds % 86400) / 3600) * 60 + ((OverRpmTimeSeconds % 3600) / 60)) / 60.0, 0)
WHERE OverRpmTimeSeconds >= 86400;
PRINT 'OverRpmTimeSeconds: rows updated ' + CAST(@@ROWCOUNT AS varchar(20));

-- Review the counts above, then run exactly one of these on its own:
--   COMMIT TRANSACTION;
--   ROLLBACK TRANSACTION;
