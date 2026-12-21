<?php
// JSON endpoint for locations/index.php.
//   POST action=save|delete  -> add, change or remove one row of dbo.Places (written with the fuel_editor login, granted by sql/147)
//   GET  action=locate&name= -> average position of the last 30 days of pings whose place name contains <name> (read-only, report_ro)
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('telematics-locations');
header('Content-Type: application/json');
function respond(bool $ok, string $err = '', array $extra = []) { echo json_encode($ok ? ['success' => true] + $extra : ['success' => false, 'error' => $err]); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    if ((string)($_GET['action'] ?? '') !== 'locate') respond(false, 'Unknown action');
    $n = trim((string)($_GET['name'] ?? ''));
    if ($n === '' || mb_strlen($n) > 100) respond(false, 'Give the GPS place name first.');
    try {
        $st = get_pdo()->prepare("SELECT COUNT(*) AS N, AVG(CAST(Latitude AS float)) AS La, AVG(CAST(Longitude AS float)) AS Lo
            FROM dbo.vGPSPosition WHERE GPSDateTime >= DATEADD(day, -30, GETDATE()) AND Latitude IS NOT NULL AND Longitude IS NOT NULL AND Latitude <> 0 AND CHARINDEX(:n, Location) > 0");
        $st->execute([':n' => $n]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        if ((int)($r['N'] ?? 0) === 0) respond(false, 'No pings in the last 30 days carry that place name.');
        respond(true, '', ['lat' => round((float)$r['La'], 6), 'lon' => round((float)$r['Lo'], 6), 'n' => (int)$r['N']]);
    } catch (Throwable $e) {
        error_log('telematics/locations/locations-save.php locate: ' . $e->getMessage());
        respond(false, 'Could not look up the position: ' . mb_substr(preg_replace('/\s+/', ' ', safe_err($e)), 0, 300));
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); respond(false, 'POST or GET required'); }
$action = (string)($_POST['action'] ?? 'save');
$id = (int)($_POST['id'] ?? 0);
try {
    $pdo = get_pdo_fuel();
    if ($action === 'delete') {
        if ($id <= 0) respond(false, 'place id is required');
        $pdo->prepare("DELETE FROM dbo.Places WHERE PlaceID = :id")->execute([':id' => $id]);
        respond(true);
    }
    $type = 'Yard';   // terminals are yards: one type
    $name = trim((string)($_POST['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 60) respond(false, 'A name (up to 60 characters) is required.');
    $num = function ($k) { $v = trim((string)($_POST[$k] ?? '')); return $v === '' ? null : (is_numeric($v) ? (float)$v : false); };
    $lat = $num('lat'); $lon = $num('lon'); $rad = $num('radius');
    if ($lat === false || $lon === false || $rad === false) respond(false, 'Latitude, longitude and radius must be numbers.');
    if (($lat === null) !== ($lon === null)) respond(false, 'Give both latitude and longitude, or neither.');
    if ($lat !== null && ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180)) respond(false, 'Latitude or longitude is out of range.');
    if ($rad !== null && ($rad < 10 || $rad > 20000)) respond(false, 'Radius must be between 10 and 20000 metres.');
    $geo = trim((string)($_POST['geo'] ?? ''));
    if (mb_strlen($geo) > 100) respond(false, 'The GPS text can be up to 100 characters.');
    if ($lat === null && $geo === '') respond(false, 'Give a GPS place name or a position so pings can be matched to this place.');
    $tid = strtoupper(trim((string)($_POST['tmwid'] ?? '')));
    if ($tid !== '' && !preg_match('/^[A-Z0-9_.-]{1,20}$/', $tid)) respond(false, 'The TMW company ID is letters and numbers, up to 20 characters.');
    $hasTid = (bool)$pdo->query("SELECT COL_LENGTH('dbo.Places', 'TmwCompanyID')")->fetchColumn();   // sql/158
    if ($tid === '') respond(false, 'A TMW company ID is required (for example COOBE1).');
    if (!$hasTid) respond(false, 'Run sql/158_Add-TmwCompanyID-To-Places.sql first.');
    $active = (($_POST['active'] ?? '1') === '0') ? 0 : 1;
    $p = [':t' => $type, ':n' => $name, ':g' => $geo === '' ? null : $geo, ':la' => $lat, ':lo' => $lon, ':r' => $rad === null ? null : (int)round($rad), ':a' => $active];
    if ($hasTid) $p[':ti'] = $tid === '' ? null : $tid;
    if ($id > 0) {
        $p[':id'] = $id;
        $pdo->prepare("UPDATE dbo.Places SET PlaceType = :t, Name = :n, GeofenceName = :g, Latitude = :la, Longitude = :lo, RadiusM = :r, " . ($hasTid ? "TmwCompanyID = :ti, " : "") . "Active = :a, UpdatedDate = GETDATE() WHERE PlaceID = :id")->execute($p);
    } else {
        $pdo->prepare("INSERT INTO dbo.Places (PlaceType, Name, GeofenceName, Latitude, Longitude, RadiusM, " . ($hasTid ? "TmwCompanyID, " : "") . "Active) VALUES (:t, :n, :g, :la, :lo, :r, " . ($hasTid ? ":ti, " : "") . ":a)")->execute($p);
        $newId = (int)$pdo->query("SELECT MAX(PlaceID) FROM dbo.Places WHERE Name = " . $pdo->quote($name))->fetchColumn();
        respond(true, '', ['id' => $newId]);
    }
    respond(true);
} catch (Throwable $e) {
    error_log('telematics/locations/locations-save.php: ' . $e->getMessage());
    http_response_code(500);
    respond(false, 'Could not save: ' . mb_substr(preg_replace('/\s+/', ' ', safe_err($e)), 0, 300));
}
