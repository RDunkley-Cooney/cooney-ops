<?php
/**
 * JSON endpoint: GPS pairing of the completed delivery stops (dbo.OrderGpsStops, filled by dbo.RefreshOrderGpsStops, sql/85).
 * GET start, end (Y-m-d, delivery date) -> { ok, gps: [ { o, ar, mt, gn, ga, gd, gs, yb, ya, wb, pp, pm, pd, tm, dm, em, ec, lc } ] }
 *   o order number, ar entered arrival ('Y-m-d H:i', the join key with stops.php), mt match type (geofence / position / stop / none), dn the name to show for the customer's site ("Show as" on the cross-reference page), la / lo the GPS position of the match, rm the match radius in metres,
 *   gn GPS location name, ga / gd GPS arrive / depart, gs GPS minutes on site, yb yard minutes before the entered arrival, ya after the entered departure,
 *   wb minutes waited before the appointment window opened, pp / pm longest stop in the 3 hours before arrival (place, minutes),
 *   pd pickup departure, tm minutes pickup departure to GPS arrival, dm driving minutes, em / ec en-route stop minutes / count, lc late cause.
 * Read-only (report_ro has SELECT on OrderGpsStops via sql/85).
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../../includes/functions.php';
require_page_access_json('utilization-driver');
header('Content-Type: application/json');

$okDate = function ($s) { $d = DateTime::createFromFormat('Y-m-d', (string)$s); return $d && $d->format('Y-m-d') === $s; };
$start = $_GET['start'] ?? ''; $end = $_GET['end'] ?? '';
if (!$okDate($start) || !$okDate($end) || $end < $start) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'start and end (Y-m-d) are required']);
    exit;
}
try {
    $stmt = get_pdo()->prepare("
        SELECT OrderNo, CONVERT(varchar(16), ArrivalEntered, 120) AS Ar, MatchType, GeofenceName,
               CONVERT(varchar(16), GpsArrive, 120) AS Ga, CONVERT(varchar(16), GpsDepart, 120) AS Gd,
               GpsOnSiteMin, YardBeforeMin, YardAfterMin, WaitBeforeWinMin, PreStopPlace, PreStopMin,
               CONVERT(varchar(16), PickupDeparture, 120) AS Pd, TransitMin, DrivingMin, EnRouteStopMin, EnRouteStopCount, LateCause,
               GeofenceDisplay, GpsLat, GpsLon, RadiusM,
               CONVERT(varchar(16), GpsNearArrive, 120) AS Gn2
        FROM dbo.OrderGpsStops
        WHERE DelDate >= :pstart AND DelDate < DATEADD(day, 1, CAST(:pend AS date))");
    $stmt->execute([':pstart' => $start, ':pend' => $end]);
    $i = function ($v) { return $v === null ? null : (int)$v; };
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = ['o' => trim((string)$r['OrderNo']), 'ar' => $r['Ar'], 'mt' => $r['MatchType'], 'gn' => $r['GeofenceName'], 'ga' => $r['Ga'], 'gd' => $r['Gd'],
                  'gs' => $i($r['GpsOnSiteMin']), 'yb' => $i($r['YardBeforeMin']), 'ya' => $i($r['YardAfterMin']), 'wb' => $i($r['WaitBeforeWinMin']),
                  'pp' => $r['PreStopPlace'], 'pm' => $i($r['PreStopMin']), 'pd' => $r['Pd'], 'tm' => $i($r['TransitMin']), 'dm' => $i($r['DrivingMin']),
                  'em' => $i($r['EnRouteStopMin']), 'ec' => $i($r['EnRouteStopCount']), 'lc' => $r['LateCause'],
                  'dn' => $r['GeofenceDisplay'], 'la' => $r['GpsLat'] === null ? null : round((float)$r['GpsLat'], 6), 'lo' => $r['GpsLon'] === null ? null : round((float)$r['GpsLon'], 6), 'rm' => $i($r['RadiusM']), 'gn2' => $r['Gn2']];
    }
    echo json_encode(['ok' => true, 'gps' => $out]);
} catch (Throwable $e) {
    error_log('utilization/driver/api/gps.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'GPS stop data could not be loaded.']);
}
