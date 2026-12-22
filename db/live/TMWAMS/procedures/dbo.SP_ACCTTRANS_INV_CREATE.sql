----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 02/22/2016  SK PTS: 99566 - PREVENT $0.00 INV ADJ.
--- CHANGED 12/30/2014  MB Issue# 584, PTS:C809792
--- CHANGED 12/9/2013  MB PCR:C661651
---  CHANGED 12/07/2010 JA
--- CHANGED 04/25/2008  JA
--- CHANGED 04/15/2008  JA
--- CHANGED 11/09/2007  MB
--- CHANGED 06/20/2007  MB
--- CHANGED 09/20/2006  JA
--- Created 02/15/2006  JA
----------------------------------
CREATE PROCEDURE [dbo].[SP_ACCTTRANS_INV_CREATE]
      (
       @ORDERID [INTEGER]
      , -- REALLY PHYSINVNO
       @SHOPID [VARCHAR](12)
      ,@ERROR [INTEGER] OUTPUT
       
      )
AS 
      BEGIN
            DECLARE @SECTION [INTEGER]
            DECLARE @LINEID [INTEGER]
            DECLARE @ITEMID [INTEGER]
            DECLARE @BINID [VARCHAR](12)
            DECLARE @VENDORCHG [CHAR](1)
            DECLARE @LINETYPE [VARCHAR](12)
            DECLARE @QTYREQD [NUMERIC](15, 6)
            DECLARE @DATE [DATETIME]
            DECLARE @AMOUNT [NUMERIC](15, 6)
            DECLARE @CHGCATEG [VARCHAR](12)
------ DUMMY RECORDS
            DECLARE @UNITID [VARCHAR](12)
            DECLARE @DOMICILE [VARCHAR](12)
            DECLARE @COSTCTCODE [VARCHAR](12)
            DECLARE @DEPTCODE [VARCHAR](12)
            DECLARE @ACTIVCODE [VARCHAR](12)
            DECLARE @ACTIVECODE [CHAR](1)
            DECLARE @DIVISIONCD [VARCHAR](12)
            DECLARE @UNITTYPE [VARCHAR](12)
            DECLARE @SUBTYPE [VARCHAR](12)
            DECLARE @REASONGRPCODE [VARCHAR](12)
            DECLARE @STATUS [VARCHAR](12)
            DECLARE @ORDERTYPE [VARCHAR](12)
            DECLARE @TRANSID [INTEGER]
            DECLARE @LOGID [INTEGER]
            DECLARE @ACCOUNTID [VARCHAR](24)
            DECLARE @TRAN_TYPE [CHAR](1)
            DECLARE @ACCTSTRUCTURE [VARCHAR](75)
            DECLARE @MINACCTTRANSID [INTEGER]
            DECLARE @MAXACCTTRANSID [INTEGER]
            DECLARE @INV [INTEGER]
            DECLARE @LINESTATUS [VARCHAR](12)
            DECLARE @LOG_ID [INTEGER]
            DECLARE @TEMP_ORDER_TRANS_DET TABLE
                    (
                     [ACCTTRANSID] [INTEGER] IDENTITY(1, 1)
                                             NOT NULL
                    ,[RULESID] [INTEGER] NOT NULL
                    ,[ORDERID] [INTEGER] NOT NULL
                    ,[ORDERTYPE] [VARCHAR](12) NULL
                    ,[SECTION] [INTEGER] NOT NULL
                    ,[LINEID] [INTEGER] NOT NULL
                    ,[REASONGRP] [VARCHAR](12) NULL
                    ,[LINETYPE] [VARCHAR](12) NULL
                    ,[ITEMID] [INTEGER] NULL
                    ,[CHGCATEG] [VARCHAR](12) NULL
                    ,[VENDORLINE] [VARCHAR](12) NOT NULL
                    ,[TRAN_TYPE] [VARCHAR](12) NULL
                    ,[ACCOUNTID] [VARCHAR](24) NOT NULL
                    ,[RULE_ACTIVE] [INTEGER] NOT NULL
                    ,[ERROR_CODE] [INTEGER] NULL
                    ,[BINID] [VARCHAR](12) NULL
                    ,[ADJCOST] [NUMERIC](15, 6) NULL
                    ,[QTYREQD] [NUMERIC](15, 6) NULL
                    ,
-- [PINVITEMID]  [INTEGER]    NULL,
                     [RULE_LEVEL] [SMALLINT] NULL
                    ,[ACCTSTRUCTID] [INT] NULL
                    ,[ACCTSTRUCTURE] [VARCHAR](75) NULL
                    ,[ACCTSTRUCT_RULE_LEVEL] [SMALLINT] NULL
                    ,PRIMARY KEY CLUSTERED ( [ACCTTRANSID] )
                    )

            SET @SECTION = 1
            SET @LINETYPE = 'PART'
            SET @VENDORCHG = 'N'
            SET @ERROR = 0
            SET @INV = 1
            SET @ORDERTYPE = 'INVENTRY ADJ'
            PRINT '>>>>SP_ACCTTRANS_INV_CREATE'
