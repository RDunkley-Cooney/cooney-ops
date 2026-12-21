CREATE VIEW dbo.vDataCoverageIdCheck         -- one ID, which systems know it
AS
WITH Dr AS (
    SELECT DriverID,
           MAX(CAST(Legs AS tinyint)) AS LegsInWindow,
           MAX(CASE WHEN PSGps = 1 OR Duty = 1 OR Login = 1 OR Inspection = 1 OR DailyTime = 1 OR Violation = 1 THEN 1 ELSE 0 END) AS InPS,
           MAX(CASE WHEN PNetGps = 1 OR PerformX = 1 THEN 1 ELSE 0 END) AS InPNet,
           MAX(CAST(SpeedGauge AS tinyint)) AS InSpeedGauge,
           MIN(CovDate) AS FirstSeen, MAX(CovDate) AS LastSeen
    FROM dbo.DataCoverageDriverDay GROUP BY DriverID
), Un AS (
    SELECT UnitKey,
           MAX(CAST(Legs AS tinyint)) AS LegsInWindow,
           MAX(CASE WHEN PSGps = 1 OR Duty = 1 OR Login = 1 OR Inspection = 1 THEN 1 ELSE 0 END) AS InPS,
           MAX(CASE WHEN PNetGps = 1 OR PerformX = 1 OR Dispatch = 1 OR Alarm = 1 THEN 1 ELSE 0 END) AS InPNet,
           MAX(CAST(SpeedGauge AS tinyint)) AS InSpeedGauge,
           MIN(CASE WHEN (Legs | PSGps | PNetGps | PerformX | Inspection | SpeedGauge | Dispatch | Fuel | Gate | Duty | Login | Alarm | Wash | TmtMeter) = 1 THEN CovDate END) AS FirstSeen,
           MAX(CASE WHEN (Legs | PSGps | PNetGps | PerformX | Inspection | SpeedGauge | Dispatch | Fuel | Gate | Duty | Login | Alarm | Wash | TmtMeter) = 1 THEN CovDate END) AS LastSeen
    FROM dbo.DataCoverageUnitDay GROUP BY UnitKey
), Tr AS (
    SELECT TrailerKey,
           MAX(CASE WHEN Legs = 1 OR TrailerEvents = 1 THEN 1 ELSE 0 END) AS LegsInWindow,
           MAX(CASE WHEN PSGps = 1 OR Inspection = 1 THEN 1 ELSE 0 END) AS InPS,
           MIN(CASE WHEN (Legs | TrailerEvents | PSGps | Inspection | Wash | Gate) = 1 THEN CovDate END) AS FirstSeen,
           MAX(CASE WHEN (Legs | TrailerEvents | PSGps | Inspection | Wash | Gate) = 1 THEN CovDate END) AS LastSeen
    FROM dbo.DataCoverageTrailerDay GROUP BY TrailerKey
), DrX AS (
    SELECT Dr.*, LT.LastLeg AS LastTMWLeg, DS.DriverType, DS.BrokerUnit, ISNULL(CAST(DS.ICDriver AS int), 0) AS ICDriver,
           DS.LastDay, DS.LeftBecause, ISNULL(CAST(DS.InAssetList AS int), 0) AS InAssetByEmp,
           CASE WHEN LT.LastLeg IS NOT NULL THEN 1 ELSE 0 END AS InTMW,
           CASE WHEN EXISTS (SELECT 1 FROM dbo.PayrollEmployeeXref X WHERE UPPER(LTRIM(RTRIM(X.TMWDriverID))) = Dr.DriverID) THEN 1 ELSE 0 END AS InPayroll,
           CASE WHEN DS.InAssetList = 1 OR EXISTS (SELECT 1 FROM dbo.DriverAssetInfo A
                             WHERE UPPER(LTRIM(RTRIM(CAST(A.ID AS varchar(30))))) = Dr.DriverID
                                OR UPPER(LTRIM(RTRIM(CAST(A.PNetDriverID AS varchar(30))))) = Dr.DriverID) THEN 1 ELSE 0 END AS InDriverAssetInfo,
           -- the TMW ID is on the row in ID or in the PeopleNet ID column (ID holds "Yes" for most drivers)
           CASE WHEN EXISTS (SELECT 1 FROM dbo.DriverAssetInfo A
                             WHERE UPPER(LTRIM(RTRIM(CAST(A.ID AS varchar(30))))) = Dr.DriverID
                                OR UPPER(LTRIM(RTRIM(CAST(A.PNetDriverID AS varchar(30))))) = Dr.DriverID) THEN 1 ELSE 0 END AS IDInAssetList,
           CASE WHEN EXISTS (SELECT 1 FROM dbo.ServiceDriverMap M WHERE UPPER(LTRIM(RTRIM(M.TMWDriverID))) = Dr.DriverID) THEN 1 ELSE 0 END AS InServiceMap
    FROM Dr
    LEFT JOIN dbo.DataCoverageDriverStatus DS ON DS.DriverID = Dr.DriverID
    OUTER APPLY (SELECT MAX(L.[Leg Start]) AS LastLeg FROM dbo.OrderLegs L WHERE L.[Driver ID] = Dr.DriverID) LT
), UnX AS (
    SELECT Un.*, LT.LastLeg AS LastTMWLeg, CASE WHEN LT.LastLeg IS NOT NULL THEN 1 ELSE 0 END AS InTMW
    FROM Un
    OUTER APPLY (SELECT MAX(L.[Leg Start]) AS LastLeg FROM dbo.OrderLegs L
                 WHERE L.[Tractor] = Un.UnitKey OR L.[Tractor] = Un.UnitKey + 'T') LT
), TrX AS (
    SELECT Tr.*, CASE WHEN ISNULL(L1.LastLeg, '19000101') >= ISNULL(L2.LastEvt, '19000101') THEN L1.LastLeg ELSE L2.LastEvt END AS LastTMWLeg,
           CASE WHEN L1.LastLeg IS NOT NULL OR L2.LastEvt IS NOT NULL THEN 1 ELSE 0 END AS InTMW
    FROM Tr
    OUTER APPLY (SELECT MAX(L.[Leg Start]) AS LastLeg FROM dbo.OrderLegs L WHERE L.[Trailer] = Tr.TrailerKey) L1
    OUTER APPLY (SELECT MAX(COALESCE(E.[Arrival], E.[Departure])) AS LastEvt FROM dbo.OrderTrailerEvents E WHERE E.[Trailer] = Tr.TrailerKey) L2
)
SELECT CAST('Driver' AS varchar(12)) AS Kind, D.DriverID AS ID,
       CAST(D.InTMW AS bit) AS InTMW, CAST(D.InPS AS bit) AS InPlatformScience, CAST(D.InPNet AS bit) AS InPeopleNet,
       CAST(D.InSpeedGauge AS bit) AS InSpeedGauge,
       CAST(D.InPayroll AS bit) AS InPayroll, CAST(D.InDriverAssetInfo AS bit) AS InAssetList, CAST(D.InServiceMap AS bit) AS InServiceMap,
       CAST(NULL AS bit) AS InTMT, D.FirstSeen, D.LastSeen,
       CAST(CASE WHEN D.LastDay IS NOT NULL AND D.LastSeen > D.LastDay
                 THEN 'Activity after last day (' + CONVERT(varchar(10), D.LastDay, 120) + ')'          -- left, but data under his ID
                 WHEN D.LastDay IS NOT NULL AND D.LastDay < CAST(GETDATE() AS date)
                 THEN 'OK'                                                                              -- has left, nothing after: no ID housekeeping
                 WHEN D.InTMW = 0 AND (D.InPS = 1 OR D.InPNet = 1)          THEN 'ELD / GPS only: not a TMW driver ID'
                 WHEN D.LegsInWindow = 0 AND (D.InPS = 1 OR D.InPNet = 1)   THEN 'ELD / GPS activity, no TMW legs in the window'
                 WHEN D.LegsInWindow = 1 AND D.InPS = 0 AND D.InPNet = 0    THEN 'TMW only: never on an ELD under this ID'
                 WHEN D.InPayroll = 0 AND D.InServiceMap = 0 AND D.ICDriver = 0 THEN 'Not in payroll, service map or a broker truck'
                 WHEN D.InDriverAssetInfo = 0                               THEN 'Not in DriverAssetInfo'
                 WHEN D.IDInAssetList = 0 AND D.InTMW = 1                   THEN 'TMW ID missing on DriverAssetInfo'   -- neither ID nor PeopleNet ID
                 ELSE 'OK' END AS varchar(60)) AS Result,
       CAST(D.LegsInWindow AS bit) AS LegsInWindow, CAST(D.LastTMWLeg AS date) AS LastTMWLeg,
       CAST(D.ICDriver AS bit) AS ICDriver, D.BrokerUnit, D.DriverType, D.LastDay, D.LeftBecause
