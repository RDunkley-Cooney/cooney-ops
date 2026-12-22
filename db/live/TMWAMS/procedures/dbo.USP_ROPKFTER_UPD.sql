-------------------------------------------------------------------------------------------------------------------------------------
---  TMT AMS from TMWSYSTEMS
---  MODIFIED 12/07/2015 RR PTS:88674 MODIFIEDBY now writes passed in name
---  CREATED 08/18/2015 RR PTS:88674
--- *This stored procedure updates the RO Pick List Assignment based on ROPKFTERID*
--- CHANGED 12/07/2015 RR PTS:97126
--- Added ModifiedBy parameter to update the value with the actual licensed user logged in making the change.
------------------------------------------------------------------------------------------------------------------------------------
CREATE PROCEDURE [dbo].[USP_ROPKFTER_UPD]
    (
      @ROPKFTERID [INTEGER] ,
      @ROPKLISTID [INTEGER] ,
      @UNITID [INTEGER] = NULL ,
      @FLEETID [INTEGER] = NULL ,
      @UNITTYPE [CHAR](12) = NULL ,
      @COMPCDKEY [CHAR](12) = NULL ,
      @COMPCODE [CHAR](12) = NULL ,
      @COMPLTID [CHAR](12) = NULL ,
      @MODIFIEDBY [VARCHAR](40) = NULL
    )
AS -- exec [dbo].[USP_ROPKFTER_UPD] 4, , 729, 1, 'QUART'
    BEGIN 
        SET @MODIFIEDBY = [dbo].[TMT_TRIM](ISNULL(@MODIFIEDBY, SUSER_SNAME()))     
        UPDATE  [dbo].[ROPKFTER] WITH ( ROWLOCK )
        SET     [ROPKLISTID] = @ROPKLISTID ,
                [UNITID] = @UNITID ,
                [FLEETID] = @FLEETID ,
                [UNITTYPE] = @UNITTYPE ,
                [COMPCDKEY] = @COMPCDKEY ,
                [COMPCODE] = @COMPCODE ,
                [COMPLTID] = @COMPLTID ,
                [MODIFIEDBY] = @MODIFIEDBY
        WHERE   [ROPKFTERID] = @ROPKFTERID;    	     
    END;
GO
