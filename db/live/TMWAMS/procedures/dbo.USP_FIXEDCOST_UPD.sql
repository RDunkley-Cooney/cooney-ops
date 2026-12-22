----------------------------------
---       TRANSMAN/SQL
---  CHANGED 04/27/2015 RA PTS 89432 - ADDED POSTEDYR AND POSTEDPER
---  CREATED 04/15/2015 RA PTS 89432
---------------------------------
CREATE PROCEDURE [dbo].[USP_FIXEDCOST_UPD]
    @FIXEDCOSTID [INTEGER] ,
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
        
        IF ISNULL(@UNITID, 0) <> 0
            BEGIN
                UPDATE  [dbo].[FIXEDCOST] WITH ( ROWLOCK )
                SET     [UNITID] = @UNITID ,
                        [MODIFIED] = CAST(GETDATE() AS SMALLDATETIME) ,
                        [MODIFIEDBY] = SYSTEM_USER
                WHERE   [FIXEDCOSTID] = @FIXEDCOSTID;
            END;

        IF ISNULL(@FIXEDCOST, '') <> ''
            BEGIN
                UPDATE  [dbo].[FIXEDCOST] WITH ( ROWLOCK )
                SET     [FIXEDCOST] = @FIXEDCOST ,
                        [MODIFIED] = CAST(GETDATE() AS SMALLDATETIME) ,
                        [MODIFIEDBY] = SYSTEM_USER
                WHERE   [FIXEDCOSTID] = @FIXEDCOSTID;
            END;

        IF ISNULL(@CHGDATE, '01/02/1901 00:00:00') <> '01/02/1901 00:00:00'
            BEGIN
                UPDATE  [dbo].[FIXEDCOST] WITH ( ROWLOCK )
                SET     [CHGDATE] = @CHGDATE ,
                        [MODIFIED] = CAST(GETDATE() AS SMALLDATETIME) ,
                        [MODIFIEDBY] = SYSTEM_USER
                WHERE   [FIXEDCOSTID] = @FIXEDCOSTID;
            END;

        IF ISNULL(@CHGAMT, 0) <> 0
            BEGIN
                UPDATE  [dbo].[FIXEDCOST] WITH ( ROWLOCK )
                SET     [CHGAMT] = @CHGAMT ,
                        [MODIFIED] = CAST(GETDATE() AS SMALLDATETIME) ,
                        [MODIFIEDBY] = SYSTEM_USER
                WHERE   [FIXEDCOSTID] = @FIXEDCOSTID;
            END;

        IF ISNULL(@CHGAMTUOM, '') <> ''
            BEGIN
                UPDATE  [dbo].[FIXEDCOST] WITH ( ROWLOCK )
                SET     [CHGAMTUOM] = @CHGAMTUOM ,
                        [CURRENCYUOM_ID] = @CURRENCYUOM_ID ,
                        [MODIFIED] = CAST(GETDATE() AS SMALLDATETIME) ,
                        [MODIFIEDBY] = SYSTEM_USER
                WHERE   [FIXEDCOSTID] = @FIXEDCOSTID;
            END;

        IF ISNULL(@POSTEDYR, 0) <> 0
            BEGIN
                UPDATE  [dbo].[FIXEDCOST] WITH ( ROWLOCK )
                SET     [POSTEDYR] = @POSTEDYR ,
                        [MODIFIED] = CAST(GETDATE() AS SMALLDATETIME) ,
                        [MODIFIEDBY] = SYSTEM_USER
                WHERE   [FIXEDCOSTID] = @FIXEDCOSTID;
            END;
            
        IF ISNULL(@POSTEDPER, 0) <> 0
            BEGIN
                UPDATE  [dbo].[FIXEDCOST] WITH ( ROWLOCK )
                SET     [POSTEDPER] = @POSTEDPER ,
                        [MODIFIED] = CAST(GETDATE() AS SMALLDATETIME) ,
                        [MODIFIEDBY] = SYSTEM_USER
                WHERE   [FIXEDCOSTID] = @FIXEDCOSTID;
            END;            

    END;
GO
