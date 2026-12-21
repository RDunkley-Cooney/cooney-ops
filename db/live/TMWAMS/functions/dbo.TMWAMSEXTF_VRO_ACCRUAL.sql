----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 4/29/2015 RA PTS 89904 TO ALLOW THE USER TO PASS IN A CURRENCY UOM
--- CHANGED 4/29/2015 MB PCR 88798
--- CHANGED 9/12/2013  MB PCR:XXXX
--- CREATED 03/25/2010 MB
----------------------------------
CREATE FUNCTION [dbo].[TMWAMSEXTF_VRO_ACCRUAL]
    (
      @STARTDATE [DATETIME] = NULL ,
      @ENDDATE [DATETIME] = NULL ,
      @VENDORIDLIST [VARCHAR](8000) = NULL ,
      @SHOPIDLIST [VARCHAR](8000) = NULL ,
      @CURRENCY [VARCHAR](12) = NULL     
    )
RETURNS @VRO_ACCRUAL TABLE
    (
      [VRO_ACCURALID] [INT] NOT NULL ,
      [ORDERNUM] [VARCHAR](24) NOT NULL ,
      [SHOPID] [VARCHAR](12) NULL ,
      [OPENED] [DATETIME] NULL ,
      [LINETOTAL] [NUMERIC](15, 6) NULL ,
      [ACCOUNTID] [VARCHAR](24) NULL ,
      [VENDOR] [VARCHAR](60) NULL ,
      [VENDORID] [VARCHAR](12) NULL ,
      [ORDERID] [INT] ,
      [SECTIONID] [INT] ,
      [LINEID] [INT] ,
      [SECTIONNUM] [INT] PRIMARY KEY CLUSTERED ( [VRO_ACCURALID] )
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

            
        INSERT  INTO @VRO_ACCRUAL
                ( [VRO_ACCURALID] ,
                  [ORDERNUM] ,
                  [SHOPID] ,
                  [OPENED] ,
                  [LINETOTAL] ,
                  [ACCOUNTID] ,
                  [VENDOR] ,
                  [VENDORID] ,
                  [ORDERID] ,
                  [SECTIONID] ,
                  [LINEID] ,
                  [SECTIONNUM]
                )
                SELECT  [VRO_ACCURALID] ,
                        [ORDERNUM] ,
                        [SHOPID] ,
                        [OPENED] ,
                        [LINETOTAL] ,
                        [ACCOUNTID] ,
                        [VENDOR] ,
                        [VENDORID] ,
                        [ORDERID] ,
                        [SECTIONID] ,
                        [LINEID] ,
                        [SECTIONNUM]
                FROM    [dbo].[TMT_VRO_ACCRUAL](@STARTDATE, @ENDDATE,
                                                @VENDORIDLIST, @SHOPIDLIST,
                                                @CURRENCYUOM_ID);
        RETURN;
    END;
GO
