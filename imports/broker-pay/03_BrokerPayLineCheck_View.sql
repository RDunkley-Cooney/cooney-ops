/*
    dbo.vBrokerPayLineCheck -- every owner-operator payment line with what
    TMW shows for that order, to check broker pay against the orders.
    Run on CnySQL1 in DBA after 01 (needs dbo.OrdersReporting and
    dbo.OrderLegs from exports/orders-reporting). Safe to re-run.

      In TMW          1 = the order is in OrdersReporting (completed CBS
                      orders delivered since 2025-01-01)
      TMW ...         the order's bill-to, delivery date, line haul, fuel
                      surcharge, pickup / delivery tractor and driver
      Tractor Match   1 = the line's tractor is on one of the order's TMW legs
                      (OrderLegs) or is its pickup / delivery tractor
      Times Paid      paid lines (Total <> 0) for this order across every
                      settlement loaded
      Pay % Of Line Haul   Gross / TMW Line Haul Revenue
      Check Status, first that applies:
        No order            the line has no order number (extra pay)
        Not in TMW          order number not found in OrdersReporting
        Paid more than once the order has more than one paid line
        Different tractor   the line's tractor isn't on the order in TMW
        OK
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.vBrokerPayLineCheck', 'V') IS NOT NULL DROP VIEW dbo.vBrokerPayLineCheck;
GO

CREATE VIEW dbo.vBrokerPayLineCheck
AS
SELECT
    L.LineID,
    L.SettlementID,
    L.PayPeriodEnd                              AS [Pay Period End],
    L.Unit,
    S.CompanyName                               AS [Company],
    S.DriverName                                AS [Driver],
    L.LineNumber                                AS [Line],
    L.OrderNumber                               AS [Order Number],
    L.OrderDateTime                             AS [Order Date],
    L.ShipperCity                               AS [Shipper City],
    L.ConsigneeCity                             AS [Consignee City],
    L.Tractor,
    L.Trailer,
    L.Gross,
    L.Hourly,
    L.Bonus,
    L.Weekend,
    L.Total,
    L.Note,
    CASE WHEN R.[Order Number] IS NULL THEN 0 ELSE 1 END AS [In TMW],
    R.[Bill To]                                 AS [TMW Bill To],
    R.[Delivery Date Only]                      AS [TMW Delivery Date],
    R.[Line Haul Revenue]                       AS [TMW Line Haul],
    R.[Fuel Surcharge]                          AS [TMW Fuel Surcharge],
    R.[Pickup Tractor]                          AS [TMW Pickup Tractor],
    R.[Delivery Tractor]                        AS [TMW Delivery Tractor],
    R.[Pickup DriverName]                       AS [TMW Pickup Driver],
    R.[Delivery DriverName]                     AS [TMW Delivery Driver],
    CASE WHEN L.Tractor IS NULL OR R.[Order Number] IS NULL THEN NULL
         WHEN L.Tractor IN (R.[Pickup Tractor], R.[Delivery Tractor]) OR TL.Legs > 0 THEN 1
         ELSE 0 END                             AS [Tractor Match],
    ISNULL(P.TimesPaid, 0)                      AS [Times Paid],
    CAST(CASE WHEN R.[Line Haul Revenue] > 0 AND L.Gross IS NOT NULL
              THEN 100.0 * L.Gross / R.[Line Haul Revenue] END AS decimal(6, 1)) AS [Pay % Of Line Haul],
    CASE
        WHEN L.OrderNumber IS NULL                                          THEN 'No order'
        WHEN R.[Order Number] IS NULL                                       THEN 'Not in TMW'
        WHEN ISNULL(P.TimesPaid, 0) > 1 AND ISNULL(L.Total, 0) <> 0         THEN 'Paid more than once'
        WHEN L.Tractor IS NOT NULL
         AND NOT (L.Tractor IN (R.[Pickup Tractor], R.[Delivery Tractor]) OR TL.Legs > 0) THEN 'Different tractor'
        ELSE 'OK'
    END                                         AS [Check Status]
FROM dbo.BrokerPayLine AS L
JOIN dbo.BrokerPaySettlement AS S
    ON S.SettlementID = L.SettlementID
LEFT JOIN dbo.OrdersReporting AS R
    ON R.[Order Number] = L.OrderNumber
OUTER APPLY (
    SELECT COUNT(*) AS Legs
    FROM dbo.OrderLegs AS G
    WHERE G.[Order Number] = L.OrderNumber AND G.[Tractor] = L.Tractor
) AS TL
OUTER APPLY (
    SELECT COUNT(*) AS TimesPaid
    FROM dbo.BrokerPayLine AS X
    WHERE X.OrderNumber = L.OrderNumber AND ISNULL(X.Total, 0) <> 0
) AS P;
GO

GRANT SELECT ON dbo.vBrokerPayLineCheck TO [reporting_svc];
GO
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.vBrokerPayLineCheck TO [report_ro];');
GO

/*  One pay period:
    SELECT [Check Status], COUNT(*) AS Lines, SUM(Total) AS Paid
    FROM dbo.vBrokerPayLineCheck WHERE [Pay Period End] = '2026-01-03'
    GROUP BY [Check Status];

    Settlement summary by unit:
    SELECT PayPeriodEnd, Unit, CompanyName, DriverName, TotalEarnings, Deductions, NetPay, PaymentLines
    FROM dbo.BrokerPaySettlement WHERE PayPeriodEnd = '2026-01-03' ORDER BY Unit;
*/
