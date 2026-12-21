/*
    Platform Science one-minute breadcrumbs (queue int.17.<client id>),
    and one GPS view over both feeds.   2026-11-04

    Run on CnySQL1 in DBA as an admin, after 14. Safe to re-run: tables are only
    created if missing (never drops data); views, the purge procedure and grants
    are rebuilt. SQL Server 2012.

    WHY A NEW TABLE (not dbo.PNetGPSData):
      - Different feed and shape: a continuous stream through ps_consumer.py, not
        daily PeopleNet CSV files through Import-GPSData.ps1 (Task 16). It adds
        device serial, trailers, each driver's duty status, ECM fuel and idle,
        heading in degrees and 7-decimal positions; it has NO location text or
        GPS quality (PeopleNet's "Toronto Yard (Yard)" / "Excellent").
      - Volume: one point a minute per powered truck (about 100,000+ a day
        fleet-wide) against PeopleNet's every 5-30 minutes. PNetGPSData's
        varchar(6) keys, datetime-to-the-minute and seven-column dedup key were
        not built for that.
      - Both feeds will run side by side for a while (PeopleNet is now part of
        Platform Science, so the CSVs may stop later). Separate tables keep each
        import simple, and dbo.vGPSPosition joins them for the reports.

    dbo.PSVehiclePosition      one row per stored breadcrumb. Parked trucks are
                               thinned by the parser: with the ignition off and
                               speed 0, a point is kept only if 15 min have passed
                               or the truck moved more than ~50 m since the last
                               kept one (POSITION_PARKED_EVERY_MIN in
                               /etc/ps-consumer/env; 0 keeps every point). Every
                               moving / ignition-on minute is kept.
    dbo.PSVehiclePositionDay   per truck per local day: first / last breadcrumb
                               received and counts. vGPSPosition uses it to leave
                               out PeopleNet points the breadcrumbs already cover.
    dbo.vGPSPosition           BOTH feeds, PNetGPSData's column names, so a report
                               switches by changing the table name:
                                 Source 'PS' (breadcrumb) or 'PNet' (CSV import)
                               A PeopleNet point is left out when the same truck has
                               breadcrumbs that day spanning its time (one point a
                               minute beats one every 5-30 minutes; PeopleNet still
                               fills days / hours before the breadcrumbs started).
                               Heading is the compass word PeopleNet uses (North,
                               Northeast...), Ignition 'On' / 'Off', times local.
*/

USE [DBA];
GO

