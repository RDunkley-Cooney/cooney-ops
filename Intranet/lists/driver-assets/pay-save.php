<?php
// JSON POST endpoint for the Drivers tab: save a driver's Paymate link (Pay book + Pay name) to dbo.PayrollEmployeeXref (matched by the Paymate employee # the Drivers tab holds for the driver).
// POST: emp, workbook (DRI | WEST | blank), name (the name on that workbook; blank to unlink). Sets MatchMethod = 'Manual' (the pay import never overwrites it), UpdatedAt = now.
// Written through get_pdo_fuel() (fuel_editor, granted UPDATE on these columns by sql/154).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('it-drivers');
header('Content-Type: application/json');
function respond(bool $ok, string $err = '') { echo json_encode($ok ? ['success' => true] : ['success' => false, 'error' => $err]); exit; }
function bad(string $m, int $code = 400) { http_response_code($code); respond(false, $m); }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$emp = trim((string)($_POST['emp'] ?? '')); $wb = trim((string)($_POST['workbook'] ?? '')); $name = trim((string)($_POST['name'] ?? ''));
if ($emp === '') bad('employee is required');
if (!in_array($wb, ['', 'DRI', 'WEST'], true)) bad('workbook must be DRI or WEST');
if (($wb === '') !== ($name === '')) bad('Set both the pay book and the pay name, or neither');
if (mb_strlen($name) > 100) bad('The name is too long');
if (!current_user()) bad('Sign in again', 401);
try {
    $st = get_pdo_fuel()->prepare("UPDATE dbo.PayrollEmployeeXref SET Workbook = :w, WorkbookName = :n, MatchMethod = 'Manual', UpdatedAt = GETDATE() WHERE LTRIM(RTRIM(EmpCode)) = :e OR (LTRIM(RTRIM(TMWDriverID)) = :e2 AND DriverAssetMatch = 1)");
    $st->bindValue(':e2', $emp);
    $st->bindValue(':w', $wb === '' ? null : $wb, $wb === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $st->bindValue(':n', $name === '' ? null : $name, $name === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $st->bindValue(':e', $emp);
    $st->execute();
    if ($st->rowCount() < 1) bad('No Paymate employee found for this driver', 404);
    respond(true);
} catch (Throwable $e) {
    error_log('lists/driver-assets/pay-save.php: ' . $e->getMessage());
    bad('Could not save: ' . (strpos($e->getMessage(), 'UPDATE permission') !== false ? 'the page login has no UPDATE on dbo.PayrollEmployeeXref (run sql/154)' : 'database error'), 500);
}
