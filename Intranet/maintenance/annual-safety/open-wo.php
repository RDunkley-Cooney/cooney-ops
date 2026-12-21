<?php
// JSON endpoint behind Annual Safety Status: the open work orders for one unit (dbo.OpenWorkOrders).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('maintenance-annual-safety');
header('Content-Type: application/json');
$unit = trim((string)($_GET['unit'] ?? ''));
if ($unit === '' || strlen($unit) > 20) { http_response_code(400); echo json_encode(['success' => false, 'error' => 'unit required']); exit; }
try {
    $st = get_pdo()->prepare("SELECT [Work Order] AS wo, [Status] AS status, [Shop] AS shop, [Priority] AS priority,
            CONVERT(varchar(10), [Opened Date], 120) AS opened, [Days Open] AS days, [Annual Section Status] AS annual,
            [Sections] AS sections, [Work Items] AS items, [Created By] AS createdBy,
            CONVERT(varchar(19), [Last Modified], 120) AS modified, [Modified By] AS modifiedBy
        FROM dbo.OpenWorkOrders WHERE LTRIM(RTRIM([Unit])) = :u ORDER BY [Opened Date] DESC, [Work Order] DESC");
    $st->execute([':u' => $unit]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) { foreach ($r as $k => $v) if (is_string($v)) $r[$k] = trim($v); }
    echo json_encode(['success' => true, 'rows' => $rows], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Could not load work orders. Has sql/62 been run? (' . safe_err($e) . ')']);
}
