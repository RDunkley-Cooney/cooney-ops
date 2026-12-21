<?php
/**
 * Telematics AJAX data endpoint.
 *
 * Modes (see $mode below):
 *   - summary (default): stats + map markers/heat + either a flat page of
 *     pings (group=none) or a page of group-summary rows (group=unit|driver|day)
 *   - group_detail: the individual pings inside one specific group (used when
 *     a group row is expanded in the table)
 *
 * ASSUMPTIONS (verify / adjust if wrong for your fleet):
 *   - GPSOdometer / ECMOdometer are stored in MILES (distance is always
 *     computed in miles here; the front end converts to km for display).
 *   - GPSSpeed / ECMSpeed are stored in MPH.
 *   - A GPSDateTime with NULL/zero Latitude or Longitude is a bad fix and is
 *     excluded from the map (markers + heat) but still shown in the table.
 */

// JSON endpoint -- a 401 has to come back as JSON, not an HTML login-page redirect.
define('API_ENDPOINT', true);
require __DIR__ . '/../../../includes/functions.php';
require_page_access_json('telematics-gps');   // a user without this page cannot read or save through its endpoint
require __DIR__ . '/../../_multi.php';
require_once __DIR__ . '/../../_places.php';

header('Content-Type: application/json');

function telematics_str($v) {
    return is_string($v) ? trim($v) : '';
}

function telematics_valid_date($s) {
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}

function telematics_run(PDO $pdo, string $sql, array $params) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function telematics_numeric_sort_expr($colExpr) {
    // VehicleNumber is varchar(6) in the schema - sort it numerically where the
    // value actually is numeric, falling back to a large constant (sorts last
    // either direction) for anything that isn't, rather than erroring. SQL
    // Server 2008 has no TRY_CAST/TRY_CONVERT (those are 2012+), hence ISNUMERIC.
    return "CASE WHEN ISNUMERIC($colExpr) = 1 THEN CAST($colExpr AS INT) ELSE 999999999 END";
}

function telematics_ignition_on_expr($colExpr) {
    // Same on/off normalization assumption as the front end's ignitionClass().
    return "CASE WHEN LOWER(LTRIM(RTRIM($colExpr))) IN ('on','y','yes','1') THEN 1 ELSE 0 END";
}

/**
 * Builds the CTE chain (everything between ";WITH" and the caller's own final
 * SELECT) that detects trip Start/Stop events for every vehicle in $where.
 *
 * A ping is "moving" when ignition is On AND GPSSpeed > 0. Consecutive pings
 * of the same moving/stopped state form a "run" ("gaps and islands", since
 * SQL Server 2008 has no LAG/LEAD to compare directly to the previous row).
 * A stopped run only counts as a genuine Stop if it contains an ignition-off
 * ping (always - turning the engine off is unambiguous) OR it lasted at
 * least $thresholdSeconds before movement resumed (a brief red-light idle
 * with ignition still on doesn't count). A Start is the first ping of a
 * moving run that comes right after a qualifying Stop run (or is the very
 * first run seen for that vehicle in range, treated the same as following
 * a stop).
 *
 * How long a stopped run "lasted" is measured up to when the NEXT run
 * (movement resuming) actually starts, not just the span between the
 * stopped run's own first and last ping. Those aren't the same thing: the
 * unit polls far less often while stationary/idling than while moving (e.g.
 * every 30 min parked vs. every few min in motion), so a short real-world
 * stop - a few minutes at a dock, a red light held a bit long - very often
 * shows up as exactly ONE 0-mph ping. Measured against its own first/last
 * ping that's a span of zero, which could never clear any threshold no
 * matter how low, silently dropping every single-ping stop regardless of
 * how long it actually was. Measuring to the start of the next run instead
 * reflects how long the vehicle actually sat still before moving again.
 *
 * Exposes two CTEs the caller can use: `base` (every ping, with a `rn`
 * column for joining) and `eventIslands` (EvVehicleNumber, EvFirstRn,
 * EventType) - join them as:
 *   base JOIN eventIslands ON eventIslands.EvVehicleNumber = base.VehicleNumber
 *                          AND eventIslands.EvFirstRn = base.rn
 * (the Ev-prefixed names avoid column-name collisions with base.* after the join)
 */
/* The Start/Stop events of the selection, computed ONCE into a global temp table (each request used to run the whole
   window-function CTE three times). Returns the table name; every later query just reads it. */
/**
 * "In our yards" condition (dbo.Places, type Yard or Terminal: within the place's radius -- 300 m if blank --
 * or the ping's place name contains the place's GPS place name). Returns '' for no yard filter. Unqualified Latitude /
 * Longitude / Location, so it works on dbo.vGPSPosition and on the events CTE alike.
 */
