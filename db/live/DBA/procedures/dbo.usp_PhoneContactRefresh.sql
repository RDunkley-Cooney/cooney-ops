CREATE PROCEDURE dbo.usp_PhoneContactRefresh
WITH EXECUTE AS OWNER          -- reads DriverAssetInfo through dynamic SQL; the caller needs only EXECUTE
AS
BEGIN
    SET NOCOUNT ON;
    IF OBJECT_ID('dbo.DriverAssetInfo', 'U') IS NULL
    BEGIN
        SELECT CAST('No dbo.DriverAssetInfo: nothing to do' AS varchar(100)) AS Result, 0 AS Numbers;
        RETURN;
    END

    -- the name column (as in the data coverage scripts), else First + Last name columns
    DECLARE @nmExpr nvarchar(max), @nm sysname, @fn sysname, @ln sysname;
    SELECT TOP 1 @nm = c.name FROM sys.columns c
    JOIN (SELECT 1 AS n, 'Driver Name' AS col UNION ALL SELECT 2, 'DriverName' UNION ALL SELECT 3, 'Name'
          UNION ALL SELECT 4, 'Driver' UNION ALL SELECT 5, 'Full Name' UNION ALL SELECT 6, 'FullName'
          UNION ALL SELECT 7, 'Employee Name' UNION ALL SELECT 8, 'Employee') v ON v.col = c.name
    WHERE c.object_id = OBJECT_ID('dbo.DriverAssetInfo') ORDER BY v.n;
    SELECT TOP 1 @fn = c.name FROM sys.columns c
    WHERE c.object_id = OBJECT_ID('dbo.DriverAssetInfo') AND c.name IN ('First Name', 'FirstName', 'First') ORDER BY c.column_id;
    SELECT TOP 1 @ln = c.name FROM sys.columns c
    WHERE c.object_id = OBJECT_ID('dbo.DriverAssetInfo') AND c.name IN ('Last Name', 'LastName', 'Last', 'Surname') ORDER BY c.column_id;
    SET @nmExpr = CASE WHEN @nm IS NOT NULL THEN N'CAST(A.' + QUOTENAME(@nm) + N' AS nvarchar(120))'
                       WHEN @fn IS NOT NULL AND @ln IS NOT NULL
                       THEN N'CAST(LTRIM(RTRIM(CAST(A.' + QUOTENAME(@fn) + N' AS nvarchar(60)))) + N'' '' + LTRIM(RTRIM(CAST(A.' + QUOTENAME(@ln) + N' AS nvarchar(60)))) AS nvarchar(120))'
                  END;
    IF @nmExpr IS NULL
    BEGIN
        SELECT CAST('DriverAssetInfo has no name column this procedure knows (Driver Name / Name / First + Last Name)' AS varchar(120)) AS Result, 0 AS Numbers;
        RETURN;
    END

    -- key for the note: TMW ID if there is one, else Emp #
    DECLARE @keyExpr nvarchar(max);
    SET @keyExpr = CASE WHEN COL_LENGTH('dbo.DriverAssetInfo', 'PNetDriverID') IS NOT NULL AND COL_LENGTH('dbo.DriverAssetInfo', 'Emp #') IS NOT NULL
                        THEN N'COALESCE(NULLIF(LTRIM(RTRIM(CAST(A.PNetDriverID AS nvarchar(30)))), N''''), N''Emp '' + LTRIM(RTRIM(CAST(A.[Emp #] AS nvarchar(30)))))'
                        WHEN COL_LENGTH('dbo.DriverAssetInfo', 'Emp #') IS NOT NULL
                        THEN N'N''Emp '' + LTRIM(RTRIM(CAST(A.[Emp #] AS nvarchar(30))))'
                        ELSE N'CAST(NULL AS nvarchar(60))' END;

    CREATE TABLE #N (Raw nvarchar(100) COLLATE DATABASE_DEFAULT NULL, Name nvarchar(120) COLLATE DATABASE_DEFAULT NULL,
                     SourceKey nvarchar(60) COLLATE DATABASE_DEFAULT NULL, SourceColumn nvarchar(128) COLLATE DATABASE_DEFAULT NULL);

    -- every phone-looking column (phone / cell / mobile), text or number
    DECLARE @col sysname, @sql nvarchar(max), @cols nvarchar(max);
    SET @cols = N'';
    DECLARE c CURSOR LOCAL FAST_FORWARD FOR
        SELECT c.name FROM sys.columns c JOIN sys.types t ON t.user_type_id = c.user_type_id
        WHERE c.object_id = OBJECT_ID('dbo.DriverAssetInfo')
          AND (c.name LIKE '%phone%' OR c.name LIKE '%cell%' OR c.name LIKE '%mobile%')
          AND t.name IN ('varchar', 'nvarchar', 'char', 'nchar', 'bigint', 'int', 'numeric', 'decimal', 'float', 'sql_variant')
        ORDER BY c.column_id;
    OPEN c; FETCH NEXT FROM c INTO @col;
    WHILE @@FETCH_STATUS = 0
    BEGIN
        SET @sql = N'INSERT INTO #N (Raw, Name, SourceKey, SourceColumn)
                     SELECT CAST(CASE WHEN SQL_VARIANT_PROPERTY(CAST(A.' + QUOTENAME(@col) + N' AS sql_variant), ''BaseType'') IN (''float'', ''real'', ''numeric'', ''decimal'')
                                      THEN STR(CAST(A.' + QUOTENAME(@col) + N' AS float), 20, 0) ELSE CAST(A.' + QUOTENAME(@col) + N' AS nvarchar(100)) END AS nvarchar(100)),
                            ' + @nmExpr + N', ' + @keyExpr + N', @c
                     FROM dbo.DriverAssetInfo A WHERE A.' + QUOTENAME(@col) + N' IS NOT NULL;';
        EXEC sp_executesql @sql, N'@c sysname', @c = @col;
        SET @cols = @cols + CASE WHEN @cols = N'' THEN N'' ELSE N', ' END + @col;
        FETCH NEXT FROM c INTO @col;
    END
    CLOSE c; DEALLOCATE c;

    -- digits only (no regex in SQL 2008: strip the usual separators, then keep what is all digits)
    UPDATE #N SET Raw = REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(LTRIM(RTRIM(Raw)),
                        ' ', ''), '-', ''), '(', ''), ')', ''), '.', ''), '/', ''), '+', ''), CHAR(9), '');
    -- "613-555-1234 ext 12", "6135551234 cell": keep the leading digits
    UPDATE #N SET Raw = LEFT(Raw, PATINDEX('%[^0-9]%', Raw) - 1) WHERE Raw LIKE '%[^0-9]%' AND PATINDEX('%[^0-9]%', Raw) > 1;
    UPDATE #N SET Raw = SUBSTRING(Raw, 2, 10) WHERE LEN(Raw) = 11 AND Raw LIKE '1%';
    DELETE FROM #N WHERE Raw IS NULL OR LEN(Raw) <> 10 OR Raw LIKE '%[^0-9]%' OR Raw LIKE '0%'
                      OR NULLIF(LTRIM(RTRIM(Name)), N'') IS NULL;

    -- "Walia, Munish" -> "Munish Walia"
    UPDATE #N SET Name = LTRIM(RTRIM(SUBSTRING(Name, CHARINDEX(',', Name) + 1, 120))) + N' ' + LTRIM(RTRIM(LEFT(Name, CHARINDEX(',', Name) - 1)))
    WHERE CHARINDEX(',', Name) > 1;
    UPDATE #N SET Name = LTRIM(RTRIM(REPLACE(Name, N'  ', N' ')));

    -- one row per number; a number on two drivers' rows gets both names
    CREATE TABLE #P (PhoneNumber varchar(10) COLLATE DATABASE_DEFAULT NOT NULL PRIMARY KEY, Name nvarchar(120) NOT NULL,
                     SourceKey nvarchar(60) NULL, SourceColumn nvarchar(128) NULL);
    INSERT INTO #P (PhoneNumber, Name, SourceKey, SourceColumn)
    SELECT G.Raw,
           LEFT(STUFF((SELECT DISTINCT N' / ' + N2.Name FROM #N N2 WHERE N2.Raw = G.Raw FOR XML PATH(''), TYPE).value('.', 'nvarchar(max)'), 1, 3, N''), 120),
           MIN(G.SourceKey), MIN(G.SourceColumn)
    FROM #N G GROUP BY G.Raw;

    -- names learned from caller ID: the latest real name seen on an inbound call from each number
    CREATE TABLE #L (PhoneNumber varchar(10) COLLATE DATABASE_DEFAULT NOT NULL PRIMARY KEY, Name nvarchar(120) NOT NULL, Seen datetime NOT NULL);
    IF OBJECT_ID('dbo.PhoneCall', 'U') IS NOT NULL
        INSERT INTO #L (PhoneNumber, Name, Seen)
        SELECT X.ExternalNumber, X.CallingName, X.CallTime
        FROM (SELECT P.ExternalNumber, LTRIM(RTRIM(P.CallingName)) AS CallingName, P.CallTime,
                     ROW_NUMBER() OVER (PARTITION BY P.ExternalNumber ORDER BY P.CallTime DESC) AS rn
              FROM dbo.PhoneCall P
              WHERE P.Direction = 'Inbound' AND LEN(P.ExternalNumber) = 10
                AND NULLIF(LTRIM(RTRIM(P.CallingName)), N'') IS NOT NULL
                AND P.CallingName NOT LIKE N'%anonymous%' AND P.CallingName NOT LIKE N'%unknown%' AND P.CallingName NOT LIKE N'%private%'
                AND REPLACE(REPLACE(REPLACE(REPLACE(P.CallingName, N'+', N''), N' ', N''), N'-', N''), N'.', N'') LIKE N'%[^0-9]%') X
        WHERE X.rn = 1;

    BEGIN TRANSACTION;
    DELETE FROM dbo.PhoneContact WHERE Source IN ('Driver list', 'Caller ID');
    INSERT INTO dbo.PhoneContact (PhoneNumber, Source, Name, Kind, SourceKey, SourceColumn, UpdatedBy)
    SELECT L.PhoneNumber, 'Caller ID', LEFT(L.Name, 120), NULL, CONVERT(varchar(10), L.Seen, 120), NULL, 'usp_PhoneContactRefresh'
    FROM #L L;
    INSERT INTO dbo.PhoneContact (PhoneNumber, Source, Name, Kind, SourceKey, SourceColumn, UpdatedBy)
    SELECT P.PhoneNumber, 'Driver list', P.Name, 'Driver', P.SourceKey, P.SourceColumn, 'usp_PhoneContactRefresh'
    FROM #P P;
    COMMIT TRANSACTION;

    SELECT CAST(CASE WHEN @cols = N'' THEN 'No phone / cell / mobile column on DriverAssetInfo'
                     ELSE 'Driver list rebuilt from: ' + CAST(@cols AS varchar(300)) END AS varchar(400)) AS Result,
           (SELECT COUNT(*) FROM #P) AS Numbers, (SELECT COUNT(*) FROM #L) AS CallerIdNames;
END
GO
