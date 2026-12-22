----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 11.30.02 SQL SCRIPT
---    TMT1130_Script6.sql
---  CHANGED 10/25/2010  MB
---  CHANGED 02/05/2003  MB
----------------------------------
CREATE PROCEDURE [SP_CALLMST_DEL]
(
@CALLID [INTEGER]
)
AS
BEGIN
EXEC [dbo].[USP_CALLMST_DEL] @CALLID
END
GO
