CREATE VIEW dbo.vGPSUnitList
AS
SELECT U.VehicleNumber,
       CASE WHEN ISNUMERIC(U.VehicleNumber) = 1 AND U.VehicleNumber NOT LIKE '%[^0-9]%'
            THEN CAST(U.VehicleNumber AS int) ELSE 999999999 END AS SortKey
FROM (
    SELECT VehicleNumber FROM dbo.PNetGPSData
    WHERE VehicleNumber IS NOT NULL AND VehicleNumber <> ''
    GROUP BY VehicleNumber
    UNION
    SELECT VehicleNumber FROM dbo.PSVehiclePositionDay         -- one row per truck per day: small
    GROUP BY VehicleNumber
) AS U;
GO