-- Use the PhysINV Date
            SELECT  @DATE = [INVDATE]
            FROM    [dbo].[PHYSINV] WITH ( NOLOCK )
            WHERE   [PHYSINVNO] = @ORDERID

            INSERT  INTO @TEMP_ORDER_TRANS_DET
                    SELECT  TDO.[RULESID]
                           ,TDO.[ORDERID]
                           ,TDO.[ORDERTYPE]
                           ,TDO.[SECTION]
                           ,OL.[PINVITEMID] AS [LINEID]
                           ,TDO.[REASONGRP]
                           ,TDO.[LINETYPE]
                           ,TDO.[ITEMID]
                           ,TDO.[CHGCATEG]
                           ,TDO.[VENDORLINE]
                           ,TDO.[TRAN_TYPE]
                           ,TDO.[ACCOUNTID]
                           ,TDO.[RULE_ACTIVE]
                           ,TDO.[ERROR_CODE]
                           ,OL.[BINID]
                           ,OL.[ADJCOST]
                           ,( OL.[ACTUAL] - OL.[EXPECTED] ) AS QTYREQD
                           ,
--  OL.[PINVITEMID],
                            TDO.[RULE_LEVEL]
                           ,TDO.[ACCTSTRUCTID]
                           ,TDO.[ACCTSTRUCTURE]
                           ,TDO.[ACCTSTRUCT_RULE_LEVEL]
                    FROM    [dbo].[TMT_DISB_ORDER](@ORDERID, @ORDERTYPE, @SECTION) TDO
                    LEFT OUTER JOIN [PINVITEM] OL WITH ( NOLOCK )
                    ON      TDO.[ORDERID] = OL.[PHYSINVNO]
                            AND TDO.[ITEMID] = OL.[ITEMID]
                    WHERE   OL.[PHYSINVNO] = @ORDERID
                            AND TDO.[ITEMID] IN ( SELECT  [ITEMID]
                                                  FROM    [dbo].[ITEM] WITH ( NOLOCK )
                                                  WHERE   [SHOPID] = @SHOPID )
                            AND ABS(OL.[EXPECTED] - OL.[ACTUAL]) > .000001
                            AND OL.[ADJCOST] <> 0.00
                    ORDER BY TDO.[RULE_LEVEL]
                           ,TDO.[ORDERID]
                           ,TDO.[TRAN_TYPE]
                           
                           
PRINT 'pOST SELECT '                           

            SELECT  @MINACCTTRANSID = ISNULL(MIN([ACCTTRANSID]), 0)
            FROM    @TEMP_ORDER_TRANS_DET
            SELECT  @MAXACCTTRANSID = [dbo].[TMT_INCREMENT](ISNULL(MAX([ACCTTRANSID]), 0))
            FROM    @TEMP_ORDER_TRANS_DET

PRINT 'BEFORE LOOP'


            WHILE @MINACCTTRANSID < @MAXACCTTRANSID 
                  BEGIN
                        SET @TRANSID = NULL
                        SELECT  @SECTION = [SECTION]
                               ,@LINEID = [LINEID]
                               ,
--  @VENDORCHG = [VENDORCHG],
                                @LINETYPE = [LINETYPE]
                               ,
-- @LINESTATUS = [LINESTATUS],
--  @HOURS = [HOURS],
                                @QTYREQD = [QTYREQD]
                               ,
-- @AMOUNT = [LINETOTAL],
                                @ITEMID = [ITEMID]
                               ,
-- @SHOPID = [SHOPID],
-- @DATE  = [CHGDATE],
                                @CHGCATEG = [CHGCATEG]
                               ,@ACCOUNTID = [ACCOUNTID]
                               ,@TRAN_TYPE = [TRAN_TYPE]
                               ,@ACCTSTRUCTURE = [ACCTSTRUCTURE]
                        FROM    @TEMP_ORDER_TRANS_DET
                        WHERE   [ACCTTRANSID] = @MINACCTTRANSID

                        SELECT  @CHGCATEG = [ITEMTYPE]
                        FROM    [dbo].[ITEM] (NOLOCK)
                        WHERE   [ITEMID] = @ITEMID

