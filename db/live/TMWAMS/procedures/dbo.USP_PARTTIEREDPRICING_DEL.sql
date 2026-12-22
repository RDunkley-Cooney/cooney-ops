/*******************************************************************************************************************
Object Description: Deletes the tiered pricing code for the respective part from the Tiered Pricing table.

Revision History:
Date         Name             Label/PTS   Description
-----------  ---------------  ----------  ----------------------------------------
07/05/2016   TEJA GOGINENI    PTS:103635   Script to delete tiered Pricing code for a part

********************************************************************************************************************/
CREATE PROCEDURE [dbo].[USP_PARTTIEREDPRICING_DEL] (@TIERID INT)
AS
BEGIN

DELETE  FROM [dbo].[TIEREDPRICING]
WHERE   TIERID = @TIERID

END
GO
