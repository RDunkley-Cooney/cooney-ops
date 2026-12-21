----------------------------------
---  TMT AMS from TMWSYSTEMS
--- VERSION 11.60 SQL SCRIPT
--- TMT1160_Script1.sql
--- CREATED 03/09/2011 MB PCR 7432
----------------------------------
CREATE PROCEDURE [dbo].[USP_CUSTCTACT_DEL]
(
@CUSTID         [INTEGER],
@CONTACT        [VARCHAR](30))
AS
BEGIN
SET @CONTACT         = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@CONTACT))


DELETE  [dbo].[CUSTCTACT]
WHERE [CONTACT] = @CONTACT AND
[CUSTID] = @CUSTID


END
GO
