----------------------------------
---  TMT AMS from TMWSYSTEMS
---  VERSION 15.10 SQL SCRIPT

---  1/18/2015 : : PTS 86148 RA 
---              New stubbed out procedure which is called from USP_ACCTTRANS_CREATE and is used to override AR accounts with ACCTTRAN and ATRANDET
---			     This procedure needs to be updated with custom code before it will update any transactions.
---
---  execute dbo.USP_ACCOUNTING_RULES_CUSTOM_GET 244361,'ModifiedBy'
---  
----------------------------------
CREATE PROCEDURE [dbo].[USP_ACCOUNTING_RULES_CUSTOM_GET]
    (
      @ORDERID [INT] = NULL ,
      @MODIFIEDBY [VARCHAR](40) = NULL 
    )
AS 
    BEGIN

-- Need to remove return before using this stored procedure
RETURN   

        DECLARE @MINROWID [INTEGER]
        DECLARE @MAXROWID [INTEGER]
        DECLARE @TRANSID [INTEGER]
        DECLARE @SECTION [INTEGER]
        DECLARE @LINEID [INTEGER]
        DECLARE @SHOPID VARCHAR(12)
        DECLARE @CUSTID [INTEGER]
        DECLARE @CUSTTYPE VARCHAR(12)
        DECLARE @REASONGRPCODE VARCHAR(12)
        DECLARE @AMOUNT NUMERIC(15, 2)
        DECLARE @CLOSEDATE SMALLDATETIME
        DECLARE @DEBITACCOUNTSTR VARCHAR(MAX)
        DECLARE @CREDITACCOUNTSTR VARCHAR(MAX)
        
        DECLARE @UNITTYPE VARCHAR(12)
        DECLARE @VENDORLINE VARCHAR(12)
        DECLARE @UNITACTIVITY VARCHAR(12)
        DECLARE @REPREASON VARCHAR(12)
        DECLARE @LINETYPE VARCHAR(12)
        DECLARE @CHGCATEG VARCHAR(12)
        DECLARE @COMPCODE VARCHAR(12)
        DECLARE @ORDERTYPE VARCHAR(12)
        DECLARE @SUBORDERTYPE VARCHAR(12)
        DECLARE @REASONGRP VARCHAR(12)
        DECLARE @SHOPDIVISION VARCHAR(12)
        DECLARE @SHOPCOSTCENTER VARCHAR(12)
        DECLARE @PAYMETHOD VARCHAR(12)
       
        DECLARE @TRANSACTIONS TABLE
            (
              [ROWID] [INTEGER] IDENTITY(1, 1) ,
              [ORDERID] [INTEGER] NULL ,
              [SECTION] [INTEGER] NULL ,
              [LINEID] [INTEGER] NULL ,
              [CLOSEDDATE] SMALLDATETIME NULL ,
              [CUSTID] INTEGER NULL ,
              [UNITID] INTEGER NULL ,
              [AMOUNT] [NUMERIC](15, 6) NULL ,
              [SHOPID] [VARCHAR](12) NULL ,
              [UNITTYPE] [VARCHAR](12) ,
              [VENDORLINE] [CHAR](1) ,
              [UNITACTIVITY] [VARCHAR](12) ,
              [REPREASON] [VARCHAR](12) ,
              [LINETYPE] [VARCHAR](12) ,
              [CHGCATEG] [VARCHAR](12) ,
              [COMPCODE] [VARCHAR](12) ,
              [ORDERTYPE] [VARCHAR](12) ,
              [SUBORDERTYPE] [VARCHAR](12) ,
              [REASONGRP] [VARCHAR](12) ,
              [SHOPDIVISION] [VARCHAR](12) ,
              [SHOPCOSTCENTER] [VARCHAR](12) ,
              [CUSTTYPE] [VARCHAR](12) ,
              [PAYMETHOD] [VARCHAR](12)
            )
    
        SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SYSTEM_USER)   

