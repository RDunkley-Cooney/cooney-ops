<?php
// JSON POST endpoint for Company Driver Pay detail: mark one driver's pay for a period as correct, or undo that.
// POST: s = SettlementID or j = JournalID, action = confirm | undo, note = why it is correct (required to confirm, 200 characters).
// The row is checked against dbo.vDriverPayCheck with report_ro and written through get_pdo_fuel() (fuel_editor, granted by sql/170).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('payroll-driver-pay');
header('Content-Type: application/json');
function respond(bool $ok, string $err = '', array $extra = []) { echo json_encode($ok ? ['success' => true] + $extra : ['success' => false, 'error' => $err]); exit; }
function bad(string $m, int $code = 400) { http_response_code($code); respond(false, $m); }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$sid = (int)($_POST['s'] ?? 0); $jid = (int)($_POST['j'] ?? 0);
$action = (string)($_POST['action'] ?? ''); $note = trim((string)($_POST['note'] ?? ''));
if ($sid < 1 && $jid < 1) bad('driver pay is required');
if (!in_array($action, ['confirm', 'undo'], true)) bad('action must be confirm or undo');
if (mb_strlen($note) > 200) bad('The note must be 200 characters or fewer');
if ($action === 'confirm' && $note === '') bad('Please give a reason');
$user = current_user();
if (!$user) bad('Sign in again', 401);
$who = trim((string)($user['DisplayName'] ?? '')) !== '' ? trim((string)$user['DisplayName']) : trim((string)$user['Username']);
try {
    $ro = get_pdo();
    $st = $ro->prepare("SELECT SettlementID, JournalID, Status FROM dbo.vDriverPayCheck WHERE " . ($sid ? 'SettlementID = :i' : 'JournalID = :i'));
    $st->execute([':i' => $sid ?: $jid]); $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) bad('That driver pay was not found', 404);
    $sid = (int)$r['SettlementID']; $jid = (int)$r['JournalID'];
    $pdo = get_pdo_fuel();
    if ($action === 'confirm') {
        $ins = $pdo->prepare("IF NOT EXISTS (SELECT 1 FROM dbo.DriverPayCorrect WHERE SettlementID = :s1 AND JournalID = :j1)
                              INSERT INTO dbo.DriverPayCorrect (SettlementID, JournalID, OriginalStatus, Note, ConfirmedBy) VALUES (:s2, :j2, :o, :n, :w)");
        $ins->bindValue(':s1', $sid, PDO::PARAM_INT); $ins->bindValue(':j1', $jid, PDO::PARAM_INT); $ins->bindValue(':s2', $sid, PDO::PARAM_INT); $ins->bindValue(':j2', $jid, PDO::PARAM_INT);
        $ins->bindValue(':o', (string)$r['Status']); $ins->bindValue(':n', $note); $ins->bindValue(':w', $who);
        $ins->execute();
    } else {
        $del = $pdo->prepare("DELETE FROM dbo.DriverPayCorrect WHERE SettlementID = :s AND JournalID = :j");
        $del->bindValue(':s', $sid, PDO::PARAM_INT); $del->bindValue(':j', $jid, PDO::PARAM_INT); $del->execute();
    }
    respond(true, '', ['by' => $who]);
} catch (Throwable $e) {
    error_log('payroll/driver-pay/ok-save.php: ' . $e->getMessage());
    bad('Could not save (has sql/170 been run?)', 500);
}
