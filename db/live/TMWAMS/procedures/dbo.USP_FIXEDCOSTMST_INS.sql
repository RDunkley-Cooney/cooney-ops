----------------------------------
--- TRANSMAN FOR WINDOWS
---  CREATED 04/15/2015 RA PTS 89432

---------------------------------
CREATE PROCEDURE [dbo].[USP_FIXEDCOSTMST_INS]
    @FIXEDCOSTMSTID INT OUTPUT ,
    @FIXEDCOST CHAR(12) ,
    @DESCRIP VARCHAR(60) = NULL ,
    @BYPERIOD CHAR(1) = NULL ,
    @BYDATEINSRV CHAR(1) = NULL ,
    @STARTDATE DATETIME = NULL ,
    @CHGAMTBASE CHAR(2) = NULL ,
    @CHGAMT FLOAT(8) = NULL ,
    @CHGAMTUOM CHAR(12) = NULL ,
    @NUMOFPERIODS INTEGER = NULL ,
    @ACCTTYPE CHAR(12) = NULL ,
    @CURRENCYUOM_ID [INTEGER] = NULL
AS
    BEGIN
    
        DECLARE @BLANK [CHAR](1);
        SET @BLANK = CHAR(32);
            
        IF ( ISNULL(@CURRENCYUOM_ID, -1) = -1 )
            AND ( ISNULL(@CHGAMTUOM, @BLANK) <> @BLANK )
            BEGIN
                SELECT  @CURRENCYUOM_ID = UOM_ID
                FROM    UOM
                WHERE   UOMID = @CHGAMTUOM
                        AND CATEGORY = 'CURRENCY';
            END;   
            
        INSERT  INTO [dbo].[FIXEDCOSTMST]
                ( FIXEDCOST ,
                  DESCRIP ,
                  BYPERIOD ,
                  BYDATEINSRV ,
                  STARTDATE ,
                  CHGAMTBASE ,
                  CHGAMT ,
                  CHGAMTUOM ,
                  NUMOFPERIODS ,
                  ACCTTYPE,
                  CURRENCYUOM_ID
                )
        VALUES  ( @FIXEDCOST ,
                  @DESCRIP ,
                  @BYPERIOD ,
                  @BYDATEINSRV ,
                  @STARTDATE ,
                  @CHGAMTBASE ,
                  @CHGAMT ,
                  @CHGAMTUOM ,
                  @NUMOFPERIODS ,
                  @ACCTTYPE,
                  @CURRENCYUOM_ID
                );

        SELECT  @FIXEDCOSTMSTID = @@IDENTITY;
    END;
GO
