CREATE VIEW [dbo].[VIEW_CAMP_ORDERINQ]
AS
----------------------------------  
--- TRANSMAN / SQL   
--- VERSION 8.10 SQL SCRIPT 
--- TMT810_Script3.sql
--- Created 01/03/2006 MB
----------------------------------
SELECT     C.[ORDERID], C.[CAMPNUMBER], C.[DESCRIP],O.[ORDERTYPE], 
           C.[STRDATE], C.[ENDDATE], C.[CAMPTYPE], C.[MODIFIED], 
           C.[MODIFIEDBY], O.[PRIORITY], O.[SHOPID], O.[STATUS],
                          (SELECT     COUNT(1) AS NUMOFROS
                            FROM          [dbo].[ORDERSEC]
                            WHERE      ([CAMPORDERID] = C.[ORDERID])) AS NUMOFROS
FROM         [dbo].[CAMPORDER] C INNER JOIN [dbo].[ORDERS] O ON C.[ORDERID] = O.[ORDERID]
GO
