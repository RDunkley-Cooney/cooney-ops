/*
    Platform Science "Inspection Repair" events:
      type = com.mobility.transportation.apiservices.instinctinspections.repair.update.v1

    Run on CnySQL1 in DBA, after 04. Safe to re-run: the table is only
    created if missing (never drops data); the view and grants are rebuilt.

    dbo.PSInspectionRepairEvent: one row per entry in foundDefectRepairs[],
    i.e. one status change on one defect. Repairs arrive separately from
    the inspection (often days later) and may be for an inspection that was
    received before this service started, so they are stored on their own,
    not as updates to PSInspectionDefect. Join on InspectionID + DefectID.

    dbo.vPSInspectionDefectStatus: one row per defect (DefectID), even when
    an open defect is listed again on later inspections, with first / last
    seen and its CURRENT status (newest of: latest repair event, status on
    the latest inspection). Also lists defects that only appear in repair
    events (inspection not received). Repair events are matched on DefectID,
    whichever inspection they name.

    Filled by ps_consumer.py (ps_parse.py) from dbo.PSRawMessage.
    Processed = 3 for a repair event means that event id was already loaded.
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.PSInspectionRepairEvent', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PSInspectionRepairEvent (
        EventID                 varchar(50)     NOT NULL,       -- event id
        Seq                     int             NOT NULL,       -- position in foundDefectRepairs, from 1
        PSRawMessageID          bigint          NOT NULL,
        EventTimeUTC            datetime2(3)    NULL,
        OrgID                   varchar(50)     NULL,
        InspectionID            varchar(50)     NOT NULL,
        EquipmentID             nvarchar(50)    NULL,
        ComponentID             varchar(50)     NULL,
        ComponentName           nvarchar(200)   NULL,
        DefectID                varchar(50)     NOT NULL,       -- foundDefectId
        DefectName              nvarchar(500)   NULL,
        DefectStatus            varchar(30)     NULL,           -- notRepaired / assetInTransit / maintenanceScheduled /
                                                                -- maintenanceInProgress / waitingForParts / repaired / wontRepair
        IsMajor                 bit             NULL,
        DriverComment           nvarchar(1000)  NULL,
        RepairComment           nvarchar(1000)  NULL,
        RepairStatus            varchar(30)     NULL,           -- same list as DefectStatus
        RepairOrder             nvarchar(50)    NULL,
        RepairUpdatedAtUTC      datetime2(3)    NULL,
        RepairUpdatedAtLocal    datetime2(3)    NULL,
        RepairUpdatedBy         varchar(100)    NULL,           -- user id
        UserName                nvarchar(100)   NULL,
        UserRole                varchar(30)     NULL,           -- fleetManager / driver / maintenanceService
        IsThirdPartyUpdate      bit             NULL,
        DvirProvider            varchar(100)    NULL,
        LoadedAt                datetime2(3)    NOT NULL CONSTRAINT DF_PSInspectionRepairEvent_LoadedAt DEFAULT SYSDATETIME(),
        CONSTRAINT PK_PSInspectionRepairEvent PRIMARY KEY (EventID, Seq)
    );

    CREATE INDEX IX_PSInspectionRepairEvent_Defect ON dbo.PSInspectionRepairEvent (DefectID, RepairUpdatedAtUTC);
    CREATE INDEX IX_PSInspectionRepairEvent_Equipment ON dbo.PSInspectionRepairEvent (EquipmentID, RepairUpdatedAtUTC);
END
GO

IF OBJECT_ID('dbo.vPSInspectionDefectStatus', 'V') IS NOT NULL DROP VIEW dbo.vPSInspectionDefectStatus;
GO

/*
    One row per DEFECT (DefectID), however many inspections listed it.
    A defect that is still open can be reported again on later inspections
    of the same unit with the same DefectID; it is counted once here.

      First... / ReportedBy...  the inspection (and driver) where it was first
                reported: the one named in the defect's own inspectionId if we
                have it, else the earliest
      Last... / LastSeenBy...   the most recent inspection (and driver) that
                listed it. Every sighting, with each driver and comment, is a
                row in PSInspectionDefect (join PSInspection for the driver).
      CurrentStatus  whichever is newer: the latest repair event for the
                defect, or its status on the most recent inspection
      IsOpen    1 unless CurrentStatus is repaired / wontRepair, or the most
                recent inspection (newer than any repair) shows it inactive
*/
CREATE VIEW dbo.vPSInspectionDefectStatus
AS
WITH DefRows AS (
    SELECT D.InspectionID, D.DefectID, D.OriginalInspectionID, D.ComponentName, D.Description,
           D.Comment, D.Status, D.Active, D.IsMajor,
           I.EquipmentID, I.EquipmentType, I.InspectionEndUTC, I.InspectionEndLocal, I.InspectionDate,
           I.InspectionMoment, I.DriverFirstName, I.DriverLastName,
           ROW_NUMBER() OVER (PARTITION BY D.DefectID
                              ORDER BY CASE WHEN D.InspectionID = D.OriginalInspectionID THEN 0 ELSE 1 END,
                                       I.InspectionEndUTC, D.InspectionID) AS FirstRn,
           ROW_NUMBER() OVER (PARTITION BY D.DefectID
                              ORDER BY I.InspectionEndUTC DESC, D.InspectionID DESC) AS LastRn,
           COUNT(*) OVER (PARTITION BY D.DefectID) AS SeenOn
    FROM dbo.PSInspectionDefect D
    JOIN dbo.PSInspection I ON I.InspectionID = D.InspectionID
),
LastRepair AS (
    SELECT R.*,
           ROW_NUMBER() OVER (PARTITION BY R.DefectID
                              ORDER BY R.RepairUpdatedAtUTC DESC, R.EventTimeUTC DESC, R.Seq DESC) AS rn,
           COUNT(*) OVER (PARTITION BY R.DefectID) AS RepairEvents
    FROM dbo.PSInspectionRepairEvent R
),
Keys AS (
    -- defects from inspections, plus defects known only from repair events
    SELECT DefectID FROM dbo.PSInspectionDefect
    UNION
    SELECT DefectID FROM dbo.PSInspectionRepairEvent
)
SELECT
    K.DefectID,
    COALESCE(F.InspectionID, LR.InspectionID)           AS FirstInspectionID,
    F.InspectionEndLocal                                AS FirstSeenLocal,
    F.InspectionDate                                    AS FirstSeenDate,
    F.InspectionMoment                                  AS FirstInspectionMoment,
    F.DriverFirstName                                   AS ReportedByFirstName,
    F.DriverLastName                                    AS ReportedByLastName,
    L.InspectionID                                      AS LastInspectionID,
    L.InspectionEndLocal                                AS LastSeenLocal,
    L.DriverFirstName                                   AS LastSeenByFirstName,
    L.DriverLastName                                    AS LastSeenByLastName,
    L.Comment                                           AS LastInspectionComment,
    ISNULL(F.SeenOn, 0)                                 AS SeenOnInspections,
    COALESCE(L.EquipmentID, LR.EquipmentID)             AS EquipmentID,
    COALESCE(L.EquipmentType, F.EquipmentType)          AS EquipmentType,
    COALESCE(F.ComponentName, LR.ComponentName)         AS ComponentName,
    COALESCE(F.Description, LR.DefectName)              AS DefectDescription,
    COALESCE(L.IsMajor, F.IsMajor, LR.IsMajor)          AS IsMajor,
    F.Comment                                           AS InspectorComment,
    F.Status                                            AS StatusAtFirstInspection,
    L.Status                                            AS StatusAtLastInspection,
    CS.CurrentStatus,
    CS.StatusSource,                                    -- 'Repair' or 'Inspection'
    CASE WHEN CS.CurrentStatus IN ('repaired', 'wontRepair') THEN 0
         WHEN CS.StatusSource = 'Inspection' AND L.Active = 0 THEN 0
         ELSE 1 END                                     AS IsOpen,
    DATEDIFF(day, F.InspectionEndLocal, GETDATE())      AS DaysSinceFirstSeen,
    LR.RepairUpdatedAtLocal                             AS LastRepairUpdateLocal,
    LR.UserName                                         AS LastRepairUpdateBy,
    LR.UserRole                                         AS LastRepairUpdateRole,
    LR.RepairComment                                    AS LastRepairComment,
    LR.RepairOrder                                      AS LastRepairOrder,
    ISNULL(LR.RepairEvents, 0)                          AS RepairEvents,
    CASE WHEN F.DefectID IS NULL THEN 0 ELSE 1 END      AS InspectionReceived
