/*
    06_Ontario511_Alerts_Construction_Cameras_ServiceCentres.sql   (2026-11-09)
    Run on CnySQL1 in DBA as an admin, after 01-05. Safe to re-run.

    Four more 511 feeds (loaded by on511_loader.py):
      alerts                every 10 min  dbo.Ontario511Alert          current state + FirstSeen / LastSeen / Cleared
      constructionprojects  every 60 min  dbo.Ontario511Construction   current state + seen / cleared,
                                          dbo.Ontario511ConstructionPoint (line every ~1 km)
      cameras               daily         dbo.Ontario511Camera, dbo.Ontario511CameraView   (replaced)
      servicecentres        weekly        dbo.Ontario511ServiceCentre                      (replaced)
    Views / functions for the pages:
      dbo.vOntario511AlertActive, dbo.vOntario511ConstructionActive, dbo.vOntario511Camera
      dbo.fn_Ontario511ConstructionNear(@Lat, @Lon, @Km), dbo.fn_Ontario511ConstructionNearLine(@Lat1, @Lon1, @Lat2, @Lon2, @Km)
      dbo.fn_Ontario511CamerasNear(@Lat, @Lon, @Km)
    Also: usp_Ontario511Purge now purges cleared alerts and construction projects too; read grants.
    Then run 04 again (the loader login's grants).
*/
USE [DBA];
GO

