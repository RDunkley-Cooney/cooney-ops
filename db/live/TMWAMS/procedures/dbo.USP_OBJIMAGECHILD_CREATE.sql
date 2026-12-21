----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 11/13/2014  MB CASE:C797354
---  The fix for this issue was first released in Cumulative Update 5 for SQL Server 2008 R2 
---  Service Pack 1. For more information about how to obtain this cumulative update package, 
---  click the following article number to view the article in the Microsoft Knowledge Base: 
---  2659694 Cumulative Update package 5 for SQL Server 2008 R2 Service Pack 1 
---  http://support.microsoft.com/kb/2567616
--- CHANGED 10/22/2013  MB  Use Scope_IDENITY NOT @@IDENITY
---  CHANGED 04/10/2013 MB
---  CHANGED 10/25/2010  MB
---  CHANGED 10/20/2010 SK
---  CHANGED 09/11/2003 MB
----------------------------------
CREATE PROCEDURE [dbo].[USP_OBJIMAGECHILD_CREATE]
		(
			@ERRORID [INTEGER] OUTPUT ,
			@OBJCHILDID [INTEGER] OUTPUT ,
			@OBJIMAGE [IMAGE] ,
			@ALTOBJIMAGE [IMAGE] = NULL ,
			@MODIFIEDBY [VARCHAR](40) = NULL
      
		)
AS 
		BEGIN
				DECLARE	@COUNT [INTEGER]
				DECLARE	@MODIFIED [DATETIME]
				DECLARE	@OBJCHILDVALUES TABLE ( [OBJCHILDID] [INTEGER] )				
				SET @MODIFIED = GETDATE()
				SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SUSER_SNAME())
				SET @COUNT = -1
				SET @ERRORID = 0

-- ALREADY EXIST?
				SELECT	@COUNT = ISNULL(COUNT(1), -1)
				FROM		[dbo].[OBJIMAGECHILD]
				WHERE		[OBJCHILDID] = ISNULL(@OBJCHILDID, -1)

				IF @COUNT <= 0 
						BEGIN
								INSERT	INTO [OBJIMAGECHILD]
												( [OBJIMAGE], [ALTOBJIMAGE] )
								OUTPUT	INSERTED.OBJCHILDID
												INTO @OBJCHILDVALUES
								VALUES	( @OBJIMAGE, @ALTOBJIMAGE )
								
								SELECT	@OBJCHILDID = OBJCHILDID
								FROM		@OBJCHILDVALUES
                     
								IF ISNULL(@OBJCHILDID, -1) = -1 
										BEGIN 
												SELECT	@OBJCHILDID = SCOPE_IDENTITY()
										END
						END
				ELSE 
						BEGIN
								UPDATE	[OBJIMAGECHILD]
								SET			[OBJIMAGE] = @OBJIMAGE ,
												[ALTOBJIMAGE] = @ALTOBJIMAGE
								WHERE		[OBJCHILDID] = @OBJCHILDID
								SELECT	@OBJCHILDID = @OBJCHILDID
						END
		END
GO
