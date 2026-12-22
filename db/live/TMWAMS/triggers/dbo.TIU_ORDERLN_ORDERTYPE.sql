----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.20 SQL SCRIPT
--- TMT1220_Script5.sql
---
--- CHANGED 9/13/2011  MB PCR:7674
--- CHANGED 03/15/2011 MB (PCR: 6860)
--- CHANGED 10/28/2008 RA/MB
--- CHANGED 05/23/2007 MB
--- CHANGED 05/16/2007 MB
--- CHANGED 01/16/2007 MB
--- CHANGED 01/19/2006 MB
--- CHANGED 04/08/2004 MB
----------------------------------
CREATE TRIGGER [dbo].[TIU_ORDERLN_ORDERTYPE] ON [dbo].[ORDERLN]
      FOR INSERT, UPDATE
AS
      BEGIN
            IF @@ROWCOUNT = 0 
               RETURN
            PRINT 'TIU_ORDERLN_ORDERTYPE'
            SET NOCOUNT ON

            DECLARE @ORDERID [INTEGER]
            DECLARE @SECTION [INTEGER]
            DECLARE @LINEID [INTEGER]
            DECLARE @SHOPID [VARCHAR](12)
            DECLARE @ITEMID [INTEGER]
            DECLARE @ORDERTYPE [VARCHAR](12)
            DECLARE @LINETYPE [VARCHAR](12)
            DECLARE @LINESTATUS [VARCHAR](12)
            DECLARE @HOURS [NUMERIC](15, 6)
            DECLARE @QTYREQD [NUMERIC](15, 6)
            DECLARE @QTYRCVD [NUMERIC](15, 6)
            DECLARE @CHGAMT [NUMERIC](15, 6)
            DECLARE @LINETOTAL [NUMERIC](15, 6)
            DECLARE @VARIANCE [NUMERIC](15, 6)
            DECLARE @ADJ_QTY [NUMERIC](15, 6)
            DECLARE @OLDORDERID [INTEGER]
            DECLARE @OLDSECTION [INTEGER]
            DECLARE @OLDLINEID [INTEGER]
            DECLARE @OLDITEMID [INTEGER]
            DECLARE @ADDITTYPE [VARCHAR](12)
            DECLARE @OLDSHOPID [VARCHAR](12)
            DECLARE @OLDLINETYPE [VARCHAR](12)
            DECLARE @OLDLINESTATUS [VARCHAR](12)
            DECLARE @OLDHOURS [NUMERIC](15, 6)
            DECLARE @OLDQTYREQD [NUMERIC](15, 6)
            DECLARE @OLDQTYRCVD [NUMERIC](15, 6)
            DECLARE @OLDCHGAMT [NUMERIC](15, 6)
            DECLARE @OLDVENDORLINE [CHAR](1)
            DECLARE @VENDORLINE [CHAR](1)
            DECLARE @MINLINEID [INTEGER]
            DECLARE @MAXLINEID [INTEGER]
            DECLARE @ROUNDVALUE [INTEGER]
            DECLARE @NOTFUELROUNDVALUE [INTEGER]
            DECLARE @ORDERTYPEIN TABLE
                    (
                     [TEMPID] [INT] IDENTITY(1, 1)
                                    NOT NULL
                    ,[ORDERID] [INTEGER] NOT NULL
                    ,[SECTION] [INTEGER] NOT NULL
                    ,[LINEID] [INTEGER] NOT NULL
                    ,[SHOPID] [VARCHAR](12) NOT NULL
                    ,[ITEMID] [INTEGER] NULL
                    ,[LINETYPE] [VARCHAR](12) NULL
                    ,[LINESTATUS] [VARCHAR](12) NULL
                    ,[ADDITTYPE] [VARCHAR](12) NULL
                    ,[HOURS] [NUMERIC](15, 6) NULL
                    ,[QTYREQD] [NUMERIC](15, 6) NULL
                    ,[QTYRCVD] [NUMERIC](15, 6) NULL
                    ,[CHGAMT] [NUMERIC](15, 6) NULL
                    ,[VARIANCE] [NUMERIC](15, 6) NULL
                    ,[LINETOTAL] [NUMERIC](15, 6) NULL
                    ,[VENDORLINE] [CHAR](1) NOT NULL
                    )

            DECLARE @ORDERTYPEDE TABLE
                    (
                     [TEMPID] [INT] IDENTITY(1, 1)
                                    NOT NULL
                    ,[ORDERID] [INTEGER] NOT NULL
                    ,[SHOPID] [VARCHAR](12) NOT NULL
                    ,[ITEMID] [INTEGER] NULL
                    ,[LINETYPE] [VARCHAR](12) NULL
                    ,[LINESTATUS] [VARCHAR](12) NULL
                    ,[HOURS] [NUMERIC](15, 6) NULL
                    ,[QTYREQD] [NUMERIC](15, 6) NULL
                    ,[QTYRCVD] [NUMERIC](15, 6) NULL
                    ,[CHGAMT] [NUMERIC](15, 6) NULL
                    ,[VENDORLINE] [CHAR](1) NOT NULL
                    ,[LINEID] [INTEGER] NOT NULL
                    )

            IF UPDATE(ORDERID)
               OR UPDATE([SECTION])
               OR UPDATE(LINEID)
               OR UPDATE(LINENUM)
               OR UPDATE(LINETYPE)
               OR UPDATE(LINESTATUS)
               OR UPDATE(SHOPID)
               OR UPDATE(VENDORLINE)
               OR UPDATE(HOURS)
               OR UPDATE(QTYREQD)
               OR UPDATE(QTYRCVD)
               OR UPDATE(QTYUOM)
               OR UPDATE(CHGAMT)
               OR UPDATE(CHGUOM)
               OR UPDATE(CHGCATEG)
               OR UPDATE(ADDITTYPE)
               OR UPDATE(TAXABLE)
               OR UPDATE(TAXAMT)
               OR UPDATE(SUBLINEID)
               OR UPDATE(CHGDATE)
               OR UPDATE(USERPOSTED)
               OR UPDATE(VARIANCE) 
               BEGIN
                     SET @ROUNDVALUE = 2
                     SET @NOTFUELROUNDVALUE = 4

                     INSERT INTO @ORDERTYPEIN
                            ( 
                             [ORDERID]
                            ,[SECTION]
                            ,[LINEID]
                            ,[SHOPID]
                            ,[ITEMID]
                            ,[LINETYPE]
                            ,[LINESTATUS]
                            ,[ADDITTYPE]
                            ,[HOURS]
                            ,[QTYREQD]
                            ,[QTYRCVD]
                            ,[CHGAMT]
                            ,[VARIANCE]
                            ,[LINETOTAL]
                            ,[VENDORLINE]
                            )
                            SELECT  [ORDERID]
                                   ,[SECTION]
                                   ,[LINEID]
                                   ,[SHOPID]
                                   ,[ITEMID]
                                   ,[LINETYPE]
                                   ,[LINESTATUS]
                                   ,[ADDITTYPE]
                                   ,[HOURS]
                                   ,[QTYREQD]
                                   ,[QTYRCVD]
                                   ,[CHGAMT]
                                   ,[VARIANCE]
                                   ,[LINETOTAL]
                                   ,[VENDORLINE]
                            FROM    INSERTED

                     INSERT INTO @ORDERTYPEDE
                            ( 
                             [ORDERID]
                            ,[SHOPID]
                            ,[ITEMID]
                            ,[LINETYPE]
                            ,[LINESTATUS]
                            ,[HOURS]
                            ,[QTYREQD]
                            ,[QTYRCVD]
                            ,[CHGAMT]
                            ,[VENDORLINE]
                            ,[LINEID]
                            )
                            SELECT  [ORDERID]
                                   ,[SHOPID]
                                   ,[ITEMID]
                                   ,[LINETYPE]
                                   ,[LINESTATUS]
                                   ,[HOURS]
                                   ,[QTYREQD]
                                   ,[QTYRCVD]
                                   ,[CHGAMT]
                                   ,[VENDORLINE]
                                   ,[LINEID]
                            FROM    DELETED

                     SELECT @MINLINEID = ISNULL(MIN([TEMPID]), 1)
                     FROM   @ORDERTYPEIN

                     SELECT @MAXLINEID = [dbo].[TMT_INCREMENT](ISNULL(MAX([TEMPID]), 1))
                     FROM   @ORDERTYPEIN

                     WHILE @MINLINEID < @MAXLINEID 
                           BEGIN
                                 SELECT @OLDORDERID = [ORDERID]
                                       ,@OLDSHOPID = [SHOPID]
                                       ,@OLDITEMID = [ITEMID]
                                       ,@OLDLINETYPE = [LINETYPE]
                                       ,@OLDLINESTATUS = [LINESTATUS]
                                       ,@OLDHOURS = [HOURS]
                                       ,@OLDQTYREQD = [QTYREQD]
                                       ,@OLDQTYRCVD = [QTYRCVD]
                                       ,@OLDCHGAMT = [CHGAMT]
                                       ,@OLDVENDORLINE = [VENDORLINE]
                                 FROM   @ORDERTYPEDE
                                 WHERE  [TEMPID] = @MINLINEID

                                 SELECT @ORDERID = [ORDERID]
                                       ,@SECTION = [SECTION]
                                       ,@LINEID = [LINEID]
                                       ,@SHOPID = [SHOPID]
                                       ,@ITEMID = [ITEMID]
                                       ,@LINETYPE = [LINETYPE]
                                       ,@LINESTATUS = [LINESTATUS]
                                       ,@ADDITTYPE = [ADDITTYPE]
                                       ,@HOURS = [HOURS]
                                       ,@QTYREQD = [QTYREQD]
                                       ,@QTYRCVD = [QTYRCVD]
                                       ,@CHGAMT = [CHGAMT]
                                       ,@VARIANCE = [VARIANCE]
                                       ,@LINETOTAL = [LINETOTAL]
                                       ,@VENDORLINE = [VENDORLINE]
                                 FROM   @ORDERTYPEIN
                                 WHERE  [TEMPID] = @MINLINEID

                                 SELECT @ORDERTYPE = [ORDERTYPE]
                                 FROM   [dbo].[ORDERS] (NOLOCK)
                                 WHERE  [ORDERID] = @ORDERID

                                 IF ( UPPER(@ORDERTYPE) <> 'PURCHASE' ) 
                                    BEGIN
