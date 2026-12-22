/*******************************************************************************************************************
-- PROVIDES USP_EMPMISCTME_INS
-- REQUIRES none
-- MINVERSION 17.5

Revision History:
Date         Name             Jira        Description
-----------  ---------------  ----------  ----------------------------------------
11/22/2017   Melvyn Gilbert   WE-210584   Modified to insert only when there is no records with endate - null
---  CREATED 4/30/2012 MB (PCR: 8194) --------

********************************************************************************************************************/
CREATE PROCEDURE [dbo].[USP_EMPMISCTME_INS]
(
@ERRORID      [INTEGER]       OUTPUT
, @EMPMISCTMEID [INTEGER]       OUTPUT
, @EMPTIMEID    [INTEGER]
, @STARTDATE    [SMALLDATETIME] = NULL
, @ENDDATE      [SMALLDATETIME] = NULL
, @MISCTYPE     [VARCHAR](12)
, @MODIFIEDBY   [VARCHAR](40)   = NULL
)
AS
BEGIN
DECLARE @MODIFIED [SMALLDATETIME]
DECLARE @EMPID [CHAR](12)
DECLARE @BLANK [CHAR](1)

IF NOT EXISTS
(
SELECT [EMPMISCTMEID]
FROM   [dbo].[EMPMISCTME] ( NOLOCK )
WHERE  [EMPTIMEID] = @EMPTIMEID
AND ENDDATE IS NULL
)
BEGIN
SET @BLANK = CHAR( 32 )
SET @ERRORID = 0
SET @MODIFIED = GETDATE()
SET @MODIFIEDBY = ISNULL( @MODIFIEDBY, SYSTEM_USER )

INSERT INTO [dbo].[EMPMISCTME] ( [EMPTIMEID]
, [STARTDATE]
, [ENDDATE]
, [MODIFIED]
, [MODIFIEDBY]
, [MISCTYPE] )
VALUES ( @EMPTIMEID, @STARTDATE, @ENDDATE, @MODIFIED, @MODIFIEDBY, @MISCTYPE )

SELECT @EMPMISCTMEID = SCOPE_IDENTITY()
END
ELSE
BEGIN
SET @ERRORID = 999999999
END
END
GO
