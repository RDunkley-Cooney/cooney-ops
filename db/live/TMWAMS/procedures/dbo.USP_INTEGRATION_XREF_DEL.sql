----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  CREATED 2/11/2013 CR (PCR: 8653)
----------------------------------
CREATE PROCEDURE [dbo].[USP_INTEGRATION_XREF_DEL] ( @XREFID [INTEGER] )
AS
BEGIN
DELETE FROM dbo.INTEGRATION_XREF
WHERE  XREFID = @XREFID
END
GO
