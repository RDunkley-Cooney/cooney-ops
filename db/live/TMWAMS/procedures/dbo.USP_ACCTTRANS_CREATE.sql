----------------------------------
--- TMT AMS from TMWSYSTEMS
--- Changed 01/18/2015 RA PTS : 86148 Added check for new global : 'CUSTACCTDISB', which if Y then call custom USP called
---								USP_ACCOUNTING_RULES_CUSTOM_AR_GET - for overriding AR accounts
---								USP_ACCOUNTING_RULES_CUSTOM_GET - for overriding non AR accounts
--- Updated 11/27/2014 SR 9790  Calls USP_ACCOUNTING_RULES_CUSTOM_AR_GET for AR 
---								Calls USP_ACCOUNTING_RULES_CUSTOM_GET for non AR
--- Changed 09/14/2014  RA : PCR 9790 - Calls custom USP for account
--- CHANGED 08/31/2010  MB : PCR 7097
--- CHANGED 06/10/2009  MB
--- CHANGED 04/28/2009  JA
--- CHANGED 04/18/2008  JA
--- CHANGED 03/21/2008  MB
--- CHANGED 03/20/2008  JA
--- CHANGED 03/20/2008  JA
--- CHANGED 02/07/2008  MB
--- CHANGED 04/18/2007  MB
--- CHANGED 09/20/2006  JA
--- Changed 04/17/2006  JA
--- Created 02/15/2006  JA
----------------------------------
CREATE PROCEDURE [dbo].[USP_ACCTTRANS_CREATE]
    (
      @ERRORID [INTEGER] OUTPUT ,
      @ORDERID [INTEGER] ,
      @SECTION [INTEGER] = NULL ,
      @LINEID [INTEGER] = NULL ,
      @MODIFIEDBY [VARCHAR](40) = NULL
    )
AS 
    BEGIN
        DECLARE @VENDORCHG [CHAR](1)
        DECLARE @LINETYPE [VARCHAR](12)
        DECLARE @HOURS [NUMERIC](15, 6)
        DECLARE @QTYREQD [NUMERIC](15, 6)
        DECLARE @DATE [DATETIME]
        DECLARE @AMOUNT [NUMERIC](15, 6)
        DECLARE @SHOPID [VARCHAR](12)
        DECLARE @CHGCATEG [VARCHAR](12)
        DECLARE @LINESTATUS [VARCHAR](12)
        DECLARE @ORDERTYPE [VARCHAR](12)
        DECLARE @REQSHOPID [CHAR](1)
        DECLARE @COSTCTCODE [VARCHAR](12)
        DECLARE @DOMICILE [VARCHAR](12)
        DECLARE @INV [SMALLINT]
        DECLARE @STATUS [VARCHAR](12)
        DECLARE @UNITID [VARCHAR](12)
        DECLARE @DEPTCODE [VARCHAR](12)
        DECLARE @ACTIVCODE [VARCHAR](12)
        DECLARE @ACTIVECODE [CHAR](1)
        DECLARE @POGLPROMPT [CHAR](1)
        DECLARE @LINEACCTTYPE [VARCHAR](12)
        DECLARE @DIVISIONCD [VARCHAR](12)
        DECLARE @SUBTYPE [VARCHAR](12)
        DECLARE @UNITTYPE [VARCHAR](12)
        DECLARE @REASONGRPCODE [VARCHAR](12)
        DECLARE @TRANSID [INTEGER]
        DECLARE @SECTION_PARAM [INTEGER]
        DECLARE @LOGID [INTEGER]
        DECLARE @ACCOUNTID [VARCHAR](24)
        DECLARE @TRAN_TYPE [CHAR](1)
        DECLARE @ACCTSTRUCTURE [VARCHAR](75)
        DECLARE @MINACCTTRANSID [INTEGER]
        DECLARE @MAXACCTTRANSID [INTEGER]
        DECLARE @ITEMID [INTEGER]
        DECLARE @TMPERROR [INTEGER]
        DECLARE @CUSTARRULES [CHAR](1)
        DECLARE @TEMP_ORDER_TRANS_DET TABLE
            (
              [ACCTTRANSID] INTEGER IDENTITY(1, 1)
                                    NOT NULL ,
              [RULESID] [INTEGER] NOT NULL ,
              [ORDERID] [INTEGER] NOT NULL ,
              [ORDERTYPE] [VARCHAR](12) NULL ,
              [SECTION] [INTEGER] NULL ,
              [LINEID] [INTEGER] NULL ,
              [REASONGRP] [VARCHAR](12) NULL ,
              [LINETYPE] [VARCHAR](12) NULL ,
              [ITEMID] [INTEGER] NULL ,
              [CHGCATEG] [VARCHAR](12) NULL ,
              [VENDORLINE] [VARCHAR](12) NOT NULL ,
              [TRAN_TYPE] [VARCHAR](12) NULL ,
              [ACCOUNTID] [VARCHAR](24) NOT NULL ,
              [RULE_ACTIVE] [INTEGER] NOT NULL ,
              [ERROR_CODE] [INTEGER] NULL ,
              [LINESTATUS] [VARCHAR](12) NULL ,
              [HOURS] [NUMERIC](15, 6) NULL ,
              [QTYREQD] [NUMERIC](15, 6) NULL ,
              [LINETOTAL] [NUMERIC](15, 6) NULL ,
              [SHOPID] [VARCHAR](12) NULL ,
              [CHGDATE] [DATETIME] NULL ,
              [RULE_LEVEL] [SMALLINT] NULL ,
              [ACCTSTRUCTID] [INT] NULL ,
              [ACCTSTRUCTURE] [VARCHAR](75) NULL ,
              [ACCTSTRUCT_RULE_LEVEL] [SMALLINT] NULL
            )
        SET @INV = 0
        SET @SECTION_PARAM = @SECTION
        SET @ERRORID = 0
        SET @LINEID = NULLIF(@LINEID, 0)
        SET @SECTION = NULLIF(@SECTION, 0)
        SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SUSER_SNAME())
