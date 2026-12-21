<?php
/**
 * GPS Pings - standalone page.
 *
 * Same raw dbo.vGPSPosition ping data the "Pings" popout on Truck Reports
 * and Driver Reports already shows for one specific trip/driver-day, but as
 * its own filterable, paginated report (Driver + Unit + Date Selections)
 * instead of being scoped to a single row's click. Those two popouts are
 * left exactly as they were -- this is a separate, additional page, not a
 * replacement.
 *
 * No grouping, no trip/day detection, no heatmap -- GPS Reports
 * (telematics/gps/) already covers that ground. This is deliberately just a
 * flat, sortable, paginated ping list with a map of whatever page is
 * currently showing, combining what the two popouts each display (Driver
 * AND Unit together on every row, instead of one or the other depending on
 * which report you came from).
 */

// JSON endpoint -- a 401 has to come back as JSON, not an HTML login-page redirect.
define('API_ENDPOINT', true);
require __DIR__ . '/../../../includes/functions.php';
require_page_access_json('telematics-pings');   // a user without this page cannot read or save through its endpoint
require_once __DIR__ . '/../../_places.php';

header('Content-Type: application/json');

function pings_str($v) {
    return is_string($v) ? trim($v) : '';
}

function pings_valid_date($s) {
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}

function pings_run(PDO $pdo, string $sql, array $params) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function pings_numeric_sort_expr($colExpr) {
    // Same VehicleNumber-is-varchar sort trick as the other telematics
    // pages - SQL Server 2008 has no TRY_CAST/TRY_CONVERT, hence ISNUMERIC.
    return "CASE WHEN ISNUMERIC($colExpr) = 1 THEN CAST($colExpr AS INT) ELSE 999999999 END";
}

function pings_map_row($r) {
    return [
        'id'       => (int) $r['id'],
        'time'     => $r['GPSDateTime'],
        'driver'   => $r['DriverName'] ?: $r['DriverIDAlpha'],
        'driverId' => $r['DriverIDAlpha'],
        'unit'     => $r['VehicleNumber'],
        'gpsSpeed' => $r['GPSSpeed'] !== null ? (float) $r['GPSSpeed'] : null,
        'ecmSpeed' => $r['ECMSpeed'] !== null ? (float) $r['ECMSpeed'] : null,
        'heading'  => $r['Heading'],
        'ignition' => $r['Ignition'],
        'location' => ping_place_label($r['Location'], $r['Latitude'] ?? null, $r['Longitude'] ?? null),
        'locSrc'   => $r['LocationSource'] ?? null,
        'odometer' => $r['GPSOdometer'] ?? $r['ECMOdometer'],
        'lat'      => $r['Latitude'] !== null ? (float) $r['Latitude'] : null,
        'lng'      => $r['Longitude'] !== null ? (float) $r['Longitude'] : null,
    ];
}

