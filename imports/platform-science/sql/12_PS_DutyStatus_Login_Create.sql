/*
    Platform Science Duty Status (queue int.1.<client id>) and Login
    (queue int.7.<client id>) events.   2026-11-03

    Run on CnySQL1 in DBA as an admin, after 01-11. Safe to re-run: tables are
    only created if missing (never drops data); views and grants are rebuilt.
    SQL Server 2012 (LEAD / LAG are available).

    Filled by ps_consumer.py (ps_parse.py) from dbo.PSRawMessage, like the
    inspections. Times are stored in UTC and in local time (America/Toronto).

    Tables
      dbo.PSDutyStatus      one row per duty status event:
                              RecordKind  Status        dutystatus.add / .delete (On, Off, SleeperBerth, Driving)
                                          PcYm          pcymchange.add / .delete (StartPersonalConveyance,
                                                        StartYardMove, Clear)
                                          Intermediate  intermediatelog.add (hourly position while driving)
                              Action      Add / Delete
                            ChangeID = the event's own id (statusChangeId / pcYmChangeId /
                            intermediateLogId). An edit arrives as a new Add with
                            OriginalChangeID = the edited one.
      dbo.PSDutyAnnotation  one row per annotation (driver / back-office note), from
                            annotation.add events and from annotations[] inside the
                            status events. ParentChangeID = the ChangeID it belongs to.
      dbo.PSLogin           one row per login event: LoginInitiated / Login / Logout.

    Views
      dbo.vPSDriverLog         the CURRENT driver log: active duty status changes only
                               (deleted, inactive and edited-away ones dropped), with
                               each status's end (the next change) and duration.
      dbo.vPSDriverStatusNow   one row per driver: current duty status, since when,
                               unit, nearest city.
      dbo.vPSUnitDriverNow     one row per power unit: who is logged in now (latest
                               Login not followed by a Logout), else the last driver.
*/

USE [DBA];
GO

