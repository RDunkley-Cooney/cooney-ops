/*
    15_FuelCardUsage.sql   (2026-12-10)   Run on CnySQL1 in DBA as an admin, after 07 and 14.
    PetroPass drivers: the report's driver, else the driver named on the same card's nearest purchase (07, CardDriverName). SQL Server 2008 / 2012. Safe to re-run.

    Which fuel cards each truck / driver uses, from the purchases themselves (dbo.FuelTransaction), for a "Fuel cards"
    report. No separate file to keep up: every import that loads purchases feeds it.

      Card            Supplier    Kind        From
      PetroPass card  PetroPass   Driver      FuelTransaction.CardNumber (PetroPass cards follow the driver)
      Esso card       Esso        Truck       FuelTransaction.CardNumber
      Stinson card    Stinson     Truck       FuelTransaction.CardNumber (full number from the statement / card file;
                                              "...0185" from an invoice PDF until the full one is known)
      Ultramar card   Ultramar    Truck       FuelTransaction.CardNumber (Ultramar invoice PDFs, 2026-12-12)
      Yard pump       Yard        Truck /     FuelTransaction.VehicleCard / DriverCard (the yard pump fobs;
                                  Driver      CardKind Truck = the vehicle fob, 2026-12-10: was Vehicle)

    dbo.vFuelCardUnit   one row per card + truck + driver: purchases, litres, first / last use (all time and 90 days)
    dbo.vFuelCardUsage  one row per card: last truck / driver, trucks in the last 90 days, purchases, and what the
                        card lists say (dbo.FuelCard: status, listed truck; dbo.FuelCardVehicle: learned / manual truck;
                        dbo.FuelCardRegister, our own register: holder, driver type, truck, status; needs script 20 first)
*/
USE [DBA];
GO

IF OBJECT_ID('dbo.vFuelCardUnit', 'V') IS NOT NULL DROP VIEW dbo.vFuelCardUnit;
GO
CREATE VIEW dbo.vFuelCardUnit
AS
WITH U AS (
    SELECT F.Source AS Supplier, CAST(CASE WHEN F.Source = 'PetroPass' THEN 'Driver' ELSE 'Truck' END AS varchar(10)) AS CardKind,
           LTRIM(RTRIM(F.CardNumber)) AS CardNumber, UPPER(LTRIM(RTRIM(F.VehicleNumber))) AS VehicleNumber, COALESCE(F.DriverName, F.CardDriverName) AS DriverName,
           F.TransDate, F.Litres, F.Amount
    FROM dbo.FuelTransaction F
    WHERE F.Source IN ('PetroPass', 'Esso', 'Stinson', 'Ultramar') AND F.Direction = 'Truck' AND ISNULL(F.CardNumber, '') <> '' AND F.IsFraud = 0
    UNION ALL
    SELECT 'Yard', 'Truck', LTRIM(RTRIM(F.VehicleCard)), UPPER(LTRIM(RTRIM(F.VehicleNumber))), F.DriverName, F.TransDate, F.Litres, F.Amount
    FROM dbo.FuelTransaction F
    WHERE F.Source = 'YardPump' AND ISNULL(F.VehicleCard, '') NOT IN ('', '0') AND F.IsFraud = 0
    UNION ALL
    SELECT 'Yard', 'Driver', LTRIM(RTRIM(F.DriverCard)), UPPER(LTRIM(RTRIM(F.VehicleNumber))), F.DriverName, F.TransDate, F.Litres, F.Amount
    FROM dbo.FuelTransaction F
    WHERE F.Source = 'YardPump' AND ISNULL(F.DriverCard, '') NOT IN ('', '0') AND F.IsFraud = 0
)
SELECT Supplier, CardKind, CardNumber, VehicleNumber, DriverName,
       COUNT(*) AS Purchases, CAST(SUM(Litres) AS decimal(12, 2)) AS Litres,
       MIN(TransDate) AS FirstUsed, MAX(TransDate) AS LastUsed,
       SUM(CASE WHEN TransDate >= DATEADD(day, -90, CAST(GETDATE() AS date)) THEN 1 ELSE 0 END) AS Purchases90d,
       CAST(SUM(CASE WHEN TransDate >= DATEADD(day, -90, CAST(GETDATE() AS date)) THEN Litres ELSE 0 END) AS decimal(12, 2)) AS Litres90d
FROM U
GROUP BY Supplier, CardKind, CardNumber, VehicleNumber, DriverName;
GO

