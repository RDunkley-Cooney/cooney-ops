/*
    dbo.reporting_svc -- dedicated login on CnySQL1 to own this (and future)
    report-only nightly jobs pulling from SRVSQL via linked server.

    Run this FIRST, before touching the linked-server login mapping --
    that mapping needs this login to already exist.

    SQL Server authentication, matching the existing pattern used for
    other automation accounts in this project (e.g. import_svc).

    Permission choice: db_datareader + db_datawriter + db_ddladmin on DBA,
    rather than db_owner. Covers SELECT/INSERT/UPDATE/DELETE plus the
    ALTER/CREATE/DROP rights needed for TRUNCATE TABLE and for this account
    to create its own tables/procs for future report jobs, without going
    all the way to db_owner (which also grants security/permission
    management on the database itself). Loosen to db_owner instead if you'd
    rather not manage three roles as new jobs get added -- your call.
*/

USE [master];
GO

CREATE LOGIN [reporting_svc] WITH PASSWORD = N'REPLACE_WITH_REAL_PASSWORD', CHECK_POLICY = ON;
GO

USE [DBA];
GO

CREATE USER [reporting_svc] FOR LOGIN [reporting_svc];
GO

ALTER ROLE [db_datareader] ADD MEMBER [reporting_svc];
ALTER ROLE [db_datawriter] ADD MEMBER [reporting_svc];
ALTER ROLE [db_ddladmin]   ADD MEMBER [reporting_svc];
GO
