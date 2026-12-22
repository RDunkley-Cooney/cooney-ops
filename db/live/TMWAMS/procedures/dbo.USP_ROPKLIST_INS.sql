----------------------------------
---  TMT AMS from TMWSYSTEMS
---  MODIFIED 12/07/2015 RR PTS:97126 MODIFIEDBY now writes passed in name
--- CREATE 11/16/2015 RR PTS:88674 *This stored procedure inserts a new RO Pick List Definition*
---------------------------------
CREATE PROCEDURE [dbo].[USP_ROPKLIST_INS]
    (
      @ROPKLISTID [INTEGER] OUTPUT ,
      @DESCRIP [CHAR](60) ,
      @MODIFIEDBY [VARCHAR](40) = NULL
    )
AS 
    BEGIN
        SET @MODIFIEDBY = [dbo].[TMT_TRIM](ISNULL(@MODIFIEDBY, SUSER_SNAME()))
        EXEC [dbo].[SP_NEXT_GEN_ROPKLIST_ROPKLISTID] 1, @ROPKLISTID OUTPUT; 
        INSERT  INTO [dbo].[ROPKLIST]
                ( [ROPKLISTID] ,
                  [DESCRIP] ,
                  [MODIFIEDBY]
                )
        VALUES  ( @ROPKLISTID ,
                  @DESCRIP ,
                  @MODIFIEDBY
                );
    END
GO
