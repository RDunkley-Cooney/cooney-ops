/*******************************************************************************************************************
-- PROVIDES USP_ORDERLNTME_UPD
-- REQUIRES none
-- MINVERSION 17.5

Revision History:
Date         Name             Jira        Description
-----------  ---------------  ----------  ----------------------------------------
11/22/2017   Melvyn Gilbert   WE-210584   Modified to update all existing open records and made sure to have one record with status - open

---  CHANGED 05/17/2015 RA PTS 90706 - Changed to make sure there was only one OPEN line for a EMPTIMEID
---  CHANGED 03312003-1 BD

********************************************************************************************************************/
CREATE PROCEDURE [dbo].[USP_ORDERLNTME_UPD]
(
@ORDERID    [INTEGER]
, @SECTION    [INTEGER]
, @LINEID     [INTEGER]
, @STARTTIME  [DATETIME]
, @ENDTIME    [DATETIME]    = NULL
, @STATUS     [VARCHAR](12)
, @EMPTIMEID  [INTEGER]
, @MODIFIEDBY [VARCHAR](40) = NULL
)
AS
BEGIN
DECLARE @MODIFIED [DATETIME];

SET @MODIFIED = CAST(GETDATE() AS SMALLDATETIME);
SET @MODIFIEDBY = [dbo].[TMT_TRIM]( ISNULL( @MODIFIEDBY, SUSER_SNAME()));

IF
(
SELECT COUNT( 1 )
FROM   ORDERLNTME
WHERE  EMPTIMEID                  = @EMPTIMEID
AND ( ISNULL( ENDTIME, 0 ) <> 0 )
AND STATUS                 = 'OPEN'
--AND [LINEID] <> @LINEID  --WE-210584
) > 0
BEGIN
UPDATE ORDERLNTME
SET    STATUS = 'CLOSED'
, MODIFIEDBY = 'USP_ORDERLNTME_UPD'
WHERE  EMPTIMEID                  = @EMPTIMEID
AND ( ISNULL( ENDTIME, 0 ) <> 0 )
AND STATUS                 = 'OPEN'
--AND [LINEID] <> @LINEID; --WE-210584
END;

UPDATE [dbo].[ORDERLNTME]
SET    [STARTTIME] = @STARTTIME
, [ENDTIME] = @ENDTIME
, [STATUS] = @STATUS
, [EMPTIMEID] = @EMPTIMEID
, [MODIFIEDBY] = @MODIFIEDBY
, [MODIFIED] = @MODIFIED
WHERE  [ORDERID]     = @ORDERID
AND [SECTION] = @SECTION
AND [LINEID]  = @LINEID;
END;
GO
