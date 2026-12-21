----------------------------------  
--- TRANSMAN / SQL   
--- VERSION 8.10 SQL SCRIPT 
--- TMT810_Script1.sql
--- CHANGED 01/24/2006 MB
----------------------------------
CREATE PROCEDURE [dbo].[SP_TASKASSIGN_DEL]
(
  @TASKASSIGNID int
)
AS
DELETE FROM [dbo].[TASKASSIGN]
WHERE [TASKASSIGNID] = @TASKASSIGNID
GO
