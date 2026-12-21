----------------------------------
---  TMT AMS from TMWSYSTEMS
--- VERSION 11.50 SQL SCRIPT
--- TMT1150_Script3.sql
--- CHANGED 02/01/2011 MB PCR: 7299
--- CHANGED 01/24/2006 MB
----------------------------------
CREATE PROCEDURE [dbo].[USP_TASKMST_DEL]
(
@TASKMSTID int
)
AS
BEGIN
DELETE FROM [dbo].[TASKMST]
WHERE [TASKMSTID] = @TASKMSTID

END
GO
