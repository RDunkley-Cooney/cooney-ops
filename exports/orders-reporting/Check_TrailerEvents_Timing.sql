/*
    Check_TrailerEvents_Timing.sql   (2026-12-27)   Run on CnySQL1 in SSMS as an admin. READ ONLY: it changes nothing in DBA or TMW.
    Takes about 2 to 4 minutes, much like one or two runs of the quick order refresh. Progress shows in the Messages tab.

    usp_RefreshOrderTrailerEvents (quick) averages 96 seconds, against 6 for the orders and legs together. It asks TMW two things:
      A = the hooks / drops on the live orders        B = hooks / drops on trips with no order at all
    This times each one as the procedure has it now ("now") and as rewritten ("new"), and compares the rows they return.
    One grid: names, counts and seconds only. A row or two of difference is normal if dispatch changes a stop between two pulls.
*/
USE [DBA];
GO
SET NOCOUNT ON;
DECLARE @QuickDays int = 7, @QMin int, @QCount int, @QList nvarchar(max), @QOrd nvarchar(max), @t datetime2, @Sql nvarchar(max), @i int, @Name varchar(20), @Msg nvarchar(200);
IF OBJECT_ID('tempdb..#QOrders') IS NOT NULL DROP TABLE #QOrders;
IF OBJECT_ID('tempdb..#E') IS NOT NULL DROP TABLE #E;
IF OBJECT_ID('tempdb..#Q') IS NOT NULL DROP TABLE #Q;
IF OBJECT_ID('tempdb..#R') IS NOT NULL DROP TABLE #R;
CREATE TABLE #QOrders (ord_hdrnumber int NOT NULL PRIMARY KEY);
CREATE TABLE #E (Q varchar(20) NOT NULL, stp_number int, ord_hdrnumber int, mov_number int, lgh_number int, stp_event varchar(20), stp_status varchar(20),
                 cmp_id varchar(50), stp_arrivaldate datetime, stp_departuredate datetime, trl_id varchar(50), lgh_tractor varchar(50), lgh_driver1 varchar(50));
CREATE TABLE #Q (No int NOT NULL PRIMARY KEY, Name varchar(20) NOT NULL, RemoteSql nvarchar(max) NOT NULL);
CREATE TABLE #R (No int NOT NULL, Item varchar(60) NOT NULL, Seconds decimal(9, 1) NULL, [Rows] int NULL, Detail nvarchar(max) NULL);

-- the live orders, exactly as the procedure picks them
INSERT INTO #QOrders (ord_hdrnumber)
SELECT DISTINCT CAST(LTRIM(RTRIM([Order Number])) AS int)
FROM dbo.OrdersReporting
WHERE LTRIM(RTRIM([Order Number])) NOT LIKE '%[^0-9]%' AND LTRIM(RTRIM([Order Number])) <> ''
  AND ([Order Stage] IN ('In Yard', 'Open', 'Completed') OR [Delivery Date Only] >= DATEADD(day, -@QuickDays, CAST(GETDATE() AS date)));
