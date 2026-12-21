<?php
/** POST: wipe the geocode cache and failures list, then start a fresh background geocode pass. */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('customer-summary');
require __DIR__ . '/../lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { cs_json_response(['status' => 'error', 'error' => 'POST only'], 405); exit; }
try {
    cs_update_map('geocode_cache.json', function ($c) { return []; });
    cs_update_map('geocode_failures.json', function ($f) { return []; });
} catch (Throwable $e) { cs_json_response(['status' => 'error', 'error' => safe_err($e)], 500); exit; }
$started = cs_start_background_warmup();
cs_json_response(['status' => 'ok', 'warmup_started' => $started]);
