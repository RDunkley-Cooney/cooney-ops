/*******************************************************************************************************************
-- PROVIDES USP_TASKMST_INS
-- REQUIRES none
-- MINVERSION 18.1

Revision History:
Date         Name             Jira        Description
-----------  ---------------  ----------  ----------------------------------------
10/12/2017   Aravindan       WE-209930    Job Code Definitions: Tasks Tab: Task Details field is not getting populated when adding a new task

----------------------------------
---  TMT AMS from TMWSYSTEMS
--- changed 10/12/2017  added DIAGID to the insert statement WE-209930
--  changed 07/30/2015 mb dt: 1510 change USP_TASKMST_INS to insert @MODIFIEDBY
--- and use SCOPE_IDENTITY() and not @@IDENTITY in procedure
--- CHANGED 02/01/2011 MB PCR: 7299
--- CHANGED 01/24/2006 MB
----------------------------------

********************************************************************************************************************/

CREATE PROCEDURE [dbo].[USP_TASKMST_INS]
(
@ERRORID    [INTEGER]       OUTPUT
, @TASKMSTID  [INTEGER]       OUTPUT
, @DESCRIP    [VARCHAR](255)  = NULL
, @REQCOMMENT [CHAR](1)       = NULL
, @REQUIRED   [CHAR](1)       = NULL
, @ACTIVECODE [CHAR](1)       = NULL
, @DIAGID     [INTEGER]       = NULL
, @MODIFIED   [SMALLDATETIME] = NULL
, @MODIFIEDBY [VARCHAR](40)   = NULL
)
AS
BEGIN
DECLARE @NO [CHAR](1)
DECLARE @YES [CHAR](1)
DECLARE @BLANK [CHAR](1)

SET @ERRORID = 0
SET @BLANK = CHAR( 32 )
SET @YES = CHAR( 89 )
SET @NO = CHAR( 78 )
SET @DESCRIP = [dbo].[TMT_RIPOUTQUOTES]( @DESCRIP )
SET @REQCOMMENT = UPPER( ISNULL( @REQCOMMENT, @YES ))
SET @ACTIVECODE = UPPER( ISNULL( @ACTIVECODE, @YES ))
SET @REQUIRED = UPPER( ISNULL( @REQUIRED, @YES ))
SET @MODIFIEDBY = UPPER( ISNULL( @MODIFIEDBY, SUSER_SNAME()))
SET @MODIFIED = ISNULL( @MODIFIED, CAST(GETDATE() AS [SMALLDATETIME]))

IF ISNULL( @ACTIVECODE, @YES ) NOT IN ( @NO, @YES )
BEGIN
SELECT @ERRORID = 575 --'ActiveCode must be Y/N'

GOTO THEEXIT
END

IF ISNULL( @REQCOMMENT, @YES ) NOT IN ( @NO, @YES )
BEGIN
SELECT @ERRORID = 610 --'ReqComment must be Y/N'

GOTO THEEXIT
END

IF ISNULL( @REQCOMMENT, @YES ) NOT IN ( @NO, @YES )
BEGIN
SELECT @ERRORID = 611 --'Required must be Y/N'

GOTO THEEXIT
END

INSERT INTO [dbo].[TASKMST] ( [DESCRIP]
, [REQCOMMENT]
, [REQUIRED]
, [ACTIVECODE]
, [MODIFIED]
, [MODIFIEDBY]
, [DIAGID] )
VALUES ( @DESCRIP, @REQCOMMENT, @REQUIRED, @ACTIVECODE, @MODIFIED, @MODIFIEDBY, @DIAGID )

SELECT @TASKMSTID = SCOPE_IDENTITY()

THEEXIT:
END
GO
