/*
    Platform Science Availability (queue int.8.<client id>) and Violations
    (queue int.2.<client id>) events.   2026-11-04

    Run on CnySQL1 in DBA as an admin, after 12. Safe to re-run: tables are
    only created if missing (never drops data); views, the purge procedure and
    grants are rebuilt. SQL Server 2012.

    Filled by ps_consumer.py (ps_parse.py) from dbo.PSRawMessage. Durations
    (Platform Science's [d.]hh:mm:ss time spans) are stored as whole SECONDS
    in ...Sec columns; NULL = not applicable to the ruleset. Times in UTC and
    local (America/Toronto).

    AVAILABILITY: hours remaining per driver, sent every 15 minutes and on
    every duty status change. Only the latest matters, so these tables keep
    the CURRENT picture (updated in place; an older or out-of-order event is
    ignored):
      dbo.PSDriverAvailability          one row per driver: last status, and the
                                        remaining times of the ACTIVE ruleset
      dbo.PSDriverAvailabilityRuleSet   one row per driver per ruleset (a driver
                                        can have Canada and US rulesets)
      dbo.PSDriverDailyTime             one row per driver per log day: driving /
                                        on duty / off duty / sleeper totals
    The raw availability messages are many (about 100 a day per working
    driver), so usp_PSPurgeRaw deletes parsed ones after 14 days (script 15
    adds it to the nightly job). Other event types are never purged.

    VIOLATIONS: hours-of-service violations, actual and probable (Platform
    Science's guess while the tablet is out of coverage; replaced by the
    actual one, or deleted, once the data arrives):
      dbo.PSViolationEvent  every event as received (history)
      dbo.PSViolation       one row per violation (ViolationID + IsProbable),
                            its current state; Deleted = 1 once deleted
      dbo.PSViolationRange  the current ranges of each violation
      dbo.vPSViolation      PSViolation with labels and durations as h:mm
*/

USE [DBA];
GO

