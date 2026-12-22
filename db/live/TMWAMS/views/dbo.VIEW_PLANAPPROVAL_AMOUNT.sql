CREATE VIEW [dbo].[VIEW_PLANAPPROVAL_AMOUNT]
AS
    ---  SELECT * FROM [dbo].[VIEW_PLANAPPROVAL_AMOUNT]
----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 09/30/2014 RA : PCR 9181 
--- CHANGED 06/10/2010 NNP: PCR6961
--- CHANGED 05/14/2010 NNP: PCR6574
--- CHANGED 02/25/2010 NNP: PCR6574
--- CREATED 02/12/2010 NNP
----------------------------------
SELECT  V3.[PLANNERID] ,
        V4.[PLANDTLID] ,
        V4.[ORDERID] ,
        V3.[AMOUNT] ,
        V3.[ESTAMT]
FROM    ( SELECT    V1.[PLANNERID] ,
                    V1.[ESTAMT] ,
                    MAX(V2.[AMOUNT]) AS AMOUNT
          FROM      ( SELECT    A.[PLANNERID] ,
                                MAX(A.[ESTAMT]) AS ESTAMT
                      FROM      [dbo].[PLANAPPROVAL] A WITH ( NOLOCK )
                      GROUP BY  A.[PLANNERID]

                    ) V1
                    LEFT OUTER JOIN ( SELECT    A.[PLANNERID] ,
                                                A.[ESTAMT] ,
                                                CASE WHEN L.amount < A.ESTAMT
                                                     THEN l.amount
                                                     WHEN L.amount > A.ESTAMT
                                                     THEN A.ESTAMT
                                                     ELSE A.ESTAMT
                                                END AS AMOUNT
                                      FROM      [dbo].[PLANAPPROVAL] A WITH ( NOLOCK )
                                                LEFT OUTER JOIN [dbo].[APPROVALLEVEL] L
                                                WITH ( NOLOCK ) ON L.[APPROVALLEVELID] = A.[APPROVALLEVELID]
                                      GROUP BY  A.[PLANNERID] ,
                                                A.[ESTAMT] ,

                                                L.[AMOUNT]
                                    ) V2 ON V2.[PLANNERID] = V1.[PLANNERID]
                                            AND V2.[ESTAMT] = V1.[ESTAMT]
          GROUP BY  V1.[PLANNERID] ,
                    V1.[ESTAMT]
        ) V3
        LEFT OUTER JOIN ( SELECT    D.[PLANNERID] ,
                                    D.[ORDERID] ,
                                    D.[PLANDTLID]
                          FROM      [dbo].[PLANDTL] D WITH ( NOLOCK )
                        ) V4 ON V4.[PLANNERID] = V3.[PLANNERID]
GO