--PRINT '>>>>SP_ACCTTRANS_CREATE'
        SET NOCOUNT ON

        IF NOT EXISTS ( SELECT  [LINEID]
                        FROM    [dbo].[ORDERLN] (NOLOCK)
                        WHERE   ORDERID = @ORDERID ) 
            BEGIN
                PRINT 'NO LINEID'
                GOTO THEEXIT
            END


        IF NOT EXISTS ( SELECT  [SECTION]
                        FROM    [dbo].[ORDERSEC] (NOLOCK)
                        WHERE   ORDERID = @ORDERID ) 
            BEGIN
                PRINT 'NO SECTION ID'
                GOTO THEEXIT
            END

--get ordertype
        SELECT  @ORDERTYPE = LTRIM(RTRIM([ORDERTYPE])) ,
                @STATUS = [STATUS]
        FROM    [dbo].[ORDERS] (NOLOCK)
        WHERE   ORDERID = @ORDERID

        IF ( ISNULL(@STATUS, 'OPEN') <> 'CLOSED' )
            AND ( @ORDERTYPE <> 'PURCHASE' ) 
            BEGIN
                PRINT 'STATUS NOT CLOSED'
                GOTO THEEXIT
            END

        INSERT  INTO @TEMP_ORDER_TRANS_DET
                SELECT  TDO.[RULESID] ,
                        TDO.[ORDERID] ,
                        TDO.[ORDERTYPE] ,
                        TDO.[SECTION] ,
                        TDO.[LINEID] ,
                        TDO.[REASONGRP] ,
                        TDO.[LINETYPE] ,
                        TDO.[ITEMID] ,
                        TDO.[CHGCATEG] ,
                        TDO.[VENDORLINE] ,
                        TDO.[TRAN_TYPE] ,
                        TDO.[ACCOUNTID] ,
                        TDO.[RULE_ACTIVE] ,
                        TDO.[ERROR_CODE] ,
                        OL.[LINESTATUS] ,
                        OL.[HOURS] ,
                        OL.[QTYREQD] ,
                        OL.[LINETOTAL] ,
                        OL.[SHOPID] ,
                        OL.[CHGDATE] ,
                        TDO.[RULE_LEVEL] ,
                        TDO.[ACCTSTRUCTID] ,
                        TDO.[ACCTSTRUCTURE] ,
                        TDO.[ACCTSTRUCT_RULE_LEVEL]
                FROM    [dbo].[TMT_DISB_ORDER](@ORDERID, @ORDERTYPE, @SECTION) TDO
                        LEFT OUTER JOIN [ORDERLN] OL ( NOLOCK ) ON TDO.[ORDERID] = OL.[ORDERID]
                                                              AND TDO.[SECTION] = OL.[SECTION]
                                                              AND TDO.[LINEID] = OL.[LINEID]
                ORDER BY TDO.[ORDERID] ,
                        TDO.[SECTION] ,
                        TDO.[LINEID] ,
                        TDO.[RULE_LEVEL] ,
                        TDO.[TRAN_TYPE] DESC

