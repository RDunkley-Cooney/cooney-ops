----------------------------------
--- TMT AMS from TMWSYSTEMS

--- CHANGED 5/14/2015  MB : C867774 - 15.10 test not bringing the quantity over in the part lines
---  CREATED 04/04/2011  MB
---------------------------------
CREATE PROCEDURE [dbo].[TMWAMSEXT_RECEIVE_INVENTORY_ISO8601_ITEMS]
(
@ERRORS                 [INTEGER]  OUTPUT,
@INTEGRATIONID          [INTEGER],
@VENDORNAME             [VARCHAR] (24) = NULL,
@SHOPID                 [VARCHAR] (12),
@PARTNUMBER             [VARCHAR] (24),
@MFGCODE                [VARCHAR] (12) = NULL,
@LINETYPE               [VARCHAR] (12) = NULL,
@VENDORLINE             [VARCHAR] (1) = 'N',
@QTYRCVD                [NUMERIC] (15,6),
@CHGAMT                 [NUMERIC] (15,6),
@QTYONORDER             [NUMERIC] (15,6),
@UOM                    [CHAR]    (12) = NULL,
@RCVDDATE               [VARCHAR] (60),
@ORDERNUMBER            [VARCHAR] (12) = NULL,
@SECTIONNUMBER          [VARCHAR] (12) = NULL,
@ORDERID                [INTEGER]      = NULL,
@SECTIONID              [INTEGER]      = NULL,
@PONUMBER               [VARCHAR] (24) = NULL,
@POLINENUMBER           [VARCHAR] (24) = NULL,
@USERNAME               [VARCHAR] (40) = NULL,
@DESCRIP                [VARCHAR] (60) = NULL)
AS
BEGIN
  DECLARE    @RCVDDATEVALUE DATETIME
  
  
  SET @RCVDDATE =REPLACE (REPLACE ( @RCVDDATE , '-06:00' , CHAR(32) ), CHAR(84) , CHAR(32) ) -- replace the -06:00 offset then replace the T
  SET @RCVDDATEVALUE = CAST(@RCVDDATE AS DATETIME)
  
   EXEC [dbo].[TMTAMSEXT_RECEIVE_INVENTORY_ITEMS] @ERRORS OUTPUT , @INTEGRATIONID, @VENDORNAME, @SHOPID, @PARTNUMBER, @MFGCODE, @LINETYPE, @VENDORLINE, @QTYRCVD, @CHGAMT, @QTYONORDER, @UOM, @RCVDDATEVALUE, @ORDERNUMBER, @SECTIONNUMBER, @ORDERID, @SECTIONID, @PONUMBER, @POLINENUMBER, @USERNAME, @DESCRIP
END
GO
