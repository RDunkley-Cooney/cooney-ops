CREATE PROCEDURE dbo.usp_RefreshOpenWorkOrders
AS
BEGIN
    SET NOCOUNT ON;

    DECLARE @StartTime datetime2 = SYSDATETIME();
    DECLARE @RowCount  int;
    DECLARE @ErrorMsg  nvarchar(max);
    DECLARE @TaskNumber int = 12;      -- Task tables: see script 25 / 26
    DECLARE @TaskMsg   nvarchar(4000);

    EXEC dbo.usp_TaskLogStart @TaskNumber, 'OpenWorkOrders refresh';

    BEGIN TRY
        BEGIN TRANSACTION;

            TRUNCATE TABLE dbo.OpenWorkOrders;

            INSERT INTO dbo.OpenWorkOrders
            (
                [Unit], [Work Order], [Status], [Shop], [Priority], [Opened Date], [Days Open],
                [Annual Section Status], [Sections], [Work Items],
                [Created By], [Last Modified], [Modified By]
            )
            SELECT
                COALESCE(RTRIM(U.UNITNUMBER), 'ID ' + CAST(O.UNITID AS varchar(20))),
                RTRIM(O.ORDERNUM),
                RTRIM(O.STATUS),
                RTRIM(O.SHOPID),
                O.PRIORITY,
                CAST(O.OPENED AS date),
                DATEDIFF(day, CAST(O.OPENED AS date), CAST(GETDATE() AS date)),
                AN.SecStatus,
                SC.Cnt,
                LEFT(WI.Items, 500),
                RTRIM(O.CREATEDBY),
                CAST(O.MODIFIED AS date),
                RTRIM(O.MODIFIEDBY)
            FROM TMWAMS.dbo.ORDERS AS O
            LEFT JOIN (
                -- VIEW_UNITS can list a unit more than once
                SELECT UNITID, UNITNUMBER,
                       ROW_NUMBER() OVER (PARTITION BY UNITID ORDER BY UNITNUMBER) AS rn
                FROM TMWAMS.dbo.VIEW_UNITS
            ) AS U
                ON U.UNITID = O.UNITID AND U.rn = 1
            OUTER APPLY (
                SELECT TOP 1 RTRIM(S.SECSTATUS) AS SecStatus
                FROM TMWAMS.dbo.ORDERSEC AS S
                WHERE S.ORDERID = O.ORDERID AND RTRIM(S.COMPCODE) = '000-004'
                ORDER BY S.SECTION
            ) AS AN
            OUTER APPLY (
                -- sections on the order, and how many are finished (COMPLETE / CLOSED /
                -- CANCELED, or a completed date), same test as the annual safety procs
                SELECT COUNT(*) AS Cnt,
                       SUM(CASE WHEN RTRIM(S.SECSTATUS) IN ('COMPLETE', 'CLOSED', 'CANCELED')
                                  OR S.COMPLTDATE IS NOT NULL THEN 1 ELSE 0 END) AS Done
                FROM TMWAMS.dbo.ORDERSEC AS S
                WHERE S.ORDERID = O.ORDERID AND S.SECTION > 0
            ) AS SC
            OUTER APPLY (
                SELECT STUFF((
                    SELECT '; ' + T.Txt
                    FROM (
                        SELECT S.SECTION,
                               -- drop control characters (TMT comments hold CHAR(0) etc., which
                               -- FOR XML refuses; binary collation so CHAR(0) matches), then
                               -- turn RTF comments into plain text
                               dbo.fn_StripRtf(
                                   REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(RTRIM(S.SECCOMMENT) COLLATE Latin1_General_BIN, CHAR(0), ''), CHAR(1), ''), CHAR(2), ''), CHAR(3), ''), CHAR(4), ''), CHAR(5), ''), CHAR(6), ''), CHAR(7), ''), CHAR(8), ''), CHAR(11), ''), CHAR(12), ''), CHAR(14), ''), CHAR(15), ''), CHAR(16), ''), CHAR(17), ''), CHAR(18), ''), CHAR(19), ''), CHAR(20), ''), CHAR(21), ''), CHAR(22), ''), CHAR(23), ''), CHAR(24), ''), CHAR(25), ''), CHAR(26), ''), CHAR(27), ''), CHAR(28), ''), CHAR(29), ''), CHAR(30), ''), CHAR(31), '')) AS Txt
                        FROM TMWAMS.dbo.ORDERSEC AS S
                        WHERE S.ORDERID = O.ORDERID
                          AND S.SECTION > 0
                          AND RTRIM(ISNULL(S.SECCOMMENT, '')) <> ''
                    ) AS T
                    WHERE T.Txt <> ''
                    ORDER BY T.SECTION
                    FOR XML PATH(''), TYPE).value('.', 'varchar(max)'), 1, 2, '') AS Items
            ) AS WI
            WHERE RTRIM(O.ORDERTYPE) = 'REPAIR'
              AND RTRIM(O.STATUS) IN ('OPEN', 'PENDING')
              -- 2026-10-24: leave out an order whose sections are all finished (e.g. its only
              -- section is complete but the order hasn't been closed yet). An order with any
              -- section still open stays. An order with no sections stays.
              AND NOT (SC.Cnt > 0 AND SC.Done = SC.Cnt);

            SET @RowCount = @@ROWCOUNT;

        COMMIT TRANSACTION;

        SET @TaskMsg = 'OpenWorkOrders: ' + CAST(@RowCount AS varchar(20)) + ' row(s) loaded.';
        EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;
        EXEC dbo.usp_TaskLogEnd @TaskNumber, @StartTime, 'OK', @TaskMsg, 'OpenWorkOrders refresh';
    END TRY
    BEGIN CATCH
        IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;

        SET @ErrorMsg = ERROR_MESSAGE();

        EXEC dbo.usp_TaskLogFailed @TaskNumber, @StartTime, @ErrorMsg;


        THROW;
    END CATCH
END
GO
