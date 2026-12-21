CREATE VIEW dbo.vOntario511RoadConditionNow
AS
SELECT R.RoadConditionID, R.RoadwayName, R.LocationDescription, R.Region, R.Condition, R.Visibility, R.Drifting,
       R.LastUpdatedAt, R.EncodedPolyline, R.MinLat, R.MaxLat, R.MinLon, R.MaxLon, R.PointCount, R.FirstSeenAt, R.LastSeenAt
FROM dbo.Ontario511RoadCondition R
WHERE R.ClearedAt IS NULL;
GO
