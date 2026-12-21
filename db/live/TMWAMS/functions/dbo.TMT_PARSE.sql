----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.30 SQL SCRIPT
--- TMT1230_Script02.sql
---
--- CHANGED 2/2/2012 MB (PCR: 8005)
---  CREATED 11/30/2006 MB
----------------------------------
/*---------------------------------------------------------------------------
Description: Parses a string up to, but not including, the delimiter
Arguments: Text      - string to parse
Delimiter - string delimiter
Returns: String
Assumptions: None
---------------------------------------------------------------------------}*/
CREATE FUNCTION [dbo].[TMT_PARSE]
(
@TEXT [VARCHAR](MAX) ,
@DELIMITER [CHAR](1)
)
RETURNS [VARCHAR](MAX)
AS
BEGIN
DECLARE @POS [INTEGER] ;
DECLARE @PARSE [VARCHAR](MAX)

--NOTE THAT TEXT MUST REMAIN A VAR BECAUSE THE REST OF THE STRING
--IS RETURNED THROUGH IT
SET @POS = CHARINDEX(@DELIMITER, @TEXT) ;

IF @POS > 0
BEGIN
SET @PARSE = SUBSTRING(@TEXT, 1, @POS - 1) ;
END
RETURN @PARSE

END
GO
