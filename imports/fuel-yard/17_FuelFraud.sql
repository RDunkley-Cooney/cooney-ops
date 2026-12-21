/*
    17_FuelFraud.sql   (2026-12-10)   Run on CnySQL1 in DBA as an admin, after 07 and after the Intranet has created
    dbo.FuelTransactionFraud. Then re-run 08, 10, 13, 14 and 15 (their views read what this script creates). Safe to re-run.
    SQL Server 2008 / 2012.

    Fuel charges marked as fraud on the Intranet's Fraud Charges page (dbo.FuelTransactionFraud) are left out of all
    fuel reporting.

    HOW
      dbo.FuelTransaction.IsFraud (script 07) = 1 for:
        - the charge marked, found by its FuelTransactionID, or, when that ID no longer exists (a full reload gives new
          IDs) or now points at another charge, by its Source + date + card + document + litres + amount;
        - its LinkedToID, when that row exists;
        - the same purchase in the other tier (MatchedToID), e.g. the card file row for a PetroPass charge, so the
          purchase doesn't come back through the monthly file.
      Set by dbo.usp_FuelFraudApply: every refresh (07) runs it, and the Intranet can run it right after marking or
      unmarking a charge so reports change straight away. Fraud rows are never Counted.

      dbo.vFuelTransactionFraudMatch  each marked charge and the row it resolves to now (MatchedBy: ID / Details / Not found)
      dbo.vFuelDetailNet              dbo.FuelDetail without the fraud purchases (card file lines are one per purchase)
      dbo.vFuelTaxFraud               fraud litres and amount per unit, month, fuel and province (one row per purchase
                                      counted once: the card file row when there is one, else the daily row)
      dbo.vFuelTaxDataNet             dbo.FuelTaxData with every column, TotalLitres (and gallons / economy) net of the fraud
                                      litres; GridLitres = the grid's own figure, plus FraudLitres, FraudAmount, NetLitres,
                                      MonthStart, FuelKind (the grid is one total per unit, fuel and month)

    The raw tables (FuelTransaction, FuelDetail, FuelTaxData) are never changed: a charge unmarked comes straight back.
*/
USE [DBA];
GO

IF COL_LENGTH('dbo.FuelTransaction', 'IsFraud') IS NULL
    ALTER TABLE dbo.FuelTransaction ADD IsFraud bit NOT NULL CONSTRAINT DF_FuelTransaction_IsFraud DEFAULT 0;   -- also in 07
GO