/* ===== Availability ======================================================== */
IF OBJECT_ID('dbo.PSDriverAvailability', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PSDriverAvailability (
        DriverUsername              nvarchar(100)   NOT NULL CONSTRAINT PK_PSDriverAvailability PRIMARY KEY,
        DriverID                    varchar(50)     NULL,
        DriverFirstName             nvarchar(100)   NULL,
        DriverLastName              nvarchar(100)   NULL,
        EventID                     varchar(50)     NOT NULL,
        PSRawMessageID              bigint          NOT NULL,
        EventTimeUTC                datetime2(3)    NULL,
        CalculatedAtUTC             datetime2(3)    NULL,       -- lastCalculatedAt
        CalculatedAtLocal           datetime2(3)    NULL,
        LastStatus                  varchar(20)     NULL,       -- On / Off / Driving / SleeperBerth
        LastStatusAtUTC             datetime2(3)    NULL,
        LastStatusAtLocal           datetime2(3)    NULL,
        VehicleID                   nvarchar(50)    NULL,       -- truck in the last status (bare number, e.g. 2001)
        RuleSetID                   int             NULL,       -- the active ruleset
        RuleSetName                 nvarchar(100)   NULL,
        RuleSetCount                int             NOT NULL CONSTRAINT DF_PSDriverAvailability_RS DEFAULT 0,
        OverallDrivingSec           int             NULL,       -- driving left before any limit is hit
        ProjectedDrivingSec         int             NULL,
        WellServiceOffDutySec       int             NULL,
        DailyDrivingSec             int             NULL,       -- left in the current 24 h log day
        DailyOnDutySec              int             NULL,
        DailyOffDutySec             int             NULL,
        ShiftDrivingSec             int             NULL,       -- left in the work shift
        ShiftOnDutySec              int             NULL,
        ShiftElapsedSec             int             NULL,
        ShiftBeforeBreakSec         int             NULL,       -- on duty left before a 30-min break is needed
        NextStopAtUTC               datetime2(3)    NULL,       -- must stop driving by
        NextStopAtLocal             datetime2(3)    NULL,
        ShiftResetAtUTC             datetime2(3)    NULL,
        ShiftResetAtLocal           datetime2(3)    NULL,
        CycleOnDutySec              int             NULL,       -- left in the cycle
        CycleOffDutyPeriodsSec      int             NULL,
        CycleOnDutyBetweenOffSec    int             NULL,
        CycleTimeGainedSec          int             NULL,
        CycleResetMinimumSec        int             NULL,       -- off duty needed for a cycle reset
        CycleLastResetAtUTC         datetime2(3)    NULL,
        CycleLastResetAtLocal       datetime2(3)    NULL,
        CycleNextResetAtUTC         datetime2(3)    NULL,
        CycleNextResetAtLocal       datetime2(3)    NULL,
        UpdatedAt                   datetime2(3)    NOT NULL CONSTRAINT DF_PSDriverAvailability_Upd DEFAULT SYSDATETIME()
    );
END
GO

IF OBJECT_ID('dbo.PSDriverAvailabilityRuleSet', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PSDriverAvailabilityRuleSet (
        DriverUsername              nvarchar(100)   NOT NULL,
        RuleSetID                   int             NOT NULL,
        RuleSetName                 nvarchar(100)   NULL,
        IsActive                    bit             NULL,
        EventTimeUTC                datetime2(3)    NULL,
        OverallDrivingSec           int             NULL,
        ProjectedDrivingSec         int             NULL,
        WellServiceOffDutySec       int             NULL,
        DailyDrivingSec             int             NULL,
        DailyOnDutySec              int             NULL,
        DailyOffDutySec             int             NULL,
        ShiftDrivingSec             int             NULL,
        ShiftOnDutySec              int             NULL,
        ShiftElapsedSec             int             NULL,
        ShiftBeforeBreakSec         int             NULL,
        NextStopAtUTC               datetime2(3)    NULL,
        ShiftResetAtUTC             datetime2(3)    NULL,
        CycleOnDutySec              int             NULL,
        CycleOffDutyPeriodsSec      int             NULL,
        CycleOnDutyBetweenOffSec    int             NULL,
        CycleTimeGainedSec          int             NULL,
        CycleResetMinimumSec        int             NULL,
        CycleLastResetAtUTC         datetime2(3)    NULL,
        CycleNextResetAtUTC         datetime2(3)    NULL,
        UpdatedAt                   datetime2(3)    NOT NULL CONSTRAINT DF_PSDriverAvailabilityRuleSet_Upd DEFAULT SYSDATETIME(),
        CONSTRAINT PK_PSDriverAvailabilityRuleSet PRIMARY KEY (DriverUsername, RuleSetID)
    );
END
GO

IF OBJECT_ID('dbo.PSDriverDailyTime', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PSDriverDailyTime (
        DriverUsername              nvarchar(100)   NOT NULL,
        LogDate                     date            NOT NULL,
        DrivingSec                  int             NULL,
        OnDutySec                   int             NULL,       -- not including driving
        OffDutySec                  int             NULL,
        SleeperBerthSec             int             NULL,
        StartOfDay                  varchar(12)     NULL,       -- as sent, e.g. 00:00:00
        EventTimeUTC                datetime2(3)    NULL,       -- event these totals came from
        UpdatedAt                   datetime2(3)    NOT NULL CONSTRAINT DF_PSDriverDailyTime_Upd DEFAULT SYSDATETIME(),
        CONSTRAINT PK_PSDriverDailyTime PRIMARY KEY (DriverUsername, LogDate)
    );
END
GO

/* ===== Violations ========================================================== */
IF OBJECT_ID('dbo.PSViolationEvent', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PSViolationEvent (
        EventID             varchar(50)     NOT NULL,
        EventType           varchar(40)     NOT NULL,       -- violations.add / .delete / .probable.add / .probable.update / .probable.delete
        PSRawMessageID      bigint          NOT NULL,
        EventTimeUTC        datetime2(3)    NULL,
        ViolationID         varchar(50)     NOT NULL,
        IsProbable          bit             NOT NULL,
        [Action]            varchar(6)      NOT NULL,       -- Add / Update / Delete
        ViolationType       varchar(40)     NULL,
        StartUTC            datetime2(3)    NULL,
        EndUTC              datetime2(3)    NULL,
        DrivingTimeSec      int             NULL,           -- can be negative
        RangeCount          int             NOT NULL CONSTRAINT DF_PSViolationEvent_Ranges DEFAULT 0,
        DriverUsername      nvarchar(100)   NULL,
        LoadedAt            datetime2(3)    NOT NULL CONSTRAINT DF_PSViolationEvent_Loaded DEFAULT SYSDATETIME(),
        CONSTRAINT PK_PSViolationEvent PRIMARY KEY (EventID, EventType)
    );
    CREATE INDEX IX_PSViolationEvent_Violation ON dbo.PSViolationEvent (ViolationID, EventTimeUTC);
END
GO

IF OBJECT_ID('dbo.PSViolation', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PSViolation (
        ViolationID         varchar(50)     NOT NULL,
        IsProbable          bit             NOT NULL,       -- 1 = Platform Science's estimate (tablet out of coverage)
        Deleted             bit             NOT NULL CONSTRAINT DF_PSViolation_Deleted DEFAULT 0,
        ViolationType       varchar(40)     NULL,
        StartUTC            datetime2(3)    NULL,
        StartLocal          datetime2(3)    NULL,
        EndUTC              datetime2(3)    NULL,           -- NULL = still going
        EndLocal            datetime2(3)    NULL,
        DrivingTimeSec      int             NULL,
        RangeCount          int             NOT NULL CONSTRAINT DF_PSViolation_Ranges DEFAULT 0,
        DriverID            varchar(50)     NULL,
        DriverUsername      nvarchar(100)   NULL,
        DriverFirstName     nvarchar(100)   NULL,
        DriverLastName      nvarchar(100)   NULL,
        FirstEventTimeUTC   datetime2(3)    NULL,
        LastEventID         varchar(50)     NULL,
        LastEventType       varchar(40)     NULL,
        LastEventTimeUTC    datetime2(3)    NULL,
        UpdatedAt           datetime2(3)    NOT NULL CONSTRAINT DF_PSViolation_Upd DEFAULT SYSDATETIME(),
        CONSTRAINT PK_PSViolation PRIMARY KEY (ViolationID, IsProbable)
    );
    CREATE INDEX IX_PSViolation_Driver ON dbo.PSViolation (DriverUsername, StartUTC);
END
GO

IF OBJECT_ID('dbo.PSViolationRange', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PSViolationRange (
        ViolationID         varchar(50)     NOT NULL,
        IsProbable          bit             NOT NULL,
        Seq                 int             NOT NULL,
        StartUTC            datetime2(3)    NULL,
        StartLocal          datetime2(3)    NULL,
        EndUTC              datetime2(3)    NULL,
        EndLocal            datetime2(3)    NULL,
        DurationSec         int             NULL,
        CONSTRAINT PK_PSViolationRange PRIMARY KEY (ViolationID, IsProbable, Seq)
    );
END
GO

/* ===== Views =============================================================== */
IF OBJECT_ID('dbo.fn_PSHoursMinutes', 'FN') IS NOT NULL DROP FUNCTION dbo.fn_PSHoursMinutes;
GO
-- seconds -> 'h:mm' (e.g. 53411 -> '14:50'; negative -> '-0:05'); NULL stays NULL
CREATE FUNCTION dbo.fn_PSHoursMinutes (@Sec int)
RETURNS varchar(12)
AS
BEGIN
    IF @Sec IS NULL RETURN NULL;
    DECLARE @a int = ABS(@Sec) / 60;
    RETURN CASE WHEN @Sec < 0 THEN '-' ELSE '' END
         + CAST(@a / 60 AS varchar(8)) + ':' + RIGHT('0' + CAST(@a % 60 AS varchar(2)), 2);
END
GO

IF OBJECT_ID('dbo.vPSDriverAvailability', 'V') IS NOT NULL DROP VIEW dbo.vPSDriverAvailability;
GO
CREATE VIEW dbo.vPSDriverAvailability
AS
SELECT
    A.DriverUsername, A.DriverFirstName, A.DriverLastName,
    A.LastStatus,
    CAST(CASE A.LastStatus WHEN 'On' THEN 'On duty' WHEN 'Off' THEN 'Off duty'
                           WHEN 'SleeperBerth' THEN 'Sleeper berth' ELSE A.LastStatus END AS varchar(20)) AS LastStatusLabel,
    A.LastStatusAtLocal, A.VehicleID, A.RuleSetName,
    -- the tightest limit on driving right now: what dispatch plans with
    A.OverallDrivingSec,                                dbo.fn_PSHoursMinutes(A.OverallDrivingSec)    AS DrivingLeft,
    A.ShiftDrivingSec,                                  dbo.fn_PSHoursMinutes(A.ShiftDrivingSec)      AS ShiftDrivingLeft,
    A.ShiftOnDutySec,                                   dbo.fn_PSHoursMinutes(A.ShiftOnDutySec)       AS ShiftOnDutyLeft,
    A.ShiftElapsedSec,                                  dbo.fn_PSHoursMinutes(A.ShiftElapsedSec)      AS ShiftElapsedLeft,
    A.ShiftBeforeBreakSec,                              dbo.fn_PSHoursMinutes(A.ShiftBeforeBreakSec)  AS BeforeBreakLeft,
    A.DailyDrivingSec,                                  dbo.fn_PSHoursMinutes(A.DailyDrivingSec)      AS DayDrivingLeft,
    A.DailyOnDutySec,                                   dbo.fn_PSHoursMinutes(A.DailyOnDutySec)       AS DayOnDutyLeft,
    A.CycleOnDutySec,                                   dbo.fn_PSHoursMinutes(A.CycleOnDutySec)       AS CycleOnDutyLeft,
    A.NextStopAtLocal, A.ShiftResetAtLocal, A.CycleLastResetAtLocal, A.CycleNextResetAtLocal,
    A.CalculatedAtLocal,
    DATEDIFF(minute, A.CalculatedAtUTC, SYSUTCDATETIME()) AS MinutesSinceCalculated,
    -- today's totals (local log day)
    D.DrivingSec AS TodayDrivingSec,  dbo.fn_PSHoursMinutes(D.DrivingSec) AS TodayDriving,
    D.OnDutySec  AS TodayOnDutySec,   dbo.fn_PSHoursMinutes(D.OnDutySec)  AS TodayOnDuty,
    -- open (not deleted, not ended) violations
    (SELECT COUNT(*) FROM dbo.PSViolation V
     WHERE V.DriverUsername = A.DriverUsername AND V.Deleted = 0 AND V.EndUTC IS NULL) AS OpenViolations
FROM dbo.PSDriverAvailability AS A
LEFT JOIN dbo.PSDriverDailyTime AS D
       ON D.DriverUsername = A.DriverUsername AND D.LogDate = CAST(A.CalculatedAtLocal AS date);
GO

IF OBJECT_ID('dbo.vPSViolation', 'V') IS NOT NULL DROP VIEW dbo.vPSViolation;
GO
CREATE VIEW dbo.vPSViolation
AS
SELECT
    V.ViolationID, V.IsProbable, V.Deleted,
    V.ViolationType,
    CAST(CASE LOWER(V.ViolationType)
        WHEN 'cycledriving'              THEN 'Cycle driving'
        WHEN 'cycledrivingpercent'       THEN 'Cycle driving %'
        WHEN 'cycleelapsed'              THEN 'Cycle elapsed'
        WHEN 'cycleoffdutyperiods'       THEN 'Cycle off-duty periods'
        WHEN 'cycleonduty'               THEN 'Cycle on duty'
        WHEN 'cycleondutybetweenoffduty' THEN 'Cycle on duty without 24 h off'
        WHEN 'cycleswitch'               THEN 'Cycle switch'
        WHEN 'dailydriving'              THEN 'Daily driving'
        WHEN 'dailyoffduty'              THEN 'Daily off duty'
        WHEN 'dailyonduty'               THEN 'Daily on duty'
        WHEN 'wellserviceoffdutyperiods' THEN 'Well service off-duty periods'
        WHEN 'wellserviceswitch'         THEN 'Well service switch'
        WHEN 'workshiftdriving'          THEN 'Shift driving'
        WHEN 'workshiftelapsed'          THEN 'Shift elapsed'
        WHEN 'workshiftonduty'           THEN 'Shift on duty'
        WHEN 'workshiftrestbreak'        THEN 'Rest break'
        WHEN 'workshiftondutywarning'    THEN 'Shift on duty (warning)'
        WHEN 'cycleondutywarning'        THEN 'Cycle on duty (warning)'
        ELSE ISNULL(V.ViolationType, 'Unknown') END AS varchar(40)) AS ViolationLabel,
    CAST(CASE WHEN LOWER(V.ViolationType) LIKE '%warning' THEN 1 ELSE 0 END AS bit) AS IsWarning,
    V.StartLocal, V.EndLocal,
    CAST(CASE WHEN V.EndUTC IS NULL THEN 1 ELSE 0 END AS bit) AS IsOpen,
    V.DrivingTimeSec, dbo.fn_PSHoursMinutes(V.DrivingTimeSec) AS DrivingTime,
    V.RangeCount,
    V.DriverUsername, V.DriverFirstName, V.DriverLastName,
    V.LastEventType, V.LastEventTimeUTC, V.UpdatedAt
FROM dbo.PSViolation AS V;
GO

/* ===== Raw purge (availability only) ======================================= */
IF OBJECT_ID('dbo.usp_PSPurgeRaw', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_PSPurgeRaw;
GO
CREATE PROCEDURE dbo.usp_PSPurgeRaw
    @RetainDays int = 14
AS
BEGIN
    -- Deletes PARSED raw availability messages older than @RetainDays, in
    -- batches. Their content is already in the availability tables, and the
    -- tables only keep the latest. Nothing else is ever purged.
    SET NOCOUNT ON;
    DECLARE @Cut datetime2(3) = DATEADD(day, -@RetainDays, SYSDATETIME());
    DECLARE @n int = 1, @Total int = 0;
    WHILE @n > 0
    BEGIN
        DELETE TOP (5000) FROM dbo.PSRawMessage
        WHERE ReceivedAt < @Cut
          AND Processed IN (1, 3)
          AND EventType = 'com.mobility.transportation.apiservices.availability.v1';
        SET @n = @@ROWCOUNT;
        SET @Total = @Total + @n;
    END
    PRINT 'Purged ' + CAST(@Total AS varchar(20)) + ' raw availability message(s) older than '
          + CAST(@RetainDays AS varchar(10)) + ' days.';
END
GO

/* ===== Grants ============================================================== */
GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.PSDriverAvailability        TO [ps_svc];
GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.PSDriverAvailabilityRuleSet TO [ps_svc];
GRANT SELECT, INSERT, UPDATE         ON dbo.PSDriverDailyTime           TO [ps_svc];
GRANT SELECT, INSERT                 ON dbo.PSViolationEvent            TO [ps_svc];
GRANT SELECT, INSERT, UPDATE         ON dbo.PSViolation                 TO [ps_svc];
GRANT SELECT, INSERT, DELETE         ON dbo.PSViolationRange            TO [ps_svc];
GO
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = 'reporting_svc')
    GRANT EXECUTE ON dbo.usp_PSPurgeRaw TO [reporting_svc];     -- the nightly job (script 15)
GO
DECLARE @p sysname, @sql nvarchar(max);
DECLARE p CURSOR LOCAL FAST_FORWARD FOR
    SELECT name FROM sys.database_principals WHERE name IN ('report_ro', 'reporting_svc');
OPEN p; FETCH NEXT FROM p INTO @p;
WHILE @@FETCH_STATUS = 0
BEGIN
    SET @sql = N'GRANT SELECT ON dbo.PSDriverAvailability TO ' + QUOTENAME(@p) + N';
GRANT SELECT ON dbo.PSDriverAvailabilityRuleSet TO ' + QUOTENAME(@p) + N';
GRANT SELECT ON dbo.PSDriverDailyTime TO ' + QUOTENAME(@p) + N';
GRANT SELECT ON dbo.PSViolationEvent TO ' + QUOTENAME(@p) + N';
GRANT SELECT ON dbo.PSViolation TO ' + QUOTENAME(@p) + N';
GRANT SELECT ON dbo.PSViolationRange TO ' + QUOTENAME(@p) + N';
GRANT SELECT ON dbo.vPSDriverAvailability TO ' + QUOTENAME(@p) + N';
GRANT SELECT ON dbo.vPSViolation TO ' + QUOTENAME(@p) + N';
GRANT EXECUTE ON dbo.fn_PSHoursMinutes TO ' + QUOTENAME(@p) + N';';
    EXEC (@sql);
    FETCH NEXT FROM p INTO @p;
END
CLOSE p; DEALLOCATE p;
GO

SELECT 'PSDriverAvailability' AS TableName, COUNT(*) AS RowsNow FROM dbo.PSDriverAvailability
UNION ALL SELECT 'PSDriverDailyTime', COUNT(*) FROM dbo.PSDriverDailyTime
UNION ALL SELECT 'PSViolation', COUNT(*) FROM dbo.PSViolation;
GO
