CREATE VIEW [dbo].[VIEW_INTERF_GP_GL_DIST_SUMMARY_BATCH]
AS
----------------------------------
--- Transman/SQL
--- Version 12.30 SQL Script
--- TMT1230_GP_Views.sql
--- CHANGED 3/29/2012  MB Version Change
--- created 07/01/2011
----------------------------------
SELECT  [SUMMARYID] ,
[DIST_TRANS_DATE] AS TRANS_DATE ,
[ACCOUNT] ,
[DEBIT_AMT] ,
[CREDIT_AMT] ,
[DIST_REF] ,
[DOCID] ,
[DOC_NO] ,
[ENTRYID] ,
[SOURCE_TYPE]
FROM    DBO.TMT_INTERF_GP_GL_SUMMARY_BATCH()
GO
