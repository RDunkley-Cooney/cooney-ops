----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  CREATED  7/25/2013 SK (PCR: 9126)
---  MODIFIED 4/18/2014 SK (PCR: 9568) - removed ERRORID 517 checking reports only status
----------------------------------
CREATE PROCEDURE [dbo].[USP_UNITNOTES_CREATE]
       @ERRORID [INTEGER] OUTPUT
      ,@UNITNOTESID [INTEGER] OUTPUT
      ,@UNITID [INTEGER]
      ,@UNOTES [VARCHAR](MAX)
      ,@MODIFIEDBY [VARCHAR](40) = NULL
AS 
       BEGIN
             DECLARE @MODIFIED [SMALLDATETIME]
             DECLARE @NO [CHAR](1)
             DECLARE @YES [CHAR](1)
             DECLARE @BLANK [CHAR](1)  

             SET @YES = CHAR(89)
             SET @NO = CHAR(78)
             SET @BLANK = CHAR(32)                        
             SELECT @MODIFIEDBY = ISNULL(@MODIFIEDBY, SUSER_SNAME())
             SET @ERRORID = 0
		
		-- LOOKUP UNITNOTESID
             IF ISNULL(@UNITNOTESID, -1) < 1 
                BEGIN
                      SELECT  @UNITNOTESID = [UNITNOTESID]
                      FROM    [dbo].[UNITNOTES] WITH ( NOLOCK )
                      WHERE   [UNITID] = @UNITID
                END

		-- VALIDATE UNITID
             IF NOT EXISTS ( SELECT [UNITID]
                             FROM   [dbo].[UNITS] WITH ( NOLOCK )
                             WHERE  [UNITID] = @UNITID
                                    AND [ACTIVECODE] = @YES ) 
                BEGIN
                      SET @ERRORID = 517 -- INVALID UNITID
                      GOTO THEEND
                END


		-- CREATE UNITNOTES
             IF ISNULL(@UNITNOTESID, -1) < 1 
                BEGIN
                      INSERT  INTO [dbo].[UNITNOTES]
                              ( 
                               [UNITID]
                              ,[UNOTES]
                              ,[MODIFIED]
                              ,[MODIFIEDBY]
                              )
                      VALUES  ( 
                               @UNITID
                              ,@UNOTES
                              ,@MODIFIED
                              ,@MODIFIEDBY
                              )

                      SET @UNITNOTESID = SCOPE_IDENTITY()

                END
             BEGIN
                   UPDATE [dbo].[UNITNOTES]
                   SET    [UNITID] = @UNITID
                         ,[UNOTES] = @UNOTES
                         ,[MODIFIED] = @MODIFIED
                         ,[MODIFIEDBY] = @MODIFIEDBY
                   WHERE  [UNITNOTESID] = @UNITNOTESID
             END

             THEEND:

       END
GO
