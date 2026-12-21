<?php
/**
 * Combined Report AJAX data endpoint.
 *
 * Rolls up truck trips (dbo.vTruckData), driver scorecards
 * (dbo.PNetDriverData), and GPS pings (dbo.vGPSPosition) into one report,
 * per the request: "show the gps pings, but also the truck records and the
 * driver records. All combined into one report." Two anchor modes, picked
 * by the page's Driver-Day / Unit-Day toggle:
 *
 *   - driver: one row per (Driver, Day) -- dbo.PNetDriverData as the base,
 *     with that driver's truck trips for the day rolled up via
 *     dbo.TelematicsTripDriverXref and joined to dbo.vTruckData.
 *   - unit: one row per (Unit, Day) -- dbo.vTruckData grouped by
 *     VehicleNumber+StartDate, with the driver(s) for that unit-day looked
 *     up (cheaply) via the same xref table, and that driver's scorecard
 *     joined in only when exactly one driver touched the unit that day.
 *
 * Pings are deliberately NOT inline rows -- they're a drill-down modal per
 * the chosen design (aggregate rollup grain, pings on demand), fetched via
 * mode=driver_day_pings / mode=unit_day_pings straight from
 * dbo.vGPSPosition, scoped to the whole day (not one trip).
 *
 * See sql/13_Create-Telematics-Derived-Tables.sql,
 * sql/19_Create-Telematics-Trip-Driver-Xref-Table.sql, and
 * telematics/CHANGELOG.md for the derived-table architecture this depends
 * on -- all already deployed and populated, nothing here touches sql/.
 */

// JSON endpoint -- a 401 has to come back as JSON, not an HTML login-page redirect.
define('API_ENDPOINT', true);
require __DIR__ . '/../../../includes/functions.php';
require_page_access_json('telematics-combined');   // a user without this page cannot read or save through its endpoint
require __DIR__ . '/../../_multi.php';
require_once __DIR__ . '/../../_places.php';

header('Content-Type: application/json');

function combined_str($v) {
    return is_string($v) ? trim($v) : '';
}

function combined_valid_date($s) {
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}

function combined_run(PDO $pdo, string $sql, array $params) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function combined_numeric_sort_expr($colExpr) {
    // Same VehicleNumber-is-varchar sort trick used everywhere else in this
    // codebase -- SQL Server 2008 has no TRY_CAST/TRY_CONVERT, hence ISNUMERIC.
    return "CASE WHEN ISNUMERIC($colExpr) = 1 THEN CAST($colExpr AS INT) ELSE 999999999 END";
}

// Copied verbatim from telematics/driver/api/data.php -- fixes the same
// FreeTDS/ODBC DATETIME stringification quirk ("Sep  1 2026 12:00:00:000AM",
// which PHP's DateTime constructor can't parse) for every PNetDriverData
// ReportDate value this endpoint returns.
function combined_normalize_date($raw) {
    if ($raw === null || $raw === '') {
        return null;
    }
    $raw = trim((string) $raw);
    try {
        $d = new DateTime($raw);
        return $d->format('Y-m-d');
    } catch (Exception $e) {
        // Fall through to the FreeTDS/ODBC quirk fix below.
    }
    $fixed = preg_replace('/\s+/', ' ', $raw);
    $fixed = preg_replace('/:(AM|PM)$/i', ' $1', $fixed);
    try {
        $d = new DateTime($fixed);
        return $d->format('Y-m-d');
    } catch (Exception $e) {
        return $raw;
    }
}

// Same pattern as DRIVER_VEHICLE_APPLY in telematics/driver/api/data.php --
// a plain LEFT JOIN on a primary key against the precomputed derived table,
// not a live correlated subquery against dbo.vGPSPosition.
const COMBINED_VEHICLE_APPLY = '
    LEFT JOIN dbo.TelematicsDriverDayVehicles vh ON vh.DriverDataId = d.id
';

// Same manually-maintained per-vehicle attributes table Truck Reports joins
// (TRUCK_ASSET_JOIN in telematics/truck/api/data.php) -- Make/Model/Year/Cab
// Type/Engine Make/Engine Model. Unit-Day mode only: a vehicle attribute has
// no meaning against a driver-day row, so Asset Details isn't offered at all
// when anchor=driver (see #assetDetailsGroup's anchor-toggle visibility in
// index.php). LEFT JOIN + 1:1 on Number, same reasoning as TRUCK_ASSET_JOIN.
const COMBINED_ASSET_JOIN = 'LEFT JOIN dbo.VehicleAssetInfo va ON va.Number = VehicleNumber';

// Copied verbatim from truck_apply_asset_filters() in
// telematics/truck/api/data.php -- keep the two in sync if this ever grows
// another asset dimension.
function combined_apply_asset_filters(&$whereSql, array &$paramsArr, $assetMake, $assetModel, $assetYear, $engineMake, $engineModel, $cabType) {
    if ($assetMake !== '' && $assetMake !== 'ALL') {
        $whereSql .= ' AND va.Make = :assetMake';
        $paramsArr[':assetMake'] = $assetMake;
    }
    if ($assetModel !== '' && $assetModel !== 'ALL') {
        $whereSql .= ' AND va.Model = :assetModel';
        $paramsArr[':assetModel'] = $assetModel;
    }
    if ($assetYear !== '' && $assetYear !== 'ALL') {
        $whereSql .= ' AND va.[Year] = :assetYear';
        $paramsArr[':assetYear'] = $assetYear;
    }
    if ($engineMake !== '' && $engineMake !== 'ALL') {
        $whereSql .= ' AND va.EngineMake = :engineMake';
        $paramsArr[':engineMake'] = $engineMake;
    }
    if ($engineModel !== '' && $engineModel !== 'ALL') {
        $whereSql .= ' AND va.EngineModel = :engineModel';
        $paramsArr[':engineModel'] = $engineModel;
    }
    if ($cabType !== '' && $cabType !== 'ALL') {
        $whereSql .= ' AND va.Type = :cabType';
        $paramsArr[':cabType'] = $cabType;
    }
}

