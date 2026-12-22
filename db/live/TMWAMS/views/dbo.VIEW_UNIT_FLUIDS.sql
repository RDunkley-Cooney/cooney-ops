/*
SELECT  UNITNUMBER ,
        CUSTOMERNAME ,
        FLUIDTYPE ,
        MAXQTY ,
        FLUIDUOM ,
        PRIMADDIT ,
        ADDITTYPE ,
        FLUIDSDESCRIP ,
        LASTADDDATE ,
        UNITID ,
        CUSTID FROM  [dbo].[VIEW_UNIT_FLUIDS]


*/




CREATE VIEW [dbo].[VIEW_UNIT_FLUIDS]
AS
----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.30 SQL SCRIPT
--- TMT1230_Script8.sql
---
---  CREATED 4/6/2012 MB (PCR: BOB WANTS)
----------------------------------
SELECT  U.UNITNUMBER ,
        C.CUSTOMERNAME ,
        UF.FLUIDTYPE ,
        MAXQTY ,
        FLUIDUOM ,
        PRIMADDIT ,
        ADDITTYPE ,
        F.DESCRIP AS FLUIDSDESCRIP ,
        LASTADDDATE ,
        U.UNITID ,
        U.CUSTID
FROM    dbo.UFLUIDS UF WITH ( NOLOCK )
        INNER JOIN dbo.FLUIDSDEF F WITH ( NOLOCK ) ON UF.FLUIDTYPE = F.FLUIDTYPE
        INNER JOIN dbo.UNITS U WITH ( NOLOCK ) ON UF.UNITID = U.UNITID
                                                  AND U.ACTIVECODE = 'Y'
                                                  AND U.[STATUS] <> 'REPORTS ONLY'
        LEFT OUTER JOIN dbo.CUSTOMERS C WITH ( NOLOCK ) ON U.CUSTID = C.CUSTID
GO