FROM DrX D
UNION ALL
SELECT 'Truck', U.UnitKey,
       CAST(U.InTMW AS bit), CAST(U.InPS AS bit), CAST(U.InPNet AS bit), CAST(U.InSpeedGauge AS bit),
       NULL, ISNULL(S.InAssetList, 0), NULL, CAST(CASE WHEN S.TMTStatus IS NOT NULL THEN 1 ELSE 0 END AS bit), U.FirstSeen, U.LastSeen,
       CAST(CASE WHEN U.LastSeen IS NULL                                    THEN 'Fleet list only: no data'
                 WHEN S.TMTStatus IS NULL                                  THEN 'Not in TMT'
                 WHEN U.InTMW = 0 AND (U.InPS = 1 OR U.InPNet = 1)         THEN 'Telematics only: never on a TMW leg'
                 WHEN U.LegsInWindow = 0 AND (U.InPS = 1 OR U.InPNet = 1)  THEN 'Telematics activity, no TMW legs in the window'
                 WHEN U.LegsInWindow = 1 AND U.InPS = 0 AND U.InPNet = 0   THEN 'TMW only: no Platform Science or PeopleNet data'
                 ELSE 'OK' END AS varchar(60)),
       CAST(U.LegsInWindow AS bit), CAST(U.LastTMWLeg AS date), NULL, NULL, NULL, NULL, NULL
FROM UnX U
LEFT JOIN dbo.DataCoverageUnitStatus S ON S.Kind = 'Truck' AND S.UnitKey = U.UnitKey
UNION ALL
SELECT 'Trailer', T.TrailerKey, CAST(T.InTMW AS bit), CAST(T.InPS AS bit), NULL, NULL,
       NULL, ISNULL(S.InAssetList, 0), NULL, CAST(CASE WHEN S.TMTStatus IS NOT NULL THEN 1 ELSE 0 END AS bit), T.FirstSeen, T.LastSeen,
       CAST(CASE WHEN T.LastSeen IS NULL               THEN 'Fleet list only: no data'
                 WHEN S.TMTStatus IS NULL             THEN 'Not in TMT'
                 ELSE 'OK' END AS varchar(60)),
       CAST(T.LegsInWindow AS bit), CAST(T.LastTMWLeg AS date), NULL, NULL, NULL, NULL, NULL
FROM TrX T
LEFT JOIN dbo.DataCoverageUnitStatus S ON S.Kind = 'Trailer' AND S.UnitKey = T.TrailerKey;
GO
