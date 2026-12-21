/*
    04_PNetDispatchEvent_Table.sql   (2026-11-17)   Run on CnySQL1 in DBA as an admin, after 01. Safe to re-run.

    PeopleNet Automated Workflow (PACOS) dispatch events (oi_pnet_dispatch_events), parsed from the packets
    by pnet_oi_loader.py (Task 30). Empty unless dispatches are sent to the trucks through Automated
    Workflow (e.g. by TMW). pnet_dispatch_status is not loaded: it asks about one dispatch or truck at a
    time, and PeopleNet's own documentation points to these events for everything.

    EventType:   trip-start, trip-end, approaching / arrived / departed -occurred, ... -late
    EventReason: manual (driver), timed, inferred (implied by a later event), no-guf, required-guf-confirmed,
                 neg-guf-confirmed, neg-guf-timeout (GUF = the driver confirmation prompt)
    EventTimeUTC is as sent (GMT); EventTimeLocal is Eastern (America/Toronto).
    StopID: the stop within the dispatch (blank for trip start / end); StopUserData / DispatchUserData:
    whatever the sending system put there (order / BOL / PRO number).
*/
USE [DBA];
GO

IF OBJECT_ID('dbo.PNetDispatchEvent', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PNetDispatchEvent (
        DispatchEventID     bigint IDENTITY(1,1) NOT NULL CONSTRAINT PK_PNetDispatchEvent PRIMARY KEY,
        DispatchID          varchar(30)     NOT NULL,
        DispatchUserData    nvarchar(200)   NULL,
        VehicleNumber       varchar(20)     NULL,
        EventTimeUTC        datetime        NOT NULL,
        EventTimeLocal      datetime        NULL,
        EventType           varchar(30)     NULL,
        EventReason         varchar(30)     NULL,
        StopID              int             NULL,
        StopUserData        nvarchar(200)   NULL,
        Latitude            decimal(9, 6)   NULL,
        Longitude           decimal(10, 6)  NULL,
        PXFuelGallons       decimal(14, 3)  NULL,       -- running PerformX fuel counter
        OdometerMiles       decimal(12, 1)  NULL,
        OdometerType        varchar(5)      NULL,       -- 1 PerformX (ECM), 2 GPS
        ECMMiles            bit             NOT NULL CONSTRAINT DF_PNetDispatchEvent_ECM DEFAULT 0,
        IsLate              AS CAST(CASE WHEN EventType LIKE '%-late' THEN 1 ELSE 0 END AS bit),
        PacketID            bigint          NULL,
        LoadedAt            datetime        NOT NULL CONSTRAINT DF_PNetDispatchEvent_Loaded DEFAULT GETDATE()
    );
    CREATE INDEX IX_PNetDispatchEvent_Dispatch ON dbo.PNetDispatchEvent (DispatchID, EventTimeUTC);
    CREATE INDEX IX_PNetDispatchEvent_Vehicle ON dbo.PNetDispatchEvent (VehicleNumber, EventTimeLocal);
END
GO

GRANT SELECT, INSERT ON dbo.PNetDispatchEvent TO [import_svc];
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.PNetDispatchEvent TO [report_ro];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
    EXEC (N'GRANT SELECT ON dbo.PNetDispatchEvent TO [reporting_svc];');
GO