/* Non-Labor, non-Canceled Lines */
                                          IF ( ( UPPER(@LINETYPE) <> 'LABOR' )
                                               AND ( UPPER(@LINESTATUS) <> 'CANCELED' )
                                               AND ( ( ( @QTYREQD * @CHGAMT ) <= 999999999.999999 )
                                                     AND ( ( @QTYREQD * @CHGAMT ) >= -999999999.999999 )
                                                   )
                                             ) 
                                             BEGIN
                                                   IF ISNULL(UPPER(@ADDITTYPE), '') = ''
                                                      OR UPPER(@ADDITTYPE) <> '' 
                                                      BEGIN
                                                            IF UPPER(@VENDORLINE) = 'Y'
                                                               AND UPPER(@LINETYPE) = 'FUEL' 
                                                               BEGIN
                                                                     SET @LINETOTAL = ROUND(( @QTYREQD * @CHGAMT ), @ROUNDVALUE) -- ROAD FUEL
                                                               END
                                                            ELSE 
                                                               IF UPPER(@VENDORLINE) = 'Y'
                                                                  AND UPPER(@LINETYPE) <> 'FUEL' 
                                                                  BEGIN

                                                                        SET @LINETOTAL = ROUND(( @QTYREQD * ROUND(@CHGAMT, @NOTFUELROUNDVALUE) ), @ROUNDVALUE)
                                                                  END
                                                               ELSE 
                                                                  BEGIN
                                                                        SET @LINETOTAL = ROUND(( @QTYREQD * ROUND(@CHGAMT, @NOTFUELROUNDVALUE) ), @ROUNDVALUE)


                                                                  END
                                                      END
                                                   ELSE 
                                                      BEGIN
                                                            SET @LINETOTAL = ( @QTYREQD * ROUND(@CHGAMT, @ROUNDVALUE) )
                                                      END
                                             END

