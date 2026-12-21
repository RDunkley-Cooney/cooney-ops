CREATE VIEW dbo.vDataCoverageUnitDay
AS
WITH Live AS (      -- the source delivered for at least one unit that day
    SELECT CovDate,
           MAX(CAST(Legs AS tinyint)) AS Legs, MAX(CAST(PSGps AS tinyint)) AS PSGps, MAX(CAST(PNetGps AS tinyint)) AS PNetGps,
           MAX(CAST(PerformX AS tinyint)) AS PerformX, MAX(CAST(Inspection AS tinyint)) AS Inspection,
           MAX(CAST(SpeedGauge AS tinyint)) AS SpeedGauge, MAX(CAST(Duty AS tinyint)) AS Duty
    FROM dbo.DataCoverageUnitDay GROUP BY CovDate
), Eq AS (          -- first day the unit showed up in each source
    SELECT UnitKey,
           MIN(CASE WHEN Legs = 1 THEN CovDate END) AS FirstLegs, MIN(CASE WHEN PSGps = 1 THEN CovDate END) AS FirstPSGps,
           MIN(CASE WHEN PNetGps = 1 THEN CovDate END) AS FirstPNetGps, MIN(CASE WHEN PerformX = 1 THEN CovDate END) AS FirstPerformX,
           MIN(CASE WHEN Inspection = 1 THEN CovDate END) AS FirstInspection, MIN(CASE WHEN SpeedGauge = 1 THEN CovDate END) AS FirstSpeedGauge,
           MIN(CASE WHEN Duty = 1 THEN CovDate END) AS FirstDuty
    FROM dbo.DataCoverageUnitDay GROUP BY UnitKey
), B AS (
    SELECT U.*,
           -- worked (2026-11-30 g): a driver was on the truck: a duty status (On / Driving), an inspection,
           -- or GPS that moved AND a TMW leg. Moved alone (yard shunt, no login) = 'Moved only'; a TMW leg
           -- alone = 'Leg only'. Neither counts as work. PerformX alone and a fuel-up alone are not work.
           CAST(CASE WHEN U.Duty = 1 OR U.Inspection = 1 OR (U.Legs = 1 AND (U.PSMoved = 1 OR U.PNetMoved = 1))
                     THEN 1 ELSE 0 END AS bit) AS Worked,
           L.Legs AS LiveLegs, L.PSGps AS LivePSGps, L.PNetGps AS LivePNetGps, L.PerformX AS LivePerformX,
           L.Inspection AS LiveInspection, L.SpeedGauge AS LiveSpeedGauge, L.Duty AS LiveDuty,
           Q.FirstLegs, Q.FirstPSGps, Q.FirstPNetGps, Q.FirstPerformX, Q.FirstInspection, Q.FirstSpeedGauge, Q.FirstDuty
    FROM dbo.DataCoverageUnitDay U
    JOIN Live L ON L.CovDate = U.CovDate
    JOIN Eq Q ON Q.UnitKey = U.UnitKey
), Ret AS (       -- retired feeds (DataCoverageSourceSetting): not expected from their RetiredOn
    SELECT MIN(CASE WHEN Src = 'Legs' THEN ISNULL(RetiredOn, '19000101') END) AS rtLegs,
           MIN(CASE WHEN Src = 'PSGps' THEN ISNULL(RetiredOn, '19000101') END) AS rtPSGps,
           MIN(CASE WHEN Src = 'PNetGps' THEN ISNULL(RetiredOn, '19000101') END) AS rtPNetGps,
           MIN(CASE WHEN Src = 'PerformX' THEN ISNULL(RetiredOn, '19000101') END) AS rtPerformX,
           MIN(CASE WHEN Src = 'Inspection' THEN ISNULL(RetiredOn, '19000101') END) AS rtInspection,
           MIN(CASE WHEN Src = 'SpeedGauge' THEN ISNULL(RetiredOn, '19000101') END) AS rtSpeedGauge,
           MIN(CASE WHEN Src = 'Duty' THEN ISNULL(RetiredOn, '19000101') END) AS rtDuty
    FROM dbo.DataCoverageSourceSetting WHERE Kind = 'Unit' AND Retired = 1
), M AS (
    SELECT B.*, 
           CASE WHEN Worked = 1 AND Legs = 0       AND LiveLegs = 1       AND CovDate >= FirstLegs       AND CovDate < ISNULL(rtLegs, '99991231') THEN 1 ELSE 0 END AS mLegs,
           CASE WHEN Worked = 1 AND PSGps = 0      AND LivePSGps = 1      AND CovDate >= FirstPSGps      AND CovDate < ISNULL(rtPSGps, '99991231') THEN 1 ELSE 0 END AS mPSGps,
           CASE WHEN Worked = 1 AND PNetGps = 0    AND LivePNetGps = 1    AND CovDate >= FirstPNetGps    AND CovDate < ISNULL(rtPNetGps, '99991231') THEN 1 ELSE 0 END AS mPNetGps,
           CASE WHEN Worked = 1 AND PerformX = 0   AND LivePerformX = 1   AND CovDate >= FirstPerformX   AND CovDate < ISNULL(rtPerformX, '99991231') THEN 1 ELSE 0 END AS mPerformX,
           CASE WHEN Worked = 1 AND Inspection = 0 AND LiveInspection = 1 AND CovDate >= FirstInspection AND CovDate < ISNULL(rtInspection, '99991231') THEN 1 ELSE 0 END AS mInspection,
           CASE WHEN Worked = 1 AND SpeedGauge = 0 AND LiveSpeedGauge = 1 AND CovDate >= FirstSpeedGauge AND CovDate < ISNULL(rtSpeedGauge, '99991231') THEN 1 ELSE 0 END AS mSpeedGauge,
           CASE WHEN Worked = 1 AND Duty = 0       AND LiveDuty = 1       AND CovDate >= FirstDuty       AND CovDate < ISNULL(rtDuty, '99991231') THEN 1 ELSE 0 END AS mDuty
    FROM B CROSS JOIN Ret
)
SELECT M.UnitKey, M.CovDate, DATENAME(weekday, M.CovDate) AS DayName,
       CAST(CASE WHEN V.[Number] IS NOT NULL THEN 1 ELSE 0 END AS bit) AS InFleet,     -- active in VehicleAssetInfo
       M.Worked,
       M.Legs, M.PSGps, M.PSMoved, M.PNetGps, M.PNetMoved, M.PerformX, M.Inspection, M.SpeedGauge, M.Duty,
       M.Login, M.Dispatch, M.Fuel, M.Gate, M.Alarm, M.Wash,
       CAST(M.mLegs AS bit) AS MissingLegs, CAST(M.mPSGps AS bit) AS MissingPSGps, CAST(M.mPNetGps AS bit) AS MissingPNetGps,
       CAST(M.mPerformX AS bit) AS MissingPerformX, CAST(M.mInspection AS bit) AS MissingInspection,
       CAST(M.mSpeedGauge AS bit) AS MissingSpeedGauge, CAST(M.mDuty AS bit) AS MissingDuty,
       M.mLegs + M.mPSGps + M.mPNetGps + M.mPerformX + M.mInspection + M.mSpeedGauge + M.mDuty AS MissingCount,
       CAST(ISNULL(STUFF(
             CASE WHEN M.mLegs = 1       THEN ', TMW legs'    ELSE '' END
           + CASE WHEN M.mPSGps = 1      THEN ', PS GPS'      ELSE '' END
           + CASE WHEN M.mPNetGps = 1    THEN ', PNet GPS'    ELSE '' END
           + CASE WHEN M.mPerformX = 1   THEN ', PerformX'    ELSE '' END
           + CASE WHEN M.mInspection = 1 THEN ', Inspection'  ELSE '' END
           + CASE WHEN M.mSpeedGauge = 1 THEN ', SpeedGauge'  ELSE '' END
           + CASE WHEN M.mDuty = 1       THEN ', Duty status' ELSE '' END, 1, 2, ''), '') AS varchar(120)) AS MissingSources,
       M.LegDriver, M.LegDrivers, M.EldDriver,
       CAST(CASE WHEN M.LegDriver IS NOT NULL AND M.EldDriver IS NOT NULL AND M.LegDrivers = 1 AND M.LegDriver <> M.EldDriver
                 THEN 1 ELSE 0 END AS bit) AS DriverMismatch,                           -- TMW driver <> driver on the ELD / GPS
       M.WorkOrder, M.WorkOrderNo, M.WorkOrders, M.WorkOrderShop, M.TmtMeter,
       CAST(CASE WHEN M.Worked = 1     THEN 'Worked'
                 WHEN M.WorkOrder = 1  THEN 'In shop'
                 WHEN M.PSMoved = 1 OR M.PNetMoved = 1 THEN 'Moved only'  -- moved, no duty status / inspection / TMW leg (2026-11-30 g)
                 WHEN M.Legs = 1       THEN 'Leg only'                    -- TMW leg, didn't move, no duty status / inspection
                 WHEN M.PSGps = 1 OR M.PNetGps = 1 OR M.Login = 1 THEN 'Parked'
                 WHEN M.PerformX = 1 OR M.Fuel = 1 THEN 'Not moved'       -- engine data or a fuel-up only: not counted as work
                 WHEN (M.Legs | M.PSGps | M.PNetGps | M.PerformX | M.Inspection | M.SpeedGauge | M.Dispatch | M.Fuel | M.Gate
                       | M.TmtMeter | M.Duty | M.Login | M.Alarm | M.Wash) = 0 THEN 'No data'
                 ELSE 'Other' END AS varchar(10)) AS DayStatus,  -- Other = only a reference source (gate, dispatch, alarm, wash, TMT meter)
       CAST(CASE WHEN M.Worked = 1 AND M.WorkOrder = 1 THEN 1 ELSE 0 END AS bit) AS WorkedOnWorkOrder,  -- running with a work order open
       M.RefreshedAt
FROM M
LEFT JOIN (SELECT DISTINCT CAST(CASE WHEN UPPER(LTRIM(RTRIM([Number]))) LIKE '%[0-9]T'
                                     THEN LEFT(UPPER(LTRIM(RTRIM([Number]))), LEN(UPPER(LTRIM(RTRIM([Number])))) - 1)
                                     ELSE UPPER(LTRIM(RTRIM([Number]))) END AS varchar(20)) AS [Number]
           FROM dbo.VehicleAssetInfo WHERE [Active] = 1) V ON V.[Number] = M.UnitKey;
GO
