<?php
/**
 * Driver Reports - Driver Scorecard.
 *
 * dbo.PNetDriverData is one row per Driver per ReportDate (a daily scorecard
 * -- distance, fuel economy, idle/speed/RPM percentages, alarm counts, and a
 * TotalScore), already a period summary just like dbo.PNetTruckData is for
 * trucks. So this mirrors Truck Reports' backend almost exactly: no
 * coordinates, no map, and the same flat/group/group_detail mode shape --
 * just Driver+Terminal in place of Unit+VehicleType, and ReportDate rows in
 * place of trips.
 */

// JSON endpoint -- a 401 has to come back as JSON, not an HTML login-page redirect.
define('API_ENDPOINT', true);
require __DIR__ . '/../../../includes/functions.php';
require_page_access_json('telematics-driver');   // a user without this page cannot read or save through its endpoint
require __DIR__ . '/../../_multi.php';
require_once __DIR__ . '/../../_places.php';

header('Content-Type: application/json');

function driverrpt_str($v) {
    return is_string($v) ? trim($v) : '';
}

function driverrpt_valid_date($s) {
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}

function driverrpt_run(PDO $pdo, string $sql, array $params) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

// Normalizes a raw ReportDate value (or MIN/MAX(ReportDate)) coming back
// from PDO into a clean 'Y-m-d' string before it ever reaches the frontend.
// Root cause of the GPS Pings popout hanging on "Loading..." for some rows
// (and the raw, unformatted-looking dates in the First Day/Last Day
// columns): this ODBC/FreeTDS driver configuration doesn't stringify a
// DATETIME column as ISO 8601 -- it comes back as something like
// "Sep  1 2026 12:00:00:000AM" (note the colon, not a space, before AM/PM),
// which PHP's own DateTime constructor flatly refuses to parse, and which
// the frontend's date-formatting helpers (which assume an ISO-ish string)
// silently fall back to displaying/sending as-is. Everywhere ReportDate
// reaches JSON now goes through this first, so the frontend only ever sees
// a plain 'Y-m-d' string -- both fixes (the popout's own day param, and the
// column display) come from the same one normalization.
function driverrpt_normalize_date($raw) {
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
        return $raw; // give back whatever we got rather than silently dropping it
    }
}

// dbo.PNetDriverData has no vehicle column at all (it's a per-driver daily
// scorecard) -- which truck(s) a driver was actually in on a given day is
// precomputed into dbo.TelematicsDriverDayVehicles (one row per driver-day,
// keyed by PNetDriverData.id) by a scheduled SQL Server job instead of
// recomputed live on every request -- see
// sql/13_Create-Telematics-Derived-Tables.sql and
// sql/14_Create-Telematics-Refresh-Procedures.sql, which reproduce this
// query's exact logic (same day-boundary flooring and VARCHAR cast this
// comment used to explain -- kept in the refresh procedure now, not here).
// This used to be a correlated OUTER APPLY straight against
// dbo.vGPSPosition (one execution per row returned); now it's a plain LEFT
// JOIN on a primary key, same result, far less work per page load.
// LEFT JOIN (not INNER) because a driver-day imported since the last
// refresh run won't have a derived row yet -- it'll just show a blank
// Vehicle(s) column until the next scheduled refresh catches up, rather
// than disappearing from the report entirely.
// VehicleList is still comma-separated and never narrowed to "the"
// vehicle -- a driver can genuinely show more than one in a day (a swap
// between trucks), and collapsing that to a single number would silently
// hide it. Mirrors TRUCK_DRIVER_APPLY in telematics/truck/api/data.php,
// same reasoning, just resolving the other direction (driver -> vehicle
// instead of vehicle -> driver).
const DRIVER_VEHICLE_APPLY = '
    LEFT JOIN dbo.TelematicsDriverDayVehicles vh ON vh.DriverDataId = PNetDriverData.id
';

