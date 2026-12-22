-----------------------------------------
--- TMT AMS from TMWSYSTEMS
--	CREATED 7/22/2015  <NP> Verify rows are not deleted indistinctly
--	Delete from INTEGRATION_AUDIT
-----------------------------------------

CREATE PROCEDURE [dbo].[USP_INTEGRATION_RULE_DEL]
(
@INTEGRATION_RULESID INT = 0,
@INTEGRATIONID INT = 0
)
AS
BEGIN

--verify the SP is not deleting rows indistinctly
IF @INTEGRATION_RULESID > 0
BEGIN

DELETE FROM [dbo].[INTEGRATION_RULE]
WHERE INTEGRATION_RULESID = @INTEGRATION_RULESID

End
IF @INTEGRATIONID > 0
Begin

DELETE FROM [dbo].[INTEGRATION_RULE]
WHERE INTEGRATIONID = @INTEGRATIONID

END
END
GO
