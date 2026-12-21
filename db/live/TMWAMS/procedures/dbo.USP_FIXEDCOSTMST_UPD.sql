----------------------------------
--- TRANSMAN FOR WINDOWS
---  CREATED 04/15/2015 RA PTS 89432
----------------------------------
CREATE PROCEDURE [dbo].[USP_FIXEDCOSTMST_UPD]
    @FIXEDCSTMSTID INTEGER ,
    @FIXEDCOST CHAR(12) ,
    @DESCRIP VARCHAR(60) ,
    @BYPERIOD CHAR(1) ,
    @BYDATEINSRV CHAR(1) ,
    @STARTDATE DATETIME ,
    @CHGAMTBASE CHAR(2) ,
    @CHGAMT FLOAT(8) ,
    @CHGAMTUOM CHAR(12) ,
    @NUMOFPERIODS INTEGER ,
    @ACCTTYPE CHAR(12),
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
    
        UPDATE  FIXEDCOSTMST WITH ( ROWLOCK )
        SET     FIXEDCOST = @FIXEDCOST ,
                DESCRIP = @DESCRIP ,
                BYPERIOD = @BYPERIOD ,
                BYDATEINSRV = @BYDATEINSRV ,
                STARTDATE = @STARTDATE ,
                CHGAMTBASE = @CHGAMTBASE ,
                CHGAMT = @CHGAMT ,
                CHGAMTUOM = @CHGAMTUOM ,
                NUMOFPERIODS = @NUMOFPERIODS ,
                ACCTTYPE = @ACCTTYPE,
                CURRENCYUOM_ID = @CURRENCYUOM_ID
        WHERE   FIXEDCSTMSTID = @FIXEDCSTMSTID;
    END;
GO
