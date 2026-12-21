/*
    08_FuelReconciliation.sql   (2026-11-24)   Run on CnySQL1 in DBA as an admin, after 07 (and 17). Safe to re-run.

    Daily supplier data (PetroPass, yard pumps) shows fuel as it is bought; the fuel tax company's monthly files
    (Fuel Detail -> CardFile rows, Unit Tax Grid -> dbo.FuelTaxData) are the final record. These views reconcile
    the two each month, at three levels, and feed the Intranet's Fuel Reconciliation page.

      dbo.vFuelReconDetail   every truck transaction with its other-tier partner and a ReconStatus:
                               Matched            in both, litres within 1 L (and cost within $1 where both have a cost)
                               Qty differs        in both, litres more than 1 L apart
                               Cost differs       in both, cost more than $1 apart
                               Monthly only       on the fuel tax file, no daily record (supplier with no daily feed, or a missed file)
                               Daily only         daily record not on the fuel tax file although the month's file is in  <- check
                               Waiting for monthly  daily record, the month's fuel tax file isn't in yet
                             Channel: PetroPass / Yard pumps / the card file's supplier (Esso-..., ...)
      dbo.vFuelReconMonth    per month and channel: rows and litres each tier, the counts above, litres difference
      dbo.vFuelMonth         per month: status (FuelMonth), card file in?, exception counts, counted litres  <- page header
      dbo.vFuelReconTruck    per truck and month (diesel): tax grid litres vs card file vs daily vs counted vs litres
                             burned by the engine (PerformX, from 2026-11-11) and km driven
      dbo.vFuelReconTank     per yard and month (diesel): delivered in vs pumped out vs the tank monitor's level change
                             (book vs dip), where there is a tank monitor

    Month close: dbo.usp_FuelMonthSet @MonthStart, @Status ('Open' / 'Reconciled' / 'Closed'), @By, @Notes (script 07).

    SPEED (2026-12-06): vFuelMonth timed out after the Esso load. Two things made it grow with rows x rows:
      - vFuelReconDetail looked up "is this month's card file in?" once PER ROW (TOP 1 ... WHERE Tier = 'Monthly'), with
        no index on Tier: a scan of FuelTransaction for every row. Now the months with a card file are worked out once.
      - vFuelMonth ran vFuelReconMonth (all of vFuelReconDetail) once PER MONTH through OUTER APPLY, filtering on a
        computed MonthStart that can't use an index. Now it is aggregated once and joined.
    Plus two indexes on FuelTransaction below. Columns and values of every view are unchanged.

    FRAUD (2026-12-10): charges marked on the Intranet's Fraud Charges page (FuelTransaction.IsFraud, script 17) are left
    out of every view here; vFuelReconTruck's tax grid litres have the fraud litres taken off (vFuelTaxDataNet).
    Run 17 before this script.
*/
USE [DBA];
GO
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ARITHABORT ON;     -- needed to index the computed Tier column
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_FuelTransaction_Tier' AND object_id = OBJECT_ID('dbo.FuelTransaction'))
    CREATE INDEX IX_FuelTransaction_Tier ON dbo.FuelTransaction (Tier, TransDate);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_FuelTransaction_Truck' AND object_id = OBJECT_ID('dbo.FuelTransaction'))
    CREATE INDEX IX_FuelTransaction_Truck ON dbo.FuelTransaction (Direction, TransDate)
        INCLUDE (Source, Tier, Counted, MatchedToID, Litres, Amount, Supplier, Site, VehicleNumber, ProductType);
GO

