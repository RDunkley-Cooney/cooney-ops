----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.20.00 SQL SCRIPT
--- TMT1230_Script04.sql
--- CHANGED 1/16/2012  MB PCR:7125
--- CHANGED 8/4/2011  MB PCR:7125
--- CREATED 08/08/2008 MB
----------------------------------
CREATE PROCEDURE [dbo].[USP_CUSTOMERPAYGRADE_INS]
    (
      @ERRORID    [INTEGER] OUTPUT ,    
      @CUSTOMERPAYGRADEID [INTEGER] OUTPUT ,
      @CUSTID [INTEGER] ,
      @UNITTYPE [VARCHAR](12) ,
      @PAYGRADEID [VARCHAR](12) = NULL ,
      @ACTIVECODE [CHAR](1) = NULL,
      @REPSITE    [VARCHAR](12) =  NULL,
      @MODIFIEDBY [VARCHAR](40) = NULL,
      @PRICETBLID [INTEGER] = NULL
    )
AS 
    BEGIN
        DECLARE @MODIFIED   [SMALLDATETIME]
        DECLARE @YES [CHAR](1)
        DECLARE @NO [CHAR](1)
        DECLARE @BLANK [CHAR](1)        
  
        SET @BLANK = CHAR(32)        
        SET @NO = CHAR(78)
        SET @YES = CHAR(89)            
        SET @ERRORID = 0  
        
        
              
        SET @MODIFIED = GETDATE()        
        SET @ACTIVECODE = ISNULL(UPPER(@ACTIVECODE), @YES)
        SET @MODIFIEDBY     = ISNULL(@MODIFIEDBY,SUSER_SNAME())         
        SET @UNITTYPE = [dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](UPPER(@UNITTYPE)))
        SET @PAYGRADEID = NULLIF([dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](UPPER(@PAYGRADEID))),@BLANK)
        SET @REPSITE = [dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](UPPER(@REPSITE)))
        SET @PRICETBLID = NULLIF(NULLIF(@PRICETBLID,-1),0)
        

  IF ISNULL(@PRICETBLID, -1 ) <> -1 AND 
     ISNULL(@PAYGRADEID, @BLANK ) <> @BLANK
    BEGIN  
         SELECT @ERRORID = 633  --'CANNOT HAVE BOTH PRICETABLE AND PAYGRADEID'
       GOTO THEEXIT      
    END



  IF ISNULL(@PRICETBLID, -1 ) <> -1
    BEGIN
         IF (SELECT COUNT([PRICETBLID])
                         FROM [dbo].[PRICETBL]  (NOLOCK) 
                         WHERE [PRICETBLID] = @PRICETBLID) = 0
      BEGIN
         SELECT @ERRORID = 609  --'Invalid PRICETABLE'
       GOTO THEEXIT
      END
    END        
        
        

   IF (SELECT COUNT([CUSTID])
                   FROM [dbo].[CUSTOMERS]  (NOLOCK) 
                   WHERE [CUSTID] = @CUSTID) = 0
    BEGIN
       SELECT @ERRORID = 598  --'Customer Does not exist  '
     GOTO THEEXIT
    END



  IF ISNULL(@PAYGRADEID, @BLANK ) <> @BLANK
    BEGIN
         IF (SELECT COUNT([PAYGRADEID])
                         FROM [dbo].[PAYGRADE]  (NOLOCK) 
                         WHERE [PAYGRADEID] = @PAYGRADEID) = 0
      BEGIN
         SELECT @ERRORID = 567  --'Invalid PAYGRADEID'
       GOTO THEEXIT
      END
    END



    IF UPPER(ISNULL(@ACTIVECODE, @YES)) NOT IN ( @NO, @YES ) 
      BEGIN
        SELECT  @ERRORID = 575  --'ActiveCode must be Y/N'
        GOTO THEEXIT
      END
        
        
  
  IF ISNULL(@REPSITE, @BLANK ) <> @BLANK
    BEGIN
      IF [dbo].[TMT_CDKEYTYP_ISVALID] ('REPAIRSITE',@REPSITE) = 0
        BEGIN
           SELECT @ERRORID = 626  --'REPAIRSITE type not found in TMTCodes'
         GOTO THEEXIT
        END
     END  
  
  
  IF ISNULL(@UNITTYPE, @BLANK ) <> @BLANK
    BEGIN  
      IF [dbo].[TMT_CDKEYTYP_ISVALID] ('UNITTYPE',@UNITTYPE) = 0  
        BEGIN
           SELECT @ERRORID = 588  --'UNITTYPE type not found in TMTCodes'
         GOTO THEEXIT
        END          
        
    END    

        INSERT  INTO [dbo].[CUSTOMERPAYGRADE]
                ( CUSTID ,
                  UNITTYPE ,
                  PAYGRADEID ,
                  ACTIVECODE,
                  REPSITE,                  
                  PRICETBLID,
                  MODIFIED,
                  MODIFIEDBY
                )
        VALUES  ( @CUSTID ,
                  @UNITTYPE ,
                  @PAYGRADEID ,
                  @ACTIVECODE,
                  @REPSITE,
                  @PRICETBLID,
                  @MODIFIED,
                  @MODIFIEDBY                  
                )
        SET @CUSTOMERPAYGRADEID = SCOPE_IDENTITY()



     THEEXIT:

    END
GO
