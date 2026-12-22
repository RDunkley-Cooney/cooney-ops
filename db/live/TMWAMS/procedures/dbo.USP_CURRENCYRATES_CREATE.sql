----------------------------
---  TMT AMS from TMWSYSTEMS
---  CREATED 03/14/2015 RA PTS 87962 - Multi-Currency Support
----------------------------
CREATE PROCEDURE [dbo].[USP_CURRENCYRATES_CREATE]
    @ERRORID INT OUTPUT ,
    @CURRENCYRATESID INT OUTPUT ,
    @CURRENCYUOM_IDFROM INT ,
    @CURRENCYUOM_IDTO INT ,
    @CONVERSIONRATE [numeric](15, 6) ,
    @CONVERSIONDATE SMALLDATETIME ,
    @CREATED [SMALLDATETIME] = NULL ,
    @CREATEDBY [VARCHAR](40) = NULL ,
    @MODIFIED [SMALLDATETIME] = NULL ,
    @MODIFIEDBY [VARCHAR](40) = NULL
AS 
    BEGIN

        SET NOCOUNT ON
        SET @ERRORID = 0


        SET @CREATED = COALESCE(@CREATED, GETDATE())
        SET @CREATEDBY = COALESCE(@CREATEDBY, SYSTEM_USER)
        SET @MODIFIED = COALESCE(@MODIFIED, GETDATE())
        SET @MODIFIEDBY = COALESCE(@MODIFIEDBY, SYSTEM_USER)

        IF NOT EXISTS ( SELECT  UOM_ID
                        FROM    UOM
                        WHERE   UOM_ID = @CURRENCYUOM_IDFROM
                                AND CATEGORY = 'CURRENCY' ) 
            BEGIN
                SET @ERRORID = 535
                GOTO THEEXIT
            END

        IF NOT EXISTS ( SELECT  UOM_ID
                        FROM    UOM
                        WHERE   UOM_ID = @CURRENCYUOM_IDTO
                                AND CATEGORY = 'CURRENCY' ) 
            BEGIN
                SET @ERRORID = 535
                GOTO THEEXIT
            END

        INSERT  INTO [DBO].[CURRENCYRATES]
                ( CURRENCYUOM_IDFROM ,
                  CURRENCYUOM_IDTO ,
                  CONVERSIONRATE ,
                  CONVERSIONDATE ,
                  CREATED ,
                  CREATEDBY ,
                  MODIFIED ,
                  MODIFIEDBY 
                        
                )
                SELECT  @CURRENCYUOM_IDFROM ,
                        @CURRENCYUOM_IDTO ,
                        @CONVERSIONRATE ,
                        @CONVERSIONDATE ,
                        @CREATED ,
                        @CREATEDBY ,
                        @MODIFIED ,
                        @MODIFIEDBY
   

        SET @CURRENCYRATESID = SCOPE_IDENTITY()
        THEEXIT:
        RETURN @ERRORID
    END
GO
