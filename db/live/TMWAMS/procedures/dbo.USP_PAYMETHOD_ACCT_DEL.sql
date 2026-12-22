----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  CREATED 10/14/2013 JS (PCR: 9267) - new stored procedure USP_PAYMETHOD_ACCT_DEL
----------------------------------
CREATE PROCEDURE [dbo].[USP_PAYMETHOD_ACCT_DEL] ( @XREFID [INTEGER] )
AS
BEGIN
DELETE FROM [dbo].[INTEGRATION_XREF]
WHERE  [XREFID] = @XREFID
END
GO