/* ===== dbo.PSVehiclePosition =============================================== */
IF OBJECT_ID('dbo.PSVehiclePosition', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PSVehiclePosition (
        PSVehiclePositionID bigint IDENTITY(1,1) NOT NULL CONSTRAINT PK_PSVehiclePosition PRIMARY KEY,
        VehicleNumber       varchar(20)     NOT NULL,       -- vehicle.vehicleNumber (bare, e.g. 2001)
        PositionUTC         datetime2(0)    NOT NULL,       -- positionTimestamp
        PositionLocal       datetime        NOT NULL,       -- datetime (not datetime2) so report filters seek on the index
        ReceivedUTC         datetime2(0)    NULL,           -- when Platform Science got it from the truck
        DeviceSerial        varchar(30)     NOT NULL,       -- DSN of the gateway
        VIN                 varchar(30)     NULL,
        Latitude            decimal(10, 7)  NOT NULL,
        Longitude           decimal(10, 7)  NOT NULL,
        GPSSpeed            smallint        NULL,           -- mph
        ECMSpeed            smallint        NULL,           -- mph
        HeadingDegrees      smallint        NULL,           -- 0 = North, steps of 45
        GPSOdometer         int             NULL,           -- miles
        ECMOdometer         int             NULL,           -- miles
        Ignition            bit             NULL,
        ECMFuelGallons      int             NULL,           -- as sent (fuel level, gallons)
        TotalIdle           bigint          NULL,           -- as sent (idle time since the last NVRAM clear)
        DriverIDAlpha       varchar(20)     NULL,           -- first driver's ELD username, UPPER (LLLFFF, = TMW / PeopleNet ID)
        DutyStatus          varchar(20)     NULL,           -- first driver: On / Off / SleeperBerth / Driving
        Driver2IDAlpha      varchar(20)     NULL,
        Driver2DutyStatus   varchar(20)     NULL,
        DriverCount         tinyint         NOT NULL CONSTRAINT DF_PSVehiclePosition_Drivers DEFAULT 0,
        TrailerNumber       varchar(20)     NULL,           -- first trailer, as sent (bare, e.g. 479)
        Trailer2Number      varchar(20)     NULL,
        TrailerCount        tinyint         NOT NULL CONSTRAINT DF_PSVehiclePosition_Trailers DEFAULT 0
    );
    -- dedup: the same breadcrumb delivered twice is dropped silently
    CREATE UNIQUE INDEX UX_PSVehiclePosition_Point ON dbo.PSVehiclePosition (VehicleNumber, PositionUTC, DeviceSerial)
        WITH (IGNORE_DUP_KEY = ON);
    CREATE INDEX IX_PSVehiclePosition_Vehicle ON dbo.PSVehiclePosition (VehicleNumber, PositionLocal)
        INCLUDE (GPSSpeed, Ignition, Latitude, Longitude, DriverIDAlpha);
    CREATE INDEX IX_PSVehiclePosition_Driver ON dbo.PSVehiclePosition (DriverIDAlpha, PositionLocal)
        INCLUDE (VehicleNumber, GPSSpeed, Ignition);
END
GO

IF OBJECT_ID('dbo.PSVehiclePositionDay', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PSVehiclePositionDay (
        VehicleNumber       varchar(20)     NOT NULL,
        PositionDate        date            NOT NULL,       -- local day
        FirstLocal          datetime        NOT NULL,
        LastLocal           datetime        NOT NULL,
        Received            int             NOT NULL,       -- breadcrumbs received
        Stored              int             NOT NULL,       -- kept in PSVehiclePosition (after parked thinning)
        CONSTRAINT PK_PSVehiclePositionDay PRIMARY KEY (VehicleNumber, PositionDate)
    );
END
GO

/* ===== dbo.vGPSPosition: both feeds ======================================== */
IF OBJECT_ID('dbo.vGPSPosition', 'V') IS NOT NULL DROP VIEW dbo.vGPSPosition;
GO
CREATE VIEW dbo.vGPSPosition
AS
SELECT
    CAST('PS' AS varchar(4))                            AS Source,
    P.PSVehiclePositionID                               AS RecordID,
    P.VehicleNumber,
    P.DriverIDAlpha,
    CAST(A.DriverFirstName + ' ' + A.DriverLastName AS varchar(100)) AS DriverName,   -- names from the availability feed
    P.PositionLocal                                     AS GPSDateTime,
    CAST(P.PositionLocal AS date)                       AS GPSDate,
    CAST(P.GPSSpeed AS int)                             AS GPSSpeed,
    CAST(P.ECMSpeed AS int)                             AS ECMSpeed,
    CAST(P.GPSOdometer AS decimal(11, 1))               AS GPSOdometer,
    CAST(P.ECMOdometer AS decimal(11, 1))               AS ECMOdometer,
    CAST(CASE (((P.HeadingDegrees % 360) + 360) % 360 + 22) / 45 % 8
              WHEN 0 THEN 'North' WHEN 1 THEN 'Northeast' WHEN 2 THEN 'East' WHEN 3 THEN 'Southeast'
              WHEN 4 THEN 'South' WHEN 5 THEN 'Southwest' WHEN 6 THEN 'West' WHEN 7 THEN 'Northwest' END
         AS varchar(15))                                AS Heading,
    CAST(CASE P.Ignition WHEN 1 THEN 'On' WHEN 0 THEN 'Off' END AS varchar(3)) AS Ignition,
    CAST(NULL AS varchar(10))                           AS GPSQuality,
    CAST(NULL AS varchar(150))                          AS Location,     -- breadcrumbs carry no place name
    CAST(P.Latitude AS decimal(10, 7))                  AS Latitude,
    CAST(P.Longitude AS decimal(10, 7))                 AS Longitude,
    P.DutyStatus,
    P.TrailerNumber,
    P.Trailer2Number,
    P.ECMFuelGallons
FROM dbo.PSVehiclePosition AS P
LEFT JOIN dbo.PSDriverAvailability AS A
       ON A.DriverUsername = P.DriverIDAlpha
UNION ALL
SELECT
    CAST('PNet' AS varchar(4)),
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
    CAST(NULL AS int)
FROM dbo.PNetGPSData AS G
WHERE NOT EXISTS (   -- covered by breadcrumbs: same truck, same day, inside the breadcrumbs' span
    SELECT 1 FROM dbo.PSVehiclePositionDay AS D
    WHERE D.VehicleNumber = G.VehicleNumber
      AND D.PositionDate  = G.GPSDate
      AND G.GPSDateTime >= DATEADD(minute, -5, D.FirstLocal)
      AND G.GPSDateTime <= DATEADD(minute,  5, D.LastLocal));
GO

/* ===== Purge: raw breadcrumbs after 3 days ================================== */
-- Replaces the procedure from script 14 (same name, same nightly job step).
IF OBJECT_ID('dbo.usp_PSPurgeRaw', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_PSPurgeRaw;
GO
CREATE PROCEDURE dbo.usp_PSPurgeRaw
    @RetainDays             int = 14,      -- raw availability messages
    @PositionRawRetainDays  int = 3,       -- raw breadcrumb messages (already in PSVehiclePosition)
    @PositionRetainDays     int = NULL     -- PSVehiclePosition rows; NULL = keep forever
AS
BEGIN
    -- Deletes PARSED raw messages of the high-volume types only, in batches.
    -- Their content is in the typed tables. Nothing else in PSRawMessage is purged.
    SET NOCOUNT ON;
    DECLARE @n int, @Avail int = 0, @Pos int = 0, @Rows int = 0;
    DECLARE @Cut datetime2(3) = DATEADD(day, -@RetainDays, SYSDATETIME());
    DECLARE @PosCut datetime2(3) = DATEADD(day, -@PositionRawRetainDays, SYSDATETIME());

    SET @n = 1;
    WHILE @n > 0
    BEGIN
        DELETE TOP (5000) FROM dbo.PSRawMessage
        WHERE ReceivedAt < @Cut AND Processed IN (1, 3)
          AND EventType = 'com.mobility.transportation.apiservices.availability.v1';
        SET @n = @@ROWCOUNT; SET @Avail = @Avail + @n;
    END

    SET @n = 1;
    WHILE @n > 0
    BEGIN
        DELETE TOP (5000) FROM dbo.PSRawMessage
        WHERE ReceivedAt < @PosCut AND Processed IN (1, 3)
          AND EventType = 'com.mobility.transportation.apiservices.vehicleposition.update.v1';
        SET @n = @@ROWCOUNT; SET @Pos = @Pos + @n;
    END

    IF @PositionRetainDays IS NOT NULL
    BEGIN
        DECLARE @RowCut datetime = DATEADD(day, -@PositionRetainDays, GETDATE());
        SET @n = 1;
        WHILE @n > 0
        BEGIN
            DELETE TOP (5000) FROM dbo.PSVehiclePosition WHERE PositionLocal < @RowCut;
            SET @n = @@ROWCOUNT; SET @Rows = @Rows + @n;
        END
        DELETE FROM dbo.PSVehiclePositionDay WHERE PositionDate < CAST(@RowCut AS date);
    END

    PRINT 'Purged raw: ' + CAST(@Avail AS varchar(20)) + ' availability, ' + CAST(@Pos AS varchar(20))
          + ' breadcrumb message(s). Breadcrumb rows removed: ' + CAST(@Rows AS varchar(20)) + '.';
END
GO

/* ===== Grants ============================================================== */
GRANT SELECT, INSERT         ON dbo.PSVehiclePosition    TO [ps_svc];
GRANT SELECT, INSERT, UPDATE ON dbo.PSVehiclePositionDay TO [ps_svc];
GO
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = 'reporting_svc')
    EXEC (N'GRANT EXECUTE ON dbo.usp_PSPurgeRaw TO [reporting_svc];
            GRANT SELECT ON dbo.PSVehiclePosition TO [reporting_svc];
            GRANT SELECT ON dbo.PSVehiclePositionDay TO [reporting_svc];
            GRANT SELECT ON dbo.vGPSPosition TO [reporting_svc];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = 'report_ro')
    EXEC (N'GRANT SELECT ON dbo.PSVehiclePosition TO [report_ro];
            GRANT SELECT ON dbo.PSVehiclePositionDay TO [report_ro];
            GRANT SELECT ON dbo.vGPSPosition TO [report_ro];');
GO

/* ===== Check ================================================================ */
SELECT Source, COUNT(*) AS Points, MIN(GPSDateTime) AS FirstPoint, MAX(GPSDateTime) AS LastPoint
FROM dbo.vGPSPosition
WHERE GPSDateTime >= DATEADD(day, -1, GETDATE())
GROUP BY Source;
GO
