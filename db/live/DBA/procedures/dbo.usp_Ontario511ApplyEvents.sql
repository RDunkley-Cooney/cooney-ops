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
