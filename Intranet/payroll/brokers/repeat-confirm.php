<?php
// JSON POST endpoint for Pay Repeats to Review: mark a repeated pay sheet as correct (it then leaves the list of sheets still to review), or undo that.
// POST: id = dbo.BrokerPaySettlement SettlementID, action = confirm | undo, note = why the repeat is correct (required to confirm, 200 characters).
// The sheet is read again here with report_ro (the browser only sends the id), and the row is written through get_pdo_fuel() (fuel_editor, granted by sql/105).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
if (!user_can_access_page('payroll-brokers')) require_page_access_json('payroll-broker-repeats');   // also used by the payroll-brokers page
require __DIR__ . '/lib.php';
header('Content-Type: application/json');

function respond(bool $ok, string $err = '', array $extra = []) { echo json_encode($ok ? ['success' => true] + $extra : ['success' => false, 'error' => $err]); exit; }
function bad(string $m, int $code = 400) { http_response_code($code); respond(false, $m); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$id = (int)($_POST['id'] ?? 0);
$action = (string)($_POST['action'] ?? '');
$note = trim((string)($_POST['note'] ?? ''));
if ($id < 1) bad('pay sheet is required');
if (!in_array($action, ['confirm', 'undo'], true)) bad('action must be confirm or undo');
if (mb_strlen($note) > 200) bad('The note must be 200 characters or fewer');
if ($action === 'confirm' && $note === '') bad('Please give a reason');
$user = current_user();
if (!$user) bad('Sign in again', 401);
$who = trim((string)($user['DisplayName'] ?? '')) !== '' ? trim((string)$user['DisplayName']) : trim((string)$user['Username']);

try {
    $ro = get_pdo();
    $st = $ro->prepare("SELECT LTRIM(RTRIM(Unit)) AS Unit FROM dbo.BrokerPaySettlement WHERE SettlementID = :i"); $st->execute([':i' => $id]); $uu = $st->fetch();
    $win = max(1, min(12, (int)($_POST['periods'] ?? 6)));
    $s = $uu ? (bp_repeat_scan($ro, $uu['Unit'], $win, !empty($_POST['skipno']))[$id] ?? null) : null;
    if (!$s) {   // a sheet chosen on Compare pay sheets need not repeat anything, and an undo works even when it no longer does
        $st = $ro->prepare("SELECT CONVERT(varchar(10), PayPeriodEnd, 23) AS PP, LTRIM(RTRIM(Unit)) AS Unit FROM dbo.BrokerPaySettlement WHERE SettlementID = :i"); $st->execute([':i' => $id]); $s = $st->fetch();
        if (!$s) bad('That pay sheet was not found', 404);
        $s['RStatus'] = 'Compared';
    }
    $pdo = get_pdo_fuel();
    if ($action === 'confirm') {
        $ins = $pdo->prepare("IF NOT EXISTS (SELECT 1 FROM dbo.BrokerPayRepeatConfirm WHERE PayPeriodEnd = :p1 AND Unit = :u1)
                              INSERT INTO dbo.BrokerPayRepeatConfirm (PayPeriodEnd, Unit, OriginalStatus, Note, ConfirmedBy) VALUES (:p2, :u2, :s, :n, :w)");
        $ins->bindValue(':p1', $s['PP']); $ins->bindValue(':u1', $s['Unit']); $ins->bindValue(':p2', $s['PP']); $ins->bindValue(':u2', $s['Unit']);
        $ins->bindValue(':s', $s['RStatus']); $ins->bindValue(':n', $note); $ins->bindValue(':w', $who);
        $ins->execute();
        // Correct also means the duplicate order lines on this sheet are correct: confirm each line flagged "Paid more than once" (dbo.BrokerPayLineConfirm, sql/98) so its Check shows OK.
        $nLines = 0;
        try {
            if ($ro->query("SELECT OBJECT_ID('dbo.BrokerPayLineConfirm', 'U')")->fetchColumn()) {
                $lq = $ro->prepare("SELECT [Line] AS LineNum, LTRIM(RTRIM(CAST([Order Number] AS varchar(30)))) AS OrderNumber, [Check Status] AS CheckStatus FROM dbo.vBrokerPayLineCheck WHERE SettlementID = :i AND [Check Status] = 'Paid more than once'");
                $lq->execute([':i' => $id]);
                $li = $pdo->prepare("IF NOT EXISTS (SELECT 1 FROM dbo.BrokerPayLineConfirm WHERE PayPeriodEnd = :p1 AND Unit = :u1 AND LineNum = :l1 AND OrderNumber = :o1)
                                     INSERT INTO dbo.BrokerPayLineConfirm (PayPeriodEnd, Unit, LineNum, OrderNumber, OriginalStatus, Note, ConfirmedBy) VALUES (:p2, :u2, :l2, :o2, :s, :n, :w)");
                foreach ($lq->fetchAll() as $ln) {
                    if ((string)$ln['OrderNumber'] === '') continue;
                    $li->bindValue(':p1', $s['PP']); $li->bindValue(':u1', $s['Unit']); $li->bindValue(':l1', (int)$ln['LineNum'], PDO::PARAM_INT); $li->bindValue(':o1', $ln['OrderNumber']);
                    $li->bindValue(':p2', $s['PP']); $li->bindValue(':u2', $s['Unit']); $li->bindValue(':l2', (int)$ln['LineNum'], PDO::PARAM_INT); $li->bindValue(':o2', $ln['OrderNumber']);
                    $li->bindValue(':s', $ln['CheckStatus']); $li->bindValue(':n', mb_substr('Sheet marked correct: ' . $note, 0, 200)); $li->bindValue(':w', $who);
                    $li->execute(); $nLines++;
                }
            }
        } catch (Throwable $eL) { error_log('payroll/brokers/repeat-confirm.php lines: ' . $eL->getMessage()); }
        respond(true, '', ['by' => $who, 'lines' => $nLines]);
    }
    $del = $pdo->prepare("DELETE FROM dbo.BrokerPayRepeatConfirm WHERE PayPeriodEnd = :p AND Unit = :u");
    $del->bindValue(':p', $s['PP']); $del->bindValue(':u', $s['Unit']);
    $del->execute();
    try {   // take back the line confirmations this sheet's Correct made (a line confirmed on its own, with its own reason, stays)
        $dl = $pdo->prepare("DELETE FROM dbo.BrokerPayLineConfirm WHERE PayPeriodEnd = :p AND Unit = :u AND Note LIKE 'Sheet marked correct: %'");
        $dl->bindValue(':p', $s['PP']); $dl->bindValue(':u', $s['Unit']); $dl->execute();
    } catch (Throwable $eL) { error_log('payroll/brokers/repeat-confirm.php undo lines: ' . $eL->getMessage()); }
    respond(true);
} catch (Throwable $e) {
    error_log('payroll/brokers/repeat-confirm.php: ' . $e->getMessage());
    bad('Could not save: ' . safe_err($e), 500);
}
