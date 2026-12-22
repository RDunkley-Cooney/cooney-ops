----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  CREATED 07/19/2013 CR (PCR: 9094)
----------------------------------
CREATE PROCEDURE [dbo].[USP_SHOPTOOL_DEL]
(
@SHOPTOOLID [INTEGER]
)
AS
BEGIN
DELETE FROM [dbo].[SHOPTOOL]
WHERE  [SHOPTOOLID] = @SHOPTOOLID
END
GO
