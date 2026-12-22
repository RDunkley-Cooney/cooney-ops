CREATE VIEW [dbo].[VIEW_INTERF_GP_GL_ENTRY_SUMMARY_BATCH]
AS
----------------------------------
--- Transman/SQL
--- Version 12.30 SQL Script
--- TMT1230_GP_Views.sql
--- CHANGED 3/29/2012  MB Version Change
--- created 07/01/2011
----------------------------------
SELECT  [SUMMARYID] ,
[SOURCE_TYPE] ,
ISNULL([SHOPID], '') AS SHOPID ,
[BATCH_ID] ,
[TRANS_DATE] ,
[REFERENCE] ,
[DOCID] ,
[ENTRYID] ,
[DOC_NO]
FROM    [dbo].[TMT_INTERF_GP_GL_ENTRY_SUMMARY_BATCH]()
GO
