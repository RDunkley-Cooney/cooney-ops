<?php
// JSON POST endpoint behind the "Note to clear" boxes on it/data-health/index.php. Writes through get_pdo_fuel() (fuel_editor), like it/data-coverage/note.php.
//   save: write the note, which clears the item. The key is CheckID + ItemType + ItemID + Message, so if the message changes the item comes back.
//   reopen: delete the note, so the item goes back on the list.
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('it-data-health');
header('Content-Type: application/json');

function respond(bool $ok, string $error = '') { echo json_encode($ok ? ['success' => true] : ['success' => false, 'error' => $error]); exit; }
function bad(string $m, int $c = 400) { http_response_code($c); respond(false, $m); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$chk = trim((string)($_POST['checkid'] ?? '')); $type = trim((string)($_POST['itemtype'] ?? '')); $id = trim((string)($_POST['itemid'] ?? '')); $msg = trim((string)($_POST['message'] ?? ''));
if ($chk === '' || $id === '' || mb_strlen($chk) > 40 || mb_strlen($type) > 20 || mb_strlen($id) > 60 || mb_strlen($msg) > 300) bad('invalid item');
$action = (string)($_POST['action'] ?? 'save');
$me = function_exists('current_user') ? current_user() : null;
$by = $me ? (string)($me['Username'] ?? '') : '';
$key = [':c' => $chk, ':t' => $type, ':i' => $id, ':m' => $msg];

try {
    $pdo = get_pdo_fuel();
    if ($action === 'reopen') {
        $pdo->prepare("DELETE FROM dbo.DataHealthNote WHERE CheckID = :c AND ItemType = :t AND ItemID = :i AND Message = :m")->execute($key);
        respond(true);
    }
    $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 300);
    if ($note === '') bad('write a note first');
    $st = $pdo->prepare("UPDATE dbo.DataHealthNote SET Note = :n, UpdatedBy = :b, UpdatedAt = GETDATE() WHERE CheckID = :c AND ItemType = :t AND ItemID = :i AND Message = :m");
    $st->execute($key + [':n' => $note, ':b' => $by]);
    if ($st->rowCount() === 0) {
        $chkq = $pdo->prepare("SELECT 1 FROM dbo.DataHealthNote WHERE CheckID = :c AND ItemType = :t AND ItemID = :i AND Message = :m"); $chkq->execute($key);
        if (!$chkq->fetchColumn()) $pdo->prepare("INSERT INTO dbo.DataHealthNote (CheckID, ItemType, ItemID, Message, Note, UpdatedBy) VALUES (:c, :t, :i, :m, :n, :b)")->execute($key + [':n' => $note, ':b' => $by]);
    }
    respond(true);
} catch (Throwable $e) {
    error_log('it/data-health/note.php: ' . $e->getMessage());
    bad('database error (has sql/234 been run?)', 500);
}
