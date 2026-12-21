/*
    20_FuelCardRegister.sql   (2026-12-12)   Run on CnySQL1 in DBA as an admin, after 07 and 14; then re-run 15. SQL Server 2008-compatible.
    Safe to re-run.

    Our own register of fuel cards: who has each card, for every supplier. For now it is loaded from the office's
    workbook ("2025 CTL Credit Cards.xlsx": tabs PETRO, PIPELINE, SHELL, STINSON, ESSO) by Import-FuelYard.ps1
    (Task 31; drop it in C:\Imports\FuelYard\Inbox). Later the Intranet keeps the list instead.

      dbo.FuelCardRegister         one row per card: supplier, full card number, holder, driver type (Comp / OO / DS),
                                   truck (Esso only, on the workbook), issued, Active / Inactive, notes.
                                   Source 'Workbook' rows are updated by each workbook load (same row and ID; cards no
                                   longer on the workbook are removed); Source 'Intranet' rows are never touched by the
                                   load, so once the Intranet edits a card, its row is the Intranet's. PINs are not in
                                   this table: they are stored encrypted in dbo.FuelCardPin (script 21).
      dbo.vFuelCardRegister        the register with the last 6 digits and the holder as "First Last"
      dbo.vFuelCardRegisterCheck   the register against the purchases (FuelTransaction, last 12 months):
                                     'Used, not in register'   purchases on a card the register doesn't have
                                     'Inactive card used'      purchases in the last 90 days on a card marked Inactive
                                     'Esso truck differs'      the register's truck <> the truck the card file put its
                                                               last 90 days' fills in (most fills)
                                     'Active, not used'        Active in the register, no purchase in 12 months
    A purchase's card is matched on the full number, or on its last digits when the supplier gives only those
    (PetroPass "0123", a Stinson invoice "...0185").
*/
USE [DBA];
GO

IF OBJECT_ID('dbo.FuelCardRegister', 'U') IS NULL
CREATE TABLE dbo.FuelCardRegister (
    FuelCardRegisterID int IDENTITY(1,1) NOT NULL CONSTRAINT PK_FuelCardRegister PRIMARY KEY,
    Supplier        varchar(20)    NOT NULL,       -- PetroPass / Ultramar / Shell / Stinson / Esso (= FuelTransaction.Source)
    CardNumber      varchar(30)    NOT NULL,       -- digits only, prefix + last digits as on the workbook
    CardLast        varchar(10)    NULL,           -- the last digits as written (PetroPass cards are known by these)
    HolderName      nvarchar(100)  NULL,           -- as written: "Langevin, Hubert", "Grewal, Ravinder (O/O)"; NULL = unassigned
    DriverType      varchar(10)    NULL,           -- Comp / OO / DS
    VehicleNumber   varchar(20)    NULL,           -- the card's truck (Esso tab)
    Issued          date           NULL,
    Status          varchar(20)    NULL,           -- Active / Inactive
    Notes           nvarchar(300)  NULL,
    Source          varchar(10)    NOT NULL CONSTRAINT CK_FuelCardRegister_Source CHECK (Source IN ('Workbook', 'Intranet')),
    SheetName       nvarchar(31)   NULL,
    SheetRow        int            NULL,
    SourceFile      nvarchar(260)  NULL,
    UpdatedBy       varchar(50)    NULL,
    UpdatedAt       datetime       NOT NULL CONSTRAINT DF_FuelCardRegister_Upd DEFAULT GETDATE(),
    CONSTRAINT UX_FuelCardRegister UNIQUE (Supplier, CardNumber)
);
GO

