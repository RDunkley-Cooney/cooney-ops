CREATE PROCEDURE dbo.usp_RefreshGPSPlace
    @DaysBack int = 180,
    @RadiusM  int = 300
AS
BEGIN
    -- PeopleNet geofence names ("... (Yard)") -> average position. Hand-made rows
    -- (ManualEntry = 1) are left alone; names no longer seen are kept.
    SET NOCOUNT ON;
    ;WITH Src AS (
        SELECT G.Location AS PlaceName,
               AVG(CAST(G.Latitude AS float)) AS Lat, AVG(CAST(G.Longitude AS float)) AS Lon, COUNT(*) AS Points
        FROM dbo.PNetGPSData AS G
        WHERE G.GPSDateTime >= DATEADD(day, -@DaysBack, GETDATE())
          AND G.Location LIKE '%(Yard)'
          AND G.Latitude IS NOT NULL AND G.Longitude IS NOT NULL
        GROUP BY G.Location
        HAVING COUNT(*) >= 3
    )
    MERGE dbo.GPSPlace AS T
    USING Src AS S ON T.PlaceName = S.PlaceName
    WHEN MATCHED AND T.ManualEntry = 0 THEN
        UPDATE SET Latitude = S.Lat, Longitude = S.Lon, Points = S.Points, UpdatedAt = GETDATE()
    WHEN NOT MATCHED BY TARGET THEN
        INSERT (PlaceName, Latitude, Longitude, RadiusM, Points) VALUES (S.PlaceName, S.Lat, S.Lon, @RadiusM, S.Points);
    SELECT COUNT(*) AS Places FROM dbo.GPSPlace;
END
GO
