----------------------------------
---       TRANSMAN/SQL
--- VERSION 9.00.00 SQL SCRIPT
---    TMT900_Script8.sql
---  CHANGED 06/07/2006  MB
---  created  05/16/2005  JA
----------------------------------
create FUNCTION TMT_TWODIGIT_YEAR (
@YEAR [INTEGER])
RETURNS INT
AS
BEGIN
DECLARE @VAL [INTEGER]
IF @YEAR > 0
SET @VAL = @YEAR -((@YEAR/100) * 100)
ELSE
SET @VAL = @YEAR
RETURN @VAL
END
GO
