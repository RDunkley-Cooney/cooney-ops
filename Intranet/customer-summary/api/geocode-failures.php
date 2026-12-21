<?php
/** Addresses confirmed unfindable (read-only). */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('customer-summary');
require __DIR__ . '/../lib.php';

cs_json_response(cs_encode_map(cs_read_json_file(cs_path('geocode_failures.json'))));
