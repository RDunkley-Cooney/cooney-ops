CREATE VIEW dbo.vPSDriverLog
AS
WITH Latest AS (     -- newest event per change: an Add can later be deleted or made inactive
    SELECT S.*,
           ROW_NUMBER() OVER (PARTITION BY S.RecordKind, S.ChangeID
                              ORDER BY COALESCE(S.UpdatedAtUTC, S.EventTimeUTC) DESC, S.PSDutyStatusID DESC) AS rn
    FROM dbo.PSDutyStatus AS S
    WHERE S.RecordKind IN ('Status', 'PcYm') AND S.ChangeID IS NOT NULL
),
Live AS (
    SELECT L.*
    FROM Latest AS L
    WHERE L.rn = 1
      AND L.[Action] = 'Add'
      AND ISNULL(L.RecordStatus, 'Active') = 'Active'
      -- replaced by an edit that is still live
      AND NOT EXISTS (SELECT 1 FROM Latest AS E
                      WHERE E.rn = 1 AND E.[Action] = 'Add' AND ISNULL(E.RecordStatus, 'Active') = 'Active'
                        AND E.OriginalChangeID = L.ChangeID AND E.RecordKind = L.RecordKind)
)
SELECT
    V.DriverUsername, V.DriverFirstName, V.DriverLastName, V.DriverID,
    V.RecordKind,                                   -- Status, or PcYm (personal conveyance / yard move marker)
    V.[Status],
    V.PcYmType,
    CAST(CASE WHEN V.RecordKind = 'PcYm' THEN
              CASE V.PcYmType WHEN 'StartPersonalConveyance' THEN 'Personal conveyance'
                              WHEN 'StartYardMove' THEN 'Yard move'
                              WHEN 'Clear' THEN 'PC / YM cleared' ELSE V.PcYmType END
         ELSE CASE V.[Status] WHEN 'On' THEN 'On duty' WHEN 'Off' THEN 'Off duty'
                              WHEN 'SleeperBerth' THEN 'Sleeper berth' ELSE V.[Status] END
         END AS varchar(30))                         AS StatusLabel,
    V.EffectiveAtUTC, V.EffectiveAtLocal,
    -- end: a duty status ends at the driver's next duty status change; a personal
    -- conveyance / yard move ends at the next PC / YM change (usually its Clear).
    -- A Clear is a moment, not a period: no end, no duration. (2026-11-04: PC / YM
    -- rows had no end, so the page showed "now".)
    CASE WHEN V.RecordKind = 'Status' OR ISNULL(V.PcYmType, '') <> 'Clear' THEN
         LEAD(V.EffectiveAtLocal) OVER (PARTITION BY V.DriverUsername, V.RecordKind ORDER BY V.EffectiveAtUTC, V.PSDutyStatusID)
    END                                              AS EndAtLocal,
    CASE WHEN V.RecordKind = 'Status' OR ISNULL(V.PcYmType, '') <> 'Clear' THEN
         DATEDIFF(second, V.EffectiveAtUTC,
                  ISNULL(LEAD(V.EffectiveAtUTC) OVER (PARTITION BY V.DriverUsername, V.RecordKind
                                                      ORDER BY V.EffectiveAtUTC, V.PSDutyStatusID),
                         SYSUTCDATETIME())) / 60
    END                                              AS DurationMinutes,   -- to now for the current one
    CAST(CASE WHEN LEAD(V.EffectiveAtUTC) OVER (PARTITION BY V.DriverUsername, V.RecordKind
                                               ORDER BY V.EffectiveAtUTC, V.PSDutyStatusID) IS NULL
                   AND (V.RecordKind = 'Status' OR ISNULL(V.PcYmType, '') <> 'Clear')
              THEN 1 ELSE 0 END AS bit)              AS IsCurrent,         -- 1 = still going (show "now")
    V.LogDate, V.PowerUnit, V.OdometerMiles,
    V.City, V.StateCode, V.Latitude, V.Longitude, V.LocationType,
    V.AnnotationCount,
    CAST(CASE WHEN V.OriginalChangeID IS NOT NULL THEN 1 ELSE 0 END AS bit) AS IsEdit,
    V.ChangeID, V.PSDutyStatusID
FROM Live AS V;
GO
