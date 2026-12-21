/*
    08_PNetFuelFill_EventLookups.sql   (2026-11-17)   Run on CnySQL1 in DBA as an admin, after 03 and 04. Safe to re-run.

    1. Fuel fill-ups from PerformX. PeopleNet has no fill-up alarm (the fuel alarms only fire on a DROP with the
       ignition off), but every PerformX period carries the tank level at its end (fl1 / fl2, %). A rise between
       one period and the next is a fill-up.
         dbo.PNetTruckTank   tank size per truck (litres), optional: fill it in to get estimated litres
         dbo.vPNetFuelFill   one row per rise of 10 points or more, with the matching fuel card purchases
                             (dbo.FuelDetail, same unit, same day or the day before)
       Level: tank 1, or the average of tanks 1 and 2 when the truck reports both. 0 = not reported (ignored).
       Rises under 10 points are left out (the gauge moves a few points with sloshing and grades). A fill made
       with the engine running can be split across two periods: each part shows only if it is 10 or more.
       FuelDetail is imported monthly, so this month's fills show no card match until that file is in.

    2. Lookup tables for the dispatch event values (alarm types are already in dbo.PNetAlarmType, script 05):
         dbo.PNetDispatchEventType     trip-start ... departed-late
         dbo.PNetDispatchEventReason   manual ... inferred, with IsAutomatic
*/
USE [DBA];
GO

-- ---------------------------------------------------------------------------
-- 1. Tank sizes (optional)
-- ---------------------------------------------------------------------------
IF OBJECT_ID('dbo.PNetTruckTank', 'U') IS NULL
    CREATE TABLE dbo.PNetTruckTank (
        VehicleNumber   varchar(20)     NOT NULL CONSTRAINT PK_PNetTruckTank PRIMARY KEY,
        TankLitres      decimal(8, 1)   NOT NULL,       -- total usable fuel, all tanks
        Notes           varchar(200)    NULL,
        UpdatedAt       datetime        NOT NULL CONSTRAINT DF_PNetTruckTank_Updated DEFAULT GETDATE()
    );
GO
GRANT SELECT ON dbo.PNetTruckTank TO [import_svc];
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.PNetTruckTank TO [report_ro];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
    EXEC (N'GRANT SELECT ON dbo.PNetTruckTank TO [reporting_svc];');
GO

-- ---------------------------------------------------------------------------
-- 2. Fill-ups
-- ---------------------------------------------------------------------------
IF OBJECT_ID('dbo.vPNetFuelFill', 'V') IS NOT NULL DROP VIEW dbo.vPNetFuelFill;
GO
CREATE VIEW dbo.vPNetFuelFill
AS
WITH P AS (
    SELECT X.VehicleNumber, X.StartTime, X.StartTimeLocal, X.EndTimeLocal, X.eo,
           UPPER(X.drid) AS DriverID, X.dfn AS DriverName,
           CASE WHEN X.fl1 > 0 AND X.fl2 > 0 THEN (X.fl1 + X.fl2) / 2.0
                WHEN X.fl1 > 0 THEN X.fl1 END AS LevelPct,
           ROW_NUMBER() OVER (PARTITION BY X.VehicleNumber ORDER BY X.StartTime) AS rn
    FROM dbo.PNetPerformX AS X
    WHERE X.StartTimeLocal IS NOT NULL
      AND (X.fl1 > 0 OR X.fl2 > 0)                  -- periods with a level only, so a gap in reporting is bridged
), F AS (
    SELECT C.VehicleNumber,
           B.EndTimeLocal AS LevelBeforeAt, C.EndTimeLocal AS LevelAfterAt,
           CAST(B.LevelPct AS decimal(5,1)) AS LevelBeforePct, CAST(C.LevelPct AS decimal(5,1)) AS LevelAfterPct,
           CAST(C.LevelPct - B.LevelPct AS decimal(5,1)) AS RisePct,
           CAST(C.eo / 10.0 AS decimal(12,1)) AS OdometerMiles,
           COALESCE(C.DriverID, B.DriverID) AS DriverID, COALESCE(C.DriverName, B.DriverName) AS DriverName
    FROM P AS C
    JOIN P AS B ON B.VehicleNumber = C.VehicleNumber AND B.rn = C.rn - 1
    WHERE C.LevelPct - B.LevelPct >= 10
)
SELECT F.VehicleNumber, F.LevelBeforeAt, F.LevelAfterAt,
       CAST(F.LevelAfterAt AS date) AS FillDate,
       F.LevelBeforePct, F.LevelAfterPct, F.RisePct,
       T.TankLitres,
       CAST(F.RisePct / 100.0 * T.TankLitres AS decimal(8,1)) AS EstLitres,
       F.OdometerMiles, F.DriverID, F.DriverName,
       C.CardPurchases, C.CardLitres, C.CardCost, C.CardLocation, C.CardDate,
       CASE WHEN C.CardPurchases IS NULL THEN 0 ELSE 1 END AS CardMatched,
       CASE WHEN F.LevelBeforePct <= 25 THEN 1 ELSE 0 END AS WasLow
FROM F
LEFT JOIN dbo.PNetTruckTank AS T ON T.VehicleNumber = F.VehicleNumber
OUTER APPLY (
    SELECT COUNT(*) AS CardPurchases, SUM(D.Litres) AS CardLitres, SUM(D.TotalCost) AS CardCost,
           MAX(D.Location) AS CardLocation, MAX(D.PurchaseDate) AS CardDate
    FROM dbo.FuelDetail AS D
    WHERE LTRIM(RTRIM(D.VehicleNumber)) = F.VehicleNumber
      AND D.PurchaseDate BETWEEN DATEADD(day, -1, CAST(F.LevelAfterAt AS date)) AND CAST(F.LevelAfterAt AS date)
    HAVING COUNT(*) > 0
) AS C;
GO
GRANT SELECT ON dbo.vPNetFuelFill TO [import_svc];
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.vPNetFuelFill TO [report_ro];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
    EXEC (N'GRANT SELECT ON dbo.vPNetFuelFill TO [reporting_svc];');
