----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 04/02/2015 RA PTS : 88333 - NEEDS TO ALLOW NULL ITEMID FOR PART REQUESTS FROM IWS
--- CREATED 08/21/2008 MB
----------------------------------
CREATE PROCEDURE [dbo].[USP_ITEMREQ_UPD]
    (
      @ITEMREQID [INTEGER] ,
      @SHOPID [VARCHAR](12) ,
      @REQTYPE [VARCHAR](12) ,
      @VENDORID [VARCHAR](12) = NULL ,
      @QTY [NUMERIC](15, 6) = NULL ,
      @QTYUOM [VARCHAR](12) ,
      @ORDERID [INTEGER] = NULL ,
      @PURCHPART [CHAR](1) = NULL ,
      @SECTION [INTEGER] ,
      @ASSIGNID [INTEGER] = NULL ,
      @REQSTATUS [VARCHAR](12) = NULL ,
      @REQDESC [VARCHAR](60) = NULL ,
      @QTYFILLED [NUMERIC](15, 6) = NULL ,
      @COMPCDKEY [VARCHAR](12) = NULL ,
      @COMPCODE [VARCHAR](12) = NULL ,
      @LINEID [INTEGER] = NULL ,
      @POORDERID [INTEGER] = NULL ,
      @POSECTION [INTEGER] = NULL ,
      @POLINEID [INTEGER] = NULL ,
      @UNITID [INTEGER] = NULL ,
      @ITEMID [INTEGER] = NULL,
      @REQITEMID [INTEGER] = NULL
    )
AS 
    BEGIN
        UPDATE  [dbo].[ITEMREQ]
        SET     [SHOPID] = @SHOPID ,
                [REQTYPE] = @REQTYPE ,
                [VENDORID] = @VENDORID ,
                [QTY] = @QTY ,
                [QTYUOM] = @QTYUOM ,
                [ORDERID] = @ORDERID ,
                [PURCHPART] = @PURCHPART ,
                [SECTION] = @SECTION ,
                [ASSIGNID] = @ASSIGNID ,
                [REQSTATUS] = @REQSTATUS ,
                [REQDESC] = @REQDESC ,
                [QTYFILLED] = @QTYFILLED ,
                [COMPCDKEY] = @COMPCDKEY ,
                [COMPCODE] = @COMPCODE ,
                [LINEID] = @LINEID ,
                [POORDERID] = @POORDERID ,
                [POSECTION] = @POSECTION ,
                [POLINEID] = @POLINEID ,
                [UNITID] = @UNITID ,
                [ITEMID] = @ITEMID ,
                [REQITEMID] = @REQITEMID
        WHERE   [ITEMREQID] = @ITEMREQID
    END
GO
