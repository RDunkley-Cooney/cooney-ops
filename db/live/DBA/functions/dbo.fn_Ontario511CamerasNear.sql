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
