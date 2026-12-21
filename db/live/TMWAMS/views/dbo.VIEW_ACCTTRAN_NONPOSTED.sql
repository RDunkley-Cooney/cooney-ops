----------------------------------
--- TRANSMAN FOR WINDOWS
--- VERSION 7.10 SQL SCRIPT
---     TMT710_Script2.sql
--- create 03/23/2005  JA
----------------------------------
CREATE VIEW [dbo].[VIEW_ACCTTRAN_NONPOSTED]
AS
SELECT A.[ORDERTYPE], a.[ORDERID], a.[TRANSID], a.[LINEID],
ad.[ACCOUNTID], ad.[ACCOUNTSTRUCT], ad.[TRNSACTTYPE] AS TRANS_TYPE, a.[SECTION], a.[TRANSDATE], a.[POSTED]
FROM
[dbo].[ACCTTRAN] a (NOLOCK) JOIN
[dbo].[ATRANDET] ad (NOLOCK) ON
a.[TRANSID] = ad.[TRANSID]
WHERE
ISNULL(a.[POSTED],'') = ''
GO
