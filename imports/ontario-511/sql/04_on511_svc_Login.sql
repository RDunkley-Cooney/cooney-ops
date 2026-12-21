/*
    04_on511_svc_Login.sql   (2026-11-09)   Run on CnySQL1 as an admin, after 01-03.

    SQL login for on511_loader.py on the Debian server (same idea as ps_svc / import_svc):
    it fills the staging and reference tables and runs the Ontario 511 procedures, nothing else.
      1. Replace REPLACE_WITH_REAL_PASSWORD (a long random one) and put the same password in
         /etc/on511/env as SQL_PASSWORD.
      2. Run the whole script. Safe to re-run (resets the password, re-applies grants).
    Task logging uses the existing TaskUser login. report_ro / reporting_svc get read access.
*/
USE [master];
GO
IF NOT EXISTS (SELECT 1 FROM sys.server_principals WHERE name = N'on511_svc')
    CREATE LOGIN [on511_svc] WITH PASSWORD = N'REPLACE_WITH_REAL_PASSWORD',
        DEFAULT_DATABASE = [DBA], CHECK_POLICY = ON, CHECK_EXPIRATION = OFF;
ELSE
    ALTER LOGIN [on511_svc] WITH PASSWORD = N'REPLACE_WITH_REAL_PASSWORD';
GO

USE [DBA];
GO
IF NOT EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'on511_svc')
    CREATE USER [on511_svc] FOR LOGIN [on511_svc];
GO

-- loader: staging + reference tables, read what it needs to compare, run the procedures
GRANT SELECT, INSERT, DELETE ON dbo.Ontario511EventStage              TO [on511_svc];
GRANT SELECT, INSERT, DELETE ON dbo.Ontario511EventPointStage         TO [on511_svc];
GRANT SELECT, INSERT, DELETE ON dbo.Ontario511RoadConditionStage      TO [on511_svc];
GRANT SELECT, INSERT, DELETE ON dbo.Ontario511RoadConditionPointStage TO [on511_svc];
GRANT SELECT, INSERT, DELETE ON dbo.Ontario511SeasonalLoad            TO [on511_svc];
GRANT SELECT, INSERT, DELETE ON dbo.Ontario511InspectionStation       TO [on511_svc];
GRANT SELECT, INSERT, DELETE ON dbo.Ontario511TruckRestArea           TO [on511_svc];
GRANT SELECT ON dbo.Ontario511Event                TO [on511_svc];
GRANT SELECT ON dbo.Ontario511EventHistory         TO [on511_svc];
GRANT SELECT ON dbo.Ontario511RoadCondition        TO [on511_svc];
GRANT SELECT ON dbo.Ontario511RoadConditionHistory TO [on511_svc];
GRANT SELECT ON dbo.Ontario511Feed                 TO [on511_svc];
GRANT EXECUTE ON dbo.usp_Ontario511ApplyEvents         TO [on511_svc];
GRANT EXECUTE ON dbo.usp_Ontario511ApplyRoadConditions TO [on511_svc];
GRANT EXECUTE ON dbo.usp_Ontario511FeedStatus          TO [on511_svc];
GRANT EXECUTE ON dbo.usp_Ontario511Purge               TO [on511_svc];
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
WHERE o.name LIKE '%Ontario511%' ORDER BY dp.name, o.name;
GO
