/*
    Open work orders (detail) -- table. Run on CnySQL1 in DBA.

    dbo.OpenWorkOrders: one row per OPEN or PENDING REPAIR work order in TMT,
    for any unit. This is the detail behind AnnualSafety.[Open Work Orders]
    (same definition), joined on [Unit]. Full reload nightly.

    No technician column: TMT keeps that on the labor/time records, not on
    ORDERS or ORDERSEC. Say if you want it and which table holds it.
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.OpenWorkOrders', 'U') IS NOT NULL DROP TABLE dbo.OpenWorkOrders;
GO

CREATE TABLE dbo.OpenWorkOrders (
    [Unit]                  varchar(30)     NOT NULL,
    [Work Order]            varchar(20)     NOT NULL,
    [Status]                varchar(12)     NULL,     -- OPEN / PENDING
    [Shop]                  varchar(20)     NULL,
    [Priority]              int             NULL,
    [Opened Date]           date            NULL,
    [Days Open]             int             NULL,     -- as of the last refresh
    [Annual Section Status] varchar(12)     NULL,     -- status of its 000-004 section, NULL if none
    [Sections]              int             NULL,
    [Work Items]            varchar(500)    NULL,     -- section descriptions, e.g. ANNUAL SAFETY; TRAILER SERVICE
    [Created By]            varchar(20)     NULL,
    [Last Modified]         date            NULL,
    [Modified By]           varchar(20)     NULL,
    [Refreshed At]          datetime2       NOT NULL CONSTRAINT DF_OpenWorkOrders_Refreshed DEFAULT SYSDATETIME()
);
GO

CREATE INDEX IX_OpenWorkOrders_Unit ON dbo.OpenWorkOrders ([Unit]);
GO

GRANT SELECT ON dbo.OpenWorkOrders TO [reporting_svc];
GO