// Every column on dbo.PNetDriverData besides the join/identity keys, mapped
// to camelCase JSON keys -- kept in one place so flat rows and group_detail
// leaf rows (both raw-table reads) shape their output identically.
const DRIVER_ALL_COLUMNS = [
    'DriverCompany' => 'driverCompany',
    'Terminal' => 'terminal',
    'DistanceMiles' => 'distanceMiles',
    'DistanceKm' => 'distanceKm',
    'FuelEconomyMPG' => 'fuelEconomyMpg',
    'FuelEconomyL100km' => 'fuelEconomyL100km',
    'FuelEconomyScore' => 'fuelEconomyScore',
    'MovingFuelEconomyMPG' => 'movingFuelEconomyMpg',
    'MovingFuelEconomyL100km' => 'movingFuelEconomyL100km',
    'MovingFuelEconomyScore' => 'movingFuelEconomyScore',
    'OverRpmPercent' => 'overRpmPercent',
    'OverRpmScore' => 'overRpmScore',
    'LongIdlePercent' => 'longIdlePercent',
    'LongIdleScore' => 'longIdleScore',
    'OverSpeedPercent' => 'overSpeedPercent',
    'OverSpeedScore' => 'overSpeedScore',
    'ExcessSpeedPercent' => 'excessSpeedPercent',
    'ExcessSpeedScore' => 'excessSpeedScore',
    'SuddenStartAlarms' => 'suddenStartAlarms',
    'SuddenStartAlarmsScore' => 'suddenStartAlarmsScore',
    'SuddenStopAlarms' => 'suddenStopAlarms',
    'SuddenStopAlarmsScore' => 'suddenStopAlarmsScore',
    'OverSpeedAlarms' => 'overSpeedAlarms',
    'OverSpeedAlarmsScore' => 'overSpeedAlarmsScore',
    'HosViolations' => 'hosViolations',
    'HosViolationsScore' => 'hosViolationsScore',
    'TotalScore' => 'totalScore',
];

function driverrpt_map_row($r) {
    $out = [
        'driverId' => $r['DriverIDAlpha'],
        'driver'   => $r['DriverName'] ?: $r['DriverIDAlpha'],
        'day'      => driverrpt_normalize_date($r['ReportDate']),
        // Derived, not stored on PNetDriverData itself (which has no vehicle
        // column at all) -- see DRIVER_VEHICLE_APPLY. Kept out of the
        // is_numeric() coercion loop below on purpose: a driver who only
        // drove one truck all day would otherwise have their VehicleList
        // ("1234") silently turned into a float (1234.0).
        'vehicles' => $r['VehicleList'] ?? null,
    ];
    foreach (DRIVER_ALL_COLUMNS as $col => $key) {
        $v = $r[$col] ?? null;
        $out[$key] = ($v === null) ? null : (is_numeric($v) ? (float) $v : $v);
    }
    return $out;
}

