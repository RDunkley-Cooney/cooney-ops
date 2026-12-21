----------------------------------
--- Transman/SQL
--- VERSION 9.00 SQL SCRIPT
--- TMT900_Script19.SQL
--- Created 09/11/2007  CS
----------------------------------
CREATE PROCEDURE [dbo].[USP_POSREPORTMENU_UPD]
@ID                [INTEGER],
@REPORTSECTIONNAME [VARCHAR](100)
AS
UPDATE [dbo].[POSREPORTMENU]
SET [REPORTSECTIONNAME] = @REPORTSECTIONNAME
WHERE [ID] = @ID
GO
