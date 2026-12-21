/*
    01_SpeedGauge_Tables.sql   (2026-11-12)   Run on CnySQL1 in DBA as an admin. Safe to re-run.

    SpeedGauge (speeding analytics, fed from our GPS) -> DBA, loaded by sg_loader.py on the Debian
    server (Task 29).

      SpeedGaugeFeed          one row per job: last attempt / success, rows, status (the loader's schedule)
      SpeedGaugeGroup         vehicle groups on the account
      SpeedGaugeDriver        drivers: SpeedGauge ID, our reported driver ID, name, licence
      SpeedGaugeDriverScore   monthly Safety Score per driver (350-850) with the fleet benchmarks
      SpeedGaugeFleetScore    Cooney's monthly Safety Score against other fleets in Canada
      SpeedGaugeReport        every scheduled report fetched (group, date, type, frequency), raw CSV kept
      SpeedGaugeIncident      one row per speeding incident, from the incident / driver-incident reports
                              (deduplicated: a truck in two groups is in two reports)
      SpeedGaugeVehicleSummary summary report: % speeding, top speeds, distance, worst incident per truck
                              per day / week / month
      SpeedGaugeDriverTrend   driver-trend report: % speeding, average overspeed, distance, incidents per driver
                              per week / month
      SpeedGaugeSummaryRow    any other report type, column by column
    2026-11-12 (after the first check): SpeedGauge driver IDs are bigint (over 2 billion); the reports'
    driver_id is the TMW driver ID; typed tables for summary and driver-trend.
*/
USE [DBA];
GO

IF OBJECT_ID('dbo.SpeedGaugeFeed', 'U') IS NULL
    CREATE TABLE dbo.SpeedGaugeFeed (
        Feed            varchar(40)     NOT NULL CONSTRAINT PK_SpeedGaugeFeed PRIMARY KEY,
        ExpectedEveryMin int            NULL,
        LastAttemptAt   datetime        NULL,
        LastSuccessAt   datetime        NULL,
        LastRows        int             NULL,
        LastStatus      varchar(10)     NULL,       -- OK / WARNING / FAILED
        LastMessage     nvarchar(500)   NULL
    );
GO

IF OBJECT_ID('dbo.SpeedGaugeGroup', 'U') IS NULL
    CREATE TABLE dbo.SpeedGaugeGroup (
        GroupID         int             NOT NULL CONSTRAINT PK_SpeedGaugeGroup PRIMARY KEY,
        Name            nvarchar(200)   NULL,
        FirstSeenAt     datetime        NOT NULL CONSTRAINT DF_SpeedGaugeGroup_First DEFAULT GETDATE(),
        LastSeenAt      datetime        NOT NULL CONSTRAINT DF_SpeedGaugeGroup_Last DEFAULT GETDATE()
    );
GO

IF OBJECT_ID('dbo.SpeedGaugeDriver', 'U') IS NULL
    CREATE TABLE dbo.SpeedGaugeDriver (
        DriverID            bigint          NOT NULL CONSTRAINT PK_SpeedGaugeDriver PRIMARY KEY,   -- SpeedGauge's ID (over 2 billion)
        ReportedDriverID    varchar(50)     NULL,       -- ours, as sent in the GPS feed: the TMW driver ID (DUNROD, lewtim)
        Name                nvarchar(200)   NULL,
        LicenseJurisdiction varchar(20)     NULL,       -- e.g. CAN_ON
        CdlLicense          varchar(50)     NULL,
        HistoryLoadedAt     datetime        NULL,       -- when its 12-month score history was fetched (once)
        FirstSeenAt         datetime        NOT NULL CONSTRAINT DF_SpeedGaugeDriver_First DEFAULT GETDATE(),
        LastSeenAt          datetime        NOT NULL CONSTRAINT DF_SpeedGaugeDriver_Last DEFAULT GETDATE()
    );
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_SpeedGaugeDriver_Reported')
    CREATE INDEX IX_SpeedGaugeDriver_Reported ON dbo.SpeedGaugeDriver (ReportedDriverID);
GO

