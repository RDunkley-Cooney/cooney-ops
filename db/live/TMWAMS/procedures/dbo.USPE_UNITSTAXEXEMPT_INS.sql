/*******************************************************************************************************************
-- PROVIDES USPE_UNITSTAXEXEMPT_INS
-- REQUIRES none
-- MINVERSION 18.2


TaxRates table.Revision History:

Date         Name             Jira        Description
-----------  ---------------  ----------  ----------------------------------------
05/09/2018   Shrenivas C N    WE-212281   Created new stored procedure to insert data into UNITSTAXEXEMPT table

********************************************************************************************************************/
CREATE PROCEDURE [dbo].[USPE_UNITSTAXEXEMPT_INS]
(
@ERRORID          [INTEGER]    OUTPUT
, @UNITSTAXEXEMPTID [INTEGER]    OUTPUT
, @UNITID           [INTEGER]
, @TAXRATEID        [INTEGER]
, @TAXEXEMPT        [CHAR](1)    = 'N'
, @CREATEDON        [DATETIME]
, @CREATEDBY        [VARCHAR](40)
)
AS
BEGIN

IF NOT EXISTS( SELECT 1
FROM   [dbo].[UNITS] ( NOLOCK )
WHERE  [UNITID] = @UNITID )
BEGIN
SELECT @ERRORID = 517 --'Invalid UNIT'

GOTO THEEXIT
END

IF NOT EXISTS( SELECT 1
FROM   [dbo].[TAXRATES] ( NOLOCK )
WHERE  [TAXRATEID] = @TAXRATEID )
BEGIN
SELECT @ERRORID = 521 --'Critical Error'

GOTO THEEXIT
END

INSERT INTO [dbo].[UNITSTAXEXEMPT]
(
UNITID
, TAXRATEID
, TAXEXEMPT
, CREATEDON
, CREATEDBY
)
VALUES
(
@UNITID,
@TAXRATEID,
@TAXEXEMPT,
@CREATEDON,
@CREATEDBY
)

SET @UNITSTAXEXEMPTID = SCOPE_IDENTITY()

THEEXIT:
END
GO
