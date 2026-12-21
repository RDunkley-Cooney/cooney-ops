----------------------------------
--- Transman/SQL
--- VERSION 9.00 SQL SCRIPT
--- TMT900_Script19.SQL
--- Created 09/11/2007  CS
----------------------------------
CREATE PROCEDURE [DBO].[USP_POSMENU_UPD]
@ID          [INTEGER],
@SECTIONNAME [VARCHAR](100)
AS
UPDATE [dbo].[POSMENU]
SET [SECTIONNAME] = @SECTIONNAME
WHERE [ID] = @ID
GO