try {
    $start    = driverrpt_str($_GET['start'] ?? '');
    $end      = driverrpt_str($_GET['end'] ?? '');
    // Asset Selections are multi-select: "a|b|c" (or ALL / empty for no filter)
    $driverV  = tm_vals($_GET['driver'] ?? '');
    $termV    = tm_vals($_GET['terminal'] ?? '');
    $mode     = driverrpt_str($_GET['mode'] ?? 'summary');
    $group    = driverrpt_str($_GET['group'] ?? 'none');
    if (!in_array($group, ['none', 'driver', 'day'], true)) {
        $group = 'none';
    }
    $excludeZeroMiles = (driverrpt_str($_GET['excludeZeroMiles'] ?? '0') === '1');

    if (!driverrpt_valid_date($start) || !driverrpt_valid_date($end)) {
        $y = (new DateTime('yesterday'))->format('Y-m-d');
        $start = $y;
        $end = $y;
    }
    if ($start > $end) {
        [$start, $end] = [$end, $start];
    }

    $pdo = get_pdo();

    $dateWhere = 'WHERE ReportDate >= :startDt AND ReportDate <= :endDt';
    $dateParams = [':startDt' => $start, ':endDt' => $end];

    // =====================================================================
    // MODE: lookups — Driver/Terminal dropdown options for the selected date
    // range, cross-filtered by whichever OTHER Asset Selection is active.
    // =====================================================================
    if ($mode === 'lookups') {
        $driversWhere = $dateWhere;
        $driversParams = $dateParams;
        $driversWhere .= tm_in('Terminal', $termV, 'lt', $driversParams);
        $drivers = driverrpt_run($pdo, "
            SELECT DISTINCT DriverIDAlpha, DriverName
            FROM dbo.PNetDriverData
            $driversWhere AND DriverIDAlpha IS NOT NULL AND DriverIDAlpha <> ''
            ORDER BY DriverName
        ", $driversParams)->fetchAll(PDO::FETCH_ASSOC);

        $terminalsWhere = $dateWhere;
        $terminalsParams = $dateParams;
        $terminalsWhere .= tm_in('DriverIDAlpha', $driverV, 'ld', $terminalsParams);
        $terminals = driverrpt_run($pdo, "
            SELECT DISTINCT Terminal
            FROM dbo.PNetDriverData
            $terminalsWhere AND Terminal IS NOT NULL AND Terminal <> ''
            ORDER BY Terminal
        ", $terminalsParams)->fetchAll(PDO::FETCH_COLUMN);

        echo json_encode(['ok' => true, 'drivers' => $drivers, 'terminals' => $terminals]);
        exit;
    }

    // =====================================================================
    // MODE: driver_pings — the raw dbo.vGPSPosition pings for one specific
    // driver-day scorecard row, across the driver's whole ReportDate. This
    // is the "then get the GPS points data" half of the Vehicle(s) column:
    // that column collapses the same pings down to a comma-separated
    // vehicle list, this mode returns them one row per ping (including
    // which vehicle each ping was on, since a day can span more than one).
    // Mirrors Truck Reports' mode=trip_pings, just scoped to a driver+day
    // instead of a trip's exact StartDateTime-EndDateTime window.
    // =====================================================================
    if ($mode === 'driver_pings') {
        $pingDriver = driverrpt_str($_GET['driverId'] ?? '');
        // 'day' is now sent as a clean 'Y-m-d' string (driverrpt_normalize_date()
        // in driverrpt_map_row() takes care of that before it ever reaches the
        // frontend), but normalize it again here too rather than assume the
        // caller always will - substr(0, 10) alone isn't safe against
        // whatever raw format this driver config hands back for ReportDate.
        $pingDay = driverrpt_normalize_date(driverrpt_str($_GET['day'] ?? ''));
        if ($pingDriver === '' || !$pingDay || !driverrpt_valid_date(substr($pingDay, 0, 10))) {
            echo json_encode(['ok' => false, 'error' => 'A driverId and day are required.']);
            exit;
        }
        $pingDay = substr($pingDay, 0, 10);
        // Bound as two separate PHP-computed values (:dayStart/:dayEnd)
        // rather than reusing one :day placeholder twice with DATEADD in
        // SQL -- some SQL Server PDO driver configurations don't support
        // the same named parameter appearing more than once in a single
        // statement, which silently fails the query. Two distinct
        // placeholders sidesteps that entirely.
        $pingDayEnd = (new DateTime($pingDay))->modify('+1 day')->format('Y-m-d');

        $CAP = 2000;
        $pingParams = [':driver' => $pingDriver, ':dayStart' => $pingDay, ':dayEnd' => $pingDayEnd];
        $totalPings = (int) driverrpt_run($pdo, "
            SELECT COUNT(*) FROM dbo.vGPSPosition
            WHERE DriverIDAlpha = :driver AND GPSDateTime >= :dayStart AND GPSDateTime < :dayEnd
        ", $pingParams)->fetchColumn();

        $pings = driverrpt_run($pdo, "
            SELECT TOP ($CAP)
                GPSDateTime, VehicleNumber, GPSSpeed, ECMSpeed, Heading, Ignition, Location,
                GPSOdometer, ECMOdometer, Latitude, Longitude
            FROM dbo.vGPSPosition
            WHERE DriverIDAlpha = :driver AND GPSDateTime >= :dayStart AND GPSDateTime < :dayEnd
            ORDER BY GPSDateTime ASC
        ", $pingParams)->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'ok' => true,
            'driverId' => $pingDriver,
            'day' => $pingDay,
            'rows' => array_map(function ($r) {
                return [
                    'time'     => $r['GPSDateTime'],
                    'unit'     => $r['VehicleNumber'],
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

    // ---- Shared WHERE clause + bound params (date range + Asset Selections) ----
    $where = $dateWhere;
    $params = $dateParams;
    $where .= tm_in('DriverIDAlpha', $driverV, 'd', $params);
    $where .= tm_in('Terminal', $termV, 't', $params);
    if ($excludeZeroMiles) {
        $where .= ' AND DistanceMiles > 0';
    }

    $allColumnsSql = implode(', ', array_keys(DRIVER_ALL_COLUMNS));

    // =====================================================================
    // MODE: group_detail — the daily scorecard rows inside one expanded
    // Driver or Day group (raw table rows, same as Truck Reports' per-trip
    // leaf rows).
    // =====================================================================
    if ($mode === 'group_detail') {
        $groupType = driverrpt_str($_GET['groupType'] ?? 'driver');
        if (!in_array($groupType, ['driver', 'day'], true)) {
            $groupType = 'driver';
        }
        $groupValue = driverrpt_str($_GET['groupValue'] ?? '');

        $extraCondition = '';
        $extraParams = [];
        if ($groupType === 'driver') {
            $extraCondition = ' AND DriverIDAlpha = :gv';
            $extraParams[':gv'] = $groupValue;
        } else { // day
            $extraCondition = ' AND ReportDate = :gv';
            $extraParams[':gv'] = $groupValue;
        }

        $CAP = 500;
        $detailWhere = $where . $extraCondition;
        $detailParams = $params + $extraParams;

        $totalInGroup = (int) driverrpt_run($pdo, "SELECT COUNT(*) FROM dbo.PNetDriverData $detailWhere", $detailParams)->fetchColumn();

        $rows = driverrpt_run($pdo, "
            SELECT TOP ($CAP)
                id, DriverIDAlpha, DriverName, ReportDate, $allColumnsSql, vh.VehicleList
            FROM dbo.PNetDriverData " . DRIVER_VEHICLE_APPLY . "
            $detailWhere
            ORDER BY ReportDate ASC
        ", $detailParams)->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'ok' => true,
            'rows' => array_map('driverrpt_map_row', $rows),
            'totalInGroup' => $totalInGroup,
            'truncated' => $totalInGroup > $CAP,
        ]);
        exit;
    }

    // =====================================================================
    // MODE: summary — stats + either flat scorecard rows or group summaries
    // =====================================================================

    // ---- Summary stats. Fuel economy is distance-weighted (implied gallons/
    // litres backed out from each day's own Distance + FuelEconomy pair,
    // same reasoning as Truck Reports: an average of daily MPGs isn't the
    // fleet's actual fuel economy, a distance-weighted one is) ----
    $statsRow = driverrpt_run($pdo, "
        SELECT
            COUNT(*) AS DayCount,
            COUNT(DISTINCT DriverIDAlpha) AS ActiveDrivers,
            SUM(DistanceMiles) AS TotalMiles,
            SUM(DistanceKm) AS TotalKm,
            SUM(CASE WHEN FuelEconomyMPG > 0 THEN DistanceMiles / FuelEconomyMPG ELSE 0 END) AS TotalGal,
            SUM(CASE WHEN FuelEconomyMPG > 0 THEN DistanceMiles ELSE 0 END) AS MilesWithFuel,
            SUM(CASE WHEN FuelEconomyL100km > 0 THEN DistanceKm * FuelEconomyL100km / 100.0 ELSE 0 END) AS TotalLitres,
            SUM(CASE WHEN FuelEconomyL100km > 0 THEN DistanceKm ELSE 0 END) AS KmWithFuel,
            AVG(CAST(TotalScore AS FLOAT)) AS AvgScore,
            SUM(SuddenStartAlarms) AS SumSuddenStart,
            SUM(SuddenStopAlarms) AS SumSuddenStop,
            SUM(OverSpeedAlarms) AS SumOverSpeedAlarms,
            SUM(HosViolations) AS SumHosViolations
        FROM dbo.PNetDriverData
        $where
    ", $params)->fetch(PDO::FETCH_ASSOC);

    $milesWithFuel = (float) ($statsRow['MilesWithFuel'] ?? 0);
    $totalGal = (float) ($statsRow['TotalGal'] ?? 0);
    $avgMpg = $totalGal > 0 ? round($milesWithFuel / $totalGal, 2) : 0;
    $kmWithFuel = (float) ($statsRow['KmWithFuel'] ?? 0);
    $totalLitres = (float) ($statsRow['TotalLitres'] ?? 0);
    $avgL100km = $kmWithFuel > 0 ? round($totalLitres / $kmWithFuel * 100, 2) : 0;

    $out = [
        'ok' => true,
        'group' => $group,
        'stats' => [
            'dayCount'         => (int) ($statsRow['DayCount'] ?? 0),
            'activeDrivers'    => (int) ($statsRow['ActiveDrivers'] ?? 0),
            'totalMiles'       => round((float) ($statsRow['TotalMiles'] ?? 0), 1),
            'totalKm'          => round((float) ($statsRow['TotalKm'] ?? 0), 1),
            'avgMpg'           => $avgMpg,
            'avgL100km'        => $avgL100km,
            'avgScore'         => round((float) ($statsRow['AvgScore'] ?? 0), 2),
            'suddenStart'      => (int) ($statsRow['SumSuddenStart'] ?? 0),
            'suddenStop'       => (int) ($statsRow['SumSuddenStop'] ?? 0),
            'overSpeedAlarms'  => (int) ($statsRow['SumOverSpeedAlarms'] ?? 0),
            'hosViolations'    => (int) ($statsRow['SumHosViolations'] ?? 0),
        ],
    ];

    $pageSize = 50;
    $page = max(1, (int) ($_GET['page'] ?? 1));

    if ($group === 'none') {
        // ---- Flat, sortable, paginated scorecard rows (one per Driver+Day) ----
        $sortMap = [
            'driver' => 'DriverName', 'day' => 'ReportDate',
            'distance' => 'DistanceMiles', 'economy' => 'FuelEconomyMPG',
            'movingeconomy' => 'MovingFuelEconomyMPG', 'totalscore' => 'TotalScore',
        ];
        foreach (DRIVER_ALL_COLUMNS as $col => $key) {
            $sortMap[$key] = $col; // every optional column stays sortable too
        }
        $sortKey = driverrpt_str($_GET['sort'] ?? 'day');
        $sortCol = $sortMap[$sortKey] ?? 'ReportDate';
        $sortDir = (strtoupper(driverrpt_str($_GET['dir'] ?? 'DESC')) === 'ASC') ? 'ASC' : 'DESC';

        $totalRows = (int) driverrpt_run($pdo, "SELECT COUNT(*) FROM dbo.PNetDriverData $where", $params)->fetchColumn();
        $totalPages = max(1, (int) ceil($totalRows / $pageSize));
        $page = min($page, $totalPages);
        $startRow = ($page - 1) * $pageSize + 1;
        $endRow   = $startRow + $pageSize - 1;

        $rowParams = $params + [':startRow' => $startRow, ':endRow' => $endRow];
        $rows = driverrpt_run($pdo, "
            ;WITH ordered AS (
                SELECT
                    id, DriverIDAlpha, DriverName, ReportDate, $allColumnsSql, vh.VehicleList,
                    ROW_NUMBER() OVER (ORDER BY $sortCol $sortDir, id $sortDir) AS RowNum
                FROM dbo.PNetDriverData " . DRIVER_VEHICLE_APPLY . "
                $where
            )
            SELECT * FROM ordered
            WHERE RowNum BETWEEN :startRow AND :endRow
            ORDER BY RowNum
        ", $rowParams)->fetchAll(PDO::FETCH_ASSOC);

        $out['rows'] = array_map('driverrpt_map_row', $rows);
        $out['page'] = $page;
        $out['pageSize'] = $pageSize;
        $out['totalRows'] = $totalRows;
        $out['totalPages'] = $totalPages;
    } else {
        // ---- Grouped summary rows (by Driver or Day) ----
        if ($group === 'driver') {
            $groupByExpr    = 'DriverIDAlpha, DriverName';
            $groupKeyExpr   = 'DriverIDAlpha';
            $groupLabelExpr = 'ISNULL(DriverName, DriverIDAlpha)';
            $secondaryExpr  = 'COUNT(*)'; // Day count
        } else { // day
            $groupByExpr    = 'ReportDate';
            $groupKeyExpr   = 'CONVERT(varchar(10), ReportDate, 120)';
            $groupLabelExpr = 'CONVERT(varchar(10), ReportDate, 120)';
            $secondaryExpr  = 'COUNT(DISTINCT DriverIDAlpha)'; // Driver count
        }

        $groupSortMap = [
            'label' => 'GroupLabel', 'days' => 'SecondaryCount', 'secondary' => 'SecondaryCount',
            'distance' => 'TotalMiles', 'economy' => 'AvgMpgGroup', 'score' => 'AvgScore',
            'first' => 'FirstDay', 'last' => 'LastDay',
        ];
        $groupSortKey = driverrpt_str($_GET['sort'] ?? 'label');
        $groupSortCol = $groupSortMap[$groupSortKey] ?? 'GroupLabel';
        $groupSortDir = (strtoupper(driverrpt_str($_GET['dir'] ?? 'ASC')) === 'DESC') ? 'DESC' : 'ASC';

        $totalGroups = (int) driverrpt_run($pdo, "
            SELECT COUNT(*) FROM (
                SELECT $groupByExpr AS gk FROM dbo.PNetDriverData $where GROUP BY $groupByExpr
            ) g
        ", $params)->fetchColumn();
        $totalPages = max(1, (int) ceil($totalGroups / $pageSize));
        $page = min($page, $totalPages);
        $startRow = ($page - 1) * $pageSize + 1;
        $endRow   = $startRow + $pageSize - 1;

        $groupParams = $params + [':startRow' => $startRow, ':endRow' => $endRow];
        $groups = driverrpt_run($pdo, "
            ;WITH agg AS (
                SELECT
                    $groupKeyExpr AS GroupKey,
                    $groupLabelExpr AS GroupLabel,
                    $secondaryExpr AS SecondaryCount,
                    SUM(DistanceMiles) AS TotalMiles,
                    SUM(DistanceKm) AS TotalKm,
                    SUM(CASE WHEN FuelEconomyMPG > 0 THEN DistanceMiles / FuelEconomyMPG ELSE 0 END) AS TotalGal,
                    SUM(CASE WHEN FuelEconomyMPG > 0 THEN DistanceMiles ELSE 0 END) AS MilesWithFuel,
                    SUM(CASE WHEN FuelEconomyL100km > 0 THEN DistanceKm * FuelEconomyL100km / 100.0 ELSE 0 END) AS TotalLitres,
                    SUM(CASE WHEN FuelEconomyL100km > 0 THEN DistanceKm ELSE 0 END) AS KmWithFuel,
                    AVG(CAST(TotalScore AS FLOAT)) AS AvgScore,
                    SUM(SuddenStartAlarms) AS SumSuddenStart,
                    SUM(SuddenStopAlarms) AS SumSuddenStop,
                    SUM(OverSpeedAlarms) AS SumOverSpeedAlarms,
                    SUM(HosViolations) AS SumHosViolations,
                    MIN(ReportDate) AS FirstDay,
                    MAX(ReportDate) AS LastDay
                FROM dbo.PNetDriverData
                $where
                GROUP BY $groupByExpr
            ),
            combined AS (
                SELECT *,
                    CASE WHEN TotalGal > 0 THEN MilesWithFuel / TotalGal ELSE 0 END AS AvgMpgGroup,
                    CASE WHEN KmWithFuel > 0 THEN TotalLitres / KmWithFuel * 100 ELSE 0 END AS AvgL100kmGroup,
                    ROW_NUMBER() OVER (ORDER BY $groupSortCol $groupSortDir) AS RowNum
                FROM agg
            )
            SELECT * FROM combined WHERE RowNum BETWEEN :startRow AND :endRow ORDER BY RowNum
        ", $groupParams)->fetchAll(PDO::FETCH_ASSOC);

        $out['groups'] = array_map(function ($g) {
            return [
                'key'             => $g['GroupKey'],
                'label'           => $g['GroupLabel'],
                'secondaryCount'  => (int) $g['SecondaryCount'],
                'totalMiles'      => round((float) $g['TotalMiles'], 1),
                'totalKm'         => round((float) $g['TotalKm'], 1),
                'avgMpg'          => round((float) $g['AvgMpgGroup'], 2),
                'avgL100km'       => round((float) $g['AvgL100kmGroup'], 2),
                'avgScore'        => round((float) $g['AvgScore'], 2),
                'suddenStart'     => (int) $g['SumSuddenStart'],
                'suddenStop'      => (int) $g['SumSuddenStop'],
                'overSpeedAlarms' => (int) $g['SumOverSpeedAlarms'],
                'hosViolations'   => (int) $g['SumHosViolations'],
                'firstDay'        => driverrpt_normalize_date($g['FirstDay']),
                'lastDay'         => driverrpt_normalize_date($g['LastDay']),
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
