---
--- <summary>
--- Returns automatic requisitions.
--- </summary>
--- <param name="@SHOPID">Filter requisitions by shop.</param>
--- <param name="@VENDORID">Filter requisitions by vendor.</param>
--- <param name="@PARTTYPE">Filter requisitions by part type.</param>
--- <returns>Requisitions table.</returns>
--- <remarks>This version is for the original Delphi product. It calls the newer .Net version with eth "Transman" mode.
--- Doing this prevents having to change Transman.exe to keep up with the new products.
--- </remarks>
--- CHANGED 8/27/2013  MB PCR:8904 Remove SELECT * from INSERT
---  CHANGED 11/29/2012 BD (PCR: 8494)
---  CHANGED 10/19/2012 BD PCR: 8497
---  CREATED 10/17/2012 BD PCR: 8497
----------------------------------

CREATE FUNCTION [dbo].[TMT_CREATE_AUTO_REQUISITION]
(
@SHOPID [CHAR](12)
,@VENDORID [CHAR](12)
,@PARTTYPE [CHAR](12)
)
RETURNS @REQUISITIONS TABLE
(
[REQUISITIONSID] [INT]
,[SHOPID] [CHAR](12)
,[ITEMID] [INT]
,[VENDORID] [CHAR](12)
,[LASTCOST] [NUMERIC](15, 6)
,[OUTQTY] [NUMERIC](15, 6)
,[QTYUOM] [CHAR](12)
,[ITEMTYPE] [CHAR](12)
,[DESCRIP] [VARCHAR](120)
,[ONHAND] [NUMERIC](15, 6)
,[PARTUSERFLD1] [CHAR](12)
,[PARTUSERFLD2] [CHAR](12)
,[ONORDER] [NUMERIC](15, 6)
,[TARGET] [NUMERIC](15, 6)
,[BINID] [CHAR](12)
,[MODIFIEDBY] [VARCHAR](40)
,[BIDPRICE] [NUMERIC](15, 6)
,[BIDENDDATE] [DATETIME]
,[BIDREFNUM] [VARCHAR](24)
,[BIDPONUM] [CHAR](12)
,[MFGPARTID] [VARCHAR](24)
,[PARTNUMBER] [VARCHAR](24)
,[ORDERID] [INT]
,[SECTION] [INT]
,[ORDERNUM] [CHAR](12)
,[REQTYPE] [VARCHAR](12)
,[QTY] [NUMERIC](15, 6)
,[COST] [NUMERIC](15, 6)
)
AS
BEGIN
INSERT  INTO @REQUISITIONS
SELECT   [REQUISITIONSID]
,[SHOPID]
,[ITEMID]
,[VENDORID]
,[LASTCOST]
,[OUTQTY]
,[QTYUOM]
,[ITEMTYPE]
,[DESCRIP]
,[ONHAND]
,[PARTUSERFLD1]
,[PARTUSERFLD2]
,[ONORDER]
,[TARGET]
,[BINID]
,[MODIFIEDBY]
,[BIDPRICE]
,[BIDENDDATE]
,[BIDREFNUM]
,[BIDPONUM]
,[MFGPARTID]
,[PARTNUMBER]
,[ORDERID]
,[SECTION]
,[ORDERNUM]
,[REQTYPE]
,[QTY]
,[COST]
FROM    [dbo].[TMT_CREATE_AUTO_REQUISITION_ADV](@SHOPID, @VENDORID, @PARTTYPE, 'T')
RETURN
END
GO