--process all lines in order
        SELECT  @MINACCTTRANSID = ISNULL(MIN([ACCTTRANSID]), 1)
        FROM    @TEMP_ORDER_TRANS_DET
        SELECT  @MAXACCTTRANSID = [dbo].[TMT_INCREMENT](ISNULL(MAX([ACCTTRANSID]),
                                                              1))
        FROM    @TEMP_ORDER_TRANS_DET

        WHILE @MINACCTTRANSID < @MAXACCTTRANSID 
            BEGIN
                SET @TRANSID = NULL
                SELECT  @SECTION = [SECTION] ,
                        @LINEID = [LINEID] ,
--  @VENDORCHG = [VENDORCHG],
                        @LINETYPE = [LINETYPE] ,
                        @LINESTATUS = [LINESTATUS] ,
                        @HOURS = [HOURS] ,
                        @QTYREQD = [QTYREQD] ,
                        @AMOUNT = [LINETOTAL] ,
                        @ITEMID = [ITEMID] ,
                        @SHOPID = [SHOPID] ,
                        @DATE = [CHGDATE] ,
                        @CHGCATEG = [CHGCATEG] ,
                        @ACCOUNTID = [ACCOUNTID] ,
                        @TRAN_TYPE = [TRAN_TYPE] ,
                        @ACCTSTRUCTURE = [ACCTSTRUCTURE]
                FROM    @TEMP_ORDER_TRANS_DET
                WHERE   [ACCTTRANSID] = @MINACCTTRANSID

                IF @AMOUNT = 0 -- IF LINE TOTAL IS 0 THEN GO TO NEXT RECORD-- PCR: 2905
                    BEGIN
                        SET @ERRORID = 0
                        GOTO THENEXT
                    END

                IF ( ( UPPER(@LINETYPE) <> 'COMMENT' )
                     AND ( UPPER(@LINESTATUS) = 'CLOSED' )
                   ) 
                    BEGIN
                        SELECT  @UNITID = [UNITID] ,
                                @DOMICILE = [DOMICILE] ,
                                @COSTCTCODE = [COSTCTCODE] ,
                                @DEPTCODE = [DEPTCODE] ,
                                @ACTIVCODE = [ACTIVCODE] ,
                                @ACTIVECODE = [ACTIVECODE] ,
                                @DIVISIONCD = [DIVISIONCD] ,
                                @UNITTYPE = [UNITTYPE] ,
                                @SUBTYPE = [SUBTYPE] ,
                                @REASONGRPCODE = [REASONGRPCODE] ,
                                @STATUS = [STATUS] ,
                                @ORDERTYPE = [ORDERTYPE] ,
                                @ERRORID = [ERROR]
                        FROM    [dbo].[TMT_ACCTTRANS_VALIDATE](@ORDERID,
                                                              @SECTION,
                                                              @LINEID, @INV,
                                                              @LINESTATUS)


-- if POGLPROMPT is yes and
-- @ORDERTPE <> PURCHASE THEN EXIT
                        SELECT  @POGLPROMPT = ISNULL([dbo].[TMT_GLOBALS_GLBVALUE]('C',
                                                              'TMT',
                                                              'POGLPROMPT'),
                                                     'N')
                        IF ( @POGLPROMPT = 'Y' ) 
                            BEGIN
                                IF @ORDERTYPE <> 'PURCHASE' 
                                    BEGIN
                                        PRINT 'NOT A PURCHASE ORDER'
                                        SET @ERRORID = 0
                                        GOTO THEEND
                                    END
                            END

                        IF @ERRORID > 0 
                            BEGIN
                                PRINT 'SOME ERROR'
