<?php
// JSON POST endpoint for the Driver Pay "Reviewed" tick (dbo.DriverPayReview, sql/227).
// POST: key ('s<SettlementID>' or 'j<JournalID>'), checked (1 = sign off, 0 = clear). The totals are read here from dbo.vDriverPayCheck, not taken from the browser.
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
$me = current_user(); if (!$me) bad('Sign in again', 401);
$by = (string)($me['Username'] ?? '');
try {
    $w = get_pdo_fuel();
    if (!$on) { $w->prepare("DELETE FROM dbo.DriverPayReview WHERE ReviewKey = :k")->execute([':k' => $key]); respond(true, '', ['rev' => null]); }
    $col = $m[1] === 's' ? 'SettlementID' : 'JournalID';
    $st = get_pdo()->prepare("SELECT TOP 1 WorkbookTotal, JournalTotal FROM dbo.vDriverPayCheck WHERE $col = :i"); $st->execute([':i' => (int)$m[2]]);
    $r = $st->fetch(PDO::FETCH_ASSOC); if (!$r) bad('That pay row was not found', 404);
    $up = $w->prepare("UPDATE dbo.DriverPayReview SET WorkbookTotal = :w, JournalTotal = :j, ReviewedBy = :b, ReviewedAt = SYSDATETIME() WHERE ReviewKey = :k");
    $up->execute([':w' => $r['WorkbookTotal'], ':j' => $r['JournalTotal'], ':b' => $by, ':k' => $key]);
    if ($up->rowCount() < 1) $w->prepare("INSERT INTO dbo.DriverPayReview (ReviewKey, WorkbookTotal, JournalTotal, ReviewedBy) VALUES (:k, :w, :j, :b)")->execute([':k' => $key, ':w' => $r['WorkbookTotal'], ':j' => $r['JournalTotal'], ':b' => $by]);
    respond(true, '', ['rev' => ['by' => $by, 'at' => date('M j, g:i A')]]);
} catch (Throwable $e) {
    error_log('payroll/driver-pay/review-save.php: ' . $e->getMessage());
    bad('Could not save: ' . (stripos($e->getMessage(), 'permission') !== false || stripos($e->getMessage(), 'Invalid object') !== false ? 'run sql/227_Create-DriverPayReview.sql' : 'database error'), 500);
}
