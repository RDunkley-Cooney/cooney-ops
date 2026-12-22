/*******************************************************************************************************************
-----------------------------------
-- PROVIDES USPE_UNITSTAXEXEMPT_DEL
-- REQUIRES none
-- MINVERSION 18.2
------------------------------------

Revision History:

Date         Name             Jira        Description
-----------  ---------------  ----------  ----------------------------------------
05/09/2018   Shrenivas C N    WE-212281   Created new stored procedure to delete data from UNITSTAXEXEMPT table

********************************************************************************************************************/
CREATE PROCEDURE [dbo].[USPE_UNITSTAXEXEMPT_DEL]
(
@UNITSTAXEXEMPTID [INTEGER]
)
AS
BEGIN

DELETE FROM [dbo].[UNITSTAXEXEMPT] WHERE UNITSTAXEXEMPTID = @UNITSTAXEXEMPTID

END
GO
