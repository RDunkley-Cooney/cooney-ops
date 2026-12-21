CREATE FUNCTION dbo.fn_Ontario511RoadConditionNear (@Lat float, @Lon float, @Km float)
RETURNS TABLE
AS
RETURN
    SELECT P.RoadConditionID, CAST(MIN(D.Km) AS decimal(9, 2)) AS DistanceKm
    FROM dbo.Ontario511RoadConditionPoint P
    JOIN dbo.Ontario511RoadCondition R ON R.RoadConditionID = P.RoadConditionID
    CROSS APPLY (SELECT 111.2 * SQRT(SQUARE(CAST(P.Latitude AS float) - @Lat)
                                    + SQUARE((CAST(P.Longitude AS float) - @Lon) * COS(RADIANS(@Lat)))) AS Km) D
    WHERE P.Latitude BETWEEN @Lat - @Km / 111.2 AND @Lat + @Km / 111.2
      AND P.Longitude BETWEEN @Lon - @Km / (111.2 * COS(RADIANS(@Lat))) AND @Lon + @Km / (111.2 * COS(RADIANS(@Lat)))
      AND R.ClearedAt IS NULL
    GROUP BY P.RoadConditionID
    HAVING MIN(D.Km) <= @Km;
GO
