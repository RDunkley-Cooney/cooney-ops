/*******************************************************************************************************************
-- PROVIDES USPE_ORDERSEC_ORDERLN_DATE_UPD
-- REQUIRES none
-- MINVERSION 18.1

Revision History:

Date         Name             Jira        Description
-----------  ---------------  ----------  ----------------------------------------------
03/08/2017   Shrenivas C N    WE-214611   Update Section complete Date & Line charge date
with Order's complete or close date
********************************************************************************************************************/
CREATE PROCEDURE [dbo].[USPE_ORDERSEC_ORDERLN_DATE_UPD]
@ORDERID INT
, @CLOSEDT DATETIME
AS
BEGIN
BEGIN TRY
SET NOCOUNT ON

DECLARE @ERROR_MESSAGE  NVARCHAR(4000)
, @ERROR_SEVERITY INT
, @ERROR_STATE    INT

IF ( @ORDERID <= 0 )
RETURN

IF ( ISDATE( @CLOSEDT ) = 0 )
RETURN

UPDATE [dbo].ORDERSEC
SET    COMPLTDATE = @CLOSEDT
WHERE  ORDERID        = @ORDERID
AND COMPLTDATE > @CLOSEDT

UPDATE LN
SET    CHGDATE = @CLOSEDT
FROM   [dbo].ORDERLN LN
WHERE  ORDERID     = @ORDERID
AND CHGDATE > @CLOSEDT
AND NOT EXISTS
(
SELECT 1
FROM   [dbo].[ORDERLNTME] LNT WITH ( NOLOCK )
WHERE  ORDERID     = LN.ORDERID
AND SECTION = LN.SECTION
AND LINEID  = LN.LINEID
AND ENDTIME > @CLOSEDT
)

SET NOCOUNT OFF
END TRY
BEGIN CATCH
SET @ERROR_MESSAGE = ERROR_MESSAGE()
SET @ERROR_SEVERITY = ERROR_SEVERITY()
SET @ERROR_STATE = ERROR_STATE()

RAISERROR( @ERROR_MESSAGE, @ERROR_SEVERITY, @ERROR_STATE )
END CATCH
END
GO
