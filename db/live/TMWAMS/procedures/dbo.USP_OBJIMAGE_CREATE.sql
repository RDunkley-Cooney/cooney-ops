----------------------------------
--- TMT AMS from TMWSYSTEMS
---
--- CHANGED 11/13/2014  MB CASE:C797354
---  The fix for this issue was first released in Cumulative Update 5 for SQL Server 2008 R2 
---  Service Pack 1. For more information about how to obtain this cumulative update package, 
---  click the following article number to view the article in the Microsoft Knowledge Base: 
---  2659694 Cumulative Update package 5 for SQL Server 2008 R2 Service Pack 1 
---  http://support.microsoft.com/kb/2567616
---  CHANGED 08/08/2014 RA PTS :81259 Was not saving CISPUBLISH value
---  CHANGED 04/10/2013 MB
---  CHANGED 10/25/2010  MB
---  CHANGED 10/20/2010 SK
---  CHANGED 04/15/2006  MB
---  CHANGED 09/11/2003  MB
----------------------------------
CREATE PROCEDURE [dbo].[USP_OBJIMAGE_CREATE]
		(
			@ERRORID [INT] OUTPUT ,
			@OBJIMAGEID [INT] OUTPUT ,
			@OBTYPE [SMALLINT] ,
			@OBJID [INT] ,
			@DESCRIP [VARCHAR](100) ,
			@IMAGEFILENAME [VARCHAR](75) ,
			@OBJCHILDID [INT] = NULL ,
			@CISPUBLISH [CHAR](1) = NULL ,
			@MODIFIEDBY [VARCHAR](40) = NULL ,
			@PRIIMAGE [CHAR](1) = NULL
    )
AS 
		BEGIN
				DECLARE	@COUNT INT
				DECLARE	@CREATEDON [DATETIME]
				DECLARE	@OBJIMAGEVALUES TABLE
						(
							[OBJIMAGEID] [INTEGER]
						)								
				SET @CREATEDON = GETDATE()
--SET @MODIFIEDBY       = ISNULL(@MODIFIEDBY,SUSER_SNAME())
				SET @CISPUBLISH = ISNULL(@CISPUBLISH, 'N')
				SET @PRIIMAGE = ISNULL(@PRIIMAGE, 'N')
				SET @COUNT = -1
				SET @ERRORID = 0


-- ALREADY EXIST?
				SELECT	@COUNT = ISNULL(COUNT(1), -1)
				FROM		[DBO].[OBJIMAGE]
				WHERE		[OBJCHILDID] = ISNULL(@OBJCHILDID, -1)



				IF @COUNT <= 0 
						BEGIN
                
								INSERT	INTO [OBJIMAGE]
												( [OBTYPE] ,
													[OBJID] ,
													[DESCRIP] ,
													[IMAGEFILENAME] ,
													[OBJCHILDID] ,
													[CISPUBLISH] ,
													[CREATEDBY] ,
													[CREATEDON] ,
													[PRIIMAGE]
                        )
								OUTPUT	INSERTED.OBJIMAGEID
												INTO @OBJIMAGEVALUES
								VALUES	( @OBTYPE ,
													@OBJID ,
													@DESCRIP ,
													@IMAGEFILENAME ,
													@OBJCHILDID ,
													@CISPUBLISH ,
													@MODIFIEDBY ,
													@CREATEDON ,
													@PRIIMAGE
                        ) 
                         
								SELECT	@OBJIMAGEID = [OBJIMAGEID]
								FROM		@OBJIMAGEVALUES
                                  
                
              -- If using Pur  
								IF ISNULL(@OBJIMAGEID, -1) = -1 
										BEGIN
												SET @OBJIMAGEID = SCOPE_IDENTITY()                	
										END
                
                
						END
				ELSE 
						BEGIN
								UPDATE	[dbo].[OBJIMAGE]
								SET			[OBTYPE] = @OBTYPE ,
												[OBJID] = @OBJID ,
												[DESCRIP] = @DESCRIP ,
												[IMAGEFILENAME] = @IMAGEFILENAME ,
												[OBJCHILDID] = @OBJCHILDID ,
												PRIIMAGE = @PRIIMAGE ,
												CISPUBLISH = @CISPUBLISH
								WHERE		[OBJIMAGEID] = @OBJIMAGEID

								SELECT	@OBJIMAGEID = @OBJIMAGEID
						END
		END
GO
