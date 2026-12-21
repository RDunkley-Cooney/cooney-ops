CREATE FUNCTION dbo.fn_Ontario511EventsNearLine (@Lat1 float, @Lon1 float, @Lat2 float, @Lon2 float, @Km float)
RETURNS TABLE
AS
RETURN
    WITH G AS (   -- flat projection around the middle of the line, km
        SELECT COS(RADIANS((@Lat1 + @Lat2) / 2)) AS CosLat,
               (@Lon2 - @Lon1) * 111.2 * COS(RADIANS((@Lat1 + @Lat2) / 2)) AS Bx,
               (@Lat2 - @Lat1) * 111.2 AS By_
    ),
    Q AS (
        SELECT P.EventID,
               (CAST(P.Longitude AS float) - @Lon1) * 111.2 * G.CosLat AS Px,
               (CAST(P.Latitude AS float) - @Lat1) * 111.2 AS Py,
               G.Bx, G.By_, G.Bx * G.Bx + G.By_ * G.By_ AS Len2
        FROM dbo.Ontario511EventPoint P
        CROSS JOIN G
        WHERE P.Latitude BETWEEN (CASE WHEN @Lat1 < @Lat2 THEN @Lat1 ELSE @Lat2 END) - @Km / 111.2
                             AND (CASE WHEN @Lat1 > @Lat2 THEN @Lat1 ELSE @Lat2 END) + @Km / 111.2
          AND P.Longitude BETWEEN (CASE WHEN @Lon1 < @Lon2 THEN @Lon1 ELSE @Lon2 END) - @Km / (111.2 * G.CosLat)
                              AND (CASE WHEN @Lon1 > @Lon2 THEN @Lon1 ELSE @Lon2 END) + @Km / (111.2 * G.CosLat)
    ),
    T AS (
        SELECT Q.EventID, Q.Px, Q.Py, Q.Bx, Q.By_,
               CASE WHEN Q.Len2 = 0 THEN 0
                    WHEN (Q.Px * Q.Bx + Q.Py * Q.By_) / Q.Len2 < 0 THEN 0
                    WHEN (Q.Px * Q.Bx + Q.Py * Q.By_) / Q.Len2 > 1 THEN 1
                    ELSE (Q.Px * Q.Bx + Q.Py * Q.By_) / Q.Len2 END AS F,
               SQRT(Q.Len2) AS LenKm
        FROM Q
    ),
    D AS (
        SELECT T.EventID, SQRT(SQUARE(T.Px - T.F * T.Bx) + SQUARE(T.Py - T.F * T.By_)) AS OffKm, T.F * T.LenKm AS AlongKm
        FROM T
    )
    SELECT D.EventID, CAST(MIN(D.OffKm) AS decimal(9, 2)) AS DistanceKm, CAST(MIN(D.AlongKm) AS decimal(9, 1)) AS AlongKm
    FROM D
    JOIN dbo.Ontario511Event E ON E.EventID = D.EventID
    WHERE D.OffKm <= @Km AND E.ClearedAt IS NULL AND (E.PlannedEndAt IS NULL OR E.PlannedEndAt > GETDATE())
    GROUP BY D.EventID;
GO