function telematics_yard_cond($mode) {
    if ($mode !== 'in' && $mode !== 'out') return '';
    $in = "EXISTS (SELECT 1 FROM (SELECT Latitude AS yLat, Longitude AS yLon, RadiusM AS yRad, GeofenceName AS yTxt FROM dbo.Places WHERE Active = 1 AND PlaceType IN ('Yard', 'Terminal')) yd
            WHERE (ISNULL(yd.yTxt, '') <> '' AND CHARINDEX(yd.yTxt, Location) > 0)
               OR (yd.yLat IS NOT NULL AND yd.yLon IS NOT NULL AND Latitude IS NOT NULL AND Longitude IS NOT NULL
                   AND SQRT(SQUARE((Latitude - yd.yLat) * 111320.0) + SQUARE((Longitude - yd.yLon) * 111320.0 * COS(RADIANS(yd.yLat)))) <= ISNULL(NULLIF(yd.yRad, 0), 300)))";
    return $mode === 'in' ? " AND $in" : " AND NOT $in";
}
function telematics_events_table(PDO $pdo, string $where, array $params, int $thresholdSeconds, string $post = ''): string {
    $t = '##tev_' . bin2hex(random_bytes(6));
    telematics_run($pdo, "
        ;WITH " . telematics_trip_events_cte($where, $thresholdSeconds) . "
        SELECT base.*, eventIslands.EventType INTO $t
        FROM base
        JOIN eventIslands ON eventIslands.EvVehicleNumber = base.VehicleNumber AND eventIslands.EvFirstRn = base.rn
        WHERE 1 = 1 $post
    ", $params);
    return $t;
}
function telematics_drop_table(PDO $pdo, $t) { try { $pdo->exec("DROP TABLE $t"); } catch (Throwable $e) { } }

function telematics_trip_events_cte($where, $thresholdSeconds) {
    $onExpr = telematics_ignition_on_expr('Ignition');
    return "
        baseRaw AS (
            SELECT id, VehicleNumber, DriverIDAlpha, DriverName, GPSDateTime, GPSSpeed, ECMSpeed,
                   Heading, Ignition, Location, LocationSource, GPSOdometer, ECMOdometer, Latitude, Longitude,
                   $onExpr AS IgnOn,
                   ROW_NUMBER() OVER (PARTITION BY VehicleNumber ORDER BY GPSDateTime, id) AS rn
            FROM dbo.vGPSPosition
            $where
        ),
        -- IsMoving: a silent gap (>= threshold with no pings) where the odometer did not change
        -- (or coordinates, if no odometer) means the unit sat still, whatever the last ping's speed said.
        base AS (
            SELECT a.id, a.VehicleNumber, a.DriverIDAlpha, a.DriverName, a.GPSDateTime, a.GPSSpeed, a.ECMSpeed,
                   a.Heading, a.Ignition, a.Location, a.LocationSource, a.GPSOdometer, a.ECMOdometer, a.Latitude, a.Longitude,
                   CASE WHEN a.IgnOn = 1 AND a.GPSSpeed > 0
                             AND NOT (b.rn IS NOT NULL AND DATEDIFF(SECOND, a.GPSDateTime, b.GPSDateTime) >= $thresholdSeconds
                                      AND (CASE WHEN COALESCE(a.GPSOdometer, a.ECMOdometer) IS NOT NULL AND COALESCE(b.GPSOdometer, b.ECMOdometer) IS NOT NULL
                                                THEN CASE WHEN COALESCE(a.GPSOdometer, a.ECMOdometer) = COALESCE(b.GPSOdometer, b.ECMOdometer) THEN 1 ELSE 0 END
                                                ELSE CASE WHEN ABS(a.Latitude - b.Latitude) < 0.0005 AND ABS(a.Longitude - b.Longitude) < 0.0005 THEN 1 ELSE 0 END
                                           END) = 1)
                        THEN 1 ELSE 0 END AS IsMoving,
                   CASE WHEN a.IgnOn = 1 THEN 0 ELSE 1 END AS IsIgnOff,
                   a.rn
            FROM baseRaw a
            LEFT JOIN baseRaw b ON b.VehicleNumber = a.VehicleNumber AND b.rn = a.rn + 1
        ),
        islandGrp AS (
            SELECT *, rn - ROW_NUMBER() OVER (PARTITION BY VehicleNumber, IsMoving ORDER BY GPSDateTime, id) AS IslandGroupKey
            FROM base
        ),
        islands AS (
            SELECT VehicleNumber, IsMoving, IslandGroupKey,
                   MIN(GPSDateTime) AS IslandStart, MAX(GPSDateTime) AS IslandEnd,
                   MAX(IsIgnOff) AS HasIgnOff, MIN(rn) AS FirstRn
            FROM islandGrp
            GROUP BY VehicleNumber, IsMoving, IslandGroupKey
        ),
        islandsSeq AS (
            SELECT *, ROW_NUMBER() OVER (PARTITION BY VehicleNumber ORDER BY IslandStart) AS IslandSeq
            FROM islands
        ),
        -- Self-join to the next island (by sequence) so a stopped island's
        -- qualifying duration can be measured up to when movement actually
        -- resumed, rather than the (often zero) span within its own pings.
        -- Same self-join pattern as withPrevIsland below, just +1 instead of
        -- -1, since SQL Server 2008 has no LEAD()/LAG().
        withNextIsland AS (
            SELECT curr.*, nextIsl.IslandStart AS NextIslandStart
            FROM islandsSeq curr
            LEFT JOIN islandsSeq nextIsl ON nextIsl.VehicleNumber = curr.VehicleNumber AND nextIsl.IslandSeq = curr.IslandSeq + 1
        ),
        qualified AS (
            SELECT *,
                   CASE WHEN IsMoving = 0 AND (HasIgnOff = 1 OR DATEDIFF(SECOND, IslandStart, ISNULL(NextIslandStart, IslandEnd)) >= $thresholdSeconds)
                        THEN 1 ELSE 0 END AS Qualifies
            FROM withNextIsland
        ),
        withPrevIsland AS (
            SELECT curr.*, prevIsl.Qualifies AS PrevIslandQualifies, prevIsl.IsMoving AS PrevIslandIsMoving
            FROM qualified curr
            LEFT JOIN qualified prevIsl ON prevIsl.VehicleNumber = curr.VehicleNumber AND prevIsl.IslandSeq = curr.IslandSeq - 1
        ),
        eventIslands AS (
            SELECT VehicleNumber AS EvVehicleNumber, FirstRn AS EvFirstRn, 'Stop' AS EventType
            FROM withPrevIsland
            WHERE IsMoving = 0 AND Qualifies = 1
            UNION ALL
            SELECT VehicleNumber AS EvVehicleNumber, FirstRn AS EvFirstRn, 'Start' AS EventType
            FROM withPrevIsland
            WHERE IsMoving = 1
                AND (PrevIslandIsMoving = 0 OR PrevIslandIsMoving IS NULL)
                AND (PrevIslandQualifies = 1 OR PrevIslandQualifies IS NULL)
        )
    ";
}

// ---- Shared row/marker shaping, used by both flat and group_detail modes ----
function telematics_map_row($r) {
    return [
        'id'       => (int) $r['id'],
        'time'     => $r['GPSDateTime'],
        'unit'     => $r['VehicleNumber'],
        'driver'   => $r['DriverName'],
        'driverId' => $r['DriverIDAlpha'],
        'gpsSpeed' => $r['GPSSpeed'],
        'ecmSpeed' => $r['ECMSpeed'],
        'heading'  => $r['Heading'],
        'ignition' => $r['Ignition'],
        'location' => ping_place_label($r['Location'], $r['Latitude'] ?? null, $r['Longitude'] ?? null),
        'locSrc'   => $r['LocationSource'] ?? null,
        'odometer' => $r['GPSOdometer'] ?? $r['ECMOdometer'],
        'lat'      => $r['Latitude'] !== null ? (float) $r['Latitude'] : null,
        'lng'      => $r['Longitude'] !== null ? (float) $r['Longitude'] : null,
        'eventType' => $r['EventType'] ?? null,
    ];
}
function telematics_map_marker($m) {
    return [
        'unit'     => $m['VehicleNumber'],
        'driver'   => $m['DriverName'],
        'driverId' => $m['DriverIDAlpha'],
        'lat'      => (float) $m['Latitude'],
        'lng'      => (float) $m['Longitude'],
        'speed'    => (int) $m['GPSSpeed'],
        'ignition' => $m['Ignition'],
        'location' => ping_place_label($m['Location'], $m['Latitude'] ?? null, $m['Longitude'] ?? null),
        'time'     => $m['GPSDateTime'],
        'eventType' => $m['EventType'] ?? null,
    ];
}

try {
    $start  = telematics_str($_GET['start'] ?? '');
    $end    = telematics_str($_GET['end'] ?? '');
    // Asset Selections are multi-select: "a|b|c" (or ALL / empty for no filter)
    $unitV   = tm_vals($_GET['unit'] ?? '');
    $driverV = tm_vals($_GET['driver'] ?? '');
    $termV   = tm_vals($_GET['terminal'] ?? '');
    $yardSql = telematics_yard_cond(telematics_str($_GET['yard'] ?? ''));
    $mode   = telematics_str($_GET['mode'] ?? 'summary');
    $group  = telematics_str($_GET['group'] ?? 'none');
    if (!in_array($group, ['none', 'unit', 'driver', 'day'], true)) {
        $group = 'none';
    }
    $onlyStartStop = (telematics_str($_GET['points'] ?? 'all') === 'startstop');
    $includeBreadcrumbs = (telematics_str($_GET['breadcrumbs'] ?? '0') === '1');
    // How long GPSSpeed has to stay at 0 (with ignition still on) before it counts
    // as a genuine Stop rather than a brief idle - e.g. a red light. An ignition
    // going Off always counts as a Stop regardless of this. Not yet exposed in the
    // UI; override via ?stopThresholdSeconds=NNN for now if 180 (3 min) is wrong
    // for your fleet. Cast+clamped so it's safe to interpolate directly into SQL.
    $stopThresholdSeconds = (int) ($_GET['stopThresholdSeconds'] ?? 180);
    if ($stopThresholdSeconds < 0 || $stopThresholdSeconds > 3600) {
        $stopThresholdSeconds = 180;
    }

    // Default to yesterday if the range is missing or malformed.
    if (!telematics_valid_date($start) || !telematics_valid_date($end)) {
        $y = (new DateTime('yesterday'))->format('Y-m-d');
        $start = $y;
        $end = $y;
    }
    if ($start > $end) {
        [$start, $end] = [$end, $start];
    }

    $pdo = get_pdo();

    // ---- Date-only WHERE clause, used by the lookups mode below (unit/driver
    // dropdowns are scoped to the date range only, not to each other) ----
    $dateWhere = 'WHERE GPSDateTime >= :startDt AND GPSDateTime < :endDt';
    $dateParams = [
        ':startDt' => $start . ' 00:00:00',
        ':endDt'   => (new DateTime($end))->modify('+1 day')->format('Y-m-d') . ' 00:00:00',
    ];

    // =====================================================================
    // MODE: lookups — Driver/Unit dropdown options for the selected date range,
    // cross-filtered by whichever OTHER Asset Selection is currently active
    // (picking a Driver narrows Unit to vehicles they actually drove, and
    // picking a Unit narrows Driver to people who actually drove it).
    // =====================================================================
    if ($mode === 'lookups') {
        $numericUnitOrder = telematics_numeric_sort_expr('VehicleNumber');
        $unitsWhere = $dateWhere;
        $unitsParams = $dateParams;
        $unitsWhere .= tm_in('DriverIDAlpha', $driverV, 'ld', $unitsParams);
        $unitsWhere .= tm_term('DriverIDAlpha', $termV, 'lt', $unitsParams);
        $units = telematics_run($pdo, "
            SELECT DISTINCT VehicleNumber,
                $numericUnitOrder AS SortKey
            FROM dbo.vGPSPosition
            $unitsWhere AND VehicleNumber IS NOT NULL AND VehicleNumber <> ''
            ORDER BY SortKey
        ", $unitsParams)->fetchAll(PDO::FETCH_COLUMN);

        $driversWhere = $dateWhere;
        $driversParams = $dateParams;
        $driversWhere .= tm_in('VehicleNumber', $unitV, 'lu', $driversParams);
        $driversWhere .= tm_term('DriverIDAlpha', $termV, 'lt', $driversParams);
        $drivers = telematics_run($pdo, "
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
    $where .= tm_in('VehicleNumber', $unitV, 'u', $params);
    $where .= tm_in('DriverIDAlpha', $driverV, 'd', $params);
    $where .= tm_term('DriverIDAlpha', $termV, 't', $params);
    // Start/Stop events are worked out from ALL of a unit's pings, then the yard filter is applied to the events
    // ($evWhere / $yardSql below), so a truck leaving the yard still gets its Start.
    $evWhere = $where;
    $where .= $yardSql;

    // =====================================================================
    // MODE: day_units — Unit sub-groups for one specific day (shown when a
    // Day group row is expanded, instead of jumping straight to raw pings).
    // =====================================================================
    if ($mode === 'day_units') {
        $day = telematics_str($_GET['day'] ?? '');
        if (!telematics_valid_date($day)) {
            echo json_encode(['ok' => false, 'error' => 'Invalid day']);
            exit;
        }
        $dayOnlyWhere = 'WHERE GPSDateTime >= :dayStart AND GPSDateTime < :dayEnd';
        $dayOnlyParams = [
            ':dayStart' => $day . ' 00:00:00',
            ':dayEnd'   => (new DateTime($day))->modify('+1 day')->format('Y-m-d') . ' 00:00:00',
        ];
        $dayOnlyWhere .= tm_in('VehicleNumber', $unitV, 'u', $dayOnlyParams);
        $dayOnlyWhere .= tm_in('DriverIDAlpha', $driverV, 'd', $dayOnlyParams);
        $dayOnlyWhere .= tm_term('DriverIDAlpha', $termV, 't', $dayOnlyParams);
        $dayOnlyWhere .= $yardSql;

        $rows = telematics_run($pdo, "
            SELECT
                VehicleNumber,
                COUNT(*) AS PingCount,
                COUNT(DISTINCT DriverIDAlpha) AS DriverCount,
                MIN(GPSDateTime) AS FirstPing,
                MAX(GPSDateTime) AS LastPing,
                AVG(CAST(GPSSpeed AS FLOAT)) AS AvgSpeed,
                MAX(GPSSpeed) AS MaxSpeed,
                MAX(COALESCE(GPSOdometer, ECMOdometer)) - MIN(COALESCE(GPSOdometer, ECMOdometer)) AS DistanceMiles
            FROM dbo.vGPSPosition
            $dayOnlyWhere
            GROUP BY VehicleNumber
            ORDER BY PingCount DESC
        ", $dayOnlyParams)->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'ok' => true,
            'day' => $day,
            'units' => array_map(function ($r) {
                return [
                    'unit'          => $r['VehicleNumber'],
                    'pingCount'     => (int) $r['PingCount'],
                    'driverCount'   => (int) $r['DriverCount'],
                    'firstPing'     => $r['FirstPing'],
                    'lastPing'      => $r['LastPing'],
                    'avgSpeed'      => round((float) $r['AvgSpeed'], 1),
                    'maxSpeed'      => (int) $r['MaxSpeed'],
                    'distanceMiles' => round(max(0.0, (float) $r['DistanceMiles']), 1),
                ];
            }, $rows),
        ]);
        exit;
    }

    // =====================================================================
    // MODE: sub_days — Day sub-groups for one specific Unit or Driver (shown
    // when a By Unit / By Driver group row is expanded). Distance is computed
    // per (day, vehicle) then summed per day, same pattern as everywhere else
    // in this file - correct even for a Driver who used more than one vehicle
    // on the same day, where a naive per-day MAX-MIN odometer would be wrong.
    // =====================================================================
    if ($mode === 'sub_days') {
        $parentType = telematics_str($_GET['parentType'] ?? 'unit');
        if (!in_array($parentType, ['unit', 'driver'], true)) {
            $parentType = 'unit';
        }
        $parentValue = telematics_str($_GET['parentValue'] ?? '');

        // Full selected date range (not just one day) + the parent dimension,
        // still respecting whichever OTHER Asset Selection is active.
        $subWhere = $dateWhere;
        $subParams = $dateParams;
        if ($parentType === 'unit') {
            $subWhere .= ' AND VehicleNumber = :parentValue';
            $subParams[':parentValue'] = $parentValue;
            $subWhere .= tm_in('DriverIDAlpha', $driverV, 'd', $subParams);
            $subWhere .= tm_term('DriverIDAlpha', $termV, 't', $subParams);
        } else { // driver
            if ($parentValue === '') {
                $subWhere .= " AND (DriverIDAlpha IS NULL OR DriverIDAlpha = '')";
            } else {
                $subWhere .= ' AND DriverIDAlpha = :parentValue';
                $subParams[':parentValue'] = $parentValue;
            }
            $subWhere .= tm_in('VehicleNumber', $unitV, 'u', $subParams);
        }
        $subWhere .= $yardSql;

        $rows = telematics_run($pdo, "
            ;WITH agg AS (
                SELECT
                    CONVERT(varchar(10), GPSDateTime, 120) AS Day,
                    COUNT(*) AS PingCount,
                    COUNT(DISTINCT VehicleNumber) AS UnitCount,
                    COUNT(DISTINCT DriverIDAlpha) AS DriverCount,
                    MIN(GPSDateTime) AS FirstPing,
                    MAX(GPSDateTime) AS LastPing,
                    AVG(CAST(GPSSpeed AS FLOAT)) AS AvgSpeed,
                    MAX(GPSSpeed) AS MaxSpeed
                FROM dbo.vGPSPosition
                $subWhere
                GROUP BY CONVERT(varchar(10), GPSDateTime, 120)
            ),
            distRaw AS (
                SELECT CONVERT(varchar(10), GPSDateTime, 120) AS Day, VehicleNumber,
                       MAX(COALESCE(GPSOdometer, ECMOdometer)) - MIN(COALESCE(GPSOdometer, ECMOdometer)) AS UnitDelta
                FROM dbo.vGPSPosition
                $subWhere AND COALESCE(GPSOdometer, ECMOdometer) IS NOT NULL
                GROUP BY CONVERT(varchar(10), GPSDateTime, 120), VehicleNumber
            ),
            dist AS (
                SELECT Day, SUM(UnitDelta) AS DistanceMiles FROM distRaw GROUP BY Day
            )
            SELECT agg.Day, agg.PingCount, agg.UnitCount, agg.DriverCount, agg.FirstPing, agg.LastPing,
                   agg.AvgSpeed, agg.MaxSpeed, ISNULL(dist.DistanceMiles, 0) AS DistanceMiles
            FROM agg LEFT JOIN dist ON dist.Day = agg.Day
            ORDER BY agg.Day ASC
        ", $subParams)->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'ok' => true,
            'parentType' => $parentType,
            'parentValue' => $parentValue,
            'days' => array_map(function ($r) {
                return [
                    'day'           => $r['Day'],
                    'pingCount'     => (int) $r['PingCount'],
                    'unitCount'     => (int) $r['UnitCount'],
                    'driverCount'   => (int) $r['DriverCount'],
                    'firstPing'     => $r['FirstPing'],
                    'lastPing'      => $r['LastPing'],
                    'avgSpeed'      => round((float) $r['AvgSpeed'], 1),
                    'maxSpeed'      => (int) $r['MaxSpeed'],
                    'distanceMiles' => round(max(0.0, (float) $r['DistanceMiles']), 1),
                ];
            }, $rows),
        ]);
        exit;
    }

    // =====================================================================
    // MODE: group_detail — the pings inside one expanded group row (or, with
    // withinDay set, inside one Unit nested under one Day).
    // =====================================================================
    if ($mode === 'group_detail') {
        $groupType = telematics_str($_GET['groupType'] ?? 'unit');
        if (!in_array($groupType, ['unit', 'driver', 'day'], true)) {
            $groupType = 'unit';
        }
        $groupValue = telematics_str($_GET['groupValue'] ?? '');
        $withinDay = telematics_str($_GET['withinDay'] ?? '');

        // The leaf's own narrowing (which unit/driver/day, plus optionally which
        // single day on top of that), kept separate from $where so start/stop
        // detection below can still see the full chronological picture.
        $extraCondition = '';
        $extraParams = [];
        if ($groupType === 'unit') {
            $extraCondition .= ' AND VehicleNumber = :gv';
            $extraParams[':gv'] = $groupValue;
        } elseif ($groupType === 'driver') {
            if ($groupValue === '') {
                $extraCondition .= " AND (DriverIDAlpha IS NULL OR DriverIDAlpha = '')"; // the "(No driver)" group
            } else {
                $extraCondition .= ' AND DriverIDAlpha = :gv';
                $extraParams[':gv'] = $groupValue;
            }
        } else { // day
            $extraCondition .= ' AND CONVERT(varchar(10), GPSDateTime, 120) = :gv';
            $extraParams[':gv'] = $groupValue;
        }
        if ($withinDay !== '' && telematics_valid_date($withinDay)) {
            $extraCondition .= ' AND CONVERT(varchar(10), GPSDateTime, 120) = :withinDay';
            $extraParams[':withinDay'] = $withinDay;
        }

        // Fixed, non-user-controlled cap - inlined directly rather than bound as a
        // parameter, since SQL Server's TOP (@p) needs an int-typed bind and PDO's
        // execute($array) binds everything as strings by default.
        $CAP = 2000;

        // track=1: the group's route for the map (no table detail) -- every located ping, thinned to ~900 points
        if (telematics_str($_GET['track'] ?? '') === '1') {
            $trackRows = telematics_run($pdo, "
                SELECT TOP (20000)
                    id, VehicleNumber, DriverIDAlpha, DriverName, GPSDateTime, GPSSpeed, ECMSpeed,
                    Heading, Ignition, Location, LocationSource, GPSOdometer, ECMOdometer, Latitude, Longitude
                FROM dbo.vGPSPosition
                $where$extraCondition AND Latitude IS NOT NULL AND Longitude IS NOT NULL AND Latitude <> 0 AND Longitude <> 0
                ORDER BY VehicleNumber, GPSDateTime
            ", $params + $extraParams)->fetchAll(PDO::FETCH_ASSOC);
            $trackTotal = count($trackRows);
            if ($trackTotal > 900) {
                $step = (int) ceil($trackTotal / 900);
                $thin = [];
                foreach ($trackRows as $i => $tr) { if ($i % $step === 0 || $i === $trackTotal - 1) $thin[] = $tr; }
                $trackRows = $thin;
            }
            echo json_encode(['ok' => true, 'rows' => array_map('telematics_map_row', $trackRows), 'total' => $trackTotal]);
            exit;
        }

        if ($onlyStartStop) {
            // Detect Start/Stop across the FULL selected range for each vehicle
            // (so a leaf narrowed to one day still compares correctly against the
            // last ping of the day before), then narrow the OUTPUT to this leaf.
            $evT = telematics_events_table($pdo, $evWhere, $params, $stopThresholdSeconds, $yardSql);
            $totalInGroup = (int) telematics_run($pdo, "SELECT COUNT(*) FROM $evT WHERE 1 = 1 $extraCondition", $extraParams)->fetchColumn();
            $rows = telematics_run($pdo, "
                SELECT TOP ($CAP) *
                FROM $evT
                WHERE 1 = 1 $extraCondition
                ORDER BY GPSDateTime ASC
            ", $extraParams)->fetchAll(PDO::FETCH_ASSOC);
            telematics_drop_table($pdo, $evT);
        } else {
            $detailWhere = $where . $extraCondition;
            $detailParams = $params + $extraParams;
            $totalInGroup = (int) telematics_run($pdo, "SELECT COUNT(*) FROM dbo.vGPSPosition $detailWhere", $detailParams)->fetchColumn();

            $rows = telematics_run($pdo, "
                SELECT TOP ($CAP)
                    id, VehicleNumber, DriverIDAlpha, DriverName, GPSDateTime, GPSSpeed, ECMSpeed,
                    Heading, Ignition, Location, LocationSource, GPSOdometer, ECMOdometer, Latitude, Longitude
                FROM dbo.vGPSPosition
                $detailWhere
                ORDER BY GPSDateTime ASC
            ", $detailParams)->fetchAll(PDO::FETCH_ASSOC);
        }

        if ($evTable !== null) { telematics_drop_table($pdo, $evTable); $evTable = null; }
    echo json_encode([
            'ok' => true,
            'rows' => array_map('telematics_map_row', $rows),
            'totalInGroup' => $totalInGroup,
            'truncated' => $totalInGroup > $CAP,
        ]);
        exit;
    }

    // =====================================================================
    // MODE: summary — stats, markers, heat, and either flat rows or groups
    // =====================================================================

    // ---- Summary stats (always computed, regardless of grouping mode) ----
    $statsRow = telematics_run($pdo, "
        SELECT
            COUNT(*) AS TotalPings,
            COUNT(DISTINCT VehicleNumber) AS ActiveUnits,
            COUNT(DISTINCT DriverIDAlpha) AS ActiveDrivers,
            AVG(CAST(GPSSpeed AS FLOAT)) AS AvgSpeed,
            MAX(GPSSpeed) AS MaxSpeed
        FROM dbo.vGPSPosition
        $where
    ", $params)->fetch(PDO::FETCH_ASSOC);

    $distRows = telematics_run($pdo, "
        SELECT VehicleNumber,
               MAX(COALESCE(GPSOdometer, ECMOdometer)) - MIN(COALESCE(GPSOdometer, ECMOdometer)) AS Delta
        FROM dbo.vGPSPosition
        $where AND COALESCE(GPSOdometer, ECMOdometer) IS NOT NULL
        GROUP BY VehicleNumber
    ", $params)->fetchAll(PDO::FETCH_ASSOC);
    $totalMiles = 0.0;
    foreach ($distRows as $r) {
        $totalMiles += max(0.0, (float) $r['Delta']);
    }

    // ---- Map markers + heat: latest position per unit (normal), or Start/Stop
    // ignition-transition events only (when the Trip Points filter is active) ----
    $evTable = null;
    if ($onlyStartStop) {
        $EVENT_CAP = 3000;
        $evTable = telematics_events_table($pdo, $evWhere, $params, $stopThresholdSeconds, $yardSql);
        $eventMarkers = telematics_run($pdo, "
            SELECT TOP ($EVENT_CAP) VehicleNumber, DriverIDAlpha, DriverName, GPSDateTime,
                   GPSSpeed, Ignition, Location, Latitude, Longitude, EventType
            FROM $evTable
            WHERE Latitude IS NOT NULL AND Longitude IS NOT NULL
                AND Latitude <> 0 AND Longitude <> 0
            ORDER BY GPSDateTime DESC
        ", [])->fetchAll(PDO::FETCH_ASSOC);
        $markers = $eventMarkers;
        $heat = []; // the events themselves are the point of this view - no density trail
    } else {
        $markers = telematics_run($pdo, "
            ;WITH latest AS (
                SELECT
                    VehicleNumber, DriverIDAlpha, DriverName, GPSDateTime, GPSSpeed, Ignition, Location,
                    Latitude, Longitude,
                    ROW_NUMBER() OVER (PARTITION BY VehicleNumber ORDER BY GPSDateTime DESC) AS rn
                FROM dbo.vGPSPosition
                $where AND Latitude IS NOT NULL AND Longitude IS NOT NULL
                    AND Latitude <> 0 AND Longitude <> 0
            )
            SELECT * FROM latest WHERE rn = 1
        ", $params)->fetchAll(PDO::FETCH_ASSOC);

        // ---- Heat layer: systematic sample of the ping trail, capped ~8000 points ----
        $totalPingsForSampling = (int) ($statsRow['TotalPings'] ?? 0);
        $HEAT_CAP = 8000;
        $every = max(1, (int) ceil($totalPingsForSampling / $HEAT_CAP));
        $heatParams = $params + [':every' => $every];
        $heat = telematics_run($pdo, "
            ;WITH ordered AS (
                SELECT Latitude, Longitude,
                       ROW_NUMBER() OVER (ORDER BY GPSDateTime) AS RowNum
                FROM dbo.vGPSPosition
                $where AND Latitude IS NOT NULL AND Longitude IS NOT NULL
                    AND Latitude <> 0 AND Longitude <> 0
            )
            SELECT Latitude, Longitude FROM ordered WHERE RowNum % :every = 0
        ", $heatParams)->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---- Breadcrumb trail: each vehicle's route, chronologically, sampled down
    // to a manageable point count per vehicle (not a global sample - unlike heat,
    // this must stay grouped and ordered per vehicle to draw a sane line) ----
    $breadcrumbsByUnit = [];
    if ($includeBreadcrumbs && !$onlyStartStop) {
        $MAX_POINTS_PER_VEHICLE = 300;
        $breadcrumbRows = telematics_run($pdo, "
            ;WITH base AS (
                SELECT VehicleNumber, DriverIDAlpha, DriverName, GPSDateTime, GPSSpeed, Ignition, Location,
                       Latitude, Longitude,
                       ROW_NUMBER() OVER (PARTITION BY VehicleNumber ORDER BY GPSDateTime, id) AS rn,
                       COUNT(*) OVER (PARTITION BY VehicleNumber) AS VehicleTotal
                FROM dbo.vGPSPosition
                $where AND Latitude IS NOT NULL AND Longitude IS NOT NULL
                    AND Latitude <> 0 AND Longitude <> 0
            )
            SELECT VehicleNumber, DriverIDAlpha, DriverName, GPSDateTime, GPSSpeed, Ignition, Location,
                   Latitude, Longitude
            FROM base
            WHERE rn % CAST(CASE WHEN VehicleTotal > $MAX_POINTS_PER_VEHICLE
                                  THEN CEILING(VehicleTotal * 1.0 / $MAX_POINTS_PER_VEHICLE)
                                  ELSE 1 END AS INT) = 0
            ORDER BY VehicleNumber, GPSDateTime
        ", $params)->fetchAll(PDO::FETCH_ASSOC);

        foreach ($breadcrumbRows as $r) {
            $v = $r['VehicleNumber'];
            if (!isset($breadcrumbsByUnit[$v])) {
                $breadcrumbsByUnit[$v] = [];
            }
            $breadcrumbsByUnit[$v][] = [
                'lat'      => (float) $r['Latitude'],
                'lng'      => (float) $r['Longitude'],
                'time'     => $r['GPSDateTime'],
                'speed'    => $r['GPSSpeed'],
                'ignition' => $r['Ignition'],
                'location' => ping_place_label($r['Location'], $r['Latitude'] ?? null, $r['Longitude'] ?? null),
                'driver'   => $r['DriverName'],
                'driverId' => $r['DriverIDAlpha'],
            ];
        }
    }

    $out = [
        'ok' => true,
        'group' => $group,
        'points' => $onlyStartStop ? 'startstop' : 'all',
        'stats' => [
            'totalPings'    => (int) ($statsRow['TotalPings'] ?? 0),
            'activeUnits'   => (int) ($statsRow['ActiveUnits'] ?? 0),
            'activeDrivers' => (int) ($statsRow['ActiveDrivers'] ?? 0),
            'avgSpeed'      => round((float) ($statsRow['AvgSpeed'] ?? 0), 1),
            'maxSpeed'      => (int) ($statsRow['MaxSpeed'] ?? 0),
            'distanceMiles' => round($totalMiles, 1),
        ],
        'markers' => array_map('telematics_map_marker', $markers),
        'heat' => array_map(function ($p) {
            return [(float) $p['Latitude'], (float) $p['Longitude'], 0.5];
        }, $heat),
        'breadcrumbs' => array_map(function ($unit, $points) {
            return ['unit' => $unit, 'points' => $points];
        }, array_keys($breadcrumbsByUnit), array_values($breadcrumbsByUnit)),
    ];

    $pageSize = 50;
    $page = max(1, (int) ($_GET['page'] ?? 1));

    if ($group === 'none') {
        // ---- Flat, sortable, paginated ping list ----
        $sortMap = [
            'datetime' => 'GPSDateTime', 'unit' => 'VehicleNumber', 'driver' => 'DriverName',
            'speed' => 'GPSSpeed', 'ecmspeed' => 'ECMSpeed', 'heading' => 'Heading',
            'ignition' => 'Ignition', 'location' => 'Location', 'locsrc' => 'LocationSource', 'odometer' => 'GPSOdometer',
        ];
        $sortKey = telematics_str($_GET['sort'] ?? 'datetime');
        $sortCol = $sortMap[$sortKey] ?? 'GPSDateTime';
        if ($sortKey === 'unit') {
            $sortCol = telematics_numeric_sort_expr('VehicleNumber');
        }
        $sortDir = (strtoupper(telematics_str($_GET['dir'] ?? 'DESC')) === 'ASC') ? 'ASC' : 'DESC';

        if ($onlyStartStop) {
            if ($evTable === null) $evTable = telematics_events_table($pdo, $evWhere, $params, $stopThresholdSeconds, $yardSql);
            $totalRows = (int) telematics_run($pdo, "SELECT COUNT(*) FROM $evTable", [])->fetchColumn();
            $totalPages = max(1, (int) ceil($totalRows / $pageSize));
            $page = min($page, $totalPages);
            $startRow = ($page - 1) * $pageSize + 1;
            $endRow   = $startRow + $pageSize - 1;

            $rowParams = [':startRow' => $startRow, ':endRow' => $endRow];
            $rows = telematics_run($pdo, "
                ;WITH joined AS (
                    SELECT *, ROW_NUMBER() OVER (ORDER BY $sortCol $sortDir, id $sortDir) AS RowNum
                    FROM $evTable
                )
                SELECT * FROM joined
                WHERE RowNum BETWEEN :startRow AND :endRow
                ORDER BY RowNum
            ", $rowParams)->fetchAll(PDO::FETCH_ASSOC);
            telematics_drop_table($pdo, $evTable); $evTable = null;
        } else {
            $totalRows = (int) telematics_run($pdo, "SELECT COUNT(*) FROM dbo.vGPSPosition $where", $params)->fetchColumn();
            $totalPages = max(1, (int) ceil($totalRows / $pageSize));
            $page = min($page, $totalPages);
            $startRow = ($page - 1) * $pageSize + 1;
            $endRow   = $startRow + $pageSize - 1;

            $rowParams = $params + [':startRow' => $startRow, ':endRow' => $endRow];
            $rows = telematics_run($pdo, "
                ;WITH ordered AS (
                    SELECT
                        id, VehicleNumber, DriverIDAlpha, DriverName, GPSDateTime, GPSSpeed, ECMSpeed,
                        Heading, Ignition, Location, LocationSource, GPSOdometer, ECMOdometer, Latitude, Longitude,
                        ROW_NUMBER() OVER (ORDER BY $sortCol $sortDir, id $sortDir) AS RowNum
                    FROM dbo.vGPSPosition
                    $where
                )
                SELECT * FROM ordered
                WHERE RowNum BETWEEN :startRow AND :endRow
                ORDER BY RowNum
            ", $rowParams)->fetchAll(PDO::FETCH_ASSOC);
        }

        $out['rows'] = array_map('telematics_map_row', $rows);
        $out['page'] = $page;
        $out['pageSize'] = $pageSize;
        $out['totalRows'] = $totalRows;
        $out['totalPages'] = $totalPages;
    } else {
        // ---- Grouped summary rows (by Unit, Driver, or Day) ----
        if ($group === 'unit') {
            $groupByExpr    = 'VehicleNumber';
            $groupKeyExpr   = 'VehicleNumber';
            $groupLabelExpr = 'VehicleNumber';
        } elseif ($group === 'driver') {
            // Pings with no driver (NULL or empty ID/name) are one "(No driver)" group
            $groupByExpr    = "ISNULL(DriverIDAlpha, ''), ISNULL(DriverName, '')";
            $groupKeyExpr   = "ISNULL(DriverIDAlpha, '')";
            $groupLabelExpr = "CASE WHEN ISNULL(DriverIDAlpha, '') = '' AND ISNULL(DriverName, '') = '' THEN '(No driver)' WHEN ISNULL(DriverName, '') = '' THEN ISNULL(DriverIDAlpha, '') ELSE ISNULL(DriverName, '') END";
        } else { // day
            $groupByExpr    = 'CONVERT(varchar(10), GPSDateTime, 120)';
            $groupKeyExpr   = 'CONVERT(varchar(10), GPSDateTime, 120)';
            $groupLabelExpr = 'CONVERT(varchar(10), GPSDateTime, 120)';
        }

        $groupSortMap = [
            'label' => 'GroupLabel', 'count' => 'PingCount', 'units' => 'UnitCount',
            'drivers' => 'DriverCount', 'distance' => 'DistanceMiles',
            'avgspeed' => 'AvgSpeed', 'maxspeed' => 'MaxSpeed',
            'first' => 'FirstPing', 'last' => 'LastPing',
        ];
        $groupSortKey = telematics_str($_GET['sort'] ?? 'count');
        $groupSortCol = $groupSortMap[$groupSortKey] ?? 'PingCount';
        if ($group === 'unit' && $groupSortKey === 'label') {
            $groupSortCol = telematics_numeric_sort_expr('GroupLabel');
        }
        $groupSortDir = (strtoupper(telematics_str($_GET['dir'] ?? 'DESC')) === 'ASC') ? 'ASC' : 'DESC';

        $totalGroups = (int) telematics_run($pdo, "
            SELECT COUNT(*) FROM (
                SELECT 1 AS gk FROM dbo.vGPSPosition $where GROUP BY $groupByExpr
            ) g
        ", $params)->fetchColumn();
        $totalPages = max(1, (int) ceil($totalGroups / $pageSize));
        $page = min($page, $totalPages);
        $startRow = ($page - 1) * $pageSize + 1;
        $endRow   = $startRow + $pageSize - 1;

        $groupParams = $params + [':startRow' => $startRow, ':endRow' => $endRow];
        $groups = telematics_run($pdo, "
            ;WITH agg AS (
                SELECT
                    $groupKeyExpr AS GroupKey,
                    $groupLabelExpr AS GroupLabel,
                    COUNT(*) AS PingCount,
                    COUNT(DISTINCT VehicleNumber) AS UnitCount,
                    COUNT(DISTINCT DriverIDAlpha) AS DriverCount,
                    MIN(GPSDateTime) AS FirstPing,
                    MAX(GPSDateTime) AS LastPing,
                    AVG(CAST(GPSSpeed AS FLOAT)) AS AvgSpeed,
                    MAX(GPSSpeed) AS MaxSpeed
                FROM dbo.vGPSPosition
                $where
                GROUP BY $groupByExpr
            ),
            distRaw AS (
                SELECT $groupKeyExpr AS GroupKey, VehicleNumber,
                       MAX(COALESCE(GPSOdometer, ECMOdometer)) - MIN(COALESCE(GPSOdometer, ECMOdometer)) AS UnitDelta
                FROM dbo.vGPSPosition
                $where AND COALESCE(GPSOdometer, ECMOdometer) IS NOT NULL
                GROUP BY $groupByExpr, VehicleNumber
            ),
            dist AS (
                SELECT GroupKey, SUM(UnitDelta) AS DistanceMiles FROM distRaw GROUP BY GroupKey
            ),
            combined AS (
                SELECT agg.GroupKey, agg.GroupLabel, agg.PingCount, agg.UnitCount, agg.DriverCount,
                       agg.FirstPing, agg.LastPing, agg.AvgSpeed, agg.MaxSpeed,
                       ISNULL(dist.DistanceMiles, 0) AS DistanceMiles,
                       ROW_NUMBER() OVER (ORDER BY $groupSortCol $groupSortDir) AS RowNum
                FROM agg LEFT JOIN dist ON dist.GroupKey = agg.GroupKey
            )
            SELECT * FROM combined WHERE RowNum BETWEEN :startRow AND :endRow ORDER BY RowNum
        ", $groupParams)->fetchAll(PDO::FETCH_ASSOC);

        $out['groups'] = array_map(function ($g) {
            return [
                'key'           => $g['GroupKey'],
                'label'         => $g['GroupLabel'],
                'pingCount'     => (int) $g['PingCount'],
                'unitCount'     => (int) $g['UnitCount'],
                'driverCount'   => (int) $g['DriverCount'],
                'firstPing'     => $g['FirstPing'],
                'lastPing'      => $g['LastPing'],
                'avgSpeed'      => round((float) $g['AvgSpeed'], 1),
                'maxSpeed'      => (int) $g['MaxSpeed'],
                'distanceMiles' => round((float) $g['DistanceMiles'], 1),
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
