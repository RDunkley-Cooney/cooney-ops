<?php
/**
 * Rebuilds the orders cache from SQL (CLI only), then geocodes any new addresses.
 * Intended for cron right after the nightly SQL load, so nobody waits for the first page load:
 *
 *   php refresh.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
@ini_set('memory_limit', '1024M');
define('SKIP_AUTH', true);
require __DIR__ . '/../includes/functions.php';
require __DIR__ . '/lib.php';
[$meta, $err] = cs_ensure_cache(true);
if ($err) { fwrite(STDERR, "Refresh failed: $err\n"); exit(1); }
echo '[' . date('Y-m-d H:i:s') . "] Loaded {$meta['row_count']} rows (latest delivery {$meta['file_modified']}).\n";
if (!empty($meta['refresh_error'])) { fwrite(STDERR, "Refresh failed, kept previous data: " . ($meta['last_error'] ?? '') . "\n"); exit(1); }
try {
    cs_warm_geocode_cache(function ($m) { echo '[' . date('Y-m-d H:i:s') . "] [geocode warmup] $m\n"; });
} catch (Throwable $e) {
    fwrite(STDERR, 'Geocode step skipped: ' . safe_err($e) . "\n");
}
