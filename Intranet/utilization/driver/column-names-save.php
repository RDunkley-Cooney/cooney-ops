<?php
/**
 * JSON POST endpoint: saves the CURRENT user's custom column names for On-Time Delivery (dbo.UserColumnNames, sql/55; same table and
 * pattern as fuel/broker-chargeback/column-names-save.php). Replaces the user's whole set for this page; an empty set resets to the defaults.
 * POST names -- JSON object {columnKey: "Display name", ...}.
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('utilization-driver');
header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); echo json_encode(['ok' => false, 'error' => 'POST only']); exit; }
$user = current_user();
if (!$user) { http_response_code(401); echo json_encode(['ok' => false, 'error' => 'Not logged in']); exit; }

const UD_PAGE_KEY = 'utilization-driver';
$raw = json_decode((string)($_POST['names'] ?? '{}'), true);
if (!is_array($raw)) { http_response_code(400); echo json_encode(['ok' => false, 'error' => 'names must be a JSON object']); exit; }

$clean = [];
foreach ($raw as $key => $name) {
    if (!preg_match('/^[A-Za-z0-9_]{1,50}$/', (string)$key) || !is_string($name)) continue;
    $name = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name));
    if ($name === '') continue;
    $clean[(string)$key] = mb_substr($name, 0, 60);
}
try {
    $pdo = get_pdo_access();
    $pdo->beginTransaction();
    $pdo->prepare('DELETE FROM dbo.UserColumnNames WHERE UserID = :u AND PageKey = :p')->execute([':u' => (int)$user['UserID'], ':p' => UD_PAGE_KEY]);
    $ins = $pdo->prepare('INSERT INTO dbo.UserColumnNames (UserID, PageKey, ColumnKey, DisplayName) VALUES (:u, :p, :c, :n)');
    foreach ($clean as $key => $name) $ins->execute([':u' => (int)$user['UserID'], ':p' => UD_PAGE_KEY, ':c' => $key, ':n' => $name]);
    $pdo->commit();
    echo json_encode(['ok' => true, 'names' => (object)$clean]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('utilization/driver/column-names-save.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'database error: ' . safe_err($e)]);
}
