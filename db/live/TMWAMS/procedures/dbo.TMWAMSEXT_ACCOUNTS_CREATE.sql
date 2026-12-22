/*******************************************************************************************************************
Object Description: TMW AMS unit import from XML file



Revision History:
Date         Name             Label/PTS    Description
-----------  ---------------  ----------  ----------------------------------------
03/16/2016   Skip Kelley                  Reformating, adding new hearder
09/22/2015   Mark Enloe       94803       CALL USP_ACCOUNTS_CREATE INSTEAD OF SP_ACCOUNTS_CREATE ME
09/17/2015   Mark Enloe       94803       TMTEXT_ACCOUNTS_CREATE CHANGED TO TMWAMSEXT_ACCOUNTS_CREATE
08/12/2008   Marc Bouchard
06/02/2004   Marc Bouchard

--- Sample Call ---
/*    DECLARE	@return_value int,
@ERRORID int,
@ERRORDESCRIP varchar(60)

EXEC @return_value = [dbo].[TMWAMSEXT_ACCOUNTS_CREATE]
@ERRORID = @ERRORID OUTPUT,
@ERRORDESCRIP = @ERRORDESC OUTPUT,
@ACCOUNTID = N501,
@PARENTACCT = NULL,
@GLTYPE = NULL,
@ACCTTYPE = ''ASSETS'',
@DESCRIP = NULL,
@REFTYPE = NULL,
@REFID = NULL,
@BALTYPE = NULL,
@BALANCE = NULL,
@OLD_ACCOUNTID = NULL,
@OLD_ACCTTYPE = NULL
*/
********************************************************************************************************************/
CREATE PROCEDURE [dbo].[TMWAMSEXT_ACCOUNTS_CREATE]
(
@ERRORID [INTEGER] OUTPUT
, @ERRORDESCRIP [VARCHAR](60) OUTPUT
, @LCID INT = NULL
, @ACCOUNTID [VARCHAR](24)
, @PARENTACCT [VARCHAR](24)
, @GLTYPE [CHAR](1)
, @ACCTTYPE [VARCHAR](12)
, @DESCRIP [VARCHAR](60)
, @REFTYPE [CHAR](2) = NULL
, @REFID [VARCHAR](12) = NULL
, @BALTYPE [CHAR](2)
, @BALANCE [NUMERIC](15, 6)
, @OLD_ACCOUNTID [VARCHAR](24) = NULL
, @OLD_ACCTTYPE [VARCHAR](12) = NULL
)
AS
BEGIN

-- Prepare and validate input parameters
IF @GLTYPE NOT IN ('A', 'E', 'L', 'R')
BEGIN
SELECT  @ERRORID = 879
GOTO THEEXIT
END

IF @BALTYPE NOT IN ('CR', 'DR')
BEGIN
SELECT  @ERRORID = 880
GOTO THEEXIT
END


DECLARE @ACTIVECODE [CHAR](1)

SET @ACTIVECODE = 'Y'

EXEC [dbo].[USP_ACCOUNTS_CREATE] @ACCOUNTID, @PARENTACCT, @GLTYPE, @ACCTTYPE, @DESCRIP, @REFTYPE, @REFID, @BALTYPE, @BALANCE, @ACTIVECODE, @OLD_ACCOUNTID,
@OLD_ACCTTYPE

-- Exit Point
THEEXIT:
IF @ERRORID > 0
BEGIN
SELECT  @ERRORDESCRIP = [dbo].[TMT_STRING_TRANS_BY_LCID](@ERRORID, @LCID)
END
ELSE
BEGIN
SELECT  @ERRORDESCRIP = 'No Error';
END

END /* End Procedure */
GO
