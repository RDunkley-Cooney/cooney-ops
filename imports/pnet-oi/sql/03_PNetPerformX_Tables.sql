/*
    03_PNetPerformX_Tables.sql   (2026-11-17)   Run on CnySQL1 in DBA as an admin, after 01. Safe to re-run.

    PeopleNet PerformX (oi_pnet_get_performx, compat_level=3), parsed from the packets by pnet_oi_loader.py
    (Task 30). Definitions from PeopleNet's "Get PerformX Packet" document (2026-11-17).
    A packet holds up to 5,000 rows: per truck its PerformX thresholds, then one row per report period
    (a few times a day by default; hourly where configured). Each report starts where the last one ended.

      PNetPerformX         one row per truck per report period, PeopleNet's codes as columns, as sent
      vPNetPerformX        the same in plain units: miles, gallons, hours, km, litres, driver
      PNetPerformXParams   each truck's thresholds (latest)
      PNetPerformXField    each code, its meaning and unit

    Units as sent: odometer and distances in TENTHS of a mile, fuel in THOUSANDTHS of a gallon, times in
    seconds, speeds in mph. -1 ("not received from the vehicle bus") is stored as NULL, except pfs.
    sd / ed are GMT (checked 2026-11-17): StartTime / EndTime are kept as sent (the key);
    StartTimeLocal / EndTimeLocal are Eastern (America/Toronto, DST included), filled by the loader.
    vPNetPerformX shows Eastern as StartTime / EndTime and GMT as StartTimeUTC / EndTimeUTC.
*/
USE [DBA];
GO

