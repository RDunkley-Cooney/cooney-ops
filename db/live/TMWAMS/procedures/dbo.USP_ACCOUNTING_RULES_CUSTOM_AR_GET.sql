----------------------------------
---  TMT AMS from TMWSYSTEMS
---  VERSION 15.10 SQL SCRIPT

---  1/18/2015 : PTS 86148 RA 
---              New stubbed out procedure which is called from USP_ACCTTRANS_CREATE and is used to override AR accounts with ACCTTRAN and ATRANDET
---			     This procedure needs to be updated with custom code before it will update any transactions.
---
---  execute dbo.USP_ACCOUNTING_RULES_CUSTOM_AR_GET 243216,'ModifiedBy'
---  
----------------------------------
CREATE PROCEDURE [dbo].[USP_ACCOUNTING_RULES_CUSTOM_AR_GET]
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
        DECLARE @ORDERTYPE VARCHAR(12)
        DECLARE @CLOSEDATE SMALLDATETIME
        DECLARE @DEBITACCOUNTSTR VARCHAR(MAX)
        DECLARE @CREDITACCOUNTSTR VARCHAR(MAX)
        DECLARE @PROCESSED INTEGER 
       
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
              [REASONGRPCODE] [VARCHAR](12) ,
              [CUSTTYPE] [VARCHAR](12)
            )

        SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SYSTEM_USER)   
        SET @ORDERTYPE = 'INVOICE' 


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
        --          [REASONGRPCODE] ,
        --          [CUSTTYPE]
        --        )
        --        SELECT  
        --        FROM    
        --        WHERE ORDERTYPE = @ORDERTYPE  


        --SET NOCOUNT ON
        
        --SELECT  @MINROWID = ISNULL(MIN([ROWID]), 1)
        --FROM    @TRANSACTIONS
        --SELECT  @MAXROWID = [dbo].[TMT_INCREMENT](ISNULL(MAX([ROWID]), 0))
        --FROM    @SETTLEMENTS
      
        --WHILE @MINROWID < @MAXROWID 
        --    BEGIN  
        --        SET @DEBITACCOUNTSTR = NULL
        --        SET @CREDITACCOUNTSTR = NULL
        --        SELECT  @ORDERID = [ORDERID] ,
        --                @SECTION = [SECTION] ,
        --                @LINEID = [LINEID] ,
        --                @CLOSEDATE = [CLOSEDDATE] ,
        --                @CUSTTYPE = [CUSTTYPE] ,
        --                @AMOUNT = CAST([AMOUNT] AS NUMERIC(15, 2)) ,
        --                @SHOPID = [SHOPID] ,
        --                @REASONGRPCODE = [REASONGRPCODE]
        --        FROM    @TRANSACTIONS
        --        WHERE   [ROWID] = @MINROWID

--If the account number is updated, need to delete the ACCTTRAN records and create new ones.
        --        IF @DEBITACCOUNTSTR IS NOT NULL 
        --            BEGIN

        --                DELETE  FROM DBO.[ACCTTRAN]
        --                WHERE   [ORDERID] = @ORDERID
        --                        AND [SECTION] = @SECTION
        --                        AND [LINEID] = @LINEID
    
        --                SET @TRANSID = -1
          
        --                IF ISNULL(@TRANSID, -1) = -1 
        --                    BEGIN
        --                        EXEC [dbo].[SP_NEXT_GEN_ACCTTRAN_TRANSID] 1,
        --                            @TRANSID OUTPUT
        --                        EXEC [dbo].[USP_ACCTTRAN_INS] @TRANSID,
        --                            @CLOSEDATE, @ORDERID, NULL, @SECTION,
        --                            @LINEID, @ORDERTYPE, @MODIFIEDBY
        --                    END

        --                IF ISNULL(@TRANSID, -1) <> -1 
        --                    BEGIN
        --                        IF NOT EXISTS ( SELECT  [TRANSID]
        --                                        FROM    [dbo].[ATRANDET] WITH ( NOLOCK )
        --                                        WHERE   [TRANSID] = @TRANSID
        --                                                AND [ACCOUNTID] = @DEBITACCOUNTSTR
        --                                                AND [TRNSACTTYPE] = 'D' ) 
        --                            BEGIN
        --                                EXEC [dbo].[USP_ATRANDET_INS] @TRANSID,
        --                                    @DEBITACCOUNTSTR, 'D', @MODIFIEDBY,
        --                                    @DEBITACCOUNTSTR
        --                            END
                                    
        --                        IF NOT EXISTS ( SELECT  [TRANSID]
        --                                        FROM    [dbo].[ATRANDET] WITH ( NOLOCK )
        --                                        WHERE   [TRANSID] = @TRANSID
        --                                                AND [ACCOUNTID] = @CREDITACCOUNTSTR
        --                                                AND [TRNSACTTYPE] = 'C' ) 
        --                            BEGIN
        --                                EXEC [dbo].[USP_ATRANDET_INS] @TRANSID,
        --                                    @CREDITACCOUNTSTR, 'C',
        --                                    @MODIFIEDBY, @CREDITACCOUNTSTR
        --                            END
                                    
        --                    END
        --            END
   
        --        SET @MINROWID = [dbo].[TMT_INCREMENT](@MINROWID)
        --    END 
        
        SET NOCOUNT OFF
    END
GO
