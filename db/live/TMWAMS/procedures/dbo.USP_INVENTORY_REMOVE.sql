----------------------------------
---  TMT AMS from TMWSYSTEMS

-- PROVIDES USP_INVENTORY_REMOVE
-- REQUIRES None
-- MINVERSION 18.1.6

--- Revision History:
--- CHANGED 7/7/2018  WE-217265 : GS - Removed default bin.Default bin is always updating on hand even if the parts are transferred to another bin
--- CHANGED 4/27/2012  MB PCR:invalid object
--- CHANGED 05/14/2008  MB
----------------------------------
CREATE PROCEDURE [dbo].[USP_INVENTORY_REMOVE]   @ITEMID       [INTEGER],
@QTY          [NUMERIC] (15,6),
@CHGAMT       [NUMERIC] (15,6),
@TAXAMT       [NUMERIC] (15,6),
@ORDERID      [INTEGER] = NULL,
@ACCTMETHOD   VARCHAR(12) = NULL,
@BINID        VARCHAR(12) = NULL

AS
BEGIN
DECLARE @OUTORDERID             [INTEGER]
DECLARE @OUTSECTION             [INTEGER]
DECLARE @OUTLINEID              [INTEGER]
DECLARE @QTY1                   [INTEGER]
DECLARE @RMVQTY                 [INTEGER]
DECLARE @OUTQTY                 [NUMERIC] (15,6)
DECLARE @OUTCOST                [NUMERIC] (15,6)
DECLARE @OUTTAX                 [NUMERIC] (15,6)
DECLARE @SHOPID                 [VARCHAR] (12)
DECLARE @BLANK                  [CHAR]    (1)
DECLARE @YES                    [CHAR]    (1)
DECLARE @NO                     [CHAR]    (1)
DECLARE @S                      [CHAR]    (1)


SELECT @SHOPID = [SHOPID]
FROM [dbo].[ITEM]  (NOLOCK)
WHERE ITEMID = @ITEMID



SET @YES               = CHAR(89)
SET @NO                = CHAR(78)
SET @BLANK             = CHAR(32)
SET @S                 = CHAR(83)
SET @RMVQTY = 0
SET @QTY1 = ABS(@QTY)
-- SET @BINID             = ISNULL(@BINID,[dbo].[TMT_TRIM]([dbo].[TMT_GLOBALS_GLBVALUE](@S, @SHOPID, 'DFLTBIN')))
SET @ACCTMETHOD        = ISNULL(@ACCTMETHOD,[dbo].[TMT_TRIM]([dbo].[TMT_GLOBALS_GLBVALUE](@S, @SHOPID, 'ACCTMETHOD')))



WHILE (@QTY1 > 0)
BEGIN
EXEC [DBO].[SP_RMVITEMCOST]  @ACCTMETHOD,
@ITEMID,
@QTY1,
@ORDERID,
@OUTQTY  OUTPUT,
@OUTCOST  OUTPUT,
@OUTTAX  OUTPUT,
@OUTORDERID  OUTPUT,
@OUTSECTION OUTPUT,
@OUTLINEID  OUTPUT
SET @RMVQTY = @RMVQTY + @OUTQTY


IF (@OUTQTY > 0)
BEGIN
SET @QTY1 = (@QTY1 - @OUTQTY)
END
ELSE
BEGIN
SET  @QTY1 = 0
END --ELSE

END  -- End While


EXEC [dbo].[SP_RMVITEMINV]  @ITEMID,
@BINID,
@RMVQTY



EXEC [dbo].[SP_RECALC_ITEM]  @ITEMID,
@QTY,
@CHGAMT,
@OUTTAX


END
GO
