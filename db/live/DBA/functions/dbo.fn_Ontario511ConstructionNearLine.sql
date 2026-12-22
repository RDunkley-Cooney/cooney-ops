CREATE FUNCTION dbo.fn_Ontario511ConstructionNearLine (@Lat1 float, @Lon1 float, @Lat2 float, @Lon2 float, @Km float)
RETURNS TABLE
AS
RETURN
    WITH G AS (
        SELECT COS(RADIANS((@Lat1 + @Lat2) / 2)) AS CosLat,
               (@Lon2 - @Lon1) * 111.2 * COS(RADIANS((@Lat1 + @Lat2) / 2)) AS Bx,
               (@Lat2 - @Lat1) * 111.2 AS By_
    ),
    Q AS (
        SELECT P.ProjectID,
               (CAST(P.Longitude AS float) - @Lon1) * 111.2 * G.CosLat AS Px,
               (CAST(P.Latitude AS float) - @Lat1) * 111.2 AS Py,
               G.Bx, G.By_, G.Bx * G.Bx + G.By_ * G.By_ AS Len2
        FROM dbo.Ontario511ConstructionPoint P
        CROSS JOIN G
        WHERE P.Latitude BETWEEN (CASE WHEN @Lat1 < @Lat2 THEN @Lat1 ELSE @Lat2 END) - @Km / 111.2
                             AND (CASE WHEN @Lat1 > @Lat2 THEN @Lat1 ELSE @Lat2 END) + @Km / 111.2
          AND P.Longitude BETWEEN (CASE WHEN @Lon1 < @Lon2 THEN @Lon1 ELSE @Lon2 END) - @Km / (111.2 * G.CosLat)
                              AND (CASE WHEN @Lon1 > @Lon2 THEN @Lon1 ELSE @Lon2 END) + @Km / (111.2 * G.CosLat)
    ),
    T AS (
        SELECT Q.ProjectID, Q.Px, Q.Py, Q.Bx, Q.By_,
               CASE WHEN Q.Len2 = 0 THEN 0
                    WHEN (Q.Px * Q.Bx + Q.Py * Q.By_) / Q.Len2 < 0 THEN 0
                    WHEN (Q.Px * Q.Bx + Q.Py * Q.By_) / Q.Len2 > 1 THEN 1
                    ELSE (Q.Px * Q.Bx + Q.Py * Q.By_) / Q.Len2 END AS F,
               SQRT(Q.Len2) AS LenKm
        FROM Q
    ),
    D AS (
        SELECT T.ProjectID, SQRT(SQUARE(T.Px - T.F * T.Bx) + SQUARE(T.Py - T.F * T.By_)) AS OffKm, T.F * T.LenKm AS AlongKm
        FROM T
    )
    SELECT D.ProjectID, CAST(MIN(D.OffKm) AS decimal(9, 2)) AS DistanceKm, CAST(MIN(D.AlongKm) AS decimal(9, 1)) AS AlongKm
    FROM D
    JOIN dbo.Ontario511Construction C ON C.ProjectID = D.ProjectID
    WHERE D.OffKm <= @Km AND C.ClearedAt IS NULL AND (C.PlannedEndAt IS NULL OR C.PlannedEndAt > GETDATE())
    GROUP BY D.ProjectID;
GO
