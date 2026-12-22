----------------------------------
---  TMT AMS from TMWSYSTEMS
---  CREATED 04/5/2015 RA PTS 87962
----------------------------------
CREATE PROCEDURE [dbo].[USP_POINVOICCURRENCY_CREATE]
    (
      @POINVOICCURRENCYID [INT] OUTPUT ,
      @POINVOICID [INT] ,
      @CURRENCYUOM_ID [INTEGER] ,
      @AMTBILLED [numeric](15, 6) ,
      @AMTPAID [numeric](15, 6),
      @DATE [SMALLDATETIME]  
    )
AS 
    BEGIN
        DECLARE @CURRENCYUOM_IDTO INT
        DECLARE @CURRENCYRATESID INT
        DECLARE @CONVERSIONRATE [numeric](15, 6) 
        DECLARE @MINTEMPID INT
        DECLARE @MAXTEMPID INT
        
        DECLARE @CURRENCYTYPES TABLE
            (
              [TEMPID] [INTEGER] IDENTITY(1, 1) ,
              [CURRENCYUOM_IDTO] [INTEGER]
            )

        INSERT  INTO @CURRENCYTYPES
                ( CURRENCYUOM_IDTO 
                )
                ( SELECT    UOM_ID
                  FROM      UOM (NOLOCK)
                  WHERE     CATEGORY = 'CURRENCY'
                            AND UOM_ID <> @CURRENCYUOM_ID
                )

        SELECT  @MINTEMPID = ISNULL(MIN([TEMPID]), 1)
        FROM    @CURRENCYTYPES
                        
        SELECT  @MAXTEMPID = [dbo].[TMT_INCREMENT](ISNULL(MAX([TEMPID]), 1))
        FROM    @CURRENCYTYPES
 
        WHILE @MINTEMPID < @MAXTEMPID 
            BEGIN
SET @POINVOICCURRENCYID = NULL            
                SELECT  @CURRENCYUOM_IDTO = [CURRENCYUOM_IDTO]
                FROM    @CURRENCYTYPES
                WHERE   TEMPID = @MINTEMPID

                SELECT TOP 1
                        @CURRENCYRATESID = CURRENCYRATESID ,
                        @CONVERSIONRATE = CONVERSIONRATE
                FROM    CURRENCYRATES (NOLOCK)
                WHERE   CURRENCYUOM_IDFROM = @CURRENCYUOM_ID
                        AND CURRENCYUOM_IDTo = @CURRENCYUOM_IDTO
                        AND CONVERSIONDATE <= @DATE
                ORDER BY CONVERSIONDATE DESC


                IF ISNULL(@CURRENCYRATESID, -1) <> -1 
                    BEGIN
                        SET @AMTBILLED = @AMTBILLED * @CONVERSIONRATE
                        SET @AMTPAID = @AMTPAID * @CONVERSIONRATE
                    END

                SELECT  @POINVOICCURRENCYID = POINVOICCURRENCYID
                FROM    [dbo].[POINVOICCURRENCY] (NOLOCK)
                WHERE   [POINVOICID] = @POINVOICID
                        AND [CURRENCYUOM_ID] = @CURRENCYUOM_IDTO 
                        

                IF ISNULL(@POINVOICCURRENCYID, 0) = 0 
                    BEGIN
                        EXECUTE [dbo].[USP_POINVOICCURRENCY_INS] @POINVOICCURRENCYID OUTPUT,
                            @POINVOICID, @CURRENCYUOM_IDTO,
                            @AMTBILLED, @AMTPAID,
                            @CURRENCYRATESID
                
                    END
                ELSE 
                    BEGIN
                        EXECUTE [dbo].[USP_POINVOICCURRENCY_UPD] @POINVOICCURRENCYID,
                            @POINVOICID, @CURRENCYUOM_IDTO,
                            @AMTBILLED, @AMTPAID,
                            @CURRENCYRATESID 
                    
                    END
                SET @MINTEMPID = [dbo].[TMT_INCREMENT](@MINTEMPID)
            END

    END
GO
