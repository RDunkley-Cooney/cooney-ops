----------------------------------
--- Transman/SQL
--- VERSION 9.00 SQL SCRIPT
--- TMT900_Script19.SQL
--- Created 09/11/2007  CS
----------------------------------
CREATE PROCEDURE [dbo].[USP_POSREPORTMENU_DEL]
(
@ID  [INTEGER]
)
AS
BEGIN
DELETE FROM [dbo].[POSREPORTMENU]
WHERE [ID] = @ID
DELETE FROM [dbo].[POSREPORTS]
WHERE [SECTIONID] = @ID
END
GO
