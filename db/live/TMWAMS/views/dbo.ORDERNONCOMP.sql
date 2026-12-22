CREATE VIEW [dbo].[ORDERNONCOMP]
AS
----------------------------------
---       TRANSMAN/SQL
--- VERSION 9.00.00 SQL SCRIPT
---     TMT900_Script8.sql
---  CHANGED 02/16/2007 MB
----------------------------------
SELECT     [TABLENAMEID] AS ORDERID,[PRICETBLID]
FROM         [dbo].[NONCOMP]
WHERE     ([TABLENAME] = 'ORDERS')
GO
