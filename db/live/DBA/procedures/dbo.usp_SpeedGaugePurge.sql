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