IF OBJECT_ID('dbo.vFuelCardUsage', 'V') IS NOT NULL DROP VIEW dbo.vFuelCardUsage;
GO
CREATE VIEW dbo.vFuelCardUsage
AS
SELECT C.Supplier, C.CardKind, C.CardNumber,
       C.Purchases, C.Litres, C.FirstUsed, C.LastUsed, C.Purchases90d, C.Litres90d,
       L.VehicleNumber AS LastTruck, L.DriverName AS LastDriver,
       STUFF((SELECT ', ' + ISNULL(X.VehicleNumber, '?') FROM dbo.vFuelCardUnit X
              WHERE X.Supplier = C.Supplier AND X.CardKind = C.CardKind AND X.CardNumber = C.CardNumber AND X.Purchases90d > 0
              GROUP BY X.VehicleNumber ORDER BY SUM(X.Purchases90d) DESC
              FOR XML PATH('')), 1, 2, '') AS Trucks90d,
       STUFF((SELECT ', ' + X.DriverName FROM dbo.vFuelCardUnit X
              WHERE X.Supplier = C.Supplier AND X.CardKind = C.CardKind AND X.CardNumber = C.CardNumber AND X.Purchases90d > 0 AND X.DriverName IS NOT NULL
              GROUP BY X.DriverName ORDER BY SUM(X.Purchases90d) DESC
              FOR XML PATH('')), 1, 2, '') AS Drivers90d,
       FC.Status AS CardListStatus, FC.VehicleNumber AS CardListTruck, COALESCE(FC.DriverID, FC.HolderName) AS CardListDriver,   -- Ultramar's list: the holder (2026-12-23)
       CV.VehicleNumber AS AssignedTruck, CV.Method AS AssignedHow,
       RG.HolderName AS RegisterHolder, RG.DriverType AS RegisterDriverType, RG.VehicleNumber AS RegisterTruck, RG.Status AS RegisterStatus   -- our card register (script 20, 2026-12-12)
FROM (SELECT Supplier, CardKind, CardNumber, SUM(Purchases) AS Purchases, SUM(Litres) AS Litres, MIN(FirstUsed) AS FirstUsed,
             MAX(LastUsed) AS LastUsed, SUM(Purchases90d) AS Purchases90d, SUM(Litres90d) AS Litres90d
      FROM dbo.vFuelCardUnit GROUP BY Supplier, CardKind, CardNumber) C
OUTER APPLY (SELECT TOP 1 F.VehicleNumber, COALESCE(F.DriverName, F.CardDriverName) AS DriverName FROM dbo.FuelTransaction F
             WHERE F.IsFraud = 0 AND F.Source = CASE WHEN C.Supplier = 'Yard' THEN 'YardPump' ELSE C.Supplier END
               AND C.CardNumber = CASE WHEN C.Supplier <> 'Yard' THEN LTRIM(RTRIM(F.CardNumber))
                                       WHEN C.CardKind = 'Truck' THEN LTRIM(RTRIM(F.VehicleCard)) ELSE LTRIM(RTRIM(F.DriverCard)) END
             ORDER BY F.TransDate DESC, F.TransDateTime DESC) L
LEFT JOIN dbo.FuelCard FC ON FC.Supplier = C.Supplier AND FC.CardNumber = C.CardNumber
LEFT JOIN dbo.FuelCardVehicle CV ON CV.Supplier = C.Supplier AND CV.CardNumber = C.CardNumber
OUTER APPLY (SELECT TOP (1) R.HolderName, R.DriverType, R.VehicleNumber, R.Status FROM dbo.FuelCardRegister R
             WHERE C.Supplier <> 'Yard' AND R.Supplier = C.Supplier
               AND (R.CardNumber = C.CardNumber
                    OR (LEN(REPLACE(C.CardNumber, '.', '')) BETWEEN 4 AND 10 AND RIGHT(R.CardNumber, LEN(REPLACE(C.CardNumber, '.', ''))) = REPLACE(C.CardNumber, '.', '')))
             ORDER BY CASE WHEN R.CardNumber = C.CardNumber THEN 0 ELSE 1 END) RG;
GO

DECLARE @r sysname, @sql nvarchar(max);
DECLARE r CURSOR LOCAL FAST_FORWARD FOR SELECT name FROM sys.database_principals WHERE name IN (N'report_ro', N'reporting_svc', N'fuel_editor');
OPEN r; FETCH NEXT FROM r INTO @r;
WHILE @@FETCH_STATUS = 0
BEGIN
    SET @sql = N'GRANT SELECT ON dbo.vFuelCardUnit TO ' + QUOTENAME(@r) + N'; GRANT SELECT ON dbo.vFuelCardUsage TO ' + QUOTENAME(@r) + N';';
    EXEC (@sql);
    FETCH NEXT FROM r INTO @r;
END
CLOSE r; DEALLOCATE r;
GO

SELECT Supplier, CardKind, COUNT(*) AS Cards, SUM(Purchases90d) AS Purchases90d FROM dbo.vFuelCardUsage GROUP BY Supplier, CardKind ORDER BY Supplier, CardKind;
GO
