<?php
// JSON POST endpoint for invoices.php: mark one flagged shift of a service driver invoice as correct (with a note), or take the review off again.
// One dbo.ServiceDriverShiftReview row per shift (invoice + driver + work date + billed start). Writes through get_pdo_fuel() (fuel_editor, granted by sql/126).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('utilization-service-invoices');
header('Content-Type: application/json');

function respond(bool $ok, string $err = '', array $extra = []) { echo json_encode($ok ? ['success' => true] + $extra : ['success' => false, 'error' => $err]); exit; }
function bad(string $m, int $code = 400) { http_response_code($code); respond(false, $m); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$action = (string)($_POST['action'] ?? 'save');
if (!in_array($action, ['save', 'clear'], true)) bad('Unknown action');
$vendor = trim((string)($_POST['vendor'] ?? '')); $inv = trim((string)($_POST['invoice'] ?? '')); $driver = trim((string)($_POST['driver'] ?? ''));
$date = trim((string)($_POST['date'] ?? '')); $start = trim((string)($_POST['start'] ?? '')); $status = mb_substr(trim((string)($_POST['status'] ?? '')), 0, 30); $note = trim((string)($_POST['note'] ?? ''));
if ($vendor === '' || $inv === '' || $driver === '') bad('vendor, invoice and driver are required');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) bad('A work date is required');
if ($start !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $start)) bad('Bad shift start');
if (mb_strlen($note) > 300) bad('The note must be 300 characters or fewer');
$start = $start === '' ? '1900-01-01 00:00:00' : str_replace('T', ' ', $start) . (strlen($start) === 16 ? ':00' : '');
$u = current_user(); $by = $u ? (string)($u['Username'] ?? '') : '';

try {
    $pdo = get_pdo_fuel();
    if ($action === 'clear') {
        $st = $pdo->prepare("DELETE FROM dbo.ServiceDriverShiftReview WHERE Vendor = :v AND InvoiceNumber = :n AND Driver = :d AND WorkDate = :w AND ShiftStart = :s");
        $st->execute([':v' => $vendor, ':n' => $inv, ':d' => $driver, ':w' => $date, ':s' => $start]);
        respond(true);
    }
    $nn = $note === '' ? null : $note;
    $up = $pdo->prepare("UPDATE dbo.ServiceDriverShiftReview SET Note = :note, ReviewedBy = :by, ReviewedOn = GETDATE() WHERE Vendor = :v AND InvoiceNumber = :n AND Driver = :d AND WorkDate = :w AND ShiftStart = :s");
    $up->bindValue(':note', $nn, $nn === null ? PDO::PARAM_NULL : PDO::PARAM_STR); $up->bindValue(':by', $by);
    foreach ([':v' => $vendor, ':n' => $inv, ':d' => $driver, ':w' => $date, ':s' => $start] as $k => $x) $up->bindValue($k, $x);
    $up->execute();
    if ($up->rowCount() < 1) {
        $in = $pdo->prepare("INSERT INTO dbo.ServiceDriverShiftReview (Vendor, InvoiceNumber, Driver, WorkDate, ShiftStart, StatusAtReview, Note, ReviewedBy) VALUES (:v, :n, :d, :w, :s, :st, :note, :by)");
        foreach ([':v' => $vendor, ':n' => $inv, ':d' => $driver, ':w' => $date, ':s' => $start, ':st' => $status !== '' ? $status : null, ':by' => $by] as $k => $x) $in->bindValue($k, $x, $x === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $in->bindValue(':note', $nn, $nn === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $in->execute();
    }
    respond(true, '', ['by' => $by, 'on' => date('Y-m-d H:i')]);
} catch (Throwable $e) {
    error_log('payables/service-drivers/review-save.php: ' . $e->getMessage());
    bad('Could not save the review (has sql/126 been run?)', 500);
}
