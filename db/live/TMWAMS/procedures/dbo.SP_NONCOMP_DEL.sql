----------------------------------
---       TRANSMAN/SQL
--- VERSION 9.00.00 SQL SCRIPT
---   TMT900_Script10.sql
---  CHANGED 02/15/2007  MB
--- changed 04/25/2005  MB
----------------------------------
CREATE PROCEDURE [dbo].[SP_NONCOMP_DEL]
(
@TABLENAMEID [INTEGER],
@TABLENAME   [VARCHAR](24)
)
AS
DELETE FROM [dbo].[NONCOMP]
WHERE [TABLENAMEID] = @TABLENAMEID and
[TABLENAME] = @TABLENAME
GO
