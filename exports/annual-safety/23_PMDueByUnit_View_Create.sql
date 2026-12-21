/*
    PMs Due, one row per unit -- view. Run on CnySQL1 in DBA.

    dbo.vPMDueByUnit: every PM type side by side for each unit, from the
    current dbo.PMDue (so it is always as fresh as the last nightly refresh).
    For each of the five PM types: Last Done, Due %, Due Date, Status.

        000-001 A Service   000-002 B Service   000-003 DT Service
        000-004 Annual Safety   000-005 Trailer Service

    A PM type the unit does not have (trailers have no A/B/DT, tractors have no
    Trailer Service) is blank. Status: Overdue (Due % 100 or more), Due (91 or
    more, the same cut-off as the Annual Safety report), otherwise OK.

    [Worst Due %] / [Worst PM] give the most urgent PM on the unit, so the
    report can sort by it.
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.vPMDueByUnit', 'V') IS NOT NULL DROP VIEW dbo.vPMDueByUnit;
GO

CREATE VIEW dbo.vPMDueByUnit
AS
WITH Per AS (
    SELECT
        [Unit], [Unit Type], [Unit Status], [Activity], [Location Status], [Shop],
        [Component Code], [Last Done], [Due %], [Due Date],
        CASE WHEN [Due %] >= 100 THEN 'Overdue'
             WHEN [Due %] >= 91  THEN 'Due'
             WHEN [Due %] IS NULL THEN NULL
             ELSE 'OK' END AS [Status]
    FROM dbo.PMDue
),
Worst AS (
    SELECT [Unit], [Due %] AS WorstDue, [Component Code] AS WorstCode,
           ROW_NUMBER() OVER (PARTITION BY [Unit] ORDER BY [Due %] DESC) AS rn
    FROM dbo.PMDue
)
SELECT
    P.[Unit],
    MAX(P.[Unit Type])       AS [Unit Type],
    MAX(P.[Unit Status])     AS [Unit Status],
    MAX(P.[Activity])        AS [Activity],
    MAX(P.[Location Status]) AS [Location Status],
    MAX(P.[Shop])            AS [Shop],

    MAX(W.WorstDue)          AS [Worst Due %],
    MAX(CASE W.WorstCode WHEN '000-001' THEN 'A Service' WHEN '000-002' THEN 'B Service'
                         WHEN '000-003' THEN 'DT Service' WHEN '000-004' THEN 'Annual Safety'
                         WHEN '000-005' THEN 'Trailer Service' ELSE W.WorstCode END) AS [Worst PM],

    MAX(CASE WHEN P.[Component Code] = '000-001' THEN P.[Last Done] END) AS [A Service Last Done],
    MAX(CASE WHEN P.[Component Code] = '000-001' THEN P.[Due %]     END) AS [A Service Due %],
    MAX(CASE WHEN P.[Component Code] = '000-001' THEN P.[Due Date]  END) AS [A Service Due Date],
    MAX(CASE WHEN P.[Component Code] = '000-001' THEN P.[Status]    END) AS [A Service Status],

    MAX(CASE WHEN P.[Component Code] = '000-002' THEN P.[Last Done] END) AS [B Service Last Done],
    MAX(CASE WHEN P.[Component Code] = '000-002' THEN P.[Due %]     END) AS [B Service Due %],
    MAX(CASE WHEN P.[Component Code] = '000-002' THEN P.[Due Date]  END) AS [B Service Due Date],
    MAX(CASE WHEN P.[Component Code] = '000-002' THEN P.[Status]    END) AS [B Service Status],

    MAX(CASE WHEN P.[Component Code] = '000-003' THEN P.[Last Done] END) AS [DT Service Last Done],
    MAX(CASE WHEN P.[Component Code] = '000-003' THEN P.[Due %]     END) AS [DT Service Due %],
    MAX(CASE WHEN P.[Component Code] = '000-003' THEN P.[Due Date]  END) AS [DT Service Due Date],
    MAX(CASE WHEN P.[Component Code] = '000-003' THEN P.[Status]    END) AS [DT Service Status],

    MAX(CASE WHEN P.[Component Code] = '000-004' THEN P.[Last Done] END) AS [Annual Safety Last Done],
    MAX(CASE WHEN P.[Component Code] = '000-004' THEN P.[Due %]     END) AS [Annual Safety Due %],
    MAX(CASE WHEN P.[Component Code] = '000-004' THEN P.[Due Date]  END) AS [Annual Safety Due Date],
    MAX(CASE WHEN P.[Component Code] = '000-004' THEN P.[Status]    END) AS [Annual Safety Status],

    MAX(CASE WHEN P.[Component Code] = '000-005' THEN P.[Last Done] END) AS [Trailer Service Last Done],
    MAX(CASE WHEN P.[Component Code] = '000-005' THEN P.[Due %]     END) AS [Trailer Service Due %],
    MAX(CASE WHEN P.[Component Code] = '000-005' THEN P.[Due Date]  END) AS [Trailer Service Due Date],
    MAX(CASE WHEN P.[Component Code] = '000-005' THEN P.[Status]    END) AS [Trailer Service Status]
FROM Per AS P
LEFT JOIN Worst AS W ON W.[Unit] = P.[Unit] AND W.rn = 1
GROUP BY P.[Unit];
GO

GRANT SELECT ON dbo.vPMDueByUnit TO [reporting_svc];
GO
IF DATABASE_PRINCIPAL_ID('report_ro') IS NOT NULL
    EXEC('GRANT SELECT ON dbo.vPMDueByUnit TO [report_ro];');
GO
