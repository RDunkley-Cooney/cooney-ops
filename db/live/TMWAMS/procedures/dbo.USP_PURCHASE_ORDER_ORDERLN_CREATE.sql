----------------------------------
---  TMT AMS from TMWSYSTEMS
--- VERSION 9.20.00 SQL SCRIPT
---   TMT920_Script3.sql
--- CREATED 04/17/2008 MB
----------------------------------
create PROCEDURE USP_PURCHASE_ORDER_ORDERLN_CREATE
(
@LINEID         [INTEGER]  OUTPUT,
@SECTION        [INTEGER],
@ORDERID        [INTEGER],
@LINETYPE       [CHAR]    (12),
@LINESTATUS     [CHAR]    (12)   = NULL,
@PARTNUMBER     [CHAR]    (24),
@SHOPID         [CHAR]    (12),
@MFGCODE        [VARCHAR] (12)   = NULL,
@ITEMID         [INTEGER]        = NULL,
@COMPCDKEY      [CHAR]    (12)   = NULL,
@COMPCODE       [CHAR]    (12)   = NULL,
@DESCRIP        [VARCHAR] (60)   = NULL,
@MECHANIC       [CHAR]    (12)   = NULL,
@VENDORLINE     [CHAR]    (1)    = 'N',
@HOURS          [NUMERIC] (15,6) = 0.00,
@QTYREQD        [NUMERIC] (15,6) = 0.00,
@QTYRCVD        [NUMERIC] (15,6) = 0.00,
@QTYUOM         [CHAR]    (12)   = NULL,
@CHGAMT         [NUMERIC] (15,6) = 0.00,
@CHGCATEG       [CHAR]    (12)   = NULL,
@TAXABLE        [CHAR]    (1)    = 'N',
@TAXAMT         [NUMERIC] (15,6) = 0.00,
@CHGDATE        [DATETIME]       = NULL,
@ACCTTYPE       [CHAR]    (12)   = NULL,
@AFTERMARKET    [CHAR]    (1)    = 'N'
)
AS
BEGIN

SELECT 'USP_PURCHASE_ORDER_ORDERLN_CREATE',@QTYREQD, @QTYRCVD,@ITEMID AS SP_ORDERLN_CREATE_ITEMID
  DECLARE @AllOWINACTIVE   [CHAR]    (1)
  DECLARE @COUNT           [INTEGER]
  DECLARE @TRANSDATE       [DATETIME]
  DECLARE @RANGETYPE       [CHAR]    (1)
  DECLARE @LINENUM         [SMALLINT]
  DECLARE @BLANK           [CHAR]    (1)
  DECLARE @YES             [CHAR]    (1)
  DECLARE @NO              [CHAR]    (1)
  DECLARE @S               [CHAR]    (1)
  DECLARE @OUTQTY          [NUMERIC] (15,6)
  DECLARE @OUTCOST         [NUMERIC] (15,6)
  DECLARE @OUTTAX          [NUMERIC] (15,6)
  DECLARE @OUTORDERID      [INTEGER]
  DECLARE @OUTSECTION      [INTEGER] 
  DECLARE @OUTLINEID       [INTEGER]
  DECLARE @ACCTMETHOD      [VARCHAR] (12)
  DECLARE @CHGUOM          [VARCHAR] (12)
  DECLARE @REQPOVLINES     [CHAR]    (1)
  DECLARE @LINETOTAL       [NUMERIC] (15,6)
  DECLARE @VENDORITEMID    [INTEGER]  
  DECLARE @STARTTIME       [DATETIME]
  DECLARE @ENDTIME         [DATETIME]    
  DECLARE @EMPSTATUS       [VARCHAR] (12)
  DECLARE @EMPTIMEID       [INTEGER]     
  DECLARE @USERFLD1        [VARCHAR] (12)
  DECLARE @USERFLD2        [VARCHAR] (12)
  DECLARE @USERFLD3        [VARCHAR] (12)
  DECLARE @USERFLD4        [VARCHAR] (12)
  DECLARE @BINID           [VARCHAR] (12)
  DECLARE @PAYGRADETYPE    [CHAR]    
  DECLARE @VARIANCE        [NUMERIC] 
  DECLARE @REFORDERID      [INTEGER]
  DECLARE @REFSECTION      [INTEGER]
  DECLARE @SUBLINEID       [INTEGER]
  DECLARE @REFLINEID       [INTEGER]
