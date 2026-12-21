CREATE VIEW [dbo].[VIEW_ITEMPARTINV_AVGCOST]
AS
/*******************************************************************************************************************
-- PROVIDES VIEW_ITEMPARTINV_AVGCOST
-- REQUIRES NONE
-- MINVERSION 18.2

Object Description:
This is view provides item information

Revision History:
Date         Name					 Label/PTS  Description
-----------  ---------------		----------  ----------------------------------------
03/26/2018	CJB					WE-214968	Add ITEMID to view
06/30/2011	MB					PCR: 7603	Initial Release
********************************************************************************************************************/

SELECT  I.PARTNUMBER ,
I.DESCRIP ,
I.MFGCODE ,
I.ONORDER ,
I.QTYUOM ,
I.COMPCODE ,
I.MFGPARTID ,
I.SHOPID ,
I.ITEMTYPE ,
( I.ONHAND ) AS ITEMONHAND ,
( I.ONHAND * I.AVGCOST ) AS ITEMVALUE ,
IP.VENDORID ,
I.STOCKED ,
I.CONSIGNMNT ,
I.ACTIVECODE ,
I.ITEMID --WE-214968
FROM    ITEM I WITH ( NOLOCK )
LEFT OUTER JOIN ITEMSUPL IP WITH ( NOLOCK ) ON
( IP.ITEMID = I.ITEMID )
GO