-- ---------------------------------------------------------------------------
-- Transaction level
-- ---------------------------------------------------------------------------
IF OBJECT_ID('dbo.vFuelReconDetail', 'V') IS NOT NULL DROP VIEW dbo.vFuelReconDetail;
GO
CREATE VIEW dbo.vFuelReconDetail
AS
SELECT CAST(DATEADD(month, DATEDIFF(month, 0, F.TransDate), 0) AS date) AS MonthStart,
       CAST(CASE WHEN F.Source = 'YardPump' OR O.Source = 'YardPump' OR (F.Tier = 'Monthly' AND F.Site IS NOT NULL) THEN 'Yard pumps'
                 WHEN F.Source = 'Stinson' OR O.Source = 'Stinson' THEN 'Stinson'
                 WHEN F.Source = 'Esso' OR O.Source = 'Esso'
                      OR (F.Tier = 'Monthly' AND F.Supplier LIKE 'ESSO%') THEN 'Esso'              -- 2026-12-06: Esso daily file
                 WHEN F.Source = 'PetroPass' OR O.Source = 'PetroPass'
                      OR (F.Tier = 'Monthly' AND (F.Supplier LIKE '%PETRO%PASS%' OR F.Supplier LIKE '%PETROPASS%')) THEN 'PetroPass'
                 ELSE ISNULL(NULLIF(F.Supplier, ''), '(no supplier)') END AS varchar(60)) AS Channel,
       CAST(CASE
            WHEN O.FuelTransactionID IS NOT NULL AND ABS(ISNULL(F.Litres, 0) - ISNULL(O.Litres, 0)) > 1 THEN 'Qty differs'
            WHEN O.FuelTransactionID IS NOT NULL AND F.Amount > 0 AND O.Amount > 0 AND ABS(F.Amount - O.Amount) > 1 THEN 'Cost differs'
            WHEN O.FuelTransactionID IS NOT NULL THEN 'Matched'
            WHEN F.Tier = 'Monthly' THEN 'Monthly only'
            WHEN CF.MonthIn = 1 THEN 'Daily only'
            ELSE 'Waiting for monthly' END AS varchar(20)) AS ReconStatus,
       F.FuelTransactionID, F.Tier, F.Source, F.Counted, F.TransDate, F.TransDateTime, F.VehicleNumber, F.DriverName, F.CardNumber,
       F.ProductType, F.Litres, F.Amount, F.Supplier, F.Location, F.City, F.Site, F.Odometer, F.InvoiceNo, F.DocumentNo,
       O.FuelTransactionID AS OtherID, O.Source AS OtherSource, O.TransDate AS OtherDate, O.Litres AS OtherLitres, O.Amount AS OtherAmount,
       CAST(CASE WHEN O.FuelTransactionID IS NOT NULL THEN F.Litres - O.Litres END AS decimal(12, 2)) AS LitresDiff,
       CAST(CASE WHEN O.FuelTransactionID IS NOT NULL AND F.Amount > 0 AND O.Amount > 0 THEN F.Amount - O.Amount END AS decimal(12, 2)) AS AmountDiff,
       F.MatchStatus
FROM dbo.FuelTransaction AS F
LEFT JOIN dbo.FuelTransaction AS O ON O.FuelTransactionID = F.MatchedToID AND O.Tier <> F.Tier AND O.Direction = 'Truck' AND O.IsFraud = 0
LEFT JOIN (SELECT DATEDIFF(month, 0, C.TransDate) AS MonthNo, 1 AS MonthIn      -- months with a card file, worked out once (2026-12-06)
           FROM dbo.FuelTransaction AS C WHERE C.Tier = 'Monthly'
           GROUP BY DATEDIFF(month, 0, C.TransDate)) AS CF ON CF.MonthNo = DATEDIFF(month, 0, F.TransDate)
WHERE F.Direction = 'Truck' AND F.IsFraud = 0;
GO

-- ---------------------------------------------------------------------------
-- Month x channel (a matched pair is counted once, on its monthly row)
-- ---------------------------------------------------------------------------
IF OBJECT_ID('dbo.vFuelReconMonth', 'V') IS NOT NULL DROP VIEW dbo.vFuelReconMonth;
GO
CREATE VIEW dbo.vFuelReconMonth
AS
SELECT D.MonthStart, D.Channel,
       CAST(MAX(CASE WHEN D.Tier = 'Daily' THEN 1 ELSE 0 END) AS bit) AS HasDailyFeed,
       SUM(CASE WHEN D.Tier = 'Daily' THEN 1 ELSE 0 END) AS DailyRows,
       SUM(CASE WHEN D.Tier = 'Daily' THEN D.Litres END) AS DailyLitres,
       SUM(CASE WHEN D.Tier = 'Monthly' THEN 1 ELSE 0 END) AS MonthlyRows,
       SUM(CASE WHEN D.Tier = 'Monthly' THEN D.Litres END) AS MonthlyLitres,
       SUM(CASE WHEN D.Tier = 'Monthly' THEN D.Amount END) AS MonthlyAmount,
       SUM(CASE WHEN D.Tier = 'Monthly' AND D.ReconStatus = 'Matched' THEN 1 ELSE 0 END) AS Matched,
       SUM(CASE WHEN D.Tier = 'Monthly' AND D.ReconStatus = 'Qty differs' THEN 1 ELSE 0 END) AS QtyDiffers,
       SUM(CASE WHEN D.Tier = 'Monthly' AND D.ReconStatus = 'Cost differs' THEN 1 ELSE 0 END) AS CostDiffers,
       SUM(CASE WHEN D.ReconStatus = 'Monthly only' THEN 1 ELSE 0 END) AS MonthlyOnly,
       SUM(CASE WHEN D.ReconStatus = 'Monthly only' THEN D.Litres END) AS MonthlyOnlyLitres,
       SUM(CASE WHEN D.ReconStatus = 'Daily only' THEN 1 ELSE 0 END) AS DailyOnly,
       SUM(CASE WHEN D.ReconStatus = 'Daily only' THEN D.Litres END) AS DailyOnlyLitres,
       SUM(CASE WHEN D.ReconStatus = 'Waiting for monthly' THEN 1 ELSE 0 END) AS WaitingForMonthly,
       CAST(SUM(CASE WHEN D.Tier = 'Monthly' THEN D.Litres ELSE 0 END) - SUM(CASE WHEN D.Tier = 'Daily' THEN D.Litres ELSE 0 END) AS decimal(12, 2)) AS LitresDiff
