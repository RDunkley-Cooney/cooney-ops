----------------------------------
---  TMT AMS from TMWSYSTEMS
---  CREATED 04/5/2015 RA PTS 87962
----------------------------------
CREATE PROCEDURE [dbo].[USP_POINVOICCURRENCY_UPD]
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

 
        UPDATE  [dbo].[POINVOICCURRENCY]
        SET     [AMTBILLED] = @AMTBILLED ,
                [AMTPAID] = @AMTPAID ,
                [CURRENCYRATESID] = @CURRENCYRATESID
        WHERE   [POINVOICCURRENCYID] = @POINVOICCURRENCYID 
  
    END
GO
