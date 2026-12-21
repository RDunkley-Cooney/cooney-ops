CREATE VIEW [dbo].[VIEW_EIS_ACCTTRAN_LINES_ORDERS]
AS
    ----------------------------------
-- This view returns the order rows within Transman Export Preview UI
---  TMT AMS from TMWSYSTEMS
--- CHANGED 3/11/2015  RA PTS 88073   - was not returning totals for inventory adjustments
--- CHANGED 10/9/2014  RA PTS 83299 - Was not returning transfers
--- CHANGED 6/12/2012  JL PCR:7795
--- CHANGED 6/06/2012  JL PCR:7795
--- CHANGED 5/01/2012  JL & MB PCR:7795
--- CHANGED 12/09/2010 JA
--- CHANGED 03/13/2007  JA
--- CHANGED 04/11/2006 JA
--- CHANGED 03/23/2005 JA
--- CHANGED 08/31/2006 JA
----------------------------------
SELECT  ORDERID ,
        SECTION_ID ,
        LINEID ,
        ORDERNUM ,
        ORDERTYPE ,
        [TYPE] ,
        SHOPID ,
        SHOP_DIV ,
        LINETYPE ,
        REASON ,
        CHGCATEG ,
        VENDORLINE ,
        TRANS_TYPE ,
        ACCOUNTID ,
        ACCOUNTSTRUCT ,
        LINETOTAL ,
        PARTNUMBER ,
        DESCRIP ,
        UNITNUMBER ,
        UNIT_DIV ,
        SECTIONNUM ,
        TRANSID ,
        TRANSDATE ,
        UNITID ,
        ITEMID ,
        CUSTOMERACCT ,
        PAYMETHOD ,
        INVENACCT ,
        DISCACCT ,
        REPCSTCDE ,
        EXPECTED ,
        ACTUAL ,
        INVDATE ,
        ADJUSTEDCOST