/* ---- dbo.PSDutyStatus ------------------------------------------------------ */
IF OBJECT_ID('dbo.PSDutyStatus', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PSDutyStatus (
        PSDutyStatusID      bigint IDENTITY(1,1) NOT NULL CONSTRAINT PK_PSDutyStatus PRIMARY KEY,
        EventID             varchar(50)     NOT NULL,       -- message id
        EventType           varchar(40)     NOT NULL,       -- e.g. dutystatus.add, pcymchange.delete
        RecordKind          varchar(12)     NOT NULL,       -- Status / PcYm / Intermediate
        [Action]            varchar(6)      NOT NULL,       -- Add / Delete
        PSRawMessageID      bigint          NOT NULL,
        EventTimeUTC        datetime2(3)    NULL,
        ChangeID            varchar(50)     NULL,           -- statusChangeId / pcYmChangeId / intermediateLogId
        OriginalChangeID    varchar(50)     NULL,           -- set on an edit: the change it replaces
        DriverID            varchar(50)     NULL,
        DriverUsername      nvarchar(100)   NULL,           -- ELD username, same LLLFFF form as TMW driver IDs
        DriverFirstName     nvarchar(100)   NULL,
        DriverLastName      nvarchar(100)   NULL,
        LogDate             date            NULL,
        [Status]            varchar(20)     NULL,           -- On / Off / SleeperBerth / Driving
        PcYmType            varchar(30)     NULL,           -- StartPersonalConveyance / StartYardMove / Clear
        EffectiveAtUTC      datetime2(3)    NULL,           -- when it takes effect on the log ("start time")
        EffectiveAtLocal    datetime2(3)    NULL,
        CreatedAtUTC        datetime2(3)    NULL,
        UpdatedAtUTC        datetime2(3)    NULL,
        Latitude            decimal(9, 6)   NULL,
        Longitude           decimal(9, 6)   NULL,
        LocationType        varchar(20)     NULL,           -- Gps / Manual / LocationUnknown
        City                nvarchar(100)   NULL,           -- nearest city of 5,000+
        StateCode           varchar(10)     NULL,           -- ISO 3166-2, e.g. CA-ON
        Direction           varchar(4)      NULL,
        MilesFromCity       decimal(9, 1)   NULL,
        PowerUnit           nvarchar(50)    NULL,           -- vehicle.cmvPowerUnitNumber (bare number, e.g. 2366)
        VIN                 varchar(30)     NULL,
        OdometerMiles       decimal(12, 1)  NULL,           -- -1 / blank -> NULL
        RecordStatus        varchar(10)     NULL,           -- Active / Inactive
        AnnotationCount     int             NOT NULL CONSTRAINT DF_PSDutyStatus_Ann DEFAULT 0,
        LoadedAt            datetime2(3)    NOT NULL CONSTRAINT DF_PSDutyStatus_Loaded DEFAULT SYSDATETIME()
    );
    CREATE UNIQUE INDEX UX_PSDutyStatus_Event   ON dbo.PSDutyStatus (EventID, EventType);
    CREATE INDEX IX_PSDutyStatus_Driver         ON dbo.PSDutyStatus (DriverUsername, EffectiveAtUTC);
    CREATE INDEX IX_PSDutyStatus_Change         ON dbo.PSDutyStatus (ChangeID);
    CREATE INDEX IX_PSDutyStatus_Unit           ON dbo.PSDutyStatus (PowerUnit, EffectiveAtUTC);
END
GO

/* ---- dbo.PSDutyAnnotation -------------------------------------------------- */
IF OBJECT_ID('dbo.PSDutyAnnotation', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PSDutyAnnotation (
        AnnotationID        varchar(50)     NOT NULL CONSTRAINT PK_PSDutyAnnotation PRIMARY KEY,
        EventID             varchar(50)     NOT NULL,       -- message it came in
        PSRawMessageID      bigint          NOT NULL,
        ParentChangeID      varchar(50)     NULL,           -- the ChangeID in PSDutyStatus
        ParentEventType     varchar(20)     NULL,           -- StatusChange / PcYmChange / IntermediateLog
        DriverUsername      nvarchar(100)   NULL,
        LogDate             date            NULL,
        CreatedAtUTC        datetime2(3)    NULL,
        CreatedAtLocal      datetime2(3)    NULL,
        [Text]              nvarchar(1000)  NULL,
        OriginatorUsername  nvarchar(100)   NULL,
        OriginatorFirstName nvarchar(100)   NULL,
        OriginatorLastName  nvarchar(100)   NULL,
        OriginatorUserType  varchar(20)     NULL,           -- Driver / Backoffice
        LoadedAt            datetime2(3)    NOT NULL CONSTRAINT DF_PSDutyAnnotation_Loaded DEFAULT SYSDATETIME()
    );
    CREATE INDEX IX_PSDutyAnnotation_Parent ON dbo.PSDutyAnnotation (ParentChangeID);
END
GO

/* ---- dbo.PSLogin ----------------------------------------------------------- */
IF OBJECT_ID('dbo.PSLogin', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PSLogin (
        PSLoginID           bigint IDENTITY(1,1) NOT NULL CONSTRAINT PK_PSLogin PRIMARY KEY,
        EventID             varchar(50)     NOT NULL,
        EventType           varchar(16)     NOT NULL,       -- LoginInitiated / Login / Logout
        PSRawMessageID      bigint          NOT NULL,
        EventTimeUTC        datetime2(3)    NULL,
        DriverID            varchar(50)     NULL,
        DriverUsername      nvarchar(100)   NULL,
        DriverFirstName     nvarchar(100)   NULL,
        DriverLastName      nvarchar(100)   NULL,
        LogDate             date            NULL,
        EffectiveAtUTC      datetime2(3)    NULL,           -- Login / Logout: effectiveAt. LoginInitiated: initiatedAt
        EffectiveAtLocal    datetime2(3)    NULL,
        ProcessedAtUTC      datetime2(3)    NULL,           -- LoginInitiated only
        CreatedAtUTC        datetime2(3)    NULL,
        UpdatedAtUTC        datetime2(3)    NULL,
        Latitude            decimal(9, 6)   NULL,
        Longitude           decimal(9, 6)   NULL,
        LocationType        varchar(20)     NULL,
        City                nvarchar(100)   NULL,
        StateCode           varchar(10)     NULL,
        PowerUnit           nvarchar(50)    NULL,
        VIN                 varchar(30)     NULL,
        OdometerMiles       decimal(12, 1)  NULL,
        RecordStatus        varchar(10)     NULL,
        LoadedAt            datetime2(3)    NOT NULL CONSTRAINT DF_PSLogin_Loaded DEFAULT SYSDATETIME()
    );
    CREATE UNIQUE INDEX UX_PSLogin_Event ON dbo.PSLogin (EventID, EventType);
    CREATE INDEX IX_PSLogin_Unit         ON dbo.PSLogin (PowerUnit, EffectiveAtUTC);
    CREATE INDEX IX_PSLogin_Driver       ON dbo.PSLogin (DriverUsername, EffectiveAtUTC);
END
GO

/* ---- dbo.vPSDriverLog: the current log ------------------------------------- */
IF OBJECT_ID('dbo.vPSDriverLog', 'V') IS NOT NULL DROP VIEW dbo.vPSDriverLog;
GO
CREATE VIEW dbo.vPSDriverLog
AS
WITH Latest AS (     -- newest event per change: an Add can later be deleted or made inactive
    SELECT S.*,
           ROW_NUMBER() OVER (PARTITION BY S.RecordKind, S.ChangeID
                              ORDER BY COALESCE(S.UpdatedAtUTC, S.EventTimeUTC) DESC, S.PSDutyStatusID DESC) AS rn
    FROM dbo.PSDutyStatus AS S
    WHERE S.RecordKind IN ('Status', 'PcYm') AND S.ChangeID IS NOT NULL
),
Live AS (
    SELECT L.*
    FROM Latest AS L
    WHERE L.rn = 1
      AND L.[Action] = 'Add'
      AND ISNULL(L.RecordStatus, 'Active') = 'Active'
      -- replaced by an edit that is still live
      AND NOT EXISTS (SELECT 1 FROM Latest AS E
                      WHERE E.rn = 1 AND E.[Action] = 'Add' AND ISNULL(E.RecordStatus, 'Active') = 'Active'
                        AND E.OriginalChangeID = L.ChangeID AND E.RecordKind = L.RecordKind)
)
SELECT
    V.DriverUsername, V.DriverFirstName, V.DriverLastName, V.DriverID,
    V.RecordKind,                                   -- Status, or PcYm (personal conveyance / yard move marker)
    V.[Status],
    V.PcYmType,
    CAST(CASE WHEN V.RecordKind = 'PcYm' THEN
              CASE V.PcYmType WHEN 'StartPersonalConveyance' THEN 'Personal conveyance'
                              WHEN 'StartYardMove' THEN 'Yard move'
                              WHEN 'Clear' THEN 'PC / YM cleared' ELSE V.PcYmType END
         ELSE CASE V.[Status] WHEN 'On' THEN 'On duty' WHEN 'Off' THEN 'Off duty'
                              WHEN 'SleeperBerth' THEN 'Sleeper berth' ELSE V.[Status] END
         END AS varchar(30))                         AS StatusLabel,
    V.EffectiveAtUTC, V.EffectiveAtLocal,
    -- end = the driver's next duty status change (Status rows only)
    CASE WHEN V.RecordKind = 'Status' THEN
         LEAD(V.EffectiveAtLocal) OVER (PARTITION BY V.DriverUsername, V.RecordKind ORDER BY V.EffectiveAtUTC, V.PSDutyStatusID)
    END                                              AS EndAtLocal,
    CASE WHEN V.RecordKind = 'Status' THEN
         DATEDIFF(minute, V.EffectiveAtUTC,
                  ISNULL(LEAD(V.EffectiveAtUTC) OVER (PARTITION BY V.DriverUsername, V.RecordKind
                                                      ORDER BY V.EffectiveAtUTC, V.PSDutyStatusID),
                         SYSUTCDATETIME()))
    END                                              AS DurationMinutes,   -- to now for the current status
    V.LogDate, V.PowerUnit, V.OdometerMiles,
    V.City, V.StateCode, V.Latitude, V.Longitude, V.LocationType,
    V.AnnotationCount,
    CAST(CASE WHEN V.OriginalChangeID IS NOT NULL THEN 1 ELSE 0 END AS bit) AS IsEdit,
    V.ChangeID, V.PSDutyStatusID
FROM Live AS V;
GO

/* ---- dbo.vPSDriverStatusNow ------------------------------------------------ */
IF OBJECT_ID('dbo.vPSDriverStatusNow', 'V') IS NOT NULL DROP VIEW dbo.vPSDriverStatusNow;
GO
CREATE VIEW dbo.vPSDriverStatusNow
AS
SELECT DriverUsername, DriverFirstName, DriverLastName, [Status], StatusLabel,
       EffectiveAtLocal AS SinceLocal, DurationMinutes AS MinutesInStatus,
       PowerUnit, City, StateCode, Latitude, Longitude
FROM (
    SELECT L.*, ROW_NUMBER() OVER (PARTITION BY L.DriverUsername ORDER BY L.EffectiveAtUTC DESC, L.PSDutyStatusID DESC) AS rn
    FROM dbo.vPSDriverLog AS L
    WHERE L.RecordKind = 'Status' AND L.EffectiveAtUTC <= DATEADD(minute, 5, SYSUTCDATETIME())
) AS X
WHERE X.rn = 1;
GO

/* ---- dbo.vPSUnitDriverNow -------------------------------------------------- */
IF OBJECT_ID('dbo.vPSUnitDriverNow', 'V') IS NOT NULL DROP VIEW dbo.vPSUnitDriverNow;
GO
CREATE VIEW dbo.vPSUnitDriverNow
AS
SELECT
    X.PowerUnit,
    CAST(CASE WHEN X.EventType = 'Login' THEN 1 ELSE 0 END AS bit) AS LoggedIn,
    X.DriverUsername, X.DriverFirstName, X.DriverLastName,
    X.EventType     AS LastEvent,                    -- Login / Logout
    X.EffectiveAtLocal AS LastEventLocal,
    X.City, X.StateCode, X.OdometerMiles
FROM (
    SELECT G.*, ROW_NUMBER() OVER (PARTITION BY G.PowerUnit ORDER BY G.EffectiveAtUTC DESC, G.PSLoginID DESC) AS rn
    FROM dbo.PSLogin AS G
    WHERE G.EventType IN ('Login', 'Logout')
      AND ISNULL(G.RecordStatus, 'Active') = 'Active'
      AND ISNULL(G.PowerUnit, N'') <> N''
) AS X
WHERE X.rn = 1;
GO

/* ---- Grants ---------------------------------------------------------------- */
GRANT SELECT, INSERT ON dbo.PSDutyStatus     TO [ps_svc];
GRANT SELECT, INSERT ON dbo.PSDutyAnnotation TO [ps_svc];
GRANT SELECT, INSERT ON dbo.PSLogin          TO [ps_svc];
GO
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = 'report_ro')
    EXEC (N'GRANT SELECT ON dbo.PSDutyStatus TO [report_ro]; GRANT SELECT ON dbo.PSDutyAnnotation TO [report_ro];
            GRANT SELECT ON dbo.PSLogin TO [report_ro]; GRANT SELECT ON dbo.vPSDriverLog TO [report_ro];
            GRANT SELECT ON dbo.vPSDriverStatusNow TO [report_ro]; GRANT SELECT ON dbo.vPSUnitDriverNow TO [report_ro];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = 'reporting_svc')
    EXEC (N'GRANT SELECT ON dbo.PSDutyStatus TO [reporting_svc]; GRANT SELECT ON dbo.PSDutyAnnotation TO [reporting_svc];
            GRANT SELECT ON dbo.PSLogin TO [reporting_svc]; GRANT SELECT ON dbo.vPSDriverLog TO [reporting_svc];
            GRANT SELECT ON dbo.vPSDriverStatusNow TO [reporting_svc]; GRANT SELECT ON dbo.vPSUnitDriverNow TO [reporting_svc];');
GO

SELECT 'PSDutyStatus' AS TableName, COUNT(*) AS RowsNow FROM dbo.PSDutyStatus
UNION ALL SELECT 'PSDutyAnnotation', COUNT(*) FROM dbo.PSDutyAnnotation
UNION ALL SELECT 'PSLogin', COUNT(*) FROM dbo.PSLogin;
GO
