CREATE VIEW dbo.vDataCoverageDriverSummary
AS
WITH W AS (SELECT MIN(CovDate) AS WFrom, MAX(CovDate) AS WTo FROM dbo.DataCoverageDriverDay),
RN AS (          -- feeds retired as of today (DataCoverageSourceSetting)
    SELECT MAX(CASE WHEN Src = 'Legs' THEN 1 ELSE 0 END) AS Legs, MAX(CASE WHEN Src = 'PSGps' THEN 1 ELSE 0 END) AS PSGps, MAX(CASE WHEN Src = 'PNetGps' THEN 1 ELSE 0 END) AS PNetGps, MAX(CASE WHEN Src = 'PerformX' THEN 1 ELSE 0 END) AS PerformX, MAX(CASE WHEN Src = 'Inspection' THEN 1 ELSE 0 END) AS Inspection, MAX(CASE WHEN Src = 'Duty' THEN 1 ELSE 0 END) AS Duty, MAX(CASE WHEN Src = 'DailyTime' THEN 1 ELSE 0 END) AS DailyTime
    FROM dbo.DataCoverageSourceSetting WHERE Kind = 'Driver' AND Retired = 1 AND ISNULL(RetiredOn, '19000101') <= CAST(GETDATE() AS date)
), LiveAny AS (
    SELECT MAX(CAST(Legs AS tinyint)) AS Legs, MAX(CAST(PSGps AS tinyint)) AS PSGps, MAX(CAST(PNetGps AS tinyint)) AS PNetGps,
           MAX(CAST(PerformX AS tinyint)) AS PerformX, MAX(CAST(Inspection AS tinyint)) AS Inspection,
           MAX(CAST(Duty AS tinyint)) AS Duty, MAX(CAST(DailyTime AS tinyint)) AS DailyTime
    FROM dbo.DataCoverageDriverDay
), A AS (
    SELECT DriverID, MAX(DriverName) AS DriverName, MAX(EmpCode) AS EmpCode, MAX(Dept) AS Dept, MAX(CAST(InPayroll AS tinyint)) AS InPayroll,
           COUNT(*) AS DaysWithData, SUM(CAST(Worked AS int)) AS WorkedDays,
           MAX(CASE WHEN Worked = 1 THEN CovDate END) AS LastWorked,
           SUM(CASE WHEN Worked = 1 AND Legs = 1 THEN 1 ELSE 0 END)       AS LegsDays,
           SUM(CASE WHEN Worked = 1 AND PSGps = 1 THEN 1 ELSE 0 END)      AS PSGpsDays,
           SUM(CASE WHEN Worked = 1 AND PNetGps = 1 THEN 1 ELSE 0 END)    AS PNetGpsDays,
           SUM(CASE WHEN Worked = 1 AND PerformX = 1 THEN 1 ELSE 0 END)   AS PerformXDays,
           SUM(CASE WHEN Worked = 1 AND Inspection = 1 THEN 1 ELSE 0 END) AS InspectionDays,
           SUM(CASE WHEN Worked = 1 AND Duty = 1 THEN 1 ELSE 0 END)       AS DutyDays,
           SUM(CASE WHEN Worked = 1 AND DailyTime = 1 THEN 1 ELSE 0 END)  AS DailyTimeDays,
           SUM(CAST(Violation AS int)) AS ViolationDays,
           SUM(CAST(MissingLegs AS int)) AS MissingLegsDays, SUM(CAST(MissingPSGps AS int)) AS MissingPSGpsDays,
           SUM(CAST(MissingPNetGps AS int)) AS MissingPNetGpsDays, SUM(CAST(MissingPerformX AS int)) AS MissingPerformXDays,
           SUM(CAST(MissingInspection AS int)) AS MissingInspectionDays, SUM(CAST(MissingDuty AS int)) AS MissingDutyDays,
           SUM(CAST(MissingDailyTime AS int)) AS MissingDailyTimeDays,
           SUM(CASE WHEN MissingCount > 0 THEN 1 ELSE 0 END) AS DaysWithGaps,
           SUM(CAST(TractorMismatch AS int)) AS TractorMismatchDays,
           MAX(CASE WHEN Legs = 1 THEN CovDate END) AS LastLegs,       MAX(CASE WHEN PSGps = 1 THEN CovDate END) AS LastPSGps,
           MAX(CASE WHEN PNetGps = 1 THEN CovDate END) AS LastPNetGps, MAX(CASE WHEN PerformX = 1 THEN CovDate END) AS LastPerformX,
           MAX(CASE WHEN Inspection = 1 THEN CovDate END) AS LastInspection, MAX(CASE WHEN Duty = 1 THEN CovDate END) AS LastDuty,
           MAX(CASE WHEN DailyTime = 1 THEN CovDate END) AS LastDailyTime, MAX(CASE WHEN Login = 1 THEN CovDate END) AS LastLogin,
           MAX(CASE WHEN Violation = 1 THEN CovDate END) AS LastViolation, MAX(CASE WHEN Gate = 1 THEN CovDate END) AS LastGate
    FROM dbo.vDataCoverageDriverDay GROUP BY DriverID
), K AS (       -- every driver seen, plus active tank drivers in payroll seen nowhere
    SELECT DriverID, NULL AS EmpCode, NULL AS EmployeeName, NULL AS Dept FROM A
    UNION ALL
    SELECT CAST(UPPER(LTRIM(RTRIM(X.TMWDriverID))) AS varchar(20)), X.EmpCode, X.EmployeeName, X.Dept
    FROM dbo.PayrollEmployeeXref X
    WHERE X.Active = 1 AND X.Dept IN ('TKEAST', 'TKWEST') AND NULLIF(LTRIM(RTRIM(X.TMWDriverID)), '') IS NOT NULL
      AND NOT EXISTS (SELECT 1 FROM A WHERE A.DriverID = UPPER(LTRIM(RTRIM(X.TMWDriverID))))
)
SELECT K.DriverID, COALESCE(A.DriverName, K.EmployeeName) AS DriverName, COALESCE(A.EmpCode, K.EmpCode) AS EmpCode,
       COALESCE(A.Dept, K.Dept) AS Dept,
       CAST(CASE WHEN A.DriverID IS NULL OR A.InPayroll = 1 THEN 1 ELSE 0 END AS bit) AS InPayroll,
       W.WFrom AS WindowFrom, W.WTo AS WindowTo,
       ISNULL(A.DaysWithData, 0) AS DaysWithData, ISNULL(A.WorkedDays, 0) AS WorkedDays, A.LastWorked,
       A.LegsDays, A.PSGpsDays, A.PNetGpsDays, A.PerformXDays, A.InspectionDays, A.DutyDays, A.DailyTimeDays, A.ViolationDays,
       A.MissingLegsDays, A.MissingPSGpsDays, A.MissingPNetGpsDays, A.MissingPerformXDays, A.MissingInspectionDays,
       A.MissingDutyDays, A.MissingDailyTimeDays,
       A.DaysWithGaps,
       CAST(CASE WHEN A.WorkedDays > 0 THEN 100.0 * (A.WorkedDays - A.DaysWithGaps) / A.WorkedDays END AS decimal(5, 1)) AS CompleteDaysPct,
       A.TractorMismatchDays,
       A.LastLegs, A.LastPSGps, A.LastPNetGps, A.LastPerformX, A.LastInspection, A.LastDuty, A.LastDailyTime, A.LastLogin,
       A.LastViolation, A.LastGate,
       CAST(CASE WHEN A.DriverID IS NULL THEN 'No data from any source'
                 ELSE ISNULL(STUFF(
                        CASE WHEN LA.Legs = 1       AND A.LastLegs IS NULL AND RN.Legs = 0       THEN ', TMW legs'    ELSE '' END
                      + CASE WHEN LA.PSGps = 1      AND A.LastPSGps IS NULL AND RN.PSGps = 0      THEN ', PS GPS'      ELSE '' END
                      + CASE WHEN LA.PNetGps = 1    AND A.LastPNetGps IS NULL AND RN.PNetGps = 0    THEN ', PNet GPS'    ELSE '' END
                      + CASE WHEN LA.PerformX = 1   AND A.LastPerformX IS NULL AND RN.PerformX = 0   THEN ', PerformX'    ELSE '' END
                      + CASE WHEN LA.Inspection = 1 AND A.LastInspection IS NULL AND RN.Inspection = 0 THEN ', Inspection'  ELSE '' END
                      + CASE WHEN LA.Duty = 1       AND A.LastDuty IS NULL AND RN.Duty = 0       THEN ', Duty status' ELSE '' END
                      + CASE WHEN LA.DailyTime = 1  AND A.LastDailyTime IS NULL AND RN.DailyTime = 0  THEN ', Daily time'  ELSE '' END, 1, 2, ''), '') END
            AS varchar(150)) AS NeverSeen,
       CAST(ISNULL(STUFF(
              CASE WHEN A.LastPSGps      < DATEADD(day, -3, A.LastWorked) AND RN.PSGps = 0 THEN ', PS GPS'      ELSE '' END
            + CASE WHEN A.LastPNetGps    < DATEADD(day, -3, A.LastWorked) AND RN.PNetGps = 0 THEN ', PNet GPS'    ELSE '' END
            + CASE WHEN A.LastPerformX   < DATEADD(day, -3, A.LastWorked) AND RN.PerformX = 0 THEN ', PerformX'    ELSE '' END
            + CASE WHEN A.LastInspection < DATEADD(day, -3, A.LastWorked) AND RN.Inspection = 0 THEN ', Inspection'  ELSE '' END
            + CASE WHEN A.LastDuty       < DATEADD(day, -3, A.LastWorked) AND RN.Duty = 0 THEN ', Duty status' ELSE '' END
            + CASE WHEN A.LastDailyTime  < DATEADD(day, -3, A.LastWorked) AND RN.DailyTime = 0 THEN ', Daily time'  ELSE '' END, 1, 2, ''), '')
            AS varchar(150)) AS StoppedSources,
       CAST(ISNULL(DS.ICDriver, 0) AS bit) AS ICDriver, DS.BrokerUnit, DS.DriverType,     -- I/C: paid through a broker (2026-11-30)
       DS.LastDay, DS.LeftBecause,
       CAST(CASE WHEN DS.LastDay IS NOT NULL AND A.LastWorked > DS.LastDay THEN 1 ELSE 0 END AS bit) AS ActiveAfterLastDay
FROM K
CROSS JOIN W
CROSS JOIN LiveAny LA
CROSS JOIN RN
LEFT JOIN A ON A.DriverID = K.DriverID
LEFT JOIN dbo.DataCoverageDriverStatus DS ON DS.DriverID = K.DriverID;
GO
