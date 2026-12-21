/*
    PM history -- table. Run on CnySQL1 in DBA.

    dbo.PMHistory: the AnnualSafetyHistory idea for EVERY PM component that
    appears in the TMT PM report (000-001 A Service, 000-002 B Service,
    000-003 DT Service, 000-004 Annual Safety, 000-005 Trailer Service).
    One row per work order per component, with [Job Status] Open / Pending /
    Completed / Closed / Canceled. Filter [Component Code] for one PM, and
    [Job Status] IN ('Completed','Closed') for completions. Join to dbo.PMDue
    on [Unit] + [Component Code] for the current status.

    [Previous Completed] / [Days Since Previous] are per unit AND component.
    [Days Late] = completion date minus (previous completion + interval) for
    day-based PMs only (blank otherwise); positive = late. [Due % At Completion]
    works for every PM type (over 100 = done late).
    dbo.AnnualSafetyHistory is the 000-004 subset of this; it stays as is.
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.PMHistory', 'U') IS NOT NULL DROP TABLE dbo.PMHistory;
GO

CREATE TABLE dbo.PMHistory (
    [Unit]                  varchar(30)     NOT NULL,
    [Unit Type]             varchar(20)     NULL,
    [Component Code]        varchar(20)     NOT NULL,
    [Component]             varchar(60)     NULL,
    [Work Order]            varchar(20)     NULL,
    [Job Status]            varchar(12)     NOT NULL,
    [Order Status]          varchar(20)     NULL,
    [Section Status]        varchar(20)     NULL,
    [Opened Date]           date            NULL,
    [Completed Date]        date            NULL,
    [Closed Date]           date            NULL,
    [Previous Completed]    date            NULL,
    [Days Since Previous]   int             NULL,
    [Next Due Date]         date            NULL,     -- TMT stores the NEXT due date after this completion
    [Due % At Completion]   decimal(9, 2)   NULL,
    [Days Late]             int             NULL,
    [Refreshed At]          datetime2       NOT NULL CONSTRAINT DF_PMHistory_Refreshed DEFAULT SYSDATETIME()
);
GO

CREATE INDEX IX_PMHistory_Unit_Comp ON dbo.PMHistory ([Unit], [Component Code], [Completed Date]);
CREATE INDEX IX_PMHistory_Comp_Status ON dbo.PMHistory ([Component Code], [Job Status], [Completed Date]);
GO

GRANT SELECT ON dbo.PMHistory TO [reporting_svc];
GO
