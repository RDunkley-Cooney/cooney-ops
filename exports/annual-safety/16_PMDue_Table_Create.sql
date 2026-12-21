/*
    PMs Due -- table. Run on CnySQL1 in DBA.

    dbo.PMDue: one row per unit + PM component (+ meter) from the TMT
    INTEGRATION_PMDUE_REPORT table, ALL components (Trailer Service 000-005,
    Annual Safety 000-004, ...). The report filters/groups it: Component Code,
    Activity (TANKER etc.), Unit Status, Group by Unit, Sort by Due % desc.

    Same layout idea as dbo.AnnualSafety. Full reload nightly.
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.PMDue', 'U') IS NOT NULL DROP TABLE dbo.PMDue;
GO

CREATE TABLE dbo.PMDue (
    [Unit]                  varchar(20)     NOT NULL,
    [Unit Type]             varchar(20)     NULL,   -- TrailerAssetInfo.Type when present, else TMT UNITTYPE
    [Unit Status]           varchar(20)     NULL,   -- ACTIVE/INACTIVE from TrailerAssetInfo when present, else TMT STATUS (OWNER OPER, REPORTS ONLY...)
    [Activity]              varchar(20)     NULL,   -- TMT ACTIVCODE (TANKER, ...)
    [Component Code]        varchar(20)     NOT NULL,
    [Component]             varchar(60)     NULL,   -- e.g. Trailer Service
    [Last Done]             date            NULL,
    [Due %]                 decimal(9, 2)   NULL,
    [Interval]              decimal(18, 2)  NULL,
    [Utilization]           decimal(18, 2)  NULL,
    [Utilization Balance]   decimal(18, 2)  NULL,   -- Interval - Utilization (negative = overdue)
    [Meter]                 varchar(20)     NULL,   -- DAYS, MILES...
    [Due Date]              date            NULL,
    [Location Status]       varchar(20)     NULL,   -- TMT PHYLOCATION (IN-SERVICE, AT-VENDOR, IN-SHOP)
    [Shop]                  varchar(20)     NULL,   -- TMT PHYSHOPLOCATION
    [Refreshed At]          datetime2       NOT NULL CONSTRAINT DF_PMDue_Refreshed DEFAULT SYSDATETIME()
);
GO

CREATE INDEX IX_PMDue_Unit ON dbo.PMDue ([Unit]);
CREATE INDEX IX_PMDue_Component_Due ON dbo.PMDue ([Component Code], [Due %] DESC);
GO

GRANT SELECT ON dbo.PMDue TO [reporting_svc];
GO
