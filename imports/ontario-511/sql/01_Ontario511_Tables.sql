/*
    01_Ontario511_Tables.sql   (2026-11-09)   Run on CnySQL1 in DBA as an admin. Safe to re-run:
    tables are only created if missing (never drops data).

    Ontario 511 (Ministry of Transportation) data, loaded by on511_loader.py (Task 28) on the
    Debian server from the 511on.ca developer API:
      dbo.Ontario511Event                 one row per event ID (incidents, closures, roadwork), current
                                          state; FirstSeenAt / LastSeenAt / ClearedAt (dropped out of the feed)
      dbo.Ontario511EventHistory          a row when an event appears, changes (LastUpdated), clears or comes back
      dbo.Ontario511EventPoint            the event's line (decoded polyline, filled in every ~1 km) or its
                                          point(s): for "events near a position / a route" lookups
      dbo.Ontario511RoadCondition         one row per road segment (RoadwayName + LocationDescription)
      dbo.Ontario511RoadConditionHistory  a row when a segment's condition / visibility / drifting changes
      dbo.Ontario511RoadConditionPoint    the segment's line (every ~2 km)
      dbo.Ontario511SeasonalLoad          reference lists, replaced on each load
      dbo.Ontario511InspectionStation
      dbo.Ontario511TruckRestArea
      dbo.Ontario511Feed                  per feed: last attempt / success, rows, status (staleness)
      dbo.Ontario511*Stage                the loader's staging tables (emptied every run)
    Times from 511 (Unix) are stored as Eastern local time (...At) plus LastUpdatedUnix.
    FirstSeenAt / LastSeenAt / ClearedAt are CnySQL1's clock.
*/
USE [DBA];
GO

