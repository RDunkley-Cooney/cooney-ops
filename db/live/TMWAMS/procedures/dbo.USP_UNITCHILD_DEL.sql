----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 11.30.02 SQL SCRIPT
---    TMT1130_Script6.sql
---
---  CHANGED 10/25/2010  MB
----------------------------------
CREATE PROCEDURE [dbo].[USP_UNITCHILD_DEL]
(@UNITCHILDID    [INTEGER] )
AS
BEGIN
DELETE FROM [dbo].[UNITCHILD]
WHERE [UNITCHILDID] = @UNITCHILDID
END
GO
