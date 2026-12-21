/*
    02_SpeedGauge_Views_Procs.sql   (2026-11-12)   Run on CnySQL1 in DBA as an admin, after 01. Safe to re-run.

      vSpeedGaugeIncident         incidents with driver name, TMW driver ID (the report's driver_id) and the
                                  PeopleNet driver ID (DriverAssetInfo by TMW ID)
      vSpeedGaugeDriverScore      monthly driver scores with name and TMW driver ID (SpeedGauge reported driver ID)
      vSpeedGaugeDriverScoreNow   each driver's latest score
      vSpeedGaugeFeedStatus       one row per loader job, IsStale = 1 when 3 intervals have passed
      usp_SpeedGaugePurge         nightly: incidents, summaries, driver trends older than @Years, raw CSV older than @RawKeepDays
*/
USE [DBA];
GO

IF OBJECT_ID('dbo.vSpeedGaugeIncident', 'V') IS NOT NULL DROP VIEW dbo.vSpeedGaugeIncident;
GO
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

IF OBJECT_ID('dbo.vSpeedGaugeDriverScore', 'V') IS NOT NULL DROP VIEW dbo.vSpeedGaugeDriverScore;
GO
CREATE VIEW dbo.vSpeedGaugeDriverScore
AS
SELECT S.DriverID AS SpeedGaugeDriverID, D.Name AS DriverName, UPPER(D.ReportedDriverID) AS TMWDriverID,
       S.Period, CAST(S.Period + '-01' AS date) AS PeriodStart,
       S.Score, S.Percentile, S.FleetMin, S.FleetP25, S.FleetMedian, S.FleetP75, S.FleetMax, S.LoadedAt
FROM dbo.SpeedGaugeDriverScore S
LEFT JOIN dbo.SpeedGaugeDriver D ON D.DriverID = S.DriverID;
GO

IF OBJECT_ID('dbo.vSpeedGaugeDriverScoreNow', 'V') IS NOT NULL DROP VIEW dbo.vSpeedGaugeDriverScoreNow;
GO
CREATE VIEW dbo.vSpeedGaugeDriverScoreNow
AS
SELECT V.*
FROM dbo.vSpeedGaugeDriverScore V
WHERE V.Period = (SELECT MAX(S2.Period) FROM dbo.SpeedGaugeDriverScore S2 WHERE S2.DriverID = V.SpeedGaugeDriverID);
GO

IF OBJECT_ID('dbo.vSpeedGaugeFeedStatus', 'V') IS NOT NULL DROP VIEW dbo.vSpeedGaugeFeedStatus;
GO
CREATE VIEW dbo.vSpeedGaugeFeedStatus
AS
SELECT Feed, ExpectedEveryMin, LastAttemptAt, LastSuccessAt, LastRows, LastStatus, LastMessage,
       DATEDIFF(minute, LastSuccessAt, GETDATE()) AS MinutesSinceSuccess,
       CAST(CASE WHEN LastSuccessAt IS NULL OR DATEDIFF(minute, LastSuccessAt, GETDATE()) > 3 * ISNULL(ExpectedEveryMin, 1440)
                 THEN 1 ELSE 0 END AS bit) AS IsStale
FROM dbo.SpeedGaugeFeed
WHERE Feed NOT LIKE '[_]%';
GO

IF OBJECT_ID('dbo.usp_SpeedGaugePurge', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_SpeedGaugePurge;
GO
CREATE PROCEDURE dbo.usp_SpeedGaugePurge
    @Years int = 3,
    @RawKeepDays int = 400
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Cut datetime = DATEADD(year, -@Years, GETDATE()), @RawCut datetime = DATEADD(day, -@RawKeepDays, GETDATE());
    DECLARE @Inc int, @Sum int, @Raw int;
    DELETE FROM dbo.SpeedGaugeIncident WHERE IncidentTime < @Cut;            SET @Inc = @@ROWCOUNT;
    DELETE S FROM dbo.SpeedGaugeSummaryRow S JOIN dbo.SpeedGaugeReport R ON R.ReportID = S.ReportID
    WHERE R.ReportDate < @Cut;                                               SET @Sum = @@ROWCOUNT;
    DELETE FROM dbo.SpeedGaugeVehicleSummary WHERE PeriodEnd < @Cut;          SET @Sum = @Sum + @@ROWCOUNT;
    DELETE FROM dbo.SpeedGaugeDriverTrend WHERE PeriodEnd < @Cut;             SET @Sum = @Sum + @@ROWCOUNT;
    UPDATE dbo.SpeedGaugeReport SET Content = NULL WHERE Content IS NOT NULL AND LoadedAt < @RawCut;   SET @Raw = @@ROWCOUNT;
    SELECT @Inc AS IncidentsPurged, @Sum AS SummaryRowsPurged, @Raw AS RawReportsCleared;
END
GO

GRANT EXECUTE ON dbo.usp_SpeedGaugePurge TO [import_svc];
GO
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.SpeedGaugeGroup TO [report_ro]; GRANT SELECT ON dbo.SpeedGaugeDriver TO [report_ro];
            GRANT SELECT ON dbo.SpeedGaugeDriverScore TO [report_ro]; GRANT SELECT ON dbo.SpeedGaugeFleetScore TO [report_ro];
            GRANT SELECT ON dbo.SpeedGaugeReport TO [report_ro]; GRANT SELECT ON dbo.SpeedGaugeIncident TO [report_ro];
            GRANT SELECT ON dbo.SpeedGaugeSummaryRow TO [report_ro]; GRANT SELECT ON dbo.SpeedGaugeVehicleSummary TO [report_ro]; GRANT SELECT ON dbo.SpeedGaugeDriverTrend TO [report_ro]; GRANT SELECT ON dbo.SpeedGaugeFeed TO [report_ro];
            GRANT SELECT ON dbo.vSpeedGaugeIncident TO [report_ro]; GRANT SELECT ON dbo.vSpeedGaugeDriverScore TO [report_ro];
            GRANT SELECT ON dbo.vSpeedGaugeDriverScoreNow TO [report_ro]; GRANT SELECT ON dbo.vSpeedGaugeFeedStatus TO [report_ro];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
    EXEC (N'GRANT SELECT ON dbo.SpeedGaugeGroup TO [reporting_svc]; GRANT SELECT ON dbo.SpeedGaugeDriver TO [reporting_svc];
            GRANT SELECT ON dbo.SpeedGaugeDriverScore TO [reporting_svc]; GRANT SELECT ON dbo.SpeedGaugeFleetScore TO [reporting_svc];
            GRANT SELECT ON dbo.SpeedGaugeReport TO [reporting_svc]; GRANT SELECT ON dbo.SpeedGaugeIncident TO [reporting_svc];
            GRANT SELECT ON dbo.SpeedGaugeSummaryRow TO [reporting_svc]; GRANT SELECT ON dbo.SpeedGaugeVehicleSummary TO [reporting_svc]; GRANT SELECT ON dbo.SpeedGaugeDriverTrend TO [reporting_svc]; GRANT SELECT ON dbo.SpeedGaugeFeed TO [reporting_svc];
            GRANT SELECT ON dbo.vSpeedGaugeIncident TO [reporting_svc]; GRANT SELECT ON dbo.vSpeedGaugeDriverScore TO [reporting_svc];
            GRANT SELECT ON dbo.vSpeedGaugeDriverScoreNow TO [reporting_svc]; GRANT SELECT ON dbo.vSpeedGaugeFeedStatus TO [reporting_svc];');
GO