GO

-- ---------------------------------------------------------------------------
-- 3. Dispatch event lookups
-- ---------------------------------------------------------------------------
IF OBJECT_ID('dbo.PNetDispatchEventType', 'U') IS NULL
    CREATE TABLE dbo.PNetDispatchEventType (
        EventType       varchar(30)     NOT NULL CONSTRAINT PK_PNetDispatchEventType PRIMARY KEY,
        EventName       varchar(50)     NOT NULL,
        StopAction      varchar(12)     NULL,           -- Approaching / Arrived / Departed; NULL for trip start / end
        IsLate          bit             NOT NULL,
        SortOrder       tinyint         NOT NULL,
        Description     varchar(200)    NULL
    );
GO
DELETE FROM dbo.PNetDispatchEventType;
INSERT INTO dbo.PNetDispatchEventType (EventType, EventName, StopAction, IsLate, SortOrder, Description) VALUES
('trip-start',           'Trip start',          NULL,          0, 1, 'The trip (TMW leg) was started on the truck'),
('approaching-occurred', 'Approaching',         'Approaching', 0, 2, 'Truck approaching the stop'),
('approaching-late',     'Approaching (late)',  'Approaching', 1, 3, 'The approach had not happened by its expected time'),
('arrived-occurred',     'Arrived',             'Arrived',     0, 4, 'Truck arrived at the stop'),
('arrived-late',         'Arrived (late)',      'Arrived',     1, 5, 'The arrival had not happened by its expected time'),
('departed-occurred',    'Departed',            'Departed',    0, 6, 'Truck left the stop'),
('departed-late',        'Departed (late)',     'Departed',    1, 7, 'The departure had not happened by its expected time'),
('trip-end',             'Trip end',            NULL,          0, 8, 'The trip was ended on the truck');
GO
IF OBJECT_ID('dbo.PNetDispatchEventReason', 'U') IS NULL
    CREATE TABLE dbo.PNetDispatchEventReason (
        EventReason     varchar(30)     NOT NULL CONSTRAINT PK_PNetDispatchEventReason PRIMARY KEY,
        ReasonName      varchar(50)     NOT NULL,
        IsAutomatic     bit             NOT NULL,       -- 1 = recorded without the driver pressing anything
        Description     varchar(200)    NULL
    );
GO
DELETE FROM dbo.PNetDispatchEventReason;
INSERT INTO dbo.PNetDispatchEventReason (EventReason, ReasonName, IsAutomatic, Description) VALUES
('manual',                 'Driver',                    0, 'The driver pressed it on the tablet'),
('required-guf-confirmed', 'Driver confirmed prompt',   0, 'PeopleNet prompted (geofence) and the driver confirmed'),
('neg-guf-confirmed',      'Driver confirmed (opt-out)',0, 'PeopleNet prompted with an opt-out message and the driver confirmed'),
('neg-guf-timeout',        'Prompt timed out',          1, 'PeopleNet prompted with an opt-out message; no answer, so it was recorded'),
('no-guf',                 'Automatic',                 1, 'Recorded automatically (geofence), no prompt'),
('timed',                  'Timed',                     1, 'Recorded at a preset time (used for the -late events)'),
('inferred',               'Inferred',                  1, 'Implied by a later event (e.g. departed when the next stop is reached)');
GO
GRANT SELECT ON dbo.PNetDispatchEventType TO [import_svc];
GRANT SELECT ON dbo.PNetDispatchEventReason TO [import_svc];
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.PNetDispatchEventType TO [report_ro]; GRANT SELECT ON dbo.PNetDispatchEventReason TO [report_ro];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
    EXEC (N'GRANT SELECT ON dbo.PNetDispatchEventType TO [reporting_svc]; GRANT SELECT ON dbo.PNetDispatchEventReason TO [reporting_svc];');
GO

-- ---------------------------------------------------------------------------
-- 4. A look
-- ---------------------------------------------------------------------------
-- fill-ups found, latest first
SELECT TOP 50 * FROM dbo.vPNetFuelFill ORDER BY LevelAfterAt DESC;

-- per truck: how many fill-ups, how many matched a card purchase (October: FuelDetail loaded)
SELECT VehicleNumber, COUNT(*) AS Fills, SUM(CardMatched) AS WithCard, MIN(LevelBeforePct) AS LowestBeforePct
FROM dbo.vPNetFuelFill
GROUP BY VehicleNumber
ORDER BY Fills DESC;

-- card purchases with no fill-up seen that day or the next (only where PerformX has fuel levels for the truck)
SELECT D.VehicleNumber, D.PurchaseDate, D.Litres, D.TotalCost, D.Location
FROM dbo.FuelDetail AS D
WHERE D.PurchaseDate >= (SELECT CAST(MIN(StartTimeLocal) AS date) FROM dbo.PNetPerformX)
  AND EXISTS (SELECT 1 FROM dbo.PNetPerformX AS X WHERE X.VehicleNumber = LTRIM(RTRIM(D.VehicleNumber)) AND X.fl1 > 0)
  AND NOT EXISTS (SELECT 1 FROM dbo.vPNetFuelFill AS F
                  WHERE F.VehicleNumber = LTRIM(RTRIM(D.VehicleNumber))
                    AND CAST(F.LevelAfterAt AS date) BETWEEN D.PurchaseDate AND DATEADD(day, 1, D.PurchaseDate))
ORDER BY D.PurchaseDate DESC, D.VehicleNumber;
GO
