<?php
/**
 * JSON POST endpoint for Fuel > Yard Tanks: mark a delivery's site or supplier difference as "invoice is right" (or undo). Writes dbo.FuelYardDeliveryFix through fuel_editor (sql/203).
 * POST JSON {action: 'use' (invoice is right) | 'sheet' (sheet is right, the invoice was to the wrong place) | 'undo', items: [{d: FuelYardDeliveryID, i: FuelYardInvoiceID, s: InvoiceStatus}]}  (up to 200 items). The sheet and invoice data are not changed.
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('fuel-yard-tanks');
header('Content-Type: application/json');
function out(array $a, int $c = 200) { http_response_code($c); echo json_encode($a); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(['success' => false, 'error' => 'POST required'], 405);
$u = current_user(); if (!$u) out(['success' => false, 'error' => 'Sign in again'], 401);
$who = trim((string)($u['DisplayName'] ?? '')) !== '' ? trim((string)$u['DisplayName']) : trim((string)$u['Username']);
$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$act = (string)($in['action'] ?? ''); $items = is_array($in['items'] ?? null) ? array_slice($in['items'], 0, 200) : [];
if (!in_array($act, ['use', 'sheet', 'undo'], true) || !$items) out(['success' => false, 'error' => 'Nothing to do'], 400);
try {
    $pdo = get_pdo_fuel(); $n = 0;
    $ck = $pdo->prepare('SELECT COUNT(*) FROM dbo.FuelYardDeliveryFix WHERE FuelYardDeliveryID = :d AND FuelYardInvoiceID = :i');
    $ins = $pdo->prepare('INSERT INTO dbo.FuelYardDeliveryFix (FuelYardDeliveryID, FuelYardInvoiceID, InvoiceStatus, FixedBy, Kind) VALUES (:d, :i, :s, :w, :k)');
    $del = $pdo->prepare('DELETE FROM dbo.FuelYardDeliveryFix WHERE FuelYardDeliveryID = :d AND FuelYardInvoiceID = :i');
    foreach ($items as $it) {
        $d = (int)($it['d'] ?? 0); $i = (int)($it['i'] ?? 0); $s = substr(trim((string)($it['s'] ?? '')), 0, 30);
        if ($d <= 0 || $i <= 0) continue;
        if ($act === 'undo') { $del->execute([':d' => $d, ':i' => $i]); $n++; continue; }
        $ck->execute([':d' => $d, ':i' => $i]);
        if ((int)$ck->fetchColumn() === 0) { $ins->execute([':d' => $d, ':i' => $i, ':s' => $s, ':w' => $who, ':k' => $act === 'sheet' ? 'Sheet' : 'Invoice']); $n++; }
    }
    out(['success' => true, 'changed' => $n]);
} catch (Throwable $e) {
    error_log('fuel/yard-tanks/fix.php: ' . $e->getMessage());
    out(['success' => false, 'error' => 'Could not save (have sql/203 and sql/204 been run?)'], 500);
}