IF OBJECT_ID('dbo.SpeedGaugeDriverScore', 'U') IS NULL
    CREATE TABLE dbo.SpeedGaugeDriverScore (
        DriverID        bigint          NOT NULL,
        Period          char(7)         NOT NULL,       -- yyyy-mm
        Score           int             NULL,           -- 350-850, higher = safer
        Percentile      int             NULL,           -- the driver's percentile in the fleet
        FleetMin        int             NULL,
        FleetP25        int             NULL,
        FleetMedian     int             NULL,
        FleetP75        int             NULL,
        FleetMax        int             NULL,
        LoadedAt        datetime        NOT NULL CONSTRAINT DF_SpeedGaugeDriverScore_Loaded DEFAULT GETDATE(),
        CONSTRAINT PK_SpeedGaugeDriverScore PRIMARY KEY (DriverID, Period)
    );
GO

IF OBJECT_ID('dbo.SpeedGaugeFleetScore', 'U') IS NULL
    CREATE TABLE dbo.SpeedGaugeFleetScore (
        CustomerAlias   varchar(50)     NOT NULL,
        Period          char(7)         NOT NULL,
        Score           int             NULL,           -- Cooney's score
        CountryMin      int             NULL,           -- fleets in the same country
        CountryP25      int             NULL,
        CountryP50      int             NULL,
        CountryP75      int             NULL,
        CountryMax      int             NULL,
        LoadedAt        datetime        NOT NULL CONSTRAINT DF_SpeedGaugeFleetScore_Loaded DEFAULT GETDATE(),
        CONSTRAINT PK_SpeedGaugeFleetScore PRIMARY KEY (CustomerAlias, Period)
    );
GO

