----------------------------------
--- Transman/SQL
--- Version 12.30 SQL Script
--- TMT1230_GP_Procs.sql
--- CHANGED 3/29/2012  MB Version Change
--- CHANGED 10/19/2011  MB PCR: Build
--- Created 07/01/2011
----------------------------------
CREATE FUNCTION [dbo].[TMT_INTERF_DOC_SOURCE] ( @DOCID [INT] )
RETURNS [CHAR](2)
AS
BEGIN
DECLARE @DOC_SRC [CHAR](2)
SET @DOC_SRC = NULL
SELECT  @DOC_SRC = [ACCOUNT_TYPE]
FROM    [dbo].[ACCTTRANORDER]
WHERE   [DOCID] = @DOCID
RETURN @DOC_SRC
END
GO
