------------------------------------------------------------------------------------------------------------------------------------------------------
---  TMT AMS from TMWSYSTEMS
---  MODIFIED 12/07/2015 RR PTS:88674 MODIFIEDBY now writes passed in name
---  CREATED 08/18/2015 RR PTS:88674 checks for ROPKFTERID (Repair Order Pick List Filter ID). If it exists, [USP_ROPKFTER_UPD] stored procedure is executed. 
--- Otherwise, [USP_ROPKFTER_INS] is executed*
--- ALTERED 11/18/2015 RR PTS: 88674 - removed logic to handle duplicate assignments as it is handled in the c# code.
--- CHANGED 12/07/2015 RR PTS: 97126 Added ModifiedBy parameter to insert/update the value with the actual licensed user logged in making the change.
------------------------------------------------------------------------------------------------------------------------------------------------------
CREATE PROCEDURE [dbo].[USP_ROPKFTER_CREATE]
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
AS -- DECLARE @ROPKFTERID [INTEGER] exec [dbo].[USP_ROPKFTER_CREATE] @ROPKFTERID OUTPUT, 4, 729, 1, 'QUART'
-- exec [dbo].[USP_RROPKFTER_CREATE] 4, 729, 1, 'QUART'
--exec [dbo].[USP_ROPKFTER_INS] 4, , 729, 1, 'QUART'
           	     
    BEGIN
        SET @MODIFIEDBY = [dbo].[TMT_TRIM](ISNULL(@MODIFIEDBY, SUSER_SNAME()))   
        IF NOT EXISTS ( SELECT  @ROPKFTERID
                        FROM    [dbo].[ROPKFTER] (NOLOCK)
                        WHERE   ROPKFTERID = @ROPKFTERID ) 
            BEGIN
                IF ISNULL(@ROPKFTERID, 0) = 0 
                    BEGIN
                        EXEC [dbo].[SP_NEXT_GEN_ROPKFTER_ROPKFTERID] 1,
                            @ROPKFTERID OUTPUT;
                    END;
            
                EXEC [dbo].[USP_ROPKFTER_INS] @ROPKFTERID OUTPUT, @ROPKLISTID,
                    @UNITID, @FLEETID, @UNITTYPE, @COMPCDKEY, @COMPCODE,
                    @COMPLTID, @MODIFIEDBY; 

            END;
        ELSE 
            BEGIN 
                EXEC [dbo].[USP_ROPKFTER_UPD] @ROPKFTERID, @ROPKLISTID,
                    @UNITID, @FLEETID, @UNITTYPE, @COMPCDKEY, @COMPCODE,
                    @COMPLTID, @MODIFIEDBY;
			
            END;
    END;
GO
