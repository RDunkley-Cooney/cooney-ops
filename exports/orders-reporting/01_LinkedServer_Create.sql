/*
    Dedicated linked server from CnySQL1 (SQL 2012, reporting) to SRVSQL
    (SQL 2008, source of truth), used only by this job and any future
    report-only jobs.

    Named SRVSQL_Reporting rather than reusing the existing 'SRVSQL' linked
    server: that one's catalog (default database) is set to
    TEST_Transit_Live, not production Transit_Live -- which is why every
    attempt to connect through it failed with "Cannot open database
    'TEST_Transit_Live'", independent of the login/password. Fixing the
    existing linked server's catalog requires dropping and recreating it,
    which would also wipe its existing login mappings (and whatever else
    relies on it) -- not worth that risk just to fix our one database. A
    separate linked server with the right catalog baked in sidesteps the
    whole problem and touches nothing else.

    Run on CnySQL1.
*/

-- The name differs from the real host, so @provider/@datasrc are required
-- (the plain @srvproduct = 'SQL Server' form only works when @server IS the
-- real server name -- that was Msg 15426 on the first attempt).
EXEC sp_addlinkedserver
    @server      = N'SRVSQL_Reporting',
    @srvproduct  = N'',
    @provider    = N'SQLNCLI',
    @datasrc     = N'SRVSQL',
    @catalog     = N'Transit_Live';
GO

-- Login mapping, scoped to just reporting_svc (see 00_ReportingServiceAccount_Create.sql).
EXEC sp_addlinkedsrvlogin
    @rmtsrvname  = N'SRVSQL_Reporting',
    @useself     = N'FALSE',
    @locallogin  = N'reporting_svc',
    @rmtuser     = N'report_ro',             -- matches 02_SourceLogin_Create.sql
    @rmtpassword = N'REPLACE_WITH_REAL_PASSWORD';
GO

-- OPTIONAL, for manual testing: lets you run the refresh proc yourself from
-- SSMS as sa. Without this, a manual run as sa passes sa's credentials to
-- SRVSQL and fails with "Login failed for user 'sa'". The nightly job doesn't
-- need it (it runs as reporting_svc). Change 'sa' to your own login if
-- you test as someone else.
EXEC sp_addlinkedsrvlogin
    @rmtsrvname  = N'SRVSQL_Reporting',
    @useself     = N'FALSE',
    @locallogin  = N'sa',
    @rmtuser     = N'report_ro',
    @rmtpassword = N'REPLACE_WITH_REAL_PASSWORD';
GO

-- Required for OPENQUERY to work against this linked server.
EXEC sp_serveroption 'SRVSQL_Reporting', 'rpc out', 'true';
GO

-- Confirm the catalog actually landed on Transit_Live this time.
SELECT name, data_source, catalog FROM sys.servers WHERE name = 'SRVSQL_Reporting';
GO

-- Smoke test -- should return 5 rows with no errors.
-- Must run AS reporting_svc: the login mapping above is scoped to that login
-- only, so running this as yourself (e.g. sa) falls back to passing YOUR
-- credentials to SRVSQL and fails with "Login failed for user 'sa'".
EXECUTE AS LOGIN = 'reporting_svc';
SELECT TOP 5 * FROM OPENQUERY(SRVSQL_Reporting, 'SELECT TOP 5 * FROM [Transit_Live].[dbo].[orderheader]');
REVERT;
GO
