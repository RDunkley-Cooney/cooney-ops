/*
    Annual Safety history -- table. Run on CnySQL1.

    dbo.AnnualSafetyHistory: one row per Annual Safety (TMT component code
    000-004) work order section, in ANY state -- open, completed, closed or
    canceled -- so you can filter on [Job Status]. Fully reloaded nightly by
    usp_RefreshAnnualSafetyHistory.

    Built from ORDERSEC + ORDERS + VIEW_UNITS (the work orders themselves).
    PMHISTORY only covers a small fraction of completed safeties (121 of
    7,858 in your data), so it is used only to fill in [Next Due Date] and
    [Due % At Completion] where a row exists; those are NULL otherwise.

    [Job Status] (derived in the proc from TMT statuses):
      Open       work order open, work on the safety not finished
      Pending    work order pending
      Completed  work finished (completion date or COMPLETE status) but the
                 work order is not closed yet
      Closed     work order closed
      Canceled   work order or section canceled
    [Previous Completed] / [Days Since Previous]: the unit's previous
    Completed/Closed safety (computed from this table, not stored in TMT).
    [Days Late] = completion date minus (previous completion + interval), for
    day-based PMs only (blank for mileage/hour-based, and for the first
    completion). Positive = late, negative = early. [Due % At Completion] is
    the measure that works for every PM type (over 100 = done late).
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.AnnualSafetyHistory', 'U') IS NOT NULL
    DROP TABLE dbo.AnnualSafetyHistory;
GO

CREATE TABLE dbo.AnnualSafetyHistory (
    [Unit]                  varchar(30)     NOT NULL,
    [Unit Type]             varchar(20)     NULL,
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
    [Refreshed At]          datetime2       NOT NULL DEFAULT SYSDATETIME()
);
GO

CREATE INDEX IX_AnnualSafetyHistory_Unit   ON dbo.AnnualSafetyHistory ([Unit], [Completed Date]);
CREATE INDEX IX_AnnualSafetyHistory_Status ON dbo.AnnualSafetyHistory ([Job Status], [Completed Date]);
GO

GRANT SELECT ON dbo.AnnualSafetyHistory TO [reporting_svc];
GO
