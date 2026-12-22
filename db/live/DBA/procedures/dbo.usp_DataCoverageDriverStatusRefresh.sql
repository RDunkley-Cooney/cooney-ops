CREATE PROCEDURE dbo.usp_DataCoverageDriverStatusRefresh
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @sql nvarchar(max);
    CREATE TABLE #BU (UnitKey varchar(30) COLLATE DATABASE_DEFAULT NOT NULL PRIMARY KEY);
    IF OBJECT_ID('dbo.BrokerPaySettlement', 'U') IS NOT NULL
        INSERT INTO #BU (UnitKey)
        SELECT DISTINCT CASE WHEN U LIKE '%[0-9]T' THEN LEFT(U, LEN(U) - 1) ELSE U END
        FROM (SELECT CAST(UPPER(LTRIM(RTRIM(Unit))) AS varchar(30)) AS U FROM dbo.BrokerPaySettlement
              WHERE NULLIF(LTRIM(RTRIM(Unit)), '') IS NOT NULL) X;

    CREATE TABLE #DS (DriverID varchar(20) COLLATE DATABASE_DEFAULT NOT NULL PRIMARY KEY, DriverType varchar(40) NULL, BrokerUnit varchar(20) NULL,
                      EmpNo varchar(20) NULL, InAsset bit NOT NULL DEFAULT 0, LastDay date NULL, LeftBecause varchar(60) NULL);
    INSERT INTO #DS (DriverID) SELECT DISTINCT DriverID FROM dbo.DataCoverageDriverDay;

    -- TMW driver type (mpp_type1) from the latest leg
    UPDATE D SET DriverType = L.T
    FROM #DS D
    CROSS APPLY (SELECT TOP 1 CAST(L.[Driver Type] AS varchar(40)) AS T FROM dbo.OrderLegs L
                 WHERE L.[Driver ID] = D.DriverID AND NULLIF(LTRIM(RTRIM(L.[Driver Type])), '') IS NOT NULL ORDER BY L.[Leg Start] DESC) L;
    -- DriverAssetInfo row: by ID, by PeopleNet ID, or by [Emp #] = the payroll code of the employee with this TMW ID
    DECLARE @typ sysname, @ld sysname, @lb sysname;
    SELECT TOP 1 @ld = c.name FROM sys.columns c
    JOIN (VALUES (1, 'Last Day'), (2, 'LastDay'), (3, 'Termination Date'), (4, 'Term Date'), (5, 'Date Left'), (6, 'Left Date')) v (n, col)
      ON v.col = c.name WHERE c.object_id = OBJECT_ID('dbo.DriverAssetInfo') ORDER BY v.n;
    SELECT TOP 1 @lb = c.name FROM sys.columns c
    JOIN (VALUES (1, 'Left because'), (2, 'LeftBecause'), (3, 'Left Because'), (4, 'Reason Left'), (5, 'Term Reason')) v (n, col)
      ON v.col = c.name WHERE c.object_id = OBJECT_ID('dbo.DriverAssetInfo') ORDER BY v.n;
    IF COL_LENGTH('dbo.DriverAssetInfo', 'Type') IS NOT NULL SET @typ = N'Type';
    IF OBJECT_ID('dbo.DriverAssetInfo', 'U') IS NOT NULL
    BEGIN
        SET @sql = N'
        UPDATE D SET EmpNo = CAST(LTRIM(RTRIM(CAST(A.[Emp #] AS varchar(30)))) AS varchar(20)), InAsset = 1'
          + CASE WHEN @typ IS NOT NULL THEN N',
               DriverType = COALESCE(NULLIF(CAST(LTRIM(RTRIM(CAST(A.[Type] AS varchar(40)))) AS varchar(40)), ''''), D.DriverType)' ELSE N'' END
          + CASE WHEN @ld IS NOT NULL THEN N',
               LastDay = CASE WHEN ISDATE(CAST(A.' + QUOTENAME(@ld) + N' AS varchar(30))) = 1 THEN CAST(A.' + QUOTENAME(@ld) + N' AS date) END' ELSE N'' END
          + CASE WHEN @lb IS NOT NULL THEN N',
               LeftBecause = CAST(NULLIF(LTRIM(RTRIM(CAST(A.' + QUOTENAME(@lb) + N' AS varchar(60)))), '''') AS varchar(60))' ELSE N'' END + N'
        FROM #DS D
        CROSS APPLY (SELECT TOP 1 A.* FROM dbo.DriverAssetInfo A
                     WHERE UPPER(LTRIM(RTRIM(CAST(A.ID AS varchar(30))))) = D.DriverID
                        OR UPPER(LTRIM(RTRIM(CAST(A.PNetDriverID AS varchar(30))))) = D.DriverID
                        OR EXISTS (SELECT 1 FROM dbo.PayrollEmployeeXref X
                                   WHERE UPPER(LTRIM(RTRIM(X.TMWDriverID))) = D.DriverID
                                     AND LTRIM(RTRIM(CAST(A.[Emp #] AS varchar(30)))) = LTRIM(RTRIM(X.EmpCode)))
                     ORDER BY CASE WHEN UPPER(LTRIM(RTRIM(CAST(A.ID AS varchar(30))))) = D.DriverID THEN 0 ELSE 1 END) A;';
        EXEC sp_executesql @sql;
    END
    -- latest broker unit driven (TMW leg tractor, else the ELD / duty status truck)
    UPDATE D SET BrokerUnit = B.U
    FROM #DS D
    CROSS APPLY (SELECT TOP 1 COALESCE(BL.UnitKey, BE.UnitKey) AS U
                 FROM dbo.DataCoverageDriverDay X
                 LEFT JOIN #BU BL ON BL.UnitKey = X.LegTractor
                 LEFT JOIN #BU BE ON BE.UnitKey = COALESCE(X.DutyTractor, X.EldTractor)
                 WHERE X.DriverID = D.DriverID AND (BL.UnitKey IS NOT NULL OR BE.UnitKey IS NOT NULL)
                 ORDER BY X.CovDate DESC) B;

    BEGIN TRANSACTION;
    DELETE FROM dbo.DataCoverageDriverStatus;
    INSERT INTO dbo.DataCoverageDriverStatus (DriverID, DriverType, BrokerUnit, EmpNo, InAssetList, LastDay, LeftBecause, ICDriver)
    SELECT DriverID, DriverType, BrokerUnit, EmpNo, InAsset, LastDay, LeftBecause,
           CASE WHEN BrokerUnit IS NOT NULL
                  OR UPPER(ISNULL(DriverType, '')) LIKE '%I/C%' OR UPPER(ISNULL(DriverType, '')) LIKE '%I.C%'
                  OR UPPER(ISNULL(DriverType, '')) IN ('IC', 'OO', 'O/O')
                  OR UPPER(ISNULL(DriverType, '')) LIKE '%BROKER%' OR UPPER(ISNULL(DriverType, '')) LIKE '%OWNER%'
                  OR UPPER(ISNULL(DriverType, '')) LIKE '%LEASE%' OR UPPER(ISNULL(DriverType, '')) LIKE '%CONTRACT%'
                THEN 1 ELSE 0 END
    FROM #DS;
    COMMIT TRANSACTION;
END
GO
