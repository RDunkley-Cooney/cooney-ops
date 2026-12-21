----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 04/5/2015 RA PTS 87962 - Multi-currency support
--- CHANGED 6/11/2012  MB PCR:8082
--- CHANGED 5/30/2012  MB PCR:8082
--- CHANGED 5/21/2012  MB PCR:8082
--- CHANGED 2/2/2012 MB (PCR: 8005)
---  CHANGED 8/17/2011 MB (PCR: XXXX)
---  CHANGED 10/25/2010  MB
---  CHANGED 02/07/2008 MB
---  CREATED 09/11/2007  CS
----------------------------------
CREATE PROCEDURE [dbo].[USP_POINVOIC_INS]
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
      @SETTLMNTTYPE [VARCHAR](12) = NULL ,
      @EMPDRVID [INTEGER] = NULL ,
      @CURRENCYUOM_ID [INTEGER] = NULL             
       
    )
AS 
    BEGIN
        PRINT '[USP_POINVOIC_INS]'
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
        SET @AMTBILLED = ISNULL(@AMTBILLED, 0.00)
        SET @AMTPAID = ISNULL(@AMTPAID, 0.00)
        SET @DISCPCT = ISNULL(@DISCPCT, 0.00)
        SET @MODIFIEDBY = UPPER([dbo].[TMT_RIPOUTQUOTES](ISNULL(@MODIFIEDBY,
                                                              SUSER_SNAME())))
        SET @CHECKNO = [dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](@CHECKNO))
        SET @DESCRIP = [dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](@DESCRIP))
        SET @DISCTAKEN = ISNULL(@DISCTAKEN, @NO)
        SET @COMMENTS = [dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](@COMMENTS))
        SET @PACKLISTNO = [dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](@PACKLISTNO))
        SET @REMITVENDORID = [dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](@REMITVENDORID))
        SET @EMPDRVID = NULLIF(NULLIF(@EMPDRVID, -1), 0)
             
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
                


        INSERT  INTO [DBO].[POINVOIC]
                ( [ORDERID] ,
                  [INVOICENO] ,
                  [INVDATE] ,
                  [AMTBILLED] ,
                  [AMTPAID] ,
                  [CHECKNO] ,
                  [PAYDATE] ,
                  [DESCRIP] ,
                  [DISCPCT] ,
                  [DISCTAKEN] ,
                  [MODIFIED] ,
                  [MODIFIEDBY] ,
                  [COMMENTS] ,
                  [PACKLISTNO] ,
                  [REMITVENDORID] ,
                  [PAYMETHOD] ,
                  [SETTLEMENTSTYPE_TMTCODEID] ,
                  [EMPDRVID] ,
                  [CURRENCYUOM_ID] 
                    
                )
        VALUES  ( @ORDERID ,
                  @INVOICENO ,
                  @INVDATE ,
                  @AMTBILLED ,
                  @AMTPAID ,
                  @CHECKNO ,
                  @PAYDATE ,
                  @DESCRIP ,
                  @DISCPCT ,
                  @DISCTAKEN ,
                  @MODIFIED ,
                  @MODIFIEDBY ,
                  @COMMENTS ,
                  @PACKLISTNO ,
                  @REMITVENDORID ,
                  @PAYMETHOD ,
                  @SETTLEMENTSTYPE_TMTCODEID ,
                  @EMPDRVID ,
                  @CURRENCYUOM_ID
                    
                )
        SET @POINVOICID = IDENT_CURRENT('POINVOIC')
      
        IF ( SELECT ISNULL([dbo].[TMT_GLOBALS_GLBVALUE]('C', 'TMT',
                                                        'MULTICURRENC'), @NO)
           ) = @YES 
            BEGIN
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