IF OBJECT_ID('dbo.SpeedGaugeReport', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.SpeedGaugeReport (
        ReportID        int IDENTITY(1,1) NOT NULL CONSTRAINT PK_SpeedGaugeReport PRIMARY KEY,
        GroupID         int             NOT NULL,
        ReportDate      date            NOT NULL,       -- end date of the report
        ReportType      varchar(30)     NOT NULL,       -- driver-incident / summary / driver-trend (incident / driver-summary)
        Frequency       varchar(20)     NOT NULL,       -- daily / weekly / monthly / quarterly
        Summary         nvarchar(500)   NULL,           -- from the report list
        TimeZoneText    varchar(100)    NULL,           -- from the report footer, e.g. "US/Eastern"
        DataRows        int             NULL,
        Status          varchar(10)     NOT NULL,       -- OK / EMPTY / FAILED / PARKED (type not loaded)
        Message         nvarchar(500)   NULL,
        Content         nvarchar(max)   NULL,           -- the CSV as received (purged after RAW_KEEP_DAYS)
        LoadedAt        datetime        NOT NULL CONSTRAINT DF_SpeedGaugeReport_Loaded DEFAULT GETDATE()
    );
    CREATE UNIQUE INDEX UX_SpeedGaugeReport ON dbo.SpeedGaugeReport (GroupID, ReportDate, ReportType, Frequency);
END
GO

IF OBJECT_ID('dbo.SpeedGaugeIncident', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.SpeedGaugeIncident (
        IncidentID      int IDENTITY(1,1) NOT NULL CONSTRAINT PK_SpeedGaugeIncident PRIMARY KEY,
        Vehicle         varchar(50)     NOT NULL,       -- unit number
        IncidentTime    datetime        NOT NULL,       -- local time (US/Eastern, SpeedGaugeReport.TimeZoneText)
        VehicleType     varchar(30)     NULL,           -- SpeedGauge class (B)
        Driver          nvarchar(200)   NULL,           -- driver name (driver-incident reports)
        ReportedDriverID varchar(50)    NULL,           -- report's driver_id = TMW driver ID as sent (mixed case)
        TMWDriverID     AS CAST(UPPER(ReportedDriverID) AS varchar(50)),
        SgDriverID      bigint          NULL,           -- SpeedGauge driver ID
        SpeedLimit      decimal(6, 1)   NULL,
        Speed           decimal(6, 1)   NULL,
        OverLimit       AS CAST(Speed - SpeedLimit AS decimal(6, 1)),
        SpeedUnit       varchar(10)     NULL,           -- km/h
        SpeedType       varchar(50)     NULL,
        SpeedCap        varchar(50)     NULL,
        CustomSpeedRestriction varchar(50) NULL,
        Heading         varchar(5)      NULL,           -- N / NE / ... from the map link
        Location        nvarchar(200)   NULL,           -- e.g. HWY-41, GREATER MADAWASKA, ON
        Latitude        decimal(9, 6)   NULL,           -- from the map link
        Longitude       decimal(9, 6)   NULL,
        MapUrl          varchar(500)    NULL,
        Extra           nvarchar(1000)  NULL,           -- any other columns: name=value; ...
        FirstReportID   int             NOT NULL,       -- report it was first loaded from
        LoadedAt        datetime        NOT NULL CONSTRAINT DF_SpeedGaugeIncident_Loaded DEFAULT GETDATE()
    );
    CREATE UNIQUE INDEX UX_SpeedGaugeIncident ON dbo.SpeedGaugeIncident (Vehicle, IncidentTime);
    CREATE INDEX IX_SpeedGaugeIncident_Time ON dbo.SpeedGaugeIncident (IncidentTime) INCLUDE (Vehicle, Driver, ReportedDriverID, Speed, SpeedLimit);
    CREATE INDEX IX_SpeedGaugeIncident_Driver ON dbo.SpeedGaugeIncident (ReportedDriverID, IncidentTime);
END
GO

IF OBJECT_ID('dbo.SpeedGaugeVehicleSummary', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.SpeedGaugeVehicleSummary (     -- summary report: one row per truck per day / week / month
        ReportID            int             NOT NULL,
        GroupID             int             NOT NULL,
        Frequency           varchar(20)     NOT NULL,   -- daily / weekly / monthly
        PeriodEnd           date            NOT NULL,   -- the report date
        Vehicle             varchar(50)     NOT NULL,
        VehicleType         varchar(30)     NULL,
        PercentSpeeding     decimal(6, 1)   NULL,       -- % of observations over the limit
        PercentSpeedingHwy  decimal(6, 1)   NULL,
        PercentSpeedingCity decimal(6, 1)   NULL,
        MaxSpeedHwy         decimal(6, 1)   NULL,       -- km/h
        MaxSpeedCity        decimal(6, 1)   NULL,
        DistanceKm          decimal(10, 1)  NULL,       -- "n/a" -> NULL
        SpeedingObservations int            NULL,       -- percent_speeding_numerator
        Observations        int             NULL,       -- percent_speeding_denominator
        IncidentsCity       int             NULL,
        ObservationsCity    int             NULL,
        IncidentsHighway    int             NULL,
        ObservationsHighway int             NULL,
        WorstIncidentTime   datetime        NULL,       -- the worst incident in the period ("-" when none)
        WorstLocation       nvarchar(200)   NULL,
        WorstSpeedLimit     decimal(6, 1)   NULL,
        WorstSpeed          decimal(6, 1)   NULL,
        WorstOverLimit      decimal(6, 1)   NULL,       -- "difference"
        WorstHeading        varchar(5)      NULL,
        WorstLatitude       decimal(9, 6)   NULL,
        WorstLongitude      decimal(9, 6)   NULL,
        WorstMapUrl         varchar(500)    NULL,
        SpeedCap            varchar(50)     NULL,
        CustomSpeedRestriction varchar(50)  NULL,
        VehicleGroup        nvarchar(200)   NULL,
        LoadedAt            datetime        NOT NULL CONSTRAINT DF_SpeedGaugeVehicleSummary_Loaded DEFAULT GETDATE(),
        CONSTRAINT PK_SpeedGaugeVehicleSummary PRIMARY KEY (GroupID, Frequency, PeriodEnd, Vehicle)
    );
    CREATE INDEX IX_SpeedGaugeVehicleSummary_Vehicle ON dbo.SpeedGaugeVehicleSummary (Vehicle, Frequency, PeriodEnd);
END
GO

IF OBJECT_ID('dbo.SpeedGaugeDriverTrend', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.SpeedGaugeDriverTrend (        -- driver-trend report: one row per driver per week / month
        ReportID            int             NOT NULL,
        GroupID             int             NOT NULL,
        Frequency           varchar(20)     NOT NULL,   -- weekly / monthly
        PeriodEnd           date            NOT NULL,
        DriverKey           varchar(60)     NOT NULL,   -- TMW driver ID (upper case), or 'UNIT ' + unit for "2655-No DriverID"
        DriverName          nvarchar(200)   NULL,
        TMWDriverID         varchar(50)     NULL,       -- driver_id, upper case (NULL for no-driver rows)
        SgDriverID          bigint          NULL,
        NoDriverVehicle     varchar(50)     NULL,       -- the unit, on "No DriverID" rows
        PercentSpeeding     decimal(6, 1)   NULL,
        PercentSpeedingHwy  decimal(6, 1)   NULL,
        PercentSpeedingCity decimal(6, 1)   NULL,
        AvgOverspeed        decimal(6, 2)   NULL,       -- km/h over, on average, when speeding
        AvgOverspeedHwy     decimal(6, 2)   NULL,
        AvgOverspeedCity    decimal(6, 2)   NULL,
        DistanceKm          decimal(10, 1)  NULL,
        Incidents           int             NULL,
        Observations        int             NULL,
        IncidentsCity       int             NULL,
        ObservationsCity    int             NULL,
        IncidentsHighway    int             NULL,
        ObservationsHighway int             NULL,
        LoadedAt            datetime        NOT NULL CONSTRAINT DF_SpeedGaugeDriverTrend_Loaded DEFAULT GETDATE(),
        CONSTRAINT PK_SpeedGaugeDriverTrend PRIMARY KEY (GroupID, Frequency, PeriodEnd, DriverKey)
    );
    CREATE INDEX IX_SpeedGaugeDriverTrend_Driver ON dbo.SpeedGaugeDriverTrend (TMWDriverID, Frequency, PeriodEnd);
END
GO

IF OBJECT_ID('dbo.SpeedGaugeSummaryRow', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.SpeedGaugeSummaryRow (
        ReportID        int             NOT NULL,
        RowNo           int             NOT NULL,
        ColNo           int             NOT NULL,
        ColumnName      varchar(100)    NOT NULL,
        Value           nvarchar(400)   NULL,
        CONSTRAINT PK_SpeedGaugeSummaryRow PRIMARY KEY (ReportID, RowNo, ColNo)
    );
END
GO

-- Grants: the loader (import_svc), readers
DECLARE @Loader sysname = N'import_svc';
EXEC (N'GRANT SELECT, INSERT, UPDATE ON dbo.SpeedGaugeFeed TO ' + N'[' + @Loader + N']');
EXEC (N'GRANT SELECT, INSERT, UPDATE ON dbo.SpeedGaugeGroup TO ' + N'[' + @Loader + N']');
EXEC (N'GRANT SELECT, INSERT, UPDATE ON dbo.SpeedGaugeDriver TO ' + N'[' + @Loader + N']');
EXEC (N'GRANT SELECT, INSERT, UPDATE ON dbo.SpeedGaugeDriverScore TO ' + N'[' + @Loader + N']');
EXEC (N'GRANT SELECT, INSERT, UPDATE ON dbo.SpeedGaugeFleetScore TO ' + N'[' + @Loader + N']');
EXEC (N'GRANT SELECT, INSERT, UPDATE ON dbo.SpeedGaugeReport TO ' + N'[' + @Loader + N']');
EXEC (N'GRANT SELECT, INSERT, UPDATE ON dbo.SpeedGaugeIncident TO ' + N'[' + @Loader + N']');
EXEC (N'GRANT SELECT, INSERT, DELETE ON dbo.SpeedGaugeSummaryRow TO ' + N'[' + @Loader + N']');
EXEC (N'GRANT SELECT, INSERT, DELETE ON dbo.SpeedGaugeVehicleSummary TO ' + N'[' + @Loader + N']');
EXEC (N'GRANT SELECT, INSERT, DELETE ON dbo.SpeedGaugeDriverTrend TO ' + N'[' + @Loader + N']');
GO