// Copied verbatim (semantics) from Truck Reports' inline excludeZeroMiles/
// excludeZeroFuel/excludeZeroIdleFuel/excludeZeroPtoFuel WHERE clauses --
// each hides matching TRIPS from both anchors' rollups entirely (not just
// display), same as Truck Reports' own "hides ... from the table AND from
// every stat/aggregate calculation" tooltip. Applied inside each anchor's
// $tripAggSql (the per-trip level, before the GROUP BY), never against the
// aggregated driver-day/unit-day row -- a day can have some zero-value
// trips and some real ones, and only the zero-value trips themselves should
// drop out of the rollup. $alias is the PNetTruckData table alias in that
// anchor's tripAggSql ('t' for driver-anchor, '' for unit-anchor since it
// selects FROM dbo.vTruckData AS PNetTruckData directly with no alias).
function combined_apply_zero_value_filters(&$whereSql, $alias, $excludeZeroMiles, $excludeZeroFuel, $excludeZeroIdleFuel, $excludeZeroPtoFuel) {
    $p = $alias !== '' ? $alias . '.' : '';
    if ($excludeZeroMiles) {
        $whereSql .= " AND {$p}MilesCalculated <> 0";
    }
    if ($excludeZeroFuel) {
        $whereSql .= " AND ({$p}FuelG <> 0 OR {$p}FuelL <> 0)";
    }
    if ($excludeZeroIdleFuel) {
        $whereSql .= " AND (({$p}ShortIdleFuelG + {$p}LongIdleFuelG) <> 0 OR ({$p}ShortIdleFuelL + {$p}LongIdleFuelL) <> 0)";
    }
    if ($excludeZeroPtoFuel) {
        $whereSql .= " AND ({$p}PTOFuelG <> 0 OR {$p}PTOFuelL <> 0)";
    }
}

