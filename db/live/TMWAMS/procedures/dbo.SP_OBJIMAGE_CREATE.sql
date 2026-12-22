----------------------------------
---       TRANSMAN / SQL
--- CHANGED 11/25/2014  MB PTS:C797354
---  The fix for this issue was first released in Cumulative Update 5 for SQL Server 2008 R2 
---  Service Pack 1. For more information about how to obtain this cumulative update package, 
---  click the following article number to view the article in the Microsoft Knowledge Base: 
---  2659694 Cumulative Update package 5 for SQL Server 2008 R2 Service Pack 1 
---  http://support.microsoft.com/kb/2567616
---  CHANGED 03/06/2014  BP PCR 9259 support for PRIIMAGE logic, corrected idenitity call
---  CHANGED 04/15/2006  MB
---  CHANGED 09/11/2003  MB
----------------------------------
CREATE PROCEDURE [dbo].[SP_OBJIMAGE_CREATE]
		(
			@OBJIMAGEID INT = NULL ,
			@OBTYPE SMALLINT ,
			@OBJID INT ,
			@DESCRIP VARCHAR(100) ,
			@IMAGEFILENAME VARCHAR(75) ,
			@OBJCHILDID INT = NULL ,
			@RETURN INT OUTPUT ,
			@CISPUBLISH CHAR(1) = 'N'
		)
AS 
		BEGIN
				DECLARE	@PRIIMAGE CHAR(1)
				DECLARE	@ERRORID INT
				DECLARE	@MODIFIEDBY [VARCHAR](36)
				SET @ERRORID = 0
				SET @CISPUBLISH = ISNULL(@CISPUBLISH,'N')


				IF ( SELECT	COUNT(1)
						 FROM		[DBO].[OBJIMAGE] (NOLOCK)
						 WHERE	[OBTYPE] = @OBTYPE
										AND [OBJID] = @OBJID
					 ) = 0 
						BEGIN
								SET @PRIIMAGE = 'Y'
						END
				ELSE 
						BEGIN
								SET @PRIIMAGE = 'N'
						END


				EXECUTE [dbo].[USP_OBJIMAGE_CREATE] @ERRORID OUTPUT, @RETURN OUTPUT,
						@OBTYPE, @OBJID, @DESCRIP, @IMAGEFILENAME, @OBJCHILDID,
						@CISPUBLISH, @MODIFIEDBY, @PRIIMAGE





		END
GO
