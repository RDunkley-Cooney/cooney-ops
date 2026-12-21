CREATE PROCEDURE dbo.RefreshTelematicsTruckTripDrivers
    @ForceFull BIT = 0
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;

    IF @ForceFull = 1
    BEGIN
        TRUNCATE TABLE dbo.TelematicsTruckTripDrivers;
        TRUNCATE TABLE dbo.TelematicsTripDriverXref; -- 19_..., added alongside this table
    END

    -- Trips not yet processed, captured once into a table variable and
    -- reused by BOTH inserts below -- see the comment on the second insert
    -- for why that matters (avoids permanently re-scanning trips that
    -- genuinely have zero matched driver pings).
    DECLARE @NewTrips TABLE (
        TruckDataId   INT PRIMARY KEY,
        VehicleNumber VARCHAR(50),
        StartDateTime DATETIME,
        EndDateTime   DATETIME
    );
    INSERT INTO @NewTrips (TruckDataId, VehicleNumber, StartDateTime, EndDateTime)
    SELECT t.id, t.VehicleNumber, t.StartDateTime, t.EndDateTime
    FROM dbo.PNetTruckData t
    LEFT JOIN dbo.TelematicsTruckTripDrivers existing ON existing.TruckDataId = t.id
    WHERE existing.TruckDataId IS NULL;

    -- Same STUFF(...FOR XML PATH('')...) shape as TRUCK_DRIVER_APPLY in
    -- telematics/truck/api/data.php -- keep the two in sync if that query's
    -- driver-matching logic ever changes.
    INSERT INTO dbo.TelematicsTruckTripDrivers (TruckDataId, DriverList, RefreshedAt)
    SELECT
        nt.TruckDataId,
        STUFF((
            SELECT DISTINCT ', ' + LTRIM(RTRIM(ISNULL(g.DriverName, g.DriverIDAlpha)))
            FROM dbo.PNetGPSData g
            WHERE g.VehicleNumber = nt.VehicleNumber
                AND g.GPSDateTime >= nt.StartDateTime
                AND g.GPSDateTime <= nt.EndDateTime
                AND g.DriverIDAlpha IS NOT NULL AND g.DriverIDAlpha <> ''
            FOR XML PATH('')
        ), 1, 2, ''),
        GETDATE()
    FROM @NewTrips nt;

    -- The SAME set of newly-processed trips, normalized to one row per
    -- (trip, driver) PAIR instead of one comma-joined string -- see
    -- 19_Create-Telematics-Trip-Driver-Xref-Table.sql for why this exists
    -- (the combined Driver+Unit report needs to join/aggregate by actual
    -- driver, which a display string can't support). Deliberately reuses
    -- @NewTrips (the same "not yet in TelematicsTruckTripDrivers" set)
    -- rather than re-deriving "not yet in TelematicsTripDriverXref" --
    -- a trip with zero matched driver pings correctly gets zero rows here,
    -- and basing the anti-join on THIS table would mean re-scanning that
    -- same zero-driver trip forever on every future run. Basing it on
    -- @NewTrips instead means every trip is looked at here exactly once,
    -- the same run it's first added to TelematicsTruckTripDrivers.
    INSERT INTO dbo.TelematicsTripDriverXref (TruckDataId, DriverIDAlpha, DriverName, RefreshedAt)
    SELECT nt.TruckDataId, g.DriverIDAlpha, MAX(g.DriverName), GETDATE()
    FROM @NewTrips nt
    JOIN dbo.PNetGPSData g
        ON g.VehicleNumber = nt.VehicleNumber
        AND g.GPSDateTime >= nt.StartDateTime
        AND g.GPSDateTime <= nt.EndDateTime
        AND g.DriverIDAlpha IS NOT NULL AND g.DriverIDAlpha <> ''
    GROUP BY nt.TruckDataId, g.DriverIDAlpha;
END
GO
