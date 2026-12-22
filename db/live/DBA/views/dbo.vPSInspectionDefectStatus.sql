CREATE VIEW dbo.vPSInspectionDefectStatus
AS
WITH DefRows AS (
    SELECT D.InspectionID, D.DefectID, D.OriginalInspectionID, D.ComponentName, D.Description,
           D.Comment, D.Status, D.Active, D.IsMajor, D.FoundAtLocal,
           D.AckIsRepaired, D.AckFirstName, D.AckLastName,
           I.EquipmentID, I.EquipmentType, I.TMTUnitNumber, I.AssetNumber, I.UnitSource, I.UnitMatch,
           I.InspectionEndUTC, I.InspectionEndLocal, I.InspectionDate,
           I.InspectionMoment, I.InspectedByFirstName AS DriverFirstName, I.InspectedByLastName AS DriverLastName,   -- driver, else inspector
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
RepairStats AS (
    -- repaired updates, and how many were followed by an active listing (not accepted)
    -- (flag worked out per row first: SQL Server can't SUM over EXISTS, Msg 130)
    SELECT RF.DefectID, MAX(RF.RepairUpdatedAtLocal) AS LastRepairedLocal, SUM(RF.NotAccepted) AS RepairsNotConfirmed
    FROM (
        SELECT R.DefectID, R.RepairUpdatedAtLocal,
               CASE WHEN EXISTS (SELECT 1 FROM DefRows X
                                 WHERE X.DefectID = R.DefectID AND X.InspectionEndUTC > R.RepairUpdatedAtUTC
                                   AND ISNULL(X.Active, 1) = 1 AND ISNULL(X.AckIsRepaired, 0) = 0)
                    THEN 1 ELSE 0 END AS NotAccepted
        FROM dbo.PSInspectionRepairEvent R
        WHERE COALESCE(R.RepairStatus, R.DefectStatus) = 'repaired'
    ) RF
    GROUP BY RF.DefectID
),
Keys AS (
    SELECT DefectID FROM dbo.PSInspectionDefect
    UNION
    SELECT DefectID FROM dbo.PSInspectionRepairEvent
),
Base AS (
    SELECT
        K.DefectID, F.InspectionID AS F_InspectionID, F.InspectionEndLocal AS F_EndLocal, F.InspectionDate AS F_Date,
        F.InspectionMoment AS F_Moment, F.DriverFirstName AS F_First, F.DriverLastName AS F_Last,
        F.Comment AS F_Comment, F.Status AS F_Status, F.ComponentName AS F_Component, F.Description AS F_Desc,
        F.IsMajor AS F_Major, F.EquipmentType AS F_Type, F.SeenOn,
        (SELECT MIN(X.FoundAtLocal) FROM DefRows X WHERE X.DefectID = K.DefectID) AS FoundAtLocal,
        L.InspectionID AS L_InspectionID, L.InspectionEndUTC AS L_EndUTC, L.InspectionEndLocal AS L_EndLocal,
        L.DriverFirstName AS L_First, L.DriverLastName AS L_Last, L.Comment AS L_Comment, L.Status AS L_Status,
        L.Active AS L_Active, L.IsMajor AS L_Major, L.AckIsRepaired AS L_Ack, L.AckFirstName AS L_AckFirst,
        L.AckLastName AS L_AckLast, L.EquipmentID AS L_Equip, L.EquipmentType AS L_Type,
        L.TMTUnitNumber AS L_Tmt, L.AssetNumber AS L_Asset, L.UnitSource AS L_Src, L.UnitMatch AS L_Match,
        LR.DefectID AS LR_DefectID, LR.InspectionID AS LR_InspectionID, LR.EquipmentID AS LR_Equip,
        LR.ComponentName AS LR_Component, LR.DefectName AS LR_Name, LR.IsMajor AS LR_Major,
        LR.RepairStatus AS LR_RepairStatus, LR.DefectStatus AS LR_DefectStatus,
        LR.RepairUpdatedAtUTC AS LR_UTC, LR.RepairUpdatedAtLocal AS LR_Local, LR.UserName AS LR_User,
        LR.UserRole AS LR_Role, LR.RepairComment AS LR_Comment, LR.RepairOrder AS LR_Order, LR.RepairEvents,
        LR.TMTUnitNumber AS LR_Tmt, LR.AssetNumber AS LR_Asset, LR.UnitSource AS LR_Src, LR.UnitMatch AS LR_Match,
        RS.LastRepairedLocal, RS.RepairsNotConfirmed
    FROM Keys K
    LEFT JOIN DefRows F     ON F.DefectID = K.DefectID AND F.FirstRn = 1
    LEFT JOIN DefRows L     ON L.DefectID = K.DefectID AND L.LastRn = 1
    LEFT JOIN LastRepair LR ON LR.DefectID = K.DefectID AND LR.rn = 1
    LEFT JOIN RepairStats RS ON RS.DefectID = K.DefectID
)
SELECT
    B.DefectID,
    COALESCE(B.F_InspectionID, B.LR_InspectionID)       AS FirstInspectionID,
    B.F_EndLocal                                        AS FirstSeenLocal,       -- first inspection WE have
    B.F_Date                                            AS FirstSeenDate,
    B.FoundAtLocal,                                                              -- really first found (Platform Science)
    B.F_Moment                                          AS FirstInspectionMoment,
    B.F_First                                           AS ReportedByFirstName,
    B.F_Last                                            AS ReportedByLastName,
    B.L_InspectionID                                    AS LastInspectionID,
    B.L_EndLocal                                        AS LastSeenLocal,
    B.L_First                                           AS LastSeenByFirstName,
    B.L_Last                                            AS LastSeenByLastName,
    B.L_Comment                                         AS LastInspectionComment,
    ISNULL(B.SeenOn, 0)                                 AS SeenOnInspections,
    COALESCE(B.L_Equip, B.LR_Equip)                     AS EquipmentID,
    COALESCE(B.L_Type, B.F_Type)                        AS EquipmentType,
    COALESCE(B.L_Tmt, B.LR_Tmt)                         AS TMTUnitNumber,        -- join to PMDue / AnnualSafety / OpenWorkOrders [Unit]
    COALESCE(B.L_Asset, B.LR_Asset)                     AS AssetNumber,          -- VehicleAssetInfo / TrailerAssetInfo [Number]
    COALESCE(B.L_Src, B.LR_Src)                         AS UnitSource,
    COALESCE(B.L_Match, B.LR_Match)                     AS UnitMatch,
    COALESCE(B.F_Component, B.LR_Component)             AS ComponentName,
    COALESCE(B.F_Desc, B.LR_Name)                       AS DefectDescription,
    COALESCE(B.L_Major, B.F_Major, B.LR_Major)          AS IsMajor,
    B.F_Comment                                         AS InspectorComment,
    B.F_Status                                          AS StatusAtFirstInspection,
    B.L_Status                                          AS StatusAtLastInspection,
    CS.CurrentStatus,                                                            -- raw: newer of repair update / last inspection
    CS.StatusSource,                                                             -- 'Repair' or 'Inspection'
    ST.Stage,
    CASE WHEN ST.Stage IN ('Open', 'Updated', 'Awaiting driver') THEN 1 ELSE 0 END AS IsOpen,
    CF.ConfirmedHow,
    CF.ConfirmedAtLocal,
    CF.ConfirmedOnMoment,
    CF.ConfirmedByFirstName,
    CF.ConfirmedByLastName,
    ISNULL(B.RepairsNotConfirmed, 0)                    AS RepairsNotConfirmed,
    B.LastRepairedLocal,
    DATEDIFF(day, COALESCE(B.FoundAtLocal, B.F_EndLocal), COALESCE(CF.ConfirmedAtLocal, GETDATE())) AS DaysOpen,
    DATEDIFF(day, B.F_EndLocal, GETDATE())              AS DaysSinceFirstSeen,
    B.LR_Local                                          AS LastRepairUpdateLocal,
    B.LR_User                                           AS LastRepairUpdateBy,
    B.LR_Role                                           AS LastRepairUpdateRole,
    B.LR_Comment                                        AS LastRepairComment,
    B.LR_Order                                          AS LastRepairOrder,
    ISNULL(B.RepairEvents, 0)                           AS RepairEvents,
    CASE WHEN B.F_InspectionID IS NULL THEN 0 ELSE 1 END AS InspectionReceived
FROM Base B
CROSS APPLY (
    SELECT
        CASE WHEN B.LR_DefectID IS NOT NULL
                  AND (B.L_InspectionID IS NULL OR B.LR_UTC IS NULL OR B.LR_UTC >= B.L_EndUTC)
             THEN COALESCE(B.LR_RepairStatus, B.LR_DefectStatus)
             ELSE B.L_Status END AS CurrentStatus,
        CASE WHEN B.LR_DefectID IS NOT NULL
                  AND (B.L_InspectionID IS NULL OR B.LR_UTC IS NULL OR B.LR_UTC >= B.L_EndUTC)
             THEN 'Repair' ELSE 'Inspection' END AS StatusSource
) CS
OUTER APPLY (
    -- the unit's next inspection after the last one that listed the defect (or after
    -- the repair, for a defect known only from repair events). By definition it
    -- doesn't list the defect, so Platform Science has dropped it.
    SELECT TOP 1 N.InspectionEndLocal, N.InspectionStartLocal, N.InspectionMoment, N.InspectedByFirstName AS DriverFirstName, N.InspectedByLastName AS DriverLastName
    FROM dbo.PSInspection N
    WHERE N.EquipmentID = COALESCE(B.L_Equip, B.LR_Equip)
      AND (B.L_Type IS NULL OR N.EquipmentType = B.L_Type)
      AND N.InspectionEndUTC > COALESCE(B.L_EndUTC, B.LR_UTC)
    ORDER BY N.InspectionEndUTC
) NX
CROSS APPLY (
    SELECT
        CASE WHEN B.L_Ack = 1    THEN 'Driver'
             WHEN B.L_Active = 0 THEN 'Inactive'
             WHEN NX.InspectionEndLocal IS NOT NULL THEN 'Not listed' END AS ConfirmedHow,
        -- Not listed: the start of that inspection, when the driver acknowledged the repair
        -- (478 gasket: Platform Science shows 15:56, the post-trip started 15:56 and ended 15:57)
        CASE WHEN B.L_Ack = 1 OR B.L_Active = 0 THEN B.L_EndLocal
             ELSE COALESCE(NX.InspectionStartLocal, NX.InspectionEndLocal) END AS ConfirmedAtLocal,
        CASE WHEN B.L_Ack = 1 OR B.L_Active = 0 THEN NULL ELSE NX.InspectionMoment END AS ConfirmedOnMoment,
        CASE WHEN B.L_Ack = 1 THEN B.L_AckFirst WHEN B.L_Active = 0 THEN B.L_First ELSE NX.DriverFirstName END AS ConfirmedByFirstName,
        CASE WHEN B.L_Ack = 1 THEN B.L_AckLast  WHEN B.L_Active = 0 THEN B.L_Last  ELSE NX.DriverLastName  END AS ConfirmedByLastName
) CF
CROSS APPLY (
    SELECT CASE
        WHEN CS.CurrentStatus = 'wontRepair' THEN 'Closed'
        WHEN CF.ConfirmedHow = 'Driver' THEN 'Repaired'
        WHEN CF.ConfirmedHow IS NOT NULL                         -- inactive / dropped
             THEN CASE WHEN CS.CurrentStatus = 'repaired' OR B.LastRepairedLocal IS NOT NULL
                       THEN 'Repaired' ELSE 'Closed' END
        WHEN CS.CurrentStatus = 'repaired' THEN 'Awaiting driver'
        WHEN CS.CurrentStatus IN ('assetInTransit', 'maintenanceScheduled',
                                  'maintenanceInProgress', 'waitingForParts') THEN 'Updated'
        ELSE 'Open' END AS Stage
) ST;
GO
