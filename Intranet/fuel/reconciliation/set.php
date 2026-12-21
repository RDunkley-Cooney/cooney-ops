<?php
/**
 * JSON POST endpoint for Fuel > Fuel Reconciliation: mark a month Reconciled, Closed, or Open again.
 * POST JSON {month: 'YYYY-MM-01', status: 'Reconciled'|'Closed'|'Open', notes?: string}. Runs EXEC dbo.usp_FuelMonthSet through fuel_editor.
 * A month cannot be closed until its monthly card file is in (vFuelMonth.CardFileIn = 1).
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('fuel-reconciliation');
header('Content-Type: application/json');
function out(array $a, int $c = 200) { http_response_code($c); echo json_encode($a); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(['success' => false, 'error' => 'POST required'], 405);
$u = current_user(); if (!$u) out(['success' => false, 'error' => 'Sign in again'], 401);
$who = trim((string)($u['DisplayName'] ?? '')) !== '' ? trim((string)$u['DisplayName']) : trim((string)$u['Username']);
$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$m = (string)($in['month'] ?? ''); $s = (string)($in['status'] ?? ''); $notes = substr(trim((string)($in['notes'] ?? '')), 0, 500);
if (!preg_match('/^\d{4}-\d{2}-01$/', $m) || !in_array($s, ['Reconciled', 'Closed', 'Open'], true)) out(['success' => false, 'error' => 'Bad request'], 400);
try {
    if ($s === 'Closed') {
        $st = get_pdo()->prepare('SELECT CardFileIn FROM dbo.vFuelMonth WHERE MonthStart = :m'); $st->execute([':m' => $m]); $r = $st->fetch();
        if (!$r) out(['success' => false, 'error' => 'That month was not found'], 404);
        if (!(int)$r['CardFileIn']) out(['success' => false, 'error' => 'The monthly card file is not in yet, so this month cannot be closed'], 409);
    }
    $st = get_pdo_fuel()->prepare('EXEC dbo.usp_FuelMonthSet @MonthStart = :m, @Status = :s, @By = :b, @Notes = :n');
    $st->execute([':m' => $m, ':s' => $s, ':b' => $who, ':n' => $notes !== '' ? $notes : null]);
    out(['success' => true]);
} catch (Throwable $e) { out(['success' => false, 'error' => 'Could not save: ' . safe_err($e)], 500); }
