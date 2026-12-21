/*
    dbo.vServiceDriverShiftGPS -- every GPS record for an invoiced
    shift, for the "click a driver / shift -> GPS for that day" detail on the
    Intranet. Run on CnySQL1 in DBA after 03. Safe to re-run.

    Same window as vServiceDriverShiftCheck: from 3 hours before the billed
    start to 3 hours after the billed end, matched on the driver's PeopleNet
    ID (ServiceDriverMap.PNetDriverID). Always filter on ShiftID (or Driver +
    Work Date), e.g.
        SELECT * FROM dbo.vServiceDriverShiftGPS WHERE ShiftID = @ShiftID ORDER BY [GPS Time];

      Period            'Before shift' / 'In shift' / 'After shift'
                        (against the billed start and end)
      Moving            1 = GPS speed above 0
      Minutes Since Previous   gap to the driver's previous record in the window
                        (a long gap = no GPS: truck off or out of coverage)

    2026-11-04: from dbo.vGPSPosition (platform-science sql/16): Platform
    Science one-minute breadcrumbs where they exist, else PeopleNet. New
    columns [Source] (PS / PNet), [Trailer], [Duty Status]. Location is blank
    on PS rows (breadcrumbs carry no place name).
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.vServiceDriverShiftGPS', 'V') IS NOT NULL DROP VIEW dbo.vServiceDriverShiftGPS;
GO

CREATE VIEW dbo.vServiceDriverShiftGPS
AS
WITH G AS (
    SELECT
        S.ShiftID,
        S.InvoiceNumber,
        S.WorkDate,
        S.DriverName,
        S.ShiftStart,
        S.ShiftEnd,
        M.PNetDriverID,
        P.GPSDateTime,
        P.VehicleNumber,
        P.GPSSpeed,
        P.ECMSpeed,
        P.Ignition,
        P.Heading,
        P.Location,
        P.Latitude,
        P.Longitude,
        P.GPSOdometer,
        P.ECMOdometer,
        P.Source,
        P.TrailerNumber,
        P.DutyStatus,
        ROW_NUMBER() OVER (PARTITION BY S.ShiftID ORDER BY P.GPSDateTime, P.Source, P.RecordID) AS Seq
    FROM dbo.ServiceDriverShift AS S
    JOIN dbo.ServiceDriverMap AS M
        ON M.Vendor = S.Vendor AND M.DriverName = S.DriverName AND M.PNetDriverID IS NOT NULL
    JOIN dbo.vGPSPosition AS P
        ON  P.DriverIDAlpha = M.PNetDriverID
        AND P.GPSDateTime >= DATEADD(hour, -3, S.ShiftStart)
        AND P.GPSDateTime <  DATEADD(hour,  3, S.ShiftEnd)
)
SELECT
    G.ShiftID,
    G.InvoiceNumber,
    G.WorkDate                                  AS [Work Date],
    G.DriverName                                AS [Driver],
    G.PNetDriverID                              AS [PNet Driver ID],
    G.ShiftStart                                AS [Shift Start],
    G.ShiftEnd                                  AS [Shift End],
    G.Seq,
    G.GPSDateTime                               AS [GPS Time],
    CAST(G.GPSDateTime AS date)                 AS [GPS Date],
    CONVERT(char(5), G.GPSDateTime, 108)        AS [GPS Clock],
    CASE WHEN G.GPSDateTime <  G.ShiftStart THEN 'Before shift'
         WHEN G.GPSDateTime >  G.ShiftEnd   THEN 'After shift'
         ELSE 'In shift' END                    AS [Period],
    G.VehicleNumber                             AS [Vehicle],
    G.GPSSpeed                                  AS [GPS Speed],
    G.ECMSpeed                                  AS [ECM Speed],
    CASE WHEN G.GPSSpeed > 0 THEN 1 ELSE 0 END  AS [Moving],
    G.Ignition,
    G.Heading,
    G.Location,
    G.Latitude,
    G.Longitude,
    G.GPSOdometer                               AS [GPS Odometer],
    G.ECMOdometer                               AS [ECM Odometer],
    G.Source                                    AS [Source],
    G.TrailerNumber                             AS [Trailer],
    G.DutyStatus                                AS [Duty Status],
    DATEDIFF(minute, PR.GPSDateTime, G.GPSDateTime) AS [Minutes Since Previous]
FROM G
LEFT JOIN G AS PR
    ON PR.ShiftID = G.ShiftID AND PR.Seq = G.Seq - 1;
GO

GRANT SELECT ON dbo.vServiceDriverShiftGPS TO [reporting_svc];
GO
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.vServiceDriverShiftGPS TO [report_ro];');
GO

/*  Qasim, Sep 9 2026:
    SELECT g.* FROM dbo.vServiceDriverShiftGPS g
    WHERE g.[Driver] = 'QASIM' AND g.[Work Date] = '2026-09-09'
    ORDER BY g.[GPS Time];
*/
