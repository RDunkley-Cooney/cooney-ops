----------------------------------
--- TRANSMAN FOR WINDOWS
--- CREATED 7/2/2015  MB Needed to Exported record report SSRS
----------------------------------
CREATE VIEW [dbo].[VIEW_ACCTTRAN_POSTED]
AS
SELECT A.[ORDERTYPE], a.[ORDERID], a.[TRANSID], a.[LINEID],
ad.[ACCOUNTID], ad.[ACCOUNTSTRUCT], ad.[TRNSACTTYPE] AS TRANS_TYPE, a.[SECTION], a.[TRANSDATE], a.[POSTED]
FROM
[dbo].[ACCTTRAN] a (NOLOCK) JOIN
[dbo].[ATRANDET] ad (NOLOCK) ON
a.[TRANSID] = ad.[TRANSID]
WHERE
ISNULL(a.[POSTED],'') <> ''
GO
