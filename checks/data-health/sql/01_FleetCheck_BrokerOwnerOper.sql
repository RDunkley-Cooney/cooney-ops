/*
    Data Health check FLEET_LIST: stop flagging broker trucks for "Active here, OWNER OPER in TMT" (2026-12-22).
    Run on CnySQL1 / DBA. One script, safe to re-run.

    OWNER OPER is TMT's normal status for a broker's truck, so it now counts as a match when the truck is
    Owned = Broker in dbo.VehicleAssetInfo (Lists > Vehicles). Still flagged: OWNER OPER on a Company truck or one
    with no owner set, every other TMT status, and broker trucks with no data for 30+ days (that test was hidden
    behind the OWNER OPER message before).

    ALTER VIEW, not DROP + CREATE, so the view keeps the grants it has. The text is db/live's plus the one exception.
    It then re-runs the one check, which closes the items that no longer apply.
*/
USE [DBA];
GO
ALTER VIEW dbo.vDataCoverageFleetCheck      -- VehicleAssetInfo / TrailerAssetInfo vs TMT vs what actually reports
AS
SELECT S.Kind, S.UnitKey, S.InAssetList, S.AssetActive, S.TMTNumber, S.TMTType, S.TMTStatus, S.FirstSeen, S.LastSeen,
       DATEDIFF(day, S.LastSeen, CAST(GETDATE() AS date)) AS DaysSinceSeen,
       S.AnnualDueDate, S.WorstDuePct, S.WorstPM, S.OpenWorkOrders,
       CAST(CASE WHEN S.AssetActive = 1 AND S.TMTStatus IS NOT NULL AND S.TMTStatus <> 'ACTIVE'
                      AND NOT (S.TMTStatus = 'OWNER OPER' AND S.Kind = 'Truck'        -- a broker truck's normal TMT status
                               AND EXISTS (SELECT 1 FROM dbo.VehicleAssetInfo V
                                           WHERE UPPER(LTRIM(RTRIM(V.Number))) = S.UnitKey AND V.Owned = 'Broker'))
                                                                              THEN 'Active here, ' + S.TMTStatus + ' in TMT'
                 WHEN S.AssetActive = 1 AND S.TMTStatus IS NULL               THEN 'Active here, not in TMT'
                 WHEN S.AssetActive = 0 AND S.InAssetList = 1 AND S.LastSeen >= DATEADD(day, -14, CAST(GETDATE() AS date))
                                                                              THEN 'Inactive, still reporting'
                 WHEN S.AssetActive = 1 AND S.LastSeen IS NULL                THEN 'Active, no data in the window'
                 WHEN S.AssetActive = 1 AND S.LastSeen < DATEADD(day, -30, CAST(GETDATE() AS date)) THEN 'Active, nothing for 30+ days'
                 WHEN S.AssetActive = 0 THEN 'Inactive'
                 ELSE 'OK' END AS varchar(60)) AS Result,
       S.RefreshedAt
FROM dbo.DataCoverageUnitStatus S;
GO

EXEC dbo.usp_DataHealthRun @CheckID = 'FLEET_LIST';
GO

-- Check: no broker truck should be listed as 'Active here, OWNER OPER in TMT'
SELECT E.ItemType, E.ItemID, E.ItemDate, E.Message, V.Owned
FROM dbo.DataHealthException E
LEFT JOIN dbo.VehicleAssetInfo V ON E.ItemType = 'Truck' AND UPPER(LTRIM(RTRIM(V.Number))) = E.ItemID
WHERE E.CheckID = 'FLEET_LIST' AND E.IsOpen = 1
ORDER BY E.Message, E.ItemID;
GO
