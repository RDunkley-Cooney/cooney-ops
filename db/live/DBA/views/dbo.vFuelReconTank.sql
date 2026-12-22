CREATE VIEW dbo.vFuelReconTank
AS
WITH D AS (                                         -- bulk delivered in (counted: invoice, else sheet)
    SELECT Site, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date) AS MonthStart,
           SUM(Litres) AS DeliveredLitres, SUM(Amount) AS DeliveredAmount, COUNT(*) AS Deliveries
    FROM dbo.FuelTransaction
    WHERE Direction = 'Tank' AND Counted = 1 AND ProductType = 'Diesel' AND Site IS NOT NULL AND IsFraud = 0
    GROUP BY Site, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date)
), P AS (                                           -- pumped out to trucks (every pump transaction: it left the tank)
    SELECT Site, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date) AS MonthStart,
           SUM(Litres) AS PumpedLitres, COUNT(*) AS PumpFills
    FROM dbo.FuelTransaction
    WHERE Source = 'YardPump' AND ProductType = 'Diesel' AND Site IS NOT NULL AND IsFraud = 0
    GROUP BY Site, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date)
), L AS (SELECT Site, MonthStart, SUM(CASE WHEN rf = 1 THEN NetL END) AS StartNetL, SUM(CASE WHEN rl = 1 THEN NetL END) AS EndNetL,
                  MIN(ReadingTime) AS FirstReading, MAX(ReadingTime) AS LastReading
           FROM (SELECT Site, TankName, NetL, ReadingTime, CAST(DATEADD(month, DATEDIFF(month, 0, ReadingTime), 0) AS date) AS MonthStart,
                        ROW_NUMBER() OVER (PARTITION BY Site, TankName, DATEADD(month, DATEDIFF(month, 0, ReadingTime), 0) ORDER BY ReadingTime) AS rf,
                        ROW_NUMBER() OVER (PARTITION BY Site, TankName, DATEADD(month, DATEDIFF(month, 0, ReadingTime), 0) ORDER BY ReadingTime DESC) AS rl
                 FROM dbo.FuelTankInventory WHERE Product NOT LIKE '%DEF%') AS R
           GROUP BY Site, MonthStart
), K AS (
    SELECT Site, MonthStart FROM D UNION SELECT Site, MonthStart FROM P UNION SELECT Site, MonthStart FROM L
)
SELECT K.Site, K.MonthStart, D.Deliveries, D.DeliveredLitres, D.DeliveredAmount, P.PumpFills, P.PumpedLitres,
       CAST(ISNULL(D.DeliveredLitres, 0) - ISNULL(P.PumpedLitres, 0) AS decimal(12, 2)) AS BookChangeLitres,
       L.FirstReading, L.StartNetL, L.LastReading, L.EndNetL,
       CAST(L.EndNetL - L.StartNetL AS decimal(12, 2)) AS MeasuredChangeLitres,
       CAST((L.EndNetL - L.StartNetL) - (ISNULL(D.DeliveredLitres, 0) - ISNULL(P.PumpedLitres, 0)) AS decimal(12, 2)) AS VarianceLitres
FROM K
LEFT JOIN D ON D.Site = K.Site AND D.MonthStart = K.MonthStart
LEFT JOIN P ON P.Site = K.Site AND P.MonthStart = K.MonthStart
LEFT JOIN L ON L.Site = K.Site AND L.MonthStart = K.MonthStart;
GO
