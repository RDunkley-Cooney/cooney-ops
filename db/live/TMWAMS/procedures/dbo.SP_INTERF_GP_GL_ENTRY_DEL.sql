---------------------------------
--- Transman/SQL
--- Version 12.30 SQL Script
--- TMT1230_GP_Tables.sql
--- created 07/01/2011
----------------------------------
CREATE PROCEDURE [dbo].[SP_INTERF_GP_GL_ENTRY_DEL]
(
@DOC_NO INT ,
@ENTRYID INT = NULL
)
AS
BEGIN
--delete using entryid
IF ( ISNULL(@ENTRYID, 0) <> 0 )
DELETE  FROM [dbo].[INTERF_GP_GL_ENTRY] WITH ( ROWLOCK )
WHERE   [dbo].INTERF_GP_GL_ENTRY.[ENTRYID] = @ENTRYID

--delete using doc_no
ELSE
IF ISNULL(@DOC_NO, 0) <> 0
DELETE  FROM [dbo].[INTERF_GP_GL_ENTRY] WITH ( ROWLOCK )
WHERE   [dbo].INTERF_GP_GL_ENTRY.[DOC_NO] = @DOC_NO

END
GO
