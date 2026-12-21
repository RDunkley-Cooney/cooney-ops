<?php
// JSON GET endpoint for the invoice list: how many shifts of one invoice need a look (the view does a GPS lookup per
// shift, so the list asks for one invoice at a time instead of reading the whole view). Read only (report_ro).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('utilization-service-invoices');
header('Content-Type: application/json');
ini_set('max_execution_time', 120);
$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) { http_response_code(400); echo json_encode(['success' => false, 'error' => 'invoice id required']); exit; }
try {
    $pdo = get_pdo();
    $st = $pdo->prepare("
        SELECT COUNT(*) AS Total,
               SUM(CASE WHEN c.[Check Status] = 'OK' THEN 1 ELSE 0 END) AS Ok,
               SUM(CASE WHEN c.[Check Status] = 'Review' THEN 1 ELSE 0 END) AS Review,
               SUM(CASE WHEN c.[Check Status] = 'Not mapped' THEN 1 ELSE 0 END) AS NotMapped
        FROM dbo.ServiceDriverInvoice i
        JOIN dbo.vServiceDriverShiftCheck c ON c.Vendor = i.Vendor AND c.InvoiceNumber = i.InvoiceNumber
        WHERE i.InvoiceID = :id");
    $st->execute([':id' => $id]);
    $r = $st->fetch() ?: [];
    echo json_encode(['success' => true, 'total' => (int)($r['Total'] ?? 0), 'ok' => (int)($r['Ok'] ?? 0), 'review' => (int)($r['Review'] ?? 0), 'notMapped' => (int)($r['NotMapped'] ?? 0)]);
} catch (Throwable $e) {
    error_log('payables/service-drivers/counts.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'database error']);
}