/* ---- Events ------------------------------------------------------------------- */
IF OBJECT_ID('dbo.Ontario511Event', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.Ontario511Event (
        EventID             int             NOT NULL CONSTRAINT PK_Ontario511Event PRIMARY KEY,   -- 511 "ID"
        SourceId            nvarchar(100)   NULL,
        Organization        nvarchar(100)   NULL,
        RoadwayName         nvarchar(200)   NULL,
        DirectionOfTravel   nvarchar(50)    NULL,
        Description         nvarchar(max)   NULL,
        ReportedAt          datetime        NULL,
        LastUpdatedAt       datetime        NULL,
        LastUpdatedUnix     bigint          NULL,
        StartAt             datetime        NULL,
        PlannedEndAt        datetime        NULL,
        LanesAffected       nvarchar(400)   NULL,
        Latitude            decimal(9, 6)   NULL,
        Longitude           decimal(9, 6)   NULL,
        LatitudeSecondary   decimal(9, 6)   NULL,
        LongitudeSecondary  decimal(9, 6)   NULL,
        EventType           nvarchar(50)    NULL,       -- roadwork / closures / accidentsAndIncidents
        EventSubType        nvarchar(200)   NULL,
        IsFullClosure       bit             NULL,
        Severity            nvarchar(50)    NULL,
        Comment             nvarchar(max)   NULL,
        EncodedPolyline     varchar(max)    NULL,       -- as received (several parts joined with |)
        PolylineHash        char(40)        NULL,       -- loader's hash of the geometry (points re-sent only when it changes)
        RestrWidthFt        decimal(9, 2)   NULL,
        RestrHeightFt       decimal(9, 2)   NULL,
        RestrLengthFt       decimal(9, 2)   NULL,
        RestrWeightTons     decimal(9, 2)   NULL,
        RestrSpeedMph       decimal(9, 2)   NULL,
        Recurrence          nvarchar(max)   NULL,
        RecurrenceSchedules nvarchar(max)   NULL,
        LinkId              nvarchar(100)   NULL,
        Impact              nvarchar(400)   NULL,
        MinLat              decimal(9, 6)   NULL,       -- bounding box of all the event's points
        MaxLat              decimal(9, 6)   NULL,
        MinLon              decimal(9, 6)   NULL,
        MaxLon              decimal(9, 6)   NULL,
        PointCount          int             NULL,
        FirstSeenAt         datetime        NOT NULL,
        LastSeenAt          datetime        NOT NULL,
        ClearedAt           datetime        NULL        -- set when it drops out of the feed; NULL again if it comes back
    );
    CREATE INDEX IX_Ontario511Event_Active ON dbo.Ontario511Event (ClearedAt, MinLat, MaxLat)
        INCLUDE (MinLon, MaxLon, StartAt, PlannedEndAt, EventType, IsFullClosure);
    CREATE INDEX IX_Ontario511Event_Seen ON dbo.Ontario511Event (LastSeenAt);
END
GO

IF OBJECT_ID('dbo.Ontario511EventHistory', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.Ontario511EventHistory (
        HistoryID           int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_Ontario511EventHistory PRIMARY KEY,
        EventID             int             NOT NULL,
        RecordedAt          datetime        NOT NULL,
        ChangeType          varchar(12)     NOT NULL,   -- New / Updated / Cleared / Reappeared
        LastUpdatedAt       datetime        NULL,
        LastUpdatedUnix     bigint          NULL,
        RoadwayName         nvarchar(200)   NULL,
        DirectionOfTravel   nvarchar(50)    NULL,
        EventType           nvarchar(50)    NULL,
        Description         nvarchar(max)   NULL,
        LanesAffected       nvarchar(400)   NULL,
        IsFullClosure       bit             NULL,
        Severity            nvarchar(50)    NULL,
        StartAt             datetime        NULL,
        PlannedEndAt        datetime        NULL,
        RestrWidthFt        decimal(9, 2)   NULL,
        RestrHeightFt       decimal(9, 2)   NULL,
        RestrLengthFt       decimal(9, 2)   NULL,
        RestrWeightTons     decimal(9, 2)   NULL,
        RestrSpeedMph       decimal(9, 2)   NULL,
        Latitude            decimal(9, 6)   NULL,
        Longitude           decimal(9, 6)   NULL
    );
    CREATE INDEX IX_Ontario511EventHistory_Event ON dbo.Ontario511EventHistory (EventID, RecordedAt);
    CREATE INDEX IX_Ontario511EventHistory_Recorded ON dbo.Ontario511EventHistory (RecordedAt);
END
GO

IF OBJECT_ID('dbo.Ontario511EventPoint', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.Ontario511EventPoint (
        EventID             int             NOT NULL,
        Seq                 int             NOT NULL,
        Latitude            decimal(9, 6)   NOT NULL,
        Longitude           decimal(9, 6)   NOT NULL,
        CONSTRAINT PK_Ontario511EventPoint PRIMARY KEY (EventID, Seq)
    );
    CREATE INDEX IX_Ontario511EventPoint_LatLon ON dbo.Ontario511EventPoint (Latitude, Longitude) INCLUDE (EventID);
END
GO

/* ---- Road conditions -------------------------------------------------------- */
IF OBJECT_ID('dbo.Ontario511RoadCondition', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.Ontario511RoadCondition (
        RoadConditionID     int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_Ontario511RoadCondition PRIMARY KEY,
        RoadwayName         nvarchar(50)    NOT NULL,   -- "401", "17"
        LocationDescription nvarchar(300)   NOT NULL,   -- "Hwy 62 to Hwy 37"
        Region              nvarchar(50)    NULL,
        Condition           nvarchar(1000)  NULL,       -- the list joined with "; " (e.g. "Partly snow covered; Slippery")
        Visibility          nvarchar(100)   NULL,
        Drifting            nvarchar(50)    NULL,
        EncodedPolyline     varchar(max)    NULL,
        PolylineHash        char(40)        NULL,
        LastUpdatedAt       datetime        NULL,
        LastUpdatedUnix     bigint          NULL,
        MinLat              decimal(9, 6)   NULL,
        MaxLat              decimal(9, 6)   NULL,
        MinLon              decimal(9, 6)   NULL,
        MaxLon              decimal(9, 6)   NULL,
        PointCount          int             NULL,
        FirstSeenAt         datetime        NOT NULL,
        LastSeenAt          datetime        NOT NULL,
        ClearedAt           datetime        NULL,
        CONSTRAINT UQ_Ontario511RoadCondition UNIQUE (RoadwayName, LocationDescription)
    );
END
GO

IF OBJECT_ID('dbo.Ontario511RoadConditionHistory', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.Ontario511RoadConditionHistory (
        HistoryID           int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_Ontario511RoadConditionHistory PRIMARY KEY,
        RoadConditionID     int             NOT NULL,
        RecordedAt          datetime        NOT NULL,
        ChangeType          varchar(12)     NOT NULL,   -- New / Changed / Cleared / Reappeared
        Condition           nvarchar(1000)  NULL,
        Visibility          nvarchar(100)   NULL,
        Drifting            nvarchar(50)    NULL,
        LastUpdatedAt       datetime        NULL
    );
    CREATE INDEX IX_Ontario511RoadConditionHistory_Seg ON dbo.Ontario511RoadConditionHistory (RoadConditionID, RecordedAt);
    CREATE INDEX IX_Ontario511RoadConditionHistory_Recorded ON dbo.Ontario511RoadConditionHistory (RecordedAt);
END
GO

IF OBJECT_ID('dbo.Ontario511RoadConditionPoint', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.Ontario511RoadConditionPoint (
        RoadConditionID     int             NOT NULL,
        Seq                 int             NOT NULL,
        Latitude            decimal(9, 6)   NOT NULL,
        Longitude           decimal(9, 6)   NOT NULL,
        CONSTRAINT PK_Ontario511RoadConditionPoint PRIMARY KEY (RoadConditionID, Seq)
    );
    CREATE INDEX IX_Ontario511RoadConditionPoint_LatLon ON dbo.Ontario511RoadConditionPoint (Latitude, Longitude) INCLUDE (RoadConditionID);
END
GO

/* ---- Reference lists (replaced on each load) ---------------------------------- */
IF OBJECT_ID('dbo.Ontario511SeasonalLoad', 'U') IS NULL
    CREATE TABLE dbo.Ontario511SeasonalLoad (
        SeasonalLoadID      int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_Ontario511SeasonalLoad PRIMARY KEY,
        SegmentName         nvarchar(200)   NULL,
        RouteDescription    nvarchar(1000)  NULL,
        Status              nvarchar(100)   NULL,
        StatusDate          date            NULL,       -- "Date": start of the restriction
        StatusDateText      nvarchar(50)    NULL,       -- as received
        Latitude            decimal(9, 6)   NULL,
        Longitude           decimal(9, 6)   NULL,
        LoadedAt            datetime        NOT NULL
    );
GO
IF OBJECT_ID('dbo.Ontario511InspectionStation', 'U') IS NULL
    CREATE TABLE dbo.Ontario511InspectionStation (
        StationID           int             NOT NULL CONSTRAINT PK_Ontario511InspectionStation PRIMARY KEY,
        Name                nvarchar(200)   NULL,
        Highway             nvarchar(100)   NULL,
        Direction           nvarchar(50)    NULL,
        Location            nvarchar(400)   NULL,
        ContactInformation  nvarchar(400)   NULL,
        Region              nvarchar(50)    NULL,
        Latitude            decimal(9, 6)   NULL,
        Longitude           decimal(9, 6)   NULL,
        LoadedAt            datetime        NOT NULL
    );
GO
IF OBJECT_ID('dbo.Ontario511TruckRestArea', 'U') IS NULL
    CREATE TABLE dbo.Ontario511TruckRestArea (
        RestAreaID          int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_Ontario511TruckRestArea PRIMARY KEY,
        Name                nvarchar(200)   NULL,
        Roadway             nvarchar(100)   NULL,
        Direction           nvarchar(50)    NULL,
        Location            nvarchar(400)   NULL,
        Type                nvarchar(100)   NULL,
        Status              nvarchar(100)   NULL,
        OpenHours           nvarchar(200)   NULL,       -- "Open"
        TruckParking        nvarchar(50)    NULL,
        Lavatory            nvarchar(50)    NULL,
        Accessible          nvarchar(50)    NULL,
        FoodServices        nvarchar(50)    NULL,
        Fuel                nvarchar(50)    NULL,
        Region              nvarchar(50)    NULL,
        Comments            nvarchar(1000)  NULL,
        Latitude            decimal(9, 6)   NULL,
        Longitude           decimal(9, 6)   NULL,
        LoadedAt            datetime        NOT NULL
    );
GO

/* ---- Feed status --------------------------------------------------------------- */
IF OBJECT_ID('dbo.Ontario511Feed', 'U') IS NULL
    CREATE TABLE dbo.Ontario511Feed (
        Feed                varchar(30)     NOT NULL CONSTRAINT PK_Ontario511Feed PRIMARY KEY,  -- event, roadconditions, seasonalloads ...
        ExpectedEveryMin    int             NULL,
        LastAttemptAt       datetime        NULL,
        LastSuccessAt       datetime        NULL,
        LastRows            int             NULL,
        LastStatus          varchar(10)     NULL,       -- OK / WARNING / FAILED
        LastMessage         nvarchar(1000)  NULL
    );
GO

/* ---- Staging (the loader empties and fills these every run) ------------------- */
IF OBJECT_ID('dbo.Ontario511EventStage', 'U') IS NULL
    CREATE TABLE dbo.Ontario511EventStage (
        EventID int NOT NULL PRIMARY KEY, SourceId nvarchar(100), Organization nvarchar(100), RoadwayName nvarchar(200),
        DirectionOfTravel nvarchar(50), Description nvarchar(max), ReportedAt datetime, LastUpdatedAt datetime,
        LastUpdatedUnix bigint, StartAt datetime, PlannedEndAt datetime, LanesAffected nvarchar(400),
        Latitude decimal(9, 6), Longitude decimal(9, 6), LatitudeSecondary decimal(9, 6), LongitudeSecondary decimal(9, 6),
        EventType nvarchar(50), EventSubType nvarchar(200), IsFullClosure bit, Severity nvarchar(50), Comment nvarchar(max),
        EncodedPolyline varchar(max), PolylineHash char(40), RestrWidthFt decimal(9, 2), RestrHeightFt decimal(9, 2),
        RestrLengthFt decimal(9, 2), RestrWeightTons decimal(9, 2), RestrSpeedMph decimal(9, 2), Recurrence nvarchar(max),
        RecurrenceSchedules nvarchar(max), LinkId nvarchar(100), Impact nvarchar(400),
        MinLat decimal(9, 6), MaxLat decimal(9, 6), MinLon decimal(9, 6), MaxLon decimal(9, 6), PointCount int
    );
GO
IF OBJECT_ID('dbo.Ontario511EventPointStage', 'U') IS NULL
    CREATE TABLE dbo.Ontario511EventPointStage (
        EventID int NOT NULL, Seq int NOT NULL, Latitude decimal(9, 6) NOT NULL, Longitude decimal(9, 6) NOT NULL,
        PRIMARY KEY (EventID, Seq)
    );
GO
IF OBJECT_ID('dbo.Ontario511RoadConditionStage', 'U') IS NULL
    CREATE TABLE dbo.Ontario511RoadConditionStage (
        RoadwayName nvarchar(50) NOT NULL, LocationDescription nvarchar(300) NOT NULL, Region nvarchar(50),
        Condition nvarchar(1000), Visibility nvarchar(100), Drifting nvarchar(50), EncodedPolyline varchar(max),
        PolylineHash char(40), LastUpdatedAt datetime, LastUpdatedUnix bigint,
        MinLat decimal(9, 6), MaxLat decimal(9, 6), MinLon decimal(9, 6), MaxLon decimal(9, 6), PointCount int,
        PRIMARY KEY (RoadwayName, LocationDescription)
    );
GO
IF OBJECT_ID('dbo.Ontario511RoadConditionPointStage', 'U') IS NULL
    CREATE TABLE dbo.Ontario511RoadConditionPointStage (
        RoadwayName nvarchar(50) NOT NULL, LocationDescription nvarchar(300) NOT NULL, Seq int NOT NULL,
        Latitude decimal(9, 6) NOT NULL, Longitude decimal(9, 6) NOT NULL,
        PRIMARY KEY (RoadwayName, LocationDescription, Seq)
    );
GO

SELECT name, create_date FROM sys.tables WHERE name LIKE 'Ontario511%' ORDER BY name;
GO
