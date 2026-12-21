/*
    Open work orders (detail) -- refresh proc. Run on CnySQL1 in DBA.

    dbo.usp_RefreshOpenWorkOrders: full reload of dbo.OpenWorkOrders from
    TMWAMS (same server). Only ORDERTYPE = 'REPAIR' with STATUS OPEN or
    PENDING (INVOICE and INDIRECT orders reuse the same numbers; see the
    history notes). Truncate + insert in one transaction.

    Logs to the shared Task tables as task 12 (Start Task / log line / End Task /
    TaskHeader status) -- see script 25.
*/

USE [DBA];
GO

-- Some TMT section comments are stored as RTF ({\rtf1\ansi ... CENTER HATCH \par }).
-- This turns that into plain text. Text that is not RTF is returned trimmed.
IF OBJECT_ID('dbo.fn_StripRtf', 'FN') IS NOT NULL DROP FUNCTION dbo.fn_StripRtf;
GO

CREATE FUNCTION dbo.fn_StripRtf (@s varchar(max))
RETURNS varchar(max)
AS
BEGIN
    IF @s IS NULL RETURN NULL;
    IF LEFT(LTRIM(@s), 5) <> '{\rtf' RETURN LTRIM(RTRIM(@s));

    DECLARE @out varchar(max) = '';
    DECLARE @i int = 1, @j int, @n int = LEN(@s);
    DECLARE @c char(1), @next char(1), @word varchar(32), @hex varchar(2);
    DECLARE @depth int = 0, @skipDepth int = 0;     -- skipDepth <> 0: inside a group to drop (font table etc.)

    WHILE @i <= @n
    BEGIN
        SET @c = SUBSTRING(@s, @i, 1);

        IF @c = '{'
        BEGIN
            SET @depth += 1;
            SET @i += 1;
            -- groups that are not text: font/colour tables, stylesheet, info, anything starting {\*
            IF @skipDepth = 0 AND (   SUBSTRING(@s, @i, 2)  = '\*'
                                   OR SUBSTRING(@s, @i, 8)  = '\fonttbl'
                                   OR SUBSTRING(@s, @i, 9)  = '\colortbl'
                                   OR SUBSTRING(@s, @i, 11) = '\stylesheet'
                                   OR SUBSTRING(@s, @i, 5)  = '\info')
                SET @skipDepth = @depth;
            CONTINUE;
        END

        IF @c = '}'
        BEGIN
            IF @skipDepth <> 0 AND @depth = @skipDepth SET @skipDepth = 0;
            SET @depth -= 1;
            SET @i += 1;
            CONTINUE;
        END

        IF @c = '\'
        BEGIN
            SET @next = SUBSTRING(@s, @i + 1, 1);

            IF @next IN ('\', '{', '}')                     -- escaped literal
            BEGIN
                IF @skipDepth = 0 SET @out += @next;
                SET @i += 2;
                CONTINUE;
            END

            IF @next = ''''                                  -- \'hh  hex-coded character
            BEGIN
                SET @hex = SUBSTRING(@s, @i + 2, 2);
                IF @skipDepth = 0 AND LEN(@hex) = 2 AND @hex NOT LIKE '%[^0-9A-Fa-f]%'
                    SET @out += CHAR(CONVERT(int, CONVERT(varbinary(1), @hex, 2)));
                SET @i += 4;
                CONTINUE;
            END

            IF @next = '~'                                   -- non-breaking space
            BEGIN
                IF @skipDepth = 0 SET @out += ' ';
                SET @i += 2;
                CONTINUE;
            END

            IF @next COLLATE Latin1_General_BIN LIKE '[a-zA-Z]'   -- control word
            BEGIN
                SET @j = @i + 1;
                WHILE SUBSTRING(@s, @j, 1) COLLATE Latin1_General_BIN LIKE '[a-zA-Z]' SET @j += 1;
                SET @word = SUBSTRING(@s, @i + 1, @j - @i - 1);
                IF SUBSTRING(@s, @j, 1) = '-' SET @j += 1;
                WHILE SUBSTRING(@s, @j, 1) LIKE '[0-9]' SET @j += 1;
                IF SUBSTRING(@s, @j, 1) = ' ' SET @j += 1;  -- one space ends the control word
                IF @word = 'u' SET @j += 1;                 -- skip the fallback character after \uN
                IF @skipDepth = 0 AND @word IN ('par', 'line', 'tab') SET @out += ' ';
                SET @i = @j;
                CONTINUE;
            END

            SET @i += 2;                                     -- any other escape: drop it
            CONTINUE;
        END

        IF @skipDepth = 0 AND @depth > 0 AND @c NOT IN (CHAR(13), CHAR(10))
            SET @out += @c;
        SET @i += 1;
    END

    WHILE CHARINDEX('  ', @out) > 0 SET @out = REPLACE(@out, '  ', ' ');
    RETURN LTRIM(RTRIM(@out));
END
GO

GRANT EXECUTE ON dbo.fn_StripRtf TO [reporting_svc];
GO

IF OBJECT_ID('dbo.usp_RefreshOpenWorkOrders', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_RefreshOpenWorkOrders;
GO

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
                SELECT COUNT(*) AS Cnt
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
              AND RTRIM(O.STATUS) IN ('OPEN', 'PENDING');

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

GRANT EXECUTE ON dbo.usp_RefreshOpenWorkOrders TO [reporting_svc];
GO