try {
    $start  = pings_str($_GET['start'] ?? '');
    $end    = pings_str($_GET['end'] ?? '');
    $unit   = pings_str($_GET['unit'] ?? '');
    $driver = pings_str($_GET['driver'] ?? '');
    $mode   = pings_str($_GET['mode'] ?? 'summary');

    if (!pings_valid_date($start) || !pings_valid_date($end)) {
        $y = (new DateTime('yesterday'))->format('Y-m-d');
        $start = $y;
        $end = $y;
    }
    if ($start > $end) {
        [$start, $end] = [$end, $start];
    }

    $pdo = get_pdo();

    // ---- Date-only WHERE, used by lookups (dropdowns scoped to the date
    // range only, not cross-filtered by each other's current selection --
    // that cross-filtering happens explicitly below) ----
    $dateWhere = 'WHERE GPSDateTime >= :startDt AND GPSDateTime < :endDt';
    $dateParams = [
        ':startDt' => $start . ' 00:00:00',
        ':endDt'   => (new DateTime($end))->modify('+1 day')->format('Y-m-d') . ' 00:00:00',
    ];

    // =====================================================================
    // MODE: lookups - Driver/Unit dropdown options for the selected date
    // range, cross-filtered by whichever OTHER Asset Selection is active
    // (same pattern as GPS Reports' own lookups mode).
    // =====================================================================
    if ($mode === 'lookups') {
        $numericUnitOrder = pings_numeric_sort_expr('VehicleNumber');
        $unitsWhere = $dateWhere;
        $unitsParams = $dateParams;
        if ($driver !== '' && $driver !== 'ALL') {
            $unitsWhere .= ' AND DriverIDAlpha = :driver';
            $unitsParams[':driver'] = $driver;
        }
        $units = pings_run($pdo, "
            SELECT DISTINCT VehicleNumber, $numericUnitOrder AS SortKey
            FROM dbo.vGPSPosition
            $unitsWhere AND VehicleNumber IS NOT NULL AND VehicleNumber <> ''
            ORDER BY SortKey
        ", $unitsParams)->fetchAll(PDO::FETCH_COLUMN);

        $driversWhere = $dateWhere;
        $driversParams = $dateParams;
        if ($unit !== '' && $unit !== 'ALL') {
            $driversWhere .= ' AND VehicleNumber = :unit';
            $driversParams[':unit'] = $unit;
        }
        $drivers = pings_run($pdo, "
            SELECT DISTINCT DriverIDAlpha, DriverName
            FROM dbo.vGPSPosition
            $driversWhere AND DriverIDAlpha IS NOT NULL AND DriverIDAlpha <> ''
            ORDER BY DriverName
        ", $driversParams)->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode(['ok' => true, 'units' => $units, 'drivers' => $drivers]);
        exit;
    }

    // ---- Shared WHERE clause + bound params (date range + Asset Selections) ----
    $where = $dateWhere;
    $params = $dateParams;
    if ($unit !== '' && $unit !== 'ALL') {
        $where .= ' AND VehicleNumber = :unit';
        $params[':unit'] = $unit;
    }
    if ($driver !== '' && $driver !== 'ALL') {
        $where .= ' AND DriverIDAlpha = :driver';
        $params[':driver'] = $driver;
    }

    // =====================================================================
    // MODE: summary (default) - stats + one page of raw, sortable pings
    // =====================================================================
    $statsRow = pings_run($pdo, "
        SELECT
            COUNT(*) AS PingCount,
            COUNT(DISTINCT VehicleNumber) AS ActiveUnits,
            COUNT(DISTINCT DriverIDAlpha) AS ActiveDrivers,
            AVG(CASE WHEN GPSSpeed > 0 THEN CAST(GPSSpeed AS FLOAT) END) AS AvgMovingSpeed,
            MAX(GPSSpeed) AS MaxSpeed
        FROM dbo.vGPSPosition
        $where
    ", $params)->fetch(PDO::FETCH_ASSOC);

    $out = [
        'ok' => true,
        'stats' => [
            'pingCount'     => (int) ($statsRow['PingCount'] ?? 0),
            'activeUnits'   => (int) ($statsRow['ActiveUnits'] ?? 0),
            'activeDrivers' => (int) ($statsRow['ActiveDrivers'] ?? 0),
            'avgSpeed'      => round((float) ($statsRow['AvgMovingSpeed'] ?? 0), 1),
            'maxSpeed'      => round((float) ($statsRow['MaxSpeed'] ?? 0), 1),
        ],
    ];

    $sortMap = [
        'time'     => 'GPSDateTime',
        'driver'   => 'DriverName',
        'unit'     => pings_numeric_sort_expr('VehicleNumber'),
        'gpsSpeed' => 'GPSSpeed',
        'ecmSpeed' => 'ECMSpeed',
        'heading'  => 'Heading',
        'ignition' => 'Ignition',
        'location' => 'Location',
        'locSrc'   => 'LocationSource',
        'odometer' => 'ISNULL(GPSOdometer, ECMOdometer)',
    ];
    $sortKey = pings_str($_GET['sort'] ?? 'time');
    $sortCol = $sortMap[$sortKey] ?? 'GPSDateTime';
    $sortDir = (strtoupper(pings_str($_GET['dir'] ?? 'DESC')) === 'ASC') ? 'ASC' : 'DESC';

    $pageSize = 50;
    $page = max(1, (int) ($_GET['page'] ?? 1));

    $totalRows = (int) ($statsRow['PingCount'] ?? 0);
    $totalPages = max(1, (int) ceil($totalRows / $pageSize));
    $page = min($page, $totalPages);
    $startRow = ($page - 1) * $pageSize + 1;
    $endRow   = $startRow + $pageSize - 1;

    $rowParams = $params + [':startRow' => $startRow, ':endRow' => $endRow];
    $rows = pings_run($pdo, "
        ;WITH ordered AS (
            SELECT
                id, DriverIDAlpha, DriverName, VehicleNumber, GPSDateTime, GPSSpeed, ECMSpeed,
                Heading, Ignition, Location, LocationSource, GPSOdometer, ECMOdometer, Latitude, Longitude,
                ROW_NUMBER() OVER (ORDER BY $sortCol $sortDir, id $sortDir) AS RowNum
            FROM dbo.vGPSPosition
            $where
        )
        SELECT * FROM ordered
        WHERE RowNum BETWEEN :startRow AND :endRow
        ORDER BY RowNum
    ", $rowParams)->fetchAll(PDO::FETCH_ASSOC);

    $out['rows'] = array_map('pings_map_row', $rows);
    $out['page'] = $page;
    $out['pageSize'] = $pageSize;
    $out['totalRows'] = $totalRows;
    $out['totalPages'] = $totalPages;

    echo json_encode($out);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => safe_err($e)]);
}
