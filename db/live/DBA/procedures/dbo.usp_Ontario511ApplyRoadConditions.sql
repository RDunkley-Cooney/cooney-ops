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
