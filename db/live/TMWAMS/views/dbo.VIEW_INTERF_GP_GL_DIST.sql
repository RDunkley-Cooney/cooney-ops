/*******************************************************************************************************************
-- PROVIDES VIEW_INTERF_GP_GL_DIST
-- REQUIRES NONE
-- MINVERSION 18.2

Object Description:
This is view removes dashes in the account field so that intercompany accounts transfer to GP correctly

Revision History:
Date         Name					 Label/PTS  Description
-----------  ---------------		----------  ----------------------------------------
03/09/2018   Skip Kelley          WE-213625   Initial Release
********************************************************************************************************************/

CREATE VIEW [dbo].[VIEW_INTERF_GP_GL_DIST]
AS
SELECT D.INTERF_GP_GL_DISTID
, D.ENTRYID
, D.DOC_NO
, D.TRANS_DATE
, ( REPLACE( D.ACCOUNT, '-', '' )) AS [ACCOUNT]
, D.DEBIT_AMT
, D.CREDIT_AMT
, D.COMPANY
, D.DIST_REF
, D.MODIFIED
, D.MODIFIEDBY
FROM   INTERF_GP_GL_DIST D WITH ( NOLOCK )
GO
