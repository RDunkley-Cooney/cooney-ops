----------------------------------
---       TRANSMAN/SQL
--- VERSION 9.10.00 SQL SCRIPT
--- TMT910_Script3.sql
--- CREATED 01/16/2008  MB
----------------------------------
CREATE PROCEDURE [dbo].[USP_ACCTTYPE_INS]
(
@ACCTTYPE [VARCHAR](12),
@GLTYPE   [CHAR](1),
@DESCRIP  [VARCHAR](60)
)
AS
BEGIN
--this is the value that will be returned in return
INSERT INTO [dbo].[ACCTTYPE]
(
[ACCTTYPE],
[GLTYPE],
[DESCRIP]
) VALUES (
@ACCTTYPE,
@GLTYPE,
@DESCRIP
)
END
GO
