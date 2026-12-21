CREATE VIEW dbo.vSpeedGaugeDriverScore
AS
SELECT S.DriverID AS SpeedGaugeDriverID, D.Name AS DriverName, UPPER(D.ReportedDriverID) AS TMWDriverID,
       S.Period, CAST(S.Period + '-01' AS date) AS PeriodStart,
       S.Score, S.Percentile, S.FleetMin, S.FleetP25, S.FleetMedian, S.FleetP75, S.FleetMax, S.LoadedAt
FROM dbo.SpeedGaugeDriverScore S
LEFT JOIN dbo.SpeedGaugeDriver D ON D.DriverID = S.DriverID;
GO