FROM Keys K
LEFT JOIN DefRows F     ON F.DefectID = K.DefectID AND F.FirstRn = 1
LEFT JOIN DefRows L     ON L.DefectID = K.DefectID AND L.LastRn = 1
LEFT JOIN LastRepair LR ON LR.DefectID = K.DefectID AND LR.rn = 1
CROSS APPLY (
    SELECT
        CASE WHEN LR.DefectID IS NOT NULL
                  AND (L.DefectID IS NULL OR LR.RepairUpdatedAtUTC IS NULL
                       OR LR.RepairUpdatedAtUTC >= L.InspectionEndUTC)
             THEN COALESCE(LR.RepairStatus, LR.DefectStatus)
             ELSE L.Status END AS CurrentStatus,
        CASE WHEN LR.DefectID IS NOT NULL
                  AND (L.DefectID IS NULL OR LR.RepairUpdatedAtUTC IS NULL
                       OR LR.RepairUpdatedAtUTC >= L.InspectionEndUTC)
             THEN 'Repair' ELSE 'Inspection' END AS StatusSource
) CS;
GO

GRANT SELECT, INSERT ON dbo.PSInspectionRepairEvent TO [ps_svc];
GO

IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.PSInspectionRepairEvent TO [report_ro]; GRANT SELECT ON dbo.vPSInspectionDefectStatus TO [report_ro];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
    EXEC (N'GRANT SELECT ON dbo.PSInspectionRepairEvent TO [reporting_svc]; GRANT SELECT ON dbo.vPSInspectionDefectStatus TO [reporting_svc];');
GO

SELECT name, type_desc, create_date FROM sys.objects
WHERE name IN ('PSInspectionRepairEvent', 'vPSInspectionDefectStatus');
GO