FROM    ( SELECT    [dbo].[TMT_TRIM](O.[ORDERNUM]) AS [ORDERNUM] ,
                    [dbo].[TMT_TRIM](AB.[ORDERTYPE]) AS [ORDERTYPE] ,
                    [dbo].[TMT_ORDER_SUBTYPE](O.[ORDERID]) AS [TYPE] ,
                    [dbo].[TMT_TRIM](O.[SHOPID]) AS [SHOPID] ,
                    [dbo].[TMT_TRIM](SHP.[DIVCODE]) AS [SHOP_DIV] ,
                    [dbo].[TMT_TRIM](OL.[LINETYPE]) AS [LINETYPE] ,
                    CASE AB.[ORDERTYPE]
                      WHEN 'REPAIR' THEN [dbo].[TMT_TRIM](RCD.[GROUPCODE])
                      ELSE NULL
                    END AS [REASON] ,
                    [dbo].[TMT_TRIM](OL.[CHGCATEG]) AS [CHGCATEG] ,
                    OL.[VENDORLINE] ,
                    AB.[TRANS_TYPE] ,
                    AB.[ACCOUNTID] ,
                    AB.[ACCOUNTSTRUCT] ,
                    OL.[LINETOTAL] ,
                    [dbo].[TMT_TRIM](OL.[PARTNUMBER]) AS [PARTNUMBER] ,
                    [dbo].[TMT_TRIM](OL.[DESCRIP]) AS [DESCRIP] ,
                    [dbo].[TMT_TRIM](UN.[UNITNUMBER]) AS [UNITNUMBER] ,
                    [dbo].[TMT_TRIM](UN.[DIVISIONCD]) AS [UNIT_DIV] ,
                    CASE AB.[ORDERTYPE]
                      WHEN 'REPAIR' THEN OS.[SECTIONNUM]
                      ELSE NULL
                    END AS [SECTIONNUM] ,
                    AB.[ORDERID] ,
                    AB.[SECTION] AS [SECTION_ID] ,
                    OL.[LINEID] ,
                    AB.[TRANSID] ,
                    AB.[TRANSDATE] ,
                    O.[UNITID] ,
                    OL.[ITEMID] ,
                    C.[ACCTTYPE] AS CUSTOMERACCT ,
                    NULLIF(INV.[PAYMETHOD], '') AS PAYMETHOD ,
                    NULLIF(I.[ACCTTYPE], '') AS INVENACCT ,
                    NULLIF(OLD.[ACCTTYPE], '') AS DISCACCT ,
                    NULLIF(RO.[COSTCTCODE], '') AS REPCSTCDE ,
                    NULL AS [EXPECTED] ,
                    NULL AS [ACTUAL] ,
                    NULL AS [INVDATE] ,
                    0 AS ADJUSTEDCOST
          FROM      [dbo].[VIEW_ACCTTRAN_NONPOSTED] AS AB WITH ( NOLOCK )
                    INNER JOIN [dbo].[ORDERS] AS O WITH ( NOLOCK ) ON O.[ORDERID] = AB.[ORDERID]
                                                              AND O.[ORDERTYPE] IN (
                                                              'REPAIR',
                                                              'INDIRECT',
                                                              'FUEL TICKET'
                                                              ,'TRANSFER'
                                                               )
                                                              AND AB.[ORDERTYPE] <> 'INVENTRY ADJ'
                    INNER JOIN [dbo].[ORDERLN] AS OL WITH ( NOLOCK ) ON OL.[ORDERID] = AB.[ORDERID]
                                                              AND OL.[LINEID] = AB.[LINEID]
                    INNER JOIN [dbo].[SHOP] AS SHP WITH ( NOLOCK ) ON SHP.[SHOPID] = O.[SHOPID]
                    INNER JOIN [dbo].[ORDERSEC] AS OS WITH ( NOLOCK ) ON OS.[ORDERID] = AB.[ORDERID]
                                                              AND OS.[SECTION] = AB.[SECTION]
                    LEFT OUTER JOIN [dbo].[INVORDER] AS INV WITH ( NOLOCK ) ON INV.[ORDERID] = AB.[ORDERID]
                    LEFT OUTER JOIN [dbo].[REPORDER] AS RO WITH ( NOLOCK ) ON RO.[ORDERID] = AB.[ORDERID]
                    LEFT OUTER JOIN [dbo].[UNITS] AS UN WITH ( NOLOCK ) ON UN.[UNITID] = O.[UNITID]
                    LEFT OUTER JOIN [dbo].[ORDERLNDISCOUNT] AS OLD ( NOLOCK ) ON OLD.LINEID = OL.LINEID
                                                              AND OLD.SECTION = OL.SECTION
                                                              AND OLD.[ORDERID] = OL.[ORDERID]
                    LEFT OUTER JOIN [dbo].[REASONCD] AS RCD WITH ( NOLOCK ) ON RCD.[CODE] = OS.[REPREASON]
                    LEFT OUTER JOIN [dbo].[CUSTOMERS] AS C WITH ( NOLOCK ) ON C.CUSTID = O.CUSTID
                    LEFT OUTER JOIN [dbo].[ITEM] AS I WITH ( NOLOCK ) ON I.[ITEMID] = OL.[ITEMID]
          UNION
          SELECT    [dbo].[TMT_TRIM](O.[ORDERNUM]) AS [ORDERNUM] ,
                    [dbo].[TMT_TRIM](AB.[ORDERTYPE]) AS [ORDERTYPE] ,
                    [dbo].[TMT_ORDER_SUBTYPE](AB.[ORDERID]) AS [TYPE] ,
                    [dbo].[TMT_TRIM](SHP.[SHOPID]) AS [SHOPID] ,
                    [dbo].[TMT_TRIM](SHP.[DIVCODE]) AS [SHOP_DIV] ,
                    [dbo].[TMT_TRIM](OL.[LINETYPE]) AS [LINETYPE] ,
                    CASE AB.[ORDERTYPE]
                      WHEN 'REPAIR' THEN [dbo].[TMT_TRIM](RCD.[GROUPCODE])
                      ELSE NULL
                    END AS [REASON] ,
                    [dbo].[TMT_TRIM](OL.[CHGCATEG]) AS [CHGCATEG] ,
                    OL.[VENDORLINE] ,
                    AB.[TRANS_TYPE] ,
                    AB.[ACCOUNTID] ,
                    AB.[ACCOUNTSTRUCT] ,
                    OL.[LINETOTAL] ,
                    [dbo].[TMT_TRIM](OL.[PARTNUMBER]) AS [PARTNUMBER] ,
                    [dbo].[TMT_TRIM](OL.[DESCRIP]) AS [DESCRIP] ,
                    [dbo].[TMT_TRIM](UN.[UNITNUMBER]) AS [UNITNUMBER] ,
                    [dbo].[TMT_TRIM](UN.[DIVISIONCD]) AS [UNIT_DIV] ,
                    CASE AB.[ORDERTYPE]
                      WHEN 'REPAIR' THEN OS.[SECTIONNUM]
                      ELSE NULL
                    END AS [SECTIONNUM] ,
                    AB.[ORDERID] ,
                    AB.[SECTION] AS [SECTION_ID] ,
                    AB.[LINEID] ,
                    AB.[TRANSID] ,
                    AB.[TRANSDATE] ,
                    O.[UNITID] ,
                    OL.[ITEMID] ,
                    C.[ACCTTYPE] AS CUSTOMERACCT ,
                    NULLIF(PO.[PAYMETHOD], '') AS PAYMETHOD ,
                    NULLIF(I.[ACCTTYPE], '') AS INVENACCT ,
                    NULLIF(OLD.[ACCTTYPE], '') AS DISCACCT ,
                    NULLIF(RO.[COSTCTCODE], '') AS REPCSTCDE ,
                    NULL AS [EXPECTED] ,
                    NULL AS [ACTUAL] ,
                    NULL AS [INVDATE] ,
                    0 AS ADJUSTEDCOST
          FROM      [dbo].[VIEW_ACCTTRAN_NONPOSTED] AS AB WITH ( NOLOCK )
                    INNER JOIN [dbo].[ORDERS] AS O WITH ( NOLOCK ) ON O.[ORDERID] = AB.[ORDERID]
                                                              AND O.[ORDERTYPE] = AB.[ORDERTYPE]
                                                              AND O.[ORDERTYPE] = 'PURCHASE'
                                                              AND AB.[ORDERTYPE] <> 'INVENTRY ADJ'
                    INNER JOIN [dbo].[ORDERLN] AS OL WITH ( NOLOCK ) ON OL.[ORDERID] = AB.[ORDERID]
                                                              AND OL.[LINEID] = AB.[LINEID]
                                                              AND OL.SECTION = AB.SECTION
                    INNER JOIN [dbo].[SHOP] AS SHP WITH ( NOLOCK ) ON SHP.[SHOPID] = O.[SHOPID]
                    INNER JOIN [dbo].[ORDERSEC] AS OS WITH ( NOLOCK ) ON OS.[ORDERID] = AB.[ORDERID]
                                                              AND OS.[SECTION] = AB.[SECTION]
                    LEFT OUTER JOIN [dbo].[POINVOIC] AS PO WITH ( NOLOCK ) ON PO.[ORDERID] = AB.[ORDERID]
                                                              AND PO.INVOICENO = OS.INVOICENO
                    LEFT OUTER JOIN [dbo].[REPORDER] AS RO WITH ( NOLOCK ) ON RO.[ORDERID] = AB.[ORDERID]
                    LEFT OUTER JOIN [dbo].[UNITS] AS UN WITH ( NOLOCK ) ON UN.[UNITID] = O.[UNITID]
                    LEFT OUTER JOIN [dbo].[ORDERLNDISCOUNT] AS OLD ( NOLOCK ) ON OLD.[ORDERID] = AB.[ORDERID]
                                                              AND OLD.LINEID = OL.LINEID
                                                              AND OLD.SECTION = OL.SECTION
                    LEFT OUTER JOIN [dbo].[REASONCD] AS RCD WITH ( NOLOCK ) ON RCD.[CODE] = OS.[REPREASON]
                    LEFT OUTER JOIN [dbo].[CUSTOMERS] AS C WITH ( NOLOCK ) ON C.CUSTID = O.CUSTID
                    LEFT OUTER JOIN [dbo].[PURORDER] AS P WITH ( NOLOCK ) ON P.[ORDERID] = AB.[ORDERID]
                    LEFT OUTER JOIN [dbo].[ITEM] AS I WITH ( NOLOCK ) ON I.[ITEMID] = OL.[ITEMID]
          UNION
          SELECT    [dbo].[TMT_TRIM](O.[ORDERNUM]) AS [ORDERNUM] ,
                    [dbo].[TMT_TRIM](AB.[ORDERTYPE]) AS [ORDERTYPE] ,
                    [dbo].[TMT_ORDER_SUBTYPE](O.[ORDERID]) AS [TYPE] ,
                    [dbo].[TMT_TRIM](O.[SHOPID]) AS [SHOPID] ,
                    [dbo].[TMT_TRIM](SHP.[DIVCODE]) AS [SHOP_DIV] ,
                    [dbo].[TMT_TRIM](OL.[LINETYPE]) AS [LINETYPE] ,
                    CASE AB.[ORDERTYPE]
                      WHEN 'REPAIR' THEN [dbo].[TMT_TRIM](RCD.[GROUPCODE])
                      ELSE NULL
                    END AS [REASON] ,
                    [dbo].[TMT_TRIM](OL.[CHGCATEG]) AS [CHGCATEG] ,
                    OL.[VENDORLINE] ,
                    AB.[TRANS_TYPE] ,
                    AB.[ACCOUNTID] ,
                    AB.[ACCOUNTSTRUCT] ,
                    OL.[LINETOTAL] ,
                    [dbo].[TMT_TRIM](OL.[PARTNUMBER]) AS [PARTNUMBER] ,
                    [dbo].[TMT_TRIM](OL.[DESCRIP]) AS [DESCRIP] ,
                    [dbo].[TMT_TRIM](UN.[UNITNUMBER]) AS [UNITNUMBER] ,
                    [dbo].[TMT_TRIM](UN.[DIVISIONCD]) AS [UNIT_DIV] ,
                    CASE AB.[ORDERTYPE]
                      WHEN 'REPAIR' THEN OS.[SECTIONNUM]
                      ELSE NULL
                    END AS [SECTIONNUM] ,
                    AB.[ORDERID] ,
                    AB.[SECTION] AS [SECTION_ID] ,
                    OL.[LINEID] ,
                    AB.[TRANSID] ,
                    AB.[TRANSDATE] ,
                    O.[UNITID] ,
                    OL.[ITEMID] ,
                    C.[ACCTTYPE] AS CUSTOMERACCT ,
                    NULLIF(INV.[PAYMETHOD], '') AS PAYMETHOD ,
                    NULLIF(I.[ACCTTYPE], '') AS INVENACCT ,
                    NULLIF(OLD.[ACCTTYPE], '') AS DISCACCT ,
                    NULLIF(RO.[COSTCTCODE], '') AS REPCSTCDE ,
                    NULL AS [EXPECTED] ,
                    NULL AS [ACTUAL] ,
                    NULL AS [INVDATE] ,
                    0 AS ADJUSTEDCOST
          FROM      [dbo].[VIEW_ACCTTRAN_NONPOSTED] AS AB WITH ( NOLOCK )
                    INNER JOIN [dbo].[ORDERS] AS O WITH ( NOLOCK ) ON O.[ORDERID] = AB.[ORDERID]
                                                              AND O.[ORDERTYPE] = 'INVOICE'
                                                              AND AB.[ORDERTYPE] <> 'INVENTRY ADJ'
                    INNER JOIN [dbo].[ORDERLN] AS OL WITH ( NOLOCK ) ON OL.[ORDERID] = AB.[ORDERID]
                                                              AND OL.[LINEID] = AB.[LINEID]
                    INNER JOIN [dbo].[INVORDER] AS INV WITH ( NOLOCK ) ON INV.[ORDERID] = AB.[ORDERID]
                    INNER JOIN [dbo].[SHOP] AS SHP WITH ( NOLOCK ) ON SHP.[SHOPID] = O.[SHOPID]
                    INNER JOIN [dbo].[ORDERSEC] AS OS WITH ( NOLOCK ) ON OS.[ORDERID] = AB.[ORDERID]
                                                              AND OS.[SECTION] = AB.[SECTION]
                    LEFT OUTER JOIN [dbo].[REPORDER] AS RO WITH ( NOLOCK ) ON RO.[ORDERID] = AB.[ORDERID]
                    LEFT OUTER JOIN [dbo].[UNITS] AS UN WITH ( NOLOCK ) ON UN.[UNITID] = O.[UNITID]
                    LEFT OUTER JOIN [dbo].[ORDERLNDISCOUNT] AS OLD ( NOLOCK ) ON OLD.LINEID = OL.LINEID
                                                              AND OLD.SECTION = OL.SECTION
                                                              AND OLD.[ORDERID] = OL.[ORDERID]
                    LEFT OUTER JOIN [dbo].[REASONCD] AS RCD WITH ( NOLOCK ) ON RCD.[CODE] = OS.[REPREASON]
                    LEFT OUTER JOIN [dbo].[CUSTOMERS] AS C WITH ( NOLOCK ) ON C.CUSTID = O.CUSTID
                    LEFT OUTER JOIN [dbo].[ITEM] AS I WITH ( NOLOCK ) ON I.[ITEMID] = OL.[ITEMID]
          UNION
          SELECT    NULL AS [ORDERNUM] ,
                    [dbo].[TMT_TRIM](AB.[ORDERTYPE]) AS [ORDERTYPE] ,
                    [dbo].[TMT_ORDER_SUBTYPE](AB.[ORDERID]) AS [TYPE] ,
                    [dbo].[TMT_TRIM](P.[SHOPID]) AS [SHOPID] ,
                    [dbo].[TMT_TRIM](SHP.[DIVCODE]) AS [SHOP_DIV] ,
                    NULL AS [LINETYPE] ,
                    NULL AS [REASON] ,
                    NULL AS [CHGCATEG] ,
                    NULL AS VENDORLINE ,
                    AB.[TRANS_TYPE] ,
                    [dbo].[TMT_TRIM](AB.[ACCOUNTID]) AS [ACCOUNTID] ,
                    [dbo].[TMT_TRIM](AB.[ACCOUNTSTRUCT]) AS [ACCOUNTSTRUCT] ,
                 --   PIT.[ADJCOST] AS [LINETOTAL] ,
                    (PIT.ADJCOST * (PIT.ACTUAL - PIT.EXPECTED)) AS [LINETOTAL] ,
                    [dbo].[TMT_PARTNUMBER](NULL, PIT.[ITEMID], 'Y') AS [PARTNUMBER] ,
                    [dbo].[TMT_TRIM](PIT.[DESCRIP]) AS [DESCRIP] ,
                    NULL AS [UNITNUMBER] ,
                    NULL AS [UNIT_DIV] ,
                    NULL AS [SECTIONNUM] ,
                    AB.[ORDERID] ,
                    AB.[SECTION] AS [SECTION_ID] ,
                    AB.[LINEID] ,
                    AB.[TRANSID] ,
                    AB.[TRANSDATE] ,
                    NULL AS UNITID ,
                    PIT.[ITEMID] ,
                    NULL AS CUSTOMERACCT ,
                    NULL AS PAYMETHOD ,
                    NULL AS INVENACCT ,
                    NULL AS DISCACCT ,
                    NULL AS REPCSTCDE ,
                    PIT.[EXPECTED] ,
                    PIT.[ACTUAL] ,
                    P.[INVDATE] ,
                    ( PIT.ADJCOST * ( PIT.ACTUAL - PIT.EXPECTED ) ) AS ADJUSTEDCOST
          FROM      [dbo].[VIEW_ACCTTRAN_NONPOSTED] AB ( NOLOCK )
                    INNER JOIN [dbo].[PHYSINV] P ( NOLOCK ) ON P.[PHYSINVNO] = AB.[ORDERID]
                    LEFT OUTER JOIN [dbo].[PINVITEM] PIT ( NOLOCK ) ON PIT.[PHYSINVNO] = AB.[ORDERID]
                                                              AND PIT.[PINVITEMID] = AB.[LINEID]
                    LEFT OUTER JOIN [dbo].[SHOP] SHP ( NOLOCK ) ON SHP.[SHOPID] = P.[SHOPID]
          WHERE     AB.[ORDERTYPE] = 'INVENTRY ADJ'
        ) AS V1
GO
