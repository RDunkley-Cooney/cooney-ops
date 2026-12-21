---------------------------------------------------------------------------------------------------------------------------
---  TMT AMS from TMWSYSTEMS
---  MODIFIED 12/07/2015 RR PTS:97126 MODIFIEDBY now writes passed in name
--- CREATE 08/14/2015 RR PTS:88674 *This stored procedure inserts a new RO Pick List Item*
--------------------------------------------------------------------------------------------------------------------------
CREATE PROCEDURE [dbo].[USP_ROPKITEM_INS]
    (
      @ROPKITEMID [INTEGER] OUTPUT ,
      @ROPKLISTID [INTEGER] ,
      @ITEMID [INTEGER] ,
      @QTY [NUMERIC](15, 6) = NULL ,
      @QTYUOM [CHAR](12) ,
      @MODIFIEDBY [VARCHAR](40) = NULL
    )
AS -- DECLARE @ROPKITEMID [INTEGER] exec [dbo].[USP_ROPKITEM_INS] @ROPKITEMID OUTPUT, 4, 729, 1, 'QUART'
    BEGIN 
        SET @MODIFIEDBY = [dbo].[TMT_TRIM](ISNULL(@MODIFIEDBY, SUSER_SNAME())) 
        IF ISNULL(@ROPKITEMID, 0) = 0 
            BEGIN
                EXEC [dbo].[SP_NEXT_GEN_ROPKITEM_ROPKITEMID] 1,
                    @ROPKITEMID OUTPUT;
            END;
        
        INSERT  INTO [dbo].[ROPKITEM]
                ( [ROPKITEMID] ,
                  [ROPKLISTID] ,
                  [ITEMID] ,
                  [QTY] ,
                  [QTYUOM] ,
                  [MODIFIEDBY]
                )
        VALUES  ( @ROPKITEMID ,
                  @ROPKLISTID ,
                  @ITEMID ,
                  @QTY ,
                  @QTYUOM ,
                  @MODIFIEDBY
                );

    END;
GO
