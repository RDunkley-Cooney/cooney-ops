CREATE VIEW [dbo].[VIEW_ORDERINQ_CAMPORDER_SECTION]
AS
----------------------------------  
--- TRANSMAN / SQL   
--- VERSION 8.10 SQL SCRIPT 
--- TMT810_Script3.sql
--- Created 03/18/2006 MB
----------------------------------
SELECT C.[ORDERID], 
       C.[CAMPNUMBER], 
       C.[DESCRIP], 
       C.[STRDATE], 
       C.[ENDDATE], 
       C.[PAYGRADEID], 
       C.[CAMPTYPE],
       S.[SECTION], 
       S.[SECTIONNUM], 
       S.[BILLABLE], 
       S.[SECSTATUS], 
       S.[CAMPORDERID], 
       S.[CAMPSECTION],
       S.[COMPLAINT], 
       S.[PRIORITY], 
       S.[DELREASON], 
       S.[WARSTATUS],
       S.[VENDORID], 
       S.[INVOICENO], 
       S.[TAXOVERRIDE], 
       S.[EXTWARRANTY], 
       S.[REFORDERID], 
       S.[REFSECTION], 
       S.[OPENED], 
       S.[COMPLTDATE], 
       S.[REPREASON], 
       S.[COMPCDKEY], 
       S.[COMPCODE]
 FROM [dbo].[CAMPORDER] C
LEFT OUTER JOIN [dbo].[ORDERSEC] S ON
 (S.CAMPORDERID = C.ORDERID)
GO
