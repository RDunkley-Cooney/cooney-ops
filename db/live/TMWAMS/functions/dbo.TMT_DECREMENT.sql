----------------------------------
--- TRANSMAN/SQL
--- VERSION 9.00.00 SQL SCRIPT
--- TMT900_Script8.sql
--- CREATED 05/11/2007  MB
----------------------------------
CREATE FUNCTION [dbo].[TMT_DECREMENT] (@VALUE [INTEGER])
RETURNS [INTEGER]
BEGIN
SELECT @VALUE = @VALUE - 1
RETURN @VALUE
END
GO
