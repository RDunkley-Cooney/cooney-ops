CREATE VIEW [dbo].[VIEW_PEOPLENET_INSPECTIONS_NOTPROCESSED]
AS
----------------------------------
---  TMT AMS from TMWSYSTEMS
--- VERSION 12.30.00 SQL SCRIPT
---   PCR7803.sql 
---
--- CHANGED 12/28/2011 JDP PCR 7803
--- CREATED 02/28/2011 MB  PCR 7068
----------------------------------
SELECT  V1.INSPRPTID ,
        V1.ATTRID ,
        V1.DEFECTIVE ,
        V1.SECSTATUS ,
        V1.INSPECTTYPE ,
        V1.COMPLTID ,
        V1.ORDERID ,
        V1.ORDERNUM ,
        V1.[SECTION] ,
        V1.INSPCOMMENT ,
        V1.UNITID ,
        V1.TYPE ,
        V1.DRIVERID ,
        V1.EMPID ,
        V1.DRIVERNUM ,
        V1.UNITNUMBER ,
        V3.IN_INTEGRATION_STAGINGID ,
        V1.COMPLTDATE ,
        V1.INPUTTEXT ,
        V1.COMPCDKEY ,
        V1.COMPCODE ,
        V1.ALLOK ,
        V1.REMARKS ,
        V1.DRIVERNAMEASENTERED ,
        V3.PEOPLNETUNITNUMBER ,
        V3.MSN ,
        V3.BASEMSN ,
        V2.OUT_INTEGRATION_STAGINGID ,
        V1.REPREASON ,
        V1.SECCOMMENT ,
        V1.MECHANIC
FROM    ( SELECT    I.INSPRPTID ,
                    I.ATTRID ,
                    I.DEFECTIVE ,
                    OS.SECSTATUS ,
                    IND.INSPECTTYPE ,
                    I.COMPLTID ,
                    I.ORDERID ,
                    O.ORDERNUM ,
                    OS.[SECTION] ,
                    I.INSPCOMMENT ,
                    I.UNITID ,
                    U.TYPE ,
                    INR.DRIVERID ,
                    [dbo].[TMT_TRIM](INR.EMPID) + ': '
                    + [dbo].[TMT_TRIM](E.FIRSTNAME) + ' '
                    + [dbo].[TMT_TRIM](E.LASTNAME) AS EMPID ,
                    INR.DRIVERNUM ,
                    U.UNITNUMBER AS UNITNUMBER ,
                    OS.COMPLTDATE ,
                    [TEXT] AS INPUTTEXT ,
                    INF.COMPCDKEY ,
                    INF.COMPCODE ,
                    INR.ALLOK ,
                    INR.REMARKS ,
                    INR.DRIVERNUM AS DRIVERNAMEASENTERED ,
                    [dbo].[TMT_LABORCORRECTION_ONSECTION](I.ORDERID,
                                                          OS.[SECTION]) AS REPREASON ,
                    OS.SECCOMMENT ,
                    [dbo].[TMT_MECHANICSLIST_ONORDER](I.ORDERID) AS MECHANIC
          FROM      INSPRPT INR
                    LEFT OUTER JOIN INSPRPTATT I ON INR.INSPRPTID = I.INSPRPTID
                                                    AND I.DEFECTIVE = 'Y'
                    INNER JOIN UNITS U ON I.UNITID = U.UNITID
                    LEFT OUTER JOIN EMPLOYEE E ON INR.EMPID = E.EMPID
                    LEFT OUTER JOIN INSPRPTDTL IND ON I.INSPRPTID = IND.INSPRPTID
                    LEFT OUTER JOIN INSPFIELDS INF ON I.ATTRID = INF.ATTRID
                    LEFT OUTER JOIN ORDERS O ON I.ORDERID = O.ORDERID
                    LEFT OUTER JOIN ORDERSEC OS ON I.ORDERID = OS.ORDERID
                                                   AND INF.COMPCDKEY = OS.COMPCDKEY
                                                   AND INF.COMPCODE = OS.COMPCODE
          WHERE     IND.INSPECTTYPE = 'PEOPLENET' --AND O.STATUS = 'CLOSED'
        ) V1
        LEFT OUTER JOIN ( SELECT DISTINCT
                                    INTEGRATION_STAGINGID AS OUT_INTEGRATION_STAGINGID ,
                                    TABLENAME ,
                                    TABLENAMEID
                          FROM      [dbo].[INTEGRATION_STAGING_OUT] ISIN
                                    INNER JOIN [dbo].[INTEGRATION] I ON I.[INTEGRATIONID] = ISIN.[INTEGRATIONID]
                          WHERE     I.[INTNAME] = 'PEOPLENET'
                                    AND ISIN.TABLENAME = 'INSPRPTDTL'
                                    AND ISIN.[PROCESSED] = 0
                        ) V2 ON v1.INSPRPTID = V2.TABLENAMEID
        INNER JOIN ( SELECT DISTINCT
                            INTEGRATION_STAGINGID AS IN_INTEGRATION_STAGINGID ,
                            TABLENAME ,
                            TABLENAMEID ,
                            FIELDNAME1 ,
                            FIELDVALUE1 AS MSN ,
                            FIELDNAME2 ,
                            FIELDVALUE2 AS PEOPLNETUNITNUMBER ,
                            FIELDNAME3 ,
                            FIELDVALUE3 AS BASEMSN
                     FROM   [dbo].[INTEGRATION_STAGING_IN] ISIN
                            INNER JOIN [dbo].[INTEGRATION] I ON I.[INTEGRATIONID] = ISIN.[INTEGRATIONID]
                     WHERE  I.[INTNAME] = 'PEOPLENET'
                            AND ISIN.TABLENAME = 'INSPRPTDTL'
                            AND ISIN.[PROCESSED] = 0
                   ) V3 ON v1.INSPRPTID = V3.TABLENAMEID --AND V2.INTEGRATION_STAGINGID IS NOT NULL
GO
