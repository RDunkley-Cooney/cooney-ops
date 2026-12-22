----------------------------------
---  TMT AMS from TMWSYSTEMS
---  CREATED 04/5/2015 RA PTS 87962
----------------------------------
CREATE PROCEDURE [dbo].[USP_POINVOICCURRENCY_INS]
    (
      @POINVOICCURRENCYID [INT] OUTPUT ,
      @POINVOICID [INT] ,
      @CURRENCYUOM_ID [INTEGER] ,
      @AMTBILLED [numeric](15, 6) ,
      @AMTPAID [numeric](15, 6) ,
      @CURRENCYRATESID [INT]
    )
AS 
    BEGIN
        INSERT  INTO [dbo].[POINVOICCURRENCY]
                ( [POINVOICID] ,
                  [CURRENCYUOM_ID] ,
                  [AMTBILLED] ,
                  [AMTPAID] ,
                  [CURRENCYRATESID]
                )
        VALUES  ( @POINVOICID ,
                  @CURRENCYUOM_ID ,
                  @AMTBILLED ,
                  @AMTPAID ,
                  @CURRENCYRATESID
                )  
  
 
        SET @POINVOICCURRENCYID = IDENT_CURRENT('POINVOICCURRENCY')

    END
GO
