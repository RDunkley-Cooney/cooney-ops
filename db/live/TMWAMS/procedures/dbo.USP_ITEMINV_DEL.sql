----------------------------------
--- TMT AMS from TMWSYSTEMS
---
--- CHANGED 11/8/2013  MB PCR:9295 fix issue with deleting pick order 0
--- CHANGED 11/5/2013  MB PCR:9295
---  CREATED 9/9/2013 MB (PCR: XXXXXX)
----------------------------------
CREATE PROCEDURE [dbo].[USP_ITEMINV_DEL]
      @ERRORID [INTEGER] OUTPUT
     ,@ITEMINVID [INTEGER]
     ,@DELETEBINFROMSHOP [VARCHAR](1)
AS 
      BEGIN
            DECLARE @BINID [VARCHAR](12)
            DECLARE @SHOPID [VARCHAR](12)
            DECLARE @PICKORDER [INTEGER]
            DECLARE @ITEMID [INTEGER]
            SET @ERRORID = 0
	
            SELECT  @BINID = IV.[BINID]
                   ,@PICKORDER = IV.[PICKORDER]
                   ,@SHOPID = I.SHOPID
                   ,@ITEMID = [IV].[ITEMID]
            FROM    ITEMINV IV
            LEFT OUTER JOIN ITEM I
            ON      I.ITEMID = IV.ITEMID            
            WHERE   IV.ITEMINVID = @ITEMINVID
            

            IF ( SELECT [ONHAND]
                 FROM   [dbo].[ITEMINV] (NOLOCK)
                 WHERE  [ITEMINVID] = @ITEMINVID
               ) <= 0 
               BEGIN
                     DELETE FROM [dbo].[ITEMINV]
                     WHERE  [ITEMINVID] = @ITEMINVID
                     
                     IF @PICKORDER <> 0 AND (SELECT MAX([PICKORDER]) 
                                             FROM [dbo].[ITEMINV] 
                                             WHERE [ITEMID] = @ITEMID) <> @PICKORDER
                       BEGIN

                          UPDATE [dbo].[ITEMINV] 
                          SET [PICKORDER] = dbo.[TMT_DECREMENT]([PICKORDER])                                                    
                          WHERE [ITEMID] = @ITEMID AND [PICKORDER] > @PICKORDER 
                        
                       	
                       END
                     ELSE
                     IF @PICKORDER = 0 
                       BEGIN

                          UPDATE [dbo].[ITEMINV] 
                          SET [PICKORDER] = dbo.[TMT_DECREMENT]([PICKORDER])                                                    
                          WHERE [ITEMID] = @ITEMID AND [PICKORDER] > @PICKORDER 
                        
                       	
                       END                     
                     
                     
                     
                     IF ( @DELETEBINFROMSHOP = 'Y' ) 
                        BEGIN
                              IF ( SELECT COUNT(1) AS BINCOUNT
                                   FROM   [dbo].[ITEMINV] (NOLOCK)
                                   LEFT JOIN [dbo].[ITEM](NOLOCK)
                                   ON     [ITEM].[ITEMID] = [ITEMINV].[ITEMID]
                                   WHERE  [ITEMINV].[BINID] = @BINID
                                          AND [ITEM].[SHOPID] = @SHOPID
                                 ) <= 0 
                                 BEGIN
                                       DELETE FROM [dbo].[ITEMLOCS]
                                       WHERE  [SHOPID] = @SHOPID
                                              AND [BINID] = @BINID
                                 END
                              ELSE 
                                 BEGIN
                                       SET @ERRORID = 828 -- Bin is in use by another part. Cannot delete bin from Shop
                                 END
                        END
               END
            ELSE 
               BEGIN
                     SET @ERRORID = 829 -- Cannot delete bin with a non-zero quantity on hand
               END
      END
GO
