/*
    05_PNetAlarm_Table.sql   (2026-11-17)   Run on CnySQL1 in DBA as an admin, after 01. Safe to re-run.

    PeopleNet alarms (Open Interface "Alarms" web service, GetNewAlarms), parsed from the packets by
    pnet_oi_loader.py (Task 30). Only alarms switched on in PFM > Settings are sent, and only from the day
    the loader first calls (PeopleNet starts collecting for the subscription then; nothing older).

      PNetAlarmType   PeopleNet's alarm ids and what triggers them
      PNetAlarm       one row per alarm
      vPNetAlarm      the same with the type name

    AlarmTimeUTC is as sent (GMT); AlarmTimeLocal is Eastern (America/Toronto).
    Threshold / ThresholdUnit / DelaySec / ResetMiles: the alarm's setting (SettingType 'cutoff' = what the
    truck had when it fired; 'current' = PFM's setting when the packet was built, which can differ for a
    short time after a change). Settings holds them all as text.
    Fuel tank alarms (16, 17): FuelPctAtOff / FuelPctAtOn = tank level at ignition off and back on;
    FuelDropTriggerPct = the drop that sets it off (possible theft).
    DriverID, GPSQuality (0 none - 3 excellent), OdometerMiles: only on alarm ids 16 and up.
    Latitude / Longitude: from the alarm itself if it's set 'urgent' in PFM, otherwise the next GPS point.
*/
USE [DBA];
GO

IF OBJECT_ID('dbo.PNetAlarmType', 'U') IS NULL
    CREATE TABLE dbo.PNetAlarmType (
        AlarmTypeID     int             NOT NULL CONSTRAINT PK_PNetAlarmType PRIMARY KEY,
        AlarmType       varchar(50)     NOT NULL,
        TriggeredWhen   varchar(300)    NULL
    );
GO
DELETE FROM dbo.PNetAlarmType;
INSERT INTO dbo.PNetAlarmType (AlarmTypeID, AlarmType, TriggeredWhen) VALUES
(1,  'Battery low',        'Voltage drops below 11.0 V'),
(2,  'Ignition off',       'Ignition turned off'),
(3,  'Movement',           'Vehicle moved 500 ft, 1, 5 or 25 miles (as set)'),
(4,  '911',                '911 dialled on a voice handset'),
(9,  'Ignition on',        'Ignition turned on'),
(12, 'Sudden start',       'Accelerated faster than the set mph per second'),
(13, 'Sudden stop',        'Slowed faster than the set mph per second'),
(14, 'Odometer',           'Reached the set odometer reading (can reset and repeat every so many miles)'),
(15, 'Speed',              'Over the set speed for longer than the set delay'),
(16, 'Fuel Tank 1 Level',  'Tank 1 dropped more than the set percent while the ignition was off'),
(17, 'Fuel Tank 2 Level',  'Tank 2 dropped more than the set percent while the ignition was off'),
(18, 'Diesel Particulate Filter Status', 'Filter reached the set status (0 not needed, 1 requested, 2 warning, 3 stop level)'),
(19, 'Diesel Fluid Tank Level', 'DEF tank below the set percent'),
(20, 'Undock Alarm',       'Over the set speed (GPS) with the tablet not docked');
GO

IF OBJECT_ID('dbo.PNetAlarm', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PNetAlarm (
        AlarmID             bigint IDENTITY(1,1) NOT NULL CONSTRAINT PK_PNetAlarm PRIMARY KEY,
        AlarmTypeID         int             NOT NULL,
        AlarmType           varchar(50)     NULL,       -- PeopleNet's description, as sent
        VehicleNumber       varchar(50)     NULL,
        AlarmTimeUTC        datetime        NOT NULL,
        AlarmTimeLocal      datetime        NULL,
        Location            nvarchar(255)   NULL,
        Latitude            decimal(10, 7)  NULL,
        Longitude           decimal(11, 7)  NULL,
        DriverID            varchar(30)     NULL,
        GPSQuality          tinyint         NULL,
        OdometerMiles       decimal(12, 1)  NULL,
        SettingType         varchar(10)     NULL,       -- cutoff / current
        Threshold           decimal(12, 2)  NULL,
        ThresholdUnit       varchar(20)     NULL,       -- ft. / mi. / mph / percent / dpf_status
        DelaySec            decimal(12, 2)  NULL,
        ResetMiles          decimal(12, 2)  NULL,
        FuelPctAtOff        decimal(5, 1)   NULL,
        FuelPctAtOn         decimal(5, 1)   NULL,
        FuelDropTriggerPct  decimal(5, 1)   NULL,
        Settings            nvarchar(500)   NULL,
        PacketID            bigint          NULL,
        LoadedAt            datetime        NOT NULL CONSTRAINT DF_PNetAlarm_Loaded DEFAULT GETDATE()
    );
    CREATE INDEX IX_PNetAlarm_Vehicle ON dbo.PNetAlarm (VehicleNumber, AlarmTimeUTC);
    CREATE INDEX IX_PNetAlarm_Type ON dbo.PNetAlarm (AlarmTypeID, AlarmTimeLocal);
END
GO

IF OBJECT_ID('dbo.vPNetAlarm', 'V') IS NOT NULL DROP VIEW dbo.vPNetAlarm;
GO
CREATE VIEW dbo.vPNetAlarm
AS
SELECT A.AlarmID, A.AlarmTypeID, COALESCE(T.AlarmType, A.AlarmType) AS AlarmType, A.VehicleNumber,
       A.AlarmTimeLocal, A.AlarmTimeUTC, A.Location, A.Latitude, A.Longitude,
       UPPER(A.DriverID) AS DriverID, A.GPSQuality, A.OdometerMiles,
       A.SettingType, A.Threshold, A.ThresholdUnit, A.DelaySec, A.ResetMiles,
       A.FuelPctAtOff, A.FuelPctAtOn, A.FuelDropTriggerPct,
       CAST(CASE WHEN A.FuelPctAtOff IS NOT NULL AND A.FuelPctAtOn IS NOT NULL THEN A.FuelPctAtOff - A.FuelPctAtOn END
            AS decimal(5,1)) AS FuelDropPct,
       A.Settings, A.PacketID, A.LoadedAt
FROM dbo.PNetAlarm A
LEFT JOIN dbo.PNetAlarmType T ON T.AlarmTypeID = A.AlarmTypeID;
GO

GRANT SELECT, INSERT ON dbo.PNetAlarm TO [import_svc];
GRANT SELECT ON dbo.PNetAlarmType TO [import_svc];
GRANT SELECT ON dbo.vPNetAlarm TO [import_svc];
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.PNetAlarm TO [report_ro]; GRANT SELECT ON dbo.PNetAlarmType TO [report_ro]; GRANT SELECT ON dbo.vPNetAlarm TO [report_ro];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
    EXEC (N'GRANT SELECT ON dbo.PNetAlarm TO [reporting_svc]; GRANT SELECT ON dbo.PNetAlarmType TO [reporting_svc]; GRANT SELECT ON dbo.vPNetAlarm TO [reporting_svc];');
GO
