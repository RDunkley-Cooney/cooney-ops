/*
    dbo.vCustomerVisitsByYear -- one row per customer (TMW company) per year,
    for visit counts and year-over-year trending. Run on CnySQL1 in DBA,
    after 04f / 04g. Safe to re-run (drops and recreates the view only).

    Built on dbo.OrderStops, so it covers the same orders as OrdersReporting
    (completed CBS orders delivered since 2025-01-01) and refreshes with them.

    A visit = one completed stop (Stop Status DNE) at the company, counted in
    the year of its arrival. Two orders handled at the same customer on the
    same trip count as two visits; [Visit Days] counts distinct days instead.
      Pickups / Deliveries   visits split by stop type
      Orders                 distinct orders with a stop there
      First / Last Visit     earliest / latest arrival in the year
      Avg Minutes On Site    over stops with a departure
      Appt Stops / On Time / On Time %   stops with an appointment, and how
                             many arrived by the latest appointment time
      Lat / Long / Times Verified / LatLong Locked   current TMW location
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.vCustomerVisitsByYear', 'V') IS NOT NULL DROP VIEW dbo.vCustomerVisitsByYear;
GO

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

GRANT SELECT ON dbo.vCustomerVisitsByYear TO [reporting_svc];
GO
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.vCustomerVisitsByYear TO [report_ro];');
GO

-- Top customers this year, with last year beside them:
-- SELECT TOP 25 C.[Company ID], C.[Company], C.[Visits], P.[Visits] AS [Visits Last Year], C.[On Time %]
-- FROM dbo.vCustomerVisitsByYear C
-- LEFT JOIN dbo.vCustomerVisitsByYear P ON P.[Company ID] = C.[Company ID] AND P.[Year] = C.[Year] - 1
-- WHERE C.[Year] = YEAR(GETDATE())
-- ORDER BY C.[Visits] DESC;