IF OBJECT_ID('dbo.PNetPerformX', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PNetPerformX (
        VehicleNumber   varchar(20)     NOT NULL,       -- bare unit number (2063), as PeopleNet GPS
        StartTime       datetime        NOT NULL,       -- sd (GMT)
        EndTime         datetime        NULL,           -- ed (GMT)
        StartTimeLocal  datetime        NULL,           -- Eastern
        EndTimeLocal    datetime        NULL,
        VIN             varchar(20)     NULL,
        so decimal(14,2) NULL, eo decimal(14,2) NULL, et decimal(14,2) NULL, mt decimal(14,2) NULL,
        [or] decimal(14,2) NULL, os decimal(14,2) NULL, es decimal(14,2) NULL,
        lit decimal(14,2) NULL, lic decimal(14,2) NULL, sit decimal(14,2) NULL, sic decimal(14,2) NULL,
        gof decimal(14,2) NULL, ptot decimal(14,2) NULL, ptof decimal(14,2) NULL, lif decimal(14,2) NULL, sif decimal(14,2) NULL,
        sf decimal(14,2) NULL, ef decimal(14,2) NULL, nce decimal(14,2) NULL, ct decimal(14,2) NULL, cf decimal(14,2) NULL,
        cd decimal(14,2) NULL, tgv decimal(14,2) NULL, tgt decimal(14,2) NULL, tgf decimal(14,2) NULL, tgd decimal(14,2) NULL,
        sbt decimal(14,2) NULL, ba decimal(14,2) NULL, els decimal(14,2) NULL, elm decimal(14,2) NULL,
        fl1 decimal(14,2) NULL, fl2 decimal(14,2) NULL, ht decimal(14,2) NULL, sg decimal(14,2) NULL, pfs decimal(14,2) NULL,
        efl decimal(14,2) NULL, oslt decimal(14,2) NULL, osht decimal(14,2) NULL, orlt decimal(14,2) NULL, orht decimal(14,2) NULL,
        tet decimal(14,2) NULL, did decimal(14,2) NULL, dsn decimal(14,2) NULL, ebc decimal(14,2) NULL,
        sfng decimal(14,2) NULL, efng decimal(14,2) NULL, sfd decimal(14,2) NULL, efd decimal(14,2) NULL,
        drid varchar(20) NULL, dfn nvarchar(100) NULL,
        Extra           nvarchar(1000)  NULL,           -- any code not listed above: code=value; ...
        PacketID        bigint          NULL,
        LoadedAt        datetime        NOT NULL CONSTRAINT DF_PNetPerformX_Loaded DEFAULT GETDATE(),
        CONSTRAINT PK_PNetPerformX PRIMARY KEY (VehicleNumber, StartTime)
    );
    CREATE INDEX IX_PNetPerformX_Start ON dbo.PNetPerformX (StartTime) INCLUDE (VehicleNumber, EndTime);
END
GO
-- compat_level 3 columns, for a table made before they were added
IF COL_LENGTH('dbo.PNetPerformX', 'tet') IS NULL
    ALTER TABLE dbo.PNetPerformX ADD tet decimal(14,2) NULL, did decimal(14,2) NULL, dsn decimal(14,2) NULL, ebc decimal(14,2) NULL,
        sfng decimal(14,2) NULL, efng decimal(14,2) NULL, sfd decimal(14,2) NULL, efd decimal(14,2) NULL,
        drid varchar(20) NULL, dfn nvarchar(100) NULL;
GO
-- Eastern times (added 2026-11-17); rows loaded before that are filled here. America/Toronto: EDT (-4) until
-- 2026-11-01 06:00 GMT, EST (-5) from then until 2027-03-14 07:00 GMT (the loader does this itself from now on)
IF COL_LENGTH('dbo.PNetPerformX', 'StartTimeLocal') IS NULL
    ALTER TABLE dbo.PNetPerformX ADD StartTimeLocal datetime NULL, EndTimeLocal datetime NULL;
GO
UPDATE dbo.PNetPerformX
SET StartTimeLocal = DATEADD(hour, CASE WHEN StartTime < '20261101 06:00' THEN -4 ELSE -5 END, StartTime),
    EndTimeLocal   = DATEADD(hour, CASE WHEN EndTime   < '20261101 06:00' THEN -4 ELSE -5 END, EndTime)
WHERE StartTimeLocal IS NULL AND StartTime >= '20260308 07:00' AND StartTime < '20270314 07:00';
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_PNetPerformX_Local')
    CREATE INDEX IX_PNetPerformX_Local ON dbo.PNetPerformX (StartTimeLocal) INCLUDE (VehicleNumber, EndTimeLocal);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_PNetPerformX_Driver')
    CREATE INDEX IX_PNetPerformX_Driver ON dbo.PNetPerformX (drid, StartTime);
GO

IF OBJECT_ID('dbo.PNetPerformXParams', 'U') IS NULL
    CREATE TABLE dbo.PNetPerformXParams (
        VehicleNumber   varchar(20)     NOT NULL CONSTRAINT PK_PNetPerformXParams PRIMARY KEY,
        LongIdleThresh  int             NULL,           -- long_idle_thresh (seconds: 300 = 5 min)
        RpmThresh       int             NULL,           -- rpm_thresh (as sent, e.g. 19)
        OverSpeed       int             NULL,           -- over_speed (65)
        ExcessSpeed     int             NULL,           -- excess_speed (70)
        PacketID        bigint          NULL,
        LoadedAt        datetime        NOT NULL CONSTRAINT DF_PNetPerformXParams_Loaded DEFAULT GETDATE()
    );
GO

IF OBJECT_ID('dbo.PNetPerformXField', 'U') IS NULL
    CREATE TABLE dbo.PNetPerformXField (
        Code        varchar(10)     NOT NULL CONSTRAINT PK_PNetPerformXField PRIMARY KEY,
        Description varchar(300)    NULL,
        Unit        varchar(40)     NULL,
        Confirmed   bit             NOT NULL CONSTRAINT DF_PNetPerformXField_Conf DEFAULT 1
    );
GO
IF COL_LENGTH('dbo.PNetPerformXField', 'Unit') IS NULL ALTER TABLE dbo.PNetPerformXField ADD Unit varchar(40) NULL;
GO
ALTER TABLE dbo.PNetPerformXField ALTER COLUMN Description varchar(300) NULL;
GO
DELETE FROM dbo.PNetPerformXField;
INSERT INTO dbo.PNetPerformXField (Code, Description, Unit, Confirmed) VALUES
('sd',  'Report start date (= end of the previous report)', 'date/time GMT', 1),
('ed',  'Report end date', 'date/time GMT', 1),
('so',  'Start odometer (ECM). Can go down if the ECM or OBC was swapped: treat that report as suspect', 'tenths of a mile', 1),
('eo',  'End odometer (ECM)', 'tenths of a mile', 1),
('et',  'Engine time: seconds the engine ran', 'seconds', 1),
('mt',  'Moving time', 'seconds', 1),
('or',  'Over-RPM time (engine RPM above rpm_thresh)', 'seconds', 1),
('os',  'Over-speed time (above over_speed mph)', 'seconds', 1),
('es',  'Excess-speed time (above excess_speed mph)', 'seconds', 1),
('lit', 'Long idle time (idles longer than long_idle_thresh)', 'seconds', 1),
('lic', 'Long idle count', 'count', 1),
('sit', 'Short idle time (idles up to long_idle_thresh)', 'seconds', 1),
('sic', 'Short idle count', 'count', 1),
('gof', 'Fuel consumed in the report', 'thousandths of a gallon', 1),
('vin', 'VIN', NULL, 1),
('ptot','PTO time', 'seconds', 1),
('ptof','PTO fuel', 'thousandths of a gallon', 1),
('lif', 'Long idle fuel', 'thousandths of a gallon', 1),
('sif', 'Short idle fuel', 'thousandths of a gallon', 1),
('sf',  'Engine total fuel used, at start (lifetime counter)', 'thousandths of a gallon', 1),
('ef',  'Engine total fuel used, at end (lifetime counter)', 'thousandths of a gallon', 1),
('nce', 'Cruise control events (speed > 0); NULL = not received', 'count', 1),
('ct',  'Cruise active time', 'seconds', 1),
('cf',  'Cruise fuel', 'thousandths of a gallon', 1),
('cd',  'Cruise distance', 'tenths of a mile', 1),
('tgv', 'Top gear value: highest forward gear (J1939); NULL = not available', 'gear', 1),
('tgt', 'Top gear time', 'seconds', 1),
('tgf', 'Top gear fuel', 'thousandths of a gallon', 1),
('tgd', 'Top gear distance', 'tenths of a mile', 1),
('sbt', 'Seat belt time while moving; NULL = not received', 'seconds', 1),
('ba',  'Brake applications while moving; NULL = not received', 'count', 1),
('els', 'Average engine load while idling', 'percent', 1),
('elm', 'Average engine load while moving', 'percent', 1),
('fl1', 'Fuel level tank 1', 'percent', 1),
('fl2', 'Fuel level tank 2', 'percent', 1),
('ht',  'Headlight time while moving', 'seconds', 1),
('sg',  'Speed governor setting', 'mph', 1),
('pfs', 'Particulate filter status: -1 unknown, 0 not needed, 1 requested, 2 warning, 3 stop level', 'code', 1),
('efl', 'Diesel exhaust fluid (DEF) level', 'percent', 1),
('oslt','Over-speed time with average throttle <= 20% (part of os)', 'seconds', 1),
('osht','Over-speed time with average throttle >= 20% (part of os)', 'seconds', 1),
('orlt','Over-RPM time, low throttle (part of or)', 'seconds', 1),
('orht','Over-RPM time, high throttle (part of or)', 'seconds', 1),
('tet', 'Total engine hours (lifetime)', 'twentieths of an hour (x 0.05)', 1),
('did', 'PeopleNet internal driver id', NULL, 1),
('dsn', 'Device (OBC) serial number', NULL, 1),
('drid','Driver id as set up by Cooney (the ELD / TMW style id)', NULL, 1),
('dfn', 'Driver full name', NULL, 1),
('ebc', 'Engine (Jake) brake count', 'count', 1),
('sfng','Natural gas used at start (lifetime)', 'half kilograms', 1),
('efng','Natural gas used at end (lifetime)', 'half kilograms', 1),
('sfd', 'Diesel used at start, natural gas trucks (lifetime)', 'thousandths of a gallon', 1),
('efd', 'Diesel used at end, natural gas trucks (lifetime)', 'thousandths of a gallon', 1);
GO

-- plain units (miles, gallons, hours) plus metric, and the driver
IF OBJECT_ID('dbo.vPNetPerformX', 'V') IS NOT NULL DROP VIEW dbo.vPNetPerformX;
GO
CREATE VIEW dbo.vPNetPerformX
AS
SELECT P.VehicleNumber, P.StartTimeLocal AS StartTime, P.EndTimeLocal AS EndTime,
       P.StartTime AS StartTimeUTC, P.EndTime AS EndTimeUTC, P.VIN,
       UPPER(P.drid) AS DriverID, P.dfn AS DriverName,
       CAST(P.so / 10.0 AS decimal(12,1)) AS OdometerStartMiles,
       CAST(P.eo / 10.0 AS decimal(12,1)) AS OdometerEndMiles,
       CAST(CASE WHEN P.eo >= P.so THEN (P.eo - P.so) / 10.0 END AS decimal(10,1)) AS Miles,
       CAST(CASE WHEN P.eo >= P.so THEN (P.eo - P.so) / 10.0 * 1.609344 END AS decimal(10,1)) AS Km,
       CAST(CASE WHEN P.eo < P.so THEN 1 ELSE 0 END AS bit) AS OdometerWentDown,       -- suspect report
       CAST(P.gof / 1000.0 AS decimal(12,3)) AS FuelGallons,
       CAST(P.gof / 1000.0 * 3.785411784 AS decimal(12,2)) AS FuelLitres,
       CAST(CASE WHEN P.gof > 0 AND P.eo > P.so THEN ((P.eo - P.so) / 10.0) / (P.gof / 1000.0) END AS decimal(8,2)) AS MPG,
       CAST(P.et / 3600.0 AS decimal(10,2)) AS EngineHours,
       CAST(P.mt / 3600.0 AS decimal(10,2)) AS MovingHours,
       CAST((ISNULL(P.lit, 0) + ISNULL(P.sit, 0)) / 3600.0 AS decimal(10,2)) AS IdleHours,
       CAST(P.lit / 3600.0 AS decimal(10,2)) AS LongIdleHours, P.lic AS LongIdleCount,
       CAST(P.sit / 3600.0 AS decimal(10,2)) AS ShortIdleHours, P.sic AS ShortIdleCount,
       CAST((ISNULL(P.lif, 0) + ISNULL(P.sif, 0)) / 1000.0 AS decimal(12,3)) AS IdleFuelGallons,
       CAST(P.ptot / 3600.0 AS decimal(10,2)) AS PTOHours, CAST(P.ptof / 1000.0 AS decimal(12,3)) AS PTOFuelGallons,
       P.os AS OverSpeedSec, P.oslt AS OverSpeedLowThrottleSec, P.osht AS OverSpeedHighThrottleSec,
       P.es AS ExcessSpeedSec, P.[or] AS OverRpmSec,
       P.nce AS CruiseEvents, CAST(P.ct / 3600.0 AS decimal(10,2)) AS CruiseHours,
       CAST(P.cd / 10.0 AS decimal(10,1)) AS CruiseMiles, CAST(P.cf / 1000.0 AS decimal(12,3)) AS CruiseFuelGallons,
       P.tgv AS TopGear, CAST(P.tgt / 3600.0 AS decimal(10,2)) AS TopGearHours,
       CAST(P.tgd / 10.0 AS decimal(10,1)) AS TopGearMiles, CAST(P.tgf / 1000.0 AS decimal(12,3)) AS TopGearFuelGallons,
       P.sbt AS SeatBeltSec, P.ba AS BrakeApplications, P.ebc AS JakeBrakeCount,
       P.els AS EngineLoadIdlePct, P.elm AS EngineLoadMovingPct,
       P.fl1 AS FuelLevel1Pct, P.fl2 AS FuelLevel2Pct, P.efl AS DEFLevelPct,
       P.ht AS HeadlightSec, P.sg AS SpeedGovernorMph,
       P.pfs AS ParticulateFilterStatus,
       CASE CAST(P.pfs AS int) WHEN 0 THEN 'Not needed' WHEN 1 THEN 'Requested' WHEN 2 THEN 'Warning' WHEN 3 THEN 'Stop level'
                               WHEN -1 THEN 'Unknown' END AS ParticulateFilter,
       CAST(P.tet * 0.05 AS decimal(12,2)) AS TotalEngineHours,
       P.dsn AS DeviceSerial, P.PacketID, P.LoadedAt
FROM dbo.PNetPerformX P;
GO

GRANT SELECT, INSERT, UPDATE ON dbo.PNetPerformX TO [import_svc];
GRANT SELECT, INSERT, UPDATE ON dbo.PNetPerformXParams TO [import_svc];
GRANT SELECT ON dbo.PNetPerformXField TO [import_svc];
GRANT SELECT ON dbo.vPNetPerformX TO [import_svc];
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.PNetPerformX TO [report_ro]; GRANT SELECT ON dbo.PNetPerformXParams TO [report_ro]; GRANT SELECT ON dbo.PNetPerformXField TO [report_ro]; GRANT SELECT ON dbo.vPNetPerformX TO [report_ro];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
    EXEC (N'GRANT SELECT ON dbo.PNetPerformX TO [reporting_svc]; GRANT SELECT ON dbo.PNetPerformXParams TO [reporting_svc]; GRANT SELECT ON dbo.PNetPerformXField TO [reporting_svc]; GRANT SELECT ON dbo.vPNetPerformX TO [reporting_svc];');
GO
