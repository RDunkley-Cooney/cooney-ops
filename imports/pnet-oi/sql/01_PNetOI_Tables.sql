/*
    01_PNetOI_Tables.sql   (2026-11-17)   Run on CnySQL1 in DBA as an admin. Safe to re-run.

    PeopleNet Open Interface (PFM) packets -> DBA, loaded by pnet_oi_loader.py on the Debian server
    (Task 30). Three feeds, each read in packets (packet_id), from where the last run stopped:
        performx         oi_pnet_get_performx      PerformX data for vehicles and drivers
        alarms           OpenInterface.asmx (Alarms / GetNewAlarms)  new alarm data from the trucks
        dispatch_events  oi_pnet_dispatch_events   Automated Workflow dispatch events (arrive / depart ...)

      PNetOIFeed       one row per feed: the last packet received, last attempt / success, status
      PNetOIRawPacket  every packet as received (the XML), so nothing is lost while the typed tables are
                       built from real samples. [Processed]: 0 waiting, 1 parsed, 2 parse error.
*/
USE [DBA];
GO

IF OBJECT_ID('dbo.PNetOIFeed', 'U') IS NULL
    CREATE TABLE dbo.PNetOIFeed (
        Feed            varchar(40)     NOT NULL CONSTRAINT PK_PNetOIFeed PRIMARY KEY,
        LastPacketID    bigint          NULL,       -- the newest packet received (sent back on the next call)
        ExpectedEveryMin int            NULL,
        LastAttemptAt   datetime        NULL,
        LastSuccessAt   datetime        NULL,
        LastPackets     int             NULL,       -- packets received on the last run
        LastStatus      varchar(10)     NULL,       -- OK / WARNING / FAILED
        LastMessage     nvarchar(500)   NULL
    );
GO

IF OBJECT_ID('dbo.PNetOIRawPacket', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PNetOIRawPacket (
        PNetOIRawPacketID   bigint IDENTITY(1,1) NOT NULL CONSTRAINT PK_PNetOIRawPacket PRIMARY KEY,
        Feed                varchar(40)     NOT NULL,
        RequestedPacketID   bigint          NULL,       -- packet_id sent
        PacketID            bigint          NULL,       -- packet id in the response (NULL = none found)
        ReceivedAt          datetime2(3)    NOT NULL CONSTRAINT DF_PNetOIRawPacket_Received DEFAULT SYSDATETIME(),
        PayloadBytes        int             NOT NULL,
        Payload             nvarchar(max)   NOT NULL,
        Processed           tinyint         NOT NULL CONSTRAINT DF_PNetOIRawPacket_Processed DEFAULT 0,
        Message             nvarchar(500)   NULL
    );
    CREATE INDEX IX_PNetOIRawPacket_Feed ON dbo.PNetOIRawPacket (Feed, ReceivedAt);
    CREATE INDEX IX_PNetOIRawPacket_Processed ON dbo.PNetOIRawPacket (Processed, PNetOIRawPacketID);
END
GO

IF OBJECT_ID('dbo.vPNetOIFeedStatus', 'V') IS NOT NULL DROP VIEW dbo.vPNetOIFeedStatus;
GO
CREATE VIEW dbo.vPNetOIFeedStatus
AS
SELECT F.Feed, F.LastPacketID, F.ExpectedEveryMin, F.LastAttemptAt, F.LastSuccessAt, F.LastPackets, F.LastStatus, F.LastMessage,
       DATEDIFF(minute, F.LastSuccessAt, GETDATE()) AS MinutesSinceSuccess,
       CAST(CASE WHEN F.LastSuccessAt IS NULL OR DATEDIFF(minute, F.LastSuccessAt, GETDATE()) > 3 * ISNULL(F.ExpectedEveryMin, 60)
                 THEN 1 ELSE 0 END AS bit) AS IsStale,
       (SELECT COUNT(*) FROM dbo.PNetOIRawPacket R WHERE R.Feed = F.Feed) AS PacketsStored,
       (SELECT MAX(R.ReceivedAt) FROM dbo.PNetOIRawPacket R WHERE R.Feed = F.Feed) AS LastPacketAt
FROM dbo.PNetOIFeed F;
GO

IF OBJECT_ID('dbo.usp_PNetOIPurge', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_PNetOIPurge;
GO
CREATE PROCEDURE dbo.usp_PNetOIPurge
    @RawKeepDays int = 180
AS
BEGIN
    SET NOCOUNT ON;
    -- parsed packets only; anything not parsed yet is kept
    DELETE FROM dbo.PNetOIRawPacket WHERE Processed = 1 AND ReceivedAt < DATEADD(day, -@RawKeepDays, SYSDATETIME());
    SELECT @@ROWCOUNT AS PacketsPurged;
END
GO

DECLARE @Loader sysname = N'import_svc';
EXEC (N'GRANT SELECT, INSERT, UPDATE ON dbo.PNetOIFeed TO [' + @Loader + N']');
EXEC (N'GRANT SELECT, INSERT, UPDATE ON dbo.PNetOIRawPacket TO [' + @Loader + N']');
EXEC (N'GRANT EXECUTE ON dbo.usp_PNetOIPurge TO [' + @Loader + N']');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.PNetOIFeed TO [report_ro]; GRANT SELECT ON dbo.vPNetOIFeedStatus TO [report_ro];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
    EXEC (N'GRANT SELECT ON dbo.PNetOIFeed TO [reporting_svc]; GRANT SELECT ON dbo.vPNetOIFeedStatus TO [reporting_svc];');
GO
