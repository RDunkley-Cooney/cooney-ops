----------------------------------------------------------------------------------------------------------------------------------------
---  TMT AMS from TMWSYSTEMS
---  CHANGED 05/21/2015 RR PTS:88673  - Port to .NET for Diag Definitions 
--- *This stored procedure checks for DIAGFTERID (Diagnostic Assignment). If it exists, [USP_DIAGFTER_UPD] stored procedure is executed. 
--- Otherwise, [USP_DIAGFTER_INS] is executed*
----------------------------------------------------------------------------------------------------------------------------------------
CREATE PROCEDURE [dbo].[USP_DIAGFTER_CREATE]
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
AS -- DECLARE @DIAGFTERID [INTEGER] exec [dbo].[USP_DIAGFTER_CREATE] @DIAGFTERID OUTPUT, 14, 14, 42, '0032','000-002'
--exec [dbo].[USP_DIAGFTER_INS] 14, 14, '0031','TWA',42
           	     
    BEGIN
        IF NOT EXISTS ( SELECT  [DIAGFTERID]
                        FROM    [dbo].[DIAGFTER] (NOLOCK)
                        WHERE   [DIAGFTERID] = ISNULL(@DIAGFTERID, -1) )
            BEGIN
                IF ISNULL(@DIAGFTERID, 0) = 0
                    BEGIN
                        EXEC [dbo].[SP_NEXT_GEN_DIAGFTER_DIAGFTERID] 1,
                            @DIAGFTERID OUTPUT;
                    END;
                IF ISNULL(@OBJTYPE, 0) = 0
                    BEGIN
                        SET @OBJTYPE = ( SELECT FLDSETID
                                         FROM   [dbo].[ETABLES]
                                         WHERE  TBLNAME = 'DIAGFTER'
                                       );
                    END;
                IF ISNULL(@OBJID, 0) = 0
                    BEGIN
                        EXEC [dbo].[SP_NEXT_GEN_OBJID] 1, @OBJID OUTPUT;
                    END; 
            
                EXEC [dbo].[USP_DIAGFTER_INS] @DIAGFTERID OUTPUT, @DIAGID,
                    @COMPCDKEY, @COMPCODE, @FLEETID, @UNITTYPE, @COMPLTID,
                    @OBJTYPE, @OBJID, @UNITID;        

            END;
        ELSE
            BEGIN 
                EXEC [dbo].[USP_DIAGFTER_UPD] @DIAGFTERID, @DIAGID, @COMPCDKEY,
                    @COMPCODE, @FLEETID, @UNITTYPE, @COMPLTID, @OBJTYPE,
                    @OBJID, @UNITID;   
            END;
    END;
GO
