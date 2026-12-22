----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  CREATED 10/24/2013 MB (PCR: 9231)
----------------------------------
CREATE PROCEDURE dbo.USP_VENDACCT_DEL
(
@VENDACCTID [INTEGER]
)
AS
BEGIN
DELETE FROM [dbo].[VENDACCT]
WHERE  [VENDACCTID] = @VENDACCTID
END
GO
