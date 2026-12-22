/*******************************************************************************************************************
Object Description: Insert records into ITEMCOST table

Revision History:
Date         Name             Label/PTS    Description
-----------  ---------------  ----------  ----------------------------------------
04/05/2016   Skip Kelley      101065      Created
05/03/2016   Skip Kelley      101065      Added @ERRORID parameter

********************************************************************************************************************/
CREATE  PROCEDURE [dbo].[USP_ITEMCOST_INS]
(
@ERRORID [INTEGER] OUTPUT
, @ITEMCOSTID [INTEGER] OUTPUT
, @TRANSTAMP DATETIME
, @QTY NUMERIC(15, 6) = NULL
, @QTYUOM CHAR(12)
, @ACTUALCOST NUMERIC(15, 6) = NULL
, @COSTUOM CHAR(12)
, @ORDERID INT = NULL
, @SECTION INT = NULL
, @LINEID INT = NULL
, @MODIFIED SMALLDATETIME = NULL
, @MODIFIEDBY VARCHAR(40) = NULL
, @VENDORTAX NUMERIC(15, 6) = NULL
, @ITEMID INT = NULL
, @CURRENCYUOM_ID INT = NULL
)
AS
BEGIN
SET NOCOUNT ON

SET @QTY = ISNULL(@QTY, 0)
SET @VENDORTAX = ISNULL(@VENDORTAX, 0)
SET @ORDERID = ISNULL(@ORDERID, 0)
SET @SECTION = ISNULL(@SECTION, 0)
SET @LINEID = ISNULL(@LINEID, 0)

SET @ITEMCOSTID = -1
EXEC [dbo].[SP_NEXT_GEN_ITEMCOST_ITEMCOSTID] 1, @ITEMCOSTID OUTPUT

/* INSERT ITEMCOST RECORD */
INSERT  INTO [dbo].[ITEMCOST]
([ITEMCOSTID]
, [TRANSTAMP]
, [QTY]
, [QTYUOM]
, [ACTUALCOST]
, [COSTUOM]
, [ORDERID]
, [SECTION]
, [LINEID]
, [MODIFIED]
, [MODIFIEDBY]
, [VENDORTAX]
, [ITEMID]
, [CURRENCYUOM_ID])
VALUES  (@ITEMCOSTID
, @TRANSTAMP
, @QTY
, @QTYUOM
, @ACTUALCOST
, @COSTUOM
, @ORDERID
, @SECTION
, @LINEID
, @MODIFIED
, @MODIFIEDBY
, @VENDORTAX
, @ITEMID
, @CURRENCYUOM_ID)
END
GO
