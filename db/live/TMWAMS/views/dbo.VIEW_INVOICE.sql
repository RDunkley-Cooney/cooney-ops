CREATE VIEW [dbo].[VIEW_INVOICE]
AS
----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.30 SQL SCRIPT
--- TMT1230_Script5.sql
---
---  CREATED 3/26/2012 MB (PCR: 8007)
----------------------------------
    SELECT DISTINCT
            O.ORDERID ,
            CUST.CUSTOMERNAME ,
            O.ORDERNUM ,
            O.SHOPID ,
            U.UNITNUMBER ,
            O.AMTPAID ,
            O.OPENED ,
            O.COMPANYUNIT ,
            O.REFORDERID ,
            S.SECTION ,
            S.SECTIONNUM ,
            S.REPREASON ,
            S.COMPCDKEY ,
            S.COMPCODE ,
            S.COMPLAINT ,
            S.PRIORITY ,
            S.REFORDERID AS SECREFORDERID ,
            S.REFSECTION ,
            U.DESCRIP ,
            U.DOMICILE ,
            U.DEPTCODE ,
            U.COSTCTCODE ,
            U.LICENSE ,
            U.DIVISIONCD ,
            U.SERIALNO ,
            U.MAKE ,
            U.MODEL ,
            U.MODELYEAR ,
            U.TYPE UNITTYPE ,
            U.FLEETID ,
            CUST.NAME ,
            CUST.ADDRESS1 ,
            CUST.ADDRESS2 ,
            CUST.CITY ,
            CUST.STATE ,
            CUST.ZIPCODE ,
            CUST.PRICETBLID ,
            CUST.PAYTERMS ,
            CUST.MAINPHONE ,
            CUST.PHONEEXT ,
            CUST.FAXNUMBER ,
            CUST.EMAIL ,
            RO.OPENED AS ROOPENED ,
            RO.CLOSED AS ROCLOSED ,
            O.CUSTID ,
            O.UNITID ,
            SHOP.MAINPHONE AS SHOPPHONE ,
            SHOP.PHONEEXT AS SHOPEXT ,
            l.LINEID ,
            l.LINETYPE ,
            l.LINESTATUS ,
            l.DESCRIP AS linedescrip ,
            l.HOURS ,
            l.PARTNUMBER ,
            l.QTYRCVD ,
            l.QTYREQD ,
            l.QTYUOM ,
            l.CHGAMT ,
            l.CHGCATEG ,
            l.TAXABLE ,
            l.TAXAMT ,
            l.CHGDATE ,
            l.MODIFIED ,
            l.POSTEDYR ,
            l.LINETOTAL ,
            ro.ORDERNUM AS RONumber ,
            [dbo].[TMT_PARSERTF](SECCOMMENT) AS comments ,
            a.CODE AS cause ,
            b.code AS correction ,
            i.PONUM ,
            com.DESCRIP AS compdescrip ,
            con.contact
    FROM    ORDERS O ( NOLOCK )
            JOIN CUSTOMERS CUST ( NOLOCK ) ON CUST.CUSTID = O.CUSTID
            LEFT JOIN CUSTCTACT con ( NOLOCK ) ON CUST.CUSTID = con.CUSTID
            LEFT OUTER JOIN UNITS U ( NOLOCK ) ON U.UNITID = O.UNITID
            JOIN ORDERSEC S ( NOLOCK ) ON S.ORDERID = O.ORDERID
            LEFT OUTER JOIN ORDERS RO ( NOLOCK ) ON RO.ORDERID = O.REFORDERID
            JOIN SHOP (NOLOCK) ON SHOP.SHOPID = O.SHOPID
            JOIN ORDERLN l ON l.ORDERID = s.ORDERID
                              AND l.SECTION = s.SECTION
            LEFT JOIN CMPONENT com ON com.CODE = s.COMPCODE
            LEFT JOIN ( SELECT  oln.* ,
                                os.sectionnum
                        FROM    ORDERLNACT oln
                                INNER JOIN ORDERSEC os ON os.ORDERID = oln.ORDERID
                                                          AND oln.SECTION = os.SECTION
                        WHERE   --oln.orderid=46 and
                                ( CODETYPE = 'cause' )
                      ) a ON a.ORDERID = o.ORDERID
                             AND a.SECTION = s.SECTION
            LEFT JOIN ( SELECT  oln.* ,
                                os.sectionnum
                        FROM    ORDERLNACT oln
                                INNER JOIN ORDERSEC os ON os.ORDERID = oln.ORDERID
                                                          AND oln.SECTION = os.SECTION
                        WHERE   --oln.orderid=46 and
                                ( CODETYPE = 'correction' )
                      ) B ON b.ORDERID = o.ORDERID --and b.SECTION=a.SECTION 
            LEFT JOIN INVORDER I ON i.orderid = o.ORDERID
GO
