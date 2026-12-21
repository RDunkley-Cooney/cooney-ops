----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  CHANGED 1/24/2015  RA PTS: 86400 : Added Posted Date for marking EMPTTIME records as processed
---  CHANGED 8/14/2012  MB PCR:7242 
---  CREATED 4/30/2012 MB (PCR: 8194)
----------------------------------
CREATE PROCEDURE [dbo].[USP_EMPTIME_UPD]
       (
        @ERRORID [INTEGER] OUTPUT
       ,@EMPTIMEID [INTEGER]
       ,@EMPDRVID [INTEGER]
       ,@PAYROLLTIMEID [INTEGER] = NULL
       ,@STARTDATE [SMALLDATETIME] = NULL
       ,@ENDDATE [SMALLDATETIME] = NULL
       ,@STATUS [VARCHAR](12) = NULL
       ,@MODIFIEDBY [VARCHAR](40) = NULL
       ,@SHOPID [VARCHAR](12) = NULL
       ,@POSTED [SMALLDATETIME] = NULL 
       )
AS 
       BEGIN
             DECLARE @MODIFIED [SMALLDATETIME] 
             DECLARE @EMPID [CHAR](12)
             DECLARE @BLANK [CHAR](1)      
 
 
             SET @BLANK = CHAR(32) 
             SET @ERRORID = 0 	
             SET @MODIFIED = GETDATE()
             SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SYSTEM_USER)
      
     
             IF ISNULL(@STATUS, @BLANK) = @BLANK 
                BEGIN
                      IF ISNULL(@ENDDATE, '01/02/1901') <> '01/02/1901' 
                         BEGIN
                               SET @STATUS = 'CLOSED'
                         END
                      ELSE 
                         BEGIN
                               SET @STATUS = 'IDLE'
                         END             	
                END
      

      
             SELECT @EMPID = [EMPID]
             FROM   [dbo].[EMPLOYEE] WITH ( NOLOCK )
             WHERE  EMPDRVID = @EMPDRVID
      
      
             UPDATE [dbo].[EMPTIME]
             SET    [EMPID] = @EMPID
                   ,[STARTDATE] = @STARTDATE
                   ,[ENDDATE] = @ENDDATE
                   ,[STATUS] = @STATUS
                   ,[MODIFIED] = @MODIFIED
                   ,[MODIFIEDBY] = @MODIFIEDBY
                   ,[EMPDRVID] = @EMPDRVID
                   ,[PAYROLLTIMEID] = @PAYROLLTIMEID
                   ,[SHOPID] = @SHOPID
                   ,[POSTED] = @POSTED
             WHERE  [EMPTIMEID] = @EMPTIMEID      
      
      
       END
GO