/* Labor Lines */
                                          ELSE 
                                             IF ( ( UPPER(@LINETYPE) = 'LABOR' )
                                                  AND ( UPPER(@LINESTATUS) <> 'CANCELED' )
                                                  AND ( ( ( @HOURS * @CHGAMT ) <= 999999999.999999 )
                                                        AND ( ( @HOURS * @CHGAMT ) >= -999999999.999999 )
                                                      )
                                                ) 
                                                BEGIN
                                                      SET @LINETOTAL = ROUND(@HOURS * ROUND(@CHGAMT, @ROUNDVALUE), @ROUNDVALUE)
                                                END

                                             ELSE 
                                                BEGIN
/* Canceled lines or lines with out of range values  */
                                                      SET @LINETOTAL = 0.00
                                                END
                                          UPDATE  [dbo].[ORDERLN]
                                          SET     [LINETOTAL] = @LINETOTAL
                                          WHERE   [ORDERID] = @ORDERID
                                                  AND [SECTION] = @SECTION
                                                  AND [LINEID] = @LINEID
                                    END   --END ORDERTYPE <> PURCHASE
                                 ELSE 
                                    BEGIN
                                          IF ( UPPER(@LINETYPE) = 'PART' ) 
                                             BEGIN
/* MODIFYING AN OPEN LINE ITEM? */
                                                   IF ( UPPER(@LINESTATUS) = 'OPEN' ) 
                                                      BEGIN