--  DECLARE @QTYRCVD         [NUMERIC]
  DECLARE @ADDITTYPE       [CHAR]    (12)
  SET @TRANSDATE         = GETDATE()
  SET @YES               = CHAR(89)
  SET @NO                = CHAR(78)
  SET @BLANK             = CHAR(32)
  SET @S                 = CHAR(83)
  SET @ADDITTYPE         = NULLIF(@ADDITTYPE,@BLANK)
  SET @AFTERMARKET       = ISNULL(@AFTERMARKET,@NO)
  SET @TAXABLE           = ISNULL(@TAXABLE,@NO)
  SET @VENDORLINE        = ISNULL(@VENDORLINE,@NO)
  SET @HOURS             = ISNULL(@HOURS,0.00)
  SET @QTYREQD           = ISNULL(@QTYREQD,0.00)
  SET @QTYRCVD           = ISNULL(@QTYRCVD,0.00)
  SET @TAXAMT            = ISNULL(@TAXAMT,0.00)
  SET @REFLINEID         = ISNULL(@REFLINEID,0)
  SET @LINETOTAL         = ISNULL(@LINETOTAL,0)
  SET @CHGCATEG          = ISNULL(@CHGCATEG,'STANDARD')
  SET @LINESTATUS        = ISNULL(@LINESTATUS,'OPEN')
  SET @QTYUOM            = ISNULL(@QTYUOM,'EACH')
  SET @CHGDATE           = ISNULL(@CHGDATE,@TRANSDATE)
  SET @ACCTMETHOD        = [dbo].[TMT_TRIM]([dbo].[TMT_GLOBALS_GLBVALUE](@S, @SHOPID, 'ACCTMETHOD'))
  SET @REQPOVLINES       = [dbo].[TMT_TRIM]([dbo].[TMT_GLOBALS_GLBVALUE](@S, @SHOPID, 'REQPOVLINES'))
  SET @BINID             = ISNULL(@BINID,[dbo].[TMT_TRIM]([dbo].[TMT_GLOBALS_GLBVALUE](@S, @SHOPID, 'DFLTBIN')))

  IF @VENDORLINE = @YES
    BEGIN
      SET @CHGUOM           =  @CHGUOM
    END
  ELSE
    BEGIN
      SET @CHGUOM            = ISNULL(@CHGUOM,[dbo].[TMT_TRIM]([dbo].[TMT_GLOBALS_GLBVALUE](@S, @SHOPID, 'SHOPCURRENCY')))
    END
  IF @LINETYPE = 'PART'
   BEGIN
      IF ISNULL(@ITEMID,-1) IN (-1,0)
        BEGIN
          SELECT @ITEMID      = [dbo].[TMT_PARTID](@PARTNUMBER,
                                                   @SHOPID,
                                                   @MFGCODE,
                                                   @NO)
        END
      ELSE  
      IF ISNULL(@ITEMID,-1) > 0 AND 
         ISNULL(@PARTNUMBER,@BLANK) = @BLANK
        BEGIN
          SELECT @PARTNUMBER   = [dbo].[TMT_PARTNUMBER](NULL,
                                                        @ITEMID, 
                                                        @NO)
    
        END

      IF ISNULL(@DESCRIP,@BLANK) = @BLANK
        BEGIN
          SELECT @DESCRIP = [DESCRIP]
          FROM [dbo].[ITEM] (NOLOCK)
          WHERE ITEMID = @ITEMID   
        END

      IF ISNULL(@ACCTTYPE,@BLANK) = @BLANK
        BEGIN
          SELECT @ACCTTYPE = [ACCTTYPE]
          FROM [dbo].[ITEM] (NOLOCK)
          WHERE ITEMID = @ITEMID    
        END

      IF ISNULL(@COMPCODE,@BLANK) = @BLANK
        BEGIN
          SELECT @COMPCODE   = [COMPCODE],
                 @COMPCDKEY  = [COMPCDKEY]
          FROM [dbo].[ITEM] (NOLOCK)
          WHERE ITEMID = @ITEMID 
        END

      IF ISNULL(@MFGCODE,@BLANK) = @BLANK
        BEGIN
          SELECT @MFGCODE = [MFGCODE]
          FROM [dbo].[ITEM] (NOLOCK)
          WHERE ITEMID = @ITEMID    
        END

     IF @VENDORLINE = @YES AND 
        ISNULL(@ACCTMETHOD, @BLANK) = @BLANK
          BEGIN
            SET @VENDORITEMID = @ITEMID
          END
              
             
      EXEC [dbo].[SP_RMVITEMINV]  @ITEMID, 
                                  @BINID, 
                                  @QTYREQD

    -- IF ISNULL(@LINETOTAL,-1) = -1
    --   BEGIN
    --     SET @LINETOTAL  = 
    --   END
   END  -- PARTS



  SELECT @LINENUM =  [dbo].[TMT_INCREMENT](ISNULL([LINEID],0))
  FROM [dbo].[ORDERLN] (NOLOCK)
  WHERE [ORDERID] = @ORDERID AND
        [SECTION] = @SECTION AND
        [LINEID]  = @LINEID
  
  



  EXEC [dbo].[SP_ORDERLN_CREATE]  @LINEID OUTPUT, 
                                  @ORDERID, 
                                  @SECTION, 
                                  @LINEID, 
                                  @LINENUM, 
                                  @LINETYPE, 
                                  @LINESTATUS, 
                                  @SHOPID, 
                                  @PARTNUMBER, 
                                  @COMPCDKEY, 
                                  @COMPCODE, 
                                  @DESCRIP, 
                                  @MECHANIC, 
                                  @VENDORLINE, 
                                  @HOURS, 
                                  @QTYREQD, 
                                  @QTYRCVD, 
                                  @QTYUOM, 
                                  @CHGAMT, 
                                  @CHGUOM, 
                                  @CHGCATEG, 
                                  @ADDITTYPE, 
                                  @TAXABLE, 
                                  @TAXAMT, 
                                  @REFORDERID, 
                                  @REFSECTION, 
                                  @SUBLINEID, 
                                  @CHGDATE, 
                                  @REFLINEID, 
                                  @ACCTTYPE, 
                                  @PAYGRADETYPE, 
                                  @VARIANCE, 
                                  @LINETOTAL, 
                                  @AFTERMARKET, 
                                  @STARTTIME, 
                                  @ENDTIME, 
                                  @EMPSTATUS, 
                                  @EMPTIMEID, 
                                  @USERFLD1, 
                                  @USERFLD2, 
                                  @USERFLD3, 
                                  @USERFLD4, 
                                  @MFGCODE, 
                                  @ITEMID, 
                                  @VENDORITEMID
  
     IF (@VENDORLINE = @NO) AND 
        (ISNULL(@ITEMID,-1) > -1)
      BEGIN
        EXEC [dbo].[SP_RMVITEMCOST]  @BINID, 
                                     @ITEMID, 
                                     @QTYRCVD, 
                                     @CHGAMT, 
                                     @TAXAMT, 
                                     @ORDERID, 
                                     @SECTION, 
                                     @LINEID, 
                                     NULL, 
                                     NULL, 
                                     NULL, 
                                     @TRANSDATE, 
                                     @OUTQTY  OUTPUT, 
                                     @OUTCOST OUTPUT, 
                                     @OUTTAX  OUTPUT


       -- SET @QTYREQD = (@QTYREQD * -1) -- make into negative
        EXEC [dbo].[SP_RECALC_ITEM]  @ITEMID, 
                                     @QTYRCVD, -- make into negative before call this
                                     @CHGAMT, 
                                     @TAXAMT 
      END
  
END
GO
