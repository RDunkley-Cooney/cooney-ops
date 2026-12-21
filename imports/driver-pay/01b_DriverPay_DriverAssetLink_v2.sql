/*
    01b_DriverPay_DriverAssetLink_v2.sql   (2026-11-08)   Run on CnySQL1 in DBA after 01a. Safe to re-run.

    Some Paymate codes are not the DriverAssetInfo [Emp #]: GOODFELLOW is GOO001 in Paymate but
    Emp # 1437 / ID GOOTER in DriverAssetInfo; DUNKLEY is DUNROD in Paymate. usp_LinkPayrollDriverAssets
    now tries, in order, and keeps the first that finds exactly one driver:
      1. Emp #   DriverAssetInfo.[Emp #] = Paymate code (leading zeros ignored: 01390 = 1390)
      2. TMW ID  DriverAssetInfo.ID      = Paymate code (DUNROD)
      3. Name    the driver's name in DriverAssetInfo = the Paymate name ("Goodfellow, Terry" =
                 "GOODFELLOW, TERRY"; case, spaces after the comma ignored). Only a name that is
                 unique in DriverAssetInfo is used.
    The name column is found automatically (first that exists of: Driver Name, DriverName, Name,
    Driver, Full Name, FullName, Employee Name, Employee), or pass @NameColumn.
    New column PayrollEmployeeXref.DriverAssetMatchBy = 'Emp #' / 'TMW ID' / 'Name'.
    The import calls the procedure after every run; it can also be run by hand.
*/
USE [DBA];
GO

IF COL_LENGTH('dbo.PayrollEmployeeXref', 'DriverAssetMatchBy') IS NULL
    ALTER TABLE dbo.PayrollEmployeeXref ADD DriverAssetMatchBy varchar(10) NULL;
GO