IF OBJECT_ID('dbo.vFuelCardRegister', 'V') IS NOT NULL DROP VIEW dbo.vFuelCardRegister;
GO
CREATE VIEW dbo.vFuelCardRegister
AS
SELECT R.FuelCardRegisterID, R.Supplier, R.CardNumber, RIGHT(R.CardNumber, 6) AS CardLast6, R.CardLast,
       R.HolderName,
       -- "Langevin, Hubert (O/O)" -> "Hubert Langevin"
       CAST(CASE WHEN R.HolderName IS NULL THEN NULL
                 WHEN CHARINDEX(',', N.Clean) > 0 THEN LTRIM(RTRIM(SUBSTRING(N.Clean, CHARINDEX(',', N.Clean) + 1, 100))) + N' ' + LTRIM(RTRIM(LEFT(N.Clean, CHARINDEX(',', N.Clean) - 1)))
                 ELSE N.Clean END AS nvarchar(100)) AS DriverName,
       R.DriverType, R.VehicleNumber, R.Issued, R.Status, R.Notes, R.Source, R.SheetName, R.SheetRow, R.SourceFile, R.UpdatedBy, R.UpdatedAt
FROM dbo.FuelCardRegister R
CROSS APPLY (SELECT LTRIM(RTRIM(CASE WHEN CHARINDEX('(', R.HolderName) > 0 THEN LEFT(R.HolderName, CHARINDEX('(', R.HolderName) - 1) ELSE R.HolderName END)) AS Clean) N;
GO

IF OBJECT_ID('dbo.vFuelCardRegisterCheck', 'V') IS NOT NULL DROP VIEW dbo.vFuelCardRegisterCheck;
GO
CREATE VIEW dbo.vFuelCardRegisterCheck
AS
WITH P AS (         -- purchases by card, last 12 months
    SELECT F.Source AS Supplier, LTRIM(RTRIM(F.CardNumber)) AS Card,
           COUNT(*) AS Purchases, MAX(F.TransDate) AS LastUsed,
           SUM(CASE WHEN F.TransDate >= DATEADD(day, -90, CAST(GETDATE() AS date)) THEN 1 ELSE 0 END) AS Purchases90d
    FROM dbo.FuelTransaction F
    WHERE F.Source IN ('PetroPass', 'Esso', 'Stinson', 'Ultramar') AND F.Direction = 'Truck' AND F.IsFraud = 0
      AND ISNULL(F.CardNumber, '') <> '' AND F.TransDate >= DATEADD(month, -12, CAST(GETDATE() AS date))
    GROUP BY F.Source, LTRIM(RTRIM(F.CardNumber))
), PM AS (          -- each purchase card -> its register row (full number, else the last digits)
    SELECT P.*, R.FuelCardRegisterID
    FROM P
    OUTER APPLY (SELECT TOP (1) R.FuelCardRegisterID FROM dbo.FuelCardRegister R
                 WHERE R.Supplier = P.Supplier
                   AND (R.CardNumber = P.Card
                        OR (LEN(REPLACE(P.Card, '.', '')) BETWEEN 4 AND 10 AND RIGHT(R.CardNumber, LEN(REPLACE(P.Card, '.', ''))) = REPLACE(P.Card, '.', '')))
                 ORDER BY CASE WHEN R.CardNumber = P.Card THEN 0 ELSE 1 END) R
), T AS (           -- Esso: the truck the card file put each card's last 90 days of fills in
    SELECT X.Card, X.VehicleNumber, X.N
    FROM (SELECT LTRIM(RTRIM(F.CardNumber)) AS Card, F.VehicleNumber, COUNT(*) AS N,
                 ROW_NUMBER() OVER (PARTITION BY LTRIM(RTRIM(F.CardNumber)) ORDER BY COUNT(*) DESC, MAX(F.TransDate) DESC) AS rn
          FROM dbo.FuelTransaction F
          WHERE F.Source = 'Esso' AND F.IsFraud = 0 AND F.VehicleNumber IS NOT NULL
            AND F.TransDate >= DATEADD(day, -90, CAST(GETDATE() AS date))
          GROUP BY LTRIM(RTRIM(F.CardNumber)), F.VehicleNumber) X
    WHERE X.rn = 1
)
SELECT CAST('Used, not in register' AS varchar(30)) AS Issue, PM.Supplier, RIGHT(PM.Card, 6) AS CardLast6,
       CAST(NULL AS nvarchar(100)) AS HolderName, CAST(NULL AS varchar(20)) AS Status, CAST(NULL AS varchar(20)) AS RegisterTruck,
       CAST(NULL AS varchar(20)) AS UsedInTruck, PM.Purchases, PM.Purchases90d, PM.LastUsed
