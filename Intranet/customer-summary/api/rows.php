<?php
/** All order rows as JSON (served from the cache file; rebuilt from SQL when older than CS_CACHE_MAX_AGE). */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('customer-summary');
require __DIR__ . '/../lib.php';

@set_time_limit(300);
[$meta, $err] = cs_ensure_cache(false);
if ($err) { cs_json_response(['error' => $err], 500); exit; }
header('Content-Type: application/json');
header('Cache-Control: no-cache');
$f = cs_path('orders_cache.json');
header('Content-Length: ' . filesize($f));
readfile($f);
