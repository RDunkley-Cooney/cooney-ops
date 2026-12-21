CREATE PROCEDURE [dbo].[USP_GLOBAL_OPTION_ENUMS_GET] (@FIELDDESCRIPID INT)
----------------------------------
-- PROVIDES USP_GLOBAL_OPTION_ENUMS_GET
-- REQUIRES none
-- MINVERSION 18.1

---  MODIFIED 02/9/2018 WE-213196 JWH Changes - Lookuptable could not be a SQL View. Now it can be a SQL View, Changed "s.TYPE = 'U'" to "s.TYPE in ('U','V')"
---  MODIFIED 06/13/2017 WE-208074 Changes - Application Options: Field Type issue was not working
---  CHANGED  03/13/2017 SA WE-102727 - Added case condition for the final temp table select
---  CHANGED SKK PTS 98250 - Added code to enusre only active records are returned if the table has an ACTIVECODE field
---  CREATED 06/11/2013  BP PCR 8114
---------------------------------
AS
BEGIN
DECLARE @RETURN_LIST TABLE
(
resultid       [INTEGER] IDENTITY,
fielddescripid [INTEGER],
displaytext    [VARCHAR](254) NULL,
enumvalue      [VARCHAR](254) NULL,
displaytable   [VARCHAR](254) NULL
)
DECLARE @LOOKUPVALUE [VARCHAR](40) -- value column
DECLARE @LOOKUPDISPLAY [VARCHAR](40) -- display text column
DECLARE @LOOKUPTABLE [VARCHAR](40) -- lookup table
DECLARE @LOOKUPCOLUMN [VARCHAR](40) -- lookup column
DECLARE @LOOKUPID [VARCHAR](40) -- lookup column value
DECLARE @LOOKUPORDERBY [VARCHAR](40) -- lookup order by column
DECLARE @ACTIVECODE VARCHAR(40) -- Use active code filter
DECLARE @SQL VARCHAR(1000)

SET nocount OFF

IF ( Isnull(@FIELDDESCRIPID, -1) <> -1 )
BEGIN
PRINT 1

SELECT @LOOKUPDISPLAY = Isnull([lookupdisplay], [lookupvalue]),
@LOOKUPVALUE = [lookupvalue],
@LOOKUPTABLE = [lookuptable],
@LOOKUPCOLUMN = [lookupcolumn],
@LOOKUPID = Replace([lookupid], ',', ''','''),
@LOOKUPORDERBY = Isnull([lookuporderby], [lookupvalue]),
@ACTIVECODE = CONVERT(VARCHAR, sc.user_type_id)
FROM   dbo.view_global_options_enums v
INNER JOIN sysobjects s
ON s.NAME = v.lookuptable
AND s.type in ('U','V')
LEFT OUTER JOIN sys.columns sc
ON sc.NAME LIKE 'Active%'
AND sc.object_id = s.id
WHERE  [fielddescripid] = @FIELDDESCRIPID;

SET @SQL = ' SELECT '
+ CONVERT( VARCHAR, @FIELDDESCRIPID )
+ ' AS FIELDDESCRIPID, ' + @LOOKUPDISPLAY
+ ' AS DISPLAYTEXT, ' + @LOOKUPVALUE
+ ' AS ENUMVALUE, ''' + @LOOKUPTABLE
+ '''  as LOOKUPTABLE ' + ' FROM '
+ @LOOKUPTABLE + ' WHERE ' + @LOOKUPCOLUMN
+ ' IN(''' + @LOOKUPID + ''')'
SET @SQL = @SQL + CASE WHEN @ACTIVECODE = '175' THEN
' AND ACTIVECODE = ''Y'' ' WHEN
@ACTIVECODE = '104' THEN ' AND ACTIVECODE = 1 ' ELSE ''
END
;
SET @SQL = @SQL + ' ORDER BY ' + @LOOKUPORDERBY;

PRINT @SQL

INSERT INTO @RETURN_LIST
EXEC(@SQL)
END
ELSE
BEGIN
SET nocount ON;

DECLARE fielddescripid_cursor CURSOR FOR
SELECT D.[fielddescripid]
FROM   [dbo].[globals_field_descrip] D
LEFT OUTER JOIN [dbo].[globals_field_type] T
ON D.fieldtypeid = T.fieldtypeid
WHERE  T.[fieldtypename] = 'ENUM'

OPEN fielddescripid_cursor

FETCH next FROM fielddescripid_cursor INTO @FIELDDESCRIPID

WHILE @@FETCH_STATUS = 0
BEGIN
SELECT @LOOKUPDISPLAY = Isnull([lookupdisplay], [lookupvalue])
,
@LOOKUPVALUE = [lookupvalue],
@LOOKUPTABLE = [lookuptable],
@LOOKUPCOLUMN = [lookupcolumn],
@LOOKUPID = [lookupid],
@LOOKUPORDERBY = Isnull([lookuporderby], [lookupvalue])
,
@ACTIVECODE = CONVERT(VARCHAR
, sc.user_type_id)
FROM   dbo.view_global_options_enums v
INNER JOIN sysobjects s
ON s.NAME = v.lookuptable
AND s.type in ('U','V')
LEFT OUTER JOIN sys.columns sc
ON sc.NAME LIKE 'Active%'
AND sc.object_id = s.id
WHERE  [fielddescripid] = @FIELDDESCRIPID;

SET @SQL = ' SELECT '
+ CONVERT( VARCHAR, @FIELDDESCRIPID )
+ ' AS FIELDDESCRIPID, ' + @LOOKUPDISPLAY
+ ' AS DISPLAYTEXT, ' + @LOOKUPVALUE
+ ' AS ENUMVALUE, ''' + @LOOKUPTABLE
+ '''  as LOOKUPTABLE ' + ' FROM '
+ @LOOKUPTABLE + ' WHERE ' + @LOOKUPCOLUMN + '='''
+ @LOOKUPID + '''' + ' ORDER BY ' + @LOOKUPORDERBY
SET @SQL = ' SELECT '
+ CONVERT( VARCHAR, @FIELDDESCRIPID )
+ ' AS FIELDDESCRIPID, ' + @LOOKUPDISPLAY
+ ' AS DISPLAYTEXT, ' + @LOOKUPVALUE
+ ' AS ENUMVALUE, ''' + @LOOKUPTABLE
+ '''  as LOOKUPTABLE ' + ' FROM '
+ @LOOKUPTABLE + ' WHERE ' + @LOOKUPCOLUMN + '='''
+ @LOOKUPID + '''';
SET @SQL = @SQL + CASE WHEN @ACTIVECODE = '175' THEN
' AND ACTIVECODE = ''Y'' ' WHEN
@ACTIVECODE = '104' THEN ' AND ACTIVECODE = 1 '
ELSE
''
END
;
SET @SQL = @SQL + ' ORDER BY ' + @LOOKUPORDERBY;

INSERT INTO @RETURN_LIST
EXEC(@SQL)

FETCH next FROM fielddescripid_cursor INTO @FIELDDESCRIPID
END

CLOSE fielddescripid_cursor

DEALLOCATE fielddescripid_cursor
END

SELECT fielddescripid,
displaytext,
enumvalue,
displaytable
FROM   @RETURN_LIST

RETURN
END
GO
