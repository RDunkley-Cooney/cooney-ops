----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  CREATED 12/9/2013 SK (PCR: 9225)
----------------------------------
CREATE PROCEDURE [dbo].[USP_UASSEM_DEL]
(
@ERRORID [INTEGER] OUTPUT
,@UASSEMID  [INTEGER]
)
AS
BEGIN
SET @ERRORID = 0

DELETE FROM
[dbo].[UASSEM]
WHERE
[UASSEMID] = @UASSEMID

END
GO
