-----------------------------------------
--- TMT AMS from TMWSYSTEMS
--	CREATED 7/22/2015  <NP> Verify rows are not deleted indistinctly
--	Delete from INTEGRATION_AUDIT
-----------------------------------------
CREATE PROCEDURE [dbo].[USP_INTEGRATION_AUDIT_DEL]
(
@INTEGRATION_ID INT = 0,
@INTEGRATION_AUDIT_ID INT = 0
)
AS
BEGIN

--verify the SP is not deleting rows indistinctly
IF @INTEGRATION_ID > 0
BEGIN

DELETE FROM [dbo].[INTEGRATION_AUDIT]
WHERE	[INTEGRATIONID] =	@INTEGRATION_ID

AND		INTERADTID =
(
CASE @INTEGRATION_AUDIT_ID
WHEN 0 THEN
INTERADTID --this will not influence the where clause
ELSE
@INTEGRATION_AUDIT_ID
END
)

END
END
GO
