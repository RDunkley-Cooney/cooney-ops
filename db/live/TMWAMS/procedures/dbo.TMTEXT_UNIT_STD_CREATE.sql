----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  CREATED 4/27/2012 MB (PCR: Invalid object)
----------------------------------
CREATE PROCEDURE [dbo].[TMTEXT_UNIT_STD_CREATE]
(
@UNITID VARCHAR(12),
@ERROR INTEGER OUTPUT
)
AS
BEGIN
EXEC [USP_UNITS_STD_CREATE]
@ERROR OUTPUT
,@UNITID

END
GO
