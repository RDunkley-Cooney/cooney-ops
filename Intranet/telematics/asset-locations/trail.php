<?php
// JSON endpoint for the Asset Locations map: the GPS pings of one tractor in the 30 minutes up to a given time (read-only, report_ro).
//   GET unit=<tractor number, with or without the T>&to=<YYYY-MM-DD HH:MM[:SS]>
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('telematics-yard-check');
header('Content-Type: application/json');
function respond(bool $ok, string $err = '', array $extra = []) { echo json_encode($ok ? ['success' => true] + $extra : ['success' => false, 'error' => $err]); exit; }

$unit = strtoupper(trim((string)($_GET['unit'] ?? '')));
$to = trim((string)($_GET['to'] ?? ''));
if ($unit === '' || strlen($unit) > 20) respond(false, 'A unit is required.');
if (!preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d(:\d\d)?$/', $to)) respond(false, 'A valid end time is required.');
if (strlen($to) === 16) $to .= ':00';
$key = preg_replace('/(?<=\d)(TK|T)$/', '', $unit);
try {
    $st = get_pdo()->prepare("SELECT Latitude AS la, Longitude AS lo, GPSSpeed AS sp, CONVERT(varchar(19), GPSDateTime, 120) AS t
        FROM dbo.vGPSPosition
        WHERE VehicleNumber IN (:a, :b, :c) AND GPSDateTime > DATEADD(minute, -30, CAST(:t1 AS datetime)) AND GPSDateTime <= CAST(:t2 AS datetime)
          AND Latitude IS NOT NULL AND Longitude IS NOT NULL AND Latitude <> 0
        ORDER BY GPSDateTime");
    $st->execute([':a' => $key, ':b' => $key . 'T', ':c' => $unit, ':t1' => $to, ':t2' => $to]);
    $pts = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $pts[] = ['la' => (float)$r['la'], 'lo' => (float)$r['lo'], 'sp' => $r['sp'] === null ? null : (float)$r['sp'], 't' => $r['t']];
    respond(true, '', ['points' => $pts]);
} catch (Throwable $e) {
    error_log('telematics/asset-locations/trail.php: ' . $e->getMessage());
    http_response_code(500);
    respond(false, 'Could not read the pings: ' . mb_substr(preg_replace('/\s+/', ' ', safe_err($e)), 0, 300));
}
