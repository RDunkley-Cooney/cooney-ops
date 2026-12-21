<?php
// JSON POST endpoint for Customer Rates > Contract Audit: clear findings that have been dealt with ("resolve") or open them again ("reopen"). Written through get_pdo_rates() (fuel_editor, sql/278).
// POST: cid, action = resolve | reopen, reason (one of the list below) and note for resolve, items = JSON list of findings (up to 500). Nothing is deleted: a resolved finding is kept with who, when, the reason and the note.
define('API_ENDPOINT', true);
require __DIR__ . '/../includes/functions.php';
require_page_access_json('customer-rates');
require __DIR__ . '/lib.php';
header('Content-Type: application/json');
function bad(string $m, int $code = 400) { http_response_code($code); echo json_encode(['success' => false, 'error' => $m]); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
if (!current_user()) bad('Sign in again', 401);
$reasons = ['TMW rate error, overbilled and corrected', 'TMW rate error, underbilled and corrected', 'Billing error, credited or rebilled', 'Customer agreed to the difference', 'The audit read the contract wrongly', 'Other'];
$who = rates_who(); $cid = (int)($_POST['cid'] ?? 0); $act = (string)($_POST['action'] ?? '');
$items = json_decode((string)($_POST['items'] ?? ''), true); if (!is_array($items) || !$items) bad('Nothing selected');
$items = array_slice($items, 0, 500);
try {
    $pdo = get_pdo_rates();
    foreach (['ANSI_NULLS', 'ANSI_PADDING', 'ANSI_WARNINGS', 'CONCAT_NULL_YIELDS_NULL', 'QUOTED_IDENTIFIER', 'ARITHABORT'] as $o) $pdo->exec('SET ' . $o . ' ON');   // the unique index on open resolutions is a filtered index: SQL Server only allows writes to it with these set (the FreeTDS driver starts with them off)
    $q = $pdo->prepare("SELECT CustomerID FROM dbo.RateCustomer WHERE CustomerID = :c"); $q->execute([':c' => $cid]); if (!$q->fetch()) bad('Customer not found', 404); $q->closeCursor();
    if ($act === 'resolve') {
        $reason = (string)($_POST['reason'] ?? ''); $note = trim((string)($_POST['note'] ?? ''));
        if (!in_array($reason, $reasons, true)) bad('Pick a reason');
        if ($reason === 'Other' && $note === '') bad('Add a note when the reason is Other');
        $note = mb_substr($note, 0, 500); $n = 0;
        $ins = $pdo->prepare("INSERT INTO dbo.RateAuditResolution (CustomerID, FindingKey, CheckType, OrderNumber, PickupDate, Detail, Billed, Contract, Difference, Reason, Note, ResolvedBy)
            SELECT :c, :k, :t, :o, :p, :d, :b, :ct, :df, :r, :n, :w WHERE NOT EXISTS (SELECT 1 FROM dbo.RateAuditResolution WHERE CustomerID = :c2 AND FindingKey = :k2 AND ReopenedAt IS NULL)");
        foreach ($items as $x) {
            $k = strtolower((string)($x['k'] ?? '')); if (!preg_match('/^[0-9a-f]{40}$/', $k)) continue;
            $pu = (string)($x['pu'] ?? ''); $pu = preg_match('/^\d{4}-\d{2}-\d{2}$/', $pu) && strtotime($pu) ? $pu : null;
            $num = function ($v) { return ($v === null || $v === '' || !is_numeric($v)) ? null : round((float)$v, 2); };
            $ins->execute([':c' => $cid, ':k' => $k, ':t' => mb_substr((string)($x['t'] ?? ''), 0, 12), ':o' => mb_substr((string)($x['o'] ?? ''), 0, 30), ':p' => $pu, ':d' => mb_substr((string)($x['w'] ?? ''), 0, 600),
                ':b' => $num($x['b'] ?? null), ':ct' => $num($x['c'] ?? null), ':df' => $num($x['d'] ?? null), ':r' => $reason, ':n' => $note !== '' ? $note : null, ':w' => $who, ':c2' => $cid, ':k2' => $k]);
            $n += $ins->rowCount();
        }
        echo json_encode(['success' => true, 'changed' => $n]); exit;
    }
    if ($act === 'reopen') {
        $n = 0; $u = $pdo->prepare("UPDATE dbo.RateAuditResolution SET ReopenedBy = :w, ReopenedAt = GETDATE() WHERE CustomerID = :c AND FindingKey = :k AND ReopenedAt IS NULL");
        foreach ($items as $x) { $k = strtolower((string)($x['k'] ?? '')); if (!preg_match('/^[0-9a-f]{40}$/', $k)) continue; $u->execute([':w' => $who, ':c' => $cid, ':k' => $k]); $n += $u->rowCount(); }
        echo json_encode(['success' => true, 'changed' => $n]); exit;
    }
    bad('Unknown action');
} catch (Throwable $e) { error_log('rates/audit-resolve.php: ' . $e->getMessage()); bad('Could not save. Has sql/278 been run? ' . safe_err($e), 500); }
