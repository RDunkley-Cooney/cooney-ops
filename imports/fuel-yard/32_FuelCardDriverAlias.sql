/*
    32_FuelCardDriverAlias.sql   (2026-12-23)   Run on CnySQL1 / DBA, after 31.  Safe to re-run.

    Declined fuel cards: names the suppliers write another way than our driver list ("Don Young" is Donald Young), confirmed with Rob 2026-12-23.
      1. dbo.FuelCardDriverAlias    the name as a supplier writes it (letters only, first name first) -> the driver's Emp #.
                                    EmpNo NULL: whoever is on that truck now, for a card named after someone else ("AMRIT SINGH #844").
      2. dbo.fnDriverListNames      (script 31's) also gives these names. A name that is on the list itself always goes first.
    To add one later: INSERT INTO dbo.FuelCardDriverAlias (NameKey, Unit, EmpNo) VALUES ('DONYOUNG', '', '1451');
*/
USE [DBA];
GO
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

/* ===== 1. Table ============================================================= */
IF OBJECT_ID('dbo.FuelCardDriverAlias', 'U') IS NULL
    CREATE TABLE dbo.FuelCardDriverAlias (
        NameKey     nvarchar(100)  NOT NULL,        -- fnDriverNameParts.NameKey
        Unit        nvarchar(10)   NOT NULL CONSTRAINT DF_FuelCardDriverAlias_Unit DEFAULT (''),       -- the truck number written with the name, or ''
        EmpNo       varchar(10)    NULL,            -- DriverAssetInfo.[Emp #]; NULL = the driver on truck Unit
        AddedAt     datetime       NOT NULL CONSTRAINT DF_FuelCardDriverAlias_Added DEFAULT (GETDATE()),
        CONSTRAINT PK_FuelCardDriverAlias PRIMARY KEY (NameKey, Unit),
        CONSTRAINT CK_FuelCardDriverAlias CHECK (EmpNo IS NOT NULL OR Unit <> '')
    );
GO
INSERT INTO dbo.FuelCardDriverAlias (NameKey, Unit, EmpNo)
SELECT V.NameKey, V.Unit, V.EmpNo
FROM (          SELECT 'DONYOUNG' AS NameKey, '' AS Unit, '1451' AS EmpNo      -- Donald Young
      UNION ALL SELECT 'DAVIDGOULAH',     '',    '1416'                        -- Dave Goulah
      UNION ALL SELECT 'FERNANDOVALENTE', '',    '1459'                        -- Frank Valente
      UNION ALL SELECT 'JORGEVALENTE',    '',    '1507'                        -- George Valente
      UNION ALL SELECT 'EDBROWN',         '',    '1503'                        -- Edward Brown
      UNION ALL SELECT 'GAGANATWAL',      '',    '1327'                        -- Gagandeep Atwal
      UNION ALL SELECT 'ERICBALDERSON',   '',    '1440'                        -- Todd Balderson
      UNION ALL SELECT 'AMRITSINGH',      '835', NULL
      UNION ALL SELECT 'AMRITSINGH',      '844', NULL) V
WHERE NOT EXISTS (SELECT 1 FROM dbo.FuelCardDriverAlias A WHERE A.NameKey = V.NameKey AND A.Unit = V.Unit);
GO

/* ===== 2. The driver list by name =========================================== */
IF OBJECT_ID('dbo.fnDriverListNames', 'TF') IS NOT NULL DROP FUNCTION dbo.fnDriverListNames;
GO
CREATE FUNCTION dbo.fnDriverListNames ()        -- a table with a key, so the list is read once
RETURNS @T TABLE (NameKey nvarchar(100) NOT NULL, Unit nvarchar(10) NOT NULL, Clean nvarchar(100) NOT NULL, PRIMARY KEY (NameKey, Unit))
AS
BEGIN
    DECLARE @D TABLE (NameKey nvarchar(100), Unit nvarchar(10), Clean nvarchar(100), Gone int, Emp varchar(10));
    INSERT INTO @D
    SELECT N.NameKey, LTRIM(RTRIM(ISNULL(I.[Truck], ''))), dbo.fnDriverNameCase(N.Clean), CASE WHEN I.[Last Day] IS NULL THEN 0 ELSE 1 END, LTRIM(RTRIM(I.[Emp #]))
    FROM dbo.DriverAssetInfo I CROSS APPLY dbo.fnDriverNameParts(I.[Driver]) N
    WHERE N.NameKey IS NOT NULL;
    -- Unit '': whoever has the name, someone still here first. Then one row per truck they are on
    INSERT INTO @T SELECT NameKey, '', Clean FROM (SELECT NameKey, Clean, ROW_NUMBER() OVER (PARTITION BY NameKey ORDER BY Gone, Emp) AS rn FROM @D) X WHERE rn = 1;
    INSERT INTO @T SELECT NameKey, Unit, Clean FROM (SELECT NameKey, Unit, Clean, ROW_NUMBER() OVER (PARTITION BY NameKey, Unit ORDER BY Gone, Emp) AS rn FROM @D WHERE Unit <> '') X WHERE rn = 1;
    -- the other spellings: by Emp #, or the one driver who is on that truck now (none or two: not used)
    INSERT INTO @T
    SELECT A.NameKey, A.Unit, X.Clean
    FROM dbo.FuelCardDriverAlias A
    CROSS APPLY (SELECT MIN(D.Clean) AS Clean, COUNT(*) AS N FROM @D D WHERE D.Emp = A.EmpNo OR (A.EmpNo IS NULL AND D.Unit = A.Unit AND D.Gone = 0)) X
    WHERE X.N = 1 AND NOT EXISTS (SELECT 1 FROM @T T WHERE T.NameKey = A.NameKey AND T.Unit = A.Unit);
    RETURN;
END
GO

/* ===== A look: what is still not on the driver list ========================== */
SELECT Supplier, CardLast4, ReportName, HolderName AS ShownAs, NameFrom, COUNT(*) AS Refused
FROM dbo.vFuelCardAuthorization WHERE Status = 'Denied'
  AND (ISNULL(NameFrom, '') <> 'Driver list' OR EXISTS (SELECT 1 FROM dbo.FuelCardDriverAlias A CROSS APPLY dbo.fnDriverNameParts(ReportName) N WHERE A.NameKey = N.NameKey AND A.Unit = ISNULL(N.Unit, '')))
GROUP BY Supplier, CardLast4, ReportName, HolderName, NameFrom
ORDER BY CASE WHEN HolderName IS NULL THEN 1 ELSE 0 END, Supplier, CardLast4;
GO
