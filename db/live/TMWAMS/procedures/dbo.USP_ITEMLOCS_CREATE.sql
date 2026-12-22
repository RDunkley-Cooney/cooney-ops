/*
begin transaction
declare @p1 int
set @p1=NULL
declare @p2 int
set @p2=-1
exec USP_ITEMLOCS_CREATE @ERRORID=@p1 output,@ITEMLOCSID=@p2 output,@SHOPID='BUDINI',@BINID='new default bin',@DESCRIP='this is the default bin',@STORECORES='N'
select @p1, @p2
select * from ITEMLOCS
rollback transaction



*/

----------------------------------
--- TMT AMS from TMWSYSTEMS
---
--- CHANGED 9/21/2013  MB PCR:XXXXX
---  CHANGED 9/11/2013 GR (PCR: XXXX)
---  CREATED 9/11/2013 GR (PCR: XXXX)
----------------------------------
CREATE PROCEDURE [dbo].[USP_ITEMLOCS_CREATE]
       (
        @ERRORID [INTEGER] OUTPUT
       ,@ITEMLOCSID [INTEGER] OUTPUT
       ,@SHOPID [VARCHAR](12)
       ,@BINID [VARCHAR](12)
       ,@DESCRIP [VARCHAR](60) = NULL
       ,@STORECORES [CHAR](1) = NULL
       ,@MODIFIEDBY [VARCHAR](40) = NULL 
       )
AS 
       BEGIN
             DECLARE @MODE [BIT]
             DECLARE @MODIFIED [SMALLDATETIME] 
             DECLARE @YES [CHAR](1)
             DECLARE @NO [CHAR](1)
             DECLARE @BLANK [CHAR](1)             
             SET @MODE = 1  -- 0 = Insert / 1 = Update
             SET @ERRORID = 0
             SET @YES = CHAR(89)
             SET @NO = CHAR(78)
             SET @BLANK = CHAR(32)             
             SET @MODIFIEDBY = COALESCE(@MODIFIEDBY, SYSTEM_USER)
             SET @MODIFIED = COALESCE(@MODIFIED, CAST(GETDATE() AS SMALLDATETIME))
             SET @STORECORES = ISNULL(@STORECORES, @NO)
             SET @SHOPID = UPPER(@SHOPID)
             SET @BINID = UPPER(@BINID)
    

            IF NOT EXISTS ( SELECT  [SHOPID]
                            FROM    [dbo].[SHOP] (NOLOCK)
                            WHERE   [SHOPID] = @SHOPID
                                    AND [ACTIVECODE] = @YES ) 
               BEGIN
                     SET @ERRORID = 512 -- INVALID SHOPID
                     GOTO THEEXIT
               END    
    
    
    --if itemlocsid is -1 ,make sure binid doesn't already exist
    IF ISNULL(@ITEMLOCSID, -1) = -1 
       BEGIN
             SELECT @ITEMLOCSID = [ITEMLOCSID]
             FROM   [dbo].[ITEMLOCS] WITH ( NOLOCK )
             WHERE  BINID = @BINID
                    AND SHOPID = @SHOPID   
                                   
             IF ISNULL(@ITEMLOCSID, -1) = -1 
                BEGIN
                      SET @MODE = 0
                END
             ELSE 
                BEGIN
                    SET @MODE = 1 -- Bin already exists but update everything else
                
                     -- SET @ERRORID = 99999 --BINID ALREADY EXISTS in this shop
                     -- GOTO THEEXIT
                END
       END


            
            
             IF @MODE = 0 
                BEGIN
                      INSERT  INTO [dbo].[ITEMLOCS]
                              ( 
                               [SHOPID]
                              ,[BINID]
                              ,[DESCRIP]
                              ,[STORECORES]
                              ,[MODIFIED]
                              ,[MODIFIEDBY]
                          
                              )
                      VALUES  ( 
                               @SHOPID
                              ,@BINID
                              ,@DESCRIP
                              ,@STORECORES
                              ,@MODIFIED
                              ,@MODIFIEDBY                            
                              )
                                            
                      SET @ITEMLOCSID = SCOPE_IDENTITY()                                                                               
                                            
                END
       ELSE
       IF @MODE = 1 
          BEGIN
          
             IF ( SELECT  COUNT(1)
                  FROM    [dbo].[ITEMLOCS] WITH ( NOLOCK )
                  WHERE   ITEMLOCSID = @ITEMLOCSID
                ) > 0 
                BEGIN          
                UPDATE  [dbo].[ITEMLOCS]
                SET     [DESCRIP] = @DESCRIP
                       ,[STORECORES] = @STORECORES
                       ,[MODIFIED] = @MODIFIED
                       ,[MODIFIEDBY] = @MODIFIEDBY
                WHERE   [ITEMLOCSID] = @ITEMLOCSID
                END
                ELSE
                BEGIN
                      SET @ERRORID = 832 --ITEMLOCSID DNE
                      GOTO THEEXIT                
                END

          END
    
       THEEXIT:
   END
GO
