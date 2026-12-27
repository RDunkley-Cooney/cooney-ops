/*
    01_IndexReview_ReadOnly.sql   (2026-12-27)   Run on CnySQL1 in SSMS as an admin. READ ONLY: it changes nothing in DBA
    (its one temp table goes away with the window). Safe to re-run.

    Shows how the payroll and fuel tables are indexed on the server and how much each index is really used.
    One grid. It holds table, index and column names and counts only: no pay amounts, names or card numbers.

      0 Server      when SQL Server last started: the usage counts below only go back to then
      1 Table       rows, size, and whether the table has a clustered index ("HEAP" = it does not)
      2 Index       key columns, included columns, times used (seeks / scans / lookups) against times updated
      3 Missing     indexes SQL Server itself wished it had (a hint, not an order: many overlap)
      4 Procedure   the fuel / payroll procedures still in the plan cache, by average run time
*/
USE [DBA];
GO
SET NOCOUNT ON;
IF OBJECT_ID('tempdb..#R') IS NOT NULL DROP TABLE #R;
CREATE TABLE #R (Section varchar(20) NOT NULL, TableName nvarchar(128) NULL, Item nvarchar(300) NULL,
                 [Rows] bigint NULL, MB decimal(12, 1) NULL, Seeks bigint NULL, Scans bigint NULL, Lookups bigint NULL, Updates bigint NULL,
                 Detail nvarchar(max) NULL, SortNo decimal(28, 2) NULL);

DECLARE @T TABLE (object_id int NOT NULL PRIMARY KEY, TableName nvarchar(128) NOT NULL);
INSERT INTO @T (object_id, TableName)
SELECT t.object_id, t.name
FROM sys.tables AS t
WHERE t.schema_id = SCHEMA_ID('dbo')
  AND (   t.name LIKE 'Fuel%' OR t.name LIKE 'BrokerPay%' OR t.name LIKE 'BrokerFuel%' OR t.name LIKE 'DriverPay%'
       OR t.name LIKE 'Payroll%' OR t.name LIKE 'PTORebate%' OR t.name LIKE 'UnionContract%'
       OR t.name IN ('OrdersReporting', 'OrderLegs', 'PNetPerformX'));      -- the other big tables the pay and fuel views read

-- 0) how far back the counts go
INSERT INTO #R (Section, Item, Detail)
SELECT '0 Server', 'Started ' + CONVERT(varchar(16), sqlserver_start_time, 120), 'Version ' + CAST(SERVERPROPERTY('ProductVersion') AS nvarchar(40))
FROM sys.dm_os_sys_info;

-- 1) tables
INSERT INTO #R (Section, TableName, Item, [Rows], MB, SortNo)
SELECT '1 Table', T.TableName, CASE WHEN MIN(p.index_id) = 0 THEN 'HEAP (no clustered index)' ELSE 'Clustered' END,
       SUM(CASE WHEN p.index_id IN (0, 1) THEN p.row_count ELSE 0 END), SUM(p.reserved_page_count) * 8 / 1024.0,
       -SUM(p.reserved_page_count)
FROM @T AS T
JOIN sys.dm_db_partition_stats AS p ON p.object_id = T.object_id
GROUP BY T.TableName;

-- 2) indexes: what they hold and how they are used
INSERT INTO #R (Section, TableName, Item, [Rows], MB, Seeks, Scans, Lookups, Updates, Detail, SortNo)
SELECT '2 Index', T.TableName, ISNULL(i.name, '(heap)'), P.RowCnt, P.Pages * 8 / 1024.0,
       ISNULL(u.user_seeks, 0), ISNULL(u.user_scans, 0), ISNULL(u.user_lookups, 0), ISNULL(u.user_updates, 0),
       CASE i.type WHEN 0 THEN 'HEAP' WHEN 1 THEN 'CLUSTERED' WHEN 2 THEN 'NONCLUSTERED' ELSE 'OTHER' END
       + CASE WHEN i.is_primary_key = 1 THEN ' PK' WHEN i.is_unique = 1 THEN ' UNIQUE' ELSE '' END
       + CASE WHEN i.is_disabled = 1 THEN ' DISABLED' ELSE '' END
       + ISNULL(' (' + STUFF((SELECT ', ' + c.name + CASE WHEN ic.is_descending_key = 1 THEN ' DESC' ELSE '' END
                              FROM sys.index_columns AS ic JOIN sys.columns AS c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
                              WHERE ic.object_id = i.object_id AND ic.index_id = i.index_id AND ic.key_ordinal > 0
                              ORDER BY ic.key_ordinal FOR XML PATH('')), 1, 2, '') + ')', '')
       + ISNULL(' INCLUDE (' + STUFF((SELECT ', ' + c.name
                              FROM sys.index_columns AS ic JOIN sys.columns AS c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
                              WHERE ic.object_id = i.object_id AND ic.index_id = i.index_id AND ic.is_included_column = 1
                              ORDER BY ic.index_column_id FOR XML PATH('')), 1, 2, '') + ')', '')
       + CASE WHEN i.has_filter = 1 THEN ' FILTERED' ELSE '' END
       + ISNULL('; statistics ' + CONVERT(varchar(16), STATS_DATE(i.object_id, i.index_id), 120), ''),
       i.index_id
