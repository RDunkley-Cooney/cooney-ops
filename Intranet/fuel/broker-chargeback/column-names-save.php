<?php
/**
 * JSON POST endpoint backing "rename columns" on the Broker Chargeback report. Saves the
 * CURRENT user's complete set of custom column names for this page (an empty set = reset
 * everything to the defaults). Only ever touches dbo.UserColumnNames rows for current_user(),
 * so one user's names never affect anyone else's view -- same idea as includes/save-page-order.php.
 *
 * POST fields:
 *   names -- JSON object {columnKey: "Display name", ...}. Replaces whatever was saved before.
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
// Only real columns of the page can be renamed; anything else in the payload is ignored.
const CB_COLUMN_KEYS = [
    'distance', 'litres', 'economy', 'yardLitres', 'yardCostCompany', 'yardCost', 'yardDiff',
    'cardlockLitres', 'cardlockCostCompany', 'cardlockCost', 'cardlockDiff',
    'totalCost', 'totalCostCompany', 'totalDiff', 'orderFuel', 'recouped', 'companyRate', 'brokerRate', 'rateDiff',
];

$raw = json_decode((string)($_POST['names'] ?? '{}'), true);
if (!is_array($raw)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'names must be a JSON object']);
    exit;
}

$clean = [];
foreach ($raw as $key => $name) {
    if (!in_array((string)$key, CB_COLUMN_KEYS, true) || !is_string($name)) {
        continue;
    }
    $name = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name));
    if ($name === '') {
        continue;
    }
    $clean[(string)$key] = mb_substr($name, 0, 60);
}

try {
    $pdo = get_pdo_access();
    $pdo->beginTransaction();
    $del = $pdo->prepare('DELETE FROM dbo.UserColumnNames WHERE UserID = :u AND PageKey = :p');
    $del->execute([':u' => (int)$user['UserID'], ':p' => CB_PAGE_KEY]);
    $ins = $pdo->prepare('INSERT INTO dbo.UserColumnNames (UserID, PageKey, ColumnKey, DisplayName) VALUES (:u, :p, :c, :n)');
    foreach ($clean as $key => $name) {
        $ins->execute([':u' => (int)$user['UserID'], ':p' => CB_PAGE_KEY, ':c' => $key, ':n' => $name]);
    }
    $pdo->commit();
    echo json_encode(['ok' => true, 'names' => (object)$clean]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => safe_err($e)]);
}
