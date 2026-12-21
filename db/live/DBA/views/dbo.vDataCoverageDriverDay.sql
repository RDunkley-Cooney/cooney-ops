CREATE VIEW dbo.vDataCoverageDriverDay
AS
WITH Live AS (
    SELECT CovDate,
           MAX(CAST(Legs AS tinyint)) AS Legs, MAX(CAST(PSGps AS tinyint)) AS PSGps, MAX(CAST(PNetGps AS tinyint)) AS PNetGps,
           MAX(CAST(PerformX AS tinyint)) AS PerformX, MAX(CAST(Inspection AS tinyint)) AS Inspection,
           MAX(CAST(Duty AS tinyint)) AS Duty, MAX(CAST(DailyTime AS tinyint)) AS DailyTime
    FROM dbo.DataCoverageDriverDay GROUP BY CovDate
), Eq AS (
    SELECT DriverID,
           MIN(CASE WHEN Legs = 1 THEN CovDate END) AS FirstLegs, MIN(CASE WHEN PSGps = 1 THEN CovDate END) AS FirstPSGps,
           MIN(CASE WHEN PNetGps = 1 THEN CovDate END) AS FirstPNetGps, MIN(CASE WHEN PerformX = 1 THEN CovDate END) AS FirstPerformX,
           MIN(CASE WHEN Inspection = 1 THEN CovDate END) AS FirstInspection, MIN(CASE WHEN Duty = 1 THEN CovDate END) AS FirstDuty,
           MIN(CASE WHEN DailyTime = 1 THEN CovDate END) AS FirstDailyTime
    FROM dbo.DataCoverageDriverDay GROUP BY DriverID
), B AS (
    SELECT D.*,
           -- worked (2026-11-30 e): a TMW leg, a GPS login (PS or PeopleNet), an inspection, a duty status or daily time.
           -- PerformX alone is not work.
           CAST(CASE WHEN D.Legs = 1 OR D.PSGps = 1 OR D.PNetGps = 1 OR D.Inspection = 1 OR D.Duty = 1 OR D.DailyTime = 1
                     THEN 1 ELSE 0 END AS bit) AS Worked,
           L.Legs AS LiveLegs, L.PSGps AS LivePSGps, L.PNetGps AS LivePNetGps, L.PerformX AS LivePerformX, L.Inspection AS LiveInspection,
           L.Duty AS LiveDuty, L.DailyTime AS LiveDailyTime,
           Q.FirstLegs, Q.FirstPSGps, Q.FirstPNetGps, Q.FirstPerformX, Q.FirstInspection, Q.FirstDuty, Q.FirstDailyTime
    FROM dbo.DataCoverageDriverDay D
    JOIN Live L ON L.CovDate = D.CovDate
    JOIN Eq Q ON Q.DriverID = D.DriverID
), Ret AS (       -- retired feeds (DataCoverageSourceSetting): not expected from their RetiredOn
    SELECT MIN(CASE WHEN Src = 'Legs' THEN ISNULL(RetiredOn, '19000101') END) AS rtLegs,
           MIN(CASE WHEN Src = 'PSGps' THEN ISNULL(RetiredOn, '19000101') END) AS rtPSGps,
           MIN(CASE WHEN Src = 'PNetGps' THEN ISNULL(RetiredOn, '19000101') END) AS rtPNetGps,
           MIN(CASE WHEN Src = 'PerformX' THEN ISNULL(RetiredOn, '19000101') END) AS rtPerformX,
           MIN(CASE WHEN Src = 'Inspection' THEN ISNULL(RetiredOn, '19000101') END) AS rtInspection,
           MIN(CASE WHEN Src = 'Duty' THEN ISNULL(RetiredOn, '19000101') END) AS rtDuty,
           MIN(CASE WHEN Src = 'DailyTime' THEN ISNULL(RetiredOn, '19000101') END) AS rtDailyTime
    FROM dbo.DataCoverageSourceSetting WHERE Kind = 'Driver' AND Retired = 1
), M AS (
    SELECT B.*, 
           CASE WHEN Worked = 1 AND Legs = 0       AND LiveLegs = 1       AND CovDate >= FirstLegs       AND CovDate < ISNULL(rtLegs, '99991231') THEN 1 ELSE 0 END AS mLegs,
           CASE WHEN Worked = 1 AND PSGps = 0      AND LivePSGps = 1      AND CovDate >= FirstPSGps      AND CovDate < ISNULL(rtPSGps, '99991231') THEN 1 ELSE 0 END AS mPSGps,
           CASE WHEN Worked = 1 AND PNetGps = 0    AND LivePNetGps = 1    AND CovDate >= FirstPNetGps    AND CovDate < ISNULL(rtPNetGps, '99991231') THEN 1 ELSE 0 END AS mPNetGps,
           CASE WHEN Worked = 1 AND PerformX = 0   AND LivePerformX = 1   AND CovDate >= FirstPerformX   AND CovDate < ISNULL(rtPerformX, '99991231') THEN 1 ELSE 0 END AS mPerformX,
           CASE WHEN Worked = 1 AND Inspection = 0 AND LiveInspection = 1 AND CovDate >= FirstInspection AND CovDate < ISNULL(rtInspection, '99991231') THEN 1 ELSE 0 END AS mInspection,
           CASE WHEN Worked = 1 AND Duty = 0       AND LiveDuty = 1       AND CovDate >= FirstDuty       AND CovDate < ISNULL(rtDuty, '99991231') THEN 1 ELSE 0 END AS mDuty,
           CASE WHEN Worked = 1 AND DailyTime = 0  AND LiveDailyTime = 1  AND CovDate >= FirstDailyTime  AND CovDate < ISNULL(rtDailyTime, '99991231') THEN 1 ELSE 0 END AS mDailyTime
    FROM B CROSS JOIN Ret
), N AS (           -- a name: latest TMW leg, else the payroll cross-reference
    SELECT K.DriverID, COALESCE(L.[Driver Name], X.EmployeeName) AS DriverName, X.EmpCode, X.Dept,
           CAST(CASE WHEN X.EmpCode IS NOT NULL THEN 1 ELSE 0 END AS bit) AS InPayroll
    FROM (SELECT DISTINCT DriverID FROM dbo.DataCoverageDriverDay) K
    OUTER APPLY (SELECT TOP 1 G.[Driver Name] FROM dbo.OrderLegs G WHERE G.[Driver ID] = K.DriverID AND G.[Driver Name] IS NOT NULL
                 ORDER BY G.[Leg Start] DESC) L
    OUTER APPLY (SELECT TOP 1 P.EmpCode, P.EmployeeName, P.Dept FROM dbo.PayrollEmployeeXref P
                 WHERE UPPER(P.TMWDriverID) = K.DriverID ORDER BY P.Active DESC, P.EmpCode) X
)
SELECT M.DriverID, N.DriverName, N.EmpCode, N.Dept, N.InPayroll,
       M.CovDate, DATENAME(weekday, M.CovDate) AS DayName, M.Worked,
       M.Legs, M.PSGps, M.PNetGps, M.PerformX, M.Inspection, M.Duty, M.DailyTime, M.Login, M.SpeedGauge, M.Violation, M.Gate,
       CAST(M.mLegs AS bit) AS MissingLegs, CAST(M.mPSGps AS bit) AS MissingPSGps, CAST(M.mPNetGps AS bit) AS MissingPNetGps,
       CAST(M.mPerformX AS bit) AS MissingPerformX, CAST(M.mInspection AS bit) AS MissingInspection,
       CAST(M.mDuty AS bit) AS MissingDuty, CAST(M.mDailyTime AS bit) AS MissingDailyTime,
       M.mLegs + M.mPSGps + M.mPNetGps + M.mPerformX + M.mInspection + M.mDuty + M.mDailyTime AS MissingCount,
       CAST(ISNULL(STUFF(
             CASE WHEN M.mLegs = 1       THEN ', TMW legs'    ELSE '' END
           + CASE WHEN M.mPSGps = 1      THEN ', PS GPS'      ELSE '' END
           + CASE WHEN M.mPNetGps = 1    THEN ', PNet GPS'    ELSE '' END
           + CASE WHEN M.mPerformX = 1   THEN ', PerformX'    ELSE '' END
           + CASE WHEN M.mInspection = 1 THEN ', Inspection'  ELSE '' END
           + CASE WHEN M.mDuty = 1       THEN ', Duty status' ELSE '' END
           + CASE WHEN M.mDailyTime = 1  THEN ', Daily time'  ELSE '' END, 1, 2, ''), '') AS varchar(120)) AS MissingSources,
       M.LegTractor, COALESCE(M.DutyTractor, M.EldTractor) AS EldTractor, M.DutyTractor,
       CAST(CASE WHEN M.LegTractor IS NOT NULL AND COALESCE(M.DutyTractor, M.EldTractor) IS NOT NULL
                  AND M.LegTractor <> COALESCE(M.DutyTractor, M.EldTractor)
                 THEN 1 ELSE 0 END AS bit) AS TractorMismatch,                          -- TMW tractor <> the truck on the ELD / GPS
       M.RefreshedAt
FROM M
JOIN N ON N.DriverID = M.DriverID;
GO
