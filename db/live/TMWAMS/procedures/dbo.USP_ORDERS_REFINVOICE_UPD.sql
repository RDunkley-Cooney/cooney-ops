----------------------------------
---  TMT AMS from TMWSYSTEMS
--- CREATED 11/2/2015  NP PTS: 96352- update the RefInvoice column of an existing Repair Order with the OrderID of an existing Invoice
----------------------------------
CREATE PROCEDURE [dbo].[USP_ORDERS_REFINVOICE_UPD]
@ORDERID [INTEGER] ,
@INVOICEORDERID [INTEGER]
AS
BEGIN
SET NOCOUNT ON;
IF EXISTS ( SELECT  [ORDERID]
FROM    [dbo].[ORDERS] WITH ( NOLOCK )
WHERE   [ORDERID] = @INVOICEORDERID
AND         [ORDERTYPE] = 'INVOICE' )
BEGIN
UPDATE      [dbo].[ORDERS]
SET         REFINVOICE = CAST(@INVOICEORDERID as CHAR (12))
WHERE [ORDERID] = @ORDERID
END
END
GO
