/*
    03_Ontario511_Views_Functions.sql   (2026-11-09)   Run on CnySQL1 in DBA as an admin, after 01. Safe to re-run.

    For the Intranet pages:
      dbo.vOntario511EventActive      events in the feed now whose planned end is not past (IsCurrent = started)
      dbo.vOntario511RoadConditionNow road segments in the feed now
      dbo.vOntario511FeedStatus       per feed: last success, minutes since, IsStale
      dbo.fn_Ontario511EventsNear(@Lat, @Lon, @Km)
                                      active events with any point within @Km of a position:
                                      EventID, DistanceKm (nearest point)
      dbo.fn_Ontario511EventsNearLine(@Lat1, @Lon1, @Lat2, @Lon2, @Km)
                                      active events within @Km of the straight line from position 1
                                      (the truck) to position 2 (the delivery): EventID, DistanceKm (off
                                      the line), AlongKm (how far along the line from position 1)
      dbo.fn_Ontario511RoadConditionNear(@Lat, @Lon, @Km)
                                      current road segments within @Km: RoadConditionID, DistanceKm
    Distances are a flat-earth approximation (good to a few % under ~200 km). The points are the
    decoded polylines filled in every ~1 km (events) / ~2 km (road conditions), so a position in
    the middle of a long closure still finds it. The page can do its own final check.
*/
USE [DBA];
GO

IF OBJECT_ID('dbo.vOntario511EventActive', 'V') IS NOT NULL DROP VIEW dbo.vOntario511EventActive;
GO
CREATE VIEW dbo.vOntario511EventActive
AS
SELECT E.EventID, E.EventType, E.EventSubType, E.RoadwayName, E.DirectionOfTravel, E.Description, E.LanesAffected,
       E.IsFullClosure, E.Severity, E.Impact, E.Comment, E.StartAt, E.PlannedEndAt, E.LastUpdatedAt, E.ReportedAt,
       CAST(CASE WHEN E.StartAt IS NULL OR E.StartAt <= GETDATE() THEN 1 ELSE 0 END AS bit) AS IsCurrent,
       E.RestrWidthFt, E.RestrHeightFt, E.RestrLengthFt, E.RestrWeightTons, E.RestrSpeedMph,
       E.Latitude, E.Longitude, E.LatitudeSecondary, E.LongitudeSecondary, E.EncodedPolyline,
       E.MinLat, E.MaxLat, E.MinLon, E.MaxLon, E.PointCount, E.Organization, E.SourceId, E.FirstSeenAt, E.LastSeenAt
FROM dbo.Ontario511Event E
WHERE E.ClearedAt IS NULL AND (E.PlannedEndAt IS NULL OR E.PlannedEndAt > GETDATE());
GO

IF OBJECT_ID('dbo.vOntario511RoadConditionNow', 'V') IS NOT NULL DROP VIEW dbo.vOntario511RoadConditionNow;
GO
CREATE VIEW dbo.vOntario511RoadConditionNow
AS
SELECT R.RoadConditionID, R.RoadwayName, R.LocationDescription, R.Region, R.Condition, R.Visibility, R.Drifting,
       R.LastUpdatedAt, R.EncodedPolyline, R.MinLat, R.MaxLat, R.MinLon, R.MaxLon, R.PointCount, R.FirstSeenAt, R.LastSeenAt
FROM dbo.Ontario511RoadCondition R
WHERE R.ClearedAt IS NULL;
GO

IF OBJECT_ID('dbo.vOntario511FeedStatus', 'V') IS NOT NULL DROP VIEW dbo.vOntario511FeedStatus;
GO
CREATE VIEW dbo.vOntario511FeedStatus
AS
SELECT F.Feed, F.ExpectedEveryMin, F.LastAttemptAt, F.LastSuccessAt, F.LastRows, F.LastStatus, F.LastMessage,
       DATEDIFF(minute, F.LastSuccessAt, GETDATE()) AS MinutesSinceSuccess,
       CAST(CASE WHEN F.LastSuccessAt IS NULL THEN 1
                 WHEN DATEDIFF(minute, F.LastSuccessAt, GETDATE()) > 3 * ISNULL(F.ExpectedEveryMin, 15) THEN 1
                 ELSE 0 END AS bit) AS IsStale
FROM dbo.Ontario511Feed F
WHERE F.Feed NOT LIKE '[_]%';
GO

IF OBJECT_ID('dbo.fn_Ontario511EventsNear', 'IF') IS NOT NULL DROP FUNCTION dbo.fn_Ontario511EventsNear;
GO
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

IF OBJECT_ID('dbo.fn_Ontario511EventsNearLine', 'IF') IS NOT NULL DROP FUNCTION dbo.fn_Ontario511EventsNearLine;
GO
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

IF OBJECT_ID('dbo.fn_Ontario511RoadConditionNear', 'IF') IS NOT NULL DROP FUNCTION dbo.fn_Ontario511RoadConditionNear;
GO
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

/* Examples:
   -- events within 25 km of a truck, nearest first
   SELECT A.*, N.DistanceKm FROM dbo.fn_Ontario511EventsNear(44.1628, -77.3832, 25) N
   JOIN dbo.vOntario511EventActive A ON A.EventID = N.EventID ORDER BY N.DistanceKm;
   -- events within 2 km of the line truck -> delivery, in order along the way
   SELECT A.RoadwayName, A.DirectionOfTravel, A.LanesAffected, A.IsFullClosure, N.AlongKm
   FROM dbo.fn_Ontario511EventsNearLine(44.1628, -77.3832, 43.6532, -79.3832, 2) N
   JOIN dbo.vOntario511EventActive A ON A.EventID = N.EventID ORDER BY N.AlongKm;
   -- road condition at a position (nearest segment within 10 km)
   SELECT TOP 1 R.*, N.DistanceKm FROM dbo.fn_Ontario511RoadConditionNear(44.1628, -77.3832, 10) N
   JOIN dbo.vOntario511RoadConditionNow R ON R.RoadConditionID = N.RoadConditionID ORDER BY N.DistanceKm;
*/
