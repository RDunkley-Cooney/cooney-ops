/*
    PM history -- refresh proc. Run on CnySQL1 in DBA.

    dbo.usp_RefreshPMHistory: full reload of dbo.PMHistory from TMWAMS (same
    server). Same rules as usp_RefreshAnnualSafetyHistory (script 12), for every
    component code found in INTEGRATION_PMDUE_REPORT:
      - REPAIR orders only (INVOICE / INDIRECT orders reuse the number)
      - one row per work order + component
      - Unit Type from dbo.TrailerAssetInfo when present
      - Job Status: Canceled / Closed / Completed / Pending / Open
    Truncate + insert in one transaction. Logs ExportName = 'PMHistory'.

    Also logs to the shared Task tables as task 11 (Start Task / log line / End Task /
    TaskHeader status) -- see script 25.
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.usp_RefreshPMHistory', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_RefreshPMHistory;
GO

CREATE PROCEDURE dbo.usp_RefreshPMHistory
AS
BEGIN
    SET NOCOUNT ON;

    DECLARE @StartTime datetime2 = SYSDATETIME();
    DECLARE @RowCount  int;
    DECLARE @ErrorMsg  nvarchar(max);
    DECLARE @TaskNumber int = 11;      -- Task tables: see script 25 / 26
    DECLARE @TaskMsg   nvarchar(4000);

    EXEC dbo.usp_TaskLogStart @TaskNumber, 'PMHistory refresh';

    BEGIN TRY
        IF OBJECT_ID('tempdb..#Work') IS NOT NULL DROP TABLE #Work;

        SELECT
            COALESCE(RTRIM(U.UNITNUMBER), 'ID ' + CAST(O.UNITID AS varchar(20))) AS Unit,
            COALESCE(A.[Type], RTRIM(U.[TYPE]))  AS UnitType,
            RTRIM(S.COMPCODE)    AS CompCode,
            C.Descr              AS Component,
            RTRIM(O.ORDERNUM)    AS WorkOrder,
            RTRIM(O.STATUS)      AS OrderStatus,
            RTRIM(S.SECSTATUS)   AS SectionStatus,
            CASE
                WHEN RTRIM(O.STATUS) = 'CANCELED' OR RTRIM(S.SECSTATUS) = 'CANCELED' THEN 'Canceled'
                WHEN RTRIM(O.STATUS) = 'CLOSED'                                       THEN 'Closed'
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
            -- one row per work order + component even if it has several such sections:
            -- prefer the one with a completion date, then the lowest section
            ROW_NUMBER() OVER (PARTITION BY O.ORDERID, RTRIM(S.COMPCODE)
                               ORDER BY CASE WHEN S.COMPLTDATE IS NULL THEN 1 ELSE 0 END, S.SECTION) AS rn
        INTO #Work
        FROM TMWAMS.dbo.ORDERSEC AS S
        INNER JOIN TMWAMS.dbo.ORDERS AS O
            ON O.ORDERID = S.ORDERID
        INNER JOIN (
            -- the PM component codes TMT reports on, with their descriptions
            SELECT RTRIM(COMPCODE) AS CompCode, MAX(RTRIM(DESCRIPTION)) AS Descr
            FROM TMWAMS.dbo.INTEGRATION_PMDUE_REPORT
            GROUP BY RTRIM(COMPCODE)
        ) AS C
            ON C.CompCode = RTRIM(S.COMPCODE)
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
        WHERE RTRIM(O.ORDERTYPE) = 'REPAIR';

        DELETE FROM #Work WHERE rn > 1;

        BEGIN TRANSACTION;

            TRUNCATE TABLE dbo.PMHistory;

            ;WITH Done AS (
                SELECT
                    W.Unit, W.CompCode, W.WorkOrder, W.CompletedDate,
                    LAG(W.CompletedDate) OVER (PARTITION BY W.Unit, W.CompCode
                                               ORDER BY W.CompletedDate, W.WorkOrder) AS PrevCompleted
                FROM #Work AS W
                WHERE W.JobStatus IN ('Completed', 'Closed')
                  AND W.CompletedDate IS NOT NULL
            )
            INSERT INTO dbo.PMHistory
            (
                [Unit], [Unit Type], [Component Code], [Component], [Work Order], [Job Status],
                [Order Status], [Section Status], [Opened Date], [Completed Date], [Closed Date],
                [Previous Completed], [Days Since Previous],
                [Next Due Date], [Due % At Completion], [Days Late]
            )
            SELECT
                W.Unit, W.UnitType, W.CompCode, W.Component, W.WorkOrder, W.JobStatus,
                W.OrderStatus, W.SectionStatus, W.OpenedDate, W.CompletedDate, W.ClosedDate,
                D.PrevCompleted,
                DATEDIFF(day, D.PrevCompleted, W.CompletedDate),
                W.NextDueDate, W.DuePctAtCompletion,
                CASE WHEN W.Meter = 'DAYS' AND D.PrevCompleted IS NOT NULL AND W.CompletedDate IS NOT NULL
                     THEN DATEDIFF(day, DATEADD(day, CAST(W.IntervalVal AS int), D.PrevCompleted), W.CompletedDate) END
            FROM #Work AS W
            LEFT JOIN Done AS D
                ON D.Unit = W.Unit AND D.CompCode = W.CompCode
               AND D.WorkOrder = W.WorkOrder AND D.CompletedDate = W.CompletedDate
               AND W.JobStatus IN ('Completed', 'Closed');

            SET @RowCount = @@ROWCOUNT;

        COMMIT TRANSACTION;

        SET @TaskMsg = 'PMHistory: ' + CAST(@RowCount AS varchar(20)) + ' row(s) loaded.';
        EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;
        EXEC dbo.usp_TaskLogEnd @TaskNumber, @StartTime, 'OK', @TaskMsg, 'PMHistory refresh';
    END TRY
    BEGIN CATCH
        IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;

        SET @ErrorMsg = ERROR_MESSAGE();

        EXEC dbo.usp_TaskLogFailed @TaskNumber, @StartTime, @ErrorMsg;


        THROW;
    END CATCH
END
GO

GRANT EXECUTE ON dbo.usp_RefreshPMHistory TO [reporting_svc];
GO
