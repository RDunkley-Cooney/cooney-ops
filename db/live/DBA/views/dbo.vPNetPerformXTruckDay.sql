CREATE VIEW dbo.vPNetPerformXTruckDay
AS
WITH P AS (
    SELECT X.*, CAST(X.StartTimeLocal AS date) AS DayLocal,
           CASE WHEN X.eo < X.so THEN 1 ELSE 0 END AS Suspect,
           ROW_NUMBER() OVER (PARTITION BY X.VehicleNumber, CAST(X.StartTimeLocal AS date) ORDER BY X.StartTime DESC) AS LastRn
    FROM dbo.PNetPerformX AS X
    WHERE X.StartTimeLocal IS NOT NULL
), D AS (
    SELECT P.VehicleNumber, P.DayLocal,
           MIN(P.StartTimeLocal) AS StartDateTime, MAX(P.EndTimeLocal) AS EndDateTime,
           MIN(CASE WHEN P.Suspect = 0 THEN P.so END) / 10.0 AS OdoStartMi,
           MAX(CASE WHEN P.Suspect = 0 THEN P.eo END) / 10.0 AS OdoEndMi,
           SUM(CASE WHEN P.Suspect = 0 THEN P.eo - P.so END) / 10.0 AS Mi,
           SUM(P.gof) / 1000.0 AS FuelGal, SUM(P.ptof) / 1000.0 AS PTOGal,
           SUM(P.sif) / 1000.0 AS ShortIdleGal, SUM(P.lif) / 1000.0 AS LongIdleGal,
           SUM(P.tgf) / 1000.0 AS TopGearGal, SUM(P.tgd) / 10.0 AS TopGearMi,
           SUM(P.cf) / 1000.0 AS CruiseGal, SUM(P.cd) / 10.0 AS CruiseMi,
           SUM(P.et) AS EngineSec, SUM(P.mt) AS MovingSec, SUM(P.sit) AS ShortIdleSec, SUM(P.lit) AS LongIdleSec,
           SUM(P.ptot) AS PTOSec, SUM(P.os) AS OverSpeedSec, SUM(P.es) AS ExcessSpeedSec, SUM(P.[or]) AS OverRpmSec,
           SUM(P.tgt) AS TopGearSec, SUM(P.ct) AS CruiseSec, SUM(P.sbt) AS SeatBeltSec, SUM(P.ba) AS Brakes,
           MAX(CASE WHEN P.LastRn = 1 THEN P.fl1 END) AS Fl1, MAX(CASE WHEN P.LastRn = 1 THEN P.fl2 END) AS Fl2,
           MAX(CASE WHEN P.LastRn = 1 THEN P.efl END) AS Def,
           COUNT(*) AS Periods, SUM(P.Suspect) AS SuspectPeriods, MAX(P.LoadedAt) AS LoadedAt,
           STUFF((SELECT DISTINCT ', ' + UPPER(P2.drid) FROM dbo.PNetPerformX AS P2
                  WHERE P2.VehicleNumber = P.VehicleNumber AND CAST(P2.StartTimeLocal AS date) = P.DayLocal AND P2.drid IS NOT NULL
                  FOR XML PATH('')), 1, 2, '') AS DriverIDs
    FROM P
    GROUP BY P.VehicleNumber, P.DayLocal
)
SELECT CAST(D.VehicleNumber AS varchar(6)) AS VehicleNumber,
       CAST('CTL' AS varchar(3)) AS VehicleCompany,
       T.VehicleType,
       D.StartDateTime, D.DayLocal AS StartDate, D.EndDateTime, CAST(D.EndDateTime AS date) AS EndDate,
       CAST(D.OdoStartMi AS decimal(10,1)) AS OdometerStart,
       CAST(D.OdoStartMi * 1.609344 AS decimal(10,1)) AS OdometerStartKm,
       CAST(D.OdoEndMi AS decimal(10,1)) AS OdometerEnd,
       CAST(D.OdoEndMi * 1.609344 AS decimal(10,1)) AS OdometerEndKm,
       CAST(ISNULL(D.Mi, 0) AS decimal(8,1)) AS MilesCalculated,
       CAST(ISNULL(D.Mi, 0) * 1.609344 AS decimal(8,1)) AS KilometersCalculated,
       CAST(ISNULL(D.FuelGal, 0) AS decimal(8,3)) AS FuelG,
       CAST(ISNULL(D.FuelGal, 0) * 3.785411784 AS decimal(8,3)) AS FuelL,
       CAST(ISNULL(D.FuelGal, 0) - ISNULL(D.PTOGal, 0) - ISNULL(D.ShortIdleGal, 0) - ISNULL(D.LongIdleGal, 0) AS decimal(8,3)) AS MovingFuelUsedGallons,
       CAST((ISNULL(D.FuelGal, 0) - ISNULL(D.PTOGal, 0) - ISNULL(D.ShortIdleGal, 0) - ISNULL(D.LongIdleGal, 0)) * 3.785411784 AS decimal(8,3)) AS MovingFuelUsedLitres,
       CAST(ISNULL(D.PTOGal, 0) AS decimal(8,3)) AS PTOFuelG, CAST(ISNULL(D.PTOGal, 0) * 3.785411784 AS decimal(8,3)) AS PTOFuelL,
       CAST(ISNULL(D.ShortIdleGal, 0) AS decimal(8,3)) AS ShortIdleFuelG, CAST(ISNULL(D.ShortIdleGal, 0) * 3.785411784 AS decimal(8,3)) AS ShortIdleFuelL,
       CAST(ISNULL(D.LongIdleGal, 0) AS decimal(8,3)) AS LongIdleFuelG, CAST(ISNULL(D.LongIdleGal, 0) * 3.785411784 AS decimal(8,3)) AS LongIdleFuelL,
       CAST(CASE WHEN D.FuelGal > 0 THEN D.Mi / D.FuelGal ELSE 0 END AS decimal(8,2)) AS FuelEconomyMPG,
       CAST(CASE WHEN D.FuelGal > 0 AND D.Mi > 0 THEN 235.214583 / (D.Mi / D.FuelGal) ELSE 0 END AS decimal(8,2)) AS FuelEconomyL100km,
       CAST(CASE WHEN D.FuelGal - ISNULL(D.PTOGal, 0) - ISNULL(D.ShortIdleGal, 0) - ISNULL(D.LongIdleGal, 0) > 0
                 THEN D.Mi / (D.FuelGal - ISNULL(D.PTOGal, 0) - ISNULL(D.ShortIdleGal, 0) - ISNULL(D.LongIdleGal, 0)) ELSE 0 END AS decimal(8,2)) AS MovingFuelEconomyMPG,
       CAST(CASE WHEN D.FuelGal - ISNULL(D.PTOGal, 0) - ISNULL(D.ShortIdleGal, 0) - ISNULL(D.LongIdleGal, 0) > 0 AND D.Mi > 0
                 THEN 235.214583 / (D.Mi / (D.FuelGal - ISNULL(D.PTOGal, 0) - ISNULL(D.ShortIdleGal, 0) - ISNULL(D.LongIdleGal, 0))) ELSE 0 END AS decimal(8,2)) AS MovingFuelEconomyL100km,
       CAST(CASE WHEN D.TopGearGal > 0 THEN D.TopGearMi / D.TopGearGal ELSE 0 END AS decimal(8,2)) AS TopGearFuelEconomyMPG,
       CAST(CASE WHEN D.TopGearGal > 0 AND D.TopGearMi > 0 THEN 235.214583 / (D.TopGearMi / D.TopGearGal) ELSE 0 END AS decimal(8,2)) AS TopGearFuelEconomyL100km,
       CAST(CASE WHEN D.CruiseGal > 0 THEN D.CruiseMi / D.CruiseGal ELSE 0 END AS decimal(8,2)) AS CruiseFuelEconomyMPG,
       CAST(CASE WHEN D.CruiseGal > 0 AND D.CruiseMi > 0 THEN 235.214583 / (D.CruiseMi / D.CruiseGal) ELSE 0 END AS decimal(8,2)) AS CruiseFuelEconomyL100km,
       CAST(ISNULL(D.MovingSec, 0) AS int) AS MovingTimeSeconds,
       CAST(ROUND(ISNULL(D.MovingSec, 0) / 60.0, 0) AS decimal(5,0)) AS MovingTimeMinutes,
       CAST(CASE WHEN D.EngineSec > 0 THEN 100.0 * D.MovingSec / D.EngineSec ELSE 0 END AS decimal(6,2)) AS MovingTimePercent,
       CAST(ISNULL(D.EngineSec, 0) AS int) AS EngineTimeSeconds,
       CAST(ROUND(ISNULL(D.EngineSec, 0) / 60.0, 0) AS decimal(5,0)) AS EngineTimeMinutes,
       CAST(CASE WHEN DATEDIFF(second, D.StartDateTime, D.EndDateTime) > 0
                 THEN 100.0 * D.EngineSec / DATEDIFF(second, D.StartDateTime, D.EndDateTime) ELSE 0 END AS decimal(6,2)) AS EngineTimePercent,
       CAST(ISNULL(D.ShortIdleSec, 0) AS int) AS ShortIdleTimeSeconds,
       CAST(ROUND(ISNULL(D.ShortIdleSec, 0) / 60.0, 0) AS decimal(5,0)) AS ShortIdleTimeMinutes,
       CAST(CASE WHEN D.EngineSec > 0 THEN 100.0 * D.ShortIdleSec / D.EngineSec ELSE 0 END AS decimal(6,2)) AS ShortIdlePercent,
       CAST(ISNULL(D.LongIdleSec, 0) AS int) AS LongIdleTimeSeconds,
       CAST(ROUND(ISNULL(D.LongIdleSec, 0) / 60.0, 0) AS decimal(5,0)) AS LongIdleTimeMinutes,
       CAST(CASE WHEN D.EngineSec > 0 THEN 100.0 * D.LongIdleSec / D.EngineSec ELSE 0 END AS decimal(6,2)) AS LongIdlePercent,
       CAST(ISNULL(D.ShortIdleSec, 0) + ISNULL(D.LongIdleSec, 0) AS int) AS TotalIdleTimeSeconds,
       CAST(ROUND((ISNULL(D.ShortIdleSec, 0) + ISNULL(D.LongIdleSec, 0)) / 60.0, 0) AS decimal(5,0)) AS TotalIdleTimeMinutes,
       CAST(CASE WHEN D.EngineSec > 0 THEN 100.0 * (ISNULL(D.ShortIdleSec, 0) + ISNULL(D.LongIdleSec, 0)) / D.EngineSec ELSE 0 END AS decimal(6,2)) AS TotalIdlePercent,
       CAST(ISNULL(D.PTOSec, 0) AS int) AS PTOTimeSeconds,
       CAST(ROUND(ISNULL(D.PTOSec, 0) / 60.0, 0) AS decimal(5,0)) AS PTOTimeMinutes,
       CAST(CASE WHEN D.EngineSec > 0 THEN 100.0 * D.PTOSec / D.EngineSec ELSE 0 END AS decimal(6,2)) AS PTOPercent,
       CAST(ISNULL(D.OverSpeedSec, 0) AS int) AS OverSpeedTimeSeconds,
       CAST(ROUND(ISNULL(D.OverSpeedSec, 0) / 60.0, 0) AS decimal(5,0)) AS OverSpeedTimeMinutes,
       CAST(CASE WHEN D.EngineSec > 0 THEN 100.0 * D.OverSpeedSec / D.EngineSec ELSE 0 END AS decimal(6,2)) AS OverSpeedPercent,
       CAST(ISNULL(D.ExcessSpeedSec, 0) AS int) AS ExcessSpeedTimeSeconds,
       CAST(ROUND(ISNULL(D.ExcessSpeedSec, 0) / 60.0, 0) AS decimal(5,0)) AS ExcessSpeedTimeMinutes,
       CAST(CASE WHEN D.EngineSec > 0 THEN 100.0 * D.ExcessSpeedSec / D.EngineSec ELSE 0 END AS decimal(6,2)) AS ExcessSpeedPercent,
       CAST(ISNULL(D.OverRpmSec, 0) AS int) AS OverRpmTimeSeconds,
       CAST(ROUND(ISNULL(D.OverRpmSec, 0) / 60.0, 0) AS decimal(5,0)) AS OverRpmTimeMinutes,
       CAST(CASE WHEN D.EngineSec > 0 THEN 100.0 * D.OverRpmSec / D.EngineSec ELSE 0 END AS decimal(6,2)) AS OverRpmPercent,
       CAST(ISNULL(D.TopGearSec, 0) AS int) AS TopGearTimeSeconds,
       CAST(ROUND(ISNULL(D.TopGearSec, 0) / 60.0, 0) AS decimal(5,0)) AS TopGearTimeMinutes,
       CAST(CASE WHEN D.MovingSec > 0 THEN 100.0 * D.TopGearSec / D.MovingSec ELSE 0 END AS decimal(6,2)) AS TopGearTimePercent,
       CAST(CASE WHEN D.MovingSec > 0 THEN 100.0 * D.CruiseSec / D.MovingSec ELSE 0 END AS decimal(6,2)) AS CruiseTimePercent,
       CAST(ISNULL(D.Brakes, 0) AS int) AS BrakeApplications,
       CAST(CASE WHEN D.Mi > 0 THEN D.Brakes / D.Mi ELSE 0 END AS decimal(5,2)) AS BrakeAppliedMile,
       CAST(CASE WHEN D.Mi > 0 THEN D.Brakes / D.Mi / 1.609344 ELSE 0 END AS decimal(5,2)) AS BrakeAppliedKm,
       CAST(CASE WHEN D.MovingSec > 0 THEN 100.0 * D.SeatBeltSec / D.MovingSec END AS decimal(6,2)) AS SeatBeltPercent,
       CAST(NULL AS decimal(6,2)) AS SeatBeltReportedPercent,
       CAST(D.Fl1 AS decimal(6,2)) AS FuelLevel1Percent,
       CAST(D.Fl2 AS decimal(6,2)) AS FuelLevel2Percent,
       CAST(D.Def AS decimal(6,2)) AS ExhaustFuelTankLevelPercent,
       CAST(NULL AS varchar(500)) AS Notes,
       D.LoadedAt AS ImportDateTime,
       CAST(D.DriverIDs AS varchar(200)) AS DriverIDs,
       D.Periods, D.SuspectPeriods
FROM D
OUTER APPLY (SELECT TOP 1 X.VehicleType FROM dbo.PNetTruckData AS X        -- truck type from the CSV import
             WHERE X.VehicleNumber = D.VehicleNumber AND X.VehicleType IS NOT NULL
             ORDER BY X.StartDateTime DESC) AS T;
GO