-- SET @ERROR = 0
                                GOTO THENEXT
                            END

                        IF @ERRORID <> 0 
                            BEGIN
                                IF @ERRORID = 780 
                                    BEGIN
                                        DELETE  FROM [ACCTTRAN]
                                        WHERE   [ORDERID] = @ORDERID
                                                AND [SECTION] = @SECTION
                                                AND [LINEID] = @LINEID
                                        SET @ERRORID = 0
                                        GOTO THENEXT
                                    END
                            END

                        SELECT  @TRANSID = [TRANSID]
                        FROM    [dbo].[ACCTTRAN] WITH ( NOLOCK )
                        WHERE   ( ( [ORDERID] = @ORDERID )
                                  AND ( [SECTION] = @SECTION )
                                  AND ( [LINEID] = @LINEID )
                                )

                        IF ISNULL(@TRANSID, -1) = -1 
                            BEGIN
                                EXEC [dbo].[SP_NEXT_GEN_ACCTTRAN_TRANSID] 1,
                                    @TRANSID OUTPUT
                                EXEC [dbo].[USP_ACCTTRAN_INS] @TRANSID, @DATE,
                                    @ORDERID, NULL, @SECTION, @LINEID,
                                    @ORDERTYPE, @MODIFIEDBY

                            END

                        IF ISNULL(@TRANSID, -1) <> -1 
                            BEGIN
                                IF NOT EXISTS ( SELECT  [TRANSID]
                                                FROM    [dbo].[ATRANDET] WITH ( NOLOCK )
                                                WHERE   [TRANSID] = @TRANSID
                                                        AND [ACCOUNTID] = @ACCOUNTID
                                                        AND [TRNSACTTYPE] = @TRAN_TYPE ) 
                                    BEGIN
                                        EXEC [dbo].[USP_ATRANDET_INS] @TRANSID,
                                            @ACCOUNTID, @TRAN_TYPE,
                                            @MODIFIEDBY, @ACCTSTRUCTURE
                                    END
                            END

/* {- Fields can be required or not. If required, a clause is added to the SQL
requiring an exact match. The required fields are set on the Accounting
Distribution Base Rule dialog. -}*/

                        IF @ERRORID <> 0 
                            BEGIN
                                IF @ERRORID = 780 
                                    BEGIN
                                        DELETE  FROM [ACCTTRAN]
                                        WHERE   [ORDERID] = @ORDERID
                                                AND [SECTION] = @SECTION
                                                AND [LINEID] = @LINEID
                                        SET @ERRORID = 0
                                        GOTO THENEXT
                                    END
                            END
                    END

                THENEXT:
                SET @MINACCTTRANSID = [dbo].[TMT_INCREMENT](@MINACCTTRANSID)
            END -- END WHILE
        THEEND:
--add accounting export for McLeod
--if order is closed
        IF ( SELECT [STATUS]
             FROM   [dbo].[ORDERS] (NOLOCK)
             WHERE  [ORDERID] = @ORDERID
           ) = 'CLOSED'
            OR
--also check for PO for partial receipt
            EXISTS ( SELECT [ORDERID]
                     FROM   [dbo].[ACCTTRAN] (NOLOCK)
                     WHERE  [ORDERTYPE] = 'PURCHASE'
                            AND [ORDERID] = @ORDERID
                            AND ISNULL([POSTED], '') = '' ) 
            BEGIN
                IF EXISTS ( SELECT  I.[INTEGRATIONID]
                            FROM    [dbo].[INTEGRATION] I ( NOLOCK )
                                    JOIN [dbo].[INTEGRATION_CONF] IC ( NOLOCK ) ON IC.[INTEGRATIONID] = I.INTEGRATIONID
                            WHERE   I.[INTNAME] = 'MCLEOD'
                                    AND IC.[INTSECTION] = 'ACCOUNTINGEXPORT'
                                    AND IC.[INTKEY] = 'LIVEEXPORT'
                                    AND IC.[INTVALUE] = 'T' ) 
                    BEGIN
                        EXEC [dbo].[USP_EXPORT_ORDER_TRANSACTIONS] @LOGID OUTPUT,
                            @TMPERROR OUTPUT, @ORDERID, NULL, --@ORDERTYPE
                            @SECTION_PARAM, --PO section or null
                            @MODIFIEDBY

                    END
            END
--PRINT '<<<<SP_ACCTTRANS_CREATE'
--PRINT ''
 -- Check for Custom Globals 
        SELECT  @CUSTARRULES = [dbo].[TMT_GLOBALS_GLBVALUE]('C', 'TMT',
                                                            'CUSTACCTDISB')
        IF @ORDERTYPE = 'INVOICE'
            AND ISNULL(@CUSTARRULES, 'N') = 'Y' 
            BEGIN
                EXECUTE dbo.USP_ACCOUNTING_RULES_CUSTOM_AR_GET @ORDERID,
                    'CUSTARRULES'
            END
        ELSE 
            IF @ORDERTYPE <> 'INVOICE'
                AND ISNULL(@CUSTARRULES, 'N') = 'Y' 
                BEGIN
                    EXECUTE dbo.USP_ACCOUNTING_RULES_CUSTOM_GET @ORDERID,
                        'CUSTRULES'
                END

        THEEXIT:
        IF @ERRORID < 0 
            BEGIN
                SET @ERRORID = 0
            END
        SET NOCOUNT OFF
    END
GO
