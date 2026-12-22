----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 04/5/2015 RA PTS 87962 - Multi-currency support
--- CHANGED 7/26/2012  MB PCR:8082
--- CHANGED 6/11/2012  MB PCR:8082
--- CHANGED 5/30/2012  MB PCR:8082
---  CHANGED 5/21/2012  MB PCR:8082
---  CHANGED 2/2/2012 MB (PCR: 8005)
---  CHANGED 8/17/2011 MB (PCR: XXXX)
---  CHNAGED 11/12/2010 MB PCR:
---  CHANGED 10/25/2010  MB
---  CHANGED 02/07/2008 MB
---  CREATED 09/11/2007  CS
----------------------------------
CREATE PROCEDURE [dbo].[USP_POINVOIC_UPD]
    (
      @ORDERID [INTEGER] ,
      @INVOICENO [VARCHAR](24) = NULL ,
      @INVDATE [DATETIME] ,
      @AMTBILLED [NUMERIC](15, 6) = NULL ,
      @AMTPAID [NUMERIC](15, 6) = NULL ,
      @CHECKNO [CHAR](24) = NULL ,
      @PAYDATE [DATETIME] = NULL ,
      @DESCRIP [VARCHAR](60) = NULL ,
      @DISCPCT [NUMERIC](15, 6) = NULL ,
      @DISCTAKEN [CHAR](1) = NULL ,
      @COMMENTS [VARCHAR](MAX) = NULL ,
      @PACKLISTNO [VARCHAR](12) = NULL ,
      @REMITVENDORID [VARCHAR](12) = NULL ,
      @PAYMETHOD [VARCHAR](12) = NULL ,
      @MODIFIEDBY [VARCHAR](40) = NULL ,
      @AMOUNTPAIDUPDATE [CHAR](1) = NULL ,
      @SETTLMNTTYPE [VARCHAR](12) = NULL ,
      @EMPDRVID [INTEGER] = NULL ,
      @OLD_MODIFIED [SMALLDATETIME] = NULL ,
      @CURRENCYUOM_ID [INTEGER] = NULL 
       
      
    )
