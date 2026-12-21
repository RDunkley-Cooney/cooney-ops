CREATE FUNCTION dbo.fn_Ontario511EventsNear (@Lat float, @Lon float, @Km float)
RETURNS TABLE
AS
RETURN
    SELECT P.EventID, CAST(MIN(D.Km) AS decimal(9, 2)) AS DistanceKm
    FROM dbo.Ontario511EventPoint P
    JOIN dbo.Ontario511Event E ON E.EventID = P.EventID
    CROSS APPLY (SELECT 111.2 * SQRT(SQUARE(CAST(P.Latitude AS float) - @Lat)
                                    + SQUARE((CAST(P.Longitude AS float) - @Lon) * COS(RADIANS(@Lat)))) AS Km) D
    WHERE P.Latitude BETWEEN @Lat - @Km / 111.2 AND @Lat + @Km / 111.2
      AND P.Longitude BETWEEN @Lon - @Km / (111.2 * COS(RADIANS(@Lat))) AND @Lon + @Km / (111.2 * COS(RADIANS(@Lat)))
      AND E.ClearedAt IS NULL AND (E.PlannedEndAt IS NULL OR E.PlannedEndAt > GETDATE())
    GROUP BY P.EventID
    HAVING MIN(D.Km) <= @Km;
GO
