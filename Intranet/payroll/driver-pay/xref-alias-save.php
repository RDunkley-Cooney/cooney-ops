<?php
// JSON POST endpoint for the Driver Pay Employee Cross-Reference: add or remove one OTHER workbook spelling of a driver's name (dbo.PayrollEmployeeName, which vPayrollEmployeeName reads).
// POST: action (add | remove), emp (Paymate employee #), workbook (DRI | WEST), name (the spelling on that workbook). Added rows are MatchMethod = 'Manual'; only Manual rows can be removed.
// Written through get_pdo_fuel() (fuel_editor, granted SELECT/INSERT/DELETE by sql/172).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('payroll-driver-pay-xref');
header('Content-Type: application/json');
function respond(bool $ok, string $err = '') { echo json_encode($ok ? ['success' => true] : ['success' => false, 'error' => $err]); exit; }
function bad(string $m, int $code = 400) { http_response_code($code); respond(false, $m); }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$act = (string)($_POST['action'] ?? ''); $emp = trim((string)($_POST['emp'] ?? '')); $wb = trim((string)($_POST['workbook'] ?? '')); $name = trim((string)($_POST['name'] ?? ''));
if (!in_array($act, ['add', 'remove'], true)) bad('unknown action');
if ($emp === '' || $name === '') bad('employee and name are required');
if (!in_array($wb, ['DRI', 'WEST'], true)) bad('workbook must be DRI or WEST');
if (mb_strlen($name) > 100) bad('The name is too long');
if (!current_user()) bad('Sign in again', 401);
try {
    $pdo = get_pdo_fuel();
    $pdo->exec("SET ANSI_NULLS ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET CONCAT_NULL_YIELDS_NULL ON; SET QUOTED_IDENTIFIER ON; SET ARITHABORT ON");
    if ($act === 'remove') {
        $st = $pdo->prepare("DELETE FROM dbo.PayrollEmployeeName WHERE LTRIM(RTRIM(EmpCode)) = :e AND Workbook = :w AND WorkbookName = :n AND MatchMethod = 'Manual'");
        $st->execute([':e' => $emp, ':w' => $wb, ':n' => $name]);
        if ($st->rowCount() < 1) bad('Only spellings added by hand can be removed', 404);
        respond(true);
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM dbo.PayrollEmployeeXref WHERE LTRIM(RTRIM(EmpCode)) = :e"); $st->execute([':e' => $emp]);
    if ((int)$st->fetchColumn() < 1) bad('That employee was not found', 404);
    $st = $pdo->prepare("SELECT TOP (1) LTRIM(RTRIM(EmpCode)) FROM dbo.vPayrollEmployeeName WHERE Workbook = :w AND WorkbookName = :n"); $st->execute([':w' => $wb, ':n' => $name]);
    $have = $st->fetchColumn();
    if ($have !== false && $have !== null) { if ((string)$have === $emp) respond(true); bad('That name is already linked to employee ' . $have . ' - remove it there first', 409); }
    $st = $pdo->prepare("INSERT INTO dbo.PayrollEmployeeName (Workbook, WorkbookName, EmpCode, MatchMethod) VALUES (:w, :n, :e, 'Manual')");
    $st->execute([':w' => $wb, ':n' => $name, ':e' => $emp]);
    respond(true);
} catch (Throwable $e) {
    error_log('payroll/driver-pay/xref-alias-save.php: ' . $e->getMessage());
    bad('Could not save: ' . (preg_match('/permission/i', $e->getMessage()) ? 'the page login has no access to dbo.PayrollEmployeeName (run sql/172)' : 'database error - ' . substr(trim(preg_replace('/\s+/', ' ', $e->getMessage())), 0, 300)), 500);
}