SELECT @QCount = COUNT(*) FROM #QOrders;
IF @QCount > 50
    SELECT @QMin = ord_hdrnumber FROM (SELECT ord_hdrnumber, ROW_NUMBER() OVER (ORDER BY ord_hdrnumber) AS rn FROM #QOrders) AS X WHERE rn = 51;
SET @QList = STUFF((SELECT N', ' + CAST(ord_hdrnumber AS nvarchar(12)) FROM #QOrders WHERE @QMin IS NULL OR ord_hdrnumber < @QMin
                    ORDER BY ord_hdrnumber FOR XML PATH('')), 1, 2, N'');
SET @QOrd = N'(' + CASE WHEN @QMin IS NOT NULL THEN N'ORDNO >= ' + CAST(@QMin AS nvarchar(12)) + N' OR ' ELSE N'' END + N'ORDNO IN (' + ISNULL(@QList, N'0') + N'))';
INSERT INTO #R (No, Item, [Rows], Detail)
SELECT 0, 'Live orders', @QCount, CAST((SELECT COUNT(*) FROM #QOrders WHERE @QMin IS NULL OR ord_hdrnumber < @QMin) AS varchar(10)) + ' older ones by number, the rest from the 51st up';

DECLARE @Cols nvarchar(max), @Joins nvarchar(max), @Evt nvarchar(200), @NoOrd nvarchar(max), @Arr nvarchar(200), @Upd nvarchar(200);
SET @Cols = N'E.mov_number, E.lgh_number, E.stp_event, E.stp_status, E.cmp_id, E.cmp_name, E.stp_state, E.stp_arrivaldate, E.stp_departuredate,
 E.stp_arr_confirmed, E.stp_dep_confirmed, E.trl_id, L.lgh_tractor, L.lgh_driver1, D.mpp_firstname, D.mpp_lastname, C.cmp_latseconds, C.cmp_longseconds ';
SET @Joins = N'LEFT JOIN [Transit_Live].[dbo].[legheader] AS L WITH (NOLOCK) ON L.lgh_number = E.lgh_number
LEFT JOIN [Transit_Live].[dbo].[manpowerprofile] AS D WITH (NOLOCK) ON D.mpp_id = L.lgh_driver1
LEFT JOIN [Transit_Live].[dbo].[company] AS C WITH (NOLOCK) ON C.cmp_id = E.cmp_id ';
SET @Evt = N'E.stp_event IN (''HLT'', ''DLT'', ''HMT'', ''DMT'')';
SET @NoOrd = N' AND NOT EXISTS (SELECT 1 FROM [Transit_Live].[dbo].[stops] AS S3 WITH (NOLOCK) WHERE S3.mov_number = E.mov_number AND S3.ord_hdrnumber > 0)';
SET @Arr = N'stp_arrivaldate >= DATEADD(day, -' + CAST(@QuickDays AS nvarchar(10)) + N', GETDATE())';
SET @Upd = N'last_updatedate >= DATEADD(day, DATEDIFF(day, 0, GETDATE()) - 1, 0)';

-- A now: the orders go through the big TMW order view.   A new: straight to orderheader
INSERT INTO #Q (No, Name, RemoteSql)
SELECT 1, 'A now', N'SELECT E.stp_number, M.ord_hdrnumber, ' + @Cols + N'FROM [Transit_Live].[dbo].[stops] AS E WITH (NOLOCK)
JOIN (SELECT DISTINCT S2.mov_number, S2.ord_hdrnumber FROM [Transit_Live].[dbo].[stops] AS S2 WITH (NOLOCK)
      WHERE S2.ord_hdrnumber IN (SELECT [Order Header Number] FROM [Transit_Live].[dbo].[vTTSTMW_OrderandInvoiceInformation_Custom] WITH (NOLOCK)
            WHERE [Delivery Date Only] >= ''20250101'' AND [Order Status] <> ''MST'' AND [RevType1] = ''CBS'' AND [Order Header Number] > 0 AND '
     + REPLACE(@QOrd, N'ORDNO', N'[Order Header Number]') + N')) AS M ON M.mov_number = E.mov_number ' + @Joins + N'WHERE ' + @Evt
UNION ALL
SELECT 2, 'A new', N'SELECT E.stp_number, M.ord_hdrnumber, ' + @Cols + N'FROM [Transit_Live].[dbo].[stops] AS E WITH (NOLOCK)
JOIN (SELECT DISTINCT S2.mov_number, S2.ord_hdrnumber FROM [Transit_Live].[dbo].[orderheader] AS O WITH (NOLOCK)
      JOIN [Transit_Live].[dbo].[stops] AS S2 WITH (NOLOCK) ON S2.ord_hdrnumber = O.ord_hdrnumber
      WHERE O.ord_revtype1 = ''CBS'' AND O.ord_status <> ''MST'' AND O.ord_hdrnumber > 0 AND '
     + REPLACE(@QOrd, N'ORDNO', N'O.ord_hdrnumber') + N') AS M ON M.mov_number = E.mov_number ' + @Joins + N'WHERE ' + @Evt
-- B now: arrival date OR changed date in one filter.   B new: the two looked up separately, then joined
UNION ALL
SELECT 3, 'B now', N'SELECT E.stp_number, CAST(NULL AS int) AS ord_hdrnumber, ' + @Cols + N'FROM [Transit_Live].[dbo].[stops] AS E WITH (NOLOCK) ' + @Joins
     + N'WHERE ' + @Evt + N' AND (E.' + @Arr + N' OR E.' + @Upd + N')' + @NoOrd
UNION ALL
SELECT 4, 'B new', N'SELECT E.stp_number, CAST(NULL AS int) AS ord_hdrnumber, ' + @Cols + N'FROM (SELECT K1.stp_number FROM [Transit_Live].[dbo].[stops] AS K1 WITH (NOLOCK) WHERE K1.' + @Arr
     + N' UNION SELECT K2.stp_number FROM [Transit_Live].[dbo].[stops] AS K2 WITH (NOLOCK) WHERE K2.' + @Upd + N') AS K
JOIN [Transit_Live].[dbo].[stops] AS E WITH (NOLOCK) ON E.stp_number = K.stp_number ' + @Joins + N'WHERE ' + @Evt + @NoOrd;

SET @i = 1;
WHILE @i <= 4
BEGIN
    SELECT @Name = Name, @Sql = N'INSERT INTO #E (Q, stp_number, ord_hdrnumber, mov_number, lgh_number, stp_event, stp_status, cmp_id, stp_arrivaldate, stp_departuredate, trl_id, lgh_tractor, lgh_driver1)
SELECT DISTINCT ''' + Name + N''', stp_number, ord_hdrnumber, mov_number, lgh_number, stp_event, stp_status, cmp_id, stp_arrivaldate, stp_departuredate, trl_id, lgh_tractor, lgh_driver1
FROM OPENQUERY(SRVSQL_Reporting, ''' + REPLACE(RemoteSql, N'''', N'''''') + N''') AS Q;' FROM #Q WHERE No = @i;
    SET @Msg = CONVERT(varchar(8), GETDATE(), 108) + N'  running ' + @Name; RAISERROR(@Msg, 0, 1) WITH NOWAIT;
    SET @t = SYSDATETIME();
    BEGIN TRY
        EXEC sp_executesql @Sql;
        INSERT INTO #R (No, Item, Seconds, [Rows]) SELECT @i, @Name, DATEDIFF(millisecond, @t, SYSDATETIME()) / 1000.0, COUNT(*) FROM #E WHERE Q = @Name;
    END TRY
    BEGIN CATCH
        INSERT INTO #R (No, Item, Seconds, Detail) SELECT @i, @Name, DATEDIFF(millisecond, @t, SYSDATETIME()) / 1000.0, N'FAILED: ' + ERROR_MESSAGE();
    END CATCH
    SET @i = @i + 1;
END

-- do the rewrites return the same rows?
INSERT INTO #R (No, Item, [Rows], Detail)
SELECT 5, P.L + ': only in now', (SELECT COUNT(*) FROM (SELECT stp_number, ord_hdrnumber, mov_number, lgh_number, stp_event, trl_id, lgh_tractor, lgh_driver1 FROM #E WHERE Q = P.L + ' now'
       EXCEPT SELECT stp_number, ord_hdrnumber, mov_number, lgh_number, stp_event, trl_id, lgh_tractor, lgh_driver1 FROM #E WHERE Q = P.L + ' new') AS X), 'should be 0 or close to it'
FROM (SELECT 'A' AS L UNION ALL SELECT 'B') AS P
UNION ALL
SELECT 5, P.L + ': only in new', (SELECT COUNT(*) FROM (SELECT stp_number, ord_hdrnumber, mov_number, lgh_number, stp_event, trl_id, lgh_tractor, lgh_driver1 FROM #E WHERE Q = P.L + ' new'
       EXCEPT SELECT stp_number, ord_hdrnumber, mov_number, lgh_number, stp_event, trl_id, lgh_tractor, lgh_driver1 FROM #E WHERE Q = P.L + ' now') AS X), 'should be 0 or close to it'
FROM (SELECT 'A' AS L UNION ALL SELECT 'B') AS P;

-- what TMW has indexed on its stops table (key columns; read only)
BEGIN TRY
    INSERT INTO #R (No, Item, Detail)
    EXEC (N'SELECT 6, ''stops index'', CAST(IndexName AS nvarchar(200)) + N'': '' + CAST(KeyCols AS nvarchar(1000)) FROM OPENQUERY(SRVSQL_Reporting, ''
SELECT i.name AS IndexName, CAST(STUFF((SELECT '''', '''' + c.name FROM [Transit_Live].sys.index_columns ic JOIN [Transit_Live].sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
  WHERE ic.object_id = i.object_id AND ic.index_id = i.index_id AND ic.key_ordinal > 0 ORDER BY ic.key_ordinal FOR XML PATH('''''''')), 1, 2, '''''''') AS nvarchar(1000)) AS KeyCols
FROM [Transit_Live].sys.indexes i JOIN [Transit_Live].sys.tables t ON t.object_id = i.object_id WHERE t.name = ''''stops'''' AND i.name IS NOT NULL'')');
END TRY
BEGIN CATCH
    INSERT INTO #R (No, Item, Detail) VALUES (6, 'stops index', N'could not be read: ' + ERROR_MESSAGE());
END CATCH

-- a pull that failed has nothing to compare
UPDATE R SET [Rows] = NULL, Detail = 'not compared: one of the two pulls failed'
FROM #R AS R WHERE R.No = 5 AND EXISTS (SELECT 1 FROM #R AS F WHERE F.No BETWEEN 1 AND 4 AND F.Detail LIKE 'FAILED%' AND LEFT(F.Item, 1) = LEFT(R.Item, 1));

SELECT Item, Seconds, [Rows], Detail FROM #R ORDER BY No, Item, Detail;
DROP TABLE #QOrders; DROP TABLE #E; DROP TABLE #Q; DROP TABLE #R;
GO
