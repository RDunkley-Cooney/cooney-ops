----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.20 SQL SCRIPT
--- TMT1220_Script5.sql
---
--- CREATED 2/16/2012  MB PCR:7975
----------------------------------
CREATE PROCEDURE [dbo].[USP_PARTTIREDTL_DEL]
    (
      @PARTTIREDTLID [INTEGER]
     )
AS     
BEGIN
   DELETE FROM [dbo].[PARTTIREDTL]
   WHERE [PARTTIREDTLID] = @PARTTIREDTLID
	
END
GO
