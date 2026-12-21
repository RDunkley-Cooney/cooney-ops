CREATE VIEW [dbo].[VIEW_INTERF_GP_GL_ENTRY]
AS
----------------------------------
--- Transman/SQL
--- Version 12.30 SQL Script
--- TMT1230_GP_Views.sql
--- CHANGED 3/29/2012  MB Version Change
--- created 07/01/2011
----------------------------------
SELECT  COMPANY ,
SHOPID ,
BATCH_ID ,
TRANS_DATE ,
DOC_NO ,
REFERENCE ,
FLAG ,
CURRENCYID ,
INTERCOMPANY ,
ENTRYID ,
DOCID
FROM    [dbo].[INTERF_GP_GL_ENTRY] (NOLOCK)
GO