AS 
    BEGIN
        DECLARE @ERRORID [INTEGER]
        DECLARE @MODIFIED [SMALLDATETIME]
        DECLARE @SETTLEMENTSTYPE_TMTCODEID [INTEGER] 
        DECLARE @BLANK [CHAR](1)
        DECLARE @YES [CHAR](1)
        DECLARE @NO [CHAR](1)
        DECLARE @DATE [SMALLDATETIME] 
        DECLARE @POINVOICCURRENCYID [INTEGER]
        DECLARE @POINVOICID [INTEGER]           
        SET @BLANK = CHAR(32)
        SET @YES = CHAR(89)
        SET @NO = CHAR(78)
        SET @ERRORID = 0
        SET @MODIFIED = GETDATE()
        SET @INVOICENO = UPPER([dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](@INVOICENO)))
        SET @PAYMETHOD = UPPER([dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](@PAYMETHOD)))
        SET @MODIFIEDBY = UPPER([dbo].[TMT_RIPOUTQUOTES](ISNULL(@MODIFIEDBY,
                                                              SUSER_SNAME())))
        SET @CHECKNO = [dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](@CHECKNO))
        SET @DESCRIP = [dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](@DESCRIP))
        SET @DISCTAKEN = ISNULL(@DISCTAKEN, @NO)
        SET @COMMENTS = [dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](@COMMENTS))
        SET @PACKLISTNO = [dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](@PACKLISTNO))
        SET @REMITVENDORID = [dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](@REMITVENDORID))
        SET @AMOUNTPAIDUPDATE = ISNULL(@AMOUNTPAIDUPDATE, @NO)
        SET @EMPDRVID = NULLIF(NULLIF(@EMPDRVID, -1), 0)
             

        IF @AMOUNTPAIDUPDATE = @YES 
            BEGIN
                SELECT  @AMTPAID = ISNULL(@AMTPAID, [AMTPAID]) ,
                        @CHECKNO = ISNULL(@CHECKNO, [CHECKNO]) ,
                        @PAYDATE = ISNULL(@PAYDATE, [PAYDATE]) ,
                        @COMMENTS = ISNULL(@COMMENTS,
                                           CAST([COMMENTS] AS VARCHAR(MAX))) ,
                        @PAYMETHOD = ISNULL(@PAYMETHOD, [PAYMETHOD]) ,
                        @INVDATE = ISNULL(@INVDATE, [INVDATE]) ,
                        @AMTBILLED = ISNULL(@AMTBILLED, [AMTBILLED]) ,
                        @DESCRIP = ISNULL(@DESCRIP, [DESCRIP]) ,
                        @DISCPCT = ISNULL(@DISCPCT, [DISCPCT]) ,
                        @DISCTAKEN = ISNULL(@DISCTAKEN, [DISCTAKEN]) ,
                        @PACKLISTNO = ISNULL(@PACKLISTNO, [PACKLISTNO]) ,
                        @REMITVENDORID = ISNULL(@REMITVENDORID,
                                                [REMITVENDORID])
                FROM    [DBO].[POINVOIC]
                WHERE   [ORDERID] = @ORDERID
                        AND [INVOICENO] = @INVOICENO

            END

        SET @AMTBILLED = ISNULL(@AMTBILLED, 0.00)
        SET @AMTPAID = ISNULL(@AMTPAID, 0.00)
        SET @DISCPCT = ISNULL(@DISCPCT, 0.00)



        IF ( ( SELECT   COUNT(1)
               FROM     ORDERS WITH ( NOLOCK )
               WHERE    ORDERTYPE = 'PURCHASE'
                        AND ORDERID = @ORDERID
             ) = 0 ) 
            BEGIN
                SELECT  @ERRORID = 539 -- NOT FOUND IN ORDERS
                GOTO THEEXIT
            END


        IF ISNULL(@REMITVENDORID, @BLANK) <> @BLANK 
            BEGIN
                IF ( SELECT COUNT([VENDORID])
                     FROM   [dbo].[VENDORS]
                     WHERE  [VENDORID] = @REMITVENDORID
                   ) > 0 
                    BEGIN
                        UPDATE  [dbo].[VENDORS]
                        SET     [ACTIVECODE] = @YES
                        WHERE   [VENDORID] = @REMITVENDORID
                    END
                ELSE 
                    BEGIN
                        SET @ERRORID = 530-- VENDORID NOT FOUND IN VENDORS
                        GOTO THEEXIT
                    END
            END


        IF ISNULL(@PAYMETHOD, @BLANK) <> @BLANK 
            BEGIN
                IF [dbo].[TMT_CDKEYTYP_ISVALID]('PAYMETHOD', @PAYMETHOD) = 0 
                    BEGIN
                        SELECT  @ERRORID = 526 -- ''PAYMETHOD NOT FOUND IN TMTTABLE''
                        GOTO THEEXIT
                    END
            END


        IF ISNULL(@PAYMETHOD, @BLANK) <> @BLANK 
            BEGIN
                IF [dbo].[TMT_CDKEYTYP_ISVALID]('PAYMETHOD', @PAYMETHOD) = 0 
                    BEGIN
                        SELECT  @ERRORID = 526 -- ''PAYMETHOD NOT FOUND IN TMTTABLE''
                        GOTO THEEXIT
                    END
            END



        IF ISNULL(@SETTLEMENTSTYPE_TMTCODEID, -1) = -1
            AND ISNULL(@SETTLMNTTYPE, @BLANK) <> @BLANK 
            BEGIN
                IF [dbo].[TMT_CDKEYTYP_ISVALID]('SETTLMNTTYPE', @SETTLMNTTYPE) = 0 
                    BEGIN
                        SELECT  @ERRORID = 649 -- ''SETTLMNTTYPE NOT FOUND IN TMTTABLE''
                        GOTO THEEXIT
                    END                
                
                
                SELECT  @SETTLEMENTSTYPE_TMTCODEID = [TMTCODEID]
                FROM    [dbo].[TMTCODES] AS T WITH ( NOLOCK )
                WHERE   T.[CODEKEY] = 'SETTLMNTTYPE'
                        AND T.[CODE] = @SETTLMNTTYPE
              	   
            END
        ELSE 
            IF ISNULL(@SETTLMNTTYPE, @BLANK) = @BLANK 
                BEGIN
                    SET @SETTLEMENTSTYPE_TMTCODEID = NULL
                END 





        IF @AMOUNTPAIDUPDATE = @NO 
            BEGIN
                UPDATE  [DBO].[POINVOIC]
                SET     [COMMENTS] = @COMMENTS ,
                        [MODIFIEDBY] = @MODIFIEDBY ,
                        [MODIFIED] = @MODIFIED
                WHERE   [ORDERID] = @ORDERID
                        AND [INVOICENO] = @INVOICENO
            END



        IF ( ISNULL(@OLD_MODIFIED, '01/02/1901') <> '01/02/1901' ) 
            BEGIN
                UPDATE  [dbo].[POINVOIC]
                SET     [ORDERID] = @ORDERID ,
                        [INVOICENO] = @INVOICENO ,
                        [INVDATE] = @INVDATE ,
                        [AMTBILLED] = @AMTBILLED ,
                        [AMTPAID] = @AMTPAID ,
                        [CHECKNO] = @CHECKNO ,
                        [PAYDATE] = @PAYDATE ,
                        [DESCRIP] = @DESCRIP ,
                        [DISCPCT] = @DISCPCT ,
                        [DISCTAKEN] = @DISCTAKEN ,
                        [REMITVENDORID] = @REMITVENDORID ,
                        [COMMENTS] = @COMMENTS ,
                        [MODIFIED] = @MODIFIED ,
                        [MODIFIEDBY] = @MODIFIEDBY ,
                        [PACKLISTNO] = @PACKLISTNO ,
                        [PAYMETHOD] = @PAYMETHOD ,
                        [SETTLEMENTSTYPE_TMTCODEID] = @SETTLEMENTSTYPE_TMTCODEID ,
                        [EMPDRVID] = @EMPDRVID ,
                        [CURRENCYUOM_ID] = @CURRENCYUOM_ID
                WHERE   [ORDERID] = @ORDERID
                        AND [INVOICENO] = @INVOICENO
                        AND [MODIFIED] = @OLD_MODIFIED
            END
        ELSE 
            BEGIN
                UPDATE  [dbo].[POINVOIC]
                SET     [ORDERID] = @ORDERID ,
                        [INVOICENO] = @INVOICENO ,
                        [INVDATE] = @INVDATE ,
                        [AMTBILLED] = @AMTBILLED ,
                        [AMTPAID] = @AMTPAID ,
                        [CHECKNO] = @CHECKNO ,
                        [PAYDATE] = @PAYDATE ,
                        [DESCRIP] = @DESCRIP ,
                        [DISCPCT] = @DISCPCT ,
                        [DISCTAKEN] = @DISCTAKEN ,
                        [REMITVENDORID] = @REMITVENDORID ,
                        [COMMENTS] = @COMMENTS ,
                        [MODIFIED] = @MODIFIED ,
                        [MODIFIEDBY] = @MODIFIEDBY ,
                        [PACKLISTNO] = @PACKLISTNO ,
                        [PAYMETHOD] = @PAYMETHOD ,
                        [SETTLEMENTSTYPE_TMTCODEID] = @SETTLEMENTSTYPE_TMTCODEID ,
                        [EMPDRVID] = @EMPDRVID ,
                        [CURRENCYUOM_ID] = @CURRENCYUOM_ID
                WHERE   [ORDERID] = @ORDERID
                        AND [INVOICENO] = @INVOICENO
            END
        SET @POINVOICID = IDENT_CURRENT('POINVOIC')
        IF ( SELECT ISNULL([dbo].[TMT_GLOBALS_GLBVALUE]('C', 'TMT',
                                                        'MULTICURRENC'), @NO)
           ) = @YES 
            BEGIN
SELECT @POINVOICID              
                IF ISNULL(@INVDATE, '') = '' 
                    SET @DATE = GETDATE()
                ELSE 
                    SET @DATE = @INVDATE
                EXECUTE [dbo].[USP_POINVOICCURRENCY_CREATE] @POINVOICCURRENCYID OUTPUT,
                    @POINVOICID, @CURRENCYUOM_ID, @AMTBILLED, @AMTPAID, @DATE
            END 



        THEEXIT:
    END
GO
