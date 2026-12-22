CREATE FUNCTION dbo.fn_Ontario511ConstructionNear (@Lat float, @Lon float, @Km float)
RETURNS TABLE
AS
RETURN
    SELECT P.ProjectID, CAST(MIN(D.Km) AS decimal(9, 2)) AS DistanceKm
    FROM dbo.Ontario511ConstructionPoint P
    JOIN dbo.Ontario511Construction C ON C.ProjectID = P.ProjectID
    CROSS APPLY (SELECT 111.2 * SQRT(SQUARE(CAST(P.Latitude AS float) - @Lat)
                                    + SQUARE((CAST(P.Longitude AS float) - @Lon) * COS(RADIANS(@Lat)))) AS Km) D
    WHERE P.Latitude BETWEEN @Lat - @Km / 111.2 AND @Lat + @Km / 111.2
      AND P.Longitude BETWEEN @Lon - @Km / (111.2 * COS(RADIANS(@Lat))) AND @Lon + @Km / (111.2 * COS(RADIANS(@Lat)))
      AND C.ClearedAt IS NULL AND (C.PlannedEndAt IS NULL OR C.PlannedEndAt > GETDATE())
    GROUP BY P.ProjectID
    HAVING MIN(D.Km) <= @Km;
GO
