----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 17.20 SQL SCRIPT
---
--- CREATED 04/24/2017 JDP
----------------------------------
CREATE PROCEDURE [dbo].[TMWAMSEXT_DELIMITED_STRING_TO_TABLE]
(
@TEXT      [VARCHAR](MAX)
, @DELIMITER VARCHAR(255))
AS
BEGIN
DECLARE @HOLDSTRING [VARCHAR](MAX)

DECLARE @STRINGTABLE TABLE
(
[TEMPID] INT           IDENTITY(1, 1)
, [VALUE]  VARCHAR(5000) NULL )

SET @TEXT = REPLACE( @TEXT, @DELIMITER, CHAR( 127 )) + CHAR( 127 )
-- LOOP WHILE THERE ARE ROWS WITH THE FLAG
WHILE PATINDEX( '%' + CHAR( 127 ) + '%', @TEXT ) <> 0
BEGIN
SELECT @HOLDSTRING = dbo.TMT_TRIM( dbo.TMT_PARSE( @TEXT, CHAR( 127 )))

-- changing the max length of substring to 2 GB minus 3 bytes according to sql 2008 varchar(max) limit
-- https://docs.microsoft.com/en-us/sql/t-sql/data-types/char-and-varchar-transact-sql
SET @TEXT = SUBSTRING( @TEXT, LEN( @HOLDSTRING ) + 2, 2147483644 )
INSERT INTO @STRINGTABLE ( [VALUE] )
VALUES ( @HOLDSTRING )
END

DELETE @STRINGTABLE
WHERE LTRIM( RTRIM( VALUE )) = ''

SELECT *
FROM   @STRINGTABLE
END
GO
