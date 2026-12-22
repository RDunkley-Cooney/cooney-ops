CREATE VIEW [dbo].[VIEW_ORDERLN_LABOR_EMPTIME_SUM]
AS
----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.30 SQL SCRIPT
--- TMT1230_Script5.sql
---
---  CREATED 3/26/2012 SK (PCR: 7984)
----------------------------------
SELECT  LN.ORDERID ,
        LN.SECTION ,
        MECHANIC ,
        ISNULL(SUM(HOURS), 0) AS HOURS ,
        EMPTIMEID
FROM    ORDERLN LN WITH ( NOLOCK )
        JOIN ORDERLNTME TME WITH ( NOLOCK ) ON ( LN.ORDERID = TME.ORDERID
                                                 AND LN.SECTION = TME.SECTION
                                                 AND LN.LINEID = TME.LINEID
                                               )
WHERE   LINETYPE = 'LABOR'
        AND VENDORLINE = 'N'
GROUP BY LN.ORDERID ,
        LN.SECTION ,
        MECHANIC ,
        EMPTIMEID
GO