/* DIFFERENT PART? */
                                                            IF ( @ITEMID <> @OLDITEMID ) 
                                                               BEGIN
/* FIRST REMOVE OLD PART IF NON-CREDIT? */
                                                                     IF ( @OLDQTYREQD > 0 ) 
                                                                        BEGIN
                                                                              IF ISNULL(UPPER(@OLDVENDORLINE), 'N') = 'N' 
                                                                                 BEGIN
                                                                                       EXECUTE [dbo].[SP_CALCULATE_ONORDER] @OLDITEMID  /*  040902-1 */
                                                                                 END
                                                                        END /* IF OLD NOT CREDIT */
/* THEN ADD NEW PART IF NON-CREDIT? */
                                                                     IF ( @QTYREQD > 0 ) 
                                                                        BEGIN
                                                                              IF ISNULL(UPPER(@OLDVENDORLINE), 'N') = 'N' 
                                                                                 BEGIN
                                                                                       EXECUTE [dbo].[SP_CALCULATE_ONORDER] @OLDITEMID  /*  040902-1 */
                                                                                 END
                                                                        END /* IF NEW NOT CREDIT */
                                                               END /* IF DIFFERENT PART */
/* Do not modify if credit line unless changing to/from credit */
                                                            ELSE 
                                                               IF ( ( @QTYREQD <> @OLDQTYREQD )
                                                                    OR ( @QTYREQD > 0 )
                                                                  ) 
                                                                  BEGIN
/* CHANGING TO A CREDIT PART LINE */
                                                                        IF ( ( @OLDQTYREQD > 0 )
                                                                             AND ( @QTYREQD <= 0 )
                                                                           ) 
                                                                           BEGIN
                                                                                 SET @ADJ_QTY = 0 - @OLDQTYREQD
/* CHANGING FROM A CREDIT PART LINE */
                                                                           END
                                                                        ELSE 
                                                                           IF ( ( ISNULL(@OLDQTYREQD, 0) <= 0 )
                                                                                AND ( @QTYREQD > 0 )
                                                                              ) 
                                                                              BEGIN
                                                                                    SET @ADJ_QTY = @QTYREQD
                                                                              END
                                                                           ELSE 
                                                                              IF ( ( @OLDQTYREQD > 0 )
                                                                                   AND ( @QTYREQD > 0 )
                                                                                 ) 
                                                                                 BEGIN
                                                                                       SET @ADJ_QTY = @QTYREQD - @OLDQTYREQD
                                                                                 END
                                                                              ELSE 
                                                                                 BEGIN
                                                                                       SET @ADJ_QTY = 0
                                                                                 END

                                                                        IF ( @ADJ_QTY <> 0 ) 
                                                                           BEGIN
                                                                                 IF ISNULL(UPPER(@VENDORLINE), 'N') = 'N' 
                                                                                    BEGIN
                                                                                          EXECUTE [dbo].[SP_ADJUST_ONORDER] @ITEMID, @ADJ_QTY
                                                                                    END
                                                                           END
                                                                  END /* if modifying qty */
                                                      END /* if open */

/* Receiving or canceling an unassigned noncredit line item? */
                                                   ELSE 
                                                      IF ( ( ( UPPER(@LINESTATUS) = 'CANCELED' )
                                                             OR ( UPPER(@LINESTATUS) = 'RECEIVED' )
                                                             OR ( UPPER(@LINESTATUS) = 'CLOSED' )
                                                           )
                                                           AND ( UPPER(@OLDLINESTATUS) = 'OPEN' )
                                                           AND ( @OLDQTYREQD > 0 )
                                                         ) 
                                                         BEGIN
                                                               IF ISNULL(UPPER(@VENDORLINE), 'N') = 'N' 
                                                                  BEGIN
                                                                        SET @ADJ_QTY = 0 - @OLDQTYREQD
                                                                        EXECUTE [dbo].[SP_ADJUST_ONORDER] @ITEMID, @ADJ_QTY
                                                                  END
                                                         END /* if closing, etc */
                                             END /* if part */
                                    END /* if purchase */


                                 NEXTRECORD:
                                 SET @MINLINEID = [dbo].[TMT_INCREMENT](@MINLINEID)
                           END -- while
               END


            SET NOCOUNT OFF
      END
GO
