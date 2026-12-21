----------------------------------
--- TRANSMAN FOR SQL
--- VERSION 6.10 SQL SCRIPT
--- TMT610_Build3.sql
--- CHANGED 04/28/2004
----------------------------------
CREATE PROCEDURE [dbo].[SP_MERGEPARTS_AVGCOST] 
(
  @NewPartID CHAR(24),
  @OldPartID CHAR(24),
  @ShopID CHAR(12),
  @NEWAVGCOST NUMERIC(15,6) OUTPUT
)
AS
DECLARE
  @NUMERATOR NUMERIC(15,6),
  @DENOMINATOR NUMERIC(15,6)


SET @NUMERATOR = (SELECT  (((SELECT [AVGCOST] FROM [dbo].[ITEM] WHERE [PARTID] = @NewPartID AND [SHOPID] = @ShopID)*
      				    (SELECT [ONHAND] FROM [dbo].[ITEM] WHERE [PARTID] = @NewPartID AND [SHOPID] = @ShopID))+
                                     		   ((SELECT [AVGCOST] FROM [dbo].[ITEM] WHERE [PARTID] =  @OldPartID AND [SHOPID] = @ShopID)*
                                      		    (SELECT [ONHAND] FROM [dbo].[ITEM] WHERE [PARTID] = @OldPartID AND [SHOPID] = @ShopID))) AS NUMERATOR)

SET @DENOMINATOR = (SELECT ((SELECT [ONHAND] FROM [dbo].[ITEM] WHERE [PARTID] = @NewPartID AND [SHOPID] = @ShopID)+
		           		      (SELECT [ONHAND] FROM [dbo].[ITEM] WHERE [PARTID] =  @OldPartID AND [SHOPID] = @ShopID))AS DENOMINATOR)

IF @DENOMINATOR > 0 
  SET @NEWAVGCOST =  @NUMERATOR / @DENOMINATOR
ELSE
  SET @NEWAVGCOST =  0
GO
