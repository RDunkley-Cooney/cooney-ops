----------------------------------
--- Transman/SQL
--- Version 12.30 SQL Script
--- TMT1230_GP_Procs.sql
--- CHANGED 3/29/2012  MB Version Change
--- CHANGED 10/19/2011  MB PCR: Build
--- Created 07/01/2011
----------------------------------
CREATE FUNCTION [dbo].[TMT_INTERF_DIV_TO_COMPANY_TEST]
(
@DIVISIONID VARCHAR(12)
)
RETURNS VARCHAR(12)
AS
BEGIN
--return the TEST company for the division
DECLARE @COMPANY VARCHAR(12)
--convert division to a company either by hard-coding
--or table lookup
--return division if no xref found
SELECT  @COMPANY = COMPANY
FROM    [dbo].[VIEW_INTERF_GP_COMPANIES]
WHERE   DIVISION = @DIVISIONID
AND COMPTYPE = 'GPCOMPTEST'

SET @COMPANY = ISNULL(@COMPANY, @DIVISIONID)

THEEND:
RETURN @COMPANY
END
GO
