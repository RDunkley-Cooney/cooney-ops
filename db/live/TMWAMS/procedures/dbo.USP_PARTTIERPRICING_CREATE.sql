/*******************************************************************************************************************
-- PROVIDES USP_PARTTIERPRICING_CREATE
-- REQUIRES none
-- MINVERSION 18.1

Object Description:Creates Tiered prciing code for a respective part id in Tiered Pricing table.


Revision History:
Date         Name             Label/PTS    Description
-----------  ---------------  ----------  ----------------------------------------
02/26/2018   Skip Kelley      WE-214339   Removed hardcoded US$ to get value from Globals, SHOPCURRENCY
07/05/2016   Teja Gogineni    PTS:103635  Script to create a tiered pricing code in tieredpricing table or update the same
07/07/2016   Teja Gogineni    PTS:103635  Added default value for QTYUOM
********************************************************************************************************************/
CREATE PROCEDURE [dbo].[USP_PARTTIERPRICING_CREATE]
@TIERID            INT             OUTPUT
, @PARTID            INT
, @TIEREDPRICINGCODE VARCHAR(20)
, @MINQTY            INT
, @QTYUOM            VARCHAR(12)
, @ISPERCENTAGE      BIT
, @PERCENTAGE        DECIMAL(18, 3)
, @PRICE             NUMERIC(15, 6)
, @PRICEUOM          VARCHAR(12)
, @MODIFIED          [SMALLDATETIME] = NULL
, @MODIFIEDBY        [VARCHAR](40)   = NULL
AS
BEGIN
DECLARE @DEFAULT_CURRENCY VARCHAR(12)

SET @DEFAULT_CURRENCY = ( SELECT TOP 1 CURRENCUOM FROM dbo.COMPANY WHERE COMPANYID = 'TMT' )

SET @MODIFIEDBY = UPPER( ISNULL( @MODIFIEDBY, SUSER_SNAME()))
SET @MODIFIED = ISNULL( @MODIFIED, CAST(GETDATE() AS [SMALLDATETIME]))
SET @TIERID = NULLIF(NULLIF(@TIERID, -1), 0)

IF ISNULL( @TIERID, -1 ) = -1
BEGIN
SELECT @TIERID = [TIERID]
FROM   [dbo].[TIEREDPRICING] WITH ( NOLOCK )
WHERE  [PARTID]     = @PARTID
AND [TIERID] = @TIERID
END

IF ISNULL( @PRICEUOM, '' ) = ''
BEGIN
SET @PRICEUOM = @DEFAULT_CURRENCY
END

IF ISNULL( @QTYUOM, '' ) = ''
BEGIN
SET @QTYUOM = 'EACH'
END

IF ISNULL( @TIERID, -1 ) = -1
BEGIN
INSERT INTO [dbo].[TIEREDPRICING] ( [PARTID]
, [TIEREDPRICINGCODE]
, [MINQTY]
, [QTYUOM]
, [ISPERCENTAGE]
, [PERCENTAGE]
, [PRICE]
, [PRICEUOM]
, [MODIFIED]
, [MODIFIEDBY] )
VALUES ( @PARTID, @TIEREDPRICINGCODE, @MINQTY, @QTYUOM, @ISPERCENTAGE, @PERCENTAGE, @PRICE, @PRICEUOM, @MODIFIED, @MODIFIEDBY )

SET @TIERID = SCOPE_IDENTITY()
END
ELSE
BEGIN
UPDATE [dbo].[TIEREDPRICING]
SET    [PARTID] = @PARTID
, [TIEREDPRICINGCODE] = @TIEREDPRICINGCODE
, [MINQTY] = @MINQTY
, [QTYUOM] = @QTYUOM
, [ISPERCENTAGE] = @ISPERCENTAGE
, [PERCENTAGE] = @PERCENTAGE
, [PRICE] = @PRICE
, [PRICEUOM] = @PRICEUOM
, [MODIFIED] = @MODIFIED
, [MODIFIEDBY] = @MODIFIEDBY
WHERE  TIERID = @TIERID
END

THEEXIT:
END
GO
