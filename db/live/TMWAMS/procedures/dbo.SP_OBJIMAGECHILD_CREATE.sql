----------------------------------
--- TRANSMAN FOR WINDOWS
--- CHANGED 11/25/2014  MB PTS:C797354
---  The fix for this issue was first released in Cumulative Update 5 for SQL Server 2008 R2 
---  Service Pack 1. For more information about how to obtain this cumulative update package, 
---  click the following article number to view the article in the Microsoft Knowledge Base: 
---  2659694 Cumulative Update package 5 for SQL Server 2008 R2 Service Pack 1 
---  http://support.microsoft.com/kb/2567616
---  CHANGED 09/11/2003 MB
----------------------------------
CREATE PROCEDURE [dbo].[SP_OBJIMAGECHILD_CREATE]
		(
			@OBJIMAGE IMAGE ,
			@OBJCHILDID INT = NULL ,
			@RETURN INT OUTPUT
		)
AS 
		BEGIN
				DECLARE	@ERRORID INT
				DECLARE	@MODIFIEDBY [VARCHAR](36)
				DECLARE	@ALTOBJIMAGE [VARCHAR](MAX)
				SET @ERRORID = 0


				EXECUTE [dbo].[USP_OBJIMAGECHILD_CREATE] @ERRORID OUTPUT,
						@RETURN OUTPUT, @OBJIMAGE, NULL, @MODIFIEDBY
		END
GO
