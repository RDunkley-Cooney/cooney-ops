/*
    10_FuelRecon_DEF.sql   (2026-11-25)   Run on CnySQL1 in DBA as an admin, after 07 and 08. Safe to re-run.

    DEF reconciliation, next to the diesel views in script 08 (those stay diesel-only and unchanged):

      dbo.vFuelReconTankDEF   per yard and month: DEF delivered into the yard tanks vs DEF pumped out to trucks.
                                Delivered  FuelTransaction Direction 'Tank', ProductType 'DEF', Counted = 1
                                           (a supplier invoice line when there is one, else the Yard Fuel sheet's
                                           DEF invoice block; sheet DEF rows have a month, no date)
                                Pumped     Source 'YardPump', ProductType 'DEF' (every pump transaction)
                                DifferenceLitres = delivered - pumped (+ = more in than out: stock built up, or a
                                pump fill not recorded; - = more out than in: stock drawn down, or a delivery missing)
                                Tank monitor columns where a monitor reads a DEF tank (Product like '%DEF%').
      dbo.vFuelReconTruckDEF  per truck and month: DEF bought (card file vs daily: PetroPass / Stinson / yard pumps),
                              plus the truck's counted diesel and DEF as a % of diesel (normally about 2-3 %).

    DEF bought at cardlocks (Stinson, PetroPass) goes straight into trucks: it is on the truck view, not the tank view.
*/
USE [DBA];
GO

-- ---------------------------------------------------------------------------
-- Yard DEF: delivered in vs pumped out
-- ---------------------------------------------------------------------------
IF OBJECT_ID('dbo.vFuelReconTankDEF', 'V') IS NOT NULL DROP VIEW dbo.vFuelReconTankDEF;
GO
DECLARE @lvl nvarchar(max);
SET @lvl = CASE WHEN OBJECT_ID('dbo.FuelTankInventory', 'U') IS NOT NULL
    THEN N'SELECT Site, MonthStart, SUM(CASE WHEN rf = 1 THEN NetL END) AS StartNetL, SUM(CASE WHEN rl = 1 THEN NetL END) AS EndNetL,
                  MIN(ReadingTime) AS FirstReading, MAX(ReadingTime) AS LastReading
           FROM (SELECT Site, TankName, NetL, ReadingTime, CAST(DATEADD(month, DATEDIFF(month, 0, ReadingTime), 0) AS date) AS MonthStart,
                        ROW_NUMBER() OVER (PARTITION BY Site, TankName, DATEADD(month, DATEDIFF(month, 0, ReadingTime), 0) ORDER BY ReadingTime) AS rf,
                        ROW_NUMBER() OVER (PARTITION BY Site, TankName, DATEADD(month, DATEDIFF(month, 0, ReadingTime), 0) ORDER BY ReadingTime DESC) AS rl
                 FROM dbo.FuelTankInventory WHERE Product LIKE ''%DEF%'') AS R
           GROUP BY Site, MonthStart'
    ELSE N'SELECT CAST(NULL AS varchar(30)) AS Site, CAST(NULL AS date) AS MonthStart, CAST(NULL AS decimal(12, 2)) AS StartNetL,
                  CAST(NULL AS decimal(12, 2)) AS EndNetL, CAST(NULL AS datetime) AS FirstReading, CAST(NULL AS datetime) AS LastReading WHERE 1 = 0' END;
EXEC (N'
CREATE VIEW dbo.vFuelReconTankDEF
AS
WITH D AS (                                         -- DEF delivered in (counted: invoice line, else the sheet)
    SELECT Site, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date) AS MonthStart,
           SUM(Litres) AS DeliveredLitres, SUM(Amount) AS DeliveredAmount, COUNT(*) AS Deliveries,
           SUM(CASE WHEN Source = ''Invoice'' THEN 1 ELSE 0 END) AS FromInvoice,
           SUM(CASE WHEN Source = ''YardSheet'' THEN 1 ELSE 0 END) AS FromSheet
    FROM dbo.FuelTransaction
    WHERE Direction = ''Tank'' AND Counted = 1 AND ProductType = ''DEF'' AND Site IS NOT NULL AND IsFraud = 0
    GROUP BY Site, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date)
), P AS (                                           -- DEF pumped out to trucks
    SELECT Site, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date) AS MonthStart,
           SUM(Litres) AS PumpedLitres, COUNT(*) AS PumpFills
    FROM dbo.FuelTransaction
    WHERE Source = ''YardPump'' AND ProductType = ''DEF'' AND Site IS NOT NULL AND IsFraud = 0
    GROUP BY Site, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date)
), L AS (' + @lvl + N'
), K AS (
    SELECT Site, MonthStart FROM D UNION SELECT Site, MonthStart FROM P UNION SELECT Site, MonthStart FROM L
)
SELECT K.Site, K.MonthStart,
       D.Deliveries, D.FromInvoice, D.FromSheet, D.DeliveredLitres, D.DeliveredAmount,
       P.PumpFills, P.PumpedLitres,
       CAST(ISNULL(D.DeliveredLitres, 0) - ISNULL(P.PumpedLitres, 0) AS decimal(12, 2)) AS DifferenceLitres,
       CAST(CASE WHEN D.DeliveredLitres > 0 THEN (D.DeliveredLitres - ISNULL(P.PumpedLitres, 0)) * 100.0 / D.DeliveredLitres END AS decimal(7, 1)) AS DifferencePct,
       L.FirstReading, L.StartNetL, L.LastReading, L.EndNetL,
       CAST(L.EndNetL - L.StartNetL AS decimal(12, 2)) AS MeasuredChangeLitres,
       CAST((L.EndNetL - L.StartNetL) - (ISNULL(D.DeliveredLitres, 0) - ISNULL(P.PumpedLitres, 0)) AS decimal(12, 2)) AS VarianceLitres
