---------------------------------------------------------------------------------------------------------------------------
---  TMT AMS from TMWSYSTEMS
---  MODIFIED 12/07/2015 RR PTS:88674 MODIFIEDBY now writes passed in name
---  CREATE 08/14/2015 RR PTS:88674*This stored procedure inserts a new RO Pick List Assignment*
---  CHANGED 12/07/2015 RR PTS:97126 Added ModifiedBy parameter to insert the value with the actual licensed user logged in making the change.
--------------------------------------------------------------------------------------------------------------------------
CREATE PROCEDURE [dbo].[USP_ROPKFTER_INS]
    (
      @ROPKFTERID [INTEGER] OUTPUT ,
      @ROPKLISTID [INTEGER] ,
      @UNITID [INTEGER] = NULL ,
      @FLEETID [INTEGER] = NULL ,
      @UNITTYPE [CHAR](12) = NULL ,
      @COMPCDKEY [CHAR](12) = NULL ,
      @COMPCODE [CHAR](12) = NULL ,
      @COMPLTID [CHAR](12) = NULL ,
      @MODIFIEDBY [VARCHAR](40) = NULL
    )
AS -- DECLARE @ROPKFTERID [INTEGER] exec [dbo].[USP_ROPKFTER_INS] @ROPKFTERID OUTPUT, 4, 729, 1, 'QUART'
    BEGIN  
        SET @MODIFIEDBY = [dbo].[TMT_TRIM](ISNULL(@MODIFIEDBY, SUSER_SNAME()))
        IF ISNULL(@ROPKFTERID, 0) = 0 
            BEGIN
                EXEC [dbo].[SP_NEXT_GEN_ROPKFTER_ROPKFTERID] 1,
                    @ROPKFTERID OUTPUT;
            END;
        
        INSERT  INTO [dbo].[ROPKFTER]
                ( [ROPKFTERID] ,
                  [ROPKLISTID] ,
                  [UNITID] ,
                  [FLEETID] ,
                  [UNITTYPE] ,
                  [COMPCDKEY] ,
                  [COMPCODE] ,
                  [COMPLTID] ,
                  [MODIFIEDBY]
                )
        VALUES  ( @ROPKFTERID ,
                  @ROPKLISTID ,
                  @UNITID ,
                  @FLEETID ,
                  @UNITTYPE ,
                  @COMPCDKEY ,
                  @COMPCODE ,
                  @COMPLTID ,
                  @MODIFIEDBY
                );
    END;
GO
