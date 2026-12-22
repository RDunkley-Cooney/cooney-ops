CREATE VIEW dbo.vDataCoverageTrailerSummary
AS
WITH W AS (SELECT MIN(CovDate) AS WFrom, MAX(CovDate) AS WTo FROM dbo.DataCoverageTrailerDay),
A AS (
    SELECT TrailerKey, MAX(CAST(InFleet AS tinyint)) AS InFleet, MAX(TrailerType) AS TrailerType,
           SUM(CASE WHEN DayStatus <> 'No data' THEN 1 ELSE 0 END) AS DaysWithData, SUM(CAST(Worked AS int)) AS WorkedDays,
           SUM(CASE WHEN DayStatus = 'In shop' THEN 1 ELSE 0 END) AS InShopDays,
           SUM(CASE WHEN DayStatus = 'No data' THEN 1 ELSE 0 END) AS NoDataDays,
           MAX(CASE WHEN Worked = 1 THEN CovDate END) AS LastWorked,
           SUM(CASE WHEN Worked = 1 AND Legs = 1 THEN 1 ELSE 0 END) AS LegsDays,
           SUM(CASE WHEN Worked = 1 AND PSGps = 1 THEN 1 ELSE 0 END) AS PSGpsDays,
           SUM(CASE WHEN Worked = 1 AND Inspection = 1 THEN 1 ELSE 0 END) AS InspectionDays,
           SUM(CAST(MissingLegs AS int)) AS MissingLegsDays, SUM(CAST(MissingPSGps AS int)) AS MissingPSGpsDays,
           SUM(CAST(MissingInspection AS int)) AS MissingInspectionDays,
           SUM(CASE WHEN MissingCount > 0 THEN 1 ELSE 0 END) AS DaysWithGaps,
           SUM(CAST(TractorMismatch AS int)) AS TractorMismatchDays,
           MAX(CASE WHEN Legs = 1 THEN CovDate END) AS LastLegs, MAX(CASE WHEN TrailerEvents = 1 THEN CovDate END) AS LastHookDrop,
           MAX(CASE WHEN PSGps = 1 THEN CovDate END) AS LastPSGps, MAX(CASE WHEN Inspection = 1 THEN CovDate END) AS LastInspection,
           MAX(CASE WHEN WorkOrder = 1 THEN CovDate END) AS LastWorkOrder, MAX(CASE WHEN Wash = 1 THEN CovDate END) AS LastWash,
           MAX(CASE WHEN Gate = 1 THEN CovDate END) AS LastGate
    FROM dbo.vDataCoverageTrailerDay GROUP BY TrailerKey
)
SELECT A.TrailerKey, CAST(A.InFleet AS bit) AS InFleet, A.TrailerType, W.WFrom AS WindowFrom, W.WTo AS WindowTo,
       A.DaysWithData, A.WorkedDays, A.LastWorked, A.InShopDays, A.NoDataDays,
       A.LegsDays, A.PSGpsDays, A.InspectionDays, A.MissingLegsDays, A.MissingPSGpsDays, A.MissingInspectionDays, A.DaysWithGaps,
       CAST(CASE WHEN A.WorkedDays > 0 THEN 100.0 * (A.WorkedDays - A.DaysWithGaps) / A.WorkedDays END AS decimal(5, 1)) AS CompleteDaysPct,
       A.TractorMismatchDays,
       S.TMTStatus, S.AnnualDueDate, S.WorstDuePct, S.WorstPM, S.OpenWorkOrders AS OpenWorkOrdersNow,
       A.LastLegs, A.LastHookDrop, A.LastPSGps, A.LastInspection, A.LastWorkOrder, A.LastWash, A.LastGate,
       CAST(CASE WHEN A.DaysWithData = 0 THEN 'No data from any source' ELSE '' END AS varchar(30)) AS NoData
FROM A
CROSS JOIN W
LEFT JOIN dbo.DataCoverageUnitStatus S ON S.Kind = 'Trailer' AND S.UnitKey = A.TrailerKey;
GO
