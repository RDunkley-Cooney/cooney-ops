<?php
/**
 * JSON endpoint for the Broker Pay Fuel Check unit view: where a unit's truck stopped around a fuel purchase, from the GPS pings (dbo.vGPSPosition), to see whether it was at a fuel station.
 * GET unit (e.g. 869), date (Y-m-d), days (0-3, how many days either side to include, default 1)
 *   -> { ok, unit, from, to, stops: [ { start, end, min, loc, la, lo, hint: '' | 'fuel' | 'record' } ], fuel: [ { d, loc, litres } ], pings }
 *   fuel: the unit's fuel purchase records (dbo.FuelDetail) in the same window; hint 'record' = the stop's place shares a name with one of them, 'fuel' = the place looks like a fuel station.
 * Read only (report_ro).
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../includes/functions.php';
require_page_access_json('fuel-broker-pay-fuel');
require_once __DIR__ . '/../payroll/brokers/lib.php';
header('Content-Type: application/json');

$unit = trim((string)($_GET['unit'] ?? '')); $date = (string)($_GET['date'] ?? ''); $days = max(0, min(3, (int)($_GET['days'] ?? 1)));
if (!preg_match('/^[A-Za-z0-9 -]{1,10}$/', $unit) || !preg_match('/^\d{4}-\d\d-\d\d$/', $date) || !strtotime($date)) { http_response_code(400); echo json_encode(['ok' => false, 'error' => 'unit and date are required']); exit; }
$unitBare = (strtoupper(substr($unit, -1)) === 'T') ? substr($unit, 0, -1) : $unit;
$from = date('Y-m-d', strtotime($date . " -$days days")); $to = date('Y-m-d', strtotime($date . " +$days days"));
try {
    $pdo = get_pdo();
    $st = $pdo->prepare("SELECT TOP 30000 CONVERT(varchar(19), g.GPSDateTime, 120) AS T, g.GPSSpeed AS Sp, g.Location AS Loc, g.Latitude AS La, g.Longitude AS Lo
                         FROM dbo.vGPSPosition g
                         WHERE g.VehicleNumber IN (CAST(:v1 AS varchar(6)), CAST(:v2 AS varchar(6))) AND g.GPSDateTime >= CAST(:a AS datetime) AND g.GPSDateTime < DATEADD(day, 1, CAST(:b AS datetime))
                         ORDER BY g.GPSDateTime, g.id");
    $st->execute([':v1' => $unitBare, ':v2' => $unitBare . 'T', ':a' => $from, ':b' => $to]);
    $pings = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
        $pings[] = ['t' => $r['T'], 'sp' => $r['Sp'] === null ? null : (float)$r['Sp'], 'loc' => trim((string)$r['Loc']), 'la' => $r['La'] === null ? null : (float)$r['La'], 'lo' => $r['Lo'] === null ? null : (float)$r['Lo']];
    $fq = $pdo->prepare("SELECT CONVERT(varchar(10), fd.PurchaseDate, 23) AS D, fd.Location, ISNULL(NULLIF(LTRIM(RTRIM(flx.StandardName)), ''), fd.Location) AS StdLoc, fd.Litres
                         FROM " . fuel_detail_src() . " fd LEFT JOIN dbo.FuelLocationXref flx ON flx.RawName = fd.Location
                         WHERE LTRIM(RTRIM(fd.VehicleNumber)) = :u AND fd.PurchaseDate >= CAST(:a AS date) AND fd.PurchaseDate <= CAST(:b AS date) ORDER BY fd.PurchaseDate, fd.id");
    $fq->execute([':u' => $unitBare, ':a' => $from, ':b' => $to]);
    $fuel = []; $names = [];
    foreach ($fq->fetchAll(PDO::FETCH_ASSOC) as $r) { $fuel[] = ['d' => $r['D'], 'loc' => (string)$r['StdLoc'], 'litres' => (float)$r['Litres']]; $names[] = (string)$r['StdLoc']; $names[] = (string)$r['Location']; }
    $stops = bp_gps_stops($pings, 3);
    foreach ($stops as &$s) $s['hint'] = bp_gps_fuel_hint((string)$s['loc'], $names);
    unset($s);
    echo json_encode(['ok' => true, 'unit' => $unit, 'from' => $from, 'to' => $to, 'stops' => $stops, 'fuel' => $fuel, 'pings' => count($pings)]);
} catch (Throwable $e) {
    error_log('fuel/gps-stops.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'GPS data could not be loaded.']);
}
