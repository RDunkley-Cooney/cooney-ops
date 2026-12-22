----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.10 SQL SCRIPT
--- TMT1210_Script1.sql
---
---  CREATED 6/30/2011 MB (PCR: 7544)
----------------------------------
CREATE PROCEDURE DBO.USP_GETINDEXCOLUMNS
@DBNAME VARCHAR(40) ,
@TABLEOWNER NVARCHAR(128) ,
@TABLENAME NVARCHAR(128) ,
@INDNAME VARCHAR(100) ,
@KEYSTRING VARCHAR(1000) OUTPUT ,
@DEBUG TINYINT = 0
AS -- Declare variables to use in this example.
DECLARE @KEYNO INT ,
@CMD VARCHAR(1000)

CREATE TABLE #KEYCOLUMNS
(
KEYNO INT ,
COLNAME SYSNAME ,
COLORDERDESC TINYINT
)


SET @CMD = '
Use ' + @DbName + '
Declare @KeysTableID int
Set @KeysTableID = Object_ID(''' + RTRIM(@TableOwner) + '.'
+ RTRIM(@TableName)
+ ''')
Insert Into #keycolumns
Select
sk.keyno
, ''['' + Rtrim(sc.name) + '']''
, Case When Indexkey_Property(@KeysTableID, si.indid, sk.keyno, ''IsDescending'') = 1 Then 1 Else 0 End
From ' + @DbName + '.dbo.Syscolumns sc
Join ' + @DbName + '.dbo.Sysobjects so
On so.id = sc.id And so.id = @KeysTableID
Join ' + @DbName + '.dbo.Sysindexes si
On si.id = so.id And si.name = ''' + @IndName + '''
Join ' + @DbName + '.dbo.Sysindexkeys sk
On sk.id = so.id
And sk.indid = si.indid
And sk.colid = sc.colid
Order by sk.keyno'
IF @DEBUG = 1
PRINT @CMD
EXEC (@CMD)
IF @DEBUG = 1
SELECT  *
FROM    #KEYCOLUMNS
-- CREATE THE STRING
SET @KEYNO = NULL
SET @KEYNO = ( SELECT MIN(KEYNO)
FROM   #KEYCOLUMNS
)
IF @KEYNO IS NOT NULL
BEGIN
SET @KEYSTRING = ( SELECT COLNAME
+ CASE WHEN COLORDERDESC = 1 THEN ' DESC'
ELSE ''
END
FROM   #KEYCOLUMNS
WHERE  KEYNO = @KEYNO
)
END
SET @KEYNO = ( SELECT MIN(KEYNO)
FROM   #KEYCOLUMNS
WHERE  KEYNO > @KEYNO
)
WHILE @KEYNO IS NOT NULL
BEGIN
SET @KEYSTRING = @KEYSTRING + ', '
+ ( SELECT  COLNAME + CASE WHEN COLORDERDESC = 1 THEN ' DESC'
ELSE ''
END
FROM    #KEYCOLUMNS
WHERE   KEYNO = @KEYNO
)
IF @DEBUG = 1
PRINT @KEYSTRING
SET @KEYNO = ( SELECT MIN(KEYNO)
FROM   #KEYCOLUMNS
WHERE  KEYNO > @KEYNO
)
END
GO
