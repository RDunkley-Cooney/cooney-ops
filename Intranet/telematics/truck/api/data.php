<?php
/**
 * Truck Reports AJAX data endpoint.
 *
 * dbo.PNetTruckData is one row per TRIP (per Rob: "one row per trip, multiple
 * per day"), already a period summary - unlike PNetGPSData this has no
 * Latitude/Longitude and no driver column, so there's no map here and no
 * Driver dimension to filter/group by. Only Unit (VehicleNumber) and date
 * range (StartDate).
 *
 * Modes:
 *   - lookups: Unit dropdown options, scoped to the selected date range
 *   - summary (default): stats + either a flat page of trips (group=none)
 *     or a page of group-summary rows (group=unit|day)
 *   - group_detail: the individual trips inside one expanded group row
 */

// JSON endpoint -- a 401 has to come back as JSON, not an HTML login-page redirect.
define('API_ENDPOINT', true);
require __DIR__ . '/../../../includes/functions.php';
require_page_access_json('telematics-truck');   // a user without this page cannot read or save through its endpoint
require __DIR__ . '/../../_multi.php';
require_once __DIR__ . '/../../_places.php';

header('Content-Type: application/json');

function truck_str($v) {
    return is_string($v) ? trim($v) : '';
}

function truck_valid_date($s) {
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}

function truck_run(PDO $pdo, string $sql, array $params) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function truck_numeric_sort_expr($colExpr) {
    // VehicleNumber is varchar(6) - sort numerically where possible, same
    // reasoning/pattern as the telematics report. SQL Server 2008 has no
    // TRY_CAST, hence the ISNUMERIC guard.
    return "CASE WHEN ISNUMERIC($colExpr) = 1 THEN CAST($colExpr AS INT) ELSE 999999999 END";
}

