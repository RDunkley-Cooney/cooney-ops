/*
    report_ro already exists on SRVSQL with exactly the grants this job
    needs (SELECT on dbo.vTTSTMW_OrderandInvoiceInformation_Custom,
    dbo.orderheader, dbo.company -- confirmed via sys.database_permissions
    before writing this). Reused rather than creating a separate
    'reporting_ro' login, to avoid piling up near-duplicate accounts.

    All this script does is reset its password to a known value, since
    whatever was set before isn't documented anywhere we could find --
    the earlier linked-server attempt failed precisely because of that.

    Run on SRVSQL.

    *** If report_ro's existing password is actually known/used elsewhere,
    stop -- resetting it could break that other usage. Only run this if
    the password was genuinely unknown/undocumented. ***
*/

USE [master];
GO

ALTER LOGIN [report_ro] WITH PASSWORD = N'REPLACE_WITH_REAL_PASSWORD';
GO
