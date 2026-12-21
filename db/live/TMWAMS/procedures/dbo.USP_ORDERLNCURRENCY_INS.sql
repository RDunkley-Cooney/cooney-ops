----------------------------------
---  TMT AMS from TMWSYSTEMS
---  CREATED 03/14/2015 RA PTS 87962 - Multi-Currency Support
----------------------------------
CREATE PROCEDURE [dbo].[USP_ORDERLNCURRENCY_INS]
    (
      @ORDERLNCURRENCYID [INT] OUTPUT ,
      @ORDERID [INT] ,
      @SECTION [INT] ,
      @LINEID [INT] ,
      @CURRENCYUOM_ID [INTEGER] ,
      @CHGAMT [numeric](15, 6) ,
      @TAXAMT [numeric](15, 6) ,
      @VARIANCE [numeric](15, 6) ,
      @LINETOTAL [numeric](15, 6) ,
      @CURRENCYRATESID [INT]
    )
AS 
    BEGIN
        INSERT  INTO [dbo].[ORDERLNCURRENCY]
                ( [ORDERID] ,
                  [SECTION] ,
                  [LINEID] ,
                  [CURRENCYUOM_ID] ,
                  [CHGAMT] ,
                  [TAXAMT] ,
                  [VARIANCE] ,
                  [LINETOTAL] ,
                  [CURRENCYRATESID]
                )
        VALUES  ( @ORDERID ,
                  @SECTION ,
                  @LINEID ,
                  @CURRENCYUOM_ID ,
                  @CHGAMT ,
                  @TAXAMT ,
                  @VARIANCE ,
                  @LINETOTAL ,
                  @CURRENCYRATESID
                )  
  
 
        SET @ORDERLNCURRENCYID = IDENT_CURRENT('ORDERLNCURRENCYID')

    END
GO
