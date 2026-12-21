---------------------------------
--- Transman/SQL
--- Version 12.30 SQL Script
--- TMT1230_GP_Tables.sql
--- CHANGED 3/29/2012  MB Version Change
--- created 07/01/2011
--- Delete Entry using Doc_No or DocID
----------------------------------
CREATE PROCEDURE [dbo].[SP_INTERF_GP_AR_ENTRY_DEL]
(
@DOC_NO INT ,
@ENTRYID INT = NULL ,
@DOCID INT = NULL
)
AS
BEGIN

--delete using entryid
IF ISNULL(@ENTRYID, 0) <> 0
BEGIN
DELETE  FROM [dbo].[INTERF_GP_AR_ENTRY] WITH ( ROWLOCK )
WHERE   [dbo].INTERF_GP_AR_ENTRY.[ENTRYID] = @ENTRYID
END --entryid

--delete using doc_no
ELSE
IF ISNULL(@DOC_NO, 0) <> 0
BEGIN
DELETE  FROM [dbo].[INTERF_GP_AR_ENTRY] WITH ( ROWLOCK )
WHERE   [dbo].INTERF_GP_AR_ENTRY.[DOC_NO] = @DOC_NO
END --doc_no

--delete using docid
ELSE
IF ISNULL(@DOCID, 0) <> 0
BEGIN
DELETE  FROM [dbo].[INTERF_GP_AR_ENTRY] WITH ( ROWLOCK )
WHERE   [dbo].INTERF_GP_AR_ENTRY.[DOCID] = @DOCID
END --docid
END
GO