FROM dbo.vFuelReconDetail AS D
GROUP BY D.MonthStart, D.Channel;
GO

-- ---------------------------------------------------------------------------
-- Month header
-- ---------------------------------------------------------------------------
IF OBJECT_ID('dbo.vFuelMonth', 'V') IS NOT NULL DROP VIEW dbo.vFuelMonth;
GO
CREATE VIEW dbo.vFuelMonth
AS
SELECT M.MonthStart,
       ISNULL(FM.Status, 'Open') AS Status,
       CAST(CASE WHEN M.MonthlyRows > 0 THEN 1 ELSE 0 END AS bit) AS CardFileIn,
       CAST(CASE WHEN TG.Units > 0 THEN 1 ELSE 0 END AS bit) AS TaxGridIn,
       R.Matched, R.QtyDiffers, R.CostDiffers, R.MonthlyOnly, R.DailyOnly, R.WaitingForMonthly,
       ISNULL(R.QtyDiffers, 0) + ISNULL(R.CostDiffers, 0) + ISNULL(R.DailyOnly, 0) AS ToReview,          -- Monthly only is expected for suppliers with no daily feed
       M.TruckLitresCounted, M.TruckAmountCounted, M.TankLitresCounted, M.TankAmountCounted,
       FM.ReconciledBy, FM.ReconciledAt, FM.ClosedBy, FM.ClosedAt, FM.Notes
FROM (
    SELECT CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date) AS MonthStart,
           SUM(CASE WHEN Tier = 'Monthly' THEN 1 ELSE 0 END) AS MonthlyRows,
           SUM(CASE WHEN Direction = 'Truck' AND Counted = 1 THEN Litres END) AS TruckLitresCounted,
           SUM(CASE WHEN Direction = 'Truck' AND Counted = 1 THEN Amount END) AS TruckAmountCounted,
           SUM(CASE WHEN Direction = 'Tank' AND Counted = 1 THEN Litres END) AS TankLitresCounted,
           SUM(CASE WHEN Direction = 'Tank' AND Counted = 1 THEN Amount END) AS TankAmountCounted
    FROM dbo.FuelTransaction
    WHERE IsFraud = 0
    GROUP BY CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date)
) AS M
LEFT JOIN dbo.FuelMonth AS FM ON FM.MonthStart = M.MonthStart
LEFT JOIN (SELECT X.MonthStart, SUM(X.Matched) AS Matched, SUM(X.QtyDiffers) AS QtyDiffers, SUM(X.CostDiffers) AS CostDiffers,       -- once, not per month (2026-12-06)
                  SUM(X.MonthlyOnly) AS MonthlyOnly, SUM(X.DailyOnly) AS DailyOnly, SUM(X.WaitingForMonthly) AS WaitingForMonthly
           FROM dbo.vFuelReconMonth AS X GROUP BY X.MonthStart) AS R ON R.MonthStart = M.MonthStart
LEFT JOIN (SELECT T.PeriodStartDate, COUNT(*) AS Units FROM dbo.FuelTaxData AS T GROUP BY T.PeriodStartDate) AS TG ON TG.PeriodStartDate = M.MonthStart;
GO

