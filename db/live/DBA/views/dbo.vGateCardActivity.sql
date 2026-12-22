CREATE VIEW dbo.vGateCardActivity
AS
SELECT C.GateCardEventID, C.Gate_Location, C.EventDateTime, CAST(C.EventDateTime AS date) AS EventDate,
       C.Direction, C.EventType, C.Granted, C.CardName, C.Credential, C.DriverID, M.MatchMethod AS DriverMatch,
       C.Truck, C.Trailer, C.MatchMethod AS TruckMatch, C.MatchGapMin, C.Reader, C.Operator, C.GateDataID,
       C.SourceFile, C.Date_Log
FROM dbo.GateCardEvent AS C
LEFT JOIN dbo.GateCardholderMap AS M ON M.CardName = C.CardName;
GO
