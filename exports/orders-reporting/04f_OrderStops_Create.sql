/*
    dbo.OrderStops -- one row per pickup (PUP) / delivery (DRP) stop on the
    orders in dbo.OrdersReporting. Run on CnySQL1 in DBA.

    Fully reloaded by usp_RefreshOrdersReporting (05) in the same transaction
    as OrdersReporting. Join on [Order Number]; [Stop Seq] is TMW's order of
    the stops on the order. A split load or a redelivery has several DRP rows.

      Appt Earliest / Latest  appointment window; blank = no appointment (TMW
                              stores 1950-01-01 / 2049-12-31 for that).
                              Earliest = Latest means a fixed time.
      Original Appt           TMW's original scheduled time (stp_origschdt)
      Arrival / Departure     actual once [Stop Status] = DNE (done); before
                              that they are TMW's planned times
      Arrival / Departure Confirmed   1 when TMW marks the time confirmed
      Minutes On Site         departure - arrival (done stops)
      Minutes Late            arrival - latest appointment time (done stops
                              with an appointment); negative = early / inside
      On Time                 1 = arrived by the latest appointment time
      Reason Late             TMW reason code (blank when UNK)
      Lat / Long / Times Verified / LatLong Locked   the company's TMW
                              location (see 04g)

    Safe to re-run: drops and recreates the table (data comes back on the
    next refresh). Re-run any indexes added on the Intranet side afterwards.
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.OrderStops', 'U') IS NOT NULL DROP TABLE dbo.OrderStops;
GO

CREATE TABLE dbo.OrderStops (
    [Stop Number]           int             NOT NULL,   -- stops.stp_number
    [Order Number]          varchar(20)     NOT NULL,
    [Stop Seq]              int             NULL,
    [Stop Type]             varchar(6)      NULL,       -- PUP / DRP
    [Event]                 varchar(6)      NULL,       -- LLD (live load), LUL (live unload), ...
    [Stop Status]           varchar(6)      NULL,       -- DNE = done
    [Company ID]            varchar(20)     NULL,
    [Company]               varchar(100)    NULL,
    [Province]              varchar(6)      NULL,
    [Postal]                varchar(12)     NULL,
    [Appt Earliest]         datetime        NULL,
    [Appt Latest]           datetime        NULL,
    [Original Appt]         datetime        NULL,
    [Arrival]               datetime        NULL,
    [Departure]             datetime        NULL,
    [Arrival Confirmed]     bit             NOT NULL CONSTRAINT DF_OrderStops_ArrConf DEFAULT 0,
    [Departure Confirmed]   bit             NOT NULL CONSTRAINT DF_OrderStops_DepConf DEFAULT 0,
    [Minutes On Site]       int             NULL,
    [Minutes Late]          int             NULL,
    [On Time]               bit             NULL,
    [Reason Late]           varchar(20)     NULL,
    [Trailer]               varchar(20)     NULL,
    [Weight]                decimal(12, 2)  NULL,
    [Leg Number]            int             NULL,       -- lgh_number
    [Lat]                   decimal(9, 6)   NULL,       -- company location (see 04g)
    [Long]                  decimal(10, 6)  NULL,
    [Times Verified]        int             NULL,       -- 0-20; blank when locked
    [LatLong Locked]        bit             NULL,       -- 1 = TMW verifications -1
    [Refreshed At]          datetime2       NOT NULL CONSTRAINT DF_OrderStops_Refreshed DEFAULT SYSDATETIME(),
    CONSTRAINT PK_OrderStops PRIMARY KEY ([Stop Number])
);
GO

CREATE INDEX IX_OrderStops_Order   ON dbo.OrderStops ([Order Number], [Stop Seq]);
CREATE INDEX IX_OrderStops_Company ON dbo.OrderStops ([Company ID], [Stop Type], [Arrival]);
GO

GRANT SELECT ON dbo.OrderStops TO [reporting_svc];
GO
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.OrderStops TO [report_ro];');
GO
