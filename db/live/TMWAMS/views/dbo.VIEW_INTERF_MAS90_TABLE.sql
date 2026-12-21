----------------------------------
--- Transman/SQL
--- CHANGED 7/31/2013  MB PCR: Missing from master Build
--- created 05/22/2011 JA
----------------------------------

CREATE VIEW [dbo].[VIEW_INTERF_MAS90_TABLE]
AS
SELECT L.LOG_ID
,AO.DOCID
,AO.ORDERTYPE
,AO.ORDERID
FROM   [dbo].[INTERF_MAS90_LOG] L ( NOLOCK )
JOIN   [dbo].[INTERF_MAS90_EXPORT] E ( NOLOCK )
ON     E.LOG_ID = L.LOG_ID
JOIN   [dbo].[ACCTTRANORDER] ao ( NOLOCK )
ON     AO.DOCID = E.DOC_ID
WHERE  E.STATUS = 'TABLE'
GO
