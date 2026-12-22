CREATE VIEW dbo.vSpeedGaugeIncident
AS
SELECT I.IncidentID, I.IncidentTime, CAST(I.IncidentTime AS date) AS IncidentDate,
       I.Vehicle, I.VehicleType,
       COALESCE(I.Driver, D.Name) AS DriverName, I.TMWDriverID, A.PNetDriverID,
       COALESCE(I.SgDriverID, D.DriverID) AS SpeedGaugeDriverID,
       I.SpeedLimit, I.Speed, I.OverLimit, I.SpeedUnit, I.Heading, I.Location,
       I.Latitude, I.Longitude, I.MapUrl, I.SpeedType, I.SpeedCap, I.CustomSpeedRestriction, I.Extra,
       R.ReportType AS SourceReport, R.TimeZoneText, I.LoadedAt
FROM dbo.SpeedGaugeIncident I
JOIN dbo.SpeedGaugeReport R ON R.ReportID = I.FirstReportID
LEFT JOIN dbo.SpeedGaugeDriver D ON D.DriverID = I.SgDriverID
OUTER APPLY (SELECT TOP 1 CAST(DA.PNetDriverID AS varchar(50)) AS PNetDriverID
             FROM dbo.DriverAssetInfo DA
             WHERE UPPER(LTRIM(RTRIM(CAST(DA.[ID] AS varchar(50))))) = I.TMWDriverID) A;
GO
