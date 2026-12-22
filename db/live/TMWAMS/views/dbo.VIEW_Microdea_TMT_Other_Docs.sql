CREATE VIEW [dbo].[VIEW_Microdea_TMT_Other_Docs]
AS
SELECT    
ord.ORDERID,
ord.ORDERTYPE as [Image Type],
ord.ORDERNUM AS [Order Number],
CASE WHEN ord.ORDERTYPE IN ('PURCHASE') THEN ord.ORDERNUM ELSE NULL END AS [PO Number],
CASE WHEN ORD.ORDERTYPE IN ('REPAIR', 'INDIRECT') AND rep.ordernum IS NULL THEN ord.ORDERNUM ELSE rep.ordernum END AS [Repair Order Number],
ord.SHOPID as [Domicile],
u.UNITNUMBER as [Unit ID], 
u.serialno as [VIN Number], 
p.LASTDONE as [Last Annual] ,
u.divisioncd as [Division], 
u.MAKE as [Unit Make],
u.MODEL as [Unit Model],
u.MODELYEAR as [Unit Year],
u.type as [Unit Type],
u.STATUS as [Unit Status],
u.ACTIVCODE as [Unit Features],
m.reading as [Meter Reading],
v.NAME AS [Vendor Name],
ord.VENDOR AS [Vendor ID], 
inv.INVOICENO AS [Vendor Invoice Number], 
inv.INVDATE AS [Vendor Invoice Date], 
inv.AMTBILLED AS [Vendor Invoice Amount], 
pur.PAYMETHOD as [Pay Method], 
CASE WHEN ORD.ORDERTYPE IN ('PURCHASE') THEN ord.OPENED ELSE NULL END AS [PO Date Opened], 
CASE WHEN ORD.ORDERTYPE IN ('PURCHASE') THEN ord.Closed ELSE NULL END AS [PO Date Closed], CASE WHEN ORD.ORDERTYPE IN ('REPAIR', 'INDIRECT') THEN ord.OPENED ELSE
                             (SELECT        Opened
                               FROM            ORDERS(NOLOCK)
                               WHERE        ORDERID = ord.REFORDERID) END AS [Repair Date Opened], CASE WHEN ORD.ORDERTYPE IN ('REPAIR', 'INDIRECT') THEN ord.Closed ELSE
                             (SELECT        CLOSED
                               FROM            ORDERS(NOLOCK)
                               WHERE        ORDERID = ord.REFORDERID) END AS [Repair Date Closed], CASE WHEN ord.ORDERTYPE IN ('PURCHASE') THEN
                             (SELECT        ordernum
                               FROM            orders(NOLOCK)
                               WHERE        orderid =
                                                             (SELECT        ORDERS.REFINVOICE
                                                               FROM            ORDERS(NOLOCK)
                                                               WHERE        ORDERID = ord.REFORDERID)) WHEN ord.ORDERTYPE IN ('REPAIR', 'INDIRECT') THEN
                             (SELECT        ORDERNUM
                               FROM            ORDERS(NOLOCK)
                               WHERE        ORDERID = ord.refinvoice) ELSE NULL END AS [Invoice Number],  CASE WHEN ord.ORDERTYPE IN ('PURCHASE') THEN
                             (SELECT        opened
                               FROM            orders(NOLOCK)
                               WHERE        orderid =
                                                             (SELECT        ORDERS.REFINVOICE
                                                               FROM            ORDERS(NOLOCK)
                                                               WHERE        ORDERID = ord.REFORDERID)) WHEN ord.ORDERTYPE IN ('REPAIR', 'INDIRECT') THEN
                             (SELECT        opened
                               FROM            ORDERS(NOLOCK)
                               WHERE        ORDERID = ord.refinvoice) ELSE NULL END AS [Invoice Date Opened], CASE WHEN ord.ORDERTYPE IN ('PURCHASE') THEN
                             (SELECT        CLOSED
                               FROM            orders(NOLOCK)
                               WHERE        orderid =
                                                             (SELECT        ORDERS.REFINVOICE
                                                               FROM            ORDERS(NOLOCK)
                                                               WHERE        ORDERID = ord.REFORDERID)) WHEN ord.ORDERTYPE IN ('REPAIR', 'INDIRECT') THEN
                             (SELECT        CLOSED
                               FROM            ORDERS(NOLOCK)
                               WHERE        ORDERID = ord.refinvoice) ELSE NULL END AS [Invoice Date Closed]
							
							
					

FROM            dbo.ORDERS AS ord WITH (NOLOCK) LEFT OUTER JOIN
                         dbo.PURORDER AS pur WITH (NOLOCK) ON ord.ORDERID = pur.ORDERID LEFT OUTER JOIN
                         dbo.REPORDER AS rep WITH (NOLOCK) ON ord.REFORDERID = rep.ORDERID LEFT OUTER JOIN
                         dbo.POINVOIC AS inv WITH (NOLOCK) ON ord.ORDERID = inv.ORDERID LEFT OUTER JOIN
                         dbo.ORDERSEC AS os WITH (NOLOCK) ON ord.ORDERID = os.ORDERID LEFT OUTER JOIN
                         dbo.VENDORS AS v WITH (NOLOCK) ON ord.VENDOR = v.VENDORID left outer join
						 dbo.units as u with (nolock) on ord.UNITID = u.unitid   left outer join
						 dbo.PMSCHED as p with (nolock) on ord.unitID = p.UNITID and p.compcode = '000-004' left outer join
						 dbo.VIEW_METERREADING as m with (nolock) on CASE WHEN ORD.ORDERTYPE IN ('REPAIR', 'INDIRECT') AND rep.ordernum IS NULL THEN ord.ORDERNUM ELSE rep.ordernum END  = m.ORDERNUM --left outer join
						 --dbo.orderln as oln with (nolock) on ord.orderid = oln.orderid --and oln.DESCRIP like '%E-Test%'
where os.SECCOMMENT like '%Test%' or os.compcode = '000-004' or os.COMPLAINT ='RETORQUE'
--where (oln.DESCRIP like '%E-Test%' or (oln.compcode = '000-004' and os.compcode = '000-004' and oln.linetype = 'labor' and oln.LINETOTAL <> 0) or os.COMPLAINT ='RETORQUE')
GO
