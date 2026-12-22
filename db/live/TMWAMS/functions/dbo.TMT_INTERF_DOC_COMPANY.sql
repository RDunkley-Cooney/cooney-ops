----------------------------------
--- Transman/SQL
--- Version 12.30 SQL Script
--- TMT1230_GP_Procs.sql
--- CHANGED 3/29/2012  MB Version Change
--- CHANGED 10/19/2011  MB PCR: Build
--- Created 07/01/2011
----------------------------------
CREATE FUNCTION [dbo].[TMT_INTERF_DOC_COMPANY] ( @DOCID INT )
RETURNS VARCHAR(12)
AS
BEGIN
--get shop company
--return the company for the order shop
--this is really the division of the shop
DECLARE @COMPANY VARCHAR(12)
SELECT  @COMPANY = SHP.DIVCODE
FROM    [dbo].[ACCTTRANORDER] AO ( NOLOCK )
JOIN [dbo].[SHOP] SHP ( NOLOCK ) ON SHP.SHOPID = AO.SHOPID
WHERE   AO.DOCID = @DOCID

SET @COMPANY = [dbo].[TMT_INTERF_DIV_TO_COMPANY](LTRIM(RTRIM(@COMPANY)))

THEEND:
RETURN @COMPANY
END
GO
