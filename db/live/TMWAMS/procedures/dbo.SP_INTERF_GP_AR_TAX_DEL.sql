---------------------------------
--- Transman/SQL
--- Version 12.30 SQL Script
--- TMT1230_GP_Tables.sql
--- CHANGED 3/29/2012  MB Version Change
--- created 07/01/2011
--- Deletes all tax distributions for the document.
----------------------------------
CREATE PROCEDURE [dbo].[SP_INTERF_GP_AR_TAX_DEL]
(
@DOC_NO INT ,
@ENTRYID INT = NULL
)
AS
BEGIN

--delete using entryid
IF ISNULL(@ENTRYID, 0) <> 0
BEGIN
DELETE  FROM [dbo].[INTERF_GP_AR_TAX] WITH ( ROWLOCK )
WHERE   [dbo].INTERF_GP_AR_TAX.[ENTRYID] = @ENTRYID
END

--delete using doc_no
ELSE
IF ISNULL(@DOC_NO, 0) <> 0
BEGIN
DELETE  FROM [dbo].[INTERF_GP_AR_TAX] WITH ( ROWLOCK )
WHERE   [dbo].INTERF_GP_AR_TAX.[DOC_NO] = @DOC_NO
END

END
GO