FROM K
LEFT JOIN D ON D.Site = K.Site AND D.MonthStart = K.MonthStart
LEFT JOIN P ON P.Site = K.Site AND P.MonthStart = K.MonthStart
LEFT JOIN L ON L.Site = K.Site AND L.MonthStart = K.MonthStart;');
GO

-- ---------------------------------------------------------------------------
-- Truck DEF: card file vs daily, and DEF as a % of diesel
-- ---------------------------------------------------------------------------
IF OBJECT_ID('dbo.vFuelReconTruckDEF', 'V') IS NOT NULL DROP VIEW dbo.vFuelReconTruckDEF;
GO
CREATE VIEW dbo.vFuelReconTruckDEF
AS
WITH X AS (
    SELECT VehicleNumber, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date) AS MonthStart,
           SUM(CASE WHEN ProductType = 'DEF' AND Tier = 'Monthly' THEN Litres END) AS CardFileLitres,
           SUM(CASE WHEN ProductType = 'DEF' AND Tier = 'Daily' THEN Litres END) AS DailyLitres,
           SUM(CASE WHEN ProductType = 'DEF' AND Source = 'YardPump' THEN Litres END) AS YardPumpLitres,
           SUM(CASE WHEN ProductType = 'DEF' AND Source IN ('PetroPass', 'Stinson', 'Esso') THEN Litres END) AS CardlockDailyLitres,
           SUM(CASE WHEN ProductType = 'DEF' AND Counted = 1 THEN Litres END) AS CountedLitres,
           SUM(CASE WHEN ProductType = 'DEF' AND Counted = 1 THEN Amount END) AS CountedAmount,
           SUM(CASE WHEN ProductType = 'DEF' AND Counted = 1 THEN 1 ELSE 0 END) AS Fills,
           SUM(CASE WHEN ProductType = 'Diesel' AND Counted = 1 THEN Litres END) AS CountedDieselLitres
    FROM dbo.FuelTransaction
    WHERE Direction = 'Truck' AND ProductType IN ('DEF', 'Diesel') AND VehicleNumber IS NOT NULL AND IsFraud = 0     -- fraud left out (2026-12-10, script 17)
    GROUP BY VehicleNumber, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date)
)
SELECT VehicleNumber, MonthStart, CardFileLitres, DailyLitres, YardPumpLitres, CardlockDailyLitres,
       CountedLitres, CountedAmount, Fills, CountedDieselLitres,
       CAST(ISNULL(DailyLitres, 0) - ISNULL(CardFileLitres, 0) AS decimal(12, 2)) AS DailyMinusCardFile,
       CAST(CASE WHEN CountedDieselLitres > 0 THEN ISNULL(CountedLitres, 0) * 100.0 / CountedDieselLitres END AS decimal(7, 2)) AS DefPctOfDiesel
FROM X
WHERE CardFileLitres IS NOT NULL OR DailyLitres IS NOT NULL OR CountedLitres IS NOT NULL;
GO

-- ---------------------------------------------------------------------------
-- Grants (same roles as script 08)
-- ---------------------------------------------------------------------------
DECLARE @r sysname, @sql nvarchar(max);
DECLARE r CURSOR LOCAL FAST_FORWARD FOR
    SELECT name FROM sys.database_principals WHERE name IN (N'report_ro', N'reporting_svc', N'fuel_editor');
OPEN r; FETCH NEXT FROM r INTO @r;
WHILE @@FETCH_STATUS = 0
BEGIN
    SET @sql = N'GRANT SELECT ON dbo.vFuelReconTankDEF TO ' + QUOTENAME(@r) + N';
                 GRANT SELECT ON dbo.vFuelReconTruckDEF TO ' + QUOTENAME(@r) + N';';
    EXEC (@sql);
    FETCH NEXT FROM r INTO @r;
END
CLOSE r; DEALLOCATE r;
GO

-- a look
SELECT * FROM dbo.vFuelReconTankDEF ORDER BY MonthStart DESC, Site;
SELECT TOP 50 * FROM dbo.vFuelReconTruckDEF ORDER BY MonthStart DESC, VehicleNumber;
GO
