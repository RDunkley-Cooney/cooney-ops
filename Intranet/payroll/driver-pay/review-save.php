<?php
// JSON POST endpoint for the Driver Pay "Reviewed" tick (dbo.DriverPayReview, sql/227).
// POST: key ('s<SettlementID>' or 'j<JournalID>'), checked (1 = sign off, 0 = clear), note (why it is correct: required when the pay does not match, sql/289). The totals are read here from dbo.vDriverPayCheck, not taken from the browser.
// Writes through get_pdo_fuel() (fuel_editor).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('payroll-driver-pay');
header('Content-Type: application/json');
function respond(bool $ok, string $err = '', array $extra = []) { echo json_encode($ok ? ['success' => true] + $extra : ['success' => false, 'error' => $err]); exit; }
function bad(string $m, int $code = 400) { http_response_code($code); respond(false, $m); }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$key = trim((string)($_POST['key'] ?? '')); $on = ($_POST['checked'] ?? '1') !== '0';
if (!preg_match('/^([sj])(\d{1,10})$/', $key, $m)) bad('a valid row is required');
$note = preg_replace('/\s+/u', ' ', trim((string)($_POST['note'] ?? ''))) ?? ''; if (mb_strlen($note) > 200) bad('The reason must be 200 characters or fewer');
$me = current_user(); if (!$me) bad('Sign in again', 401);
$by = (string)($me['Username'] ?? '');
try {
    $w = get_pdo_fuel();
    if (!$on) { $w->prepare("DELETE FROM dbo.DriverPayReview WHERE ReviewKey = :k")->execute([':k' => $key]); respond(true, '', ['rev' => null]); }
    $col = $m[1] === 's' ? 'SettlementID' : 'JournalID';
    $st = get_pdo()->prepare("SELECT TOP (1) WorkbookTotal, JournalTotal, Status FROM dbo.vDriverPayCheck WHERE $col = CAST(:i AS int)"); $st->execute([':i' => (int)$m[2]]);
    $r = $st->fetch(PDO::FETCH_ASSOC); if (!$r) bad('That pay row was not found', 404);
    if ($note === '') {
        require_once __DIR__ . '/../../includes/pay-explain.php';
        $st = get_pdo()->prepare("SELECT PayCode, WorkbookAmount, JournalAmount, Status FROM dbo.vDriverPayItemCheck WHERE $col = CAST(:i AS int)"); $st->execute([':i' => (int)$m[2]]);
        if (dp_needs_reason(trim((string)$r['Status']), dp_line_gap($st->fetchAll(PDO::FETCH_ASSOC), dp_code_links(get_pdo())['notpaid']))) bad('Please give a reason: this pay does not match Paymate.');
    }
    $st = null;   // done reading
    $up = $w->prepare("UPDATE dbo.DriverPayReview SET WorkbookTotal = :w, JournalTotal = :j, ReviewedBy = :b, ReviewedAt = SYSDATETIME(), Note = :n WHERE ReviewKey = :k");
    $up->execute([':w' => $r['WorkbookTotal'], ':j' => $r['JournalTotal'], ':b' => $by, ':k' => $key, ':n' => $note !== '' ? $note : null]);
    if ($up->rowCount() < 1) $w->prepare("INSERT INTO dbo.DriverPayReview (ReviewKey, WorkbookTotal, JournalTotal, ReviewedBy, Note) VALUES (:k, :w, :j, :b, :n)")->execute([':k' => $key, ':w' => $r['WorkbookTotal'], ':j' => $r['JournalTotal'], ':b' => $by, ':n' => $note !== '' ? $note : null]);
    respond(true, '', ['rev' => ['by' => $by, 'at' => date('M j, g:i A'), 'note' => $note]]);
} catch (Throwable $e) {
    error_log('payroll/driver-pay/review-save.php: ' . $e->getMessage());
    bad('Could not save: ' . (stripos($e->getMessage(), 'permission') !== false || stripos($e->getMessage(), 'Invalid object') !== false || stripos($e->getMessage(), 'Invalid column') !== false ? 'run sql/289_Create-PayExplanations.sql' : 'database error'), 500);
}
