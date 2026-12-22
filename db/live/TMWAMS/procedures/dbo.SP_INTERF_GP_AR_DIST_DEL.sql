---------------------------------
--- Transman/SQL
--- Version 12.30 SQL Script
--- TMT1230_GP_Tables.sql
--- CHANGED 3/29/2012  MB Version Change
--- created 07/01/2011
--- Deletes all distributions for the document.
----------------------------------
CREATE PROCEDURE [dbo].[SP_INTERF_GP_AR_DIST_DEL]
(
@DOC_NO INT ,
@ENTRYID INT = NULL
)
AS
BEGIN

--delete using entryid
IF ISNULL(@ENTRYID, 0) <> 0
BEGIN
DELETE  FROM [dbo].[INTERF_GP_AR_DIST] WITH ( ROWLOCK )
WHERE   [dbo].INTERF_GP_AR_DIST.[ENTRYID] = @ENTRYID
END

--delete using doc_no
ELSE
IF ISNULL(@DOC_NO, 0) <> 0
BEGIN
DELETE  FROM [dbo].[INTERF_GP_AR_DIST] WITH ( ROWLOCK )
WHERE   [dbo].INTERF_GP_AR_DIST.[DOC_NO] = @DOC_NO
END

END
GO
