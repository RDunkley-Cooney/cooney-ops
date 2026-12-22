---------------------------------------------------------------------------------------------------------------------------
---  TMT AMS from TMWSYSTEMS
---  MODIFIED 12/07/2015 RR PTS:97126 MODIFIEDBY now writes passed in name
--- CREATE 08/14/2015 RR PTS:88674
--- CHANGED 11/18/2015 RR PTS:88674 *This stored procedure inserts or updates RO Pick List Definition*
--------------------------------------------------------------------------------------------------------------------------
CREATE PROCEDURE [dbo].[USP_ROPKLIST_CREATE]
    (
      @ROPKLISTID [INTEGER] OUTPUT ,
      @DESCRIP [CHAR](60) ,
      @MODIFIEDBY [VARCHAR](40) = NULL
    )
AS -- DECLARE @ROPKLISTID [INTEGER] exec [dbo].[USP_ROPKLIST_CREATE] 50, 'NEW PK8!!!' , 'ADMINACCT'
    BEGIN 
        SET @MODIFIEDBY = [dbo].[TMT_TRIM](ISNULL(@MODIFIEDBY, SUSER_SNAME())) 
        IF NOT EXISTS ( SELECT  [ROPKLISTID]
                        FROM    [dbo].[ROPKLIST]
                        WHERE   [ROPKLISTID] = ISNULL(@ROPKLISTID, -1) ) 
            BEGIN    
                EXEC [dbo].[USP_ROPKLIST_INS] @ROPKLISTID OUTPUT, @DESCRIP,
                    @MODIFIEDBY
            END;
        ELSE 
            BEGIN
                PRINT @MODIFIEDBY
                EXEC [dbo].[USP_ROPKLIST_UPD] @ROPKLISTID, @DESCRIP,
                    @MODIFIEDBY
            END;
    END;
GO
