-------------------------------------------------------------------------------------------------------------------------------------
---  TMT AMS from TMWSYSTEMS
---  MODIFIED 12/07/2015 RR PTS:97126 MODIFIEDBY now writes passed in name
---  CREATED 08/14/2015 RR PTS:88674
--- *This stored procedure updates the RO Pick List Item based on ROPKLISTID and ROPKITEMID*
------------------------------------------------------------------------------------------------------------------------------------
CREATE PROCEDURE [dbo].[USP_ROPKITEM_UPD]
    (
      @ROPKITEMID [INTEGER] ,
      @ROPKLISTID [INTEGER] ,
      @ITEMID [INTEGER] ,
      @QTY [NUMERIC](15, 6) = NULL ,
      @QTYUOM [CHAR](12) ,
      @MODIFIEDBY [VARCHAR](40) = NULL
    )
AS -- exec [dbo].[USP_ROPKITEM_UPD] 4, , 729, 1, 'QUART'
    BEGIN 
        SET @MODIFIEDBY = [dbo].[TMT_TRIM](ISNULL(@MODIFIEDBY, SUSER_SNAME()))      
        UPDATE  [dbo].[ROPKITEM] WITH ( ROWLOCK )
        SET     [ITEMID] = @ITEMID ,
                [QTY] = @QTY ,
                [QTYUOM] = @QTYUOM ,
                [MODIFIEDBY] = @MODIFIEDBY
        WHERE   [ROPKLISTID] = @ROPKLISTID
                AND [ROPKITEMID] = @ROPKITEMID;    	     
    END;
GO
