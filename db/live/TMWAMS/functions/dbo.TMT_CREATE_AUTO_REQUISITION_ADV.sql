--select * from  [dbo].[TMT_CREATE_AUTO_REQUISITION_ADV] ('01',null,null,'t')


----------------------------------
--- TMT AMS from TMWSYSTEMS
---
--- <summary>
--- Returns automatV1 requisitions.
--- </summary>
--- <param name="@SHOPID">Filter requisitions by shop.</param>
--- <param name="@VENDORID">Filter requisitions by vendor.</param>
--- <param name="@PARTTYPE">Filter requisitions by part type.</param>
--- <param name="@MODE">Toggle between the different modes (see remarks).</param>
--- <returns>Requisitions table.</returns>
--- <remarks> @MODE values:
---   'T' = "Transman" mode. This will not return any items that are configured for automatV1 inventory replenishment
---   'R' = "AutomatV1 Inventory Replenishment" mode. This will ONLY return items that are configured for automatV1 inventory replenishment
---   'A' or anything else = "All" mode. This will return both items that match both 'T' and 'R' modes.
--- </remarks>
-- CHANGED 6/22/2013 RS PTS : 91848 (For Multi Currency)
--- CHANGED 8/27/2013  MB PCR:8904 If (On Order + On Hand) <= Trigger  has to be after the fact
--- CHANGED 8/26/2013  MB PCR:8904  changed global @IGNOREPARTSONORDER to PURCHASING from INVENTORY
--- CHANGED 7/30/2013  MB PCR:8904
---  CHANGED 5/28/2013  MB PCR:8904
---  CREATED 11/29/2012 BD (PCR: 8494)
----------------------------------
CREATE FUNCTION [dbo].[TMT_CREATE_AUTO_REQUISITION_ADV]
      (
       @SHOPID [VARCHAR](12)
      ,@VENDORID [VARCHAR](12) = NULL
      ,@PARTTYPE [VARCHAR](12) = NULL
      ,@MODE [CHAR] = 'T'
       
      )
RETURNS @REQUISITIONS TABLE
      (
       [REQUISITIONSID] [INT] IDENTITY(1, 1)
                              NOT NULL
      ,[SHOPID] [VARCHAR](12)
      ,[ITEMID] [INT]
      ,[VENDORID] [VARCHAR](12)
      ,[LASTCOST] [NUMERIC](15, 6)
      ,[CURRENCUOM] [VARCHAR](12) -- PTS:91848 Added Currency column
      ,[OUTQTY] [NUMERIC](15, 6)
      ,[QTYUOM] [VARCHAR](12)
      ,[ITEMTYPE] [VARCHAR](12)
      ,[DESCRIP] [VARCHAR](120)
      ,[ONHAND] [NUMERIC](15, 6)
      ,[PARTUSERFLD1] [VARCHAR](12)
      ,[PARTUSERFLD2] [VARCHAR](12)
      ,[ONORDER] [NUMERIC](15, 6)
      ,[TARGET] [NUMERIC](15, 6)
      ,[BINID] [VARCHAR](12)
      ,[MODIFIEDBY] [VARCHAR](40)
      ,[BIDPRICE] [NUMERIC](15, 6)
      ,[BIDENDDATE] [DATETIME]
      ,[BIDREFNUM] [VARCHAR](24)
      ,[BIDPONUM] [VARCHAR](12)
      ,[MFGPARTID] [VARCHAR](24)
      ,[PARTNUMBER] [VARCHAR](24)
      ,[ORDERID] [INT]
      ,[SECTION] [INT]
      ,[ORDERNUM] [VARCHAR](12)
      ,[REQTYPE] [VARCHAR](12)
      ,[QTY] [NUMERIC](15, 6)
      ,[COST] [NUMERIC](15, 6)
      ,[REORDERPT] [NUMERIC](15,6)      
      )
AS 
    BEGIN
