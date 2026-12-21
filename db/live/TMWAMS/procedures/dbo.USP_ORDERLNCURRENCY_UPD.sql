----------------------------------
---  TMT AMS from TMWSYSTEMS
---  CREATED 03/14/2015 RA PTS 87962 - Multi-Currency Support
----------------------------------
CREATE PROCEDURE [dbo].[USP_ORDERLNCURRENCY_UPD]
    (
      @ORDERLNCURRENCYID [INT] ,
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

 
        UPDATE  [dbo].[ORDERLNCURRENCY]
        SET     [CHGAMT] = @CHGAMT ,
                [TAXAMT] = @TAXAMT ,
                [VARIANCE] = @VARIANCE ,
                [LINETOTAL] = @LINETOTAL ,
                [CURRENCYRATESID] = @CURRENCYRATESID
        WHERE   [ORDERLNCURRENCYID] = @ORDERLNCURRENCYID 
  
    END
GO
