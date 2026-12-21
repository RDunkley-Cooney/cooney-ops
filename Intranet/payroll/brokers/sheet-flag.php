<?php
// JSON POST endpoint for Broker Pay > Compare pay sheets: delete a pay sheet (it moves to the ...Deleted tables, out of every total) or restore it.
// POST: id = SettlementID, action = delete | restore, reason = why (at least 5 characters, 200 max; kept in the Task 23 log).
// The sheet is read again here with report_ro; the move is done by dbo.usp_ArchiveBrokerPaySettlement through its own login (BROKERPAY_DB_USER / BROKERPAY_DB_PASS, EXECUTE on that procedure only; sql/104, sql/106).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('payroll-broker-repeats');
header('Content-Type: application/json');

function respond(bool $ok, string $err = '', array $extra = []) { echo json_encode($ok ? ['success' => true] + $extra : ['success' => false, 'error' => $err]); exit; }
function bad(string $m, int $code = 400) { http_response_code($code); respond(false, $m); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$id = (int)($_POST['id'] ?? 0);
$action = (string)($_POST['action'] ?? '');
$reason = trim((string)($_POST['reason'] ?? ''));
if ($id < 1) bad('pay sheet is required');
if (!in_array($action, ['delete', 'restore'], true)) bad('action must be delete or restore');
if (mb_strlen($reason) < 5) bad('Please give a reason of at least 5 characters');
if (mb_strlen($reason) > 200) bad('The reason must be 200 characters or fewer');
if (!defined('BROKERPAY_DB_USER') || !defined('BROKERPAY_DB_PASS')) bad('Deleting is not set up on this server (BROKERPAY_DB_USER / BROKERPAY_DB_PASS are not in config.php; see sql/104)', 503);
$user = current_user();
if (!$user) bad('Sign in again', 401);
$who = trim((string)($user['DisplayName'] ?? '')) !== '' ? trim((string)$user['DisplayName']) : trim((string)$user['Username']);

try {
    $ro = get_pdo();
    $st = $ro->prepare($action === 'delete' ? "SELECT SettlementID FROM dbo.BrokerPaySettlement WHERE SettlementID = :i" : "SELECT SettlementID FROM dbo.BrokerPaySettlementDeleted WHERE SettlementID = :i");
    $st->execute([':i' => $id]);
    if (!$st->fetch()) bad($action === 'delete' ? 'That pay sheet was not found (it may already be deleted)' : 'That deleted pay sheet was not found (it may already be restored)', 404);
    $pdo = new PDO(DB_DSN, BROKERPAY_DB_USER, BROKERPAY_DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $call = $pdo->prepare("EXEC dbo.usp_ArchiveBrokerPaySettlement @SettlementID = :i, @Restore = :r, @Reason = :n, @RemovedBy = :w");
    $call->bindValue(':i', $id, PDO::PARAM_INT); $call->bindValue(':r', $action === 'restore' ? 1 : 0, PDO::PARAM_INT); $call->bindValue(':n', $reason); $call->bindValue(':w', $who);
    $call->execute();
    respond(true, '', ['by' => $who]);
} catch (Throwable $e) {
    error_log('payroll/brokers/sheet-flag.php: ' . $e->getMessage());
    bad('Could not ' . $action . ' the pay sheet: ' . preg_replace('/^.*\]\s*/', '', safe_err($e)), 500);
}
