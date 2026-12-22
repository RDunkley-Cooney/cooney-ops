CREATE PROCEDURE dbo.usp_PSFillPositionLocation
    @DaysBack int = 3
AS
BEGIN
    -- 1. Refresh the places from PeopleNet, 2. place names on anything missed,
    -- 3. PeopleNet's Location (nearest point, same truck, within 10 min) on
    -- breadcrumbs of the last @DaysBack days not PNet-checked yet. Rows with no
    -- PeopleNet point yet are tried again the next night until @DaysBack passes.
    SET NOCOUNT ON;
    DECLARE @Cut datetime = DATEADD(day, -@DaysBack, CAST(GETDATE() AS date));
    DECLARE @n int;

    EXEC dbo.usp_RefreshGPSPlace;
    EXEC dbo.usp_PSFillPositionPlace;

    UPDATE P
    SET Location = X.Location, LocationSource = 'PNet', LocationChecked = 2
    FROM dbo.PSVehiclePosition AS P
    CROSS APPLY (
        SELECT TOP 1 G.Location
        FROM dbo.PNetGPSData AS G
        WHERE G.VehicleNumber = P.VehicleNumber
          AND G.GPSDateTime >= DATEADD(minute, -10, P.PositionLocal)
          AND G.GPSDateTime <= DATEADD(minute,  10, P.PositionLocal)
          AND G.Location IS NOT NULL
        ORDER BY ABS(DATEDIFF(second, G.GPSDateTime, P.PositionLocal))
    ) AS X
    WHERE P.LocationChecked < 2
      AND P.PositionLocal >= @Cut;
    SET @n = @@ROWCOUNT;

    -- older than the window: stop trying
    UPDATE dbo.PSVehiclePosition SET LocationChecked = 2
    WHERE LocationChecked < 2 AND PositionLocal < @Cut;

    PRINT 'PeopleNet location added to ' + CAST(@n AS varchar(20)) + ' breadcrumb(s).';
END
GO