--Need to expand the select to define how  the order is processed
        --INSERT  INTO @TRANSACTIONS
        --        ( [ORDERID] ,
        --          [SECTION] ,
        --          [LINEID] ,
        --          [CLOSEDDATE] ,
        --          [CUSTID] ,
        --          [UNITID] ,
        --          [AMOUNT] ,
        --          [SHOPID] ,
        --          [UNITTYPE] ,
        --          [VENDORLINE] ,
        --          [UNITACTIVITY] ,
        --          [REPREASON] ,
        --          [LINETYPE] ,
        --          [CHGCATEG] ,
        --          [COMPCODE] ,
        --          [ORDERTYPE] ,
        --          [SUBORDERTYPE] ,
        --          [REASONGRP] ,
        --          [SHOPDIVISION] ,
        --          [SHOPCOSTCENTER] ,
        --          [CUSTTYPE] ,
        --          [PAYMETHOD]
        --        )
        --        SELECT 
        --        FROM   
        --        WHERE  

 
  --              SET NOCOUNT ON

  --              SELECT  @MINROWID = ISNULL(MIN([ROWID]), 1)
  --              FROM    @TRANSACTIONS
  --              SELECT  @MAXROWID = [dbo].[TMT_INCREMENT](ISNULL(MAX([ROWID]),
  --                                                            0))
  --              FROM    @TRANSACTIONS
      
  --              WHILE @MINROWID < @MAXROWID 
  --                  BEGIN  
  --                      SET @DEBITACCOUNTSTR = NULL
  --                      SET @CREDITACCOUNTSTR = NULL
                        

  --                      SELECT  @ORDERID = [ORDERID] ,
  --                              @SECTION = [SECTION] ,
  --                              @LINEID = [LINEID] ,
  --                              @CLOSEDATE = [CLOSEDDATE] ,
  --                              @CUSTTYPE = [CUSTTYPE] ,
  --                              @AMOUNT = CAST([AMOUNT] AS NUMERIC(15, 2)) ,
  --                              @SHOPID = [SHOPID] ,
  --                              @UNITTYPE = UNITTYPE ,
  --                              @VENDORLINE = VENDORLINE ,
  --                              @UNITACTIVITY = UNITACTIVITY ,
  --                              @REPREASON = REPREASON ,
  --                              @LINETYPE = LINETYPE ,
  --                              @CHGCATEG = CHGCATEG ,
  --                              @COMPCODE = [COMPCODE] ,
  --                              @ORDERTYPE = [ordertype] ,
  --                              @SUBORDERTYPE = [SUBORDERTYPE] ,
  --                              @REASONGRP = [REASONGRP] ,
  --                              @SHOPDIVISION = [SHOPDIVISION] ,
  --                              @SHOPCOSTCENTER = [SHOPCOSTCENTER] ,
  --                              @PAYMETHOD = [PAYMETHOD] ,
  --                              @LINEID = [LINEID]
  --                      FROM    @TRANSACTIONS
  --                      WHERE   [ROWID] = @MINROWID

                        
  ----SHOULD ONLY DO THIS IF A DEBIT AND CREDIT ACCOUNT IS FOUND
  ----If the account number is updated, need to delete the ACCTTRAN records and create new ones.
  --                      IF @DEBITACCOUNTSTR IS NOT NULL 
  --                          BEGIN

  --                              DELETE  FROM DBO.[ACCTTRAN]
  --                              WHERE   [ORDERID] = @ORDERID
  --                                      AND [SECTION] = @SECTION
  --                                      AND [LINEID] = @LINEID
    

  --                              SET @TRANSID = -1
          
  --                              IF ISNULL(@TRANSID, -1) = -1 
  --                                  BEGIN
  --                                      EXEC [dbo].[SP_NEXT_GEN_ACCTTRAN_TRANSID] 1,
  --                                          @TRANSID OUTPUT
  --                                      EXEC [dbo].[USP_ACCTTRAN_INS] @TRANSID,
  --                                          @CLOSEDATE, @ORDERID, NULL,
  --                                          @SECTION, @LINEID, @ORDERTYPE,
  --                                          @MODIFIEDBY
  --                                  END

  --                              IF ISNULL(@TRANSID, -1) <> -1 
  --                                  BEGIN
  --                                      IF NOT EXISTS ( SELECT
  --                                                            [TRANSID]
  --                                                      FROM  [dbo].[ATRANDET]
  --                                                            WITH ( NOLOCK )
  --                                                      WHERE [TRANSID] = @TRANSID
  --                                                            AND [ACCOUNTID] = @DEBITACCOUNTSTR
  --                                                            AND [TRNSACTTYPE] = 'D' ) 
  --                                          BEGIN
  --                                              EXEC [dbo].[USP_ATRANDET_INS] @TRANSID,
  --                                                  @DEBITACCOUNTSTR, 'D',
  --                                                  @MODIFIEDBY,
  --                                                  @DEBITACCOUNTSTR
  --                                          END
                                    
  --                                      IF NOT EXISTS ( SELECT
  --                                                            [TRANSID]
  --                                                      FROM  [dbo].[ATRANDET]
  --                                                            WITH ( NOLOCK )
  --                                                      WHERE [TRANSID] = @TRANSID
  --                                                            AND [ACCOUNTID] = @CREDITACCOUNTSTR
  --                                                            AND [TRNSACTTYPE] = 'C' ) 
  --                                          BEGIN
  --                                              EXEC [dbo].[USP_ATRANDET_INS] @TRANSID,
  --                                                  @CREDITACCOUNTSTR, 'C',
  --                                                  @MODIFIEDBY,
  --                                                  @CREDITACCOUNTSTR
  --                                          END
                                    
  --                                  END
  --                          END
   
  --                      SET @MINROWID = [dbo].[TMT_INCREMENT](@MINROWID)
  --                  END 
        
                SET NOCOUNT OFF

    END
GO
