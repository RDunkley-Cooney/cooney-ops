----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 11.30.02 SQL SCRIPT
---    TMT1130_Script6.sql
---  CHANGED 10/25/2010  MB
---  CHANGED 02/05/2003  MB
----------------------------------
CREATE  PROCEDURE [dbo].[SP_CALLORDERS_DEL]
(
@CALLORDERID [INTEGER]
)
AS
BEGIN
EXEC [dbo].[USP_CALLORDERS_DEL] @CALLORDERID
END




PRINT ''
PRINT '==================================================================='
PRINT 'CREATING STORED PROCEDURE SP_CALLMST_UPD'
PRINT '==================================================================='
PRINT ''
GO
