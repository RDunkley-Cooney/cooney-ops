----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  CREATED 7/24/2012 MB (PCR: 8318)
----------------------------------
CREATE PROCEDURE [dbo].[USP_TOOLSMST_DEL]
@TOOLID [INTEGER]
AS
BEGIN
DELETE FROM [dbo].[TOOLSMST]
WHERE [TOOLID] = @TOOLID
END
GO
