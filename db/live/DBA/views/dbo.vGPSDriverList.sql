CREATE VIEW dbo.vGPSDriverList
AS
SELECT D.DriverIDAlpha,
       CAST(COALESCE(MAX(D.PSName), MAX(D.PNetName), D.DriverIDAlpha) AS varchar(100)) AS DriverName
FROM (
    SELECT DriverIDAlpha, CAST(NULL AS varchar(100)) AS PSName, MAX(DriverName) AS PNetName
    FROM dbo.PNetGPSData
    WHERE DriverIDAlpha IS NOT NULL AND DriverIDAlpha <> ''
    GROUP BY DriverIDAlpha
    UNION ALL
    -- breadcrumb drivers: names from the availability feed (one row per driver)
    SELECT A.DriverUsername, CAST(A.DriverFirstName + ' ' + A.DriverLastName AS varchar(100)), NULL
    FROM dbo.PSDriverAvailability AS A
    WHERE EXISTS (SELECT 1 FROM dbo.PSVehiclePosition P WHERE P.DriverIDAlpha = A.DriverUsername)
) AS D
GROUP BY D.DriverIDAlpha;
GO