-- ---------------------------------------------------------------------------
-- Truck level (diesel)
-- ---------------------------------------------------------------------------
IF OBJECT_ID('dbo.vFuelReconTruck', 'V') IS NOT NULL DROP VIEW dbo.vFuelReconTruck;
GO
DECLARE @burn nvarchar(max);
SET @burn = CASE WHEN OBJECT_ID('dbo.vPNetPerformXTruckDay', 'V') IS NOT NULL
    THEN N'SELECT LTRIM(RTRIM(VehicleNumber)) AS VehicleNumber, CAST(DATEADD(month, DATEDIFF(month, 0, StartDate), 0) AS date) AS MonthStart,
                  SUM(FuelL) AS BurnedLitres, SUM(KilometersCalculated) AS Km, COUNT(*) AS DaysReported
           FROM dbo.vPNetPerformXTruckDay
           GROUP BY LTRIM(RTRIM(VehicleNumber)), CAST(DATEADD(month, DATEDIFF(month, 0, StartDate), 0) AS date)'
    ELSE N'SELECT CAST(NULL AS varchar(20)) AS VehicleNumber, CAST(NULL AS date) AS MonthStart, CAST(NULL AS decimal(12, 2)) AS BurnedLitres,
                  CAST(NULL AS decimal(12, 1)) AS Km, 0 AS DaysReported WHERE 1 = 0' END;
EXEC (N'
CREATE VIEW dbo.vFuelReconTruck
AS
WITH T AS (                                         -- fuel tax grid: litres per unit per month, less the fraud litres (2026-12-10)
    SELECT VehicleNumber, MonthStart, SUM(NetLitres) AS TaxGridLitres, SUM(GridKm) AS TaxGridKm
    FROM dbo.vFuelTaxDataNet
    WHERE FuelKind = ''Diesel''
    GROUP BY VehicleNumber, MonthStart
), X AS (                                           -- transactions (fraud charges left out)
    SELECT VehicleNumber, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date) AS MonthStart,
           SUM(CASE WHEN Tier = ''Monthly'' THEN Litres END) AS CardFileLitres,
           SUM(CASE WHEN Tier = ''Daily'' THEN Litres END) AS DailyLitres,
           SUM(CASE WHEN Counted = 1 THEN Litres END) AS CountedLitres,
           SUM(CASE WHEN Counted = 1 THEN Amount END) AS CountedAmount,
           COUNT(DISTINCT CASE WHEN Counted = 1 THEN FuelTransactionID END) AS Fills
    FROM dbo.FuelTransaction
    WHERE Direction = ''Truck'' AND ProductType = ''Diesel'' AND VehicleNumber IS NOT NULL AND IsFraud = 0
    GROUP BY VehicleNumber, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date)
), B AS (' + @burn + N'
), K AS (
    SELECT VehicleNumber, MonthStart FROM T UNION SELECT VehicleNumber, MonthStart FROM X UNION SELECT VehicleNumber, MonthStart FROM B
)
SELECT K.VehicleNumber, K.MonthStart,
       T.TaxGridLitres, X.CardFileLitres, X.DailyLitres, X.CountedLitres, X.CountedAmount, X.Fills,
       B.BurnedLitres, B.Km, B.DaysReported, T.TaxGridKm,
       CAST(T.TaxGridLitres - X.CardFileLitres AS decimal(12, 2)) AS TaxGridVsCardFile,
       CAST(X.CountedLitres - B.BurnedLitres AS decimal(12, 2)) AS BoughtMinusBurned,
       CAST(CASE WHEN B.BurnedLitres > 0 THEN (X.CountedLitres - B.BurnedLitres) * 100.0 / B.BurnedLitres END AS decimal(7, 1)) AS BoughtVsBurnedPct,
       CAST(CASE WHEN B.Km > 0 AND B.BurnedLitres > 0 THEN B.BurnedLitres * 100.0 / B.Km END AS decimal(7, 1)) AS BurnedL100km
FROM K
LEFT JOIN T ON T.VehicleNumber = K.VehicleNumber AND T.MonthStart = K.MonthStart
LEFT JOIN X ON X.VehicleNumber = K.VehicleNumber AND X.MonthStart = K.MonthStart
LEFT JOIN B ON B.VehicleNumber = K.VehicleNumber AND B.MonthStart = K.MonthStart;');
GO

