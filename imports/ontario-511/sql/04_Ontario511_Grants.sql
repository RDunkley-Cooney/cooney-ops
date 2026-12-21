/*
    04_Ontario511_Grants.sql   (2026-11-09)   Run on CnySQL1 in DBA as an admin, after 01-03 (and again after 06).
    Safe to re-run.

    No new login: on511_loader.py uses the same import login as the other imports (import_svc).
    Put that login and its password in /etc/on511/env (SQL_USER, SQL_PASSWORD).
    To use another existing login, change @Loader below (and SQL_USER in the env file).

    The loader gets: the staging and list tables (read / add / delete), read on the tables it compares
    with, and EXECUTE on the Ontario 511 procedures. report_ro / reporting_svc get read access to the
    tables, views and functions.
*/
USE [DBA];
GO

DECLARE @Loader sysname = N'import_svc';

IF DATABASE_PRINCIPAL_ID(@Loader) IS NULL
BEGIN
    RAISERROR('The loader login %s is not a user in DBA.', 16, 1, @Loader);
    RETURN;
END

DECLARE @sql nvarchar(max) = N'';
-- staging and replaced lists: read / add / delete
SELECT @sql = @sql + N'GRANT SELECT, INSERT, DELETE ON dbo.' + QUOTENAME(name) + N' TO ' + QUOTENAME(@Loader) + N'; '
FROM sys.tables
WHERE name IN ('Ontario511EventStage', 'Ontario511EventPointStage', 'Ontario511RoadConditionStage',
               'Ontario511RoadConditionPointStage', 'Ontario511AlertStage', 'Ontario511ConstructionStage',
               'Ontario511ConstructionPointStage', 'Ontario511SeasonalLoad', 'Ontario511InspectionStation',
               'Ontario511TruckRestArea', 'Ontario511Camera', 'Ontario511CameraView', 'Ontario511ServiceCentre');
-- read what it compares with
SELECT @sql = @sql + N'GRANT SELECT ON dbo.' + QUOTENAME(name) + N' TO ' + QUOTENAME(@Loader) + N'; '
FROM sys.tables
WHERE name IN ('Ontario511Event', 'Ontario511EventHistory', 'Ontario511RoadCondition', 'Ontario511RoadConditionHistory',
               'Ontario511Feed', 'Ontario511Alert', 'Ontario511Construction');
-- procedures (they run as owner and write the main tables)
SELECT @sql = @sql + N'GRANT EXECUTE ON dbo.' + QUOTENAME(name) + N' TO ' + QUOTENAME(@Loader) + N'; '
FROM sys.procedures WHERE name LIKE 'usp_Ontario511%';
EXEC (@sql);
GO

-- pages: read-only
DECLARE @g nvarchar(max) = N'';
SELECT @g = @g + N'GRANT SELECT ON dbo.' + QUOTENAME(o.name) + N' TO [{0}]; '
FROM sys.objects o
WHERE o.name LIKE 'Ontario511%' AND o.name NOT LIKE '%Stage' AND o.type = 'U'
   OR o.name LIKE 'vOntario511%' AND o.type = 'V'
   OR o.name LIKE 'fn_Ontario511%' AND o.type = 'IF';
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
BEGIN DECLARE @a nvarchar(max) = REPLACE(@g, N'{0}', N'report_ro'); EXEC (@a); END
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
BEGIN DECLARE @b nvarchar(max) = REPLACE(@g, N'{0}', N'reporting_svc'); EXEC (@b); END
GO

SELECT dp.name AS Grantee, o.name AS ObjectName, p.permission_name
FROM sys.database_permissions p
JOIN sys.database_principals dp ON dp.principal_id = p.grantee_principal_id
JOIN sys.objects o ON o.object_id = p.major_id
WHERE o.name LIKE '%Ontario511%' ORDER BY dp.name, o.name, p.permission_name;
GO
