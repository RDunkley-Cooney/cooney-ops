/*
    Annual Safety Due report -- step 3 of 4. Run on CnySQL1.

    dbo.usp_RefreshAnnualSafety: full reload of dbo.AnnualSafety.
    Units (2026-10-13): every ACTIVE unit on the 000-004 PM schedule
    (PMSCHED), plus every unit in TMWAMS.dbo.INTEGRATION_PMDUE_REPORT. The
    report alone drops a PM until it is roughly 2% - 80% along, so recently
    done units had no row. Interval from PMFACTOR (days) when set.
    Originally: TMWAMS.dbo.INTEGRATION_PMDUE_REPORT (the broad TMT report table; the
    similarly named INTEGRATION_PMDUE is only a due list, 13 Annual Safety
    rows on the day this was checked). TMWAMS is on the same server, so this reads
    it directly (no linked server, no OPENQUERY).

    The truncate + insert run in one transaction: if the insert fails, the
    transaction rolls back and yesterday's data stays in place.

    Duplicate safeguard: if the table ever holds more than one row for the
    same unit and component, only the newest (by CREATEDON) is loaded.

    Dates (2026-10-13): [Last Safety] is the unit's most recent completed
    annual from the work orders (000-004 section on a REPAIR order, complete
    or closed at order or section level, with a completion date), or TMT's
    LASTDONE if that is later. [Due Date] = Last Safety + Interval;
    [Utilization] = days since Last Safety; [Utilization Balance] =
    Interval - Utilization; [Due %] = Utilization / Interval; [Safety Status]
    from Due %. Interval = TMT's day-based interval, else 365. TMT's report
    values are used only when the unit has no completion date at all.
    (Before, all of these were copied from INTEGRATION_PMDUE_REPORT, which
    often has no due date.)

    Unit Type and Unit Status come from dbo.TrailerAssetInfo (Type, Active)
    when the unit is in that table, since those are maintained by hand there
    and the raw TMT values are not always right. Units not in the asset table
    (tractors etc.) keep the raw TMT values.

    Logs to the shared Task tables as task 8 (Start Task / log line / End Task /
    TaskHeader status) -- see script 25.
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.usp_RefreshAnnualSafety', 'P') IS NOT NULL
    DROP PROCEDURE dbo.usp_RefreshAnnualSafety;
GO

CREATE PROCEDURE dbo.usp_RefreshAnnualSafety
AS
BEGIN
    SET NOCOUNT ON;

    DECLARE @DueThreshold decimal(9, 2) = 91;   -- same Due % filter as the TMT report
    DECLARE @AnnualIntervalDays int = 365;       -- interval when TMT has no day-based one
    DECLARE @Today date = CAST(GETDATE() AS date);
    DECLARE @StartTime    datetime2 = SYSDATETIME();
    DECLARE @RowCount     int;
    DECLARE @ErrorMsg     nvarchar(max);
    DECLARE @TaskNumber int = 8;      -- Task tables: see script 25 / 26
    DECLARE @TaskMsg   nvarchar(4000);

    EXEC dbo.usp_TaskLogStart @TaskNumber, 'AnnualSafety refresh';

    BEGIN TRY
        BEGIN TRANSACTION;

            TRUNCATE TABLE dbo.AnnualSafety;

            INSERT INTO dbo.AnnualSafety
            (
                [Unit], [Unit Type], [Unit Status], [Description],
                [Last Safety], [Due %], [Interval], [Utilization], [Utilization Balance],
                [Due Date], [Safety Status],
                [Open Work Orders], [Latest Open WO], [Open WO Shop], [Open Since], [Annual On Open WO]
            )
            SELECT
                RTRIM(P.UNITNUMBER),
                COALESCE(A.[Type], RTRIM(P.UNITTYPE)),                       -- asset table wins
                CASE WHEN A.[Number] IS NULL THEN RTRIM(P.STATUS)
                     WHEN A.[Active] = 1     THEN 'ACTIVE'
                     ELSE 'INACTIVE' END,
                RTRIM(P.DESCRIPTION),
                C.LastSafety,
                C.DuePct,
                C.IntervalDays,
                C.Utilization,
                C.IntervalDays - C.Utilization,
                C.DueDate,
                CASE WHEN C.DuePct >= @DueThreshold THEN 'Due' ELSE 'Completed' END,
                ISNULL(W.OpenCount, 0),
                L.LatestWO,
                L.LatestShop,
                W.OpenSince,
                CASE WHEN W.OpenCount IS NULL THEN 'No' WHEN W.AnnualOpen = 1 THEN 'Yes' ELSE 'No' END
            FROM (
                -- Units: every unit on the 000-004 PM schedule (PMSCHED) plus every
                -- unit in TMT's PM report. The report alone drops a PM until it is
                -- roughly 2% - 80% along, so a unit just done (e.g. 265TK) had no row.
                -- Same columns as the report so the rest of the query is unchanged.
                SELECT
                    B.UNITID,
                    B.InReport,
                    COALESCE(RTRIM(U.UNITNUMBER), RTRIM(R.UNITNUMBER))      AS UNITNUMBER,
                    COALESCE(RTRIM(R.UNITTYPE), RTRIM(U.[TYPE]))            AS UNITTYPE,
                    COALESCE(RTRIM(R.STATUS), RTRIM(U.STATUS))              AS STATUS,
                    COALESCE(RTRIM(R.DESCRIPTION), CD.Descr, 'ANNUAL SAFETY') AS DESCRIPTION,
                    -- later of the schedule's and the report's last-done date
                    CASE WHEN PS.LastDone IS NULL THEN CAST(R.LASTDONE AS date)
                         WHEN R.LASTDONE IS NULL OR PS.LastDone >= CAST(R.LASTDONE AS date) THEN PS.LastDone
                         ELSE CAST(R.LASTDONE AS date) END                  AS LASTDONE,
                    CASE WHEN PF.DayInterval > 0 THEN 'DAYS' ELSE RTRIM(R.METERTYPE) END AS METERTYPE,
                    COALESCE(PF.DayInterval, R.[INTERVAL])                  AS [INTERVAL],
                    R.UTILIZATION, R.DUEPERCENT, R.DUEDATE
                FROM (
                    SELECT UNITID, MAX(InReport) AS InReport
                    FROM (
                        SELECT UNITID, 0 AS InReport FROM TMWAMS.dbo.PMSCHED
                        WHERE RTRIM(COMPCODE) = '000-004'
                        UNION ALL
                        SELECT UNITID, 1 FROM TMWAMS.dbo.INTEGRATION_PMDUE_REPORT
                        WHERE RTRIM(COMPCODE) = '000-004'
                    ) AS X
                    GROUP BY UNITID
                ) AS B
                LEFT JOIN (
                    -- newest report row per unit, in case the table holds older copies
                    SELECT R0.*, ROW_NUMBER() OVER (PARTITION BY R0.UNITID ORDER BY R0.CREATEDON DESC) AS rn
                    FROM TMWAMS.dbo.INTEGRATION_PMDUE_REPORT AS R0
                    WHERE RTRIM(R0.COMPCODE) = '000-004'
                ) AS R
                    ON R.UNITID = B.UNITID AND R.rn = 1
                LEFT JOIN (
                    SELECT UNITID, CAST(LASTDONE AS date) AS LastDone,
                           ROW_NUMBER() OVER (PARTITION BY UNITID ORDER BY PMSCHEDID DESC) AS rn
                    FROM TMWAMS.dbo.PMSCHED
                    WHERE RTRIM(COMPCODE) = '000-004'
                ) AS PS
                    ON PS.UNITID = B.UNITID AND PS.rn = 1
                LEFT JOIN (
                    -- day-based interval of the Annual Safety PM (FACTORTYPE D = days)
                    SELECT UNITID, MAX([INTERVAL]) AS DayInterval
                    FROM TMWAMS.dbo.PMFACTOR
                    WHERE RTRIM(COMPCODE) = '000-004' AND FACTORTYPE = 'D' AND [INTERVAL] > 0
                    GROUP BY UNITID
                ) AS PF
                    ON PF.UNITID = B.UNITID
                LEFT JOIN (
                    -- VIEW_UNITS can list a unit more than once
                    SELECT UNITID, UNITNUMBER, [TYPE], STATUS,
                           ROW_NUMBER() OVER (PARTITION BY UNITID ORDER BY UNITNUMBER) AS rn
                    FROM TMWAMS.dbo.VIEW_UNITS
                ) AS U
                    ON U.UNITID = B.UNITID AND U.rn = 1
                CROSS JOIN (
                    SELECT MAX(RTRIM(DESCRIPTION)) AS Descr
                    FROM TMWAMS.dbo.INTEGRATION_PMDUE_REPORT
                    WHERE RTRIM(COMPCODE) = '000-004'
                ) AS CD
            ) AS P
            LEFT JOIN dbo.TrailerAssetInfo AS A
                ON A.[Number] = RTRIM(P.UNITNUMBER)
            OUTER APPLY (
                -- the unit's most recent completed annual from the work orders: a
                -- 000-004 section on a REPAIR order that is complete or closed (order
                -- or section) and has a completion date; canceled ones don't count.
                -- Same rules as AnnualSafetyHistory.
                SELECT MAX(CAST(COALESCE(S.COMPLTDATE, O.COMPLTDATE, O.CLOSED) AS date)) AS LastDone
                FROM TMWAMS.dbo.ORDERSEC AS S
                INNER JOIN TMWAMS.dbo.ORDERS AS O ON O.ORDERID = S.ORDERID
                WHERE O.UNITID = P.UNITID
                  AND RTRIM(S.COMPCODE) = '000-004'
                  AND RTRIM(O.ORDERTYPE) = 'REPAIR'
                  AND ISNULL(RTRIM(O.STATUS), '') <> 'CANCELED'
                  AND ISNULL(RTRIM(S.SECSTATUS), '') <> 'CANCELED'
                  AND (   RTRIM(O.STATUS) IN ('CLOSED', 'COMPLETE')
                       OR RTRIM(S.SECSTATUS) IN ('CLOSED', 'COMPLETE')
                       OR S.COMPLTDATE IS NOT NULL)
                  AND COALESCE(S.COMPLTDATE, O.COMPLTDATE, O.CLOSED) <= GETDATE()
            ) AS LS
            CROSS APPLY (
                -- Last Safety = the later of that and TMT's LASTDONE; interval in days
                SELECT CASE WHEN LS.LastDone IS NULL THEN CAST(P.LASTDONE AS date)
                            WHEN P.LASTDONE IS NULL OR LS.LastDone >= CAST(P.LASTDONE AS date) THEN LS.LastDone
                            ELSE CAST(P.LASTDONE AS date) END AS LastSafety,
                       CASE WHEN RTRIM(P.METERTYPE) = 'DAYS' AND P.[INTERVAL] > 0
                            THEN CAST(P.[INTERVAL] AS int) ELSE @AnnualIntervalDays END AS IntervalDays
            ) AS B
            CROSS APPLY (
                -- everything else follows from Last Safety; TMT's own values only
                -- when there is no completion date at all
                SELECT B.LastSafety, B.IntervalDays,
                       CASE WHEN B.LastSafety IS NULL THEN P.UTILIZATION
                            ELSE DATEDIFF(day, B.LastSafety, @Today) END AS Utilization,
                       CASE WHEN B.LastSafety IS NULL THEN P.DUEPERCENT
                            ELSE CAST(DATEDIFF(day, B.LastSafety, @Today) * 100.0 / B.IntervalDays AS decimal(9, 2)) END AS DuePct,
                       CASE WHEN B.LastSafety IS NULL THEN CAST(P.DUEDATE AS date)
                            ELSE DATEADD(day, B.IntervalDays, B.LastSafety) END AS DueDate
            ) AS C
            OUTER APPLY (
                -- count / oldest-open / has-annual flag for open or pending REPAIR
                -- work orders on this unit right now (flag worked out per order
                -- first, then aggregated: SQL Server will not nest a subquery
                -- inside an aggregate)
                SELECT COUNT(*)           AS OpenCount,
                       MIN(X.OpenedDate)  AS OpenSince,
                       MAX(X.HasAnnual)   AS AnnualOpen
                FROM (
                    SELECT CAST(O.OPENED AS date) AS OpenedDate,
                           CASE WHEN EXISTS (
                                SELECT 1 FROM TMWAMS.dbo.ORDERSEC AS S
                                WHERE S.ORDERID = O.ORDERID
                                  AND RTRIM(S.COMPCODE) = '000-004'
                                  AND ISNULL(RTRIM(S.SECSTATUS), '') NOT IN ('CLOSED', 'CANCELED', 'COMPLETE'))
                                THEN 1 ELSE 0 END AS HasAnnual
                    FROM TMWAMS.dbo.ORDERS AS O
                    WHERE O.UNITID = P.UNITID
                      AND RTRIM(O.ORDERTYPE) = 'REPAIR'
                      AND RTRIM(O.STATUS) IN ('OPEN', 'PENDING')
                ) AS X
                HAVING COUNT(*) > 0
            ) AS W
            OUTER APPLY (
                -- the latest open one: its number and shop
                SELECT TOP 1 RTRIM(O2.ORDERNUM) AS LatestWO, RTRIM(O2.SHOPID) AS LatestShop
                FROM TMWAMS.dbo.ORDERS AS O2
                WHERE O2.UNITID = P.UNITID
                  AND RTRIM(O2.ORDERTYPE) = 'REPAIR'
                  AND RTRIM(O2.STATUS) IN ('OPEN', 'PENDING')
                ORDER BY O2.OPENED DESC
            ) AS L
            -- A unit only on the PM schedule (not in TMT's report) is listed only if
            -- it is active: in TrailerAssetInfo, Active = 1; otherwise TMT status ACTIVE.
            -- Units in the report are listed as before, whatever their status.
            WHERE P.UNITNUMBER IS NOT NULL                 -- schedule rows for units TMT no longer has
              AND (   P.InReport = 1
                   OR (A.[Number] IS NOT NULL AND A.[Active] = 1)
                   OR (A.[Number] IS NULL AND P.STATUS = 'ACTIVE'));

            SET @RowCount = @@ROWCOUNT;

        COMMIT TRANSACTION;

        SET @TaskMsg = 'AnnualSafety: ' + CAST(@RowCount AS varchar(20)) + ' row(s) loaded.';
        EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;
        EXEC dbo.usp_TaskLogEnd @TaskNumber, @StartTime, 'OK', @TaskMsg, 'AnnualSafety refresh';
    END TRY
    BEGIN CATCH
        IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;

        SET @ErrorMsg = ERROR_MESSAGE();

        EXEC dbo.usp_TaskLogFailed @TaskNumber, @StartTime, @ErrorMsg;


        THROW;  -- re-raise so the SQL Agent job reports failure
    END CATCH
END
GO

-- The Agent job runs as reporting_svc, which does not own this proc.
GRANT EXECUTE ON dbo.usp_RefreshAnnualSafety TO [reporting_svc];
GO
