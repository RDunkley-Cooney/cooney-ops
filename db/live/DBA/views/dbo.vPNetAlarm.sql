CREATE VIEW dbo.vPNetAlarm
AS
SELECT A.AlarmID, A.AlarmTypeID, COALESCE(T.AlarmType, A.AlarmType) AS AlarmType, A.VehicleNumber,
       A.AlarmTimeLocal, A.AlarmTimeUTC, A.Location, A.Latitude, A.Longitude,
       UPPER(A.DriverID) AS DriverID, A.GPSQuality, A.OdometerMiles,
       A.SettingType, A.Threshold, A.ThresholdUnit, A.DelaySec, A.ResetMiles,
       A.FuelPctAtOff, A.FuelPctAtOn, A.FuelDropTriggerPct,
       CAST(CASE WHEN A.FuelPctAtOff IS NOT NULL AND A.FuelPctAtOn IS NOT NULL THEN A.FuelPctAtOff - A.FuelPctAtOn END
            AS decimal(5,1)) AS FuelDropPct,
       A.Settings, A.PacketID, A.LoadedAt
FROM dbo.PNetAlarm A
LEFT JOIN dbo.PNetAlarmType T ON T.AlarmTypeID = A.AlarmTypeID;
GO
