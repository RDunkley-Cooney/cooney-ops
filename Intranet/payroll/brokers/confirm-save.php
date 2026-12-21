<?php
// JSON POST endpoint for Broker Pay: confirm that the pay on a line flagged "Paid more than once" is correct (its Check then shows OK), or undo that.
// POST: id = the payment line (dbo.vBrokerPayLineCheck LineID), action = confirm | undo, note = the reason the pay is correct (required to confirm, 200 characters).
// The line is read again here with report_ro (the browser only sends the id), and the row is written through get_pdo_fuel() (fuel_editor, granted by sql/98).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('payroll-brokers');
header('Content-Type: application/json');

function respond(bool $ok, string $err = '', array $extra = []) { echo json_encode($ok ? ['success' => true] + $extra : ['success' => false, 'error' => $err]); exit; }
function bad(string $m, int $code = 400) { http_response_code($code); respond(false, $m); }

const BP_CONFIRMABLE = ['Paid more than once'];   // the Check statuses a person may confirm

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$id = (int)($_POST['id'] ?? 0);
$action = (string)($_POST['action'] ?? '');
$note = trim((string)($_POST['note'] ?? ''));
if ($id < 1) bad('line is required');
if (!in_array($action, ['confirm', 'undo'], true)) bad('action must be confirm or undo');
if (mb_strlen($note) > 200) bad('The note must be 200 characters or fewer');
$user = current_user();
if (!$user) bad('Sign in again', 401);
$who = trim((string)($user['DisplayName'] ?? '')) !== '' ? trim((string)$user['DisplayName']) : trim((string)$user['Username']);

try {
    $st = get_pdo()->prepare("SELECT CONVERT(varchar(10), [Pay Period End], 23) AS PayPeriodEnd, LTRIM(RTRIM(Unit)) AS Unit, [Line] AS LineNum, LTRIM(RTRIM(CAST([Order Number] AS varchar(30)))) AS OrderNumber, [Check Status] AS CheckStatus
                              FROM dbo.vBrokerPayLineCheck WHERE LineID = :i");
    $st->execute([':i' => $id]);
    $ln = $st->fetch();
    if (!$ln) bad('That payment line was not found', 404);
    $pdo = get_pdo_fuel();
    if ($action === 'confirm') {
        if ($note === '') bad('Please give a reason');
        if (!in_array($ln['CheckStatus'], BP_CONFIRMABLE, true)) bad('Only a line marked Paid more than once can be confirmed');
        if ($ln['OrderNumber'] === '') bad('This line has no order number');
        $ins = $pdo->prepare("IF NOT EXISTS (SELECT 1 FROM dbo.BrokerPayLineConfirm WHERE PayPeriodEnd = :p1 AND Unit = :u1 AND LineNum = :l1 AND OrderNumber = :o1)
                              INSERT INTO dbo.BrokerPayLineConfirm (PayPeriodEnd, Unit, LineNum, OrderNumber, OriginalStatus, Note, ConfirmedBy) VALUES (:p2, :u2, :l2, :o2, :s, :n, :w)");
        $ins->bindValue(':p1', $ln['PayPeriodEnd']); $ins->bindValue(':u1', $ln['Unit']); $ins->bindValue(':l1', (int)$ln['LineNum'], PDO::PARAM_INT); $ins->bindValue(':o1', $ln['OrderNumber']);
        $ins->bindValue(':p2', $ln['PayPeriodEnd']); $ins->bindValue(':u2', $ln['Unit']); $ins->bindValue(':l2', (int)$ln['LineNum'], PDO::PARAM_INT); $ins->bindValue(':o2', $ln['OrderNumber']);
        $ins->bindValue(':s', $ln['CheckStatus']); $ins->bindValue(':n', $note === '' ? null : $note, $note === '' ? PDO::PARAM_NULL : PDO::PARAM_STR); $ins->bindValue(':w', $who);
        $ins->execute();
        respond(true, '', ['by' => $who]);
    }
    $del = $pdo->prepare("DELETE FROM dbo.BrokerPayLineConfirm WHERE PayPeriodEnd = :p AND Unit = :u AND LineNum = :l AND OrderNumber = :o");
    $del->bindValue(':p', $ln['PayPeriodEnd']); $del->bindValue(':u', $ln['Unit']); $del->bindValue(':l', (int)$ln['LineNum'], PDO::PARAM_INT); $del->bindValue(':o', $ln['OrderNumber']);
    $del->execute();
    respond(true);
} catch (Throwable $e) {
    error_log('payroll/brokers/confirm-save.php: ' . $e->getMessage());
    bad('database error (has sql/98 been run?)', 500);
}
