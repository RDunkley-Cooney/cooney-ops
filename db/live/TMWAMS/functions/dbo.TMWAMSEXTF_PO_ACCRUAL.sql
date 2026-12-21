----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 4/29/2015 RA PTS 89904 TO ALLOW THE USER TO PASS IN A CURRENCY UOM
--- CHANGED 9/12/2013  MB PCR:XXXX
--- CREATED 03/25/2010 MB
----------------------------------
CREATE FUNCTION [dbo].[TMWAMSEXTF_PO_ACCRUAL]
    (
      @STARTDATE [DATETIME] = NULL ,
      @ENDDATE [DATETIME] = NULL ,
      @VENDORIDLIST [VARCHAR](8000) = NULL ,
      @SHOPIDLIST [VARCHAR](8000) = NULL ,
      @CURRENCY [VARCHAR](12) = NULL     
    )
RETURNS @PO_ACCRUAL TABLE
    (
      [PO_ACCRUALID] [INT] NOT NULL ,
      [ORDERNUM] [VARCHAR](24) NOT NULL ,
      [SHOPID] [VARCHAR](12) NULL ,
      [OPENED] [DATETIME] NULL ,
      [LINETOTAL] [NUMERIC](15, 6) NULL ,
      [LINETYPE] [VARCHAR](12) NULL ,
      [ACCTTYPE] [VARCHAR](12) NULL ,
      [VENDOR] [VARCHAR](60) NULL ,
      [VENDORID] [VARCHAR](12) NULL ,
      [SECTIONNUM] [INTEGER] NULL ,
      [ORDERID] [INT] ,
      [SECTIONID] [INT] ,
      [LINEID] [INT] ,
      PRIMARY KEY CLUSTERED ( [PO_ACCRUALID] )
    )
AS
    BEGIN
    
        DECLARE @CURRENCYUOM_ID INT; 
            
        IF ISNULL(@CURRENCY, '') = ''
            BEGIN
                SELECT TOP 1
                        @CURRENCY = CURRENCUOM
                FROM    COMPANY;
            END;
        
        SELECT  @CURRENCYUOM_ID = UOM_ID
        FROM    UOM
        WHERE   UOMID = @CURRENCY
                AND CATEGORY = 'CURRENCY';
                
                
        INSERT  INTO @PO_ACCRUAL
                ( [PO_ACCRUALID] ,
                  [ORDERNUM] ,
                  [SHOPID] ,
                  [OPENED] ,
                  [LINETOTAL] ,
                  [LINETYPE] ,
                  [ACCTTYPE] ,
                  [VENDOR] ,
                  [VENDORID] ,
                  [SECTIONNUM] ,
                  [ORDERID] ,
                  [SECTIONID] ,
                  [LINEID]
                )
                SELECT  [PO_ACCRUALID] ,
                        [ORDERNUM] ,
                        [SHOPID] ,
                        [OPENED] ,
                        [LINETOTAL] ,
                        [LINETYPE] ,
                        [ACCTTYPE] ,
                        [VENDOR] ,
                        [VENDORID] ,
                        [SECTIONNUM] ,
                        [ORDERID] ,
                        [SECTIONID] ,
                        [LINEID]
                FROM    [dbo].[TMT_PO_ACCRUAL](@STARTDATE, @ENDDATE,
                                               @VENDORIDLIST, @SHOPIDLIST,
                                                @CURRENCYUOM_ID);
        RETURN;
    END;
GO
