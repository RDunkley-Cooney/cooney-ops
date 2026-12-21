----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  CREATED 11/7/2013 JS (PCR:9322)
----------------------------------
CREATE PROCEDURE [dbo].[USP_PARTXREF_DEL]
(
@PARTXREFID [INTEGER]
)
AS
BEGIN
DELETE FROM [dbo].[PARTXREF]
WHERE  [PARTXREFID] = @PARTXREFID
END
GO
