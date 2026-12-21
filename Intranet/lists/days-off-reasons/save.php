<?php
// JSON POST endpoint for Lists > Days-off reasons (dbo.DayOffReason). Writes through fuel_editor (sql/193 + sql/194).
// POST: action = add | update | delete; code; description (100); sort (int); active (0|1).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('days-off-reasons');
header('Content-Type: application/json');
function respond(bool $ok, string $err = '', array $extra = []) { echo json_encode($ok ? ['success' => true] + $extra : ['success' => false, 'error' => $err]); exit; }
function bad(string $m, int $c = 400) { http_response_code($c); respond(false, $m); }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$act = (string)($_POST['action'] ?? ''); $code = strtoupper(trim((string)($_POST['code'] ?? '')));
$desc = trim((string)($_POST['description'] ?? '')); $sort = (int)($_POST['sort'] ?? 0); $active = ($_POST['active'] ?? '1') === '0' ? 0 : 1;
if ($code === '' || strlen($code) > 20) bad('Enter a code of up to 20 characters');
if (mb_strlen($desc) > 100) bad('Description can be 100 characters at most');
try {
    $pdo = get_pdo_fuel();
    if ($act === 'add') {
        $ck = $pdo->prepare('SELECT COUNT(*) FROM dbo.DayOffReason WHERE ReasonCode = :c'); $ck->execute([':c' => $code]);
        if ((int)$ck->fetchColumn() > 0) bad('That code is already in the list');
        $pdo->prepare('INSERT INTO dbo.DayOffReason (ReasonCode, Description, SortOrder, Active) VALUES (:c, :d, :s, 1)')->execute([':c' => $code, ':d' => $desc === '' ? null : $desc, ':s' => $sort]);
        respond(true);
    }
    if ($act === 'update') {
        $st = $pdo->prepare('UPDATE dbo.DayOffReason SET Description = :d, SortOrder = :s, Active = :a WHERE ReasonCode = :c');
        $st->execute([':d' => $desc === '' ? null : $desc, ':s' => $sort, ':a' => $active, ':c' => $code]);
        respond(true);
    }
    if ($act === 'delete') {
        $u = $pdo->prepare('SELECT COUNT(*) FROM dbo.DriverDayOff WHERE ReasonCode = :c'); $u->execute([':c' => $code]);
        if ((int)$u->fetchColumn() > 0) bad('Days off already use this code. Turn it off instead of removing it.');
        $pdo->prepare('DELETE FROM dbo.DayOffReason WHERE ReasonCode = :c')->execute([':c' => $code]);
        respond(true);
    }
    bad('Unknown action');
} catch (Throwable $e) {
    error_log('lists/days-off-reasons/save.php: ' . $e->getMessage());
    bad('Could not save (have sql/193 and sql/194 been run?)', 500);
}
