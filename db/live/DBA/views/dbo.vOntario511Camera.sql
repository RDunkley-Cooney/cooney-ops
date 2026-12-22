CREATE VIEW dbo.vOntario511Camera      -- one row per camera view
AS
SELECT C.CameraID, C.Roadway, C.Direction, C.Location, C.Latitude, C.Longitude, C.SortOrder, C.Source, C.SourceId,
       V.ViewID, V.Url, V.Status, V.Description, C.LoadedAt
FROM dbo.Ontario511Camera C
LEFT JOIN dbo.Ontario511CameraView V ON V.CameraID = C.CameraID;
GO
