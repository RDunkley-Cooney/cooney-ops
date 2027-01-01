<?php
/**
 * JSON POST endpoint for Fuel > Declined Fuel Cards: clear a card's refusals that turned out not to be fraud, or take that back. Writes dbo.FuelCardDeclinedClear through fuel_editor (Data side script 33).
 * POST JSON {action: 'clear', id: FuelCardAuthorizationID of the newest swipe, note} | {action: 'undo', id: FuelCardDeclinedClearID}
 * Clears that card and reason up to that swipe; a later refusal shows again. For the people who have Fraud Charges, as the Check charges link is.
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('fuel-fraud');
header('Content-Type: application/json');
function out(array $a, int $c = 200) { http_response_code($c); echo json_encode($a); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(['success' => false, 'error' => 'POST required'], 405);
$u = current_user(); if (!$u) out(['success' => false, 'error' => 'Sign in again'], 401);
$who = trim((string)($u['DisplayName'] ?? '')) !== '' ? trim((string)$u['DisplayName']) : trim((string)$u['Username']);
$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$act = $in['action'] ?? ''; $id = is_numeric($in['id'] ?? null) ? (int)$in['id'] : 0;
if (!in_array($act, ['clear', 'undo'], true) || $id <= 0) out(['success' => false, 'error' => 'Nothing to do'], 400);
try {
    $w = get_pdo_fuel();
    if ($act === 'undo') {
        // every clearing of that card and reason from this one's swipe on, so an older or double one doesn't keep it cleared
        $st = $w->prepare('DELETE X FROM dbo.FuelCardDeclinedClear X JOIN dbo.FuelCardDeclinedClear K ON K.Supplier = X.Supplier AND K.CardNumber = X.CardNumber AND K.Reason = X.Reason AND X.ClearedThru >= K.ClearedThru WHERE K.FuelCardDeclinedClearID = CAST(:i AS int)');
        $st->execute([':i' => $id]);
        out(['success' => true]);
    }
    $note = is_string($in['note'] ?? null) ? trim($in['note']) : ''; $note = function_exists('mb_substr') ? mb_substr($note, 0, 300) : substr($note, 0, 300);
    $st = $w->prepare("INSERT INTO dbo.FuelCardDeclinedClear (Supplier, CardNumber, Reason, ClearedThru, Note, ClearedBy)
        SELECT Supplier, CardNumber, ISNULL(ErrorCode, ''), AuthDateTime, NULLIF(:n, ''), :w FROM dbo.FuelCardAuthorization WHERE FuelCardAuthorizationID = CAST(:i AS int) AND Status IN ('Denied', 'Alert')");
    $st->execute([':n' => $note, ':w' => $who, ':i' => $id]);
    if ($st->rowCount() < 1) out(['success' => false, 'error' => 'That swipe was not found; reload the page'], 404);
    out(['success' => true]);
} catch (Throwable $e) {
    error_log('fuel/declined/clear.php: ' . $e->getMessage());
    out(['success' => false, 'error' => 'Could not save (has script 33 been run?)'], 500);
}
