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
