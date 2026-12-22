CREATE PROCEDURE dbo.usp_PSFillPositionPlace
AS
BEGIN
    -- Breadcrumbs not checked yet (LocationChecked = 0): the nearest place whose
    -- radius they fall inside. Run by the parser after each batch; cheap (new rows only).
    SET NOCOUNT ON;
    UPDATE P
    SET Location = CASE WHEN P.Location IS NULL THEN X.PlaceName ELSE P.Location END,
        LocationSource = CASE WHEN P.Location IS NULL AND X.PlaceName IS NOT NULL THEN 'Place' ELSE P.LocationSource END,
        LocationChecked = 1
    FROM dbo.PSVehiclePosition AS P
    OUTER APPLY (
        SELECT TOP 1 L.PlaceName
        FROM dbo.GPSPlace AS L
        WHERE L.Latitude  BETWEEN P.Latitude - 0.01 AND P.Latitude + 0.01          -- ~1.1 km box first
          AND L.Longitude BETWEEN P.Longitude - 0.015 AND P.Longitude + 0.015
          AND 6371000.0 * SQRT(SQUARE(RADIANS(CAST(L.Longitude - P.Longitude AS float)) * COS(RADIANS(CAST(P.Latitude AS float))))
                             + SQUARE(RADIANS(CAST(L.Latitude - P.Latitude AS float)))) <= L.RadiusM
        ORDER BY SQUARE(CAST(L.Longitude - P.Longitude AS float) * COS(RADIANS(CAST(P.Latitude AS float))))
               + SQUARE(CAST(L.Latitude - P.Latitude AS float))
    ) AS X
    WHERE P.LocationChecked = 0;
END
GO
