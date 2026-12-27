<?php
// JSON POST endpoint for "Assign" on a Driver Pay pay line (dbo.DriverPayLineAssign, imports/driver-pay/07b): the Paymate code that paid a workbook-only line.
// POST: s (SettlementID), from (the workbook line's code), side + to (the Paymate code on this pay: an earning, or a minus deduction that pays the driver); undo=1 removes it.
// The pay, the line and the Paymate code are looked up here, not taken from the browser. Writes through get_pdo_fuel() (fuel_editor).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('payroll-driver-pay');
header('Content-Type: application/json');
function bad(string $m, int $code = 400) { http_response_code($code); echo json_encode(['success' => false, 'error' => $m]); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$sid = (int)($_POST['s'] ?? 0); $from = trim((string)($_POST['from'] ?? '')); $to = trim((string)($_POST['to'] ?? '')); $side = (string)($_POST['side'] ?? ''); $undo = ($_POST['undo'] ?? '') === '1';
if ($sid < 1 || $from === '' || strlen($from) > 30) bad('a valid pay line is required');
if (!$undo && ($to === '' || strlen($to) > 30 || !in_array($side, ['Earning', 'Deduction'], true))) bad('choose a Paymate code');
$me = current_user(); if (!$me) bad('Sign in again', 401);
try {
    $r = get_pdo();
    $st = $r->prepare("SELECT CONVERT(varchar(10), PayPeriodEnd, 23) AS PE, Workbook, EmpCode, JournalID FROM dbo.vDriverPayCheck WHERE SettlementID = CAST(:i AS int)"); $st->execute([':i' => $sid]);
    $c = $st->fetch(PDO::FETCH_ASSOC); if (!$c || !(int)$c['JournalID']) bad('That pay was not found in Paymate', 404);
    $key = [':p' => $c['PE'], ':w' => $c['Workbook'], ':e' => $c['EmpCode'], ':f' => $from]; $where = "PayPeriodEnd = CAST(:p AS date) AND Workbook = :w AND EmpCode = :e AND FromCode = :f";
    if (!$undo) {
        $st = $r->prepare("SELECT COUNT(*) FROM dbo.vDriverPayItemCheck WHERE SettlementID = CAST(:i AS int) AND PayCode = :c AND Status = 'Only on workbook'"); $st->execute([':i' => $sid, ':c' => $from]);
        if (!(int)$st->fetchColumn()) bad('That line is no longer waiting to be assigned. Reload the page.', 409);
        $st = $r->prepare("SELECT TOP (1) Code FROM dbo.PayrollJournalLine WHERE JournalID = CAST(:j AS int) AND Side = :s AND Code = :c" . ($side === 'Deduction' ? ' AND Amount < 0' : '')); $st->execute([':j' => (int)$c['JournalID'], ':s' => $side, ':c' => $to]);
        $code = $st->fetchColumn(); if ($code === false) bad('That code is not on this Paymate pay', 404);
    }
    $st = null;   // done reading
    $w = get_pdo_fuel();
    if ($undo) $w->prepare("DELETE FROM dbo.DriverPayLineAssign WHERE $where")->execute($key);
    else {
        $w->beginTransaction();
        $w->prepare("DELETE FROM dbo.DriverPayLineAssign WHERE $where")->execute($key);
        $w->prepare("INSERT INTO dbo.DriverPayLineAssign (PayPeriodEnd, Workbook, EmpCode, FromCode, ToCode, ToSide, AssignedBy) VALUES (CAST(:p AS date), :w, :e, :f, :t, :s, :b)")->execute($key + [':t' => $code, ':s' => $side, ':b' => (string)($me['Username'] ?? '')]);
        $w->commit();
    }
    echo json_encode(['success' => true]);
} catch (Throwable $e) {
    if (isset($w) && $w->inTransaction()) $w->rollBack();
    error_log('payroll/driver-pay/assign-save.php: ' . $e->getMessage());
    bad('Could not save: ' . (stripos($e->getMessage(), 'permission') !== false || stripos($e->getMessage(), 'Invalid object') !== false ? 'run imports/driver-pay/07b_DriverPay_Assign_VacInsurance_20261227.sql' : 'database error'), 500);
}