-- ---------------------------------------------------------------------------
-- Yard tank level (diesel): delivered in, pumped out, measured change
-- ---------------------------------------------------------------------------
IF OBJECT_ID('dbo.vFuelReconTank', 'V') IS NOT NULL DROP VIEW dbo.vFuelReconTank;
GO
DECLARE @lvl nvarchar(max);
SET @lvl = CASE WHEN OBJECT_ID('dbo.FuelTankInventory', 'U') IS NOT NULL
    THEN N'SELECT Site, MonthStart, SUM(CASE WHEN rf = 1 THEN NetL END) AS StartNetL, SUM(CASE WHEN rl = 1 THEN NetL END) AS EndNetL,
                  MIN(ReadingTime) AS FirstReading, MAX(ReadingTime) AS LastReading
           FROM (SELECT Site, TankName, NetL, ReadingTime, CAST(DATEADD(month, DATEDIFF(month, 0, ReadingTime), 0) AS date) AS MonthStart,
                        ROW_NUMBER() OVER (PARTITION BY Site, TankName, DATEADD(month, DATEDIFF(month, 0, ReadingTime), 0) ORDER BY ReadingTime) AS rf,
                        ROW_NUMBER() OVER (PARTITION BY Site, TankName, DATEADD(month, DATEDIFF(month, 0, ReadingTime), 0) ORDER BY ReadingTime DESC) AS rl
                 FROM dbo.FuelTankInventory WHERE Product NOT LIKE ''%DEF%'') AS R
           GROUP BY Site, MonthStart'
    ELSE N'SELECT CAST(NULL AS varchar(30)) AS Site, CAST(NULL AS date) AS MonthStart, CAST(NULL AS decimal(12, 2)) AS StartNetL,
                  CAST(NULL AS decimal(12, 2)) AS EndNetL, CAST(NULL AS datetime) AS FirstReading, CAST(NULL AS datetime) AS LastReading WHERE 1 = 0' END;
EXEC (N'
CREATE VIEW dbo.vFuelReconTank
AS
WITH D AS (                                         -- bulk delivered in (counted: invoice, else sheet)
    SELECT Site, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date) AS MonthStart,
           SUM(Litres) AS DeliveredLitres, SUM(Amount) AS DeliveredAmount, COUNT(*) AS Deliveries
    FROM dbo.FuelTransaction
    WHERE Direction = ''Tank'' AND Counted = 1 AND ProductType = ''Diesel'' AND Site IS NOT NULL AND IsFraud = 0
    GROUP BY Site, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date)
), P AS (                                           -- pumped out to trucks (every pump transaction: it left the tank)
    SELECT Site, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date) AS MonthStart,
           SUM(Litres) AS PumpedLitres, COUNT(*) AS PumpFills
    FROM dbo.FuelTransaction
    WHERE Source = ''YardPump'' AND ProductType = ''Diesel'' AND Site IS NOT NULL AND IsFraud = 0
    GROUP BY Site, CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date)
), L AS (' + @lvl + N'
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
LEFT JOIN L ON L.Site = K.Site AND L.MonthStart = K.MonthStart;');
GO

-- ---------------------------------------------------------------------------
-- Grants
-- ---------------------------------------------------------------------------
DECLARE @r sysname, @sql nvarchar(max);
DECLARE r CURSOR LOCAL FAST_FORWARD FOR
    SELECT name FROM sys.database_principals WHERE name IN (N'report_ro', N'reporting_svc', N'fuel_editor');
OPEN r; FETCH NEXT FROM r INTO @r;
WHILE @@FETCH_STATUS = 0
BEGIN
    SET @sql = N'GRANT SELECT ON dbo.vFuelReconDetail TO ' + QUOTENAME(@r) + N';
                 GRANT SELECT ON dbo.vFuelReconMonth TO ' + QUOTENAME(@r) + N';
                 GRANT SELECT ON dbo.vFuelMonth TO ' + QUOTENAME(@r) + N';
                 GRANT SELECT ON dbo.vFuelReconTruck TO ' + QUOTENAME(@r) + N';
                 GRANT SELECT ON dbo.vFuelReconTank TO ' + QUOTENAME(@r) + N';';
    EXEC (@sql);
    FETCH NEXT FROM r INTO @r;
END
CLOSE r; DEALLOCATE r;
GO

-- a look
SELECT * FROM dbo.vFuelMonth ORDER BY MonthStart DESC;
SELECT * FROM dbo.vFuelReconMonth WHERE MonthStart >= '20261001' ORDER BY MonthStart DESC, Channel;
GO
