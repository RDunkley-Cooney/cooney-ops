<?php
/**
 * JSON POST endpoint backing "drag columns into a different order" on the Broker Chargeback
 * report. Saves the CURRENT user's column order for this page (an empty list = reset to the
 * default order). Only ever touches that user's own dbo.UserColumnOrder row -- same idea as
 * column-names-save.php / includes/save-page-order.php.
 *
 * POST fields:
 *   order -- JSON array of column keys in the desired left-to-right order.
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('fuel-broker-chargeback');

header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST only']);
    exit;
}

$user = current_user();
if (!$user) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Not logged in']);
    exit;
}

const CB_PAGE_KEY = 'fuel-broker-chargeback';
const CB_COLUMN_KEYS = [
    'distance', 'litres', 'economy', 'yardLitres', 'yardCostCompany', 'yardCost', 'yardDiff',
    'cardlockLitres', 'cardlockCostCompany', 'cardlockCost', 'cardlockDiff',
    'totalCost', 'totalCostCompany', 'totalDiff', 'orderFuel', 'recouped', 'companyRate', 'brokerRate', 'rateDiff',
];

$raw = json_decode((string)($_POST['order'] ?? '[]'), true);
if (!is_array($raw)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'order must be a JSON array']);
    exit;
}

// Keep only real, distinct column keys, in the order given.
$order = [];
foreach ($raw as $key) {
    if (is_string($key) && in_array($key, CB_COLUMN_KEYS, true) && !in_array($key, $order, true)) {
        $order[] = $key;
    }
}

try {
    $pdo = get_pdo_access();
    $pdo->beginTransaction();
    $del = $pdo->prepare('DELETE FROM dbo.UserColumnOrder WHERE UserID = :u AND PageKey = :p');
    $del->execute([':u' => (int)$user['UserID'], ':p' => CB_PAGE_KEY]);
    if ($order) {
        $ins = $pdo->prepare('INSERT INTO dbo.UserColumnOrder (UserID, PageKey, ColumnOrder) VALUES (:u, :p, :o)');
        $ins->execute([':u' => (int)$user['UserID'], ':p' => CB_PAGE_KEY, ':o' => implode(',', $order)]);
    }
    $pdo->commit();
    echo json_encode(['ok' => true, 'order' => $order]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => safe_err($e)]);
}