FROM @T AS T
JOIN sys.indexes AS i ON i.object_id = T.object_id AND i.is_hypothetical = 0
CROSS APPLY (SELECT SUM(ps.row_count) AS RowCnt, SUM(ps.reserved_page_count) AS Pages
             FROM sys.dm_db_partition_stats AS ps WHERE ps.object_id = i.object_id AND ps.index_id = i.index_id) AS P
LEFT JOIN sys.dm_db_index_usage_stats AS u ON u.database_id = DB_ID() AND u.object_id = i.object_id AND u.index_id = i.index_id;

-- 3) SQL Server's own missing-index hints for these tables
INSERT INTO #R (Section, TableName, Item, Seeks, Scans, Detail, SortNo)
SELECT TOP (40) '3 Missing', T.TableName, 'Score ' + CONVERT(varchar(30), CAST(S.Score AS decimal(18, 0))), g.user_seeks, g.user_scans,
       'Equal: ' + ISNULL(d.equality_columns COLLATE DATABASE_DEFAULT, '-') + ' | Range: ' + ISNULL(d.inequality_columns COLLATE DATABASE_DEFAULT, '-')
       + ' | Include: ' + ISNULL(d.included_columns COLLATE DATABASE_DEFAULT, '-')
       + ' | Helps ' + CONVERT(varchar(20), CAST(g.avg_user_impact AS decimal(5, 0))) + '%, query cost ' + CONVERT(varchar(30), CAST(g.avg_total_user_cost AS decimal(18, 2))),
       -CAST(S.Score AS decimal(18, 0))
FROM sys.dm_db_missing_index_details AS d
JOIN @T AS T ON T.object_id = d.object_id
JOIN sys.dm_db_missing_index_groups AS mg ON mg.index_handle = d.index_handle
JOIN sys.dm_db_missing_index_group_stats AS g ON g.group_handle = mg.index_group_handle
CROSS APPLY (SELECT g.avg_total_user_cost * (g.avg_user_impact / 100.0) * (g.user_seeks + g.user_scans) AS Score) AS S
WHERE d.database_id = DB_ID()
ORDER BY S.Score DESC;

-- 4) procedures (names and timings only)
INSERT INTO #R (Section, Item, Detail, SortNo)
SELECT '4 Procedure', OBJECT_NAME(q.object_id, q.database_id),
       'Runs ' + CAST(q.Runs AS varchar(20)) + ', average ' + CAST(CAST(q.Elapsed / 1000.0 / q.Runs AS decimal(18, 0)) AS varchar(30)) + ' ms, longest '
       + CAST(CAST(q.MaxElapsed / 1000.0 AS decimal(18, 0)) AS varchar(30)) + ' ms, average reads ' + CAST(q.Reads / q.Runs AS varchar(30))
       + ', last run ' + CONVERT(varchar(16), q.LastRun, 120),
       -q.Elapsed / q.Runs
FROM (SELECT s.object_id, s.database_id, SUM(s.execution_count) AS Runs, SUM(s.total_elapsed_time) AS Elapsed,
             MAX(s.max_elapsed_time) AS MaxElapsed, SUM(s.total_logical_reads) AS Reads, MAX(s.last_execution_time) AS LastRun
      FROM sys.dm_exec_procedure_stats AS s WHERE s.database_id = DB_ID() GROUP BY s.object_id, s.database_id) AS q
WHERE q.Runs > 0
  AND (   OBJECT_NAME(q.object_id, q.database_id) LIKE '%Fuel%' OR OBJECT_NAME(q.object_id, q.database_id) LIKE '%Pay%'
       OR OBJECT_NAME(q.object_id, q.database_id) LIKE '%PTORebate%' OR OBJECT_NAME(q.object_id, q.database_id) LIKE '%RefreshOrder%');

SELECT Section, TableName, Item, [Rows], MB, Seeks, Scans, Lookups, Updates, Detail
FROM #R
ORDER BY Section, CASE WHEN Section = '2 Index' THEN TableName END, SortNo, TableName, Item;
DROP TABLE #R;
GO
