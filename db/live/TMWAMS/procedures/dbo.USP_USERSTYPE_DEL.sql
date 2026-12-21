----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  CREATED 08/06/2013  SK
----------------------------------
CREATE  PROCEDURE [dbo].[USP_USERSTYPE_DEL] ( @USERSID [INTEGER] )
AS
BEGIN

DELETE  FROM [dbo].[USERSTYPE]
WHERE   [USERSID] = @USERSID

END
GO
