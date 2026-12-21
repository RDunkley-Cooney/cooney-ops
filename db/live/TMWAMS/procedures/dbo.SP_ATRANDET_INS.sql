----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 11.30 SQL SCRIPT
--- TMT1130_Script2.sql
---   CHANGED 06/15/2001 MB ---
-------------------------------
CREATE PROCEDURE [dbo].[SP_ATRANDET_INS]
(
@TRANSID        [INTEGER],
@ACCOUNTID      [VARCHAR](24),
@TRNSACTTYPE    [CHAR](1)

)
AS
BEGIN
EXEC [dbo].[USP_ATRANDET_INS] @TRANSID,
@ACCOUNTID,
@TRNSACTTYPE
END
GO
