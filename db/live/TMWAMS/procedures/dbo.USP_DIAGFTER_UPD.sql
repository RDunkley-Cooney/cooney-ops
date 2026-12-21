-----------------------------------------------------------------------------------------------------------------------------------------------
---  TMT AMS from TMWSYSTEMS
--- CREATED 05/21/2015 RR PTS:88673  - Port to .NET for Diag Definitions
--- *This stored procedure updates a Diagnostic Assignment for the given DIAGFTERID*
-----------------------------------------------------------------------------------------------------------------------------------------------
CREATE PROCEDURE [dbo].[USP_DIAGFTER_UPD]
    (
      @DIAGFTERID [INTEGER] ,
      @DIAGID [INTEGER] ,
      @COMPCDKEY [CHAR](12) ,
      @COMPCODE [CHAR](12) ,
      @FLEETID [INTEGER] = NULL ,
      @UNITTYPE [CHAR](12) = NULL ,
      @COMPLTID [VARCHAR](12) = NULL ,
      @OBJTYPE [INTEGER] = NULL ,
      @OBJID [INTEGER] = NULL ,
      @UNITID [INTEGER] = NULL
    )
AS -- exec [dbo].[USP_DIAGFTER_UPD] 14, 14, '0032','TWA',42
    BEGIN      
        UPDATE  [dbo].[DIAGFTER] WITH ( ROWLOCK )
        SET     [FLEETID] = @FLEETID ,
                [UNITTYPE] = @UNITTYPE ,
                [COMPCDKEY] = @COMPCDKEY ,
                [COMPCODE] = @COMPCODE ,
                [COMPLTID] = @COMPLTID ,
                [OBJTYPE] = @OBJTYPE ,
                [OBJID] = @OBJID ,
                [UNITID] = @UNITID
        WHERE   [DIAGFTERID] = @DIAGFTERID;    	     
    END;
---------------------------------------------------------------------------------------------------------------------------------------------------
GO
