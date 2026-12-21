----------------------------------
---       TRANSMAN/SQL
--- VERSION 9.00.00 SQL SCRIPT
---    TMT900_Script9.sql
--- CHANGED 06/06/2006 MB
--  CHANGED 02/14/2001-2 MB
----------------------------------
create PROCEDURE [dbo].[SP_ISPHYSICAL]
@UMETERID [INTEGER],
@ISPHYSICAL [CHAR](1) OUTPUT
AS
BEGIN
SET @ISPHYSICAL = [dbo].[TMT_ISPHYSICAL] (@UMETERID)
END
GO
