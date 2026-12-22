CREATE view [dbo].[VIEW_UNITNOTES]
AS
----------------------------------
---       TRANSMAN/SQL
--- CHANGED 11/14/2012  BP PCR 8114
--- VERSION 9.00.00 SQL SCRIPT
---    TMT900_Script8.sql
--- CHANGED 05/31/2006  MB
----------------------------------
SELECT     U.UNITNUMBER AS UNITID,  UN.UNOTES
FROM         dbo.UNITNOTES UN
LEFT JOIN [dbo].[UNITS] U (NOLOCK) ON U.UNITID=UN.UNITID
GO
