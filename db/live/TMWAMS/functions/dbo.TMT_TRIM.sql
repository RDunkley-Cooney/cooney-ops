----------------------------------
---       TRANSMAN/SQL
--- VERSION 9.00.00 SQL SCRIPT
---    TMT900_Script8.sql
--- CREATED 11/27/2006 MB
----------------------------------
create FUNCTION TMT_TRIM (
@ASTRING [VARCHAR](7000)
)
RETURNS [VARCHAR](7000)
AS
BEGIN
RETURN LTRIM(RTRIM(@ASTRING))
END
GO
