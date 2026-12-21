/*
    Annual Safety -- step 1 of 4. Run on CnySQL1 (NOT SRVSQL).

    TMT's database (TMWAMS) is on CnySQL1 itself, so no linked server is
    involved. The nightly job runs as reporting_svc, and the procs read TMWAMS
    from the DBA database, so reporting_svc needs a user in TMWAMS with SELECT
    on the five objects below. (Cross-database ownership chaining is off by
    default, so the grant has to be explicit.)

    report_ro: if that login exists on CnySQL1 it gets the same access, for
    manual / ad hoc reporting queries. The job itself does not use it.

    Idempotent -- safe to re-run.

      Current status : dbo.INTEGRATION_PMDUE_REPORT
      History        : dbo.PMHISTORY, dbo.ORDERSEC, dbo.ORDERS, dbo.VIEW_UNITS
*/

USE [TMWAMS];
GO

IF NOT EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
    CREATE USER [reporting_svc] FOR LOGIN [reporting_svc];
GO

GRANT SELECT ON dbo.INTEGRATION_PMDUE_REPORT TO [reporting_svc];
GRANT SELECT ON dbo.PMHISTORY         TO [reporting_svc];
GRANT SELECT ON dbo.ORDERSEC          TO [reporting_svc];
GRANT SELECT ON dbo.ORDERS            TO [reporting_svc];
GRANT SELECT ON dbo.VIEW_UNITS        TO [reporting_svc];
GO

IF EXISTS (SELECT 1 FROM sys.server_principals WHERE name = N'report_ro')
BEGIN
    IF NOT EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
        CREATE USER [report_ro] FOR LOGIN [report_ro];

    GRANT SELECT ON dbo.INTEGRATION_PMDUE_REPORT TO [report_ro];
    GRANT SELECT ON dbo.PMHISTORY         TO [report_ro];
    GRANT SELECT ON dbo.ORDERSEC          TO [report_ro];
    GRANT SELECT ON dbo.ORDERS            TO [report_ro];
    GRANT SELECT ON dbo.VIEW_UNITS        TO [report_ro];
END
GO
