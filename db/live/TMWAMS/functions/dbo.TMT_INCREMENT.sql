----------------------------------
--- TRANSMAN/SQL
--- VERSION 9.00.00 SQL SCRIPT
--- TMT900_Script5.sql
--- CREATED 03/14/2007  MB
----------------------------------
create FUNCTION TMT_INCREMENT (@VALUE [INTEGER])
RETURNS [INTEGER]
BEGIN
SELECT @VALUE = @VALUE +1
RETURN @VALUE
END
GO
