/*
    06_PNetDispatchEvent_Stops_View.sql   (2026-11-17)   Run on CnySQL1 in DBA as an admin, after 04. Safe to re-run.

    Found on the first live load:
      - Cooney's dispatch packets carry <stopid> and <s_udata> beside <e_detail> (PeopleNet's document puts them
        inside), so the first loader left StopID / StopUserData blank. The new loader reads them; this script
        fills the rows already loaded, from the raw packets.
      - DispatchUserData (d_udata) = the TMW leg number (matched OrderLegs.[Leg Number]).
      - StopUserData (s_udata) = the TMW stop number (stops.stp_number), checked below.
      - px_fuel -0.125 = no reading: blanked.

      vPNetDispatchEvent   the events with Eastern time first, the TMW leg / stop numbers as int, and the
                           order, driver and tractor from dbo.OrderLegs
*/
USE [DBA];
GO

-- 1. Stop id / stop data for the rows already loaded, from the raw packets
;WITH R AS (
    SELECT P.PacketID,
           CAST(SUBSTRING(P.Payload, CHARINDEX(N'<pnet_dispatch_events', P.Payload), LEN(P.Payload)) AS xml) AS X
    FROM dbo.PNetOIRawPacket AS P
    WHERE P.Feed = 'dispatch_events' AND P.Payload LIKE N'%<dispatch_event_cl1>%'
      AND CHARINDEX(N'<pnet_dispatch_events', P.Payload) > 0
), E AS (
    SELECT DISTINCT
           N.value('(dispid)[1]', 'varchar(30)')                      AS DispatchID,
           N.value('(v_num)[1]', 'varchar(20)')                       AS VehicleNumber,
           CONVERT(datetime, N.value('(datetime)[1]', 'varchar(30)'), 101) AS EventTimeUTC,
           N.value('(e_detail/e_type)[1]', 'varchar(30)')             AS EventType,
           COALESCE(N.value('(stopid)[1]', 'int'), N.value('(e_detail/stopid)[1]', 'int')) AS StopID,
           COALESCE(N.value('(s_udata)[1]', 'nvarchar(200)'), N.value('(e_detail/s_udata)[1]', 'nvarchar(200)')) AS StopUserData
    FROM R CROSS APPLY R.X.nodes('//dispatch_event_cl1') AS A(N)
)
UPDATE D
SET D.StopID = E.StopID, D.StopUserData = E.StopUserData
FROM dbo.PNetDispatchEvent AS D
JOIN E ON E.DispatchID = D.DispatchID AND E.EventTimeUTC = D.EventTimeUTC
      AND ISNULL(E.EventType, '') = ISNULL(D.EventType, '') AND ISNULL(E.VehicleNumber, '') = ISNULL(D.VehicleNumber, '')
WHERE D.StopID IS NULL AND D.StopUserData IS NULL;
PRINT CAST(@@ROWCOUNT AS varchar(10)) + ' event(s) given their stop.';

UPDATE dbo.PNetDispatchEvent SET PXFuelGallons = NULL WHERE PXFuelGallons < 0;
GO

-- 2. View: Eastern time first, TMW numbers, and the order / driver / tractor from OrderLegs
IF OBJECT_ID('dbo.vPNetDispatchEvent', 'V') IS NOT NULL DROP VIEW dbo.vPNetDispatchEvent;
GO
CREATE VIEW dbo.vPNetDispatchEvent
AS
SELECT E.DispatchEventID, E.EventTimeLocal, E.VehicleNumber, E.EventType, E.EventReason, E.IsLate,
       E.DispatchID, E.StopID,
       CASE WHEN E.DispatchUserData NOT LIKE '%[^0-9]%' AND LEN(E.DispatchUserData) BETWEEN 1 AND 9
            THEN CAST(E.DispatchUserData AS int) END AS LegNumber,
       CASE WHEN E.StopUserData NOT LIKE '%[^0-9]%' AND LEN(E.StopUserData) BETWEEN 1 AND 9
            THEN CAST(E.StopUserData AS int) END AS StopNumber,
       L.[Order Number], L.[Move Number],
       E.Latitude, E.Longitude, E.OdometerMiles, E.PXFuelGallons, E.ECMMiles,
       E.EventTimeUTC, E.DispatchUserData, E.StopUserData, E.PacketID, E.LoadedAt
FROM dbo.PNetDispatchEvent AS E
LEFT JOIN dbo.OrderLegs AS L
       ON L.[Leg Number] = CASE WHEN E.DispatchUserData NOT LIKE '%[^0-9]%' AND LEN(E.DispatchUserData) BETWEEN 1 AND 9
                                THEN CAST(E.DispatchUserData AS int) END;
GO
GRANT SELECT ON dbo.vPNetDispatchEvent TO [import_svc];
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.vPNetDispatchEvent TO [report_ro];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
    EXEC (N'GRANT SELECT ON dbo.vPNetDispatchEvent TO [reporting_svc];');
GO

-- 3. Check: are the stop numbers TMW stops on those legs? (expect LegMatches = Stops)
SELECT COUNT(*) AS Stops, SUM(CASE WHEN Q.lgh_number = V.LegNumber THEN 1 ELSE 0 END) AS LegMatches
FROM (SELECT DISTINCT StopNumber, LegNumber FROM dbo.vPNetDispatchEvent WHERE StopNumber IS NOT NULL) AS V
LEFT JOIN OPENQUERY(SRVSQL_Reporting,
    'SELECT stp_number, lgh_number FROM [Transit_Live].[dbo].[stops] WHERE stp_arrivaldate >= DATEADD(day, -30, GETDATE())') AS Q
       ON Q.stp_number = V.StopNumber;

SELECT TOP 30 * FROM dbo.vPNetDispatchEvent ORDER BY EventTimeLocal DESC;
GO
