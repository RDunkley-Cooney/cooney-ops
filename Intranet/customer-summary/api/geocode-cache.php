<?php
/** The full geocode cache (read-only; geocoding itself runs in geocode-warmup.php, never in a page request). */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('customer-summary');
require __DIR__ . '/../lib.php';

cs_json_response(cs_encode_map(cs_effective_geocode_cache()));
