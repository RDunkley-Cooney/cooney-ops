<?php
// JSON POST endpoint for Driver Pay Employee Cross-Reference: save one employee's workbook link (dbo.PayrollEmployeeXref).
// POST: emp (Paymate employee #), workbook (DRI | WEST | blank), name (the name on that workbook, blank to unlink), active (0|1), notes (200). Sets MatchMethod = 'Manual', UpdatedAt = now.
// The row is written through get_pdo_fuel() (fuel_editor, granted UPDATE on these columns by sql/154).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('payroll-driver-pay-xref');
header('Content-Type: application/json');
function respond(bool $ok, string $err = '', array $extra = []) { echo json_encode($ok ? ['success' => true] + $extra : ['success' => false, 'error' => $err]); exit; }
function bad(string $m, int $code = 400) { http_response_code($code); respond(false, $m); }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$emp = trim((string)($_POST['emp'] ?? '')); $wb = trim((string)($_POST['workbook'] ?? '')); $name = trim((string)($_POST['name'] ?? ''));
$active = ($_POST['active'] ?? '1') === '0' ? 0 : 1; $notes = trim((string)($_POST['notes'] ?? ''));
if ($emp === '') bad('employee is required');
if (!in_array($wb, ['', 'DRI', 'WEST'], true)) bad('workbook must be DRI or WEST');
if (($wb === '') !== ($name === '')) bad('Set both the workbook and the name, or neither');
if (mb_strlen($name) > 100 || mb_strlen($notes) > 200) bad('Name (100) or notes (200) too long');
if (!current_user()) bad('Sign in again', 401);
try {
    $pdo = get_pdo_fuel();
    $st = $pdo->prepare("UPDATE dbo.PayrollEmployeeXref SET Workbook = :w, WorkbookName = :n, Active = :a, Notes = :t, MatchMethod = 'Manual', UpdatedAt = GETDATE() WHERE EmpCode = :e AND Dept IN ('TKEAST', 'TKWEST')");
    $st->bindValue(':w', $wb === '' ? null : $wb, $wb === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $st->bindValue(':n', $name === '' ? null : $name, $name === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $st->bindValue(':a', $active, PDO::PARAM_INT);
    $st->bindValue(':t', $notes === '' ? null : $notes, $notes === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $st->bindValue(':e', $emp);
    $st->execute();
    if ($st->rowCount() < 1) bad('That employee was not found', 404);
    respond(true);
} catch (Throwable $e) {
    error_log('payroll/driver-pay/xref-save.php: ' . $e->getMessage());
    bad('Could not save: ' . (strpos($e->getMessage(), 'UPDATE permission') !== false ? 'the page login has no UPDATE on dbo.PayrollEmployeeXref (run sql/154)' : 'database error'), 500);
}
