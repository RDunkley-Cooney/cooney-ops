CREATE VIEW [dbo].[VIEW_Microdea_TMT_NEW]
AS
SELECT        ord.ORDERTYPE, ord.ORDERNUM AS OrderNumber, CASE WHEN ord.ORDERTYPE IN ('PURCHASE') THEN ord.ORDERNUM ELSE NULL END AS PONumber, CASE WHEN ORD.ORDERTYPE IN ('REPAIR', 
                         'INDIRECT') AND rep.ordernum IS NULL THEN ord.ORDERNUM ELSE rep.ordernum END AS RONumber, ord.SHOPID, ord.VENDOR AS VendorID, inv.INVOICENO AS VendorInvoiceNumber, 
                         inv.INVDATE AS VendorInvoiceDate, inv.AMTBILLED AS VendorInvoiceAmount, pur.PAYMETHOD, CASE WHEN ORD.ORDERTYPE IN ('PURCHASE') THEN ord.OPENED ELSE NULL END AS POOpenDate, 
                         CASE WHEN ORD.ORDERTYPE IN ('PURCHASE') THEN ord.Closed ELSE NULL END AS POCloseDate, CASE WHEN ORD.ORDERTYPE IN ('REPAIR', 'INDIRECT') THEN ord.OPENED ELSE
                             (SELECT        Opened
                               FROM            ORDERS(NOLOCK)
                               WHERE        ORDERID = ord.REFORDERID) END AS ROOpenDate, CASE WHEN ORD.ORDERTYPE IN ('REPAIR', 'INDIRECT') THEN ord.Closed ELSE
                             (SELECT        CLOSED
                               FROM            ORDERS(NOLOCK)
                               WHERE        ORDERID = ord.REFORDERID) END AS ROCloseDate, CASE WHEN ord.ORDERTYPE IN ('PURCHASE') THEN
                             (SELECT        ordernum
                               FROM            orders(NOLOCK)
                               WHERE        orderid =
                                                             (SELECT        ORDERS.REFINVOICE
                                                               FROM            ORDERS(NOLOCK)
                                                               WHERE        ORDERID = ord.REFORDERID)) WHEN ord.ORDERTYPE IN ('REPAIR', 'INDIRECT') THEN
                             (SELECT        ORDERNUM
                               FROM            ORDERS(NOLOCK)
                               WHERE        ORDERID = ord.refinvoice) ELSE NULL END AS CustomerInvoiceNum, CASE WHEN ord.ORDERTYPE IN ('PURCHASE') THEN
                             (SELECT        TOTALAMT
                               FROM            orders(NOLOCK)
                               WHERE        orderid =
                                                             (SELECT        ORDERS.REFINVOICE
                                                               FROM            ORDERS(NOLOCK)
                                                               WHERE        ORDERID = ord.REFORDERID)) WHEN ord.ORDERTYPE IN ('REPAIR', 'INDIRECT') THEN
                             (SELECT        TOTALAMT
                               FROM            ORDERS(NOLOCK)
                               WHERE        ORDERID = ord.refinvoice) ELSE NULL END AS CustomerInvoiceAmount, CASE WHEN ord.ORDERTYPE IN ('PURCHASE') THEN
                             (SELECT        opened
                               FROM            orders(NOLOCK)
                               WHERE        orderid =
                                                             (SELECT        ORDERS.REFINVOICE
                                                               FROM            ORDERS(NOLOCK)
                                                               WHERE        ORDERID = ord.REFORDERID)) WHEN ord.ORDERTYPE IN ('REPAIR', 'INDIRECT') THEN
                             (SELECT        opened
                               FROM            ORDERS(NOLOCK)
                               WHERE        ORDERID = ord.refinvoice) ELSE NULL END AS CustomerInvoiceOpened, CASE WHEN ord.ORDERTYPE IN ('PURCHASE') THEN
                             (SELECT        CLOSED
                               FROM            orders(NOLOCK)
                               WHERE        orderid =
                                                             (SELECT        ORDERS.REFINVOICE
                                                               FROM            ORDERS(NOLOCK)
                                                               WHERE        ORDERID = ord.REFORDERID)) WHEN ord.ORDERTYPE IN ('REPAIR', 'INDIRECT') THEN
                             (SELECT        CLOSED
                               FROM            ORDERS(NOLOCK)
                               WHERE        ORDERID = ord.refinvoice) ELSE NULL END AS CustomerInvoiceClosed, os.SECTIONNUM, v.NAME AS VendorName, os.SECTION, ord.TOTALAMT
FROM            dbo.ORDERS AS ord WITH (NOLOCK) LEFT OUTER JOIN
                         dbo.PURORDER AS pur WITH (NOLOCK) ON ord.ORDERID = pur.ORDERID LEFT OUTER JOIN
                         dbo.REPORDER AS rep WITH (NOLOCK) ON ord.REFORDERID = rep.ORDERID LEFT OUTER JOIN
                         dbo.POINVOIC AS inv WITH (NOLOCK) ON ord.ORDERID = inv.ORDERID LEFT OUTER JOIN
                         dbo.ORDERSEC AS os WITH (NOLOCK) ON ord.ORDERID = os.ORDERID LEFT OUTER JOIN
                         dbo.VENDORS AS v WITH (NOLOCK) ON ord.VENDOR = v.VENDORID
GO