// Shared "Make/Model/Year/Engine/Cab Type" filter block, appended to $where
// (by reference) wherever the asset dimensions should narrow the result --
// the summary/trend/group queries via $where, and anomalies separately via
// its own $anomWhere, since that mode builds its WHERE from scratch.
function truck_apply_asset_filters(&$whereSql, array &$paramsArr, $assetMake, $assetModel, $assetYear, $engineMake, $engineModel, $cabType) {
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

// Concatenated "Make Model" label used for the Engine group-by dimension --
// a truck's engine isn't fully identified by make or model alone.
const TRUCK_ENGINE_LABEL_EXPR = "LTRIM(RTRIM(ISNULL(va.EngineMake, '') + ' ' + ISNULL(va.EngineModel, '')))";

// What each top-level grouping drills into before it reaches individual trips,
// used by mode=group_detail to decide whether expanding a row shows another
// level of group summaries or trip rows. Anything not listed here (Unit, Day,
// Engine, Cab Type) goes straight to trips, same as before this existed.
const TRUCK_DRILL_CHAINS = [
    'make'  => ['unit'],
    'model' => ['unit'],
    'year'  => ['model', 'cabtype', 'unit'],
];

// The three SQL expressions (GROUP BY, machine key, display label) for a given
// group dimension -- shared by the top-level summary grouping and by
// group_detail's nested drill-down levels, so the two stay in lockstep.
function truck_group_exprs($type) {
    switch ($type) {
        case 'unit':
            return ['VehicleNumber', 'VehicleNumber', 'VehicleNumber'];
        case 'day':
            $e = "CONVERT(varchar(10), StartDate, 120)";
            return ['StartDate', $e, $e];
        case 'make':
            return ['va.Make', 'va.Make', "ISNULL(va.Make, '(No Asset Info)')"];
        case 'model':
            return ['va.Model', 'va.Model', "ISNULL(va.Model, '(No Asset Info)')"];
        case 'year':
            return ['va.[Year]', 'va.[Year]', "ISNULL(CONVERT(varchar(4), va.[Year]), '(No Asset Info)')"];
        case 'engine':
            $e = TRUCK_ENGINE_LABEL_EXPR;
            return [$e, $e, "CASE WHEN $e = '' THEN '(No Asset Info)' ELSE $e END"];
        case 'cabtype':
            return ['va.Type', 'va.Type', "ISNULL(va.Type, '(No Asset Info)')"];
        default:
            return ['VehicleNumber', 'VehicleNumber', 'VehicleNumber'];
    }
}

// Shapes one aggregated group-by row (from either the top-level summary
// grouping or a group_detail drill-down level) into the JSON the front end's
// group table renderer expects.
function truck_map_group_row($g) {
    $miles = (float) $g['TotalMiles'];
    $km = (float) $g['TotalKm'];
    $fuelG = (float) $g['TotalFuelG'];
    $fuelL = (float) $g['TotalFuelL'];
    return [
        'key'             => $g['GroupKey'],
        'label'           => $g['GroupLabel'],
        'tripCount'       => (int) $g['TripCount'],
        'unitCount'       => (int) $g['UnitCount'],
        'totalMiles'      => round($miles, 1),
        'totalKm'         => round($km, 1),
        'totalFuelG'      => round($fuelG, 1),
        'totalFuelL'      => round($fuelL, 1),
        'avgMpg'          => $fuelG > 0 ? round($miles / $fuelG, 2) : 0,
        'avgL100km'       => $km > 0 ? round(($fuelL / $km) * 100, 2) : 0,
        'avgMovingPct'    => round((float) $g['AvgMovingPct'], 1),
        'avgIdlePct'      => round((float) $g['AvgIdlePct'], 1),
        'avgOverSpeedPct' => round((float) $g['AvgOverSpeedPct'], 1),
        'firstTrip'       => $g['FirstTrip'],
        'lastTrip'        => $g['LastTrip'],
    ];
}

// Every column on the table, selected in full for both flat rows and detail
// leaves so the front end's Columns picker can show/hide freely without
// needing a second query shape.
const TRUCK_ALL_COLUMNS = "
    id, PNetTruckData.Source AS Source, WindowHours, OverlapsNextRow, MilesByOdometer, DriverIDs, VehicleNumber, VehicleCompany, VehicleType, StartDateTime, StartDate, EndDateTime, EndDate,
    OdometerStart, OdometerStartKm, OdometerEnd, OdometerEndKm, MilesCalculated, KilometersCalculated,
    FuelG, FuelL, MovingFuelUsedGallons, MovingFuelUsedLitres, PTOFuelG, PTOFuelL,
    ShortIdleFuelG, ShortIdleFuelL, LongIdleFuelG, LongIdleFuelL,
    FuelEconomyMPG, FuelEconomyL100km, MovingFuelEconomyMPG, MovingFuelEconomyL100km,
    TopGearFuelEconomyMPG, TopGearFuelEconomyL100km, CruiseFuelEconomyMPG, CruiseFuelEconomyL100km,
    MovingTimeSeconds, MovingTimeMinutes, MovingTimePercent, EngineTimeSeconds, EngineTimeMinutes, EngineTimePercent,
    ShortIdleTimeSeconds, ShortIdleTimeMinutes, ShortIdlePercent,
    LongIdleTimeSeconds, LongIdleTimeMinutes, LongIdlePercent,
    TotalIdleTimeSeconds, TotalIdleTimeMinutes, TotalIdlePercent,
    PTOTimeSeconds, PTOTimeMinutes, PTOPercent,
    OverSpeedTimeSeconds, OverSpeedTimeMinutes, OverSpeedPercent,
    ExcessSpeedTimeSeconds, ExcessSpeedTimeMinutes, ExcessSpeedPercent,
    OverRpmTimeSeconds, OverRpmTimeMinutes, OverRpmPercent,
    TopGearTimeSeconds, TopGearTimeMinutes, TopGearTimePercent, CruiseTimePercent,
    BrakeApplications, BrakeAppliedMile, BrakeAppliedKm,
    SeatBeltPercent, SeatBeltReportedPercent, FuelLevel1Percent, FuelLevel2Percent, ExhaustFuelTankLevelPercent,
    Notes,
    va.Make, va.Model, va.Type AS CabType, va.[Year] AS AssetYear, va.EngineMake, va.EngineModel,
    drv.DriverList
";

// Every query joins to this - a truck's Make/Model/Cab Type/Year/Engine, kept
// in its own manually-maintained table (dbo.VehicleAssetInfo) rather than the
// telematics import feed, since it doesn't come from the GPS/ELD data at all.
// LEFT JOIN because not every unit will have an asset record yet, and it's
// 1:1 on Number so it can never duplicate PNetTruckData rows.
const TRUCK_ASSET_JOIN = 'LEFT JOIN dbo.VehicleAssetInfo va ON va.Number = PNetTruckData.VehicleNumber';

// dbo.PNetTruckData has no driver column at all (see file header) -- who was
// actually driving a given trip's vehicle is precomputed into
// dbo.TelematicsTruckTripDrivers (one row per trip, keyed by PNetTruckData.id)
// by a scheduled SQL Server job instead of recomputed live on every request --
// see sql/13_Create-Telematics-Derived-Tables.sql and
// sql/14_Create-Telematics-Refresh-Procedures.sql. This used to be a
// correlated OUTER APPLY straight against dbo.vGPSPosition (one execution per
// row returned); now it's a plain LEFT JOIN on a primary key, same result,
// far less work per page load. LEFT JOIN (not INNER) because a trip that's
// been imported since the last refresh run won't have a derived row yet --
// it'll just show a blank Driver(s) column until the next scheduled refresh
// catches up, rather than disappearing from the report entirely.
// DriverList is still comma-separated and never narrowed to "the" driver --
// see 14_...'s comments for why (a mid-trip driver swap, or a bad/unassigned
// driver tag on some pings, can genuinely mean more than one). Used only
// where TRUCK_ALL_COLUMNS is selected (flat trips, group_detail leaf trips,
// anomalies) -- never in the group-summary/lookup queries, since "who drove"
// is a per-trip fact, not something that aggregates meaningfully across many
// trips.
const TRUCK_DRIVER_APPLY = '
    LEFT JOIN dbo.TelematicsTruckTripDrivers drv ON drv.TruckDataId = PNetTruckData.id
';

// PerformX rows carry the TMW IDs of the drivers logged in to the truck that day (DriverIDs, comma separated), not a trip-driver row: name them from the Drivers list / payroll cross-reference.
function truck_tmw_names($ids) {
    static $map = null;
    $ids = array_filter(array_map('trim', explode(',', (string)$ids)), 'strlen');
    if (!$ids) return null;
    if ($map === null) {
        $map = [];
        try {
            $pdo = get_pdo();
            foreach (['SELECT [Emp #] AS k, Driver AS n FROM dbo.DriverAssetInfo', 'SELECT TMWDriverID AS k, EmployeeName AS n FROM dbo.PayrollEmployeeXref'] as $q) {
                try { foreach ($pdo->query($q)->fetchAll(PDO::FETCH_ASSOC) as $r) { $k = strtoupper(trim((string)$r['k'])); if ($k !== '' && trim((string)$r['n']) !== '' && !isset($map[$k])) $map[$k] = trim((string)$r['n']); } } catch (Throwable $e) { }
            }
        } catch (Throwable $e) { }
    }
    return implode(', ', array_map(function ($i) use ($map) { return $map[strtoupper($i)] ?? $i; }, $ids));
}

// ---- Shared row shaping ----
function truck_map_row($r) {
    return [
        'id'                     => $r['id'] === null ? null : (int) $r['id'],   // NULL on PerformX rows: the trip is keyed by unit + start
        'source'                 => $r['Source'] ?? null,
        'windowHours'            => $r['WindowHours'] ?? null,
        'unit'                   => $r['VehicleNumber'],
        'vehicleCompany'         => $r['VehicleCompany'],
        'vehicleType'            => $r['VehicleType'],
        'start'                  => $r['StartDateTime'],
        'end'                    => $r['EndDateTime'],
        'odometerStart'          => $r['OdometerStart'],
        'odometerStartKm'        => $r['OdometerStartKm'],
        'odometerEnd'            => $r['OdometerEnd'],
        'odometerEndKm'          => $r['OdometerEndKm'],
        'miles'                  => (($r['Source'] ?? '') === 'CSV' && ($r['MilesByOdometer'] ?? null) !== null) ? $r['MilesByOdometer'] : $r['MilesCalculated'],   // CSV Distance can be short; the odometer figure is right
        'km'                     => (($r['Source'] ?? '') === 'CSV' && ($r['MilesByOdometer'] ?? null) !== null) ? round($r['MilesByOdometer'] * 1.609344, 1) : $r['KilometersCalculated'],
        'fuelG'                  => $r['FuelG'],
        'fuelL'                  => $r['FuelL'],
        'movingFuelG'            => $r['MovingFuelUsedGallons'],
        'movingFuelL'            => $r['MovingFuelUsedLitres'],
        'ptoFuelG'               => $r['PTOFuelG'],
        'ptoFuelL'               => $r['PTOFuelL'],
        'shortIdleFuelG'         => $r['ShortIdleFuelG'],
        'shortIdleFuelL'         => $r['ShortIdleFuelL'],
        'longIdleFuelG'          => $r['LongIdleFuelG'],
        'longIdleFuelL'          => $r['LongIdleFuelL'],
        'fuelEconomyMpg'         => ((float)$r['FuelG'] == 0 && (float)$r['FuelL'] == 0) ? null : $r['FuelEconomyMPG'],   // a truck that sends no fuel: blank, not 0
        'fuelEconomyL100km'      => ((float)$r['FuelG'] == 0 && (float)$r['FuelL'] == 0) ? null : $r['FuelEconomyL100km'],
        'movingFuelEconomyMpg'   => $r['MovingFuelEconomyMPG'],
        'movingFuelEconomyL100km' => $r['MovingFuelEconomyL100km'],
        'topGearFuelEconomyMpg'  => $r['TopGearFuelEconomyMPG'],
        'topGearFuelEconomyL100km' => $r['TopGearFuelEconomyL100km'],
        'cruiseFuelEconomyMpg'   => $r['CruiseFuelEconomyMPG'],
        'cruiseFuelEconomyL100km' => $r['CruiseFuelEconomyL100km'],
        'movingTimeMin'          => $r['MovingTimeMinutes'],
        'movingTimePct'          => $r['MovingTimePercent'],
        'engineTimeMin'          => $r['EngineTimeMinutes'],
        'engineTimePct'          => $r['EngineTimePercent'],
        'shortIdleMin'           => $r['ShortIdleTimeMinutes'],
        'shortIdlePct'           => $r['ShortIdlePercent'],
        'longIdleMin'            => $r['LongIdleTimeMinutes'],
        'longIdlePct'            => $r['LongIdlePercent'],
        'totalIdleMin'           => $r['TotalIdleTimeMinutes'],
        'totalIdlePct'           => $r['TotalIdlePercent'],
        'ptoMin'                 => $r['PTOTimeMinutes'],
        'ptoPct'                 => $r['PTOPercent'],
        'overSpeedMin'           => $r['OverSpeedTimeMinutes'],
        'overSpeedPct'           => $r['OverSpeedPercent'],
        'excessSpeedMin'         => $r['ExcessSpeedTimeMinutes'],
        'excessSpeedPct'         => $r['ExcessSpeedPercent'],
        'overRpmMin'             => $r['OverRpmTimeMinutes'],
        'overRpmPct'             => $r['OverRpmPercent'],
        'topGearMin'             => $r['TopGearTimeMinutes'],
        'topGearPct'             => $r['TopGearTimePercent'],
        'cruisePct'              => $r['CruiseTimePercent'],
        'brakeApplications'      => $r['BrakeApplications'],
        'brakeAppliedMile'       => $r['BrakeAppliedMile'],
        'brakeAppliedKm'         => $r['BrakeAppliedKm'],
        'seatBeltPct'            => $r['SeatBeltPercent'],
        'seatBeltReportedPct'    => $r['SeatBeltReportedPercent'],
        'fuelLevel1Pct'          => $r['FuelLevel1Percent'],
        'fuelLevel2Pct'          => $r['FuelLevel2Percent'],
        'exhaustFuelTankPct'     => $r['ExhaustFuelTankLevelPercent'],
        'notes'                  => $r['Notes'],
        'make'                   => $r['Make'] ?? null,
        'model'                  => $r['Model'] ?? null,
        'cabType'                => $r['CabType'] ?? null,
        'assetYear'              => $r['AssetYear'] ?? null,
        'engineMake'             => $r['EngineMake'] ?? null,
        'engineModel'            => $r['EngineModel'] ?? null,
        'drivers'                => trim((string)($r['DriverList'] ?? '')) !== '' ? $r['DriverList'] : truck_tmw_names($r['DriverIDs'] ?? ''),
    ];
}

try {
    $start  = truck_str($_GET['start'] ?? '');
    $end    = truck_str($_GET['end'] ?? '');
    // Unit and Vehicle Type are multi-select: "a|b|c" (or ALL / empty for no filter)
    $unitV  = tm_vals($_GET['unit'] ?? '');
    $vehicleTypeV = tm_vals($_GET['vehicleType'] ?? '');
    // Asset dimensions, from dbo.VehicleAssetInfo (make/model/year/engine/cab type) --
    // manually-maintained truck attributes, joined in below, separate from anything
    // the telematics import feed itself reports.
    $assetMake   = truck_str($_GET['assetMake'] ?? '');
    $assetModel  = truck_str($_GET['assetModel'] ?? '');
    $assetYear   = truck_str($_GET['assetYear'] ?? '');
    $engineMake  = truck_str($_GET['engineMake'] ?? '');
    $engineModel = truck_str($_GET['engineModel'] ?? '');
    $cabType     = truck_str($_GET['cabType'] ?? '');
    $excludeZeroMiles = (truck_str($_GET['excludeZeroMiles'] ?? '0') === '1');
    $excludeZeroFuel = (truck_str($_GET['excludeZeroFuel'] ?? '0') === '1');
    $excludeZeroIdleFuel = (truck_str($_GET['excludeZeroIdleFuel'] ?? '0') === '1');
    $excludeZeroPtoFuel = (truck_str($_GET['excludeZeroPtoFuel'] ?? '0') === '1');
    $mode   = truck_str($_GET['mode'] ?? 'summary');
    $group  = truck_str($_GET['group'] ?? 'none');
    if (!in_array($group, ['none', 'unit', 'day', 'make', 'model', 'year', 'engine', 'cabtype'], true)) {
        $group = 'none';
    }
    $assetJoin = TRUCK_ASSET_JOIN;

    if (!truck_valid_date($start) || !truck_valid_date($end)) {
        $y = (new DateTime('yesterday'))->format('Y-m-d');
        $start = $y;
        $end = $y;
    }
    if ($start > $end) {
        [$start, $end] = [$end, $start];
    }

    $pdo = get_pdo();

    // ---- Date-only WHERE, used by lookups (dropdowns scoped to range only,
    // cross-filtered by whichever OTHER Asset Selection is currently active) ----
    $dateWhere = 'WHERE StartDate >= :startDt AND StartDate <= :endDt';
    $dateParams = [':startDt' => $start, ':endDt' => $end];

    if ($mode === 'lookups') {
        $numericUnitOrder = truck_numeric_sort_expr('VehicleNumber');

        $unitsWhere = $dateWhere;
        $unitsParams = $dateParams;
        $unitsWhere .= tm_in('VehicleType', $vehicleTypeV, 'fv', $unitsParams);
        $units = truck_run($pdo, "
            SELECT DISTINCT VehicleNumber,
                $numericUnitOrder AS SortKey
            FROM dbo.vTruckData AS PNetTruckData $assetJoin
            $unitsWhere AND VehicleNumber IS NOT NULL AND VehicleNumber <> ''
            ORDER BY SortKey
        ", $unitsParams)->fetchAll(PDO::FETCH_COLUMN);

        $typesWhere = $dateWhere;
        $typesParams = $dateParams;
        $typesWhere .= tm_in('VehicleNumber', $unitV, 'fu', $typesParams);
        $vehicleTypes = truck_run($pdo, "
            SELECT DISTINCT VehicleType
            FROM dbo.vTruckData AS PNetTruckData $assetJoin
            $typesWhere AND VehicleType IS NOT NULL AND VehicleType <> ''
            ORDER BY VehicleType
        ", $typesParams)->fetchAll(PDO::FETCH_COLUMN);

        // Asset-dimension dropdowns (Make/Model/Year/Engine Make/Engine Model/Cab
        // Type), from dbo.VehicleAssetInfo via $assetJoin. Each is cross-filtered by
        // the date range, unit/vehicleType, and every OTHER currently-selected asset
        // dimension (but not itself), same "narrow the other pickers" behavior as
        // units/vehicleTypes above.
        $assetLookup = function ($column, $skip) use ($pdo, $assetJoin, $dateWhere, $dateParams, $unitV, $vehicleTypeV, $assetMake, $assetModel, $assetYear, $engineMake, $engineModel, $cabType) {
            $w = $dateWhere;
            $p = $dateParams;
            $w .= tm_in('VehicleNumber', $unitV, 'fu', $p);
            $w .= tm_in('VehicleType', $vehicleTypeV, 'fv', $p);
            truck_apply_asset_filters(
                $w, $p,
                $skip === 'assetMake' ? '' : $assetMake,
                $skip === 'assetModel' ? '' : $assetModel,
                $skip === 'assetYear' ? '' : $assetYear,
                $skip === 'engineMake' ? '' : $engineMake,
                $skip === 'engineModel' ? '' : $engineModel,
                $skip === 'cabType' ? '' : $cabType
            );
            return truck_run($pdo, "
                SELECT DISTINCT $column
                FROM dbo.vTruckData AS PNetTruckData $assetJoin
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
            'units' => $units,
            'vehicleTypes' => $vehicleTypes,
            'assetMakes' => $assetMakes,
            'assetModels' => $assetModels,
            'assetYears' => $assetYears,
            'engineMakes' => $engineMakes,
            'engineModels' => $engineModels,
            'cabTypes' => $cabTypes,
        ]);
        exit;
    }

    // =====================================================================
    // MODE: trip_pings — the raw dbo.vGPSPosition pings for one specific
    // trip's vehicle, inside that trip's own StartDateTime-EndDateTime
    // window. This is the "then get the GPS points data" half of the
    // Driver(s) column: that column collapses the same pings down to a
    // comma-separated driver list, this mode returns them one row per ping
    // (time, driver tag, speed, odometer, lat/lng) so a trip can be traced
    // point-by-point without leaving the Truck report.
    // =====================================================================
    if ($mode === 'trip_pings') {
        $tripId = (int) ($_GET['tripId'] ?? 0);
        $pu = truck_str($_GET['unit'] ?? ''); $ps = truck_str($_GET['s'] ?? ''); $pe = truck_str($_GET['e'] ?? '');
        if ($tripId <= 0 && ($pu === '' || $ps === '' || $pe === '')) {
            echo json_encode(['ok' => false, 'error' => 'A trip (id, or unit and start and end) is required.']);
            exit;
        }
        // PerformX rows have no id: the trip is its unit and its start / end
        $trip = $tripId > 0 ? truck_run($pdo, "
            SELECT VehicleNumber, StartDateTime, EndDateTime
            FROM dbo.vTruckData AS PNetTruckData
            WHERE id = :id
        ", [':id' => $tripId])->fetch(PDO::FETCH_ASSOC) : ['VehicleNumber' => $pu, 'StartDateTime' => $ps, 'EndDateTime' => $pe];

        if (!$trip) {
            echo json_encode(['ok' => true, 'unit' => null, 'tripStart' => null, 'tripEnd' => null, 'rows' => [], 'total' => 0, 'truncated' => false]);
            exit;
        }

        $CAP = 2000;
        $pingParams = [
            ':unit' => $trip['VehicleNumber'],
            ':s'    => $trip['StartDateTime'],
            ':e'    => $trip['EndDateTime'],
        ];
        $totalPings = (int) truck_run($pdo, "
            SELECT COUNT(*) FROM dbo.vGPSPosition
            WHERE VehicleNumber = :unit AND GPSDateTime >= :s AND GPSDateTime <= :e
        ", $pingParams)->fetchColumn();

        $pings = truck_run($pdo, "
            SELECT TOP ($CAP)
                GPSDateTime, DriverIDAlpha, DriverName, GPSSpeed, ECMSpeed, Heading, Ignition, Location,
                GPSOdometer, ECMOdometer, Latitude, Longitude
            FROM dbo.vGPSPosition
            WHERE VehicleNumber = :unit AND GPSDateTime >= :s AND GPSDateTime <= :e
            ORDER BY GPSDateTime ASC
        ", $pingParams)->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'ok' => true,
            'unit' => $trip['VehicleNumber'],
            'tripStart' => $trip['StartDateTime'],
            'tripEnd' => $trip['EndDateTime'],
            'rows' => array_map(function ($r) {
                return [
                    'time'     => $r['GPSDateTime'],
                    'driverId' => $r['DriverIDAlpha'],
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

    // ---- Shared WHERE (date range + Asset Selections) ----
    $where = $dateWhere;
    $params = $dateParams;
    $where .= tm_in('VehicleNumber', $unitV, 'fu', $params);
    $where .= tm_in('VehicleType', $vehicleTypeV, 'fv', $params);
    if ($excludeZeroMiles) {
        $where .= ' AND MilesCalculated <> 0';
    }
    if ($excludeZeroFuel) {
        $where .= ' AND (FuelG <> 0 OR FuelL <> 0)';
    }
    if ($excludeZeroIdleFuel) {
        $where .= ' AND ((ShortIdleFuelG + LongIdleFuelG) <> 0 OR (ShortIdleFuelL + LongIdleFuelL) <> 0)';
    }
    if ($excludeZeroPtoFuel) {
        $where .= ' AND (PTOFuelG <> 0 OR PTOFuelL <> 0)';
    }
    truck_apply_asset_filters($where, $params, $assetMake, $assetModel, $assetYear, $engineMake, $engineModel, $cabType);
    // Totals and averages: each CSV row (before 2026-11-11) covers 48 hours and a new one starts every day, so every hour is in two rows. Only every other day's CSV rows are totalled (they join up without overlap); PerformX rows (one per truck per day) don't overlap. Trip lists still show every row.
    $whereAgg = $where . " AND (PNetTruckData.Source <> 'CSV' OR DATEDIFF(day, '20000101', PNetTruckData.StartDateTime) % 2 = 0)";

    // =====================================================================
    // MODE: trend — one row per day across the full selected range (not
    // paginated, independent of the table's own group/sort/page state) for
    // the trend charts above the table. Same per-day aggregate shape as the
    // group=day summary below, just unbounded by page size.
    // =====================================================================
    if ($mode === 'trend') {
        $CAP = 400; // ~13 months of days - generous for any realistic date range
        $rows = truck_run($pdo, "
            SELECT TOP ($CAP)
                CONVERT(varchar(10), StartDate, 120) AS Day,
                COUNT(*) AS TripCount,
                COUNT(DISTINCT VehicleNumber) AS ActiveUnits,
                SUM(CASE WHEN PNetTruckData.Source = 'CSV' AND PNetTruckData.MilesByOdometer IS NOT NULL THEN PNetTruckData.MilesByOdometer ELSE MilesCalculated END) AS TotalMiles,
                SUM(CASE WHEN PNetTruckData.Source = 'CSV' AND PNetTruckData.MilesByOdometer IS NOT NULL THEN PNetTruckData.MilesByOdometer * 1.609344 ELSE KilometersCalculated END) AS TotalKm,
                SUM(FuelG) AS TotalFuelG,
                SUM(FuelL) AS TotalFuelL,
                AVG(MovingTimePercent) AS AvgMovingPct,
                AVG(TotalIdlePercent) AS AvgIdlePct,
                AVG(OverSpeedPercent) AS AvgOverSpeedPct
            FROM dbo.vTruckData AS PNetTruckData $assetJoin
            $whereAgg
            GROUP BY StartDate
            ORDER BY StartDate ASC
        ", $params)->fetchAll(PDO::FETCH_ASSOC);

        $days = array_map(function ($r) {
            $miles = (float) $r['TotalMiles'];
            $km = (float) $r['TotalKm'];
            $fuelG = (float) $r['TotalFuelG'];
            $fuelL = (float) $r['TotalFuelL'];
            return [
                'day'             => $r['Day'],
                'tripCount'       => (int) $r['TripCount'],
                'activeUnits'     => (int) $r['ActiveUnits'],
                'totalMiles'      => round($miles, 1),
                'totalKm'         => round($km, 1),
                'totalFuelG'      => round($fuelG, 1),
                'totalFuelL'      => round($fuelL, 1),
                // Same distance-weighted-per-day reasoning as the fleet stat bar,
                // just scoped to that one day's trips rather than the whole range.
                'avgMpg'          => $fuelG > 0 ? round($miles / $fuelG, 2) : 0,
                'avgL100km'       => $km > 0 ? round(($fuelL / $km) * 100, 2) : 0,
                'avgMovingPct'    => round((float) $r['AvgMovingPct'], 1),
                'avgIdlePct'      => round((float) $r['AvgIdlePct'], 1),
                'avgOverSpeedPct' => round((float) $r['AvgOverSpeedPct'], 1),
            ];
        }, $rows);

        echo json_encode(['ok' => true, 'days' => $days, 'truncated' => count($rows) >= $CAP]);
        exit;
    }

    // =====================================================================
    // MODE: anomalies — trips where a time/activity figure and its matching
    // fuel figure don't add up: distance vs. total fuel, PTO time vs. PTO
    // fuel, and idle time vs. idle fuel, in both directions (activity with no
    // fuel, or fuel with no activity). Deliberately ignores the excludeZeroMiles/
    // excludeZeroFuel/excludeZeroIdleFuel/excludeZeroPtoFuel toggles (those filters
    // would hide exactly the anomalies this is looking for) but still respects the
    // current date range and Asset Selection.
    // =====================================================================
    if ($mode === 'anomalies') {
        $anomWhere = $dateWhere;
        $anomParams = $dateParams;
        $anomWhere .= tm_in('VehicleNumber', $unitV, 'fu', $anomParams);
        $anomWhere .= tm_in('VehicleType', $vehicleTypeV, 'fv', $anomParams);
        truck_apply_asset_filters($anomWhere, $anomParams, $assetMake, $assetModel, $assetYear, $engineMake, $engineModel, $cabType);
        $anomWhere .= ' AND (
            (MilesCalculated = 0 AND (FuelG > 0 OR FuelL > 0))
            OR
            (MilesCalculated > 0 AND FuelG = 0 AND FuelL = 0)
            OR
            (PTOTimeMinutes > 0 AND PTOFuelG = 0 AND PTOFuelL = 0)
            OR
            (TotalIdleTimeMinutes > 0 AND (ShortIdleFuelG + LongIdleFuelG) = 0 AND (ShortIdleFuelL + LongIdleFuelL) = 0)
        )';

        $CAP = 500;
        $totalAnomalies = (int) truck_run($pdo, "SELECT COUNT(*) FROM dbo.vTruckData AS PNetTruckData $assetJoin $anomWhere", $anomParams)->fetchColumn();

        $rawRows = truck_run($pdo, "
            SELECT TOP ($CAP) " . TRUCK_ALL_COLUMNS . "
            FROM dbo.vTruckData AS PNetTruckData $assetJoin " . TRUCK_DRIVER_APPLY . "
            $anomWhere
            ORDER BY StartDateTime DESC
        ", $anomParams)->fetchAll(PDO::FETCH_ASSOC);

        // A single trip can trip more than one of these at once (e.g. 0 miles
        // AND idle time with no fuel), so collect every rule it matches rather
        // than picking just one.
        $mapped = [];
        foreach ($rawRows as $r) {
            $row = truck_map_row($r);
            $types = [];
            if ((float) $r['MilesCalculated'] === 0.0 && ((float) $r['FuelG'] > 0 || (float) $r['FuelL'] > 0)) {
                $types[] = 'zeroMilesWithFuel';
            }
            if ((float) $r['MilesCalculated'] > 0 && (float) $r['FuelG'] === 0.0 && (float) $r['FuelL'] === 0.0) {
                $types[] = 'zeroFuelWithMiles';
            }
            if ((float) $r['PTOTimeMinutes'] > 0 && (float) $r['PTOFuelG'] === 0.0 && (float) $r['PTOFuelL'] === 0.0) {
                $types[] = 'ptoTimeNoFuel';
            }
            if ((float) $r['TotalIdleTimeMinutes'] > 0
                && ((float) $r['ShortIdleFuelG'] + (float) $r['LongIdleFuelG']) === 0.0
                && ((float) $r['ShortIdleFuelL'] + (float) $r['LongIdleFuelL']) === 0.0) {
                $types[] = 'idleTimeNoFuel';
            }
            $row['anomalyTypes'] = $types;
            $mapped[] = $row;
        }

        echo json_encode([
            'ok' => true,
            'rows' => $mapped,
            'total' => $totalAnomalies,
            'truncated' => $totalAnomalies > $CAP,
        ]);
        exit;
    }

    // =====================================================================
    // MODE: missing_assets — units that show up in PNetTruckData (current date
    // range + Unit/Type Asset Selection) but have no matching row in
    // dbo.VehicleAssetInfo yet, so they show as "(No Asset Info)" in every
    // Make/Model/Year/Engine/Cab Type filter and grouping. Deliberately
    // ignores the Asset Details filters (assetMake/etc.) -- a truck with no
    // asset row can never match any of those, so applying them would always
    // return zero results -- and ignores the 0-Mile/0-Fuel/etc. toggles too,
    // same reasoning as Anomalies.
    // =====================================================================
    if ($mode === 'missing_assets') {
        $missingWhere = $dateWhere;
        $missingParams = $dateParams;
        $missingWhere .= tm_in('VehicleNumber', $unitV, 'fu', $missingParams);
        $missingWhere .= tm_in('VehicleType', $vehicleTypeV, 'fv', $missingParams);
        $missingWhere .= ' AND NOT EXISTS (SELECT 1 FROM dbo.VehicleAssetInfo va WHERE va.Number = PNetTruckData.VehicleNumber)';

        $numericUnitOrder = truck_numeric_sort_expr('VehicleNumber');
        $rows = truck_run($pdo, "
            SELECT
                VehicleNumber,
                MAX(VehicleType) AS VehicleType,
                COUNT(*) AS TripCount,
                MAX(StartDateTime) AS LastTrip,
                $numericUnitOrder AS SortKey
            FROM dbo.vTruckData AS PNetTruckData
            $missingWhere
            GROUP BY VehicleNumber
            ORDER BY SortKey
        ", $missingParams)->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'ok' => true,
            'rows' => array_map(function ($r) {
                return [
                    'unit'        => $r['VehicleNumber'],
                    'vehicleType' => $r['VehicleType'],
                    'tripCount'   => (int) $r['TripCount'],
                    'lastTrip'    => $r['LastTrip'],
                ];
            }, $rows),
            'total' => count($rows),
        ]);
        exit;
    }

    // =====================================================================
    // MODE: group_detail — what's inside one expanded group row. Takes
    // groupPath: a JSON array of {type, value} ancestor selections, oldest
    // first (e.g. [{"type":"year","value":"2022"},{"type":"model","value":"579"}]
    // for a Model row expanded inside a Year group). Some top-level groupings
    // drill through intermediate dimensions before reaching individual trips
    // -- Make/Model group straight to Unit; Year groups to Model, then Cab
    // Type, then Unit -- per TRUCK_DRILL_CHAINS below. Everything else
    // (Unit/Day/Engine/Cab Type) has no chain, so expanding it goes straight
    // to trip rows, exactly as before this was generalized.
    // =====================================================================
    if ($mode === 'group_detail') {
        $groupPath = json_decode($_GET['groupPath'] ?? '', true);
        if (!is_array($groupPath) || !count($groupPath)) {
            // Back-compat with the old single-level groupType/groupValue params.
            $legacyType = truck_str($_GET['groupType'] ?? 'unit');
            if (!in_array($legacyType, ['unit', 'day', 'make', 'model', 'year', 'engine', 'cabtype'], true)) {
                $legacyType = 'unit';
            }
            $groupPath = [['type' => $legacyType, 'value' => truck_str($_GET['groupValue'] ?? '')]];
        }

        $detailWhere = $where;
        $detailParams = $params;
        foreach ($groupPath as $i => $anc) {
            $ancType = is_array($anc) ? ($anc['type'] ?? '') : '';
            $ancValue = is_array($anc) ? (string) ($anc['value'] ?? '') : '';
            $p = ":anc$i";
            if ($ancType === 'unit') {
                $detailWhere .= " AND VehicleNumber = $p";
                $detailParams[$p] = $ancValue;
            } elseif ($ancType === 'day') {
                $detailWhere .= " AND StartDate = $p";
                $detailParams[$p] = $ancValue;
            } elseif ($ancType === 'make') {
                $detailWhere .= $ancValue === '' ? ' AND va.Make IS NULL' : " AND va.Make = $p";
                if ($ancValue !== '') { $detailParams[$p] = $ancValue; }
            } elseif ($ancType === 'model') {
                $detailWhere .= $ancValue === '' ? ' AND va.Model IS NULL' : " AND va.Model = $p";
                if ($ancValue !== '') { $detailParams[$p] = $ancValue; }
            } elseif ($ancType === 'year') {
                $detailWhere .= $ancValue === '' ? ' AND va.[Year] IS NULL' : " AND va.[Year] = $p";
                if ($ancValue !== '') { $detailParams[$p] = $ancValue; }
            } elseif ($ancType === 'engine') {
                // TRUCK_ENGINE_LABEL_EXPR never returns NULL (ISNULL'd to '' internally).
                $detailWhere .= ' AND ' . TRUCK_ENGINE_LABEL_EXPR . " = $p";
                $detailParams[$p] = $ancValue;
            } elseif ($ancType === 'cabtype') {
                $detailWhere .= $ancValue === '' ? ' AND va.Type IS NULL' : " AND va.Type = $p";
                if ($ancValue !== '') { $detailParams[$p] = $ancValue; }
            }
        }

        $topType = $groupPath[0]['type'] ?? 'unit';
        $chain = TRUCK_DRILL_CHAINS[$topType] ?? [];
        $depthAfterTop = count($groupPath) - 1;

        if ($depthAfterTop < count($chain)) {
            // Not at the bottom of this grouping's drill chain yet -- return
            // another level of group summaries instead of trips.
            $nextType = $chain[$depthAfterTop];
            [$byExpr, $keyExpr, $labelExpr] = truck_group_exprs($nextType);

            $CAP = 500;
            $groupRows = truck_run($pdo, "
                SELECT TOP ($CAP)
                    $keyExpr AS GroupKey,
                    $labelExpr AS GroupLabel,
                    COUNT(*) AS TripCount,
                    COUNT(DISTINCT VehicleNumber) AS UnitCount,
                    SUM(CASE WHEN PNetTruckData.Source = 'CSV' AND PNetTruckData.MilesByOdometer IS NOT NULL THEN PNetTruckData.MilesByOdometer ELSE MilesCalculated END) AS TotalMiles,
                    SUM(CASE WHEN PNetTruckData.Source = 'CSV' AND PNetTruckData.MilesByOdometer IS NOT NULL THEN PNetTruckData.MilesByOdometer * 1.609344 ELSE KilometersCalculated END) AS TotalKm,
                    SUM(FuelG) AS TotalFuelG,
                    SUM(FuelL) AS TotalFuelL,
                    AVG(MovingTimePercent) AS AvgMovingPct,
                    AVG(TotalIdlePercent) AS AvgIdlePct,
                    AVG(OverSpeedPercent) AS AvgOverSpeedPct,
                    MIN(StartDateTime) AS FirstTrip,
                    MAX(EndDateTime) AS LastTrip
                FROM dbo.vTruckData AS PNetTruckData $assetJoin
                $detailWhere
                GROUP BY $byExpr
                ORDER BY $labelExpr
            ", $detailParams)->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                'ok' => true,
                'kind' => 'groups',
                'nextType' => $nextType,
                'groups' => array_map('truck_map_group_row', $groupRows),
                'truncated' => count($groupRows) >= $CAP,
            ]);
            exit;
        }

        // Bottom of the chain (or a grouping with no chain at all) -- individual trips.
        $CAP = 500;
        $totalInGroup = (int) truck_run($pdo, "SELECT COUNT(*) FROM dbo.vTruckData AS PNetTruckData $assetJoin $detailWhere", $detailParams)->fetchColumn();

        $rows = truck_run($pdo, "
            SELECT TOP ($CAP) " . TRUCK_ALL_COLUMNS . "
            FROM dbo.vTruckData AS PNetTruckData $assetJoin " . TRUCK_DRIVER_APPLY . "
            $detailWhere
            ORDER BY StartDateTime ASC
        ", $detailParams)->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'ok' => true,
            'kind' => 'trips',
            'rows' => array_map('truck_map_row', $rows),
            'totalInGroup' => $totalInGroup,
            'truncated' => $totalInGroup > $CAP,
        ]);
        exit;
    }

    // =====================================================================
    // MODE: summary — stats, and either flat trip rows or group summaries
    // =====================================================================
    $statsRow = truck_run($pdo, "
        SELECT
            COUNT(*) AS TripCount,
            COUNT(DISTINCT VehicleNumber) AS ActiveUnits,
            SUM(CASE WHEN PNetTruckData.Source = 'CSV' AND PNetTruckData.MilesByOdometer IS NOT NULL THEN PNetTruckData.MilesByOdometer ELSE MilesCalculated END) AS TotalMiles,
            SUM(CASE WHEN PNetTruckData.Source = 'CSV' AND PNetTruckData.MilesByOdometer IS NOT NULL THEN PNetTruckData.MilesByOdometer * 1.609344 ELSE KilometersCalculated END) AS TotalKm,
            SUM(FuelG) AS TotalFuelG,
            SUM(FuelL) AS TotalFuelL,
            AVG(MovingTimePercent) AS AvgMovingPct,
            AVG(TotalIdlePercent) AS AvgIdlePct,
            AVG(OverSpeedPercent) AS AvgOverSpeedPct
        FROM dbo.vTruckData AS PNetTruckData $assetJoin
        $whereAgg
    ", $params)->fetch(PDO::FETCH_ASSOC);

    $totalMiles = (float) ($statsRow['TotalMiles'] ?? 0);
    $totalKm = (float) ($statsRow['TotalKm'] ?? 0);
    $totalFuelG = (float) ($statsRow['TotalFuelG'] ?? 0);
    $totalFuelL = (float) ($statsRow['TotalFuelL'] ?? 0);
    // Fleet-level fuel economy as total-miles/total-fuel (a weighted figure),
    // not an average of each trip's own MPG - averaging per-trip MPG directly
    // overweights short trips and understates real fuel use across the group.
    $avgMpg = $totalFuelG > 0 ? round($totalMiles / $totalFuelG, 2) : 0;
    $avgL100km = $totalKm > 0 ? round(($totalFuelL / $totalKm) * 100, 2) : 0;

    $out = [
        'ok' => true,
        'group' => $group,
        'stats' => [
            'tripCount'      => (int) ($statsRow['TripCount'] ?? 0),
            'activeUnits'    => (int) ($statsRow['ActiveUnits'] ?? 0),
            'totalMiles'     => round($totalMiles, 1),
            'totalKm'        => round($totalKm, 1),
            'totalFuelG'     => round($totalFuelG, 1),
            'totalFuelL'     => round($totalFuelL, 1),
            'avgMpg'         => $avgMpg,
            'avgL100km'      => $avgL100km,
            'avgMovingPct'   => round((float) ($statsRow['AvgMovingPct'] ?? 0), 1),
            'avgIdlePct'     => round((float) ($statsRow['AvgIdlePct'] ?? 0), 1),
            'avgOverSpeedPct' => round((float) ($statsRow['AvgOverSpeedPct'] ?? 0), 1),
        ],
    ];

    $pageSize = 50;
    $page = max(1, (int) ($_GET['page'] ?? 1));

    if ($group === 'none') {
        $sortMap = [
            'start' => 'StartDateTime', 'end' => 'EndDateTime', 'unit' => 'VehicleNumber',
            'miles' => 'MilesCalculated', 'fuel' => 'FuelG', 'economy' => 'FuelEconomyMPG',
            'moving' => 'MovingTimePercent', 'idle' => 'TotalIdlePercent', 'overspeed' => 'OverSpeedPercent',
            // Every column the Columns picker can add to the table, keyed by the
            // same name the front end's COLUMN_DEFS use, so any column shown
            // there is sortable here too (not just the six shown-by-default ones).
            'odometerStart' => 'OdometerStart', 'odometerEnd' => 'OdometerEnd',
            'movingFuelG' => 'MovingFuelUsedGallons', 'ptoFuelG' => 'PTOFuelG',
            'shortIdleFuelG' => 'ShortIdleFuelG', 'longIdleFuelG' => 'LongIdleFuelG',
            'movingFuelEconomyMpg' => 'MovingFuelEconomyMPG',
            'topGearFuelEconomyMpg' => 'TopGearFuelEconomyMPG',
            'cruiseFuelEconomyMpg' => 'CruiseFuelEconomyMPG',
            'movingTimeMin' => 'MovingTimeMinutes', 'engineTimeMin' => 'EngineTimeMinutes',
            'engineTimePct' => 'EngineTimePercent',
            'shortIdleMin' => 'ShortIdleTimeMinutes', 'shortIdlePct' => 'ShortIdlePercent',
            'longIdleMin' => 'LongIdleTimeMinutes', 'longIdlePct' => 'LongIdlePercent',
            'totalIdleMin' => 'TotalIdleTimeMinutes',
            'ptoMin' => 'PTOTimeMinutes', 'ptoPct' => 'PTOPercent',
            'excessSpeedPct' => 'ExcessSpeedPercent', 'overRpmPct' => 'OverRpmPercent',
            'topGearPct' => 'TopGearTimePercent', 'cruisePct' => 'CruiseTimePercent',
            'brakeApplications' => 'BrakeApplications', 'brakeAppliedMile' => 'BrakeAppliedMile',
            'seatBeltPct' => 'SeatBeltPercent', 'seatBeltReportedPct' => 'SeatBeltReportedPercent',
            'fuelLevel1Pct' => 'FuelLevel1Percent', 'fuelLevel2Pct' => 'FuelLevel2Percent',
            'exhaustFuelTankPct' => 'ExhaustFuelTankLevelPercent',
            'vehicleCompany' => 'VehicleCompany', 'vehicleType' => 'VehicleType', 'notes' => 'Notes',
            'make' => 'va.Make', 'model' => 'va.Model', 'cabType' => 'va.Type',
            'assetYear' => 'va.[Year]', 'engineMake' => 'va.EngineMake', 'engineModel' => 'va.EngineModel',
        ];
        $sortKey = truck_str($_GET['sort'] ?? 'start');
        $sortCol = $sortMap[$sortKey] ?? 'StartDateTime';
        if ($sortKey === 'unit') {
            $sortCol = truck_numeric_sort_expr('VehicleNumber');
        }
        $sortDir = (strtoupper(truck_str($_GET['dir'] ?? 'DESC')) === 'ASC') ? 'ASC' : 'DESC';

        $totalRows = (int) truck_run($pdo, "SELECT COUNT(*) FROM dbo.vTruckData AS PNetTruckData $assetJoin $where", $params)->fetchColumn();
        $totalPages = max(1, (int) ceil($totalRows / $pageSize));
        $page = min($page, $totalPages);
        $startRow = ($page - 1) * $pageSize + 1;
        $endRow   = $startRow + $pageSize - 1;

        $rowParams = $params + [':startRow' => $startRow, ':endRow' => $endRow];
        $rows = truck_run($pdo, "
            ;WITH ordered AS (
                SELECT " . TRUCK_ALL_COLUMNS . ",
                    ROW_NUMBER() OVER (ORDER BY $sortCol $sortDir, id $sortDir) AS RowNum
                FROM dbo.vTruckData AS PNetTruckData $assetJoin " . TRUCK_DRIVER_APPLY . "
                $where
            )
            SELECT * FROM ordered
            WHERE RowNum BETWEEN :startRow AND :endRow
            ORDER BY RowNum
        ", $rowParams)->fetchAll(PDO::FETCH_ASSOC);

        $out['rows'] = array_map('truck_map_row', $rows);
        $out['page'] = $page;
        $out['pageSize'] = $pageSize;
        $out['totalRows'] = $totalRows;
        $out['totalPages'] = $totalPages;
    } else {
        if ($group === 'unit') {
            $groupByExpr    = 'VehicleNumber';
            $groupKeyExpr   = 'VehicleNumber';
            $groupLabelExpr = 'VehicleNumber';
        } elseif ($group === 'day') {
            $groupByExpr    = 'StartDate';
            $groupKeyExpr   = "CONVERT(varchar(10), StartDate, 120)";
            $groupLabelExpr = "CONVERT(varchar(10), StartDate, 120)";
        } elseif ($group === 'make') {
            // Group/key stay the raw (possibly NULL) column so trucks with no
            // VehicleAssetInfo match still group together correctly; only the
            // display label substitutes a readable placeholder for NULL.
            $groupByExpr    = 'va.Make';
            $groupKeyExpr   = 'va.Make';
            $groupLabelExpr = "ISNULL(va.Make, '(No Asset Info)')";
        } elseif ($group === 'model') {
            $groupByExpr    = 'va.Model';
            $groupKeyExpr   = 'va.Model';
            $groupLabelExpr = "ISNULL(va.Model, '(No Asset Info)')";
        } elseif ($group === 'year') {
            $groupByExpr    = 'va.[Year]';
            $groupKeyExpr   = 'va.[Year]';
            $groupLabelExpr = "ISNULL(CONVERT(varchar(4), va.[Year]), '(No Asset Info)')";
        } elseif ($group === 'engine') {
            // A truck's engine isn't fully identified by make or model alone, so
            // group/key use the same concatenated "Make Model" expression.
            // TRUCK_ENGINE_LABEL_EXPR already collapses "both NULL" to '' rather
            // than NULL, so the label needs its own blank-string substitution.
            $groupByExpr    = TRUCK_ENGINE_LABEL_EXPR;
            $groupKeyExpr   = TRUCK_ENGINE_LABEL_EXPR;
            $groupLabelExpr = "CASE WHEN " . TRUCK_ENGINE_LABEL_EXPR . " = '' THEN '(No Asset Info)' ELSE " . TRUCK_ENGINE_LABEL_EXPR . " END";
        } else { // cabtype
            $groupByExpr    = 'va.Type';
            $groupKeyExpr   = 'va.Type';
            $groupLabelExpr = "ISNULL(va.Type, '(No Asset Info)')";
        }

        $groupSortMap = [
            'label' => 'GroupLabel', 'trips' => 'TripCount', 'units' => 'UnitCount',
            'miles' => 'TotalMiles', 'fuel' => 'TotalFuelG', 'economy' => 'AvgMpgGroup',
            'moving' => 'AvgMovingPct', 'idle' => 'AvgIdlePct', 'overspeed' => 'AvgOverSpeedPct',
            'first' => 'FirstTrip', 'last' => 'LastTrip',
        ];
        $groupSortKey = truck_str($_GET['sort'] ?? 'label');
        $groupSortCol = $groupSortMap[$groupSortKey] ?? 'GroupLabel';
        if ($group === 'unit' && $groupSortKey === 'label') {
            $groupSortCol = truck_numeric_sort_expr('GroupLabel');
        }
        $groupSortDir = (strtoupper(truck_str($_GET['dir'] ?? 'ASC')) === 'DESC') ? 'DESC' : 'ASC';

        $totalGroups = (int) truck_run($pdo, "
            SELECT COUNT(*) FROM (
                SELECT $groupByExpr AS gk FROM dbo.vTruckData AS PNetTruckData $assetJoin $whereAgg GROUP BY $groupByExpr
            ) g
        ", $params)->fetchColumn();
        $totalPages = max(1, (int) ceil($totalGroups / $pageSize));
        $page = min($page, $totalPages);
        $startRow = ($page - 1) * $pageSize + 1;
        $endRow   = $startRow + $pageSize - 1;

        $groupParams = $params + [':startRow' => $startRow, ':endRow' => $endRow];
        $groups = truck_run($pdo, "
            ;WITH agg AS (
                SELECT
                    $groupKeyExpr AS GroupKey,
                    $groupLabelExpr AS GroupLabel,
                    COUNT(*) AS TripCount,
                    COUNT(DISTINCT VehicleNumber) AS UnitCount,
                    SUM(CASE WHEN PNetTruckData.Source = 'CSV' AND PNetTruckData.MilesByOdometer IS NOT NULL THEN PNetTruckData.MilesByOdometer ELSE MilesCalculated END) AS TotalMiles,
                    SUM(CASE WHEN PNetTruckData.Source = 'CSV' AND PNetTruckData.MilesByOdometer IS NOT NULL THEN PNetTruckData.MilesByOdometer * 1.609344 ELSE KilometersCalculated END) AS TotalKm,
                    SUM(FuelG) AS TotalFuelG,
                    SUM(FuelL) AS TotalFuelL,
                    AVG(MovingTimePercent) AS AvgMovingPct,
                    AVG(TotalIdlePercent) AS AvgIdlePct,
                    AVG(OverSpeedPercent) AS AvgOverSpeedPct,
                    MIN(StartDateTime) AS FirstTrip,
                    MAX(EndDateTime) AS LastTrip
                FROM dbo.vTruckData AS PNetTruckData $assetJoin
                $whereAgg
                GROUP BY $groupByExpr
            ),
            withEconomy AS (
                SELECT *, CASE WHEN TotalFuelG > 0 THEN TotalMiles / TotalFuelG ELSE 0 END AS AvgMpgGroup
                FROM agg
            ),
            combined AS (
                SELECT *, ROW_NUMBER() OVER (ORDER BY $groupSortCol $groupSortDir) AS RowNum
                FROM withEconomy
            )
            SELECT * FROM combined WHERE RowNum BETWEEN :startRow AND :endRow ORDER BY RowNum
        ", $groupParams)->fetchAll(PDO::FETCH_ASSOC);

        $out['groups'] = array_map(function ($g) {
            $miles = (float) $g['TotalMiles'];
            $km = (float) $g['TotalKm'];
            $fuelG = (float) $g['TotalFuelG'];
            $fuelL = (float) $g['TotalFuelL'];
            return [
                'key'           => $g['GroupKey'],
                'label'         => $g['GroupLabel'],
                'tripCount'     => (int) $g['TripCount'],
                'unitCount'     => (int) $g['UnitCount'],
                'totalMiles'    => round($miles, 1),
                'totalKm'       => round($km, 1),
                'totalFuelG'    => round($fuelG, 1),
                'totalFuelL'    => round($fuelL, 1),
                'avgMpg'        => $fuelG > 0 ? round($miles / $fuelG, 2) : 0,
                'avgL100km'     => $km > 0 ? round(($fuelL / $km) * 100, 2) : 0,
                'avgMovingPct'  => round((float) $g['AvgMovingPct'], 1),
                'avgIdlePct'    => round((float) $g['AvgIdlePct'], 1),
                'avgOverSpeedPct' => round((float) $g['AvgOverSpeedPct'], 1),
                'firstTrip'     => $g['FirstTrip'],
                'lastTrip'      => $g['LastTrip'],
            ];
        }, $groups);
        $out['page'] = $page;
        $out['pageSize'] = $pageSize;
        $out['totalGroups'] = $totalGroups;
        $out['totalPages'] = $totalPages;
    }

    echo json_encode($out);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => safe_err($e)]);
}
