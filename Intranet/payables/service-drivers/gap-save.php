<?php
// JSON POST endpoint for invoices.php: mark a "Missing invoice" gap (vendor + date range) as fine with a note, or take the mark off again.
// One dbo.ServiceDriverGapOK row per gap. Writes through get_pdo_fuel() (fuel_editor, granted by sql/127).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('utilization-service-invoices');
header('Content-Type: application/json');

function respond(bool $ok, string $err = '') { echo json_encode($ok ? ['success' => true] : ['success' => false, 'error' => $err]); exit; }
function bad(string $m, int $code = 400) { http_response_code($code); respond(false, $m); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$action = (string)($_POST['action'] ?? 'save');
if (!in_array($action, ['save', 'clear'], true)) bad('Unknown action');
$vendor = trim((string)($_POST['vendor'] ?? '')); $from = trim((string)($_POST['from'] ?? '')); $to = trim((string)($_POST['to'] ?? '')); $note = trim((string)($_POST['note'] ?? ''));
if ($vendor === '') bad('vendor is required');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $from > $to) bad('A valid date range is required');
if (mb_strlen($note) > 300) bad('The note must be 300 characters or fewer');
$u = current_user(); $by = $u ? (string)($u['Username'] ?? '') : '';
$nn = $note === '' ? null : $note;

try {
    $pdo = get_pdo_fuel();
    if ($action === 'clear') {
        // remove every mark that covers this gap, so it shows as missing again
        $st = $pdo->prepare("DELETE FROM dbo.ServiceDriverGapOK WHERE Vendor = :v AND FromDate <= :f AND ToDate >= :t");
        $st->execute([':v' => $vendor, ':f' => $from, ':t' => $to]);
        respond(true);
    }
    $up = $pdo->prepare("UPDATE dbo.ServiceDriverGapOK SET Note = :note, ReviewedBy = :by, ReviewedOn = GETDATE() WHERE Vendor = :v AND FromDate = :f AND ToDate = :t");
    $up->bindValue(':note', $nn, $nn === null ? PDO::PARAM_NULL : PDO::PARAM_STR); $up->bindValue(':by', $by);
    foreach ([':v' => $vendor, ':f' => $from, ':t' => $to] as $k => $x) $up->bindValue($k, $x);
    $up->execute();
    if ($up->rowCount() < 1) {
        $in = $pdo->prepare("INSERT INTO dbo.ServiceDriverGapOK (Vendor, FromDate, ToDate, Note, ReviewedBy) VALUES (:v, :f, :t, :note, :by)");
        foreach ([':v' => $vendor, ':f' => $from, ':t' => $to, ':by' => $by] as $k => $x) $in->bindValue($k, $x);
        $in->bindValue(':note', $nn, $nn === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $in->execute();
    }
    respond(true);
} catch (Throwable $e) {
    error_log('payables/service-drivers/gap-save.php: ' . $e->getMessage());
    bad('Could not save (has sql/127 been run?)', 500);
}
