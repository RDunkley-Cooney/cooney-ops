<?php
/**
 * IT > Data Check > Exceptions: mark a rejected row Reviewed / Corrected / Ignored (or reopen it) through the Data chat's procedure dbo.usp_FeedRowExceptionResolve.
 * POST: id, status, note. Returns { ok } or { ok:false, error }. The procedure changes only the resolution fields and checks the status itself.
 * Written through get_pdo_fuel(), like save.php (EXECUTE is granted by the Data chat; permission it-deliveries-edit).
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('it-deliveries-edit');
header('Content-Type: application/json; charset=utf-8');
function rs_bad(string $m, int $code = 400) { http_response_code($code); echo json_encode(['ok' => false, 'error' => $m]); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') rs_bad('POST required', 405);
$user = current_user(); if (!$user) rs_bad('Sign in again', 401);
$who = trim((string)($user['DisplayName'] ?? '')) !== '' ? trim((string)$user['DisplayName']) : trim((string)$user['Username']);
$id = (int)($_POST['id'] ?? 0); if ($id <= 0) rs_bad('Choose a row.');
$status = trim((string)($_POST['status'] ?? '')); if (!in_array($status, ['Open', 'Reviewed', 'Corrected', 'Ignored'], true)) rs_bad('Choose a status.');
$note = trim((string)($_POST['note'] ?? '')); if (mb_strlen($note) > 500) rs_bad('The note is 500 characters at most.');
try {
    $pdo = get_pdo_fuel();
    $st = $pdo->prepare("SET NOCOUNT ON; EXEC dbo.usp_FeedRowExceptionResolve @ExceptionID = :i, @Status = :s, @Note = :n, @User = :u");
    $st->bindValue(':i', $id, PDO::PARAM_INT); $st->bindValue(':s', $status); $st->bindValue(':n', $note === '' ? null : $note, $note === '' ? PDO::PARAM_NULL : PDO::PARAM_STR); $st->bindValue(':u', $who);
    $st->execute();
    echo json_encode(['ok' => true]);
} catch (Throwable $ex) {
    $m = preg_replace('/^(SQLSTATE\[[^\]]*\]:?\s*)?(\[[^\]]*\])+\s*/', '', preg_replace('/^SQLSTATE\[[^\]]*\]:[^:]*:\s*\d*\s*/', '', safe_err($ex)));
    $m = trim(preg_replace('/\s*\(SQL: .*$/s', '', $m));
    if (stripos($m, 'permission') !== false && stripos($m, 'denied') !== false) $m .= ' (The login needs EXECUTE on dbo.usp_FeedRowExceptionResolve.)';
    error_log('it/deliveries/resolve.php: ' . $ex->getMessage());
    rs_bad($m !== '' ? $m : 'The change failed.', 422);
}
