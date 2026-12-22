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
