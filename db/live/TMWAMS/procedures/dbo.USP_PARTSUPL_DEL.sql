----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 9.30 SQL SCRIPT
--- TMT931_Script1.sql
---  CREATED 07/07/2008  MB
---------------------------------
CREATE PROCEDURE [DBO].[USP_PARTSUPL_DEL]
(
@SUPPLYID int
)
AS
BEGIN
DELETE FROM [dbo].[PARTSUPL]
WHERE [SUPPLYID] = @SUPPLYID
END
GO
