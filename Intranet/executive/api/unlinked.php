<?php
/**
 * Executive Summary helper: S-invoice accessorial charges the Orders refresh could not link to an order
 * ([Link Method] = 'Unlinked' in dbo.OrderAccessorials), by month of the S-invoice's bill date. These are not in the
 * Customer Summary's per-order accessorial totals (see customer-summary/unlinked.php, which lists them).
 * Counted: lines categorised Accessorial, plus Fuel lines when the S-invoice is a fuel-only invoice (nothing on it
 * but Fuel and Tax). Tax is never counted, and fuel on an invoice that also has other charges is left out.
 * Read-only (report_ro). GET start=YYYY-MM-DD&end=YYYY-MM-DD -> { ok, months: { "2026-09": { amount, lines } } }
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('cs-unlinked');
require __DIR__ . '/../../customer-summary/lib.php';

header('Content-Type: application/json');
header('Cache-Control: no-cache');
$ok = function ($s) { $d = DateTime::createFromFormat('Y-m-d', (string)$s); return $d && $d->format('Y-m-d') === $s; };
$start = $_GET['start'] ?? ''; $end = $_GET['end'] ?? '';
if (!$ok($start) || !$ok($end)) { http_response_code(400); echo json_encode(['ok' => false, 'error' => 'start and end (YYYY-MM-DD) are required']); exit; }
try {
    $pdo = get_pdo();
    [$db, $schema, ] = cs_split_table(cs_orders_table());
    $tbl = ($db ? "[$db]." : '') . "[$schema].[" . CS_ACCESSORIALS_TABLE . "]";
    $st = $pdo->prepare("SELECT CONVERT(varchar(7), t.[Bill Date], 120) AS m, SUM(CAST(t.[Amount] AS float)) AS a, COUNT(*) AS n
                         FROM $tbl t
                         WHERE t.[Link Method] = 'Unlinked'
                           AND t.[Bill Date] >= :pstart AND t.[Bill Date] < DATEADD(day, 1, CAST(:pend AS date))
                           AND (t.[Category] = 'Accessorial'
                                OR (t.[Category] = 'Fuel' AND NOT EXISTS (
                                      SELECT 1 FROM $tbl x
                                      WHERE x.[Link Method] = 'Unlinked'
                                        AND ISNULL(x.[Source Invoice], x.[Order Number]) = ISNULL(t.[Source Invoice], t.[Order Number])
                                        AND ISNULL(x.[Category], '') NOT IN ('Fuel', 'Tax'))))
                         GROUP BY CONVERT(varchar(7), t.[Bill Date], 120)");
    $st->execute([':pstart' => $start, ':pend' => $end]);
    $months = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $months[$r['m']] = ['amount' => round((float)$r['a'], 2), 'lines' => (int)$r['n']];
    echo json_encode(['ok' => true, 'months' => (object)$months]);
} catch (Throwable $e) {
    error_log('executive/api/unlinked.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not read unlinked S-invoice charges.']);
}
