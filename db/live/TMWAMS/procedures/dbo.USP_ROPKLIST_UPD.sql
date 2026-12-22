----------------------------------
---  TMT AMS from TMWSYSTEMS
---  MODIFIED 12/07/2015 RR PTS:97126 MODIFIEDBY now writes passed in name
--- CREATE 11/16/2015 RR PTS:88674
--- *This stored procedure updates RO Pick List Definition*
---------------------------------
CREATE PROCEDURE [dbo].[USP_ROPKLIST_UPD]
    (
      @ROPKLISTID [INTEGER] ,
      @DESCRIP [CHAR](60) ,
      @MODIFIEDBY [VARCHAR](40) = NULL

    )
AS 
    BEGIN
        SET @MODIFIEDBY = [dbo].[TMT_TRIM](ISNULL(@MODIFIEDBY, SUSER_SNAME())) 
        UPDATE  [dbo].[ROPKLIST]
        SET     [DESCRIP] = @DESCRIP ,
                [MODIFIEDBY] = @MODIFIEDBY
        WHERE   [ROPKLISTID] = @ROPKLISTID
    END
GO
