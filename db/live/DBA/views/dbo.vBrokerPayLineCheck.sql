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
    R.[Order Stage]                             AS [TMW Order Stage],
    R.[Pickup Tractor]                          AS [TMW Pickup Tractor],
    R.[Delivery Tractor]                        AS [TMW Delivery Tractor],
    R.[Pickup DriverName]                       AS [TMW Pickup Driver],
    R.[Delivery DriverName]                     AS [TMW Delivery Driver],
    CASE WHEN L.Tractor IS NULL OR R.[Order Number] IS NULL THEN NULL
         WHEN L.Tractor IN (R.[Pickup Tractor], R.[Delivery Tractor]) OR TL.Legs > 0 THEN 1
         ELSE 0 END                             AS [Tractor Match],
    ISNULL(P.TimesPaid, 0)                      AS [Times Paid],
    -- the other settlements this order is on, e.g. "2026-09-12 831; 2026-09-26 831" (missed billing paid later)
    STUFF((SELECT '; ' + CONVERT(varchar(10), X.PayPeriodEnd, 120) + ' ' + X.Unit
           FROM dbo.BrokerPayLine AS X
           WHERE O.RealOrder = 1 AND X.OrderNumber = L.OrderNumber AND X.LineID <> L.LineID AND ISNULL(X.Total, 0) <> 0
           ORDER BY X.PayPeriodEnd, X.Unit
           FOR XML PATH('')), 1, 2, '')         AS [Also Paid In],
    CAST(CASE WHEN R.[Line Haul Revenue] > 0 AND L.Gross IS NOT NULL
              THEN 100.0 * L.Gross / R.[Line Haul Revenue] END AS decimal(6, 1)) AS [Pay % Of Line Haul],
    CASE
        WHEN O.RealOrder = 0                                                THEN 'No order'
        WHEN R.[Order Number] IS NULL                                       THEN 'Not in TMW'
        WHEN R.[Order Status] = 'CAN'                                       THEN 'Cancelled in TMW'
        WHEN R.[Order Status] <> 'CMP'                                      THEN 'Not completed'
        WHEN ISNULL(P.TimesPaid, 0) > 1 AND ISNULL(L.Total, 0) <> 0         THEN 'Paid more than once'
        WHEN L.Tractor IS NOT NULL
         AND NOT (L.Tractor IN (R.[Pickup Tractor], R.[Delivery Tractor]) OR TL.Legs > 0) THEN 'Different tractor'
        ELSE 'OK'
    END                                         AS [Check Status]
FROM dbo.BrokerPayLine AS L
JOIN dbo.BrokerPaySettlement AS S
    ON S.SettlementID = L.SettlementID
-- "-", blank or "0" on the sheet = work with no order
CROSS APPLY (SELECT CASE WHEN L.OrderNumber LIKE '%[1-9]%' THEN 1 ELSE 0 END AS RealOrder) AS O
LEFT JOIN dbo.OrdersReporting AS R
    ON R.[Order Number] = L.OrderNumber AND O.RealOrder = 1
OUTER APPLY (
    SELECT COUNT(*) AS Legs
    FROM dbo.OrderLegs AS G
    WHERE G.[Order Number] = L.OrderNumber AND G.[Tractor] = L.Tractor
      AND G.[Status] IN ('STD', 'CMP')      -- driven legs only
) AS TL
OUTER APPLY (
    SELECT COUNT(*) AS TimesPaid
    FROM dbo.BrokerPayLine AS X
    WHERE O.RealOrder = 1 AND X.OrderNumber = L.OrderNumber AND ISNULL(X.Total, 0) <> 0
) AS P;
GO
