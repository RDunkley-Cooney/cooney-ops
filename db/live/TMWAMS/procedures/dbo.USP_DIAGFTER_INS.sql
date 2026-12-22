--------------------------------------------------------------------------------------------------------------------------------------
---  TMT AMS from TMWSYSTEMS
--- CREATED 05/21/2015 RR PTS:88673 - Port to .NET for Diag Definitions
--- *This stored procedure inserts a new Diagnostic Assignment for a given DIAGID (Diagnostic Definition)*
--------------------------------------------------------------------------------------------------------------------------------------
CREATE PROCEDURE [dbo].[USP_DIAGFTER_INS]
    (
      @DIAGFTERID [INTEGER] OUTPUT ,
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
AS -- DECLARE @DIAGFTERID [INTEGER] exec [dbo].[USP_DIAGFTER_INS] @DIAGFTERID OUTPUT, 14, '0032','000-001'
    BEGIN          	     
        INSERT  INTO [dbo].[DIAGFTER]
                ( [DIAGFTERID] ,
                  [DIAGID] ,
                  [FLEETID] ,
                  [UNITTYPE] ,
                  [COMPCDKEY] ,
                  [COMPCODE] ,
                  [COMPLTID] ,
                  [OBJTYPE] ,
                  [OBJID] ,
                  [UNITID]
                )
        VALUES  ( @DIAGFTERID ,
                  @DIAGID ,
                  @FLEETID ,
                  @UNITTYPE ,
                  @COMPCDKEY ,
                  @COMPCODE ,
                  @COMPLTID ,
                  @OBJTYPE ,
                  @OBJID ,
                  @UNITID
                );
    END;
----------------------------------------------------------------------------------------------------------------------------------------------
--USE [TFW]
GO
