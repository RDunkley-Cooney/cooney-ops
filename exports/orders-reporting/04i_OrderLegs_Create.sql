/*
    dbo.OrderLegs -- one row per TMW trip leg (legheader), loaded and empty.
    Run on CnySQL1 in DBA. Filled nightly by dbo.usp_RefreshOrderLegs
    (script 07, Task 22, step 2 of the Orders job).

    Covers every leg STARTED since 2025-01-01 that is completed (CMP) or
    under way (STD), with or without an order:
      Leg Type      Loaded = the leg has a pickup or delivery stop or loaded
                    miles; Empty = no freight on the leg (deadhead,
                    repositioning, empty moves with no order)
      Order Number  the leg's order (TMW legheader.ord_hdrnumber); blank for
                    an empty move with no order
      Move Number   TMW move: the legs that make up one trip share it
      Loaded / Empty Miles   from the leg's stops (stp_lgh_mileage by
                    stp_loadstatus: LD = loaded, anything else = empty)
    Joins: OrdersReporting / OrderStops on [Order Number]; OrderStops.[Leg
    Number] = OrderLegs.[Leg Number].

    Safe to re-run: drops and recreates the table (data comes back on the
    next refresh).
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.OrderLegs', 'U') IS NOT NULL DROP TABLE dbo.OrderLegs;
GO

CREATE TABLE dbo.OrderLegs (
    [Leg Number]            int             NOT NULL,   -- legheader.lgh_number
    [Move Number]           int             NULL,
    [Order Number]          varchar(20)     NULL,       -- blank = empty move with no order
    [Leg Type]              varchar(10)     NOT NULL,   -- Loaded / Empty
    [Status]                varchar(6)      NULL,       -- CMP / STD
    [Leg Start]             datetime        NULL,
    [Leg End]               datetime        NULL,
    [Tractor]               varchar(20)     NULL,
    [Trailer]               varchar(20)     NULL,
    [Driver ID]             varchar(20)     NULL,       -- driver 1 (= OrdersReporting Pickup / Delivery DriverID)
    [Driver Name]           varchar(100)    NULL,
    [Driver Type]           varchar(20)     NULL,
    [Carrier]               varchar(20)     NULL,
    [Start Company ID]      varchar(20)     NULL,
    [Start Company]         varchar(100)    NULL,
    [Start Province]        varchar(6)      NULL,
    [End Company ID]        varchar(20)     NULL,
    [End Company]           varchar(100)    NULL,
    [End Province]          varchar(6)      NULL,
    [Stops]                 int             NULL,
    [Freight Stops]         int             NULL,       -- pickups + deliveries
    [Loaded Miles]          int             NULL,
    [Empty Miles]           int             NULL,
    [Total Miles]           int             NULL,
    [Refreshed At]          datetime2       NOT NULL CONSTRAINT DF_OrderLegs_Refreshed DEFAULT SYSDATETIME(),
    CONSTRAINT PK_OrderLegs PRIMARY KEY ([Leg Number])
);
GO

CREATE INDEX IX_OrderLegs_Order   ON dbo.OrderLegs ([Order Number]);
CREATE INDEX IX_OrderLegs_Driver  ON dbo.OrderLegs ([Driver ID], [Leg Start]) INCLUDE ([Leg End], [Leg Type], [Tractor], [Total Miles]);
CREATE INDEX IX_OrderLegs_Tractor ON dbo.OrderLegs ([Tractor], [Leg Start]);
GO

GRANT SELECT ON dbo.OrderLegs TO [reporting_svc];
GO
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.OrderLegs TO [report_ro];');
GO
