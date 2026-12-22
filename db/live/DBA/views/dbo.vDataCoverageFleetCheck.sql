CREATE VIEW dbo.vDataCoverageFleetCheck      -- VehicleAssetInfo / TrailerAssetInfo vs TMT vs what actually reports
AS
SELECT S.Kind, S.UnitKey, S.InAssetList, S.AssetActive, S.TMTNumber, S.TMTType, S.TMTStatus, S.FirstSeen, S.LastSeen,
       DATEDIFF(day, S.LastSeen, CAST(GETDATE() AS date)) AS DaysSinceSeen,
       S.AnnualDueDate, S.WorstDuePct, S.WorstPM, S.OpenWorkOrders,
       CAST(CASE WHEN S.AssetActive = 1 AND S.TMTStatus IS NOT NULL AND S.TMTStatus <> 'ACTIVE' THEN 'Active here, ' + S.TMTStatus + ' in TMT'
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
