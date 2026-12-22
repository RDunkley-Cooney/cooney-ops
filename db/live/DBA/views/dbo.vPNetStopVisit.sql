CREATE VIEW dbo.vPNetStopVisit
AS
WITH E AS (
    SELECT StopNumber, LegNumber, [Order Number], VehicleNumber, DispatchID, StopID,
           EventType, EventReason, EventTimeLocal, Latitude, Longitude
    FROM dbo.vPNetDispatchEvent
    WHERE StopNumber IS NOT NULL AND EventType NOT IN ('trip-start', 'trip-end')
), P AS (
    SELECT StopNumber,
           MAX(LegNumber) AS LegNumber, MAX([Order Number]) AS [Order Number],
           MAX(VehicleNumber) AS VehicleNumber, MAX(DispatchID) AS DispatchID, MAX(StopID) AS StopID,
           MIN(CASE WHEN EventType = 'approaching-occurred' THEN EventTimeLocal END) AS PNApproaching,
           MIN(CASE WHEN EventType = 'arrived-occurred'     THEN EventTimeLocal END) AS PNArrived,
           MIN(CASE WHEN EventType = 'departed-occurred'    THEN EventTimeLocal END) AS PNDeparted,
           MAX(CASE WHEN EventType = 'arrived-late'  THEN 1 ELSE 0 END) AS PNArrivedLate,
           MAX(CASE WHEN EventType = 'departed-late' THEN 1 ELSE 0 END) AS PNDepartedLate,
           MAX(CASE WHEN EventType = 'arrived-occurred' THEN Latitude END)  AS PNLat,
           MAX(CASE WHEN EventType = 'arrived-occurred' THEN Longitude END) AS PNLong
    FROM E
    GROUP BY StopNumber
)
SELECT P.StopNumber AS [Stop Number], P.LegNumber AS [Leg Number],
       COALESCE(S.[Order Number], T.[Order Number], P.[Order Number]) AS [Order Number],
       P.VehicleNumber AS [Tractor], P.DispatchID AS [PN Dispatch ID], P.StopID AS [PN Stop Seq],
       CASE WHEN S.[Stop Number] IS NOT NULL THEN 'OrderStops'
            WHEN T.[Stop Number] IS NOT NULL THEN 'TrailerEvents' END AS [Stop Source],
       COALESCE(S.[Stop Type], T.[Action]) AS [Stop Type],
       COALESCE(S.[Event], T.[Event]) AS [Event],
       COALESCE(S.[Company ID], T.[Company ID]) AS [Company ID],
       COALESCE(S.[Company], T.[Company]) AS [Company],
       S.[Appt Earliest], S.[Appt Latest],
       P.PNApproaching AS [PN Approaching], P.PNArrived AS [PN Arrived], P.PNDeparted AS [PN Departed],
       (SELECT TOP 1 E2.EventReason FROM E AS E2 WHERE E2.StopNumber = P.StopNumber AND E2.EventType = 'arrived-occurred'
        ORDER BY E2.EventTimeLocal) AS [PN Arrived How],
       (SELECT TOP 1 E2.EventReason FROM E AS E2 WHERE E2.StopNumber = P.StopNumber AND E2.EventType = 'departed-occurred'
        ORDER BY E2.EventTimeLocal) AS [PN Departed How],
       CAST(P.PNArrivedLate AS bit) AS [PN Arrived Late], CAST(P.PNDepartedLate AS bit) AS [PN Departed Late],
       DATEDIFF(minute, P.PNArrived, P.PNDeparted) AS [PN Minutes On Site],
       CASE WHEN S.[Appt Latest] IS NOT NULL AND P.PNArrived IS NOT NULL
            THEN DATEDIFF(minute, S.[Appt Latest], P.PNArrived) END AS [PN Minutes Late],
       COALESCE(S.[Stop Status], T.[Stop Status]) AS [TMW Stop Status],
       COALESCE(S.[Arrival], T.[Arrival]) AS [TMW Arrival],
       COALESCE(S.[Departure], T.[Departure]) AS [TMW Departure],
       S.[Minutes Late] AS [TMW Minutes Late], S.[Minutes On Site] AS [TMW Minutes On Site],
       DATEDIFF(minute, P.PNArrived, COALESCE(S.[Arrival], T.[Arrival])) AS [Arrival Diff Min],
       DATEDIFF(minute, P.PNDeparted, COALESCE(S.[Departure], T.[Departure])) AS [Departure Diff Min],
       P.PNLat AS [PN Lat], P.PNLong AS [PN Long]
FROM P
LEFT JOIN dbo.OrderStops AS S ON S.[Stop Number] = P.StopNumber
OUTER APPLY (SELECT TOP 1 * FROM dbo.OrderTrailerEvents AS T0
             WHERE T0.[Stop Number] = P.StopNumber AND S.[Stop Number] IS NULL) AS T;
GO
