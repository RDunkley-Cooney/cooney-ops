----------------------------------
--- Transman/SQL
--- VERSION 9.00 SQL SCRIPT
--- TMT900_Script19.SQL
--- Created 09/11/2007  CS
----------------------------------
CREATE PROCEDURE [dbo].[USP_POSUSERRPTMNU_DEL]
(
@ID [INTEGER]
)
AS
BEGIN
DELETE FROM [dbo].[POSUSERRPTMNU]
WHERE [REPORTID] = @ID
END
GO
