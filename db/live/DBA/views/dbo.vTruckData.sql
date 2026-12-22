CREATE VIEW dbo.vTruckData
AS
SELECT CAST('CSV' AS varchar(8)) AS Source,
       T.id, T.VehicleNumber, T.VehicleCompany, T.VehicleType,
       T.StartDateTime, T.StartDate, T.EndDateTime, T.EndDate,
       T.OdometerStart, T.OdometerStartKm, T.OdometerEnd, T.OdometerEndKm, T.MilesCalculated, T.KilometersCalculated,
       T.FuelG, T.FuelL, T.MovingFuelUsedGallons, T.MovingFuelUsedLitres, T.PTOFuelG, T.PTOFuelL,
       T.ShortIdleFuelG, T.ShortIdleFuelL, T.LongIdleFuelG, T.LongIdleFuelL,
       T.FuelEconomyMPG, T.FuelEconomyL100km, CAST(T.MovingFuelEconomyMPG AS varchar(100)) AS MovingFuelEconomyMPG,
       T.MovingFuelEconomyL100km, T.TopGearFuelEconomyMPG, T.TopGearFuelEconomyL100km, T.CruiseFuelEconomyMPG, T.CruiseFuelEconomyL100km,
       T.MovingTimeSeconds, T.MovingTimeMinutes, T.MovingTimePercent, T.EngineTimeSeconds, T.EngineTimeMinutes, T.EngineTimePercent,
       T.ShortIdleTimeSeconds, T.ShortIdleTimeMinutes, T.ShortIdlePercent, T.LongIdleTimeSeconds, T.LongIdleTimeMinutes, T.LongIdlePercent,
       T.TotalIdleTimeSeconds, T.TotalIdleTimeMinutes, T.TotalIdlePercent, T.PTOTimeSeconds, T.PTOTimeMinutes, T.PTOPercent,
       T.OverSpeedTimeSeconds, T.OverSpeedTimeMinutes, T.OverSpeedPercent, T.ExcessSpeedTimeSeconds, T.ExcessSpeedTimeMinutes, T.ExcessSpeedPercent,
       T.OverRpmTimeSeconds, T.OverRpmTimeMinutes, T.OverRpmPercent, T.TopGearTimeSeconds, T.TopGearTimeMinutes, T.TopGearTimePercent,
       T.CruiseTimePercent, T.BrakeApplications, T.BrakeAppliedMile, T.BrakeAppliedKm,
       T.SeatBeltPercent, T.SeatBeltReportedPercent, T.FuelLevel1Percent, T.FuelLevel2Percent, T.ExhaustFuelTankLevelPercent,
       T.Notes, T.ImportDateTime,
       CAST(DATEDIFF(minute, T.StartDateTime, T.EndDateTime) / 60.0 AS decimal(6,2)) AS WindowHours,
       CAST(CASE WHEN DATEDIFF(hour, T.StartDateTime, T.EndDateTime) > 25 THEN 1 ELSE 0 END AS bit) AS OverlapsNextRow,
       CAST(CASE WHEN T.OdometerEnd >= T.OdometerStart THEN T.OdometerEnd - T.OdometerStart END AS decimal(10,1)) AS MilesByOdometer,
       CAST(NULL AS varchar(200)) AS DriverIDs
FROM dbo.PNetTruckData AS T
WHERE T.StartDate < '20261111'                       -- @Cutover
UNION ALL
SELECT CAST('PerformX' AS varchar(8)),
       CAST(NULL AS int), X.VehicleNumber, X.VehicleCompany, X.VehicleType,
       X.StartDateTime, X.StartDate, X.EndDateTime, X.EndDate,
       X.OdometerStart, X.OdometerStartKm, X.OdometerEnd, X.OdometerEndKm, X.MilesCalculated, X.KilometersCalculated,
       X.FuelG, X.FuelL, X.MovingFuelUsedGallons, X.MovingFuelUsedLitres, X.PTOFuelG, X.PTOFuelL,
       X.ShortIdleFuelG, X.ShortIdleFuelL, X.LongIdleFuelG, X.LongIdleFuelL,
       X.FuelEconomyMPG, X.FuelEconomyL100km, CAST(X.MovingFuelEconomyMPG AS varchar(100)),
       X.MovingFuelEconomyL100km, X.TopGearFuelEconomyMPG, X.TopGearFuelEconomyL100km, X.CruiseFuelEconomyMPG, X.CruiseFuelEconomyL100km,
       X.MovingTimeSeconds, X.MovingTimeMinutes, X.MovingTimePercent, X.EngineTimeSeconds, X.EngineTimeMinutes, X.EngineTimePercent,
       X.ShortIdleTimeSeconds, X.ShortIdleTimeMinutes, X.ShortIdlePercent, X.LongIdleTimeSeconds, X.LongIdleTimeMinutes, X.LongIdlePercent,
       X.TotalIdleTimeSeconds, X.TotalIdleTimeMinutes, X.TotalIdlePercent, X.PTOTimeSeconds, X.PTOTimeMinutes, X.PTOPercent,
       X.OverSpeedTimeSeconds, X.OverSpeedTimeMinutes, X.OverSpeedPercent, X.ExcessSpeedTimeSeconds, X.ExcessSpeedTimeMinutes, X.ExcessSpeedPercent,
       X.OverRpmTimeSeconds, X.OverRpmTimeMinutes, X.OverRpmPercent, X.TopGearTimeSeconds, X.TopGearTimeMinutes, X.TopGearTimePercent,
       X.CruiseTimePercent, X.BrakeApplications, X.BrakeAppliedMile, X.BrakeAppliedKm,
       X.SeatBeltPercent, X.SeatBeltReportedPercent, X.FuelLevel1Percent, X.FuelLevel2Percent, X.ExhaustFuelTankLevelPercent,
       X.Notes, X.ImportDateTime,
       CAST(DATEDIFF(minute, X.StartDateTime, X.EndDateTime) / 60.0 AS decimal(6,2)),
       CAST(0 AS bit),
       CAST(CASE WHEN X.OdometerEnd >= X.OdometerStart THEN X.OdometerEnd - X.OdometerStart END AS decimal(10,1)),
       X.DriverIDs
FROM dbo.vPNetPerformXTruckDay AS X
WHERE X.StartDate >= '20261111';                    -- @Cutover
GO
