/*******************************************************************************************************************
-----------------------------------
-- PROVIDES USPE_SUPPLIER_PART_ITEM_DEL
-- REQUIRES none
-- MINVERSION 18.2
------------------------------------

Revision History:

Date         Name             Jira        Description
-----------  ---------------  ----------  ----------------------------------------
06/28/2018   Arunkumar P    WE-212231   Modified the procedure to achieve the requirement changes
06/20/2018   Arunkumar P    WE-212231   Created new stored procedure to delete data from Item Supplier and Part Supplier tables

********************************************************************************************************************/
CREATE PROCEDURE [dbo].[USPE_SUPPLIER_PART_ITEM_DEL]
(
@ITEMID [INTEGER] = NULL
,@PARTID [INTEGER] = NULL
)
AS
BEGIN

IF ISNULL(@ITEMID, -1) > 0
BEGIN
DELETE  FROM [dbo].[ITEMSUPL]
WHERE   [ITEMID] = @ITEMID
END

IF ISNULL(@PARTID, -1) > 0
BEGIN
DELETE  FROM [dbo].[PARTSUPL]
WHERE   [PARTID] = @PARTID

DELETE  FROM [dbo].[ITEMSUPL]
WHERE   [ITEMID] IN (SELECT [ITEMID] FROM [dbo].[ITEM] WHERE [PARTID] = @PARTID)
END

END
GO
