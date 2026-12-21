<?php
/** GET: geocode query -> {lat, lon} corrections. POST {"query","lat","lon"}: set (or clear, with null lat/lon) one correction. */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('customer-summary');
require __DIR__ . '/../lib.php';

$file = 'geo_overrides.json';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $data = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $query = trim((string)($data['query'] ?? ''));
    $lat = $data['lat'] ?? null;
    $lon = $data['lon'] ?? null;
    if ($query === '') { cs_json_response(['status' => 'error', 'error' => 'Missing query'], 400); exit; }
    if ($lat !== null && $lon !== null && (!is_numeric($lat) || !is_numeric($lon))) {
        cs_json_response(['status' => 'error', 'error' => 'lat/lon must be numbers'], 400); exit;
    }
    try {
        $new = cs_update_map($file, function ($o) use ($query, $lat, $lon) {
            if ($lat !== null && $lon !== null) $o[$query] = ['lat' => (float)$lat, 'lon' => (float)$lon]; else unset($o[$query]);
            return $o;
        });
    } catch (Throwable $e) { cs_json_response(['status' => 'error', 'error' => safe_err($e)], 500); exit; }
    cs_json_response('{"status":"ok","overrides":' . cs_encode_map($new) . '}');
    exit;
}
cs_json_response(cs_encode_map(cs_read_json_file(cs_path($file))));