try {
    $anchor = combined_str($_GET['anchor'] ?? 'driver');
    if (!in_array($anchor, ['driver', 'unit'], true)) {
        $anchor = 'driver';
    }
    $start        = combined_str($_GET['start'] ?? '');
    $end          = combined_str($_GET['end'] ?? '');
    // Asset Selections are multi-select: "a|b|c" (or ALL / empty for no filter)
    $driverV      = tm_vals($_GET['driver'] ?? '');
    $termV        = tm_vals($_GET['terminal'] ?? '');
    $unitV        = tm_vals($_GET['unit'] ?? '');
    $vehicleTypeV = tm_vals($_GET['vehicleType'] ?? '');
    // Asset dimensions (dbo.VehicleAssetInfo) -- Unit-Day mode only.
    $assetMake    = combined_str($_GET['assetMake'] ?? '');
    $assetModel   = combined_str($_GET['assetModel'] ?? '');
    $assetYear    = combined_str($_GET['assetYear'] ?? '');
    $engineMake   = combined_str($_GET['engineMake'] ?? '');
    $engineModel  = combined_str($_GET['engineModel'] ?? '');
    $cabType      = combined_str($_GET['cabType'] ?? '');
    // Zero-Value Trips toggles -- same four dimensions as Truck Reports,
    // applied at the trip level in both anchors (see
    // combined_apply_zero_value_filters()'s comment).
    $excludeZeroMiles    = (combined_str($_GET['excludeZeroMiles'] ?? '0') === '1');
    $excludeZeroFuel     = (combined_str($_GET['excludeZeroFuel'] ?? '0') === '1');
    $excludeZeroIdleFuel = (combined_str($_GET['excludeZeroIdleFuel'] ?? '0') === '1');
    $excludeZeroPtoFuel  = (combined_str($_GET['excludeZeroPtoFuel'] ?? '0') === '1');
    $mode         = combined_str($_GET['mode'] ?? 'summary');

    if (!combined_valid_date($start) || !combined_valid_date($end)) {
        $y = (new DateTime('yesterday'))->format('Y-m-d');
        $start = $y;
        $end = $y;
    }
    if ($start > $end) {
        [$start, $end] = [$end, $start];
    }

    $pdo = get_pdo();

    // =====================================================================
    // MODE: lookups -- Driver/Terminal/Unit/Vehicle Type dropdown options,
    // scoped to the selected date range. Kept simple on purpose: unlike
    // Driver Reports/Truck Reports, this page's two dropdown pairs belong to
    // two different anchor modes rather than cross-filtering each other, so
    // both sets are just returned together every time.
    // =====================================================================
    if ($mode === 'lookups') {
        $drvParams = [':s' => $start, ':e' => $end];
        $drvTerm = tm_in('Terminal', $termV, 'lt', $drvParams); // picking a Terminal narrows the Driver list
        $drivers = combined_run($pdo, "
            SELECT DISTINCT DriverIDAlpha, DriverName
            FROM dbo.PNetDriverData
            WHERE ReportDate >= :s AND ReportDate <= :e
                AND DriverIDAlpha IS NOT NULL AND DriverIDAlpha <> ''$drvTerm
            ORDER BY DriverName
        ", $drvParams)->fetchAll(PDO::FETCH_ASSOC);

        $terminals = combined_run($pdo, "
            SELECT DISTINCT Terminal
            FROM dbo.PNetDriverData
            WHERE ReportDate >= :s AND ReportDate <= :e
                AND Terminal IS NOT NULL AND Terminal <> ''
            ORDER BY Terminal
        ", [':s' => $start, ':e' => $end])->fetchAll(PDO::FETCH_COLUMN);

        $numericUnitOrder = combined_numeric_sort_expr('VehicleNumber');
        $units = combined_run($pdo, "
            SELECT DISTINCT VehicleNumber, $numericUnitOrder AS SortKey
            FROM dbo.vTruckData AS PNetTruckData
            WHERE StartDate >= :s AND StartDate <= :e
                AND VehicleNumber IS NOT NULL AND VehicleNumber <> ''
            ORDER BY SortKey
        ", [':s' => $start, ':e' => $end])->fetchAll(PDO::FETCH_COLUMN);

        $vehicleTypes = combined_run($pdo, "
            SELECT DISTINCT VehicleType
            FROM dbo.vTruckData AS PNetTruckData
            WHERE StartDate >= :s AND StartDate <= :e
                AND VehicleType IS NOT NULL AND VehicleType <> ''
            ORDER BY VehicleType
        ", [':s' => $start, ':e' => $end])->fetchAll(PDO::FETCH_COLUMN);

        // Asset-dimension dropdowns (Make/Model/Year/Engine Make/Engine
        // Model/Cab Type), from dbo.VehicleAssetInfo via COMBINED_ASSET_JOIN.
        // Unit-Day mode only (see COMBINED_ASSET_JOIN's comment) -- Driver-Day
        // mode never sends non-ALL values for these, so the filters below are
        // no-ops there and these arrays just go unused by the page. Each is
        // cross-filtered by the date range, unit/vehicleType, and every OTHER
        // currently-selected asset dimension (but not itself), same "narrow
        // the other pickers" behavior as units/vehicleTypes above and as
        // Truck Reports' own $assetLookup closure.
        $assetLookup = function ($column, $skip) use ($pdo, $start, $end, $unitV, $vehicleTypeV, $assetMake, $assetModel, $assetYear, $engineMake, $engineModel, $cabType) {
            $w = 'WHERE StartDate >= :s AND StartDate <= :e';
            $p = [':s' => $start, ':e' => $end];
            $w .= tm_in('VehicleNumber', $unitV, 'fu', $p);
            $w .= tm_in('VehicleType', $vehicleTypeV, 'fv', $p);
            combined_apply_asset_filters(
                $w, $p,
                $skip === 'assetMake' ? '' : $assetMake,
                $skip === 'assetModel' ? '' : $assetModel,
                $skip === 'assetYear' ? '' : $assetYear,
                $skip === 'engineMake' ? '' : $engineMake,
                $skip === 'engineModel' ? '' : $engineModel,
                $skip === 'cabType' ? '' : $cabType
            );
            return combined_run($pdo, "
                SELECT DISTINCT $column
                FROM dbo.vTruckData AS PNetTruckData " . COMBINED_ASSET_JOIN . "
                $w AND $column IS NOT NULL AND $column <> ''
                ORDER BY $column
            ", $p)->fetchAll(PDO::FETCH_COLUMN);
        };
        $assetMakes    = $assetLookup('va.Make', 'assetMake');
        $assetModels   = $assetLookup('va.Model', 'assetModel');
        $assetYears    = $assetLookup('va.[Year]', 'assetYear');
        $engineMakes   = $assetLookup('va.EngineMake', 'engineMake');
        $engineModels  = $assetLookup('va.EngineModel', 'engineModel');
        $cabTypes      = $assetLookup('va.Type', 'cabType');

        echo json_encode([
            'ok' => true,
            'drivers' => $drivers, 'terminals' => $terminals,
            'units' => $units, 'vehicleTypes' => $vehicleTypes,
            'assetMakes' => $assetMakes, 'assetModels' => $assetModels, 'assetYears' => $assetYears,
            'engineMakes' => $engineMakes, 'engineModels' => $engineModels, 'cabTypes' => $cabTypes,
        ]);
        exit;
    }

    // =====================================================================
    // MODE: driver_day_pings -- ALL dbo.vGPSPosition pings for one driver
    // across one whole calendar day (not scoped to a single trip), for the
    // Driver-Day mode's Pings drill-down modal.
    // =====================================================================
    if ($mode === 'driver_day_pings') {
        $pingDriver = combined_str($_GET['driverId'] ?? '');
        $pingDay = combined_normalize_date(combined_str($_GET['day'] ?? ''));
        if ($pingDriver === '' || !$pingDay || !combined_valid_date(substr($pingDay, 0, 10))) {
            echo json_encode(['ok' => false, 'error' => 'A driverId and day are required.']);
            exit;
        }
        $pingDay = substr($pingDay, 0, 10);
        $pingDayEnd = (new DateTime($pingDay))->modify('+1 day')->format('Y-m-d');

        $CAP = 2000;
        // Same LTRIM/RTRIM insurance as unit_day_pings below, for the same
        // reason: :driver has made a round trip through the row HTML and back
        // as a querystring param, unlike a same-row DB comparison.
        $pingParams = [':driver' => $pingDriver, ':dayStart' => $pingDay, ':dayEnd' => $pingDayEnd];
        $totalPings = (int) combined_run($pdo, "
            SELECT COUNT(*) FROM dbo.vGPSPosition
            WHERE LTRIM(RTRIM(DriverIDAlpha)) = LTRIM(RTRIM(:driver)) AND GPSDateTime >= :dayStart AND GPSDateTime < :dayEnd
        ", $pingParams)->fetchColumn();

        $pings = combined_run($pdo, "
            SELECT TOP ($CAP)
                GPSDateTime, VehicleNumber, DriverName, GPSSpeed, ECMSpeed, Heading, Ignition, Location,
                GPSOdometer, ECMOdometer, Latitude, Longitude
            FROM dbo.vGPSPosition
            WHERE LTRIM(RTRIM(DriverIDAlpha)) = LTRIM(RTRIM(:driver)) AND GPSDateTime >= :dayStart AND GPSDateTime < :dayEnd
            ORDER BY GPSDateTime ASC
        ", $pingParams)->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'ok' => true,
            'day' => $pingDay,
            'rows' => array_map(function ($r) {
                return [
                    'time'     => $r['GPSDateTime'],
                    'unit'     => $r['VehicleNumber'],
                    'driver'   => $r['DriverName'],
                    'gpsSpeed' => $r['GPSSpeed'],
                    'ecmSpeed' => $r['ECMSpeed'],
                    'heading'  => $r['Heading'],
                    'ignition' => $r['Ignition'],
                    'location' => ping_place_label($r['Location'], $r['Latitude'] ?? null, $r['Longitude'] ?? null),
                    'odometer' => $r['GPSOdometer'] ?? $r['ECMOdometer'],
                    'lat'      => $r['Latitude'] !== null ? (float) $r['Latitude'] : null,
                    'lng'      => $r['Longitude'] !== null ? (float) $r['Longitude'] : null,
                ];
            }, $pings),
            'total' => $totalPings,
            'truncated' => $totalPings > $CAP,
        ]);
        exit;
    }

    // =====================================================================
    // MODE: unit_day_pings -- ALL dbo.vGPSPosition pings for one unit across
    // one whole calendar day, for the Unit-Day mode's Pings drill-down modal.
    // =====================================================================
    if ($mode === 'unit_day_pings') {
        $pingUnit = combined_str($_GET['unit'] ?? '');
        $pingDay = combined_normalize_date(combined_str($_GET['day'] ?? ''));
        if ($pingUnit === '' || !$pingDay || !combined_valid_date(substr($pingDay, 0, 10))) {
            echo json_encode(['ok' => false, 'error' => 'A unit and day are required.']);
            exit;
        }
        $pingDay = substr($pingDay, 0, 10);
        $pingDayEnd = (new DateTime($pingDay))->modify('+1 day')->format('Y-m-d');

        $CAP = 2000;
        // LTRIM/RTRIM on the column: Truck Reports' own trip_pings mode (which
        // works) binds VehicleNumber straight out of the SAME PNetTruckData row
        // it's already looking at, never leaving PHP/SQL. This unit id instead
        // makes a round trip through the row HTML (data-unit attr) and back as a
        // querystring param before landing here, so any stray padding on the
        // stored value (e.g. a CHAR column, or whitespace that differs between
        // PNetTruckData and PNetGPSData's copies of "the same" VehicleNumber)
        // would silently zero out this match while never affecting Truck
        // Reports' direct-from-the-row comparison. Cheap insurance either way.
        $pingParams = [':unit' => $pingUnit, ':dayStart' => $pingDay, ':dayEnd' => $pingDayEnd];
        $totalPings = (int) combined_run($pdo, "
            SELECT COUNT(*) FROM dbo.vGPSPosition
            WHERE LTRIM(RTRIM(VehicleNumber)) = LTRIM(RTRIM(:unit)) AND GPSDateTime >= :dayStart AND GPSDateTime < :dayEnd
        ", $pingParams)->fetchColumn();

        $pings = combined_run($pdo, "
            SELECT TOP ($CAP)
                GPSDateTime, VehicleNumber, DriverName, GPSSpeed, ECMSpeed, Heading, Ignition, Location,
                GPSOdometer, ECMOdometer, Latitude, Longitude
            FROM dbo.vGPSPosition
            WHERE LTRIM(RTRIM(VehicleNumber)) = LTRIM(RTRIM(:unit)) AND GPSDateTime >= :dayStart AND GPSDateTime < :dayEnd
            ORDER BY GPSDateTime ASC
        ", $pingParams)->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'ok' => true,
            'day' => $pingDay,
            'rows' => array_map(function ($r) {
                return [
                    'time'     => $r['GPSDateTime'],
                    'unit'     => $r['VehicleNumber'],
                    'driver'   => $r['DriverName'],
                    'gpsSpeed' => $r['GPSSpeed'],
                    'ecmSpeed' => $r['ECMSpeed'],
                    'heading'  => $r['Heading'],
                    'ignition' => $r['Ignition'],
                    'location' => ping_place_label($r['Location'], $r['Latitude'] ?? null, $r['Longitude'] ?? null),
                    'odometer' => $r['GPSOdometer'] ?? $r['ECMOdometer'],
                    'lat'      => $r['Latitude'] !== null ? (float) $r['Latitude'] : null,
                    'lng'      => $r['Longitude'] !== null ? (float) $r['Longitude'] : null,
                ];
            }, $pings),
            'total' => $totalPings,
            'truncated' => $totalPings > $CAP,
        ]);
        exit;
    }

    $pageSize = 50;
    $page = max(1, (int) ($_GET['page'] ?? 1));

    // =====================================================================
    // ANCHOR: driver -- one row per (Driver, Day)
    // =====================================================================
    if ($anchor === 'driver') {
        $where = 'WHERE d.ReportDate >= :startDt AND d.ReportDate <= :endDt';
        $params = [':startDt' => $start, ':endDt' => $end];
        $where .= tm_in('d.DriverIDAlpha', $driverV, 'fd', $params);
        $where .= tm_in('d.Terminal', $termV, 'ft', $params);

        // Truck trip totals for each (driver, day), built as its own
        // subquery filtered to the request's date range FIRST (not the
        // whole table) for performance, then LEFT JOINed onto the driver
        // rows by (DriverIDAlpha, day) -- per the report design.
        $tripWhere = 'WHERE t.StartDate >= :tripStartDt AND t.StartDate <= :tripEndDt';
        $tripParams = [':tripStartDt' => $start, ':tripEndDt' => $end];
        combined_apply_zero_value_filters($tripWhere, 't', $excludeZeroMiles, $excludeZeroFuel, $excludeZeroIdleFuel, $excludeZeroPtoFuel);

        $tripParams[':pxS'] = $start; $tripParams[':pxE'] = $end;   // the same zero-value switches for the PerformX side, applied to each driver-day total
        $pxHaving = ''; $pxH = [];
        if ($excludeZeroMiles) $pxH[] = 'SUM(CASE WHEN p.OdometerWentDown = 0 THEN p.Miles END) <> 0';
        if ($excludeZeroFuel) $pxH[] = '(SUM(p.FuelGallons) <> 0 OR SUM(p.FuelLitres) <> 0)';
        if ($excludeZeroIdleFuel) $pxH[] = 'SUM(p.IdleFuelGallons) <> 0';
        if ($excludeZeroPtoFuel) $pxH[] = 'SUM(p.PTOFuelGallons) <> 0';
        if ($pxH) $pxHaving = ' HAVING ' . implode(' AND ', $pxH);
        $tripAggSql = "
            SELECT x.DriverIDAlpha AS TripDriverIDAlpha, CAST(t.StartDate AS DATE) AS TripDay,
                COUNT(*) AS TripCount,
                SUM(CASE WHEN t.Source = 'CSV' AND t.MilesByOdometer IS NOT NULL THEN t.MilesByOdometer ELSE t.MilesCalculated END) AS TotalMiles,
                SUM(CASE WHEN t.Source = 'CSV' AND t.MilesByOdometer IS NOT NULL THEN t.MilesByOdometer * 1.609344 ELSE t.KilometersCalculated END) AS TotalKm,
                SUM(t.FuelG) AS TotalFuelG,
                SUM(t.FuelL) AS TotalFuelL,
                AVG(t.MovingTimePercent) AS AvgMovingPct,
                AVG(t.TotalIdlePercent) AS AvgIdlePct,
                AVG(t.OverSpeedPercent) AS AvgOverSpeedPct,
                AVG(t.FuelEconomyMPG) AS AvgFuelEconomyMpg,
                AVG(t.FuelEconomyL100km) AS AvgFuelEconomyL100km
            FROM dbo.TelematicsTripDriverXref x
            JOIN dbo.vTruckData t ON t.id = x.TruckDataId
            $tripWhere
            GROUP BY x.DriverIDAlpha, CAST(t.StartDate AS DATE)
            UNION ALL
            -- From 2026-11-11 the truck data comes from PeopleNet PerformX and has no trip id, so no trip-driver row: take each driver's own periods (dbo.vPNetPerformX.DriverID, the TMW driver ID) straight from PerformX instead.
            SELECT p.DriverID, CAST(p.StartTime AS DATE),
                COUNT(DISTINCT p.VehicleNumber),
                SUM(CASE WHEN p.OdometerWentDown = 0 THEN p.Miles END),
                SUM(CASE WHEN p.OdometerWentDown = 0 THEN p.Km END),
                SUM(p.FuelGallons), SUM(p.FuelLitres),
                100.0 * SUM(p.MovingHours) / NULLIF(SUM(p.EngineHours), 0),
                100.0 * SUM(p.IdleHours) / NULLIF(SUM(p.EngineHours), 0),
                100.0 * SUM(p.OverSpeedSec) / 3600.0 / NULLIF(SUM(p.EngineHours), 0),
                CASE WHEN SUM(p.FuelGallons) > 0 THEN SUM(CASE WHEN p.OdometerWentDown = 0 THEN p.Miles END) / SUM(p.FuelGallons) END,
                CASE WHEN SUM(CASE WHEN p.OdometerWentDown = 0 THEN p.Km END) > 0 THEN SUM(p.FuelLitres) * 100.0 / SUM(CASE WHEN p.OdometerWentDown = 0 THEN p.Km END) END
            FROM dbo.vPNetPerformX p
            WHERE p.StartTime >= '20261111' AND CAST(p.StartTime AS DATE) >= :pxS AND CAST(p.StartTime AS DATE) <= :pxE AND ISNULL(p.DriverID, '') <> ''
            GROUP BY p.DriverID, CAST(p.StartTime AS DATE)$pxHaving
        ";

        $baseFrom = "
            FROM dbo.PNetDriverData d
            " . COMBINED_VEHICLE_APPLY . "
            LEFT JOIN TripAgg ta ON ta.TripDriverIDAlpha = d.DriverIDAlpha AND ta.TripDay = CAST(d.ReportDate AS DATE)
            $where
        ";

        // ---- Stats (whole filtered set, not just the current page) ----
        $statsRow = combined_run($pdo, "
            ;WITH TripAgg AS ($tripAggSql)
            SELECT
                COUNT(*) AS DayCount,
                COUNT(DISTINCT d.DriverIDAlpha) AS ActiveDrivers,
                SUM(ISNULL(ta.TripCount, 0)) AS SumTrips,
                SUM(ISNULL(ta.TotalMiles, 0)) AS SumMiles,
                SUM(ISNULL(ta.TotalKm, 0)) AS SumKm,
                SUM(ISNULL(ta.TotalFuelG, 0)) AS SumFuelG,
                SUM(ISNULL(ta.TotalFuelL, 0)) AS SumFuelL,
                AVG(ta.AvgMovingPct) AS AvgMovingPct,
                AVG(ta.AvgIdlePct) AS AvgIdlePct,
                AVG(ta.AvgOverSpeedPct) AS AvgOverSpeedPct,
                AVG(ta.AvgFuelEconomyMpg) AS AvgFuelEconomyMpg,
                AVG(ta.AvgFuelEconomyL100km) AS AvgFuelEconomyL100km,
                AVG(CAST(d.TotalScore AS FLOAT)) AS AvgScore
            $baseFrom
        ", $params + $tripParams)->fetch(PDO::FETCH_ASSOC);

        $out = [
            'ok' => true,
            'anchor' => 'driver',
            'stats' => [
                'rowCount'        => (int) ($statsRow['DayCount'] ?? 0),
                'activeDrivers'   => (int) ($statsRow['ActiveDrivers'] ?? 0),
                'tripCount'       => (int) ($statsRow['SumTrips'] ?? 0),
                'totalMiles'      => round((float) ($statsRow['SumMiles'] ?? 0), 1),
                'totalKm'         => round((float) ($statsRow['SumKm'] ?? 0), 1),
                'totalFuelG'      => round((float) ($statsRow['SumFuelG'] ?? 0), 3),
                'totalFuelL'      => round((float) ($statsRow['SumFuelL'] ?? 0), 3),
                'avgMovingPct'    => round((float) ($statsRow['AvgMovingPct'] ?? 0), 2),
                'avgIdlePct'      => round((float) ($statsRow['AvgIdlePct'] ?? 0), 2),
                'avgOverSpeedPct' => round((float) ($statsRow['AvgOverSpeedPct'] ?? 0), 2),
                'avgFuelEconomyMpg' => round((float) ($statsRow['AvgFuelEconomyMpg'] ?? 0), 2),
                'avgFuelEconomyL100km' => round((float) ($statsRow['AvgFuelEconomyL100km'] ?? 0), 2),
                'avgScore'        => round((float) ($statsRow['AvgScore'] ?? 0), 2),
            ],
        ];

        $sortMap = [
            'day' => 'd.ReportDate', 'driver' => 'd.DriverName',
            'tripCount' => 'ta.TripCount', 'totalMiles' => 'ta.TotalMiles', 'totalKm' => 'ta.TotalKm',
            'totalFuelG' => 'ta.TotalFuelG', 'totalFuelL' => 'ta.TotalFuelL',
            'avgMovingPct' => 'ta.AvgMovingPct', 'avgIdlePct' => 'ta.AvgIdlePct', 'avgOverSpeedPct' => 'ta.AvgOverSpeedPct',
            'fuelEconomy' => 'ta.AvgFuelEconomyMpg',
            'fuelEconomyScore' => 'd.FuelEconomyScore', 'overRpmPercent' => 'd.OverRpmPercent',
            'longIdlePercent' => 'd.LongIdlePercent', 'overSpeedPercent' => 'd.OverSpeedPercent',
            'excessSpeedPercent' => 'd.ExcessSpeedPercent',
            'suddenStartAlarms' => 'd.SuddenStartAlarms', 'suddenStopAlarms' => 'd.SuddenStopAlarms',
            'hosViolations' => 'd.HosViolations', 'totalScore' => 'd.TotalScore',
        ];
        $sortKey = combined_str($_GET['sort'] ?? 'day');
        $sortCol = $sortMap[$sortKey] ?? 'd.ReportDate';
        $sortDir = (strtoupper(combined_str($_GET['dir'] ?? 'DESC')) === 'ASC') ? 'ASC' : 'DESC';

        $totalRows = (int) combined_run($pdo, "
            ;WITH TripAgg AS ($tripAggSql)
            SELECT COUNT(*) $baseFrom
        ", $params + $tripParams)->fetchColumn();
        $totalPages = max(1, (int) ceil($totalRows / $pageSize));
        $page = min($page, $totalPages);
        $startRow = ($page - 1) * $pageSize + 1;
        $endRow   = $startRow + $pageSize - 1;

        $rowParams = $params + $tripParams + [':startRow' => $startRow, ':endRow' => $endRow];
        $rows = combined_run($pdo, "
            ;WITH TripAgg AS ($tripAggSql),
            ordered AS (
                SELECT
                    d.id, d.DriverIDAlpha, d.DriverName, d.ReportDate, d.Terminal,
                    d.FuelEconomyScore, d.OverRpmPercent, d.LongIdlePercent, d.OverSpeedPercent,
                    d.ExcessSpeedPercent, d.SuddenStartAlarms, d.SuddenStopAlarms, d.HosViolations, d.TotalScore,
                    vh.VehicleList,
                    ta.TripCount, ta.TotalMiles, ta.TotalKm, ta.TotalFuelG, ta.TotalFuelL,
                    ta.AvgMovingPct, ta.AvgIdlePct, ta.AvgOverSpeedPct,
                    ta.AvgFuelEconomyMpg, ta.AvgFuelEconomyL100km,
                    ROW_NUMBER() OVER (ORDER BY $sortCol $sortDir, d.id $sortDir) AS RowNum
                $baseFrom
            )
            SELECT * FROM ordered WHERE RowNum BETWEEN :startRow AND :endRow ORDER BY RowNum
        ", $rowParams)->fetchAll(PDO::FETCH_ASSOC);

        $out['rows'] = array_map(function ($r) {
            return [
                'driverId'        => $r['DriverIDAlpha'],
                'driver'          => $r['DriverName'] ?: $r['DriverIDAlpha'],
                'day'             => combined_normalize_date($r['ReportDate']),
                'terminal'        => $r['Terminal'],
                'vehicles'        => $r['VehicleList'],
                'tripCount'       => (int) ($r['TripCount'] ?? 0),
                'totalMiles'      => $r['TotalMiles'] !== null ? (float) $r['TotalMiles'] : null,
                'totalKm'         => $r['TotalKm'] !== null ? (float) $r['TotalKm'] : null,
                'totalFuelG'      => $r['TotalFuelG'] !== null ? (float) $r['TotalFuelG'] : null,
                'totalFuelL'      => $r['TotalFuelL'] !== null ? (float) $r['TotalFuelL'] : null,
                'avgMovingPct'    => $r['AvgMovingPct'] !== null ? (float) $r['AvgMovingPct'] : null,
                'avgIdlePct'      => $r['AvgIdlePct'] !== null ? (float) $r['AvgIdlePct'] : null,
                'avgOverSpeedPct' => $r['AvgOverSpeedPct'] !== null ? (float) $r['AvgOverSpeedPct'] : null,
                'fuelEconomyMpg' => $r['AvgFuelEconomyMpg'] !== null ? (float) $r['AvgFuelEconomyMpg'] : null,
                'fuelEconomyL100km' => $r['AvgFuelEconomyL100km'] !== null ? (float) $r['AvgFuelEconomyL100km'] : null,
                'fuelEconomyScore' => $r['FuelEconomyScore'] !== null ? (float) $r['FuelEconomyScore'] : null,
                'overRpmPercent'  => $r['OverRpmPercent'] !== null ? (float) $r['OverRpmPercent'] : null,
                'longIdlePercent' => $r['LongIdlePercent'] !== null ? (float) $r['LongIdlePercent'] : null,
                'overSpeedPercent' => $r['OverSpeedPercent'] !== null ? (float) $r['OverSpeedPercent'] : null,
                'excessSpeedPercent' => $r['ExcessSpeedPercent'] !== null ? (float) $r['ExcessSpeedPercent'] : null,
                'suddenStartAlarms' => $r['SuddenStartAlarms'] !== null ? (int) $r['SuddenStartAlarms'] : null,
                'suddenStopAlarms' => $r['SuddenStopAlarms'] !== null ? (int) $r['SuddenStopAlarms'] : null,
                'hosViolations'   => $r['HosViolations'] !== null ? (int) $r['HosViolations'] : null,
                'totalScore'      => $r['TotalScore'] !== null ? (float) $r['TotalScore'] : null,
            ];
        }, $rows);
        $out['page'] = $page;
        $out['pageSize'] = $pageSize;
        $out['totalRows'] = $totalRows;
        $out['totalPages'] = $totalPages;

        echo json_encode($out);
        exit;
    }

    // =====================================================================
    // ANCHOR: unit -- one row per (Unit, Day)
    // =====================================================================
    $where = 'WHERE StartDate >= :startDt AND StartDate <= :endDt';
    $params = [':startDt' => $start, ':endDt' => $end];
    $where .= tm_in('VehicleNumber', $unitV, 'fu', $params);
    $where .= tm_in('VehicleType', $vehicleTypeV, 'fv', $params);
    combined_apply_asset_filters($where, $params, $assetMake, $assetModel, $assetYear, $engineMake, $engineModel, $cabType);
    combined_apply_zero_value_filters($where, '', $excludeZeroMiles, $excludeZeroFuel, $excludeZeroIdleFuel, $excludeZeroPtoFuel);

    $tripAggSql = "
        SELECT VehicleNumber, StartDate, MAX(VehicleType) AS VehicleType,
            COUNT(*) AS TripCount,
            SUM(CASE WHEN PNetTruckData.Source = 'CSV' AND PNetTruckData.MilesByOdometer IS NOT NULL THEN PNetTruckData.MilesByOdometer ELSE MilesCalculated END) AS TotalMiles,
            SUM(CASE WHEN PNetTruckData.Source = 'CSV' AND PNetTruckData.MilesByOdometer IS NOT NULL THEN PNetTruckData.MilesByOdometer * 1.609344 ELSE KilometersCalculated END) AS TotalKm,
            SUM(FuelG) AS TotalFuelG,
            SUM(FuelL) AS TotalFuelL,
            AVG(MovingTimePercent) AS AvgMovingPct,
            AVG(TotalIdlePercent) AS AvgIdlePct,
            AVG(OverSpeedPercent) AS AvgOverSpeedPct,
            AVG(FuelEconomyMPG) AS AvgFuelEconomyMpg,
            AVG(FuelEconomyL100km) AS AvgFuelEconomyL100km
        FROM dbo.vTruckData AS PNetTruckData " . COMBINED_ASSET_JOIN . "
        $where
        GROUP BY VehicleNumber, StartDate
    ";

    $statsRow = combined_run($pdo, "
        ;WITH TripAgg AS ($tripAggSql)
        SELECT
            COUNT(*) AS UnitDayCount,
            COUNT(DISTINCT VehicleNumber) AS ActiveUnits,
            SUM(TripCount) AS SumTrips,
            SUM(TotalMiles) AS SumMiles,
            SUM(TotalKm) AS SumKm,
            SUM(TotalFuelG) AS SumFuelG,
            SUM(TotalFuelL) AS SumFuelL,
            AVG(AvgMovingPct) AS AvgMovingPct,
            AVG(AvgIdlePct) AS AvgIdlePct,
            AVG(AvgOverSpeedPct) AS AvgOverSpeedPct,
            AVG(AvgFuelEconomyMpg) AS AvgFuelEconomyMpg,
            AVG(AvgFuelEconomyL100km) AS AvgFuelEconomyL100km
        FROM TripAgg
    ", $params)->fetch(PDO::FETCH_ASSOC);

    $out = [
        'ok' => true,
        'anchor' => 'unit',
        'stats' => [
            'rowCount'        => (int) ($statsRow['UnitDayCount'] ?? 0),
            'activeUnits'     => (int) ($statsRow['ActiveUnits'] ?? 0),
            'tripCount'       => (int) ($statsRow['SumTrips'] ?? 0),
            'totalMiles'      => round((float) ($statsRow['SumMiles'] ?? 0), 1),
            'totalKm'         => round((float) ($statsRow['SumKm'] ?? 0), 1),
            'totalFuelG'      => round((float) ($statsRow['SumFuelG'] ?? 0), 3),
            'totalFuelL'      => round((float) ($statsRow['SumFuelL'] ?? 0), 3),
            'avgMovingPct'    => round((float) ($statsRow['AvgMovingPct'] ?? 0), 2),
            'avgIdlePct'      => round((float) ($statsRow['AvgIdlePct'] ?? 0), 2),
            'avgOverSpeedPct' => round((float) ($statsRow['AvgOverSpeedPct'] ?? 0), 2),
            'avgFuelEconomyMpg' => round((float) ($statsRow['AvgFuelEconomyMpg'] ?? 0), 2),
            'avgFuelEconomyL100km' => round((float) ($statsRow['AvgFuelEconomyL100km'] ?? 0), 2),
        ],
    ];

    $sortMap = [
        'day' => 'StartDate', 'unit' => combined_numeric_sort_expr('VehicleNumber'),
        'tripCount' => 'TripCount', 'totalMiles' => 'TotalMiles', 'totalKm' => 'TotalKm',
        'totalFuelG' => 'TotalFuelG', 'totalFuelL' => 'TotalFuelL',
        'avgMovingPct' => 'AvgMovingPct', 'avgIdlePct' => 'AvgIdlePct', 'avgOverSpeedPct' => 'AvgOverSpeedPct',
        'fuelEconomy' => 'AvgFuelEconomyMpg',
    ];
    $sortKey = combined_str($_GET['sort'] ?? 'day');
    $sortCol = $sortMap[$sortKey] ?? 'StartDate';
    $sortDir = (strtoupper(combined_str($_GET['dir'] ?? 'DESC')) === 'ASC') ? 'ASC' : 'DESC';

    $totalRows = (int) combined_run($pdo, "
        ;WITH TripAgg AS ($tripAggSql)
        SELECT COUNT(*) FROM TripAgg
    ", $params)->fetchColumn();
    $totalPages = max(1, (int) ceil($totalRows / $pageSize));
    $page = min($page, $totalPages);
    $startRow = ($page - 1) * $pageSize + 1;
    $endRow   = $startRow + $pageSize - 1;

    $rowParams = $params + [':startRow' => $startRow, ':endRow' => $endRow];
    $rows = combined_run($pdo, "
        ;WITH TripAgg AS ($tripAggSql),
        ordered AS (
            SELECT *, ROW_NUMBER() OVER (ORDER BY $sortCol $sortDir, VehicleNumber $sortDir) AS RowNum
            FROM TripAgg
        )
        SELECT * FROM ordered WHERE RowNum BETWEEN :startRow AND :endRow ORDER BY RowNum
    ", $rowParams)->fetchAll(PDO::FETCH_ASSOC);

    // ---- Driver(s) for each unit-day, resolved via the small, cheap
    // TelematicsTripDriverXref table (NOT dbo.vGPSPosition -- that's the
    // whole point of the xref table) -- one tiny query per page row (at
    // most 50), not per trip and not across the whole filtered range. When
    // exactly one driver touched the unit that day, also pull that driver's
    // own scorecard row for the same day; with more than one driver, the
    // scorecard columns are left null on purpose (see CHANGELOG) rather
    // than guessing whose scorecard applies.
    $mappedRows = [];
    foreach ($rows as $r) {
        $veh = $r['VehicleNumber'];
        // StartDate comes back from PDO/FreeTDS in the same ugly
        // "Sep 14 2026 12:00:00:000AM"-style string as PNetDriverData.ReportDate
        // did (see the Driver Reports Pings-popout-hang fix above) -- a blind
        // substr(...,0,10) on that raw string doesn't give a date, it gives
        // garbage like "Sep 14 202" (chopped mid-year), which is exactly what
        // was showing as the ugly Day label AND being sent back as the 'day'
        // param to unit_day_pings/driver_day_pings, where PHP's DateTime
        // parser read it as day 14 Sep of the YEAR 202 -- a real, parseable,
        // completely wrong date, so the pings query correctly found nothing
        // for year 202 and reported "No GPS pings for this day" even though
        // the actual day (2026) has plenty. combined_normalize_date() handles
        // that FreeTDS format properly before truncating to the plain date.
        $dayOnly = substr((string) combined_normalize_date($r['StartDate']), 0, 10);

        $driverRows = combined_run($pdo, "
            SELECT DISTINCT x.DriverIDAlpha, x.DriverName
            FROM dbo.TelematicsTripDriverXref x
            JOIN dbo.vTruckData t ON t.id = x.TruckDataId
            WHERE t.VehicleNumber = :veh AND CAST(t.StartDate AS DATE) = :day
        ", [':veh' => $veh, ':day' => $dayOnly])->fetchAll(PDO::FETCH_ASSOC);

        if (!$driverRows) {   // PerformX days (from 2026-11-11) have no trip-driver rows: the drivers PerformX had on that truck that day
            try {
                $driverRows = combined_run($pdo, "
                    SELECT DISTINCT DriverID AS DriverIDAlpha, DriverName
                    FROM dbo.vPNetPerformX
                    WHERE VehicleNumber = :veh AND CAST(StartTime AS DATE) = :day AND ISNULL(DriverID, '') <> ''
                ", [':veh' => $veh, ':day' => $dayOnly])->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) { $driverRows = []; }
        }
        $driverCount = count($driverRows);
        $driverNames = array_map(function ($dr) { return $dr['DriverName'] ?: $dr['DriverIDAlpha']; }, $driverRows);
        $driverList = implode(', ', $driverNames);

        $scorecard = [
            'fuelEconomyScore' => null, 'overRpmPercent' => null, 'longIdlePercent' => null,
            'overSpeedPercent' => null, 'excessSpeedPercent' => null,
            'suddenStartAlarms' => null, 'suddenStopAlarms' => null,
            'hosViolations' => null, 'totalScore' => null,
        ];
        if ($driverCount === 1) {
            $soleDriverId = $driverRows[0]['DriverIDAlpha'];
            $sc = combined_run($pdo, "
                SELECT FuelEconomyScore, OverRpmPercent, LongIdlePercent, OverSpeedPercent, ExcessSpeedPercent,
                    SuddenStartAlarms, SuddenStopAlarms, HosViolations, TotalScore
                FROM dbo.PNetDriverData
                WHERE DriverIDAlpha = :driver AND CAST(ReportDate AS DATE) = :day
            ", [':driver' => $soleDriverId, ':day' => $dayOnly])->fetch(PDO::FETCH_ASSOC);
            if ($sc) {
                $scorecard = [
                    'fuelEconomyScore' => $sc['FuelEconomyScore'] !== null ? (float) $sc['FuelEconomyScore'] : null,
                    'overRpmPercent' => $sc['OverRpmPercent'] !== null ? (float) $sc['OverRpmPercent'] : null,
                    'longIdlePercent' => $sc['LongIdlePercent'] !== null ? (float) $sc['LongIdlePercent'] : null,
                    'overSpeedPercent' => $sc['OverSpeedPercent'] !== null ? (float) $sc['OverSpeedPercent'] : null,
                    'excessSpeedPercent' => $sc['ExcessSpeedPercent'] !== null ? (float) $sc['ExcessSpeedPercent'] : null,
                    'suddenStartAlarms' => $sc['SuddenStartAlarms'] !== null ? (int) $sc['SuddenStartAlarms'] : null,
                    'suddenStopAlarms' => $sc['SuddenStopAlarms'] !== null ? (int) $sc['SuddenStopAlarms'] : null,
                    'hosViolations' => $sc['HosViolations'] !== null ? (int) $sc['HosViolations'] : null,
                    'totalScore' => $sc['TotalScore'] !== null ? (float) $sc['TotalScore'] : null,
                ];
            }
        }

        $mappedRows[] = array_merge([
            'unit'            => $veh,
            'day'             => $dayOnly,
            'vehicleType'     => $r['VehicleType'],
            'drivers'         => $driverList,
            'driverCount'     => $driverCount,
            'tripCount'       => (int) $r['TripCount'],
            'totalMiles'      => $r['TotalMiles'] !== null ? (float) $r['TotalMiles'] : null,
            'totalKm'         => $r['TotalKm'] !== null ? (float) $r['TotalKm'] : null,
            'totalFuelG'      => $r['TotalFuelG'] !== null ? (float) $r['TotalFuelG'] : null,
            'totalFuelL'      => $r['TotalFuelL'] !== null ? (float) $r['TotalFuelL'] : null,
            'avgMovingPct'    => $r['AvgMovingPct'] !== null ? (float) $r['AvgMovingPct'] : null,
            'avgIdlePct'      => $r['AvgIdlePct'] !== null ? (float) $r['AvgIdlePct'] : null,
            'avgOverSpeedPct' => $r['AvgOverSpeedPct'] !== null ? (float) $r['AvgOverSpeedPct'] : null,
            'fuelEconomyMpg'  => $r['AvgFuelEconomyMpg'] !== null ? (float) $r['AvgFuelEconomyMpg'] : null,
            'fuelEconomyL100km' => $r['AvgFuelEconomyL100km'] !== null ? (float) $r['AvgFuelEconomyL100km'] : null,
        ], $scorecard);
    }

    $out['rows'] = $mappedRows;
    $out['page'] = $page;
    $out['pageSize'] = $pageSize;
    $out['totalRows'] = $totalRows;
    $out['totalPages'] = $totalPages;

    echo json_encode($out);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => safe_err($e)]);
}
