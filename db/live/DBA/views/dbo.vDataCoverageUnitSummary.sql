CREATE VIEW dbo.vDataCoverageUnitSummary
AS
WITH W AS (SELECT MIN(CovDate) AS WFrom, MAX(CovDate) AS WTo FROM dbo.DataCoverageUnitDay),
RN AS (          -- feeds retired as of today (DataCoverageSourceSetting)
    SELECT MAX(CASE WHEN Src = 'Legs' THEN 1 ELSE 0 END) AS Legs, MAX(CASE WHEN Src = 'PSGps' THEN 1 ELSE 0 END) AS PSGps, MAX(CASE WHEN Src = 'PNetGps' THEN 1 ELSE 0 END) AS PNetGps, MAX(CASE WHEN Src = 'PerformX' THEN 1 ELSE 0 END) AS PerformX, MAX(CASE WHEN Src = 'Inspection' THEN 1 ELSE 0 END) AS Inspection, MAX(CASE WHEN Src = 'SpeedGauge' THEN 1 ELSE 0 END) AS SpeedGauge, MAX(CASE WHEN Src = 'Duty' THEN 1 ELSE 0 END) AS Duty
    FROM dbo.DataCoverageSourceSetting WHERE Kind = 'Unit' AND Retired = 1 AND ISNULL(RetiredOn, '19000101') <= CAST(GETDATE() AS date)
), LiveAny AS (    -- the source delivered at all in the window
    SELECT MAX(CAST(Legs AS tinyint)) AS Legs, MAX(CAST(PSGps AS tinyint)) AS PSGps, MAX(CAST(PNetGps AS tinyint)) AS PNetGps,
           MAX(CAST(PerformX AS tinyint)) AS PerformX, MAX(CAST(Inspection AS tinyint)) AS Inspection,
           MAX(CAST(SpeedGauge AS tinyint)) AS SpeedGauge, MAX(CAST(Duty AS tinyint)) AS Duty
    FROM dbo.DataCoverageUnitDay
), A AS (
    SELECT D.UnitKey, MAX(CAST(D.InFleet AS tinyint)) AS InFleet,
           SUM(CASE WHEN D.DayStatus <> 'No data' THEN 1 ELSE 0 END) AS DaysWithData, SUM(CAST(D.Worked AS int)) AS WorkedDays,
           SUM(CASE WHEN D.DayStatus = 'In shop' THEN 1 ELSE 0 END) AS InShopDays,
           SUM(CASE WHEN D.DayStatus = 'Parked'  THEN 1 ELSE 0 END) AS ParkedDays,
           SUM(CASE WHEN D.DayStatus = 'No data' THEN 1 ELSE 0 END) AS NoDataDays,
           SUM(CASE WHEN D.DayStatus = 'Moved only' THEN 1 ELSE 0 END) AS MovedOnlyDays,
           SUM(CASE WHEN D.DayStatus = 'Leg only'   THEN 1 ELSE 0 END) AS LegOnlyDays,
           MAX(CASE WHEN D.DayStatus IN ('Moved only', 'Leg only') THEN D.CovDate END) AS LastNoDriverDay,
           SUM(CAST(D.WorkedOnWorkOrder AS int)) AS WorkedOnWorkOrderDays,
           SUM(CASE WHEN D.Worked = 1 AND S.AnnualDueDate IS NOT NULL AND D.CovDate > S.AnnualDueDate THEN 1 ELSE 0 END) AS WorkedPastAnnualDays,
           MAX(CASE WHEN D.Worked = 1 THEN D.CovDate END) AS LastWorked,
           SUM(CASE WHEN D.Worked = 1 AND D.Legs = 1 THEN 1 ELSE 0 END)       AS LegsDays,
           SUM(CASE WHEN D.Worked = 1 AND D.PSGps = 1 THEN 1 ELSE 0 END)      AS PSGpsDays,
           SUM(CASE WHEN D.Worked = 1 AND D.PNetGps = 1 THEN 1 ELSE 0 END)    AS PNetGpsDays,
           SUM(CASE WHEN D.Worked = 1 AND D.PerformX = 1 THEN 1 ELSE 0 END)   AS PerformXDays,
           SUM(CASE WHEN D.Worked = 1 AND D.Inspection = 1 THEN 1 ELSE 0 END) AS InspectionDays,
           SUM(CASE WHEN D.Worked = 1 AND D.SpeedGauge = 1 THEN 1 ELSE 0 END) AS SpeedGaugeDays,
           SUM(CASE WHEN D.Worked = 1 AND D.Duty = 1 THEN 1 ELSE 0 END)       AS DutyDays,
           SUM(CAST(D.MissingLegs AS int)) AS MissingLegsDays, SUM(CAST(D.MissingPSGps AS int)) AS MissingPSGpsDays,
           SUM(CAST(D.MissingPNetGps AS int)) AS MissingPNetGpsDays, SUM(CAST(D.MissingPerformX AS int)) AS MissingPerformXDays,
           SUM(CAST(D.MissingInspection AS int)) AS MissingInspectionDays, SUM(CAST(D.MissingSpeedGauge AS int)) AS MissingSpeedGaugeDays,
           SUM(CAST(D.MissingDuty AS int)) AS MissingDutyDays,
           SUM(CASE WHEN D.MissingCount > 0 THEN 1 ELSE 0 END) AS DaysWithGaps,
           SUM(CAST(D.DriverMismatch AS int)) AS DriverMismatchDays,
           MAX(CASE WHEN D.Legs = 1 THEN D.CovDate END) AS LastLegs,       MAX(CASE WHEN D.PSGps = 1 THEN D.CovDate END) AS LastPSGps,
           MAX(CASE WHEN D.PNetGps = 1 THEN D.CovDate END) AS LastPNetGps, MAX(CASE WHEN D.PerformX = 1 THEN D.CovDate END) AS LastPerformX,
           MAX(CASE WHEN D.Inspection = 1 THEN D.CovDate END) AS LastInspection, MAX(CASE WHEN D.SpeedGauge = 1 THEN D.CovDate END) AS LastSpeedGauge,
           MAX(CASE WHEN D.Duty = 1 THEN D.CovDate END) AS LastDuty,       MAX(CASE WHEN D.Login = 1 THEN D.CovDate END) AS LastLogin,
           MAX(CASE WHEN D.Fuel = 1 THEN D.CovDate END) AS LastFuel,       MAX(CASE WHEN D.Gate = 1 THEN D.CovDate END) AS LastGate,
           MAX(CASE WHEN D.Alarm = 1 THEN D.CovDate END) AS LastAlarm,     MAX(CASE WHEN D.Wash = 1 THEN D.CovDate END) AS LastWash,
           MAX(CASE WHEN D.WorkOrder = 1 THEN D.CovDate END) AS LastWorkOrder, MAX(CASE WHEN D.TmtMeter = 1 THEN D.CovDate END) AS LastTmtMeter
    FROM dbo.vDataCoverageUnitDay D
    LEFT JOIN dbo.DataCoverageUnitStatus S ON S.Kind = 'Truck' AND S.UnitKey = D.UnitKey
    GROUP BY D.UnitKey
), Q AS (       -- worked days since each source last sent something for the unit (2026-11-30 g)
    SELECT D.UnitKey,
           SUM(CASE WHEN D.Worked = 1 AND D.CovDate > A.LastPSGps      THEN 1 ELSE 0 END) AS PSGps,
           SUM(CASE WHEN D.Worked = 1 AND D.CovDate > A.LastPNetGps    THEN 1 ELSE 0 END) AS PNetGps,
           SUM(CASE WHEN D.Worked = 1 AND D.CovDate > A.LastPerformX   THEN 1 ELSE 0 END) AS PerformX,
           SUM(CASE WHEN D.Worked = 1 AND D.CovDate > A.LastInspection THEN 1 ELSE 0 END) AS Inspection,
           SUM(CASE WHEN D.Worked = 1 AND D.CovDate > A.LastSpeedGauge THEN 1 ELSE 0 END) AS SpeedGauge,
           SUM(CASE WHEN D.Worked = 1 AND D.CovDate > A.LastDuty       THEN 1 ELSE 0 END) AS Duty
    FROM dbo.vDataCoverageUnitDay D
    JOIN A ON A.UnitKey = D.UnitKey
    GROUP BY D.UnitKey
), K AS (       -- every unit seen, plus active fleet units seen nowhere
    SELECT UnitKey FROM A
    UNION
    SELECT CAST(CASE WHEN UPPER(LTRIM(RTRIM([Number]))) LIKE '%[0-9]T'
                     THEN LEFT(UPPER(LTRIM(RTRIM([Number]))), LEN(UPPER(LTRIM(RTRIM([Number])))) - 1)
                     ELSE UPPER(LTRIM(RTRIM([Number]))) END AS varchar(20))
    FROM dbo.VehicleAssetInfo WHERE [Active] = 1 AND NULLIF(LTRIM(RTRIM([Number])), '') IS NOT NULL
)
SELECT K.UnitKey,
       CAST(CASE WHEN A.UnitKey IS NULL OR A.InFleet = 1 THEN 1 ELSE 0 END AS bit) AS InFleet,
       W.WFrom AS WindowFrom, W.WTo AS WindowTo,
       ISNULL(A.DaysWithData, 0) AS DaysWithData, ISNULL(A.WorkedDays, 0) AS WorkedDays, A.LastWorked,
       A.InShopDays, A.ParkedDays, A.NoDataDays, A.MovedOnlyDays, A.LegOnlyDays, A.LastNoDriverDay,
       A.WorkedOnWorkOrderDays, A.LastWorkOrder, A.LastTmtMeter,
       S.OpenWorkOrders AS OpenWorkOrdersNow, S.TMTStatus, S.AnnualDueDate, A.WorkedPastAnnualDays, S.WorstDuePct, S.WorstPM,
       A.LegsDays, A.PSGpsDays, A.PNetGpsDays, A.PerformXDays, A.InspectionDays, A.SpeedGaugeDays, A.DutyDays,
       A.MissingLegsDays, A.MissingPSGpsDays, A.MissingPNetGpsDays, A.MissingPerformXDays, A.MissingInspectionDays,
       A.MissingSpeedGaugeDays, A.MissingDutyDays,
       A.DaysWithGaps,
       CAST(CASE WHEN A.WorkedDays > 0 THEN 100.0 * (A.WorkedDays - A.DaysWithGaps) / A.WorkedDays END AS decimal(5, 1)) AS CompleteDaysPct,
       A.DriverMismatchDays,
       A.LastLegs, A.LastPSGps, A.LastPNetGps, A.LastPerformX, A.LastInspection, A.LastSpeedGauge, A.LastDuty, A.LastLogin,
       A.LastFuel, A.LastGate, A.LastAlarm, A.LastWash,
       CAST(CASE WHEN A.UnitKey IS NULL OR A.DaysWithData = 0 THEN 'No data from any source'
                 ELSE ISNULL(STUFF(
                        CASE WHEN LA.Legs = 1       AND A.LastLegs IS NULL AND RN.Legs = 0       THEN ', TMW legs'    ELSE '' END
                      + CASE WHEN LA.PSGps = 1      AND A.LastPSGps IS NULL AND RN.PSGps = 0      THEN ', PS GPS'      ELSE '' END
                      + CASE WHEN LA.PNetGps = 1    AND A.LastPNetGps IS NULL AND RN.PNetGps = 0    THEN ', PNet GPS'    ELSE '' END
                      + CASE WHEN LA.PerformX = 1   AND A.LastPerformX IS NULL AND RN.PerformX = 0   THEN ', PerformX'    ELSE '' END
                      + CASE WHEN LA.Inspection = 1 AND A.LastInspection IS NULL AND RN.Inspection = 0 THEN ', Inspection'  ELSE '' END
                      + CASE WHEN LA.SpeedGauge = 1 AND A.LastSpeedGauge IS NULL AND RN.SpeedGauge = 0 THEN ', SpeedGauge'  ELSE '' END
                      + CASE WHEN LA.Duty = 1       AND A.LastDuty IS NULL AND RN.Duty = 0       THEN ', Duty status' ELSE '' END, 1, 2, ''), '') END
            AS varchar(150)) AS NeverSeen,                       -- sources that delivered in the window but never for this unit
       CAST(ISNULL(STUFF(                                        -- 3+ WORKED days since the source last sent anything (g)
              CASE WHEN Q.PSGps      >= 3 AND RN.PSGps = 0      THEN ', PS GPS'      ELSE '' END
            + CASE WHEN Q.PNetGps    >= 3 AND RN.PNetGps = 0    THEN ', PNet GPS'    ELSE '' END
            + CASE WHEN Q.PerformX   >= 3 AND RN.PerformX = 0   THEN ', PerformX'    ELSE '' END
            + CASE WHEN Q.Inspection >= 3 AND RN.Inspection = 0 THEN ', Inspection'  ELSE '' END
            + CASE WHEN Q.SpeedGauge >= 3 AND RN.SpeedGauge = 0 THEN ', SpeedGauge'  ELSE '' END
            + CASE WHEN Q.Duty       >= 3 AND RN.Duty = 0       THEN ', Duty status' ELSE '' END, 1, 2, ''), '')
            AS varchar(150)) AS StoppedSources
FROM K
CROSS JOIN W
CROSS JOIN LiveAny LA
CROSS JOIN RN
LEFT JOIN A ON A.UnitKey = K.UnitKey
LEFT JOIN Q ON Q.UnitKey = K.UnitKey
LEFT JOIN dbo.DataCoverageUnitStatus S ON S.Kind = 'Truck' AND S.UnitKey = K.UnitKey;
GO
