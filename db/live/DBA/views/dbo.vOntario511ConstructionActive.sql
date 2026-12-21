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
