----------------------------------
---       TRANSMAN/SQL
---  CHANGED 04/27/2015 RA PTS 89432 - ADDED POSTEDYR AND POSTEDPER
---  CREATED 04/15/2015 RA PTS 89432
---------------------------------
CREATE PROCEDURE [dbo].[USP_FIXEDCOST_INS]
    @FIXEDCOSTID [INTEGER] OUTPUT ,
    @FIXEDCOSTMSTID [INTEGER] ,
    @UNITID [INTEGER] ,
    @FIXEDCOST [CHAR](12) ,
    @CHGDATE [DATETIME] ,
    @CHGAMT [NUMERIC](15, 6) ,
    @CHGAMTUOM [CHAR](12) ,
    @POSTEDYR [INTEGER] = NULL ,
    @POSTEDPER [INTEGER] = NULL ,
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
            
        INSERT  INTO FIXEDCOST
                ( FIXEDCOSTMSTID ,
                  UNITID ,
                  FIXEDCOST ,
                  CHGDATE ,
                  CHGAMT ,
                  CHGAMTUOM ,
                  POSTEDYR ,
                  POSTEDPER ,
                  CURRENCYUOM_ID
                )
        VALUES  ( @FIXEDCOSTMSTID ,
                  @UNITID ,
                  @FIXEDCOST ,
                  @CHGDATE ,
                  @CHGAMT ,
                  @CHGAMTUOM ,
                  @POSTEDYR ,
                  @POSTEDPER ,
                  @CURRENCYUOM_ID
                );

        SELECT  @FIXEDCOSTID = SCOPE_IDENTITY( );
    END;
GO
