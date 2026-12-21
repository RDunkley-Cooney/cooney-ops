----------------------------------
--- Transman/SQL
--- VERSION 9.00 SQL SCRIPT
--- TMT900_Script19.SQL
--- Created 09/11/2007  CS
----------------------------------
CREATE PROCEDURE [dbo].[USP_POSMENU_INS]
(
@SECTIONNAME [VARCHAR](100)
)
AS
INSERT INTO [dbo].[POSMENU] ([SECTIONNAME])
VALUES (@SECTIONNAME)
GO
