CREATE VIEW dbo.vServiceDriverShiftGPS
AS
WITH K AS (
    SELECT S.ShiftID, S.InvoiceNumber, S.WorkDate, S.DriverName, S.ShiftStart, S.ShiftEnd, M.PNetDriverID AS DriverKey
    FROM dbo.ServiceDriverShift AS S
    JOIN dbo.ServiceDriverMap AS M ON M.Vendor = S.Vendor AND M.DriverName = S.DriverName
    WHERE M.PNetDriverID IS NOT NULL AND M.PNetDriverID <> ''
    UNION ALL
    SELECT S.ShiftID, S.InvoiceNumber, S.WorkDate, S.DriverName, S.ShiftStart, S.ShiftEnd, M.TMWDriverID
    FROM dbo.ServiceDriverShift AS S
    JOIN dbo.ServiceDriverMap AS M ON M.Vendor = S.Vendor AND M.DriverName = S.DriverName
    WHERE (M.PNetDriverID IS NULL OR M.PNetDriverID = '') AND M.TMWDriverID IS NOT NULL AND M.TMWDriverID <> ''
),
G0 AS (
    SELECT K.*, P.GPSDateTime, P.VehicleNumber, P.GPSSpeed, P.ECMSpeed, P.Ignition, P.Heading, P.Location, P.Latitude, P.Longitude,
           P.GPSOdometer, P.ECMOdometer, P.Source, P.TrailerNumber, P.DutyStatus, P.RecordID,
           CASE WHEN RIGHT(P.VehicleNumber, 1) IN ('T', 't') THEN LEFT(P.VehicleNumber, LEN(P.VehicleNumber) - 1) ELSE P.VehicleNumber END AS VehN,
           CASE WHEN P.GPSSpeed > 0 AND LOWER(LTRIM(RTRIM(P.Ignition))) IN ('on', 'y', 'yes', '1') THEN 1 ELSE 0 END AS Mv
    FROM K
    JOIN dbo.vGPSPosition AS P
        ON  P.DriverIDAlpha = K.DriverKey
        AND P.GPSDateTime >= DATEADD(hour, -3, K.ShiftStart)
        AND P.GPSDateTime <  DATEADD(hour,  3, K.ShiftEnd)
),
G1 AS (
    SELECT G0.*,
           MAX(Mv) OVER (PARTITION BY ShiftID, VehN) AS VehMoves,
           MAX(Mv) OVER (PARTITION BY ShiftID)       AS ShiftMoves
    FROM G0
),
G AS (
    SELECT * FROM G1 WHERE NOT (VehMoves = 0 AND ShiftMoves = 1)   -- window functions only: one pass, no self-join
)
SELECT
    G.ShiftID, G.InvoiceNumber, G.WorkDate AS [Work Date], G.DriverName AS [Driver], G.DriverKey AS [PNet Driver ID],
    G.ShiftStart AS [Shift Start], G.ShiftEnd AS [Shift End],
    ROW_NUMBER() OVER (PARTITION BY G.ShiftID ORDER BY G.GPSDateTime, G.Source, G.RecordID) AS Seq,
    G.GPSDateTime AS [GPS Time], CAST(G.GPSDateTime AS date) AS [GPS Date], CONVERT(char(5), G.GPSDateTime, 108) AS [GPS Clock],
    CASE WHEN G.GPSDateTime <  G.ShiftStart THEN 'Before shift'
         WHEN G.GPSDateTime >  G.ShiftEnd   THEN 'After shift'
         ELSE 'In shift' END                    AS [Period],
    G.VehicleNumber AS [Vehicle], G.GPSSpeed AS [GPS Speed], G.ECMSpeed AS [ECM Speed],
    CASE WHEN G.GPSSpeed > 0 THEN 1 ELSE 0 END  AS [Moving],
    G.Ignition, G.Heading, G.Location, G.Latitude, G.Longitude,
    G.GPSOdometer AS [GPS Odometer], G.ECMOdometer AS [ECM Odometer],
    G.Source AS [Source], G.TrailerNumber AS [Trailer], G.DutyStatus AS [Duty Status],
    DATEDIFF(minute, LAG(G.GPSDateTime) OVER (PARTITION BY G.ShiftID ORDER BY G.GPSDateTime, G.Source, G.RecordID), G.GPSDateTime) AS [Minutes Since Previous]
FROM G;
GO
