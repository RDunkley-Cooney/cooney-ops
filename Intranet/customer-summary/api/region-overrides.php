<?php
/** GET: Consignee ID -> region map. POST {"id","region"}: set (or clear, with an empty region) one override. */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('customer-summary');
require __DIR__ . '/../lib.php';

$file = 'region_overrides.json';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $data = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $id = trim((string)($data['id'] ?? ''));
    $region = trim((string)($data['region'] ?? ''));
    if ($id === '') { cs_json_response(['status' => 'error', 'error' => 'Missing id'], 400); exit; }
    try {
        $new = cs_update_map($file, function ($o) use ($id, $region) {
            if ($region !== '') $o[$id] = $region; else unset($o[$id]);
            return $o;
        });
    } catch (Throwable $e) { cs_json_response(['status' => 'error', 'error' => safe_err($e)], 500); exit; }
    cs_json_response('{"status":"ok","overrides":' . cs_encode_map($new) . '}');
    exit;
}
cs_json_response(cs_encode_map(cs_read_json_file(cs_path($file))));
