<?php
/** Data info for the pages: row_count, latest delivery date (file_modified), loaded_at (last refresh). */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('customer-summary');
require __DIR__ . '/../lib.php';

[$meta, $err] = cs_ensure_cache(false);
if ($err || !$meta) { cs_json_response(['error' => $err ?: 'No data loaded', 'source' => cs_orders_table()], 500); exit; }
$gs = cs_read_json_file(cs_path('geocode_status.json'));
if (!empty($gs['last_run_at'])) $meta['geocode_last_run_at'] = $gs['last_run_at'];
// Time of the latest completed delivery (departure from the last finished drop stop; arrival if no departure was recorded). Saved for 5 minutes so the home page stays quick.
try {
    $lf = cs_path('latest_delivery.json');
    $ld = cs_read_json_file($lf);
    if (!is_array($ld) || empty($ld['at']) || (time() - (int)($ld['ts'] ?? 0)) > 300) {
        $pdo = get_pdo();
        $v = $pdo->query("SELECT CONVERT(varchar(19), MAX(ISNULL([Departure], [Arrival])), 120) FROM dbo.OrderStops
                          WHERE [Stop Type] = 'DRP' AND [Stop Status] = 'DNE' AND ISNULL([Departure], [Arrival]) <= DATEADD(day, 1, SYSDATETIME())")->fetchColumn();
        $ld = ['at' => $v ? (string)$v : '', 'ts' => time()];
        if ($ld['at'] !== '') cs_write_map_file($lf, $ld);
    }
    if (!empty($ld['at'])) $meta['latest_delivery_at'] = str_replace(' ', 'T', $ld['at']);
} catch (Throwable $e) { error_log('customer-summary/api/meta.php latest delivery: ' . $e->getMessage()); }
cs_json_response($meta);
