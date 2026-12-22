----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  CREATED 7/19/2013 CR (PCR: 9094)
----------------------------------
CREATE PROCEDURE [dbo].[USP_EMPTOOLS_DEL]
(@EMPTOOLID [INTEGER])
AS
BEGIN
DELETE [dbo].[EMPTOOLS]
WHERE EMPTOOLID = @EMPTOOLID

END
GO
