<?php
// JSON POST endpoint for Pay Repeats to Review: preview, then delete, a duplicate broker pay sheet.
// POST: id = dbo.BrokerPaySettlement SettlementID, action = preview | delete, reason (required to delete, 200 characters).
// Runs dbo.usp_DeleteBrokerPaySettlement @SettlementID, @Commit, @Reason, @RemovedBy with its own login (BROKERPAY_DB_USER / BROKERPAY_DB_PASS in config.php, EXECUTE on that procedure only; sql/104).
// preview calls it with @Commit = 0 and returns whatever the procedure reports; delete calls it with @Commit = 1. The procedure logs the removal to Task 23.
// Only a pay sheet that repeats something on the same unit's other sheets (bp_repeat_scan in lib.php, the same check as the list) can be removed here.
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('payroll-broker-repeats');
require __DIR__ . '/lib.php';
header('Content-Type: application/json');

function respond(bool $ok, string $err = '', array $extra = []) { echo json_encode($ok ? ['success' => true] + $extra : ['success' => false, 'error' => $err]); exit; }
function bad(string $m, int $code = 400) { http_response_code($code); respond(false, $m); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$id = (int)($_POST['id'] ?? 0);
$action = (string)($_POST['action'] ?? '');
$reason = trim((string)($_POST['reason'] ?? ''));
if ($id < 1) bad('pay sheet is required');
if (!in_array($action, ['preview', 'delete'], true)) bad('action must be preview or delete');
if ($action === 'delete' && mb_strlen($reason) < 5) bad('Please give a reason');
if (mb_strlen($reason) > 200) bad('The reason must be 200 characters or fewer');
if (!defined('BROKERPAY_DB_USER') || !defined('BROKERPAY_DB_PASS')) bad('Deleting is not set up on this server (BROKERPAY_DB_USER / BROKERPAY_DB_PASS are not in config.php)', 503);
$user = current_user();
if (!$user) bad('Sign in again', 401);
$who = trim((string)($user['DisplayName'] ?? '')) !== '' ? trim((string)$user['DisplayName']) : trim((string)$user['Username']);

try {
    $ro = get_pdo();
    $st = $ro->prepare("SELECT LTRIM(RTRIM(Unit)) AS Unit FROM dbo.BrokerPaySettlement WHERE SettlementID = :i"); $st->execute([':i' => $id]); $uu = $st->fetch();
    if (!$uu) bad('That pay sheet was not found', 404);
    $win = max(1, min(12, (int)($_POST['periods'] ?? 6)));
    if (!isset(bp_repeat_scan($ro, $uu['Unit'], $win, !empty($_POST['skipno']))[$id])) bad('That pay sheet does not repeat anything within ' . $win . ' pay periods, so it cannot be deleted here', 404);

    $pdo = new PDO(DB_DSN, BROKERPAY_DB_USER, BROKERPAY_DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $call = $pdo->prepare("EXEC dbo.usp_DeleteBrokerPaySettlement @SettlementID = :i, @Commit = :c, @Reason = :r, @RemovedBy = :w");
    $call->bindValue(':i', $id, PDO::PARAM_INT);
    $call->bindValue(':c', $action === 'delete' ? 1 : 0, PDO::PARAM_INT);
    $call->bindValue(':r', $action === 'delete' ? $reason : 'preview');
    $call->bindValue(':w', $who);
    $call->execute();
    $sets = [];
    do {   // the procedure's reports, whatever they are: a table per result set
        try { if ($call->columnCount() < 1) continue; $rows = $call->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { continue; }
        $cols = $rows ? array_keys($rows[0]) : [];
        $sets[] = ['cols' => $cols, 'rows' => array_map(fn($r) => array_map(fn($v) => $v === null ? '' : (string)$v, array_values($r)), array_slice($rows, 0, 50))];
    } while ($call->nextRowset());
    respond(true, '', ['sets' => $sets]);
} catch (Throwable $e) {
    error_log('payroll/brokers/repeat-delete.php: ' . $e->getMessage());
    bad('The pay sheet could not be ' . ($action === 'delete' ? 'deleted' : 'checked') . ': ' . safe_err($e), 500);
}