-- Taken from ReqForm.pas
      DECLARE @ON_HAND_BASED CHAR(1)
      DECLARE @USE_BID_PRICE CHAR(1)
      DECLARE @IGNOREPARTSONORDER CHAR(1)
      DECLARE @REPLENISHMENT_ITEMS TABLE ( [ITEMID] INT )

      SELECT  @ON_HAND_BASED = UPPER([dbo].[TMT_GLOBALS_SEC_GLBVALUE]('S', @SHOPID, 'INVENTORY', 'ONHANDBASED'))
      SELECT  @IGNOREPARTSONORDER = ISNULL(UPPER([dbo].[TMT_GLOBALS_SEC_GLBVALUE]('S', @SHOPID, 'PURCHASING', 'IGPTONORDER')), 'N')      
      SELECT  @USE_BID_PRICE = UPPER([dbo].[TMT_GLOBALS_SEC_GLBVALUE]('S', @SHOPID, 'PO', 'USEBIDPRICE'))

     
       INSERT  INTO @REPLENISHMENT_ITEMS
              ( 
               [ITEMID]
              )
              SELECT  [ITEMID]
              FROM    [ITEM_REPLENISHMENT] WITH ( NOLOCK )
              WHERE   [SERVICE_LEVEL] >= 50

      IF @ON_HAND_BASED = 'Y' 
         BEGIN
               INSERT INTO @REQUISITIONS
                      ( 
                       [SHOPID]
                      ,[ITEMID]
                      ,[VENDORID]
                      ,[LASTCOST]
                      ,[CURRENCUOM] --PTS:91848 Added currencUOM column from Shop table which is joined to Item table on shopid
                      ,[OUTQTY]
                      , -- Safety point
                       [QTYUOM]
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
                      ,[REORDERPT]
                      )
                      SELECT  [I].[SHOPID]
                             ,[I].[ITEMID]
                             ,[S].[VENDORID]
                             ,[I].[LASTCOST]
                             ,[SH].[CURRENCUOM]
                             ,[I].[SAFETYPT]
                             ,[I].[QTYUOM]
                             ,[I].[ITEMTYPE]
                             ,[I].[DESCRIP]
                             ,[I].[ONHAND]
                             ,[I].[PARTUSERFLD1]
                             ,[I].[PARTUSERFLD2]
                             ,CASE WHEN @IGNOREPARTSONORDER = 'Y'
                                   THEN ( SELECT  CASE WHEN ( [I].[ONORDER] - ISNULL(SUM(OLL.[QTYREQD]), 0) ) > 0
                                                       THEN ( [I].[ONORDER] - ISNULL(SUM(OLL.[QTYREQD]), 0) )
                                                       ELSE 0
                                                  END
                                          FROM    [dbo].[ORDERLN] OLL WITH ( NOLOCK )
                                          INNER JOIN [dbo].[ORDERS] AS OO WITH ( NOLOCK )
                                          ON      OO.[ORDERID] = OLL.[ORDERID]
                                                  AND OLL.ITEMID = [I].[ITEMID]
                                                  AND OLL.[LINESTATUS] = 'OPEN'
                                                  AND OLL.[LINETYPE] = 'PART'
                                                  AND OO.[ORDERTYPE] = 'PURCHASE'
                                                  AND OLL.REFORDERID <> 0
                                                  AND OLL.REFORDERID IS NOT NULL
                                          INNER JOIN PURORDER AS POO WITH ( NOLOCK )
                                          ON      OO.ORDERID = POO.ORDERID
                                                  AND POO.POTYPE = 'STANDARD'
                                                  AND OO.[SHOPID] = I.[SHOPID]
                                        )
                                   ELSE [I].[ONORDER]
                              END AS ONORDER
                             ,[S].[MINQTY]
                             ,[B].[BINID]
                             ,[I].[MODIFIEDBY]
                             ,[S].[BIDPRICE]
                             ,[S].[BIDENDDATE]
                             ,[S].[BIDREFNUM]
                             ,[S].[BIDPONUM]
                             ,[I].[MFGPARTID]
                             ,[I].[PARTNUMBER] AS [PARTNUMBER]
                             ,[I].[REORDERPT]
                      FROM    [ITEM] [I] WITH ( NOLOCK )
                      LEFT JOIN SHOP SH (NOLOCK) --PTS:91848 Joined Item table to Shop on ShopID
                      ON [I].SHOPID=SH.SHOPID
                      LEFT JOIN [ITEMSUPL] [S] WITH ( NOLOCK )
                      ON      [I].[ITEMID] = [S].[ITEMID]
                              AND [S].[PRIMSUPPL] = 'Y'
                              AND I.[ACTIVECODE] = 'Y'
                             ,[ITEMINV] [B] WITH ( NOLOCK )
                      
                      WHERE   ( ( ( 
                                   ( [I].[ACTIVECODE] = 'Y' )
                                  AND ( [I].[SHOPID] = @SHOPID )
                                  AND ( [S].[MINQTY] - ( [I].[ONHAND] + [I].[ONORDER] ) >= 1 )
                                  AND ( [I].[SAFETYPT] = 0 )
                                )
                                )
                                OR (
                                      ( [I].[ACTIVECODE] = 'Y' )
                                     AND ( [I].[SHOPID] = @SHOPID )
                                     AND ( [S].[MINQTY] - [I].[SAFETYPT] > 0 )
                                     AND ( [I].[SAFETYPT] > 0 )
                                   )
                              )
                              AND [B].[PICKORDER] = 0
                              AND [S].[ITEMID] = [B].[ITEMID]
                              AND [I].[ITEMID] NOT IN ( SELECT  [ITEMID]
                                                        FROM    [ITEMPURREQ] [Q] WITH ( NOLOCK )
                                                        WHERE   [I].[SHOPID] = [I].[SHOPID]
                                                                AND [ITEMID] = [I].[ITEMID]
                                                                AND ( [Q].[STATUS] = 'SENT'
                                                                      OR [Q].[STATUS] = 'OPEN'
                                                                    ) )
                                                                    
                                                                    
                                                                    
                        DELETE  FROM  @REQUISITIONS WHERE   ( ( [ONHAND] + [ONORDER] ) > [REORDERPT] )                                                                 
                      --UNION
                      --SELECT  [I].[SHOPID]
                      --       ,[I].[ITEMID]
                      --       ,[S].[VENDORID]
                      --       ,[I].[LASTCOST]
                      --       ,[I].[SAFETYPT]
                      --       ,[I].[QTYUOM]
                      --       ,[I].[ITEMTYPE]
                      --       ,[I].[DESCRIP]
                      --       ,[I].[ONHAND]
                      --       ,[I].[PARTUSERFLD1]
                      --       ,[I].[PARTUSERFLD2]
                      --       ,CASE WHEN @IGNOREPARTSONORDER = 'Y' THEN ( SELECT [I].[ONORDER] - ISNULL(SUM(OLL.[QTYREQD]), 0)
                      --                                                   FROM   [dbo].[ORDERLN] OLL WITH ( NOLOCK )
                      --                                                   INNER JOIN [dbo].[ORDERS] AS OO WITH ( NOLOCK )
                      --                                                   ON     OO.[ORDERID] = OLL.[ORDERID]
                      --                                                          AND OLL.ITEMID = [I].[ITEMID]
                      --                                                          AND OLL.[LINESTATUS] = 'OPEN'
                      --                                                          AND OLL.[LINETYPE] = 'PART'
                      --                                                          AND OO.[ORDERTYPE] = 'PURCHASE'
                      --                                                          AND OLL.REFORDERID <> 0
                      --                                                          AND OLL.REFORDERID IS NOT NULL
                      --                                                   INNER JOIN PURORDER AS POO
                      --                                                   ON     OO.ORDERID = POO.ORDERID
                      --                                                          AND POO.POTYPE = 'STANDARD'
                      --                                                          AND OO.[SHOPID] = I.[SHOPID]
                      --                                                 )
                      --             ELSE [I].[ONORDER]
                      --        END AS ONORDER
                      --       ,[S].[MINQTY]
                      --       ,[B].[BINID]
                      --       ,[I].[MODIFIEDBY]
                      --       ,[S].[BIDPRICE]
                      --       ,[S].[BIDENDDATE]
                      --       ,[S].[BIDREFNUM]
                      --       ,[S].[BIDPONUM]
                      --       ,[I].[MFGPARTID]
                      --       ,[dbo].[TMT_PARTNUMBER](NULL, [I].[ITEMID], 'N') AS [PARTNUMBER]
                      --FROM    [ITEM] [I] WITH ( NOLOCK )
                      --LEFT JOIN [ITEMSUPL] [S] WITH ( NOLOCK )
                      --ON      [I].[ITEMID] = [S].[ITEMID]
                      --        AND [S].[PRIMSUPPL] = 'Y'
                      --       ,[ITEMINV] [B] WITH ( NOLOCK )
                      ----WHERE   ( ( ( ( [I].[ONHAND] + [I].[ONORDER] ) <= [I].[REORDERPT] )
                      ----            AND ( [I].[ACTIVECODE] = 'Y' )
                      ----            AND ( [I].[SHOPID] = @SHOPID )
                      ----            AND ( [S].[MINQTY] - ( [I].[ONHAND] + [I].[ONORDER] ) >= 1 )
                      ----            AND ( [I].[SAFETYPT] = 0 )
                      ----          )
                      ----          OR 
                      --   WHERE       ( ( ( [I].[ONHAND] + [I].[ONORDER] ) <= [I].[REORDERPT] )
                      --               AND ( [I].[ACTIVECODE] = 'Y' )
                      --               AND ( [I].[SHOPID] = @SHOPID )
                      --               AND ( [S].[MINQTY] - [I].[SAFETYPT] > 0 )
                      --               AND ( [I].[SAFETYPT] > 0 )
                      --             )
                              
                      --        AND [B].[PICKORDER] = 0
                      --        AND [S].[ITEMID] = [B].[ITEMID]
                      --        AND [I].[ITEMID] NOT IN ( SELECT  [ITEMID]
                      --                                  FROM    [ITEMPURREQ] [Q] WITH ( NOLOCK )
                      --                                  WHERE   [SHOPID] = [I].[SHOPID]
                      --                                          AND [ITEMID] = [I].[ITEMID]
                      --                                          AND ( [Q].[STATUS] = 'SENT'
                      --                                                OR [Q].[STATUS] = 'OPEN'
                      --                                              ) )                                                                    
                                                                    
                      --ORDER BY [S].[VENDORID]
                      --       ,[PARTNUMBER]
         END
      ELSE -- Standard formula
         BEGIN
               INSERT INTO @REQUISITIONS
                      ( 
                       [SHOPID]
                      ,[ITEMID]
                      ,[VENDORID]
                      ,[LASTCOST]
                      ,[CURRENCUOM]--PTS:91848 Added currencUOM column from Shop table which is joined to Item table on shopid
                      ,[PARTUSERFLD1]
                      ,[PARTUSERFLD2]
                      ,[OUTQTY]
                      , -- OUTQTY is the point at which more must be ordered.
                       [QTYUOM]
                      ,[ITEMTYPE]
                      ,[DESCRIP]
                      ,[ONHAND]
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
                      ,[REORDERPT]
                      )
                      SELECT  [I].[SHOPID]
                             ,[I].[ITEMID]
                             ,[S].[VENDORID]
                             ,[I].[LASTCOST]
                             ,[SH].[CURRENCUOM]--PTS:91848 Added currencUOM column from Shop table which is joined to Item table on shopid
                             ,[I].[PARTUSERFLD1]
                             ,[I].[PARTUSERFLD2]
                             ,[S].[MINQTY] - [I].[SAFETYPT]
                             , -- VENDOR TARGET - SAFETY POINT
                              [I].[QTYUOM]
                             ,[I].[ITEMTYPE]
                             ,[I].[DESCRIP]
                             ,[I].[ONHAND]
                             ,CASE WHEN @IGNOREPARTSONORDER = 'Y'
                                   THEN ( SELECT  CASE WHEN ( [I].[ONORDER] - ISNULL(SUM(OLL.[QTYREQD]), 0) ) > 0
                                                       THEN ( [I].[ONORDER] - ISNULL(SUM(OLL.[QTYREQD]), 0) )
                                                       ELSE 0
                                                  END
                                          FROM    [dbo].[ORDERLN] OLL WITH ( NOLOCK )
                                          INNER JOIN [dbo].[ORDERS] AS OO WITH ( NOLOCK )
                                          ON      OO.[ORDERID] = OLL.[ORDERID]
                                                  AND OLL.ITEMID = [I].[ITEMID]
                                                  AND OLL.[LINESTATUS] = 'OPEN'
                                                  AND OLL.[LINETYPE] = 'PART'
                                                  AND OO.[ORDERTYPE] = 'PURCHASE'
                                                  AND OLL.REFORDERID <> 0
                                                  AND OLL.REFORDERID IS NOT NULL
                                          INNER JOIN PURORDER AS POO WITH ( NOLOCK )
                                          ON      OO.ORDERID = POO.ORDERID
                                                  AND POO.POTYPE = 'STANDARD'
                                                  AND OO.[SHOPID] = I.[SHOPID]
                                        )
                                   ELSE [I].[ONORDER]
                              END AS ONORDER
                             ,[S].[MINQTY]
                             ,[B].[BINID]
                             ,[I].[MODIFIEDBY]
                             ,[S].[BIDPRICE]
                             ,[S].[BIDENDDATE]
                             ,[S].[BIDREFNUM]
                             ,[S].[BIDPONUM]
                             ,[I].[MFGPARTID]
                             ,[I].[PARTNUMBER] AS PARTNUMBER
                             ,[I].[REORDERPT]
                      FROM    [ITEM] [I] WITH ( NOLOCK )
                      LEFT JOIN SHOP SH (NOLOCK)
                      ON [I].SHOPID=SH.SHOPID --PTS:91848 Joined Shop table to Item Table in ShopID
                      LEFT JOIN [ITEMSUPL] [S] WITH ( NOLOCK )
                      ON      [I].[ITEMID] = [S].[ITEMID]
                              AND [S].[PRIMSUPPL] = 'Y'
                              AND I.[ACTIVECODE] = 'Y'
                             ,[ITEMINV] [B] WITH ( NOLOCK )
                      WHERE  -- 
                           --   AND 
                              [I].[SHOPID] = @SHOPID
                              AND [S].[MINQTY] - [I].[SAFETYPT] > 0
                              AND [B].[PICKORDER] = 0
                              AND [S].[ITEMID] = [B].[ITEMID]
                              AND [I].[ITEMID] NOT IN ( SELECT  [ITEMID]
                                                        FROM    [ITEMPURREQ] [Q] WITH ( NOLOCK )
                                                        WHERE   [I].[SHOPID] = [I].[SHOPID]
                                                                AND [I].[ITEMID] = [I].[ITEMID]
                                                                AND ( [Q].[STATUS] = 'SENT'
                                                                      OR [Q].[STATUS] = 'OPEN'
                                                                    ) )
                           --   AND ( [I].[ONHAND] + [I].[ONORDER] ) <= [I].[REORDERPT]    
                           
                           
                                                                                           
                      ORDER BY [S].[VENDORID]
                             ,[PARTNUMBER]
                            -- SELECT [PARTNUMBER],[ONHAND],[ONORDER],REORDERPT,* FROM  @REQUISITIONS 
                        --SELECT * FROM  @REQUISITIONS R WHERE [ITEMID] NOT IN ( SELECT  [ITEMID]
                        --                                FROM    [ITEMPURREQ] [Q] WITH ( NOLOCK )
                        --                                WHERE   [SHOPID] = [R].[SHOPID]
                        --                                        AND [ITEMID] = [R].[ITEMID]
                        --                                        AND ( [Q].[STATUS] = 'SENT'
                        --                                              OR [Q].[STATUS] = 'OPEN'
                        --                                            ) )
                        --AND  ( ( [ONHAND] + [ONORDER] ) <= [REORDERPT] )     
                       DELETE  FROM  @REQUISITIONS WHERE   ( ( [ONHAND] + [ONORDER] ) > [REORDERPT] )                                  
         END

      IF ISNULL(@VENDORID, '') <> '' 
         BEGIN
               DELETE FROM @REQUISITIONS
               WHERE  [VENDORID] <> @VENDORID
         END

      IF ISNULL(@PARTTYPE, '') <> '' 
         BEGIN
               DELETE FROM @REQUISITIONS
               WHERE  [ITEMTYPE] <> @PARTTYPE
         END

      SET @MODE = ISNULL(@MODE, 'A')

      IF @MODE = 'T' 
         DELETE FROM @REQUISITIONS
         WHERE  [ITEMID] IN ( SELECT  [ITEMID]
                              FROM    @REPLENISHMENT_ITEMS )
      ELSE 
         IF @MODE = 'R' 
            DELETE  FROM @REQUISITIONS
            WHERE   [ITEMID] NOT IN ( SELECT  [ITEMID]
                                      FROM    @REPLENISHMENT_ITEMS )

      UPDATE  @REQUISITIONS
      SET     [REQTYPE] = 'AUTOMATIC'
             ,[QTY] = [OUTQTY]
             ,[COST] = CASE @USE_BID_PRICE
                         WHEN 'Y' THEN [BIDPRICE]
                         ELSE [LASTCOST]
                       END

      IF @ON_HAND_BASED = 'Y' 
         BEGIN
               UPDATE @REQUISITIONS
               SET    [QTY] = CASE [OUTQTY] -- Safety point
                                WHEN 0 THEN [TARGET] - ( [ONHAND] + [ONORDER] )
                                ELSE [TARGET] - [OUTQTY] -- Vendor Target - Safety Point
                              END
         END

      RETURN
    END
GO
