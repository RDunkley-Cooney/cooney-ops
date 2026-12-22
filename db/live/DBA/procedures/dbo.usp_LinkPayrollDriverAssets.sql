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

    -- 2026-11-27: DriverAssetInfo.ID holds "Yes" (a flag) for most drivers, not the TMW driver ID; the real
    -- ID is then in the PeopleNet column (PeopleNet / Platform Science log in with the TMW ID: ALLRAN, BOUCRA).
    -- Pick the TMW ID: ID if TMW knows it, else PNetDriverID if TMW knows it, else whichever looks like an ID.
    CREATE TABLE #T (DriverID varchar(30) COLLATE DATABASE_DEFAULT NOT NULL PRIMARY KEY);
    IF OBJECT_ID('dbo.OrderLegs', 'U') IS NOT NULL
        INSERT INTO #T (DriverID)
        SELECT DISTINCT UPPER(LTRIM(RTRIM([Driver ID]))) FROM dbo.OrderLegs WHERE NULLIF(LTRIM(RTRIM([Driver ID])), '') IS NOT NULL;
    UPDATE #D SET TMWDriverID = NULL
    WHERE UPPER(TMWDriverID) IN ('YES', 'NO', 'Y', 'N', 'TRUE', 'FALSE', '0', '1', 'X', 'NULL', 'N/A', 'NA')
       OR TMWDriverID NOT LIKE '%[A-Za-z]%';
    UPDATE #D SET PNetDriverID = NULL
    WHERE UPPER(PNetDriverID) IN ('YES', 'NO', 'Y', 'N', 'TRUE', 'FALSE', '0', '1', 'X', 'NULL', 'N/A', 'NA');
    UPDATE D
    SET TMWDriverID = CAST(UPPER(CASE WHEN TI.DriverID IS NOT NULL THEN D.TMWDriverID
                                      WHEN TP.DriverID IS NOT NULL THEN D.PNetDriverID
                                      ELSE COALESCE(D.TMWDriverID, CASE WHEN D.PNetDriverID LIKE '%[A-Za-z]%' THEN D.PNetDriverID END) END) AS varchar(20))
    FROM #D D
    LEFT JOIN #T TI ON TI.DriverID = UPPER(D.TMWDriverID)
    LEFT JOIN #T TP ON TP.DriverID = UPPER(D.PNetDriverID);
    UPDATE #D SET TmwKey = UPPER(TMWDriverID);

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

    -- 2026-11-27 b: tank drivers whose DriverAssetInfo row has no usable ID: match the name to a TMW driver on a leg
    -- in the last 2 years ("BALDERSON, ERIC TODD" = TMW "TODD BALDERSON"; last name + either first name), unique
    -- matches only, and not an ID another employee already has.
    IF OBJECT_ID('dbo.OrderLegs', 'U') IS NOT NULL
    BEGIN
        CREATE TABLE #LN (DriverID varchar(30) COLLATE DATABASE_DEFAULT NOT NULL, N varchar(120) COLLATE DATABASE_DEFAULT NOT NULL);
        INSERT INTO #LN (DriverID, N)
        SELECT DISTINCT UPPER(LTRIM(RTRIM([Driver ID]))),
               UPPER(LTRIM(RTRIM(REPLACE(REPLACE([Driver Name], '  ', ' '), '  ', ' '))))
        FROM dbo.OrderLegs
        WHERE [Leg Start] >= DATEADD(year, -2, GETDATE())
          AND NULLIF(LTRIM(RTRIM([Driver ID])), '') IS NOT NULL AND [Driver Name] LIKE '% %';

        ;WITH P AS (
            SELECT X.EmpCode,
                   ISNULL(UPPER(LTRIM(RTRIM(LEFT(X.EmployeeName, CASE WHEN CHARINDEX(',', X.EmployeeName) > 1
                                                                   THEN CHARINDEX(',', X.EmployeeName) - 1 ELSE 0 END)))), '') AS L,
                   UPPER(LTRIM(RTRIM(SUBSTRING(X.EmployeeName, CHARINDEX(',', X.EmployeeName) + 1, 120)))) + ' ' AS F
            FROM dbo.PayrollEmployeeXref X
            WHERE (X.TMWDriverID IS NULL
                   OR UPPER(LTRIM(RTRIM(X.TMWDriverID))) IN ('YES', 'NO', 'Y', 'N', 'TRUE', 'FALSE', '0', '1', 'X', 'NULL', 'N/A', 'NA'))
              AND CHARINDEX(',', X.EmployeeName) > 1
        ), Q AS (
            SELECT P.EmpCode, P.L,
                   LEFT(P.F, CHARINDEX(' ', P.F) - 1) AS F1,
                   NULLIF(LTRIM(RTRIM(LEFT(LTRIM(SUBSTRING(P.F, CHARINDEX(' ', P.F) + 1, 120)) + ' ',
                          CHARINDEX(' ', LTRIM(SUBSTRING(P.F, CHARINDEX(' ', P.F) + 1, 120)) + ' ') - 1))), '') AS F2
            FROM P WHERE P.L <> '' AND LTRIM(P.F) <> ''
        ), H AS (
            SELECT Q.EmpCode, MAX(LN.DriverID) AS DriverID
            FROM Q
            JOIN #LN LN ON LN.N LIKE '% ' + Q.L
                       AND (LN.N LIKE Q.F1 + ' %' OR (Q.F2 IS NOT NULL AND LN.N LIKE Q.F2 + ' %'))
            GROUP BY Q.EmpCode
            HAVING COUNT(DISTINCT LN.DriverID) = 1
        )
        UPDATE X SET TMWDriverID = CAST(H.DriverID AS varchar(20)), UpdatedAt = GETDATE()
        FROM dbo.PayrollEmployeeXref X
        JOIN H ON H.EmpCode = X.EmpCode
        WHERE X.Dept IN ('TKEAST', 'TKWEST', 'BROKERS')
          AND NOT EXISTS (SELECT 1 FROM dbo.PayrollEmployeeXref O WHERE O.EmpCode <> X.EmpCode AND UPPER(O.TMWDriverID) = H.DriverID);
    END

    -- anything still holding a flag word instead of an ID (not matched above) is cleared
    UPDATE dbo.PayrollEmployeeXref
    SET TMWDriverID = NULL, UpdatedAt = GETDATE()
    WHERE UPPER(LTRIM(RTRIM(TMWDriverID))) IN ('YES', 'NO', 'Y', 'N', 'TRUE', 'FALSE', '0', '1', 'X', 'NULL', 'N/A', 'NA');

    -- Tank drivers (and brokers) the journal pays who are still not linked
    SELECT EmpCode, EmployeeName, Dept FROM dbo.PayrollEmployeeXref
    WHERE ISNULL(DriverAssetMatch, 0) = 0 AND Active = 1 AND Dept IN ('TKEAST', 'TKWEST', 'BROKERS')
    ORDER BY Dept, EmployeeName;
END
GO
