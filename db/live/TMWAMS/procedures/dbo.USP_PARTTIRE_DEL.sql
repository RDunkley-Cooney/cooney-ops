----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.20 SQL SCRIPT
--- TMT1230_Script03.sql
---
--- CREATED 2/16/2012  MB PCR:7975
----------------------------------
CREATE PROCEDURE [dbo].[USP_PARTTIRE_DEL]
    (
      @PARTTIREID [INTEGER]
     )
AS     
BEGIN
   DELETE FROM [dbo].[PARTTIREDTL]
   WHERE [PARTTIREID] = @PARTTIREID

	 DELETE FROM [dbo].[PARTTIRE] 
	 WHERE [PARTTIREID] = @PARTTIREID
	
END
GO
