CREATE PROCEDURE dbo.usp_RefreshPMDue
AS
BEGIN
    SET NOCOUNT ON;

    DECLARE @Today     date = CAST(GETDATE() AS date);
    DECLARE @StartTime datetime2 = SYSDATETIME();
    DECLARE @RowCount  int;
    DECLARE @ErrorMsg  nvarchar(max);
    DECLARE @TaskNumber int = 10;      -- Task tables: see script 25 / 26
    DECLARE @TaskMsg   nvarchar(4000);

    EXEC dbo.usp_TaskLogStart @TaskNumber, 'PMDue refresh';

    BEGIN TRY
        IF OBJECT_ID('tempdb..#Calc') IS NOT NULL DROP TABLE #Calc;

        -- One row per unit + PM + interval (a PM can have a days and a meter interval).
        ;WITH Codes AS (
            SELECT RTRIM(COMPCODE) AS CompCode, MAX(RTRIM(DESCRIPTION)) AS Descr
            FROM TMWAMS.dbo.INTEGRATION_PMDUE_REPORT
            GROUP BY RTRIM(COMPCODE)
        ),
        Sched AS (
            SELECT S.UNITID, RTRIM(S.COMPCODE) AS CompCode, CAST(S.LASTDONE AS date) AS LastDone,
                   ROW_NUMBER() OVER (PARTITION BY S.UNITID, RTRIM(S.COMPCODE) ORDER BY S.PMSCHEDID DESC) AS rn
            FROM TMWAMS.dbo.PMSCHED AS S
            INNER JOIN Codes AS C ON C.CompCode = RTRIM(S.COMPCODE)
        )
        SELECT
            S.UNITID, S.CompCode, S.LastDone,
            F.FACTORTYPE,
            F.[INTERVAL]                           AS IntervalVal,
            CASE WHEN F.FACTORTYPE = 'D' THEN 'DAYS' ELSE RTRIM(MD.METERTYPE) END AS Meter,
            CASE
                WHEN S.LastDone IS NULL OR F.[INTERVAL] IS NULL THEN NULL
                WHEN F.FACTORTYPE = 'D' THEN CAST(DATEDIFF(day, S.LastDone, @Today) AS decimal(18, 2))
                ELSE CAST(ISNULL(PR.Used, 0) AS decimal(18, 2))
            END                                    AS Util
        INTO #Calc
        FROM Sched AS S
        LEFT JOIN TMWAMS.dbo.PMFACTOR AS F
            ON F.UNITID = S.UNITID AND RTRIM(F.COMPCODE) = S.CompCode AND F.[INTERVAL] > 0
        LEFT JOIN TMWAMS.dbo.UNITMTR AS M
            ON M.UNITID = S.UNITID AND M.UMETERID = F.UMETERID AND F.FACTORTYPE <> 'D'
        LEFT JOIN TMWAMS.dbo.METERDEF AS MD
            ON MD.METERDEFID = M.METERDEFID
        OUTER APPLY (
            -- distance / hours logged on that meter since the Last Done date
            SELECT SUM(R.RELREADING) AS Used
            FROM TMWAMS.dbo.VIEW_METERREADING AS R
            WHERE F.FACTORTYPE <> 'D'
              AND R.UNITID = S.UNITID AND R.UMETERID = F.UMETERID
              AND R.READDAY > S.LastDone
        ) AS PR
        WHERE S.rn = 1;

        BEGIN TRANSACTION;

            TRUNCATE TABLE dbo.PMDue;

            INSERT INTO dbo.PMDue
            (
                [Unit], [Unit Type], [Unit Status], [Activity], [Component Code], [Component],
                [Last Done], [Due %], [Interval], [Utilization], [Utilization Balance],
                [Meter], [Due Date], [Location Status], [Shop]
            )
            SELECT
                RTRIM(U.UNITNUMBER),
                COALESCE(A.[Type], RTRIM(U.[TYPE])),
                CASE WHEN A.[Number] IS NULL THEN RTRIM(U.STATUS)
                     WHEN A.[Active] = 1     THEN 'ACTIVE'
                     ELSE 'INACTIVE' END,
                RA.Activity,
                X.CompCode,
                C.Descr,
                X.LastDone,
                CAST(X.Util * 100.0 / X.IntervalVal AS decimal(9, 2)),
                X.IntervalVal,
                X.Util,
                X.IntervalVal - X.Util,
                X.Meter,
                CASE
                    WHEN X.LastDone IS NULL OR X.IntervalVal IS NULL THEN NULL
                    WHEN X.FACTORTYPE = 'D' THEN DATEADD(day, CAST(X.IntervalVal AS int), X.LastDone)
                    WHEN X.Util > 0 AND DATEDIFF(day, X.LastDone, @Today) > 0
                         AND X.IntervalVal * DATEDIFF(day, X.LastDone, @Today) / X.Util < 36500
                         THEN DATEADD(day, CAST(ROUND(X.IntervalVal * DATEDIFF(day, X.LastDone, @Today) / X.Util, 0) AS int), X.LastDone)
                END,
                RA.Loc,
                RA.Shop
            FROM (
                SELECT *, ROW_NUMBER() OVER (PARTITION BY UNITID, CompCode
                                             ORDER BY Util * 100.0 / NULLIF(IntervalVal, 0) DESC) AS rn
                FROM #Calc
            ) AS X
            INNER JOIN (
                -- VIEW_UNITS can list a unit more than once
                SELECT UNITID, UNITNUMBER, [TYPE], STATUS,
                       ROW_NUMBER() OVER (PARTITION BY UNITID ORDER BY UNITNUMBER) AS rn
                FROM TMWAMS.dbo.VIEW_UNITS
            ) AS U
                ON U.UNITID = X.UNITID AND U.rn = 1
            INNER JOIN (
                SELECT RTRIM(COMPCODE) AS CompCode, MAX(RTRIM(DESCRIPTION)) AS Descr
                FROM TMWAMS.dbo.INTEGRATION_PMDUE_REPORT
                GROUP BY RTRIM(COMPCODE)
            ) AS C
                ON C.CompCode = X.CompCode
            LEFT JOIN dbo.TrailerAssetInfo AS A
                ON A.[Number] = RTRIM(U.UNITNUMBER)
            OUTER APPLY (
                SELECT TOP 1 RTRIM(R.ACTIVCODE) AS Activity, RTRIM(R.PHYLOCATION) AS Loc, RTRIM(R.PHYSHOPLOCATION) AS Shop
                FROM TMWAMS.dbo.INTEGRATION_PMDUE_REPORT AS R
                WHERE R.UNITID = X.UNITID
                ORDER BY R.CREATEDON DESC
            ) AS RA
            WHERE X.rn = 1;

            SET @RowCount = @@ROWCOUNT;

        COMMIT TRANSACTION;

        SET @TaskMsg = 'PMDue: ' + CAST(@RowCount AS varchar(20)) + ' row(s) loaded.';
        EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;
        EXEC dbo.usp_TaskLogEnd @TaskNumber, @StartTime, 'OK', @TaskMsg, 'PMDue refresh';
    END TRY
    BEGIN CATCH
        IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;

        SET @ErrorMsg = ERROR_MESSAGE();

        EXEC dbo.usp_TaskLogFailed @TaskNumber, @StartTime, @ErrorMsg;


        THROW;
    END CATCH
END
GO