IF OBJECT_ID('dbo.usp_LinkPayrollDriverAssets', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_LinkPayrollDriverAssets;
GO
CREATE PROCEDURE dbo.usp_LinkPayrollDriverAssets
    @NameColumn sysname = NULL
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;

    IF @NameColumn IS NULL
        SELECT TOP 1 @NameColumn = c.name
        FROM sys.columns c
        JOIN (VALUES (1, 'Driver Name'), (2, 'DriverName'), (3, 'Name'), (4, 'Driver'), (5, 'Full Name'),
                     (6, 'FullName'), (7, 'Employee Name'), (8, 'Employee')) AS v (n, col) ON v.col = c.name
        WHERE c.object_id = OBJECT_ID('dbo.DriverAssetInfo')
        ORDER BY v.n;
    IF @NameColumn IS NOT NULL AND COL_LENGTH('dbo.DriverAssetInfo', @NameColumn) IS NULL SET @NameColumn = NULL;

    CREATE TABLE #D (EmpKey varchar(30) NULL, TmwKey varchar(30) NULL, NameKey varchar(120) NULL,
                     TMWDriverID varchar(20) NULL, PNetDriverID varchar(20) NULL);
    DECLARE @sql nvarchar(max) = N'
        INSERT INTO #D (EmpKey, TmwKey, NameKey, TMWDriverID, PNetDriverID)
        SELECT CASE WHEN K.Code NOT LIKE ''%[^0-9]%'' AND K.Code LIKE ''%[1-9]%''
                    THEN SUBSTRING(K.Code, PATINDEX(''%[1-9]%'', K.Code), 30) ELSE NULLIF(K.Code, '''') END,
               NULLIF(UPPER(LTRIM(RTRIM(CAST(A.ID AS varchar(30))))), ''''),
               ' + CASE WHEN @NameColumn IS NULL THEN N'NULL'
                        ELSE N'NULLIF(UPPER(REPLACE(REPLACE(REPLACE(LTRIM(RTRIM(CAST(A.' + QUOTENAME(@NameColumn) + N' AS varchar(120)))), ''  '', '' ''), '' ,'', '',''), '', '', '','')), '''')' END + N',
               CAST(NULLIF(LTRIM(RTRIM(CAST(A.ID AS varchar(30)))), '''') AS varchar(20)),
               CAST(NULLIF(LTRIM(RTRIM(CAST(A.PNetDriverID AS varchar(30)))), '''') AS varchar(20))
        FROM dbo.DriverAssetInfo A
        CROSS APPLY (SELECT UPPER(LTRIM(RTRIM(CAST(A.[Emp #] AS varchar(30))))) AS Code) K;';
    EXEC sp_executesql @sql;

    CREATE TABLE #X (EmpCode varchar(20) PRIMARY KEY, EmpKey varchar(30), CodeKey varchar(30), NameKey varchar(120));
    INSERT INTO #X
    SELECT X.EmpCode,
           CASE WHEN K.Code NOT LIKE '%[^0-9]%' AND K.Code LIKE '%[1-9]%' THEN SUBSTRING(K.Code, PATINDEX('%[1-9]%', K.Code), 30) ELSE K.Code END,
           K.Code,
           UPPER(REPLACE(REPLACE(REPLACE(LTRIM(RTRIM(X.EmployeeName)), '  ', ' '), ' ,', ','), ', ', ','))
    FROM dbo.PayrollEmployeeXref X
    CROSS APPLY (SELECT UPPER(LTRIM(RTRIM(X.EmpCode))) AS Code) K;

    CREATE TABLE #M (EmpCode varchar(20) PRIMARY KEY, TMWDriverID varchar(20), PNetDriverID varchar(20), MatchBy varchar(10));

    -- 1. Emp #
    INSERT INTO #M
    SELECT X.EmpCode, MAX(D.TMWDriverID), MAX(D.PNetDriverID), 'Emp #'
    FROM #X X JOIN #D D ON D.EmpKey = X.EmpKey
    GROUP BY X.EmpCode HAVING COUNT(DISTINCT ISNULL(D.TMWDriverID, '')) = 1;
    -- 2. TMW ID
    INSERT INTO #M
    SELECT X.EmpCode, MAX(D.TMWDriverID), MAX(D.PNetDriverID), 'TMW ID'
    FROM #X X JOIN #D D ON D.TmwKey = X.CodeKey
    WHERE NOT EXISTS (SELECT 1 FROM #M M WHERE M.EmpCode = X.EmpCode)
    GROUP BY X.EmpCode HAVING COUNT(*) = 1;
    -- 3. Name (unique in DriverAssetInfo)
    INSERT INTO #M
    SELECT X.EmpCode, D.TMWDriverID, D.PNetDriverID, 'Name'
    FROM #X X
    JOIN (SELECT NameKey, MAX(TMWDriverID) AS TMWDriverID, MAX(PNetDriverID) AS PNetDriverID
          FROM #D WHERE NameKey IS NOT NULL GROUP BY NameKey HAVING COUNT(*) = 1) D ON D.NameKey = X.NameKey
    WHERE NOT EXISTS (SELECT 1 FROM #M M WHERE M.EmpCode = X.EmpCode);

    UPDATE X
    SET TMWDriverID        = CASE WHEN M.EmpCode IS NULL THEN X.TMWDriverID  ELSE M.TMWDriverID END,
        PNetDriverID       = CASE WHEN M.EmpCode IS NULL THEN X.PNetDriverID ELSE M.PNetDriverID END,
        DriverAssetMatch   = CASE WHEN M.EmpCode IS NULL THEN 0 ELSE 1 END,
        DriverAssetMatchBy = M.MatchBy,
        UpdatedAt          = GETDATE()
    FROM dbo.PayrollEmployeeXref X
    LEFT JOIN #M M ON M.EmpCode = X.EmpCode
    WHERE ISNULL(CAST(X.DriverAssetMatch AS int), 2) <> CASE WHEN M.EmpCode IS NULL THEN 0 ELSE 1 END
       OR ISNULL(X.DriverAssetMatchBy, '') <> ISNULL(M.MatchBy, '')
       OR (M.EmpCode IS NOT NULL AND (ISNULL(X.TMWDriverID, '') <> ISNULL(M.TMWDriverID, '')
                                   OR ISNULL(X.PNetDriverID, '') <> ISNULL(M.PNetDriverID, '')));

    -- Tank drivers (and brokers) the journal pays who are still not linked
    SELECT EmpCode, EmployeeName, Dept FROM dbo.PayrollEmployeeXref
    WHERE ISNULL(DriverAssetMatch, 0) = 0 AND Active = 1 AND Dept IN ('TKEAST', 'TKWEST', 'BROKERS')
    ORDER BY Dept, EmployeeName;
END
GO

GRANT EXECUTE ON dbo.usp_LinkPayrollDriverAssets TO [import_svc];
GO

-- Which DriverAssetInfo column holds the name (the procedure picks the first of these that exists):
SELECT c.name AS DriverAssetInfoColumn
FROM sys.columns c WHERE c.object_id = OBJECT_ID('dbo.DriverAssetInfo')
  AND c.name IN ('Driver Name', 'DriverName', 'Name', 'Driver', 'Full Name', 'FullName', 'Employee Name', 'Employee');

-- Link now and see who is still missing, then how each was linked:
EXEC dbo.usp_LinkPayrollDriverAssets;
SELECT EmpCode, EmployeeName, Dept, TMWDriverID, PNetDriverID, DriverAssetMatchBy
FROM dbo.PayrollEmployeeXref WHERE Dept IN ('TKEAST', 'TKWEST') ORDER BY DriverAssetMatchBy, EmployeeName;
GO
