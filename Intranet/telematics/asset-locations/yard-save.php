<?php
// JSON POST endpoint for asset-locations/index.php: add, change or remove one yard in dbo.Yards (written with the fuel_editor login, granted by sql/141).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('telematics-yard-check');
header('Content-Type: application/json');
function respond(bool $ok, string $err = '', array $extra = []) { echo json_encode($ok ? ['success' => true] + $extra : ['success' => false, 'error' => $err]); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); respond(false, 'POST required'); }
$action = (string)($_POST['action'] ?? 'save');
$id = (int)($_POST['id'] ?? 0);
try {
    $pdo = get_pdo_fuel();
    if ($action === 'delete') {
        if ($id <= 0) respond(false, 'yard id is required');
        $pdo->prepare("DELETE FROM dbo.Yards WHERE YardID = :id")->execute([':id' => $id]);
        respond(true);
    }
    $name = trim((string)($_POST['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 60) respond(false, 'A yard name (up to 60 characters) is required.');
    $num = function ($k) { $v = trim((string)($_POST[$k] ?? '')); return $v === '' ? null : (is_numeric($v) ? (float)$v : false); };
    $lat = $num('lat'); $lon = $num('lon'); $rad = $num('radius');
    if ($lat === false || $lon === false || $rad === false) respond(false, 'Latitude, longitude and radius must be numbers.');
    if (($lat === null) !== ($lon === null)) respond(false, 'Give both latitude and longitude, or neither.');
    if ($lat !== null && ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180)) respond(false, 'Latitude or longitude is out of range.');
    if ($rad !== null && ($rad < 10 || $rad > 20000)) respond(false, 'Radius must be between 10 and 20000 metres.');
    $gps = trim((string)($_POST['gps'] ?? '')); $tmw = trim((string)($_POST['tmw'] ?? ''));
    if ($lat === null && $gps === '' && $tmw === '') respond(false, 'Give at least one way to recognise the yard: a position, a GPS place name or a TMW company name.');
    $p = [':n' => $name, ':la' => $lat, ':lo' => $lon, ':r' => $rad === null ? null : (int)round($rad), ':g' => $gps === '' ? null : $gps, ':t' => $tmw === '' ? null : $tmw];
    if ($id > 0) {
        $p[':id'] = $id;
        $pdo->prepare("UPDATE dbo.Yards SET Name = :n, Latitude = :la, Longitude = :lo, RadiusM = :r, GpsText = :g, TmwText = :t WHERE YardID = :id")->execute($p);
    } else {
        $pdo->prepare("INSERT INTO dbo.Yards (Name, Latitude, Longitude, RadiusM, GpsText, TmwText) VALUES (:n, :la, :lo, :r, :g, :t)")->execute($p);
    }
    respond(true);
} catch (Throwable $e) {
    error_log('telematics/asset-locations/yard-save.php: ' . $e->getMessage());
    http_response_code(500);
    respond(false, 'Could not save: ' . mb_substr(preg_replace('/\s+/', ' ', safe_err($e)), 0, 300));
}
