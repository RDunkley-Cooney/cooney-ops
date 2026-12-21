/*
    Parsed tables for Platform Science inspection (DVIR) events:
      com.mobility.transportation.apiservices.instinctinspections.create.v1
      com.mobility.transportation.apiservices.instinctinspections.update.v1
    An Update is a full new copy of the inspection: it replaces the stored
    inspection, its defects and repair history when it is at least as new
    (EventTimeUTC) as the stored one; older copies are ignored. EventID /
    EventTimeUTC / PSRawMessageID then point at that update, and
    UpdateCount says how many updates were applied.
    Repair events (repair.update.v1) are in script 05.

    Run on CnySQL1 in DBA, after 01-03. Safe to re-run: each table is only
    created if missing (never drops data); the grants are re-applied.

    Filled by ps_consumer.py (ps_parse.py) from dbo.PSRawMessage. The raw
    JSON stays in PSRawMessage, so anything not broken out here (checklist
    template, annotations, asset history, media links beyond the first)
    can still be read there, and rows can be re-parsed at any time.

    dbo.PSRawMessage.Processed:
      0 = not parsed yet (also every event type that has no parser yet)
      1 = parsed into these tables
      2 = parse error (logged as a WARNING in Task 19; fix and re-parse
          with: ps_parse.py --retry-errors)
      3 = nothing to load: inspection already stored (Create seen before,
          or an Update older than the stored copy), or repair event already loaded

    Times: Platform Science sends UTC ("...Z"). Each time is stored as UTC
    and as Eastern local time (America/Toronto, DST handled in Python,
    since SQL Server 2012 has no AT TIME ZONE).

    One row per inspection; key = data.id (the inspection), not the event id.
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.PSInspection', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PSInspection (
        InspectionID            varchar(50)     NOT NULL CONSTRAINT PK_PSInspection PRIMARY KEY,  -- data.id
        EventID                 varchar(50)     NOT NULL,       -- event id
        PSRawMessageID          bigint          NOT NULL,       -- source row in PSRawMessage
        EventTimeUTC            datetime2(3)    NULL,           -- when Platform Science published it
        OrgID                   varchar(50)     NULL,
        Package                 nvarchar(100)   NULL,
        ChecklistID             varchar(50)     NULL,
        ChecklistName           nvarchar(200)   NULL,
        InspectionMoment        varchar(20)     NULL,           -- preTrip / postTrip
        InspectionStartUTC      datetime2(3)    NULL,           -- initialTimestamp
        InspectionEndUTC        datetime2(3)    NULL,           -- timestamp (finished)
        InspectionStartLocal    datetime2(3)    NULL,
        InspectionEndLocal      datetime2(3)    NULL,
        InspectionDate          date            NULL,           -- local date of InspectionEnd
        DurationSeconds         int             NULL,
        IsSafe                  bit             NULL,
        RepairStatus            varchar(30)     NULL,
        NumberOfDefects         int             NULL,
        NumberOfMajorDefects    int             NULL,
        NumberOfMinorDefects    int             NULL,
        NumberOfUnspecifiedDefects int          NULL,
        EquipmentID             nvarchar(50)    NULL,           -- unit number, e.g. 2602T
        EquipmentType           varchar(20)     NULL,           -- tractor / trailer / truck
        Jurisdiction            nvarchar(100)   NULL,
        LicensePlate            nvarchar(30)    NULL,
        VIN                     varchar(30)     NULL,
        OdometerReading         decimal(12, 1)  NULL,           -- metrics[type=ecmOdometer], NULL if blank
        OdometerUOM             varchar(10)     NULL,
        IsInOrganization        bit             NULL,
        PreviousAsset           nvarchar(50)    NULL,
        InspectorID             varchar(50)     NULL,
        InspectorUsername       nvarchar(100)   NULL,
        InspectorFirstName      nvarchar(100)   NULL,
        InspectorLastName       nvarchar(100)   NULL,
        InspectorType           varchar(30)     NULL,
        DriverID                varchar(50)     NULL,
        DriverUsername          nvarchar(100)   NULL,
        DriverFirstName         nvarchar(100)   NULL,
        DriverLastName          nvarchar(100)   NULL,
        Latitude                decimal(9, 6)   NULL,
        Longitude               decimal(9, 6)   NULL,
        City                    nvarchar(100)   NULL,
        StateOrProvince         nvarchar(100)   NULL,
        OrgUnitID               varchar(50)     NULL,           -- first organizationalUnits entry
        OrgUnitName             nvarchar(200)   NULL,
        OrgUnitCount            int             NULL,
        AnnotationCount         int             NULL,
        AssetChangeCount        int             NULL,           -- assetHistory entries
        DvirProvider            varchar(100)    NULL,
        ProviderInstance        varchar(100)    NULL,
        UpdateCount             int             NOT NULL CONSTRAINT DF_PSInspection_UpdateCount DEFAULT 0,  -- Update events applied
        LoadedAt                datetime2(3)    NOT NULL CONSTRAINT DF_PSInspection_LoadedAt DEFAULT SYSDATETIME()
    );

    CREATE INDEX IX_PSInspection_Equipment_Date ON dbo.PSInspection (EquipmentID, InspectionDate);
    CREATE INDEX IX_PSInspection_Date           ON dbo.PSInspection (InspectionDate) INCLUDE (IsSafe, NumberOfDefects, NumberOfMajorDefects);
    CREATE INDEX IX_PSInspection_Driver         ON dbo.PSInspection (DriverUsername, InspectionDate);
END
GO

IF OBJECT_ID('dbo.PSInspectionDefect', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PSInspectionDefect (
        InspectionID            varchar(50)     NOT NULL,       -- the inspection this row came in
        DefectID                varchar(50)     NOT NULL,       -- foundDefects[].id
        OriginalInspectionID    varchar(50)     NULL,           -- foundDefects[].inspectionId (where the defect was
                                                                -- first reported), else = InspectionID
        ComponentID             varchar(50)     NULL,
        ComponentName           nvarchar(200)   NULL,
        Description             nvarchar(500)   NULL,
        Comment                 nvarchar(1000)  NULL,           -- inspector's comment
        Status                  varchar(30)     NULL,           -- repaired / notRepaired / maintenanceInProgress / ...
        Active                  bit             NULL,
        IsMajor                 bit             NULL,
        FoundAtUTC              datetime2(3)    NULL,
        FoundAtLocal            datetime2(3)    NULL,
        AckUserName             nvarchar(100)   NULL,           -- acknowledgement
        AckFirstName            nvarchar(100)   NULL,
        AckLastName             nvarchar(100)   NULL,
        AckIsRepaired           bit             NULL,
        AckTimestampUTC         datetime2(3)    NULL,
        MediaCount              int             NULL,
        FirstMediaURL           nvarchar(1000)  NULL,
        RepairHistoryCount      int             NULL,
        CONSTRAINT PK_PSInspectionDefect PRIMARY KEY (InspectionID, DefectID)
    );

    CREATE INDEX IX_PSInspectionDefect_Component ON dbo.PSInspectionDefect (ComponentName, IsMajor);
    -- A defect still open can be listed again on later inspections of the unit
    -- (same DefectID); vPSInspectionDefectStatus counts it once.
    CREATE INDEX IX_PSInspectionDefect_DefectID ON dbo.PSInspectionDefect (DefectID);
END
GO

IF OBJECT_ID('dbo.PSInspectionRepair', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PSInspectionRepair (
        InspectionID            varchar(50)     NOT NULL,
        DefectID                varchar(50)     NOT NULL,
        Seq                     int             NOT NULL,       -- order in repairHistory, from 1
        RepairType              varchar(30)     NULL,           -- repaired / annotationAdded / assetChanged / statusChanged
        Status                  varchar(30)     NULL,           -- repaired / notRepaired / maintenanceInProgress / ...
        Comment                 nvarchar(1000)  NULL,
        UpdatedAtUTC            datetime2(3)    NULL,
        UpdatedAtLocal          datetime2(3)    NULL,
        UpdatedBy               nvarchar(100)   NULL,
        UserName                nvarchar(100)   NULL,
        UserRole                varchar(30)     NULL,           -- fleetManager / driver / maintenanceService
        IsThirdPartyUpdate      bit             NULL,
        RepairOrder             nvarchar(50)    NULL,
        CONSTRAINT PK_PSInspectionRepair PRIMARY KEY (InspectionID, DefectID, Seq)
    );
END
GO

-- ps_svc: load the parsed tables and mark raw rows as processed
-- DELETE: an Update event replaces the stored inspection (delete + insert in one transaction)
GRANT SELECT, INSERT, DELETE ON dbo.PSInspection       TO [ps_svc];
GRANT SELECT, INSERT, DELETE ON dbo.PSInspectionDefect TO [ps_svc];
GRANT SELECT, INSERT, DELETE ON dbo.PSInspectionRepair TO [ps_svc];
GRANT UPDATE ON dbo.PSRawMessage (Processed)   TO [ps_svc];
GO

-- Reports read these: report_ro (portal / Intranet) and reporting_svc, where they exist in DBA
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.PSInspection TO [report_ro]; GRANT SELECT ON dbo.PSInspectionDefect TO [report_ro]; GRANT SELECT ON dbo.PSInspectionRepair TO [report_ro];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
    EXEC (N'GRANT SELECT ON dbo.PSInspection TO [reporting_svc]; GRANT SELECT ON dbo.PSInspectionDefect TO [reporting_svc]; GRANT SELECT ON dbo.PSInspectionRepair TO [reporting_svc];');
GO

SELECT name, create_date FROM sys.tables
WHERE name IN ('PSInspection', 'PSInspectionDefect', 'PSInspectionRepair');
GO
