<?php
/**
 * Geocodes every customer/origin address that is not in the geocode cache yet (CLI only).
 * Replaces geocode_warmup.py. Safe to run any time: it only ever ADDS to the cache.
 *
 *   php geocode-warmup.php
 *
 * Started automatically in the background by "Reload Data" / "Refresh Geocode Cache", and
 * meant to run from cron just after the nightly SQL load (see README.md).
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
@ini_set('memory_limit', '1024M');
define('SKIP_AUTH', true);
require __DIR__ . '/../includes/functions.php';
require __DIR__ . '/lib.php';
try {
    cs_warm_geocode_cache(function ($m) { echo '[' . date('Y-m-d H:i:s') . "] [geocode warmup] $m\n"; });
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] [geocode warmup] ' . safe_err($e) . "\n");
    exit(1);
}
