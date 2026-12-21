/*******************************************************************************************************************
Object Description: XXXXXXXXXXXXXXXX

Revision History:
Date         Name                Label/PTS   Description
-----------  ---------------     ----------  ----------------------------------------
10/03/2017   Soujanya Cherukuri  WE-210604   Script to Update EXPORT_REF #
********************************************************************************************************************/
CREATE PROCEDURE [dbo].[USPE_IES_SET_DOC_BATCHID]
(
@DOCID      [INT]
, @EXPORT_REF [VARCHAR](15)
, @MODIFIEDBY [VARCHAR](15))
AS
BEGIN
UPDATE [dbo].[ACCTTRANORDER_EXPORT] WITH ( ROWLOCK )
SET    [EXPORT_REF] = @EXPORT_REF
, [MODIFIEDBY] = @MODIFIEDBY
, [MODIFIED] = GETDATE()
WHERE  [DOCID] = @DOCID
END
GO
