<?php
// JSON endpoint: Ontario 511 camera views, read-only (report_ro).
//   GET lat=&lon=&km=      the nearest cameras within km (default 5, max 50), nearest first
//   GET s=&w=&n=&e=        the cameras inside a map box (at most 300)
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
if (!user_can_access_page('telematics-driver-day')) require_page_access_json('telematics-yard-check');   // also used by the Driver Day map
header('Content-Type: application/json');
function out($d) { echo json_encode($d, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE); exit; }
$g = function ($k) { return isset($_GET[$k]) && is_numeric($_GET[$k]) ? (float)$_GET[$k] : null; };
try {
    $pdo = get_pdo(); $cams = [];
    if ($g('lat') !== null && $g('lon') !== null) {
        $km = min(50, max(0.5, $g('km') ?? 5));
        $st = $pdo->prepare("SELECT TOP 12 C.CameraID AS id, C.Roadway AS rd, C.Direction AS dir, C.Location AS loc, C.Latitude AS la, C.Longitude AS lo, C.Url AS url, N.DistanceKm AS d
            FROM dbo.fn_Ontario511CamerasNear(CAST(? AS float), CAST(? AS float), CAST(? AS float)) N JOIN dbo.vOntario511Camera C ON C.CameraID = N.CameraID WHERE C.Status = 'Enabled' ORDER BY N.DistanceKm");
        $st->execute([$g('lat'), $g('lon'), $km]);
    } elseif ($g('s') !== null && $g('w') !== null && $g('n') !== null && $g('e') !== null) {
        $st = $pdo->prepare("SELECT TOP 300 CameraID AS id, Roadway AS rd, Direction AS dir, Location AS loc, Latitude AS la, Longitude AS lo, Url AS url, NULL AS d
            FROM dbo.vOntario511Camera WHERE Status = 'Enabled' AND Latitude BETWEEN CAST(? AS float) AND CAST(? AS float) AND Longitude BETWEEN CAST(? AS float) AND CAST(? AS float)");
        $st->execute([$g('s'), $g('n'), $g('w'), $g('e')]);
    } else out(['success' => false, 'error' => 'A position or a map box is required.']);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $cams[] = ['id' => (string)$r['id'], 'rd' => trim((string)$r['rd']), 'dir' => trim((string)$r['dir']), 'loc' => trim((string)$r['loc']), 'la' => (float)$r['la'], 'lo' => (float)$r['lo'], 'url' => trim((string)$r['url']), 'd' => $r['d'] === null ? null : round((float)$r['d'], 1)];
    out(['success' => true, 'cameras' => $cams]);
} catch (Throwable $e) { out(['success' => false, 'error' => 'Could not read the cameras: ' . safe_err($e)]); }
