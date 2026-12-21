----------------------------------
--- Transman/SQL
--- VERSION 9.00 SQL SCRIPT
--- TMT900_Script19.SQL
--- Created 09/11/2007  CS
----------------------------------
CREATE PROCEDURE [dbo].[USP_POSUSERRPTMNU_INS]
(
@USERROLE [VARCHAR](20),
@REPORTID [INTEGER]
)
AS
INSERT INTO [dbo].[POSUSERRPTMNU]( [USERROLE],
[REPORTID])
VALUES (@USERROLE,
@REPORTID)
GO
