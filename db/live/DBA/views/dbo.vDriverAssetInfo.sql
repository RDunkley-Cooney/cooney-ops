CREATE VIEW dbo.vDriverAssetInfo AS
SELECT d.*,
       CASE WHEN d.[Birthdate] IS NULL THEN NULL
            ELSE DATEDIFF(year, d.[Birthdate], CAST(GETDATE() AS date))
                 - CASE WHEN DATEADD(year, DATEDIFF(year, d.[Birthdate], CAST(GETDATE() AS date)), d.[Birthdate]) > CAST(GETDATE() AS date) THEN 1 ELSE 0 END
       END AS [Age],
       CASE WHEN d.[Hire Date] IS NULL THEN NULL
            ELSE DATEDIFF(day, d.[Hire Date], ISNULL(d.[Last Day], CAST(GETDATE() AS date))) END AS [Days],
       CASE WHEN d.[Hire Date] IS NULL THEN NULL
            ELSE CAST(ROUND(DATEDIFF(day, d.[Hire Date], ISNULL(d.[Last Day], CAST(GETDATE() AS date))) / 365.25, 1) AS decimal(5,1)) END AS [Years],
       CASE WHEN d.[Last Day] IS NULL OR d.[Last Day] > CAST(GETDATE() AS date) THEN 'Active' ELSE 'Terminated' END AS [Employment Status],
       v.[Type] AS [Truck Type]          -- Daycab / Bunk, looked up from the driver's truck in VehicleAssetInfo
FROM dbo.DriverAssetInfo d
LEFT JOIN dbo.VehicleAssetInfo v ON v.[Number] = d.[Truck];
GO
