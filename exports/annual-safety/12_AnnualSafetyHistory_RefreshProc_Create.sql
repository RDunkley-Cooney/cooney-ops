/*
    Annual Safety history -- refresh proc. Run on CnySQL1.

    dbo.usp_RefreshAnnualSafetyHistory: full reload of dbo.AnnualSafetyHistory
    from TMWAMS. TMWAMS is on the same server, so this reads it directly (no
    linked server, no OPENQUERY).

    Raw statuses and dates are staged into a temp table first; [Job Status]
    and the previous-completion columns are worked out from that (SQL 2012
    has LAG). The truncate + insert run in one transaction, so a failure
    leaves the previous data in place.

    2026-10-13: [Next Due Date] = Completed Date + interval for every
    Completed / Closed row (interval = TMT's day-based interval, else 365);
    TMT PMHISTORY only had it for a small fraction. [Days Late] and
    [Due % At Completion] use the same interval, so they are filled for all
    units with a previous completion. A CLOSED section with a completion
    date counts as Closed (completed).

    Job Status rules (order of precedence):
      Canceled   order status CANCELED or section status CANCELED
      Closed     order status CLOSED
      Completed  order status COMPLETE, or section status COMPLETE, or the
                 section has a completion date while the order is still open
      Pending    order status PENDING
      Open       everything else (order OPEN, no completion date)

    Unit Type comes from dbo.TrailerAssetInfo.[Type] when the unit is in that
    table (hand-maintained), else the raw TMT type.

    Only ORDERTYPE = 'REPAIR' orders are read. TMT also stores an INVOICE order
    (REFORDERID points back at the repair order) and INDIRECT orders under the
    same ORDERNUM; the INVOICE copy carries the Annual Safety section and stays
    OPEN, which made closed annuals look open and duplicated them.

    @MergeDays (default 0 = off) can collapse completions on the same unit
    within N days of an earlier one (earliest kept). Open / Pending / Canceled work orders are
    listed as before. Filter [Job Status] IN ('Completed','Closed') for the
    completion history.

    One row per work order: VIEW_UNITS is de-duplicated by UNITID, and a work
    order with more than one Annual Safety section is collapsed to one row.

    Logs to the shared Task tables as task 9 (Start Task / log line / End Task /
    TaskHeader status) -- see script 25.
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.usp_RefreshAnnualSafetyHistory', 'P') IS NOT NULL
    DROP PROCEDURE dbo.usp_RefreshAnnualSafetyHistory;
GO

CREATE PROCEDURE dbo.usp_RefreshAnnualSafetyHistory
AS
BEGIN
    SET NOCOUNT ON;

    -- Completions on the same unit this close together are one annual (a
    -- second work order raised for the same job). Earliest one is kept.
    DECLARE @AnnualIntervalDays int = 365;   -- Annual Safety interval when TMT has no day-based one
    DECLARE @MergeDays int = 0;    -- 0 = off. With ORDERTYPE = REPAIR the 90-day merge should not be needed
    DECLARE @StartTime datetime2 = SYSDATETIME();
    DECLARE @RowCount  int;
    DECLARE @ErrorMsg  nvarchar(max);
    DECLARE @TaskNumber int = 9;      -- Task tables: see script 25 / 26
    DECLARE @TaskMsg   nvarchar(4000);

    EXEC dbo.usp_TaskLogStart @TaskNumber, 'AnnualSafetyHistory refresh';

    BEGIN TRY
        IF OBJECT_ID('tempdb..#Work') IS NOT NULL DROP TABLE #Work;

        -- Raw pull + Job Status derivation.
        SELECT
            COALESCE(RTRIM(U.UNITNUMBER), 'ID ' + CAST(O.UNITID AS varchar(20))) AS Unit,
            COALESCE(A.[Type], RTRIM(U.[TYPE])) AS UnitType,   -- asset table wins
            RTRIM(O.ORDERNUM)    AS WorkOrder,
            RTRIM(O.STATUS)      AS OrderStatus,
            RTRIM(S.SECSTATUS)   AS SectionStatus,
            CASE
                WHEN RTRIM(O.STATUS) = 'CANCELED' OR RTRIM(S.SECSTATUS) = 'CANCELED' THEN 'Canceled'
                WHEN RTRIM(O.STATUS) = 'CLOSED'                                       THEN 'Closed'
                -- a CLOSED section with a completion date is a completed annual
                WHEN RTRIM(S.SECSTATUS) = 'CLOSED'
                     AND COALESCE(S.COMPLTDATE, O.COMPLTDATE, O.CLOSED) IS NOT NULL   THEN 'Closed'
                WHEN RTRIM(O.STATUS) = 'COMPLETE' OR RTRIM(S.SECSTATUS) = 'COMPLETE'
                     OR S.COMPLTDATE IS NOT NULL                                      THEN 'Completed'
                WHEN RTRIM(O.STATUS) = 'PENDING'                                      THEN 'Pending'
                ELSE 'Open'
            END                  AS JobStatus,
            CAST(S.OPENED AS date)                                              AS OpenedDate,
            CAST(COALESCE(S.COMPLTDATE, O.COMPLTDATE, O.CLOSED) AS date)        AS CompletedDate,
            CAST(O.CLOSED AS date)                                              AS ClosedDate,
            O.UNITID                                                            AS UnitID,
            CAST(H.DUEDATE AS date)                                             AS NextDueDate,
            H.DUEPERCENT                                                        AS DuePctAtCompletion,
            I.IntervalVal,
            I.Meter,
            -- one row per work order even if it has several 000-004 sections:
            -- prefer the one with a completion date, then the lowest section
            ROW_NUMBER() OVER (PARTITION BY O.ORDERID
                               ORDER BY CASE WHEN S.COMPLTDATE IS NULL THEN 1 ELSE 0 END, S.SECTION) AS rn
        INTO #Work
        FROM TMWAMS.dbo.ORDERSEC AS S
        INNER JOIN TMWAMS.dbo.ORDERS AS O
            ON O.ORDERID = S.ORDERID
        LEFT JOIN (
            -- VIEW_UNITS can return a unit more than once; keep one row per UNITID
            SELECT UNITID, UNITNUMBER, [TYPE],
                   ROW_NUMBER() OVER (PARTITION BY UNITID ORDER BY UNITNUMBER) AS rn
            FROM TMWAMS.dbo.VIEW_UNITS
        ) AS U
            ON U.UNITID = O.UNITID AND U.rn = 1
        LEFT JOIN dbo.TrailerAssetInfo AS A
            ON A.[Number] = RTRIM(U.UNITNUMBER)
        LEFT JOIN (
            -- current interval and meter type of the PM schedule (day-based PMs only are
            -- used for Days Late); newest row per unit + component
            SELECT UNITID, RTRIM(COMPCODE) AS CompCode, [INTERVAL] AS IntervalVal, RTRIM(METERTYPE) AS Meter,
                   ROW_NUMBER() OVER (PARTITION BY UNITID, RTRIM(COMPCODE) ORDER BY CREATEDON DESC) AS rn
            FROM TMWAMS.dbo.INTEGRATION_PMDUE_REPORT
        ) AS I
            ON I.UNITID = O.UNITID AND I.CompCode = RTRIM(S.COMPCODE) AND I.rn = 1
        LEFT JOIN (
            SELECT ORDERID, SECTION, DUEDATE, DUEPERCENT,
                   ROW_NUMBER() OVER (PARTITION BY ORDERID, SECTION ORDER BY PMHISTORYID DESC) AS rn
            FROM TMWAMS.dbo.PMHISTORY
        ) AS H
            ON H.ORDERID = S.ORDERID AND H.SECTION = S.SECTION AND H.rn = 1
        WHERE RTRIM(S.COMPCODE) = '000-004'
          AND RTRIM(O.ORDERTYPE) = 'REPAIR';   -- ORDERNUM is NOT unique: the same number is reused
                                               -- on INVOICE and INDIRECT orders, and invoices carry
                                               -- copies of the repair order's sections

        DELETE FROM #Work WHERE rn > 1;

        -- Collapse repeat completions: drop a Completed/Closed row if the same
        -- unit has an earlier completion within @MergeDays days.
        DELETE W
        FROM #Work AS W
        WHERE W.JobStatus IN ('Completed', 'Closed')
          AND W.CompletedDate IS NOT NULL
          AND EXISTS (
                SELECT 1 FROM #Work AS E
                WHERE E.Unit = W.Unit
                  AND E.JobStatus IN ('Completed', 'Closed')
                  AND E.CompletedDate IS NOT NULL
                  AND (   E.CompletedDate < W.CompletedDate
                       OR (E.CompletedDate = W.CompletedDate AND E.WorkOrder < W.WorkOrder))
                  AND DATEDIFF(day, E.CompletedDate, W.CompletedDate) < @MergeDays);

        BEGIN TRANSACTION;

            TRUNCATE TABLE dbo.AnnualSafetyHistory;

            ;WITH Done AS (
                SELECT
                    W.Unit, W.WorkOrder, W.CompletedDate,
                    LAG(W.CompletedDate) OVER (PARTITION BY W.Unit
                                               ORDER BY W.CompletedDate, W.WorkOrder) AS PrevCompleted
                FROM #Work AS W
                WHERE W.JobStatus IN ('Completed', 'Closed')
                  AND W.CompletedDate IS NOT NULL
            )
            INSERT INTO dbo.AnnualSafetyHistory
            (
                [Unit], [Unit Type], [Work Order], [Job Status], [Order Status], [Section Status],
                [Opened Date], [Completed Date], [Closed Date],
                [Previous Completed], [Days Since Previous],
                [Next Due Date], [Due % At Completion], [Days Late]
            )
            SELECT
                W.Unit, W.UnitType, W.WorkOrder, W.JobStatus, W.OrderStatus, W.SectionStatus,
                W.OpenedDate, W.CompletedDate, W.ClosedDate,
                D.PrevCompleted,
                DATEDIFF(day, D.PrevCompleted, W.CompletedDate),
                -- Next Due = completion + interval for every completed annual
                -- (TMT PMHISTORY only has a due date for a small fraction)
                CASE WHEN D.CompletedDate IS NOT NULL
                     THEN DATEADD(day, IV.Days, W.CompletedDate)
                     ELSE W.NextDueDate END,
                COALESCE(W.DuePctAtCompletion,
                         CASE WHEN D.PrevCompleted IS NOT NULL
                              THEN CAST(DATEDIFF(day, D.PrevCompleted, W.CompletedDate) * 100.0 / IV.Days AS decimal(9, 2)) END),
                CASE WHEN D.PrevCompleted IS NOT NULL
                     THEN DATEDIFF(day, DATEADD(day, IV.Days, D.PrevCompleted), W.CompletedDate) END
            FROM #Work AS W
            LEFT JOIN Done AS D
                ON D.Unit = W.Unit AND D.WorkOrder = W.WorkOrder AND D.CompletedDate = W.CompletedDate
               AND W.JobStatus IN ('Completed', 'Closed')
            CROSS APPLY (
                -- interval in days: TMT's day-based interval when known, else @AnnualIntervalDays
                SELECT CASE WHEN W.Meter = 'DAYS' AND W.IntervalVal > 0
                            THEN CAST(W.IntervalVal AS int) ELSE @AnnualIntervalDays END AS Days
            ) AS IV;

            SET @RowCount = @@ROWCOUNT;

        COMMIT TRANSACTION;

        SET @TaskMsg = 'AnnualSafetyHistory: ' + CAST(@RowCount AS varchar(20)) + ' row(s) loaded.';
        EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;
        EXEC dbo.usp_TaskLogEnd @TaskNumber, @StartTime, 'OK', @TaskMsg, 'AnnualSafetyHistory refresh';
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
GRANT EXECUTE ON dbo.usp_RefreshAnnualSafetyHistory TO [reporting_svc];
GO
