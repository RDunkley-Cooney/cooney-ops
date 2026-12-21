/*
    Annual Safety Due report -- step 2 of 4. Run on CnySQL1.

    dbo.AnnualSafety: one row per unit that has an Annual Safety PM
    schedule (TMT component code 000-004), whatever the unit's TMT status. Column names match the headers on the TMT
    Annual Safety Due report: Unit, Last Safety, Due %, Interval, Utilization,
    Utilization Balance. Extra columns (unit type, due date, status)
    are there so the reporting layer can filter without going back to TMT.

    Safety Status is 'Due' when Due % is at or above the threshold set in
    usp_RefreshAnnualSafety (91, same as the report filter), otherwise
    'Completed'. See DEPLOY_NOTES.md -- that mapping is an assumption.

    TMW location columns are NOT included yet; they get added later.
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.AnnualSafety', 'U') IS NOT NULL
    DROP TABLE dbo.AnnualSafety;
GO

CREATE TABLE dbo.AnnualSafety (
    [Unit]                  varchar(20)     NOT NULL,
    [Unit Type]             varchar(20)     NULL,
    [Unit Status]           varchar(20)     NULL,
    [Description]           varchar(60)     NULL,
    [Last Safety]           date            NULL,
    [Due %]                 decimal(9, 2)   NULL,
    [Interval]              decimal(18, 2)  NULL,
    [Utilization]           decimal(18, 2)  NULL,
    [Utilization Balance]   decimal(18, 2)  NULL,
    [Due Date]              date            NULL,
    [Safety Status]         varchar(10)     NULL,
    [Open Work Orders]      int             NOT NULL DEFAULT 0,   -- open/pending REPAIR orders on the unit
    [Latest Open WO]        varchar(20)     NULL,
    [Open WO Shop]          varchar(20)     NULL,                 -- shop of the latest open work order
    [Open Since]            date            NULL,                 -- oldest open one
    [Annual On Open WO]     varchar(3)      NULL,                 -- Yes if an open one has an unfinished Annual Safety section
    [Refreshed At]          datetime2       NOT NULL DEFAULT SYSDATETIME()
);
GO

CREATE INDEX IX_AnnualSafety_Unit   ON dbo.AnnualSafety ([Unit]);
CREATE INDEX IX_AnnualSafety_Status ON dbo.AnnualSafety ([Safety Status], [Due %]);
GO

GRANT SELECT ON dbo.AnnualSafety TO [reporting_svc];
GO