-- ---------------------------------------------------------------------------
-- each marked charge -> the FuelTransaction row it is now
-- ---------------------------------------------------------------------------
IF OBJECT_ID('dbo.vFuelTransactionFraudMatch', 'V') IS NOT NULL DROP VIEW dbo.vFuelTransactionFraudMatch;
GO
IF OBJECT_ID('dbo.FuelTransactionFraud', 'U') IS NOT NULL
EXEC (N'
CREATE VIEW dbo.vFuelTransactionFraudMatch
AS
SELECT X.FuelTransactionID, X.FuelTransactionID AS MarkedID, X.Source, X.TransDate, X.CardNumber, X.DocumentNo, X.Litres, X.Amount, X.LinkedToID,
       COALESCE(I.FuelTransactionID, D.FuelTransactionID) AS CurrentID,
       CAST(CASE WHEN I.FuelTransactionID IS NOT NULL THEN ''ID'' WHEN D.FuelTransactionID IS NOT NULL THEN ''Details'' ELSE ''Not found'' END AS varchar(10)) AS MatchedBy
FROM dbo.FuelTransactionFraud AS X
-- the stored ID, when it still points at the same charge
OUTER APPLY (SELECT F.FuelTransactionID FROM dbo.FuelTransaction AS F
             WHERE F.FuelTransactionID = X.FuelTransactionID
               AND (X.Source IS NULL OR F.Source = X.Source)
               AND (X.TransDate IS NULL OR F.TransDate = CAST(X.TransDate AS date))
               AND (X.Litres IS NULL OR ABS(ISNULL(F.Litres, 0) - X.Litres) < 0.01)) AS I
-- else the same charge by its details (after a full reload the IDs change)
OUTER APPLY (SELECT TOP (1) F.FuelTransactionID FROM dbo.FuelTransaction AS F
             WHERE I.FuelTransactionID IS NULL
               AND F.Source = X.Source AND F.TransDate = CAST(X.TransDate AS date)
               AND ISNULL(F.CardNumber, '''') = ISNULL(X.CardNumber, '''')
               AND ISNULL(F.DocumentNo, '''') = ISNULL(X.DocumentNo, '''')
               AND ABS(ISNULL(F.Litres, 0) - ISNULL(X.Litres, 0)) < 0.01
               AND (X.Amount IS NULL OR ABS(ISNULL(F.Amount, 0) - X.Amount) < 0.01)
             ORDER BY F.FuelTransactionID) AS D;');
GO

-- ---------------------------------------------------------------------------
-- set IsFraud (and Counted)
-- ---------------------------------------------------------------------------
IF OBJECT_ID('dbo.usp_FuelFraudApply', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_FuelFraudApply;
GO
CREATE PROCEDURE dbo.usp_FuelFraudApply
    @Recount bit = 1            -- 0 when called from usp_FuelTransactionRefresh, which recounts itself
AS
BEGIN
    SET NOCOUNT ON;
    CREATE TABLE #F (ID int NOT NULL PRIMARY KEY);
    IF OBJECT_ID('dbo.vFuelTransactionFraudMatch', 'V') IS NOT NULL
    BEGIN
        INSERT INTO #F (ID)
        SELECT DISTINCT ID FROM (
            SELECT M.CurrentID AS ID FROM dbo.vFuelTransactionFraudMatch AS M WHERE M.CurrentID IS NOT NULL
            UNION SELECT M.LinkedToID FROM dbo.vFuelTransactionFraudMatch AS M
                  WHERE M.LinkedToID IS NOT NULL AND EXISTS (SELECT 1 FROM dbo.FuelTransaction AS L WHERE L.FuelTransactionID = M.LinkedToID)
        ) AS X;
        -- the same purchase in the other tier
        INSERT INTO #F (ID)
        SELECT DISTINCT F.MatchedToID FROM dbo.FuelTransaction AS F JOIN #F ON #F.ID = F.FuelTransactionID
        WHERE F.MatchedToID IS NOT NULL AND F.Direction = 'Truck' AND NOT EXISTS (SELECT 1 FROM #F AS Y WHERE Y.ID = F.MatchedToID);
    END
    UPDATE F SET IsFraud = CASE WHEN #F.ID IS NULL THEN 0 ELSE 1 END
    FROM dbo.FuelTransaction AS F LEFT JOIN #F ON #F.ID = F.FuelTransactionID
    WHERE F.IsFraud <> CASE WHEN #F.ID IS NULL THEN 0 ELSE 1 END;
    IF @Recount = 1
    BEGIN
        EXEC dbo.usp_FuelTransactionCount;
        SELECT COUNT(*) AS FraudRows FROM #F;      -- only when run on its own: the refresh's caller reads the refresh's own result
    END
END
GO

-- ---------------------------------------------------------------------------
-- monthly fuel tax files
-- ---------------------------------------------------------------------------
IF OBJECT_ID('dbo.vFuelDetailNet', 'V') IS NOT NULL DROP VIEW dbo.vFuelDetailNet;
GO
CREATE VIEW dbo.vFuelDetailNet          -- card file lines without the fraud purchases (same columns as dbo.FuelDetail)
AS
SELECT D.*
FROM dbo.FuelDetail AS D
WHERE NOT EXISTS (SELECT 1 FROM dbo.FuelTransaction AS F WHERE F.Source = 'CardFile' AND F.SourceID = D.id AND F.IsFraud = 1);
GO

IF OBJECT_ID('dbo.vFuelTaxFraud', 'V') IS NOT NULL DROP VIEW dbo.vFuelTaxFraud;
GO
CREATE VIEW dbo.vFuelTaxFraud           -- each fraud purchase once: its card file row, else the daily row
AS
SELECT UPPER(LTRIM(RTRIM(F.VehicleNumber))) AS VehicleNumber,
       CAST(DATEADD(month, DATEDIFF(month, 0, F.TransDate), 0) AS date) AS MonthStart,
       CAST(CASE WHEN F.ProductType = 'DEF' THEN 'DEF' ELSE 'Diesel' END AS varchar(10)) AS FuelKind,
       F.Province, COUNT(*) AS Purchases,
       CAST(SUM(F.Litres) AS decimal(12, 2)) AS FraudLitres, CAST(SUM(F.Amount) AS decimal(12, 2)) AS FraudAmount
FROM dbo.FuelTransaction AS F
WHERE F.IsFraud = 1 AND F.Direction = 'Truck'
  AND (F.Tier = 'Monthly'
       OR NOT EXISTS (SELECT 1 FROM dbo.FuelTransaction AS C WHERE C.FuelTransactionID = F.MatchedToID AND C.Tier = 'Monthly' AND C.IsFraud = 1))
GROUP BY UPPER(LTRIM(RTRIM(F.VehicleNumber))), CAST(DATEADD(month, DATEDIFF(month, 0, F.TransDate), 0) AS date),
         CASE WHEN F.ProductType = 'DEF' THEN 'DEF' ELSE 'Diesel' END, F.Province;
GO

IF OBJECT_ID('dbo.vFuelTaxDataNet', 'V') IS NOT NULL DROP VIEW dbo.vFuelTaxDataNet;
GO
-- the tax grid less the fraud litres: EVERY column of dbo.FuelTaxData, one row per FuelTaxData row (unit x fuel x month),
-- so a page can read it in place of the table. TotalLitres / TotalGallons and the economy columns are recalculated from
-- the net litres; the grid's own figure stays in GridLitres. (A unit with two grid rows for one fuel and month gets the
-- fraud taken off its latest row only.) The grid has no $ columns: FraudAmount is the fraud purchases' cost.
CREATE VIEW dbo.vFuelTaxDataNet
AS
WITH T AS (
    SELECT G.*, UPPER(LTRIM(RTRIM(G.VehicleNumber))) AS UnitKey,
           CAST(DATEADD(month, DATEDIFF(month, 0, G.PeriodStartDate), 0) AS date) AS MonthStart,
           CAST(CASE WHEN G.FuelType LIKE '%DEF%' THEN 'DEF' ELSE 'Diesel' END AS varchar(10)) AS FuelKind,
           ROW_NUMBER() OVER (PARTITION BY UPPER(LTRIM(RTRIM(G.VehicleNumber))), DATEADD(month, DATEDIFF(month, 0, G.PeriodStartDate), 0),
                                           CASE WHEN G.FuelType LIKE '%DEF%' THEN 'DEF' ELSE 'Diesel' END ORDER BY G.id DESC) AS rn
    FROM dbo.FuelTaxData AS G
    WHERE G.PeriodStartDate IS NOT NULL AND NULLIF(LTRIM(RTRIM(G.VehicleNumber)), '') IS NOT NULL
), X AS (
    SELECT VehicleNumber, MonthStart, FuelKind, SUM(FraudLitres) AS FraudLitres, SUM(FraudAmount) AS FraudAmount, SUM(Purchases) AS FraudPurchases
    FROM dbo.vFuelTaxFraud GROUP BY VehicleNumber, MonthStart, FuelKind
), N AS (
    SELECT T.*, CASE WHEN T.rn = 1 THEN ISNULL(X.FraudLitres, 0) ELSE 0 END AS FraudLitres,
           CASE WHEN T.rn = 1 THEN ISNULL(X.FraudAmount, 0) ELSE 0 END AS FraudAmount,
           CASE WHEN T.rn = 1 THEN ISNULL(X.FraudPurchases, 0) ELSE 0 END AS FraudPurchases
    FROM T LEFT JOIN X ON X.VehicleNumber = T.UnitKey AND X.MonthStart = T.MonthStart AND X.FuelKind = T.FuelKind
)
SELECT N.id, N.UnitKey AS VehicleNumber, N.VehicleCompany, N.FuelType, N.PeriodStartDate, N.PeriodEndDate,
       N.TotalKm, N.TotalMiles,
       CAST(N.TotalLitres - N.FraudLitres AS decimal(10, 1)) AS TotalLitres,
       CAST(CASE WHEN N.FraudLitres = 0 THEN N.TotalGallons ELSE (N.TotalLitres - N.FraudLitres) / 3.785411784 END AS decimal(10, 1)) AS TotalGallons,
       CAST(CASE WHEN N.FraudLitres = 0 THEN N.KmPerLitre WHEN N.TotalLitres - N.FraudLitres > 0 THEN N.TotalKm / (N.TotalLitres - N.FraudLitres) ELSE 0 END AS decimal(8, 2)) AS KmPerLitre,
       CAST(CASE WHEN N.FraudLitres = 0 THEN N.FuelEconomyMPG WHEN N.TotalLitres - N.FraudLitres > 0 THEN N.TotalMiles / ((N.TotalLitres - N.FraudLitres) / 3.785411784) ELSE 0 END AS decimal(8, 2)) AS FuelEconomyMPG,
       CAST(CASE WHEN N.FraudLitres = 0 THEN N.FuelEconomyImpMPG WHEN N.TotalLitres - N.FraudLitres > 0 THEN N.TotalMiles / ((N.TotalLitres - N.FraudLitres) / 4.54609) ELSE 0 END AS decimal(8, 2)) AS FuelEconomyImpMPG,
       CAST(CASE WHEN N.FraudLitres = 0 THEN N.FuelEconomyL100km WHEN N.TotalKm > 0 THEN (N.TotalLitres - N.FraudLitres) * 100.0 / N.TotalKm ELSE 0 END AS decimal(8, 2)) AS FuelEconomyL100km,
       N.SourceFileName, N.ImportDateTime,
       -- extras
       N.MonthStart, N.FuelKind, N.TotalLitres AS GridLitres, N.TotalKm AS GridKm,
       N.FraudPurchases, CAST(N.FraudLitres AS decimal(12, 2)) AS FraudLitres, CAST(N.FraudAmount AS decimal(12, 2)) AS FraudAmount,
       CAST(N.TotalLitres - N.FraudLitres AS decimal(12, 2)) AS NetLitres
FROM N;
GO

-- ---------------------------------------------------------------------------
-- grants
-- ---------------------------------------------------------------------------
DECLARE @r sysname, @sql nvarchar(max);
DECLARE r CURSOR LOCAL FAST_FORWARD FOR SELECT name FROM sys.database_principals WHERE name IN (N'report_ro', N'reporting_svc', N'fuel_editor');
OPEN r; FETCH NEXT FROM r INTO @r;
WHILE @@FETCH_STATUS = 0
BEGIN
    SET @sql = N'GRANT SELECT ON dbo.vFuelDetailNet TO ' + QUOTENAME(@r) + N'; GRANT SELECT ON dbo.vFuelTaxFraud TO ' + QUOTENAME(@r) + N';
                 GRANT SELECT ON dbo.vFuelTaxDataNet TO ' + QUOTENAME(@r) + N';'
             + CASE WHEN OBJECT_ID('dbo.vFuelTransactionFraudMatch', 'V') IS NOT NULL THEN N' GRANT SELECT ON dbo.vFuelTransactionFraudMatch TO ' + QUOTENAME(@r) + N';' ELSE N'' END;
    EXEC (@sql);
    FETCH NEXT FROM r INTO @r;
END
CLOSE r; DEALLOCATE r;
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'fuel_editor')
    EXEC (N'GRANT EXECUTE ON dbo.usp_FuelFraudApply TO [fuel_editor];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
    EXEC (N'GRANT EXECUTE ON dbo.usp_FuelFraudApply TO [reporting_svc];');
GO

IF OBJECT_ID('dbo.FuelTransactionFraud', 'U') IS NULL
    PRINT 'dbo.FuelTransactionFraud does not exist yet: vFuelTransactionFraudMatch not created. Re-run this script after the Intranet creates it.';
GO
EXEC dbo.usp_FuelFraudApply;
GO
IF OBJECT_ID('dbo.vFuelTransactionFraudMatch', 'V') IS NOT NULL
    SELECT MatchedBy, COUNT(*) AS Marked FROM dbo.vFuelTransactionFraudMatch GROUP BY MatchedBy;
GO
