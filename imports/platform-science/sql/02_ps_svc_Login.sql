/*
    SQL login for ps_consumer.py on the Debian server. Run on CnySQL1.
    Same idea as import_svc: it can only read and add rows in
    dbo.PSRawMessage, nothing else.

    1. Replace REPLACE_WITH_REAL_PASSWORD (use a long random one) and put
       the same password in /etc/ps-consumer/env as SQL_PASSWORD.
    2. Run the whole script. Safe to re-run (resets the password).

    Task logging uses the existing TaskUser login, not this one.
*/

USE [master];
GO

IF NOT EXISTS (SELECT 1 FROM sys.server_principals WHERE name = N'ps_svc')
    CREATE LOGIN [ps_svc] WITH PASSWORD = N'REPLACE_WITH_REAL_PASSWORD',
        DEFAULT_DATABASE = [DBA], CHECK_POLICY = ON, CHECK_EXPIRATION = OFF;
ELSE
    ALTER LOGIN [ps_svc] WITH PASSWORD = N'REPLACE_WITH_REAL_PASSWORD';
GO

USE [DBA];
GO

IF NOT EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'ps_svc')
    CREATE USER [ps_svc] FOR LOGIN [ps_svc];
GO

GRANT SELECT, INSERT ON dbo.PSRawMessage TO [ps_svc];
GO

-- Check: should list SELECT and INSERT on PSRawMessage
SELECT dp.name AS Grantee, o.name AS ObjectName, p.permission_name
FROM sys.database_permissions p
JOIN sys.database_principals dp ON dp.principal_id = p.grantee_principal_id
LEFT JOIN sys.objects o ON o.object_id = p.major_id
WHERE dp.name = N'ps_svc';
GO
