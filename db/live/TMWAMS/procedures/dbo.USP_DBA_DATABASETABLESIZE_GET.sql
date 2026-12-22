----------------------------------
--- TMW_DBA
--- VERSION 1.00.00 SQL SCRIPT
---
--- Created 05/05/2011
--------------------------------
-- EXEC [dbo].[USP_DBA_DATABASETABLESIZE_GET] 'T1231mbouc135'
CREATE PROCEDURE [dbo].[USP_DBA_DATABASETABLESIZE_GET](@TMW_DATABASENAME [varchar](50))
AS
BEGIN
DECLARE @TMW_SERVERNAME [VARCHAR](50)
DECLARE @SQLSTRING      [VARCHAR](70)
DECLARE @SQL            [VARCHAR](MAX)


SELECT @SQLSTRING = [dbo].[TMT_CREATE_SSTRING](@TMW_SERVERNAME,@TMW_DATABASENAME)
SELECT @SQL = 'IF  OBJECT_ID(''tempdb..#tempTableSize'') IS NULL CREATE TABLE #tempTableSize (TableName NVARCHAR (150), RowsCnt VARCHAR (11), ReservedSpace VARCHAR(18), DataSpace VARCHAR(18), CombinedIndexSpace VARCHAR(18), UnusedSpace VARCHAR(18)) '+
'EXEC '+@SQLSTRING+'[sp_MSforeachtable] ''INSERT INTO #tempTableSize (TableName, RowsCnt, ReservedSpace, DataSpace, CombinedIndexSpace, UnusedSpace) EXEC sp_spaceused ''''?'''', FALSE'''+
' SELECT TableName, RowsCnt, ReservedSpace, DataSpace, CombinedIndexSpace, UnusedSpace FROM #tempTableSize ORDER BY TableName IF  OBJECT_ID(''tempdb..#tempTableSize'') IS NOT NULL DROP TABLE #tempTableSize'
EXEC (@SQL)

END
GO
