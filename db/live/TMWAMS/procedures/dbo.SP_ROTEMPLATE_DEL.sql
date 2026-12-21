----------------------------------
--- TRANSMAN FOR WINDOWS
--- VERSION 8.00 SQL SCRIPT
---   TMT800_Script1.sql
---  CHANGED 08/01/2005  MB
----------------------------------
CREATE PROCEDURE [dbo].[SP_ROTEMPLATE_DEL]
(
  @ORDERID int
)
AS
BEGIN
 DELETE FROM [dbo].[ROTEMPLATE]
 WHERE ORDERID = @ORDERID 
END
GO
