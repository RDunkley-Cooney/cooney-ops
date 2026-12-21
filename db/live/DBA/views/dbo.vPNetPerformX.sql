CREATE VIEW dbo.vPNetPerformX
AS
SELECT P.VehicleNumber, P.StartTimeLocal AS StartTime, P.EndTimeLocal AS EndTime,
       P.StartTime AS StartTimeUTC, P.EndTime AS EndTimeUTC, P.VIN,
       UPPER(P.drid) AS DriverID, P.dfn AS DriverName,
       CAST(P.so / 10.0 AS decimal(12,1)) AS OdometerStartMiles,
       CAST(P.eo / 10.0 AS decimal(12,1)) AS OdometerEndMiles,
       CAST(CASE WHEN P.eo >= P.so THEN (P.eo - P.so) / 10.0 END AS decimal(10,1)) AS Miles,
       CAST(CASE WHEN P.eo >= P.so THEN (P.eo - P.so) / 10.0 * 1.609344 END AS decimal(10,1)) AS Km,
       CAST(CASE WHEN P.eo < P.so THEN 1 ELSE 0 END AS bit) AS OdometerWentDown,       -- suspect report
       CAST(P.gof / 1000.0 AS decimal(12,3)) AS FuelGallons,
       CAST(P.gof / 1000.0 * 3.785411784 AS decimal(12,2)) AS FuelLitres,
       CAST(CASE WHEN P.gof > 0 AND P.eo > P.so THEN ((P.eo - P.so) / 10.0) / (P.gof / 1000.0) END AS decimal(8,2)) AS MPG,
       CAST(P.et / 3600.0 AS decimal(10,2)) AS EngineHours,
       CAST(P.mt / 3600.0 AS decimal(10,2)) AS MovingHours,
       CAST((ISNULL(P.lit, 0) + ISNULL(P.sit, 0)) / 3600.0 AS decimal(10,2)) AS IdleHours,
       CAST(P.lit / 3600.0 AS decimal(10,2)) AS LongIdleHours, P.lic AS LongIdleCount,
       CAST(P.sit / 3600.0 AS decimal(10,2)) AS ShortIdleHours, P.sic AS ShortIdleCount,
       CAST((ISNULL(P.lif, 0) + ISNULL(P.sif, 0)) / 1000.0 AS decimal(12,3)) AS IdleFuelGallons,
       CAST(P.ptot / 3600.0 AS decimal(10,2)) AS PTOHours, CAST(P.ptof / 1000.0 AS decimal(12,3)) AS PTOFuelGallons,
       P.os AS OverSpeedSec, P.oslt AS OverSpeedLowThrottleSec, P.osht AS OverSpeedHighThrottleSec,
       P.es AS ExcessSpeedSec, P.[or] AS OverRpmSec,
       P.nce AS CruiseEvents, CAST(P.ct / 3600.0 AS decimal(10,2)) AS CruiseHours,
       CAST(P.cd / 10.0 AS decimal(10,1)) AS CruiseMiles, CAST(P.cf / 1000.0 AS decimal(12,3)) AS CruiseFuelGallons,
       P.tgv AS TopGear, CAST(P.tgt / 3600.0 AS decimal(10,2)) AS TopGearHours,
       CAST(P.tgd / 10.0 AS decimal(10,1)) AS TopGearMiles, CAST(P.tgf / 1000.0 AS decimal(12,3)) AS TopGearFuelGallons,
       P.sbt AS SeatBeltSec, P.ba AS BrakeApplications, P.ebc AS JakeBrakeCount,
       P.els AS EngineLoadIdlePct, P.elm AS EngineLoadMovingPct,
       P.fl1 AS FuelLevel1Pct, P.fl2 AS FuelLevel2Pct, P.efl AS DEFLevelPct,
       P.ht AS HeadlightSec, P.sg AS SpeedGovernorMph,
       P.pfs AS ParticulateFilterStatus,
       CASE CAST(P.pfs AS int) WHEN 0 THEN 'Not needed' WHEN 1 THEN 'Requested' WHEN 2 THEN 'Warning' WHEN 3 THEN 'Stop level'
                               WHEN -1 THEN 'Unknown' END AS ParticulateFilter,
       CAST(P.tet * 0.05 AS decimal(12,2)) AS TotalEngineHours,
       P.dsn AS DeviceSerial, P.PacketID, P.LoadedAt
FROM dbo.PNetPerformX P;
GO