/* ---- Alerts ------------------------------------------------------------------------- */
IF OBJECT_ID('dbo.Ontario511Alert', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.Ontario511Alert (
        AlertID             int             NOT NULL CONSTRAINT PK_Ontario511Alert PRIMARY KEY,
        Message             nvarchar(max)   NULL,
        Notes               nvarchar(max)   NULL,
        StartAt             datetime        NULL,
        EndAt               datetime        NULL,
        LastUpdatedAt       datetime        NULL,
        LastUpdatedUnix     bigint          NULL,
        Regions             nvarchar(200)   NULL,       -- joined with ", " (Central, Eastern, ...)
        HighImportance      bit             NULL,
        SendNotification    bit             NULL,
        FirstSeenAt         datetime        NOT NULL,
        LastSeenAt          datetime        NOT NULL,
        ClearedAt           datetime        NULL
    );
    CREATE INDEX IX_Ontario511Alert_Active ON dbo.Ontario511Alert (ClearedAt, EndAt);
END
GO
IF OBJECT_ID('dbo.Ontario511AlertStage', 'U') IS NULL
    CREATE TABLE dbo.Ontario511AlertStage (
        AlertID int NOT NULL PRIMARY KEY, Message nvarchar(max), Notes nvarchar(max), StartAt datetime, EndAt datetime,
        LastUpdatedAt datetime, LastUpdatedUnix bigint, Regions nvarchar(200), HighImportance bit, SendNotification bit
    );
GO

/* ---- Construction projects ---------------------------------------------------------- */
IF OBJECT_ID('dbo.Ontario511Construction', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.Ontario511Construction (
        ProjectID           int             NOT NULL CONSTRAINT PK_Ontario511Construction PRIMARY KEY,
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
        EventType           nvarchar(50)    NULL,
        IsFullClosure       bit             NULL,
        Comment             nvarchar(max)   NULL,
        EncodedPolyline     varchar(max)    NULL,
        PolylineHash        char(40)        NULL,
        Recurrence          nvarchar(max)   NULL,
        RecurrenceSchedules nvarchar(max)   NULL,
        LinkId              nvarchar(100)   NULL,
        MinLat              decimal(9, 6)   NULL,
        MaxLat              decimal(9, 6)   NULL,
        MinLon              decimal(9, 6)   NULL,
        MaxLon              decimal(9, 6)   NULL,
        PointCount          int             NULL,
        FirstSeenAt         datetime        NOT NULL,
        LastSeenAt          datetime        NOT NULL,
        ClearedAt           datetime        NULL
    );
    CREATE INDEX IX_Ontario511Construction_Active ON dbo.Ontario511Construction (ClearedAt, MinLat, MaxLat)
        INCLUDE (MinLon, MaxLon, StartAt, PlannedEndAt, IsFullClosure);
END
GO
IF OBJECT_ID('dbo.Ontario511ConstructionPoint', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.Ontario511ConstructionPoint (
        ProjectID int NOT NULL, Seq int NOT NULL, Latitude decimal(9, 6) NOT NULL, Longitude decimal(9, 6) NOT NULL,
        CONSTRAINT PK_Ontario511ConstructionPoint PRIMARY KEY (ProjectID, Seq)
    );
    CREATE INDEX IX_Ontario511ConstructionPoint_LatLon ON dbo.Ontario511ConstructionPoint (Latitude, Longitude) INCLUDE (ProjectID);
END
GO
IF OBJECT_ID('dbo.Ontario511ConstructionStage', 'U') IS NULL
    CREATE TABLE dbo.Ontario511ConstructionStage (
        ProjectID int NOT NULL PRIMARY KEY, SourceId nvarchar(100), Organization nvarchar(100), RoadwayName nvarchar(200),
        DirectionOfTravel nvarchar(50), Description nvarchar(max), ReportedAt datetime, LastUpdatedAt datetime,
        LastUpdatedUnix bigint, StartAt datetime, PlannedEndAt datetime, LanesAffected nvarchar(400),
        Latitude decimal(9, 6), Longitude decimal(9, 6), LatitudeSecondary decimal(9, 6), LongitudeSecondary decimal(9, 6),
        EventType nvarchar(50), IsFullClosure bit, Comment nvarchar(max), EncodedPolyline varchar(max), PolylineHash char(40),
        Recurrence nvarchar(max), RecurrenceSchedules nvarchar(max), LinkId nvarchar(100),
        MinLat decimal(9, 6), MaxLat decimal(9, 6), MinLon decimal(9, 6), MaxLon decimal(9, 6), PointCount int
    );
GO
IF OBJECT_ID('dbo.Ontario511ConstructionPointStage', 'U') IS NULL
    CREATE TABLE dbo.Ontario511ConstructionPointStage (
        ProjectID int NOT NULL, Seq int NOT NULL, Latitude decimal(9, 6) NOT NULL, Longitude decimal(9, 6) NOT NULL,
        PRIMARY KEY (ProjectID, Seq)
    );
GO

/* ---- Cameras, service centres (replaced on each load) ------------------------------- */
IF OBJECT_ID('dbo.Ontario511Camera', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.Ontario511Camera (
        CameraID            int             NOT NULL CONSTRAINT PK_Ontario511Camera PRIMARY KEY,
        Source              nvarchar(100)   NULL,
        SourceId            nvarchar(100)   NULL,
        Roadway             nvarchar(200)   NULL,
        Direction           nvarchar(50)    NULL,
        Location            nvarchar(400)   NULL,
        SortOrder           int             NULL,
        Latitude            decimal(9, 6)   NULL,
        Longitude           decimal(9, 6)   NULL,
        LoadedAt            datetime        NOT NULL
    );
    CREATE INDEX IX_Ontario511Camera_LatLon ON dbo.Ontario511Camera (Latitude, Longitude);
END
GO
IF OBJECT_ID('dbo.Ontario511CameraView', 'U') IS NULL
    CREATE TABLE dbo.Ontario511CameraView (
        CameraID            int             NOT NULL,
        ViewID              int             NOT NULL,
        Url                 nvarchar(1000)  NULL,       -- image / page link on 511on.ca
        Status              nvarchar(50)    NULL,       -- Enabled / Disabled
        Description         nvarchar(400)   NULL,
        LoadedAt            datetime        NOT NULL,
        CONSTRAINT PK_Ontario511CameraView PRIMARY KEY (CameraID, ViewID)
    );
GO
IF OBJECT_ID('dbo.Ontario511ServiceCentre', 'U') IS NULL
    CREATE TABLE dbo.Ontario511ServiceCentre (
        ServiceCentreID     int             NOT NULL CONSTRAINT PK_Ontario511ServiceCentre PRIMARY KEY,   -- can be negative
        Name                nvarchar(200)   NULL,
        Title               nvarchar(200)   NULL,
        Roadway             nvarchar(100)   NULL,
        CommercialParking   nvarchar(50)    NULL,       -- spaces (text in the feed)
        AccessVia           nvarchar(400)   NULL,
        FoodServices        nvarchar(1000)  NULL,
        Amenities           nvarchar(1000)  NULL,
        FuelProvider        nvarchar(400)   NULL,
        Website             nvarchar(400)   NULL,
        Region              nvarchar(50)    NULL,
        Latitude            decimal(9, 6)   NULL,
        Longitude           decimal(9, 6)   NULL,
        LoadedAt            datetime        NOT NULL
    );
GO

/* ---- Apply procedures ----------------------------------------------------------------- */
IF OBJECT_ID('dbo.usp_Ontario511ApplyAlerts', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_Ontario511ApplyAlerts;
GO
CREATE PROCEDURE dbo.usp_Ontario511ApplyAlerts
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Now datetime = GETDATE(), @New int, @Upd int, @Cleared int;

    SELECT @Upd = COUNT(*) FROM dbo.Ontario511AlertStage S JOIN dbo.Ontario511Alert A ON A.AlertID = S.AlertID
    WHERE A.ClearedAt IS NOT NULL OR ISNULL(A.LastUpdatedUnix, -1) <> ISNULL(S.LastUpdatedUnix, -1)
       OR ISNULL(A.Message, N'') <> ISNULL(S.Message, N'');

    UPDATE A SET Message = S.Message, Notes = S.Notes, StartAt = S.StartAt, EndAt = S.EndAt, LastUpdatedAt = S.LastUpdatedAt,
        LastUpdatedUnix = S.LastUpdatedUnix, Regions = S.Regions, HighImportance = S.HighImportance,
        SendNotification = S.SendNotification, LastSeenAt = @Now, ClearedAt = NULL
    FROM dbo.Ontario511Alert A JOIN dbo.Ontario511AlertStage S ON S.AlertID = A.AlertID;

    INSERT INTO dbo.Ontario511Alert (AlertID, Message, Notes, StartAt, EndAt, LastUpdatedAt, LastUpdatedUnix, Regions,
        HighImportance, SendNotification, FirstSeenAt, LastSeenAt, ClearedAt)
    SELECT S.AlertID, S.Message, S.Notes, S.StartAt, S.EndAt, S.LastUpdatedAt, S.LastUpdatedUnix, S.Regions,
           S.HighImportance, S.SendNotification, @Now, @Now, NULL
    FROM dbo.Ontario511AlertStage S
    WHERE NOT EXISTS (SELECT 1 FROM dbo.Ontario511Alert A WHERE A.AlertID = S.AlertID);
    SET @New = @@ROWCOUNT;

    UPDATE A SET ClearedAt = @Now
    FROM dbo.Ontario511Alert A
    WHERE A.ClearedAt IS NULL AND NOT EXISTS (SELECT 1 FROM dbo.Ontario511AlertStage S WHERE S.AlertID = A.AlertID);
    SET @Cleared = @@ROWCOUNT;

    SELECT @New AS NewAlerts, @Upd AS UpdatedAlerts, @Cleared AS Cleared,
           (SELECT COUNT(*) FROM dbo.Ontario511Alert WHERE ClearedAt IS NULL) AS InFeed;
END
GO

IF OBJECT_ID('dbo.usp_Ontario511ApplyConstruction', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_Ontario511ApplyConstruction;
GO
CREATE PROCEDURE dbo.usp_Ontario511ApplyConstruction
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Now datetime = GETDATE(), @New int, @Upd int, @Cleared int;

    SELECT @Upd = COUNT(*) FROM dbo.Ontario511ConstructionStage S JOIN dbo.Ontario511Construction C ON C.ProjectID = S.ProjectID
    WHERE C.ClearedAt IS NOT NULL OR ISNULL(C.LastUpdatedUnix, -1) <> ISNULL(S.LastUpdatedUnix, -1);

    UPDATE C SET SourceId = S.SourceId, Organization = S.Organization, RoadwayName = S.RoadwayName,
        DirectionOfTravel = S.DirectionOfTravel, Description = S.Description, ReportedAt = S.ReportedAt,
        LastUpdatedAt = S.LastUpdatedAt, LastUpdatedUnix = S.LastUpdatedUnix, StartAt = S.StartAt, PlannedEndAt = S.PlannedEndAt,
        LanesAffected = S.LanesAffected, Latitude = S.Latitude, Longitude = S.Longitude, LatitudeSecondary = S.LatitudeSecondary,
        LongitudeSecondary = S.LongitudeSecondary, EventType = S.EventType, IsFullClosure = S.IsFullClosure, Comment = S.Comment,
        EncodedPolyline = S.EncodedPolyline, PolylineHash = S.PolylineHash, Recurrence = S.Recurrence,
        RecurrenceSchedules = S.RecurrenceSchedules, LinkId = S.LinkId, MinLat = S.MinLat, MaxLat = S.MaxLat,
        MinLon = S.MinLon, MaxLon = S.MaxLon, PointCount = S.PointCount, LastSeenAt = @Now, ClearedAt = NULL
    FROM dbo.Ontario511Construction C JOIN dbo.Ontario511ConstructionStage S ON S.ProjectID = C.ProjectID;

    INSERT INTO dbo.Ontario511Construction (ProjectID, SourceId, Organization, RoadwayName, DirectionOfTravel, Description,
        ReportedAt, LastUpdatedAt, LastUpdatedUnix, StartAt, PlannedEndAt, LanesAffected, Latitude, Longitude, LatitudeSecondary,
        LongitudeSecondary, EventType, IsFullClosure, Comment, EncodedPolyline, PolylineHash, Recurrence, RecurrenceSchedules,
        LinkId, MinLat, MaxLat, MinLon, MaxLon, PointCount, FirstSeenAt, LastSeenAt, ClearedAt)
    SELECT S.ProjectID, S.SourceId, S.Organization, S.RoadwayName, S.DirectionOfTravel, S.Description, S.ReportedAt,
        S.LastUpdatedAt, S.LastUpdatedUnix, S.StartAt, S.PlannedEndAt, S.LanesAffected, S.Latitude, S.Longitude,
        S.LatitudeSecondary, S.LongitudeSecondary, S.EventType, S.IsFullClosure, S.Comment, S.EncodedPolyline, S.PolylineHash,
        S.Recurrence, S.RecurrenceSchedules, S.LinkId, S.MinLat, S.MaxLat, S.MinLon, S.MaxLon, S.PointCount, @Now, @Now, NULL
    FROM dbo.Ontario511ConstructionStage S
    WHERE NOT EXISTS (SELECT 1 FROM dbo.Ontario511Construction C WHERE C.ProjectID = S.ProjectID);
    SET @New = @@ROWCOUNT;

    UPDATE C SET ClearedAt = @Now
    FROM dbo.Ontario511Construction C
    WHERE C.ClearedAt IS NULL AND NOT EXISTS (SELECT 1 FROM dbo.Ontario511ConstructionStage S WHERE S.ProjectID = C.ProjectID);
    SET @Cleared = @@ROWCOUNT;

    DELETE P FROM dbo.Ontario511ConstructionPoint P
    WHERE P.ProjectID IN (SELECT DISTINCT ProjectID FROM dbo.Ontario511ConstructionPointStage);
    INSERT INTO dbo.Ontario511ConstructionPoint (ProjectID, Seq, Latitude, Longitude)
    SELECT ProjectID, Seq, Latitude, Longitude FROM dbo.Ontario511ConstructionPointStage;

    SELECT @New AS NewProjects, @Upd AS UpdatedProjects, @Cleared AS Cleared,
           (SELECT COUNT(*) FROM dbo.Ontario511Construction WHERE ClearedAt IS NULL) AS InFeed,
           (SELECT COUNT(DISTINCT ProjectID) FROM dbo.Ontario511ConstructionPointStage) AS ReShaped;
END
GO

-- Purge: as in 02, plus cleared alerts and construction projects
IF OBJECT_ID('dbo.usp_Ontario511Purge', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_Ontario511Purge;
GO
CREATE PROCEDURE dbo.usp_Ontario511Purge
    @Years int = 3
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Cut datetime = DATEADD(year, -@Years, GETDATE());
    DECLARE @E int, @EH int, @R int, @RH int, @A int, @C int;

    DELETE P FROM dbo.Ontario511EventPoint P JOIN dbo.Ontario511Event E ON E.EventID = P.EventID WHERE E.ClearedAt < @Cut;
    DELETE FROM dbo.Ontario511Event WHERE ClearedAt < @Cut;
    SET @E = @@ROWCOUNT;
    DELETE FROM dbo.Ontario511EventHistory WHERE RecordedAt < @Cut;
    SET @EH = @@ROWCOUNT;
    DELETE P FROM dbo.Ontario511RoadConditionPoint P JOIN dbo.Ontario511RoadCondition R ON R.RoadConditionID = P.RoadConditionID WHERE R.ClearedAt < @Cut;
    DELETE H FROM dbo.Ontario511RoadConditionHistory H JOIN dbo.Ontario511RoadCondition R ON R.RoadConditionID = H.RoadConditionID WHERE R.ClearedAt < @Cut;
    DELETE FROM dbo.Ontario511RoadCondition WHERE ClearedAt < @Cut;
    SET @R = @@ROWCOUNT;
    DELETE FROM dbo.Ontario511RoadConditionHistory WHERE RecordedAt < @Cut;
    SET @RH = @@ROWCOUNT;
    DELETE FROM dbo.Ontario511Alert WHERE ClearedAt < @Cut;
    SET @A = @@ROWCOUNT;
    DELETE P FROM dbo.Ontario511ConstructionPoint P JOIN dbo.Ontario511Construction C ON C.ProjectID = P.ProjectID WHERE C.ClearedAt < @Cut;
    DELETE FROM dbo.Ontario511Construction WHERE ClearedAt < @Cut;
    SET @C = @@ROWCOUNT;

    SELECT @E AS EventsRemoved, @EH AS EventHistoryRemoved, @R AS SegmentsRemoved, @RH AS SegmentHistoryRemoved,
           @A AS AlertsRemoved, @C AS ProjectsRemoved;
END
GO

/* ---- Views ------------------------------------------------------------------------------ */
IF OBJECT_ID('dbo.vOntario511AlertActive', 'V') IS NOT NULL DROP VIEW dbo.vOntario511AlertActive;
GO
CREATE VIEW dbo.vOntario511AlertActive
AS
SELECT A.AlertID, A.Message, A.Notes, A.StartAt, A.EndAt, A.LastUpdatedAt, A.Regions, A.HighImportance, A.SendNotification,
       CAST(CASE WHEN A.StartAt IS NULL OR A.StartAt <= GETDATE() THEN 1 ELSE 0 END AS bit) AS IsCurrent,
       A.FirstSeenAt, A.LastSeenAt
FROM dbo.Ontario511Alert A
WHERE A.ClearedAt IS NULL AND (A.EndAt IS NULL OR A.EndAt > GETDATE());
GO

IF OBJECT_ID('dbo.vOntario511ConstructionActive', 'V') IS NOT NULL DROP VIEW dbo.vOntario511ConstructionActive;
GO
CREATE VIEW dbo.vOntario511ConstructionActive
AS
SELECT C.ProjectID, C.RoadwayName, C.DirectionOfTravel, C.Description, C.LanesAffected, C.IsFullClosure, C.EventType,
       C.Comment, C.StartAt, C.PlannedEndAt, C.LastUpdatedAt, C.ReportedAt,
       CAST(CASE WHEN C.StartAt IS NULL OR C.StartAt <= GETDATE() THEN 1 ELSE 0 END AS bit) AS IsCurrent,
       C.Recurrence, C.RecurrenceSchedules, C.Latitude, C.Longitude, C.LatitudeSecondary, C.LongitudeSecondary,
       C.EncodedPolyline, C.MinLat, C.MaxLat, C.MinLon, C.MaxLon, C.PointCount, C.Organization, C.SourceId,
       C.FirstSeenAt, C.LastSeenAt
FROM dbo.Ontario511Construction C
WHERE C.ClearedAt IS NULL AND (C.PlannedEndAt IS NULL OR C.PlannedEndAt > GETDATE());
GO

IF OBJECT_ID('dbo.vOntario511Camera', 'V') IS NOT NULL DROP VIEW dbo.vOntario511Camera;
GO
CREATE VIEW dbo.vOntario511Camera      -- one row per camera view
AS
SELECT C.CameraID, C.Roadway, C.Direction, C.Location, C.Latitude, C.Longitude, C.SortOrder, C.Source, C.SourceId,
       V.ViewID, V.Url, V.Status, V.Description, C.LoadedAt
FROM dbo.Ontario511Camera C
LEFT JOIN dbo.Ontario511CameraView V ON V.CameraID = C.CameraID;
GO

/* ---- Functions ---------------------------------------------------------------------------- */
IF OBJECT_ID('dbo.fn_Ontario511ConstructionNear', 'IF') IS NOT NULL DROP FUNCTION dbo.fn_Ontario511ConstructionNear;
GO
CREATE FUNCTION dbo.fn_Ontario511ConstructionNear (@Lat float, @Lon float, @Km float)
RETURNS TABLE
AS
RETURN
    SELECT P.ProjectID, CAST(MIN(D.Km) AS decimal(9, 2)) AS DistanceKm
    FROM dbo.Ontario511ConstructionPoint P
    JOIN dbo.Ontario511Construction C ON C.ProjectID = P.ProjectID
    CROSS APPLY (SELECT 111.2 * SQRT(SQUARE(CAST(P.Latitude AS float) - @Lat)
                                    + SQUARE((CAST(P.Longitude AS float) - @Lon) * COS(RADIANS(@Lat)))) AS Km) D
    WHERE P.Latitude BETWEEN @Lat - @Km / 111.2 AND @Lat + @Km / 111.2
      AND P.Longitude BETWEEN @Lon - @Km / (111.2 * COS(RADIANS(@Lat))) AND @Lon + @Km / (111.2 * COS(RADIANS(@Lat)))
      AND C.ClearedAt IS NULL AND (C.PlannedEndAt IS NULL OR C.PlannedEndAt > GETDATE())
    GROUP BY P.ProjectID
    HAVING MIN(D.Km) <= @Km;
GO

IF OBJECT_ID('dbo.fn_Ontario511ConstructionNearLine', 'IF') IS NOT NULL DROP FUNCTION dbo.fn_Ontario511ConstructionNearLine;
GO
CREATE FUNCTION dbo.fn_Ontario511ConstructionNearLine (@Lat1 float, @Lon1 float, @Lat2 float, @Lon2 float, @Km float)
RETURNS TABLE
AS
RETURN
    WITH G AS (
        SELECT COS(RADIANS((@Lat1 + @Lat2) / 2)) AS CosLat,
               (@Lon2 - @Lon1) * 111.2 * COS(RADIANS((@Lat1 + @Lat2) / 2)) AS Bx,
               (@Lat2 - @Lat1) * 111.2 AS By_
    ),
    Q AS (
        SELECT P.ProjectID,
               (CAST(P.Longitude AS float) - @Lon1) * 111.2 * G.CosLat AS Px,
               (CAST(P.Latitude AS float) - @Lat1) * 111.2 AS Py,
               G.Bx, G.By_, G.Bx * G.Bx + G.By_ * G.By_ AS Len2
        FROM dbo.Ontario511ConstructionPoint P
        CROSS JOIN G
        WHERE P.Latitude BETWEEN (CASE WHEN @Lat1 < @Lat2 THEN @Lat1 ELSE @Lat2 END) - @Km / 111.2
                             AND (CASE WHEN @Lat1 > @Lat2 THEN @Lat1 ELSE @Lat2 END) + @Km / 111.2
          AND P.Longitude BETWEEN (CASE WHEN @Lon1 < @Lon2 THEN @Lon1 ELSE @Lon2 END) - @Km / (111.2 * G.CosLat)
                              AND (CASE WHEN @Lon1 > @Lon2 THEN @Lon1 ELSE @Lon2 END) + @Km / (111.2 * G.CosLat)
    ),
    T AS (
        SELECT Q.ProjectID, Q.Px, Q.Py, Q.Bx, Q.By_,
               CASE WHEN Q.Len2 = 0 THEN 0
                    WHEN (Q.Px * Q.Bx + Q.Py * Q.By_) / Q.Len2 < 0 THEN 0
                    WHEN (Q.Px * Q.Bx + Q.Py * Q.By_) / Q.Len2 > 1 THEN 1
                    ELSE (Q.Px * Q.Bx + Q.Py * Q.By_) / Q.Len2 END AS F,
               SQRT(Q.Len2) AS LenKm
        FROM Q
    ),
    D AS (
        SELECT T.ProjectID, SQRT(SQUARE(T.Px - T.F * T.Bx) + SQUARE(T.Py - T.F * T.By_)) AS OffKm, T.F * T.LenKm AS AlongKm
        FROM T
    )
    SELECT D.ProjectID, CAST(MIN(D.OffKm) AS decimal(9, 2)) AS DistanceKm, CAST(MIN(D.AlongKm) AS decimal(9, 1)) AS AlongKm
    FROM D
    JOIN dbo.Ontario511Construction C ON C.ProjectID = D.ProjectID
    WHERE D.OffKm <= @Km AND C.ClearedAt IS NULL AND (C.PlannedEndAt IS NULL OR C.PlannedEndAt > GETDATE())
    GROUP BY D.ProjectID;
GO

IF OBJECT_ID('dbo.fn_Ontario511CamerasNear', 'IF') IS NOT NULL DROP FUNCTION dbo.fn_Ontario511CamerasNear;
GO
CREATE FUNCTION dbo.fn_Ontario511CamerasNear (@Lat float, @Lon float, @Km float)
RETURNS TABLE
AS
RETURN
    SELECT C.CameraID, CAST(D.Km AS decimal(9, 2)) AS DistanceKm
    FROM dbo.Ontario511Camera C
    CROSS APPLY (SELECT 111.2 * SQRT(SQUARE(CAST(C.Latitude AS float) - @Lat)
                                    + SQUARE((CAST(C.Longitude AS float) - @Lon) * COS(RADIANS(@Lat)))) AS Km) D
    WHERE C.Latitude BETWEEN @Lat - @Km / 111.2 AND @Lat + @Km / 111.2
      AND C.Longitude BETWEEN @Lon - @Km / (111.2 * COS(RADIANS(@Lat))) AND @Lon + @Km / (111.2 * COS(RADIANS(@Lat)))
      AND D.Km <= @Km;
GO

/* ---- Grants --------------------------------------------------------------------------------- */
-- The loader login's grants for these tables and procedures: run script 04 again after this one.
DECLARE @g nvarchar(max) = N'';
SELECT @g = @g + N'GRANT SELECT ON dbo.' + QUOTENAME(o.name) + N' TO [{0}]; '
FROM sys.objects o
WHERE o.name LIKE 'Ontario511%' AND o.name NOT LIKE '%Stage' AND o.type = 'U'
   OR o.name LIKE 'vOntario511%' AND o.type = 'V'
   OR o.name LIKE 'fn_Ontario511%' AND o.type = 'IF';
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
BEGIN DECLARE @a nvarchar(max) = REPLACE(@g, N'{0}', N'report_ro'); EXEC (@a); END
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
BEGIN DECLARE @b nvarchar(max) = REPLACE(@g, N'{0}', N'reporting_svc'); EXEC (@b); END
GO

SELECT name, type_desc FROM sys.objects
WHERE name LIKE '%Ontario511Alert%' OR name LIKE '%Ontario511Construction%' OR name LIKE '%Ontario511Camera%'
   OR name LIKE '%Ontario511ServiceCentre%'
ORDER BY type_desc, name;
GO