FROM PM WHERE PM.FuelCardRegisterID IS NULL
UNION ALL
SELECT 'Inactive card used', R.Supplier, RIGHT(R.CardNumber, 6), R.HolderName, R.Status, R.VehicleNumber, NULL,
       PM.Purchases, PM.Purchases90d, PM.LastUsed
FROM PM JOIN dbo.FuelCardRegister R ON R.FuelCardRegisterID = PM.FuelCardRegisterID
WHERE R.Status = 'Inactive' AND PM.Purchases90d > 0
UNION ALL
SELECT 'Esso truck differs', R.Supplier, RIGHT(R.CardNumber, 6), R.HolderName, R.Status, R.VehicleNumber, T.VehicleNumber,
       NULL, T.N, NULL
FROM dbo.FuelCardRegister R JOIN T ON T.Card = R.CardNumber
WHERE R.Supplier = 'Esso' AND ISNULL(R.VehicleNumber, '') <> T.VehicleNumber
UNION ALL
SELECT 'Active, not used', R.Supplier, RIGHT(R.CardNumber, 6), R.HolderName, R.Status, R.VehicleNumber, NULL, 0, 0, NULL
FROM dbo.FuelCardRegister R
WHERE R.Status = 'Active' AND R.Supplier IN ('PetroPass', 'Esso', 'Stinson', 'Ultramar')
  AND NOT EXISTS (SELECT 1 FROM PM WHERE PM.FuelCardRegisterID = R.FuelCardRegisterID);
GO

/* ===== Permissions ================================================================================================= */
IF DATABASE_PRINCIPAL_ID('import_svc') IS NOT NULL
    GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.FuelCardRegister TO import_svc;
DECLARE @r sysname, @sql nvarchar(max);
DECLARE r CURSOR LOCAL FAST_FORWARD FOR SELECT name FROM sys.database_principals WHERE name IN (N'report_ro', N'reporting_svc', N'fuel_editor');
OPEN r; FETCH NEXT FROM r INTO @r;
WHILE @@FETCH_STATUS = 0
BEGIN
    SET @sql = N'GRANT SELECT ON dbo.FuelCardRegister TO ' + QUOTENAME(@r) + N'; GRANT SELECT ON dbo.vFuelCardRegister TO ' + QUOTENAME(@r)
             + N'; GRANT SELECT ON dbo.vFuelCardRegisterCheck TO ' + QUOTENAME(@r) + N';';
    -- the Intranet list (later): edits a card and sets Source = 'Intranet', so the workbook load leaves it alone
    IF @r IN (N'fuel_editor', N'reporting_svc') SET @sql = @sql + N' GRANT INSERT, UPDATE ON dbo.FuelCardRegister TO ' + QUOTENAME(@r) + N';';
    EXEC (@sql);
    FETCH NEXT FROM r INTO @r;
END
CLOSE r; DEALLOCATE r;
GO

/* ===== A look (after the first workbook load) ====================================================================== */
SELECT Supplier, Source, Status, COUNT(*) AS Cards FROM dbo.FuelCardRegister GROUP BY Supplier, Source, Status ORDER BY Supplier, Source, Status;
SELECT Issue, Supplier, COUNT(*) AS Cards FROM dbo.vFuelCardRegisterCheck GROUP BY Issue, Supplier ORDER BY Issue, Supplier;
GO
