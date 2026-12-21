<?php
/** POST: rebuild the orders cache from SQL now, then start a background geocode pass for any new addresses. */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('customer-summary');
require __DIR__ . '/../lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { cs_json_response(['status' => 'error', 'error' => 'POST only'], 405); exit; }
[$meta, $err] = cs_ensure_cache(true);
if ($err) { cs_json_response(['status' => 'error', 'error' => $err], 500); exit; }
cs_start_background_warmup();
cs_json_response(['status' => 'ok', 'meta' => $meta]);
