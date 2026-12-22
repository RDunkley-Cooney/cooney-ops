CREATE PROCEDURE dbo.RefreshTelematicsDriverDayVehicles
    @ForceFull BIT = 0
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;

    IF @ForceFull = 1
        TRUNCATE TABLE dbo.TelematicsDriverDayVehicles;

    -- Same STUFF(...FOR XML PATH('')...) + day-floor shape as
    -- DRIVER_VEHICLE_APPLY in telematics/driver/api/data.php -- keep the two
    -- in sync if that query's vehicle-matching logic ever changes.
    INSERT INTO dbo.TelematicsDriverDayVehicles (DriverDataId, VehicleList, RefreshedAt)
    SELECT
        d.id,
        STUFF((
            SELECT DISTINCT ', ' + CAST(g.VehicleNumber AS VARCHAR(50))
            FROM dbo.PNetGPSData g
            WHERE g.DriverIDAlpha = d.DriverIDAlpha
                AND g.GPSDateTime >= DATEADD(DAY, DATEDIFF(DAY, 0, d.ReportDate), 0)
                AND g.GPSDateTime <  DATEADD(DAY, DATEDIFF(DAY, 0, d.ReportDate) + 1, 0)
                AND g.VehicleNumber IS NOT NULL
                AND LTRIM(RTRIM(CAST(g.VehicleNumber AS VARCHAR(50)))) <> ''
            FOR XML PATH('')
        ), 1, 2, ''),
        GETDATE()
    FROM dbo.PNetDriverData d
    LEFT JOIN dbo.TelematicsDriverDayVehicles existing ON existing.DriverDataId = d.id
    WHERE existing.DriverDataId IS NULL;
END
GO
