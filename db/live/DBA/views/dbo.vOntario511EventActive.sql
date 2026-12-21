CREATE VIEW dbo.vOntario511EventActive
AS
SELECT E.EventID, E.EventType, E.EventSubType, E.RoadwayName, E.DirectionOfTravel, E.Description, E.LanesAffected,
       E.IsFullClosure, E.Severity, E.Impact, E.Comment, E.StartAt, E.PlannedEndAt, E.LastUpdatedAt, E.ReportedAt,
       CAST(CASE WHEN E.StartAt IS NULL OR E.StartAt <= GETDATE() THEN 1 ELSE 0 END AS bit) AS IsCurrent,
       E.RestrWidthFt, E.RestrHeightFt, E.RestrLengthFt, E.RestrWeightTons, E.RestrSpeedMph,
       E.Latitude, E.Longitude, E.LatitudeSecondary, E.LongitudeSecondary, E.EncodedPolyline,
       E.MinLat, E.MaxLat, E.MinLon, E.MaxLon, E.PointCount, E.Organization, E.SourceId, E.FirstSeenAt, E.LastSeenAt
FROM dbo.Ontario511Event E
WHERE E.ClearedAt IS NULL AND (E.PlannedEndAt IS NULL OR E.PlannedEndAt > GETDATE());
GO
