------------------------------------------------------------------------------------------------------------------------------------------------------
---  TMT AMS from TMWSYSTEMS
---  MODIFIED 12/07/2015 RR PTS:88674 MODIFIEDBY now writes passed in name
---  CREATED 08/14/2015 RR PTS:88674 
--- *This stored procedure checks for ROPKITEMID (Repair Order Pick List Item ID). If it exists, [USP_ROPKITEM_UPD] stored procedure is executed. 
--- Otherwise, [USP_ROPKITEM_INS] is executed*
--- ALTERED 10/28/2015 RR PTS:88674 to handle duplicate part entries
--- ALTERED 11/18/2015 RR PTS: 88674 to fix issue in editing pick list parts.
--- CHANGED 12/07/2015 RR PTS: 97126 Added ModifiedBy parameter to insert/update the value with the actual licensed user logged in making the change and fixed duplicate parts issue.
------------------------------------------------------------------------------------------------------------------------------------------------------
CREATE PROCEDURE [dbo].[USP_ROPKITEM_CREATE]
    (
      @ROPKITEMID [INTEGER] OUTPUT ,
      @ROPKLISTID [INTEGER] ,
      @ITEMID [INTEGER] ,
      @QTY [NUMERIC](15, 6) = NULL ,
      @QTYUOM [CHAR](12) ,
      @MODIFIEDBY [VARCHAR](40) = NULL
    )
AS 
    BEGIN
        SET @MODIFIEDBY = [dbo].[TMT_TRIM](ISNULL(@MODIFIEDBY, SUSER_SNAME()))
        IF NOT EXISTS ( SELECT  @ROPKITEMID
                        FROM    [dbo].[ROPKITEM] (NOLOCK)
                        WHERE   ROPKITEMID = @ROPKITEMID ) 
            BEGIN
                IF ( SELECT COUNT(*)
                     FROM   [dbo].[ROPKITEM] (NOLOCK)
                     WHERE  ITEMID = @ITEMID
                            AND ROPKLISTID = @ROPKLISTID
                   ) > 0 
                    BEGIN
                        SET @ROPKITEMID = -1;
                        RETURN
                    END 
                IF ISNULL(@ROPKITEMID, 0) = 0 
                    BEGIN
                        EXEC [dbo].[SP_NEXT_GEN_ROPKITEM_ROPKITEMID] 1,
                            @ROPKITEMID OUTPUT;
                    END;
                EXEC [dbo].[USP_ROPKITEM_INS] @ROPKITEMID OUTPUT, @ROPKLISTID,
                    @ITEMID, @QTY, @QTYUOM, @MODIFIEDBY; 
            END;
        ELSE 
            IF ( SELECT COUNT(*)
                 FROM   [dbo].[ROPKITEM] (NOLOCK)
                 WHERE  ITEMID = @ITEMID
                        AND ROPKLISTID = @ROPKLISTID
                        AND ROPKITEMID <> @ROPKITEMID
               ) > 0 
                BEGIN 
                    SET @ROPKITEMID = -1;
                    RETURN
                END	
        EXEC [dbo].[USP_ROPKITEM_UPD] @ROPKITEMID, @ROPKLISTID, @ITEMID, @QTY,
            @QTYUOM, @MODIFIEDBY;
    END;
GO
