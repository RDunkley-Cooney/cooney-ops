----------------------------------
--- Transman/SQL
--- Created 07/17/2007  JA
--- Changed 2/18/2013 BP PCR 8710
--- PTS#: 98901. Instead of changing into US format and then into datetime to get date part from datetime. 
--- Function has been changed to get date part from datetime directly from original date format
----------------------------------
CREATE FUNCTION [dbo].[TMT_DATE_REMOVE_TIME](@VALUE DATETIME)
RETURNS DATETIME
BEGIN
IF ISNULL(@VALUE,-1) <> -1
--SET @VALUE = CAST(CONVERT(CHAR,@VALUE,101) AS DATETIME)
SET @VALUE =  DATEADD(dd, 0, DATEDIFF(dd, 0, @VALUE))
ELSE
SET @VALUE = NULL
RETURN @VALUE
END
GO
