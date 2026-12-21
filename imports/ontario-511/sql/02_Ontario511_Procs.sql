/*
    02_Ontario511_Procs.sql   (2026-11-09)   Run on CnySQL1 in DBA as an admin, after 01. Safe to re-run.

    Called by on511_loader.py after it fills the staging tables (all in one transaction):
      dbo.usp_Ontario511ApplyEvents          staged feed -> Ontario511Event / History / Point
      dbo.usp_Ontario511ApplyRoadConditions  staged feed -> Ontario511RoadCondition / History / Point
      dbo.usp_Ontario511FeedStatus           one row per feed: last attempt / success / rows / message
      dbo.usp_Ontario511Purge                daily: removes cleared events / segments and history older
                                             than @Years (default 3)
    The staging tables hold the WHOLE current feed. Anything active that is not in it is
    marked cleared. Points are replaced only for the IDs in the point staging table (the loader
    sends points only for new events and ones whose geometry changed).
*/
USE [DBA];
GO

IF OBJECT_ID('dbo.usp_Ontario511ApplyEvents', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_Ontario511ApplyEvents;
GO
CREATE PROCEDURE dbo.usp_Ontario511ApplyEvents
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Now datetime = GETDATE();
    DECLARE @New int, @Upd int, @Back int, @Cleared int;

    -- history first (compares the feed with what is stored)
    INSERT INTO dbo.Ontario511EventHistory (EventID, RecordedAt, ChangeType, LastUpdatedAt, LastUpdatedUnix, RoadwayName,
        DirectionOfTravel, EventType, Description, LanesAffected, IsFullClosure, Severity, StartAt, PlannedEndAt,
        RestrWidthFt, RestrHeightFt, RestrLengthFt, RestrWeightTons, RestrSpeedMph, Latitude, Longitude)
    SELECT S.EventID, @Now,
           CASE WHEN E.EventID IS NULL THEN 'New' WHEN E.ClearedAt IS NOT NULL THEN 'Reappeared' ELSE 'Updated' END,
           S.LastUpdatedAt, S.LastUpdatedUnix, S.RoadwayName, S.DirectionOfTravel, S.EventType, S.Description, S.LanesAffected,
           S.IsFullClosure, S.Severity, S.StartAt, S.PlannedEndAt, S.RestrWidthFt, S.RestrHeightFt, S.RestrLengthFt,
           S.RestrWeightTons, S.RestrSpeedMph, S.Latitude, S.Longitude
    FROM dbo.Ontario511EventStage S
    LEFT JOIN dbo.Ontario511Event E ON E.EventID = S.EventID
    WHERE E.EventID IS NULL OR E.ClearedAt IS NOT NULL OR ISNULL(E.LastUpdatedUnix, -1) <> ISNULL(S.LastUpdatedUnix, -1);

    SELECT @New  = SUM(CASE WHEN ChangeType = 'New' THEN 1 ELSE 0 END),
           @Upd  = SUM(CASE WHEN ChangeType = 'Updated' THEN 1 ELSE 0 END),
           @Back = SUM(CASE WHEN ChangeType = 'Reappeared' THEN 1 ELSE 0 END)
    FROM dbo.Ontario511EventHistory WHERE RecordedAt = @Now AND ChangeType IN ('New', 'Updated', 'Reappeared');

    -- cleared: active and no longer in the feed
    INSERT INTO dbo.Ontario511EventHistory (EventID, RecordedAt, ChangeType, LastUpdatedAt, LastUpdatedUnix, RoadwayName,
        DirectionOfTravel, EventType, Description, LanesAffected, IsFullClosure, Severity, StartAt, PlannedEndAt)
    SELECT E.EventID, @Now, 'Cleared', E.LastUpdatedAt, E.LastUpdatedUnix, E.RoadwayName, E.DirectionOfTravel, E.EventType,
           NULL, E.LanesAffected, E.IsFullClosure, E.Severity, E.StartAt, E.PlannedEndAt
    FROM dbo.Ontario511Event E
    WHERE E.ClearedAt IS NULL AND NOT EXISTS (SELECT 1 FROM dbo.Ontario511EventStage S WHERE S.EventID = E.EventID);
    SET @Cleared = @@ROWCOUNT;
    UPDATE E SET ClearedAt = @Now
    FROM dbo.Ontario511Event E
    WHERE E.ClearedAt IS NULL AND NOT EXISTS (SELECT 1 FROM dbo.Ontario511EventStage S WHERE S.EventID = E.EventID);

    -- update the ones still in the feed
    UPDATE E SET
        SourceId = S.SourceId, Organization = S.Organization, RoadwayName = S.RoadwayName, DirectionOfTravel = S.DirectionOfTravel,
        Description = S.Description, ReportedAt = S.ReportedAt, LastUpdatedAt = S.LastUpdatedAt, LastUpdatedUnix = S.LastUpdatedUnix,
        StartAt = S.StartAt, PlannedEndAt = S.PlannedEndAt, LanesAffected = S.LanesAffected, Latitude = S.Latitude,
        Longitude = S.Longitude, LatitudeSecondary = S.LatitudeSecondary, LongitudeSecondary = S.LongitudeSecondary,
        EventType = S.EventType, EventSubType = S.EventSubType, IsFullClosure = S.IsFullClosure, Severity = S.Severity,
        Comment = S.Comment, EncodedPolyline = S.EncodedPolyline, PolylineHash = S.PolylineHash,
        RestrWidthFt = S.RestrWidthFt, RestrHeightFt = S.RestrHeightFt, RestrLengthFt = S.RestrLengthFt,
        RestrWeightTons = S.RestrWeightTons, RestrSpeedMph = S.RestrSpeedMph, Recurrence = S.Recurrence,
        RecurrenceSchedules = S.RecurrenceSchedules, LinkId = S.LinkId, Impact = S.Impact,
        MinLat = S.MinLat, MaxLat = S.MaxLat, MinLon = S.MinLon, MaxLon = S.MaxLon, PointCount = S.PointCount,
        LastSeenAt = @Now, ClearedAt = NULL
    FROM dbo.Ontario511Event E
    JOIN dbo.Ontario511EventStage S ON S.EventID = E.EventID;

    INSERT INTO dbo.Ontario511Event (EventID, SourceId, Organization, RoadwayName, DirectionOfTravel, Description, ReportedAt,
        LastUpdatedAt, LastUpdatedUnix, StartAt, PlannedEndAt, LanesAffected, Latitude, Longitude, LatitudeSecondary,
        LongitudeSecondary, EventType, EventSubType, IsFullClosure, Severity, Comment, EncodedPolyline, PolylineHash,
        RestrWidthFt, RestrHeightFt, RestrLengthFt, RestrWeightTons, RestrSpeedMph, Recurrence, RecurrenceSchedules, LinkId,
        Impact, MinLat, MaxLat, MinLon, MaxLon, PointCount, FirstSeenAt, LastSeenAt, ClearedAt)
    SELECT S.EventID, S.SourceId, S.Organization, S.RoadwayName, S.DirectionOfTravel, S.Description, S.ReportedAt,
        S.LastUpdatedAt, S.LastUpdatedUnix, S.StartAt, S.PlannedEndAt, S.LanesAffected, S.Latitude, S.Longitude, S.LatitudeSecondary,
        S.LongitudeSecondary, S.EventType, S.EventSubType, S.IsFullClosure, S.Severity, S.Comment, S.EncodedPolyline, S.PolylineHash,
        S.RestrWidthFt, S.RestrHeightFt, S.RestrLengthFt, S.RestrWeightTons, S.RestrSpeedMph, S.Recurrence, S.RecurrenceSchedules,
        S.LinkId, S.Impact, S.MinLat, S.MaxLat, S.MinLon, S.MaxLon, S.PointCount, @Now, @Now, NULL
    FROM dbo.Ontario511EventStage S
    WHERE NOT EXISTS (SELECT 1 FROM dbo.Ontario511Event E WHERE E.EventID = S.EventID);

    -- points for new / re-shaped events
    DELETE P FROM dbo.Ontario511EventPoint P
    WHERE P.EventID IN (SELECT DISTINCT EventID FROM dbo.Ontario511EventPointStage);
    INSERT INTO dbo.Ontario511EventPoint (EventID, Seq, Latitude, Longitude)
    SELECT EventID, Seq, Latitude, Longitude FROM dbo.Ontario511EventPointStage;

    SELECT ISNULL(@New, 0) AS NewEvents, ISNULL(@Upd, 0) AS UpdatedEvents, ISNULL(@Back, 0) AS Reappeared,
           ISNULL(@Cleared, 0) AS Cleared,
           (SELECT COUNT(*) FROM dbo.Ontario511Event WHERE ClearedAt IS NULL) AS InFeed,
           (SELECT COUNT(DISTINCT EventID) FROM dbo.Ontario511EventPointStage) AS ReShaped;
END
GO

IF OBJECT_ID('dbo.usp_Ontario511ApplyRoadConditions', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_Ontario511ApplyRoadConditions;
GO
CREATE PROCEDURE dbo.usp_Ontario511ApplyRoadConditions
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Now datetime = GETDATE();
    DECLARE @New int, @Chg int, @Back int, @Cleared int;

    -- new segments first (so the history rows get an ID)
    INSERT INTO dbo.Ontario511RoadCondition (RoadwayName, LocationDescription, Region, Condition, Visibility, Drifting,
        EncodedPolyline, PolylineHash, LastUpdatedAt, LastUpdatedUnix, MinLat, MaxLat, MinLon, MaxLon, PointCount,
        FirstSeenAt, LastSeenAt, ClearedAt)
    SELECT S.RoadwayName, S.LocationDescription, S.Region, S.Condition, S.Visibility, S.Drifting, S.EncodedPolyline,
           S.PolylineHash, S.LastUpdatedAt, S.LastUpdatedUnix, S.MinLat, S.MaxLat, S.MinLon, S.MaxLon, S.PointCount,
           @Now, @Now, NULL
    FROM dbo.Ontario511RoadConditionStage S
    WHERE NOT EXISTS (SELECT 1 FROM dbo.Ontario511RoadCondition R
                      WHERE R.RoadwayName = S.RoadwayName AND R.LocationDescription = S.LocationDescription);
    SET @New = @@ROWCOUNT;
    INSERT INTO dbo.Ontario511RoadConditionHistory (RoadConditionID, RecordedAt, ChangeType, Condition, Visibility, Drifting, LastUpdatedAt)
    SELECT R.RoadConditionID, @Now, 'New', R.Condition, R.Visibility, R.Drifting, R.LastUpdatedAt
    FROM dbo.Ontario511RoadCondition R WHERE R.FirstSeenAt = @Now;

    -- changed condition / visibility / drifting, or back in the feed
    INSERT INTO dbo.Ontario511RoadConditionHistory (RoadConditionID, RecordedAt, ChangeType, Condition, Visibility, Drifting, LastUpdatedAt)
    SELECT R.RoadConditionID, @Now, CASE WHEN R.ClearedAt IS NOT NULL THEN 'Reappeared' ELSE 'Changed' END,
           S.Condition, S.Visibility, S.Drifting, S.LastUpdatedAt
    FROM dbo.Ontario511RoadConditionStage S
    JOIN dbo.Ontario511RoadCondition R ON R.RoadwayName = S.RoadwayName AND R.LocationDescription = S.LocationDescription
    WHERE R.FirstSeenAt <> @Now
      AND (R.ClearedAt IS NOT NULL OR ISNULL(R.Condition, N'') <> ISNULL(S.Condition, N'')
           OR ISNULL(R.Visibility, N'') <> ISNULL(S.Visibility, N'') OR ISNULL(R.Drifting, N'') <> ISNULL(S.Drifting, N''));
    SELECT @Chg = SUM(CASE WHEN ChangeType = 'Changed' THEN 1 ELSE 0 END), @Back = SUM(CASE WHEN ChangeType = 'Reappeared' THEN 1 ELSE 0 END)
    FROM dbo.Ontario511RoadConditionHistory WHERE RecordedAt = @Now;

    -- cleared
    INSERT INTO dbo.Ontario511RoadConditionHistory (RoadConditionID, RecordedAt, ChangeType, Condition, Visibility, Drifting, LastUpdatedAt)
    SELECT R.RoadConditionID, @Now, 'Cleared', NULL, NULL, NULL, R.LastUpdatedAt
    FROM dbo.Ontario511RoadCondition R
    WHERE R.ClearedAt IS NULL AND NOT EXISTS (SELECT 1 FROM dbo.Ontario511RoadConditionStage S
                                              WHERE S.RoadwayName = R.RoadwayName AND S.LocationDescription = R.LocationDescription);
    SET @Cleared = @@ROWCOUNT;
    UPDATE R SET ClearedAt = @Now
    FROM dbo.Ontario511RoadCondition R
    WHERE R.ClearedAt IS NULL AND NOT EXISTS (SELECT 1 FROM dbo.Ontario511RoadConditionStage S
                                              WHERE S.RoadwayName = R.RoadwayName AND S.LocationDescription = R.LocationDescription);

    UPDATE R SET Region = S.Region, Condition = S.Condition, Visibility = S.Visibility, Drifting = S.Drifting,
        EncodedPolyline = S.EncodedPolyline, PolylineHash = S.PolylineHash, LastUpdatedAt = S.LastUpdatedAt,
        LastUpdatedUnix = S.LastUpdatedUnix, MinLat = S.MinLat, MaxLat = S.MaxLat, MinLon = S.MinLon, MaxLon = S.MaxLon,
        PointCount = S.PointCount, LastSeenAt = @Now, ClearedAt = NULL
    FROM dbo.Ontario511RoadCondition R
    JOIN dbo.Ontario511RoadConditionStage S ON S.RoadwayName = R.RoadwayName AND S.LocationDescription = R.LocationDescription;

    -- points for new / re-shaped segments
    DELETE P FROM dbo.Ontario511RoadConditionPoint P
    JOIN dbo.Ontario511RoadCondition R ON R.RoadConditionID = P.RoadConditionID
    WHERE EXISTS (SELECT 1 FROM dbo.Ontario511RoadConditionPointStage S
                  WHERE S.RoadwayName = R.RoadwayName AND S.LocationDescription = R.LocationDescription);
    INSERT INTO dbo.Ontario511RoadConditionPoint (RoadConditionID, Seq, Latitude, Longitude)
    SELECT R.RoadConditionID, S.Seq, S.Latitude, S.Longitude
    FROM dbo.Ontario511RoadConditionPointStage S
    JOIN dbo.Ontario511RoadCondition R ON R.RoadwayName = S.RoadwayName AND R.LocationDescription = S.LocationDescription;

    SELECT ISNULL(@New, 0) AS NewSegments, ISNULL(@Chg, 0) AS Changed, ISNULL(@Back, 0) AS Reappeared, ISNULL(@Cleared, 0) AS Cleared,
           (SELECT COUNT(*) FROM dbo.Ontario511RoadCondition WHERE ClearedAt IS NULL) AS InFeed;
END
GO

IF OBJECT_ID('dbo.usp_Ontario511FeedStatus', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_Ontario511FeedStatus;
GO
CREATE PROCEDURE dbo.usp_Ontario511FeedStatus
    @Feed varchar(30), @Status varchar(10), @Rows int = NULL, @Message nvarchar(1000) = NULL, @ExpectedEveryMin int = NULL
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Now datetime = GETDATE();
    IF NOT EXISTS (SELECT 1 FROM dbo.Ontario511Feed WHERE Feed = @Feed)
        INSERT INTO dbo.Ontario511Feed (Feed) VALUES (@Feed);
    UPDATE dbo.Ontario511Feed
    SET LastAttemptAt = @Now,
        LastSuccessAt = CASE WHEN @Status IN ('OK', 'WARNING') THEN @Now ELSE LastSuccessAt END,
        LastRows = CASE WHEN @Status IN ('OK', 'WARNING') THEN @Rows ELSE LastRows END,
        LastStatus = @Status, LastMessage = LEFT(@Message, 1000),
        ExpectedEveryMin = ISNULL(@ExpectedEveryMin, ExpectedEveryMin)
    WHERE Feed = @Feed;
END
GO

IF OBJECT_ID('dbo.usp_Ontario511Purge', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_Ontario511Purge;
GO
CREATE PROCEDURE dbo.usp_Ontario511Purge
    @Years int = 3
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Cut datetime = DATEADD(year, -@Years, GETDATE());
    DECLARE @E int, @EH int, @R int, @RH int;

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

    SELECT @E AS EventsRemoved, @EH AS EventHistoryRemoved, @R AS SegmentsRemoved, @RH AS SegmentHistoryRemoved;
END
GO
