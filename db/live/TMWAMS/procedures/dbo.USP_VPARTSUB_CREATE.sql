/*******************************************************************************************************************
-- PROVIDES USP_VPARTSUB_CREATE
-- REQUIRES none
-- MINVERSION 18.1


Revision History:
Date         Name             Jira        Description
-----------  ---------------  ----------  ----------------------------------------
12/21/2017   Sujil Anand R   WE-212554    added the modifiedby column update from the parameter.


----------------------------------
--- TMT AMS from TMWSYSTEMS
---
--- CHANGED 1/27/2014  MB PCR:9892 Found Database in insert so unless DB was named TFW you would get an error.
---  CHANGED 10/29/2013  MB PCR:9892 -- Change ERRORID 843
---  CREATED 10/29/2013 AP (PCR: 9292)
----------------------------------

********************************************************************************************************************/
CREATE PROCEDURE [dbo].[USP_VPARTSUB_CREATE]
(
@ERRORID    [INTEGER]     OUTPUT
, @VPARTSUBID [INTEGER]     OUTPUT
, @SUBPARTID  [INTEGER]
, @PARTID     [INTEGER]
, @MODIFIEDBY [VARCHAR](40) = NULL
)
AS
BEGIN
DECLARE @BLANK [CHAR](1)
DECLARE @MODIFIED [SMALLDATETIME]

SET @MODIFIED = GETDATE()
SET @ERRORID = 0
SET @MODIFIEDBY = ISNULL( @MODIFIEDBY, SYSTEM_USER )

--ensure incoming partid is a valid key in [DBO].[Parts]
IF
(
SELECT COUNT( 1 ) FROM [dbo].[PARTS] WITH ( NOLOCK ) WHERE [PARTID] = @PARTID
) <= 0
BEGIN
SET @ERRORID = 627 --Invalid Part Id
END

--ensure incoming subpartid is a valid key in [DBO].[Parts]
IF
(
SELECT COUNT( 1 )
FROM   [dbo].[PARTS] WITH ( NOLOCK )
WHERE  [PARTID] = @SUBPARTID
) <= 0
BEGIN
SET @ERRORID = 627 --Invalid Part Id
END

--make sure this part/subpart combination does not already exist in the table
IF
(
SELECT COUNT( 1 )
FROM   [dbo].[VPARTSUB] WITH ( NOLOCK )
WHERE  [PARTID]        = @PARTID
AND [SUBPARTID] = @SUBPARTID
) > 0
BEGIN
SET @ERRORID = 843 -- The Given Substitution already exists for the part
END

IF @ERRORID = 0
BEGIN
IF @VPARTSUBID = -1 --insert
BEGIN
INSERT INTO [dbo].[VPARTSUB] ( [MODIFIED]
, [MODIFIEDBY]
, [PARTID]
, [SUBPARTID] )
VALUES ( @MODIFIED, @MODIFIEDBY, @PARTID, @SUBPARTID )

SELECT @VPARTSUBID = SCOPE_IDENTITY()
END
ELSE --update
BEGIN
UPDATE VPARTSUB
SET    PARTID = @PARTID
, SUBPARTID = @SUBPARTID
, MODIFIEDBY = @MODIFIEDBY
WHERE  VPARTSUBID = @VPARTSUBID
END
END
END
GO
