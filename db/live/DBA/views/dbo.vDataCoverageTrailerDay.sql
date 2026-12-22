CREATE VIEW dbo.vDataCoverageTrailerDay
AS
WITH Live AS (
    SELECT CovDate, MAX(CAST(Legs AS tinyint)) AS Legs, MAX(CAST(PSGps AS tinyint)) AS PSGps, MAX(CAST(Inspection AS tinyint)) AS Inspection
    FROM dbo.DataCoverageTrailerDay GROUP BY CovDate
), Eq AS (
    SELECT TrailerKey, MIN(CASE WHEN Legs = 1 THEN CovDate END) AS FirstLegs, MIN(CASE WHEN PSGps = 1 THEN CovDate END) AS FirstPSGps,
           MIN(CASE WHEN Inspection = 1 THEN CovDate END) AS FirstInspection
    FROM dbo.DataCoverageTrailerDay GROUP BY TrailerKey
), B AS (
    SELECT T.*,
           CAST(CASE WHEN T.Legs = 1 OR T.TrailerEvents = 1 OR T.PSMoved = 1 OR T.Inspection = 1 THEN 1 ELSE 0 END AS bit) AS Worked,
           L.Legs AS LiveLegs, L.PSGps AS LivePSGps, L.Inspection AS LiveInspection, Q.FirstLegs, Q.FirstPSGps, Q.FirstInspection
    FROM dbo.DataCoverageTrailerDay T
    JOIN Live L ON L.CovDate = T.CovDate
    JOIN Eq Q ON Q.TrailerKey = T.TrailerKey
), Ret AS (       -- retired feeds (DataCoverageSourceSetting): not expected from their RetiredOn
    SELECT MIN(CASE WHEN Src = 'Legs' THEN ISNULL(RetiredOn, '19000101') END) AS rtLegs,
           MIN(CASE WHEN Src = 'PSGps' THEN ISNULL(RetiredOn, '19000101') END) AS rtPSGps,
           MIN(CASE WHEN Src = 'Inspection' THEN ISNULL(RetiredOn, '19000101') END) AS rtInspection
    FROM dbo.DataCoverageSourceSetting WHERE Kind = 'Trailer' AND Retired = 1
), M AS (
    SELECT B.*, 
           CASE WHEN Worked = 1 AND Legs = 0       AND LiveLegs = 1       AND CovDate >= FirstLegs       AND CovDate < ISNULL(rtLegs, '99991231') THEN 1 ELSE 0 END AS mLegs,
           CASE WHEN Worked = 1 AND PSGps = 0      AND LivePSGps = 1      AND CovDate >= FirstPSGps      AND CovDate < ISNULL(rtPSGps, '99991231') THEN 1 ELSE 0 END AS mPSGps,
           CASE WHEN Worked = 1 AND Inspection = 0 AND LiveInspection = 1 AND CovDate >= FirstInspection AND CovDate < ISNULL(rtInspection, '99991231') THEN 1 ELSE 0 END AS mInspection
    FROM B CROSS JOIN Ret
)
SELECT M.TrailerKey, M.CovDate, DATENAME(weekday, M.CovDate) AS DayName,
       CAST(CASE WHEN A.[Number] IS NOT NULL THEN 1 ELSE 0 END AS bit) AS InFleet,     -- active in TrailerAssetInfo
       A.[Type] AS TrailerType,
       M.Worked, M.Legs, M.TrailerEvents, M.PSGps, M.PSMoved, M.Inspection, M.WorkOrder, M.WorkOrderNo, M.Wash, M.Gate,
       CAST(M.mLegs AS bit) AS MissingLegs, CAST(M.mPSGps AS bit) AS MissingPSGps, CAST(M.mInspection AS bit) AS MissingInspection,
       M.mLegs + M.mPSGps + M.mInspection AS MissingCount,
       CAST(ISNULL(STUFF(
             CASE WHEN M.mLegs = 1       THEN ', TMW legs'   ELSE '' END
           + CASE WHEN M.mPSGps = 1      THEN ', PS GPS'     ELSE '' END
           + CASE WHEN M.mInspection = 1 THEN ', Inspection' ELSE '' END, 1, 2, ''), '') AS varchar(60)) AS MissingSources,
       M.LegTractor, M.GpsTractor,
       CAST(CASE WHEN M.LegTractor IS NOT NULL AND M.GpsTractor IS NOT NULL AND M.LegTractor <> M.GpsTractor THEN 1 ELSE 0 END AS bit) AS TractorMismatch,
       CAST(CASE WHEN M.Worked = 1 THEN 'Worked'
                 WHEN M.WorkOrder = 1 THEN 'In shop'
                 WHEN M.PSGps = 1 THEN 'Parked'
                 WHEN (M.Legs | M.TrailerEvents | M.PSGps | M.Inspection | M.Wash | M.Gate) = 0 THEN 'No data'
                 ELSE 'Other' END AS varchar(10)) AS DayStatus,
       M.RefreshedAt
FROM M
LEFT JOIN dbo.TrailerAssetInfo A ON UPPER(LTRIM(RTRIM(A.[Number]))) = M.TrailerKey AND A.[Active] = 1;
GO
