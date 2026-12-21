<?php
// JSON POST endpoint for Broker Pay: mark a deduction line "Carried forward" (it was only a note to take the amount on the next pay, nothing was deducted on this one), or undo that.
// POST: item_id = dbo.BrokerPayItem ItemID, action = carry | uncarry, note = why (200 characters, optional).
// The line is read again here with report_ro (only deduction lines can be marked); the row is written through get_pdo_fuel() (fuel_editor, granted by sql/237).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('payroll-broker-repeats');
header('Content-Type: application/json');

function respond(bool $ok, string $err = '') { echo json_encode($ok ? ['success' => true] : ['success' => false, 'error' => $err]); exit; }
function bad(string $m, int $code = 400) { http_response_code($code); respond(false, $m); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$iid = (int)($_POST['item_id'] ?? 0); $action = (string)($_POST['action'] ?? ''); $note = trim((string)($_POST['note'] ?? ''));
if ($iid < 1 || !in_array($action, ['carry', 'uncarry'], true)) bad('item_id and action are required');
if (mb_strlen($note) > 200) bad('The note must be 200 characters or fewer');
$user = current_user(); if (!$user) bad('Sign in again', 401);
$who = trim((string)($user['DisplayName'] ?? '')) !== '' ? trim((string)$user['DisplayName']) : trim((string)$user['Username']);
try {
    $pdo = get_pdo_fuel();
    if ($action === 'uncarry') {
        $d = $pdo->prepare("DELETE FROM dbo.BrokerPayItemCarried WHERE ItemID = :i"); $d->execute([':i' => $iid]);
        respond(true);
    }
    $ro = get_pdo();
    $c = $ro->prepare("SELECT SettlementID, ItemType FROM dbo.BrokerPayItem WHERE ItemID = :i"); $c->execute([':i' => $iid]); $it = $c->fetch();
    if (!$it) bad('That pay-sheet line was not found', 404);
    if (trim((string)$it['ItemType']) !== 'Deduction') bad('Only a deduction line can be carried forward');
    $i = $pdo->prepare("IF NOT EXISTS (SELECT 1 FROM dbo.BrokerPayItemCarried WHERE ItemID = :i1) INSERT INTO dbo.BrokerPayItemCarried (ItemID, SettlementID, Note, CreatedBy) VALUES (:i2, :s, :n, :w)");
    $i->bindValue(':i1', $iid, PDO::PARAM_INT); $i->bindValue(':i2', $iid, PDO::PARAM_INT); $i->bindValue(':s', (int)$it['SettlementID'], PDO::PARAM_INT);
    $i->bindValue(':n', $note === '' ? null : $note, $note === '' ? PDO::PARAM_NULL : PDO::PARAM_STR); $i->bindValue(':w', $who); $i->execute();
    respond(true);
} catch (Throwable $e) {
    error_log('payroll/brokers/item-carry.php: ' . $e->getMessage());
    bad('database error (has sql/237 been run?)', 500);
}
