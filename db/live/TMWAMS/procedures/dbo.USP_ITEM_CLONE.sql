----------------------------------
---       TRANSMAN/SQL
--- VERSION 12.30.00 SQL SCRIPT
---    TMT1230_Script7.sql
--- CHANGED 3/27/2012  MB PCR:8042
--- CHANGED 3/12/2012  MB PCR:8042
---  CHANGED 06/21/2007 BD
---  CREATED 06/20/2007 BD
----------------------------------
CREATE PROCEDURE [dbo].[USP_ITEM_CLONE]
    @SRC_ITEMID [INTEGER] ,
    @SRC_PARTNUMBER [VARCHAR](24) ,
    @PARTNUMBER [VARCHAR](24) ,
    @DST_PARTID [INTEGER] ,
    @NEW_ITEMID [INTEGER] OUTPUT
AS 
    BEGIN
        SET @NEW_ITEMID = -1

        UPDATE  [dbo].[ITEM]
        SET     [PARTNUMBER] = @SRC_PARTNUMBER
        WHERE   [ITEMID] = @SRC_ITEMID

        INSERT  INTO [dbo].[ITEM]
                ( [ACCTTYPE] ,
                  [ACTIVECODE] ,
                  [AVGCOST] ,
                  [AVGTAX] ,
                  [CMPNENTMATCH] ,
                  [COMPANYID] ,
                  [COMPCDKEY] ,
                  [COMPCODE] ,
                  [CONSIGNMNT] ,
                  [CORESONH] ,
                  [CORESOUT] ,
                  [COREVALUE] ,
                  [DESCRIP] ,
                  [EXPENDABLE] ,
                  [FLUID] ,
                  [FLUIDTYPE] ,
                  [HASCORE] ,
                  [ITEMLABEL] ,
                  [ITEMTYPE] ,
                  [LASTCOST] ,
                  [LOCALONLY] ,
                  [METERDEF1] ,
                  [METERDEF2] ,
                  [METERDEF3] ,
                  [MFGCODE] ,
                  [MFGPARTID] ,
                  [OBJID] ,
                  [OBJTYPE] ,
                  [ONHAND] ,
                  [ONORDER] ,
                  [PARTID] ,
                  [PARTNUMBER] ,
                  [PARTUSERFLD1] ,
                  [PARTUSERFLD2] ,
                  [PARTUSERFLD3] ,
                  [PARTUSERFLD4] ,
                  [POSITIONREQ] ,
                  [PRTNOTESPO] ,
                  [QTYUOM] ,
                  [REORDERPT] ,
                  [RESIDUOM] ,
                  [SAFETYPT] ,
                  [SERIALPART] ,
                  [SHOPID] ,
                  [STOCKED] ,
                  [TAXABLE] ,
                  [WARRLIFE1] ,
                  [WARRLIFE2] ,
                  [WARRLIFE3] ,
                  [PARTLIFE1],
                  [PARTLIFE2],
                  [PARTLIFE3]
                )
                SELECT  [ACCTTYPE] ,
                        [ACTIVECODE] ,
                        [AVGCOST] ,
                        [AVGTAX] ,
                        [CMPNENTMATCH] ,
                        [COMPANYID] ,
                        [COMPCDKEY] ,
                        [COMPCODE] ,
                        [CONSIGNMNT] ,
                        [CORESONH] ,
                        [CORESOUT] ,
                        [COREVALUE] ,
                        [DESCRIP] ,
                        [EXPENDABLE] ,
                        [FLUID] ,
                        [FLUIDTYPE] ,
                        [HASCORE] ,
                        [ITEMLABEL] ,
                        [ITEMTYPE] ,
                        [LASTCOST] ,
                        [LOCALONLY] ,
                        [METERDEF1] ,
                        [METERDEF2] ,
                        [METERDEF3] ,
                        [MFGCODE] ,
                        [MFGPARTID] ,
                        [OBJID] ,
                        [OBJTYPE] ,
                        [ONHAND] ,
                        [ONORDER] ,
                        @DST_PARTID ,
                        @PARTNUMBER ,
                        [PARTUSERFLD1] ,
                        [PARTUSERFLD2] ,
                        [PARTUSERFLD3] ,
                        [PARTUSERFLD4] ,
                        [POSITIONREQ] ,
                        [PRTNOTESPO] ,
                        [QTYUOM] ,
                        [REORDERPT] ,
                        [RESIDUOM] ,
                        [SAFETYPT] ,
                        [SERIALPART] ,
                        [SHOPID] ,
                        [STOCKED] ,
                        [TAXABLE] ,
                        [WARRLIFE1] ,
                        [WARRLIFE2] ,
                        [WARRLIFE3] ,
                        [PARTLIFE1],
                        [PARTLIFE2],
                        [PARTLIFE3]
                FROM    [dbo].[ITEM] (NOLOCK)
                WHERE   [ITEMID] = @SRC_ITEMID

        SET @NEW_ITEMID = SCOPE_IDENTITY( )
    END
GO
