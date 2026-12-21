-- Named active because we may need another one for history unless you want to do the
-- the work in the where clause
CREATE VIEW [dbo].[VIEW_UNITCHILD_ACTIVE] AS SELECT C.[UNITID],
C.[CHILDUNITID],
C.[EFFECTIVE],
C.[UNTIL],
C.[CHILDTYPE],
C.[CREATEDBY],
U.[DESCRIP]  AS CHILDDESCRIPTION,
U.[UNITNUMBER]  AS UNITNUMBER
FROM [dbo].[UNITCHILD] C
LEFT OUTER JOIN [dbo].[UNITS] U ON
C.[CHILDUNITID] = U.[UNITID]
WHERE C.[UNTIL] IS NULL
GO
