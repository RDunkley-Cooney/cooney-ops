CREATE VIEW dbo.vCustomerVisitsByYear
AS
SELECT
    S.[Company ID],
    MAX(S.[Company])                                        AS [Company],
    MAX(S.[Province])                                       AS [Province],
    YEAR(S.[Arrival])                                       AS [Year],
    COUNT(*)                                                AS [Visits],
    COUNT(DISTINCT CAST(S.[Arrival] AS date))               AS [Visit Days],
    SUM(CASE WHEN S.[Stop Type] = 'PUP' THEN 1 ELSE 0 END)  AS [Pickups],
    SUM(CASE WHEN S.[Stop Type] = 'DRP' THEN 1 ELSE 0 END)  AS [Deliveries],
    COUNT(DISTINCT S.[Order Number])                        AS [Orders],
    MIN(S.[Arrival])                                        AS [First Visit],
    MAX(S.[Arrival])                                        AS [Last Visit],
    AVG(CAST(S.[Minutes On Site] AS decimal(10, 1)))        AS [Avg Minutes On Site],
    SUM(CASE WHEN S.[On Time] IS NOT NULL THEN 1 ELSE 0 END) AS [Appt Stops],
    SUM(CASE WHEN S.[On Time] = 1 THEN 1 ELSE 0 END)        AS [On Time],
    CAST(100.0 * SUM(CASE WHEN S.[On Time] = 1 THEN 1 ELSE 0 END)
         / NULLIF(SUM(CASE WHEN S.[On Time] IS NOT NULL THEN 1 ELSE 0 END), 0) AS decimal(5, 1)) AS [On Time %],
    MAX(S.[Lat])                                            AS [Lat],
    MAX(S.[Long])                                           AS [Long],
    MAX(S.[Times Verified])                                 AS [Times Verified],
    CAST(MAX(CAST(S.[LatLong Locked] AS int)) AS bit)       AS [LatLong Locked]
FROM dbo.OrderStops AS S
WHERE S.[Stop Status] = 'DNE'
  AND S.[Arrival] IS NOT NULL
  AND S.[Company ID] IS NOT NULL
GROUP BY S.[Company ID], YEAR(S.[Arrival]);
GO