PRINT 'START TMT_ACCTTRANS_VALIDATE'
         

                        SELECT  @UNITID = [UNITID]
                               ,@DOMICILE = [DOMICILE]
                               ,@COSTCTCODE = [COSTCTCODE]
                               ,@DEPTCODE = [DEPTCODE]
                               ,@ACTIVCODE = [ACTIVCODE]
                               ,@ACTIVECODE = [ACTIVECODE]
                               ,@DIVISIONCD = [DIVISIONCD]
                               ,@UNITTYPE = [UNITTYPE]
                               ,@SUBTYPE = [SUBTYPE]
                               ,@REASONGRPCODE = [REASONGRPCODE]
                               ,@STATUS = [STATUS]
                               ,@ORDERTYPE = [ORDERTYPE]
                               ,@ERROR = [ERROR]
                        FROM    [dbo].[TMT_ACCTTRANS_VALIDATE](@ORDERID, @SECTION, @LINEID, @INV, @LINETYPE)

                        IF @ERROR <> 720 
                           BEGIN
                                 SET @ERROR = 0
                           END

                        IF @ERROR <> 0 
                           BEGIN
                                 SET @ERROR = 0
                                 GOTO THEEXIT
                           END

                        SELECT  @TRANSID = [TRANSID]
                        FROM    [dbo].[ACCTTRAN] WITH ( NOLOCK )
                        WHERE   ( ( [ORDERID] = @ORDERID )
                                  AND ( [LINEID] = @LINEID )
                                  AND ( [ORDERTYPE] = @ORDERTYPE )
                                )

                        IF ( ISNULL(@TRANSID, -1) = -1 )
                           AND ( ISNULL(@ACCOUNTID, '') <> '' ) 
                           BEGIN
                                 EXEC [dbo].[USP_ACCTTRAN_INS] @TRANSID OUTPUT, @DATE, @ORDERID, NULL, @SECTION, @LINEID, @ORDERTYPE                                 
                                 
                           END

                        IF ISNULL(@TRANSID, -1) <> -1 
                           BEGIN
                                 IF NOT EXISTS ( SELECT [TRANSID]
                                                 FROM   [dbo].[ATRANDET]
                                                 WHERE  [TRANSID] = @TRANSID
                                                        AND ISNULL([ACCOUNTID], '') = ISNULL(@ACCOUNTID, '')
                                                        AND [TRNSACTTYPE] = @TRAN_TYPE ) 
                                    BEGIN
                                          IF ISNULL(@ACCOUNTID, '') <> '' 
                                             BEGIN
                                                   EXEC [dbo].[USP_ATRANDET_INS] @TRANSID, @ACCOUNTID, @TRAN_TYPE, NULL, @ACCTSTRUCTURE
                                             END
                                    END
                           END

                        IF @ERROR <> 0 
                           BEGIN
                                 SET @ERROR = 0
                                 GOTO THENEXT
                           END

                        THENEXT:
                        SET @MINACCTTRANSID = [dbo].[TMT_INCREMENT](@MINACCTTRANSID)
                  END

--add for McLeod export
--if real-time accounting export by order
            IF EXISTS ( SELECT  I.[INTEGRATIONID]
                        FROM    [dbo].[INTEGRATION] I WITH ( NOLOCK )
                        JOIN    [dbo].[INTEGRATION_CONF] IC WITH ( NOLOCK )
                        ON      IC.[INTEGRATIONID] = I.[INTEGRATIONID]
                        WHERE   I.[INTNAME] = 'MCLEOD'
                                AND IC.[INTSECTION] = 'ACCOUNTINGEXPORT'
                                AND IC.[INTKEY] = 'LIVEEXPORT'
                                AND IC.[INTVALUE] = 'T' ) 
                      AND (SELECT COUNT(1) FROM dbo.ACCTTRAN 
                           WHERE ORDERID = @ORDERID  AND [ORDERTYPE] = 'INVENTRY ADJ' AND POSTED IS NULL)> 0             
               EXEC [dbo].[USP_EXPORT_ORDER_TRANSACTIONS] @LOG_ID OUTPUT, @ERROR OUTPUT, @ORDERID, 'INVENTRY ADJ', NULL                                
                               
            GOTO THEEXIT

            THEEXIT:

            PRINT '<<<<SP_ACCTTRANS_INV_CREATE'
      END
GO
