CREATE VIEW dbo.vGPSPosition
AS
SELECT
    CAST('PS' AS varchar(4))                            AS Source,
    P.PSVehiclePositionID                               AS RecordID,
    P.PSVehiclePositionID                               AS id,          -- PNetGPSData's name: pages order by GPSDateTime, id
    P.VehicleNumber,
    P.DriverIDAlpha,
    CAST(A.DriverFirstName + ' ' + A.DriverLastName AS varchar(100)) AS DriverName,   -- names from the availability feed
    P.PositionLocal                                     AS GPSDateTime,
    CAST(P.PositionLocal AS date)                       AS GPSDate,
    -- Platform Science sends gps.speed empty on most breadcrumbs (2026-11-04): fall back to the
    -- ECM speed so "moving" (GPSSpeed > 0) still works for trip start / stop, avg / max speed
    -- and the service driver checks. The raw values stay in PSVehiclePosition.
    CAST(COALESCE(P.GPSSpeed, P.ECMSpeed) AS int)       AS GPSSpeed,
    CAST(P.ECMSpeed AS int)                             AS ECMSpeed,
    P.GPSOdometer,
    P.ECMOdometer,
    CAST(CASE (((P.HeadingDegrees % 360) + 360) % 360 + 22) / 45 % 8
              WHEN 0 THEN 'North' WHEN 1 THEN 'Northeast' WHEN 2 THEN 'East' WHEN 3 THEN 'Southeast'
              WHEN 4 THEN 'South' WHEN 5 THEN 'Southwest' WHEN 6 THEN 'West' WHEN 7 THEN 'Northwest' END
         AS varchar(15))                                AS Heading,
    CAST(CASE P.Ignition WHEN 1 THEN 'On' WHEN 0 THEN 'Off' END AS varchar(3)) AS Ignition,
    CAST(NULL AS varchar(10))                           AS GPSQuality,
    P.Location,                                         -- place name (live) or PeopleNet's text (nightly)
    P.Latitude,
    P.Longitude,
    P.DutyStatus,
    P.TrailerNumber,
    P.Trailer2Number,
    P.ECMFuelGallons,
    P.LocationSource
FROM dbo.PSVehiclePosition AS P
LEFT JOIN dbo.PSDriverAvailability AS A
       ON A.DriverUsername = P.DriverIDAlpha
UNION ALL
SELECT
    CAST('PNet' AS varchar(4)),
    CAST(G.id AS bigint),
    CAST(G.id AS bigint),
    G.VehicleNumber,            -- no CAST on the key columns: filters on them must still use the indexes
    G.DriverIDAlpha,
    CAST(G.DriverName AS varchar(100)),
    G.GPSDateTime,
    G.GPSDate,
    G.GPSSpeed,
    G.ECMSpeed,
    G.GPSOdometer,
    G.ECMOdometer,
    G.Heading,
    G.Ignition,
    G.GPSQuality,
    G.Location,
    CAST(G.Latitude AS decimal(10, 7)),
    CAST(G.Longitude AS decimal(10, 7)),
    CAST(NULL AS varchar(20)),
    CAST(NULL AS varchar(20)),
    CAST(NULL AS varchar(20)),
    CAST(NULL AS int),
    CAST(NULL AS varchar(5))
FROM dbo.PNetGPSData AS G
WHERE NOT EXISTS (   -- covered by breadcrumbs: same truck, same day, inside the breadcrumbs' span
    SELECT 1 FROM dbo.PSVehiclePositionDay AS D
    WHERE D.VehicleNumber = G.VehicleNumber
      AND D.PositionDate  = G.GPSDate
      AND G.GPSDateTime >= DATEADD(minute, -5, D.FirstLocal)
      AND G.GPSDateTime <= DATEADD(minute,  5, D.LastLocal));
GO
