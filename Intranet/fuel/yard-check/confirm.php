<?php
/**
 * (2026-12-04) also 'reassign' {t, u, n}: assign a pump fill to another unit (dbo.FuelYardFillUnit, sql/249) and 'unassign' {t}: put it back. Neither changes pump or card data.
 * JSON POST endpoint for Fuel > Yard Fuel Check: mark fills as confirmed correct (or undo). Writes dbo.FuelYardConfirm through fuel_editor (sql/197).
 * POST JSON {action: 'confirm' | 'remove' | 'undo',  (remove = leave the fill out of the check; neither changes the pump or card data) items: [{t: FuelYardTransID|null, d: FuelDetailID|null, s: MatchStatus}]}  (up to 500 items)
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('fuel-yard-check');
header('Content-Type: application/json');
function out(array $a, int $c = 200) { http_response_code($c); echo json_encode($a); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(['success' => false, 'error' => 'POST required'], 405);
$u = current_user(); if (!$u) out(['success' => false, 'error' => 'Sign in again'], 401);
$who = trim((string)($u['DisplayName'] ?? '')) !== '' ? trim((string)$u['DisplayName']) : trim((string)$u['Username']);
$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$act = (string)($in['action'] ?? ''); $items = is_array($in['items'] ?? null) ? array_slice($in['items'], 0, 500) : [];
if (!in_array($act, ['confirm', 'remove', 'undo', 'reassign', 'unassign', 'candidates', 'link', 'unlink'], true) || !$items) out(['success' => false, 'error' => 'Nothing to do'], 400);
if ($act === 'candidates') {   // unmatched rows on the other side that could be this fill's pair: within 7 days, closest litres first
    try {
        $ro = get_pdo(); $it = $items[0]; $t = (int)($it['t'] ?? 0); $d = (int)($it['d'] ?? 0); $rows = [];
        if ($t > 0) {
            $p = $ro->prepare('SELECT TransDate AS D, Litres AS L FROM dbo.vFuelYardTrans WHERE FuelYardTransID = :t'); $p->execute([':t' => $t]); $pf = $p->fetch(PDO::FETCH_ASSOC);
            if (!$pf) out(['success' => false, 'error' => 'That pump fill was not found'], 404);
            $q = $ro->prepare("SELECT TOP (15) D.id AS id, CONVERT(varchar(10), D.PurchaseDate, 120) AS day, LTRIM(RTRIM(D.VehicleNumber)) AS unit, D.Litres AS litres, D.Location AS place FROM dbo.FuelDetail D
                WHERE D.Location LIKE '*YF*%' AND NOT EXISTS (SELECT 1 FROM dbo.FuelYardCardMatch M WHERE M.FuelDetailID = D.id) AND ABS(DATEDIFF(day, D.PurchaseDate, :pd)) <= 7 ORDER BY ABS(D.Litres - :pl), ABS(DATEDIFF(day, D.PurchaseDate, :pd2))");
            $q->execute([':pd' => $pf['D'], ':pl' => (float)$pf['L'], ':pd2' => $pf['D']]); $rows = $q->fetchAll(PDO::FETCH_ASSOC); $ref = ['litres' => (float)$pf['L'], 'day' => (string)$pf['D']];
        } elseif ($d > 0) {
            $c = $ro->prepare('SELECT PurchaseDate AS D, Litres AS L FROM dbo.FuelDetail WHERE id = :d'); $c->execute([':d' => $d]); $cf = $c->fetch(PDO::FETCH_ASSOC);
            if (!$cf) out(['success' => false, 'error' => 'That card row was not found'], 404);
            $q = $ro->prepare("SELECT TOP (15) T.FuelYardTransID AS id, CONVERT(varchar(10), T.TransDate, 120) AS day, T.VehicleNumber AS unit, T.Litres AS litres, T.DriverName AS place FROM dbo.vFuelYardTrans T
                WHERE NOT EXISTS (SELECT 1 FROM dbo.FuelYardCardMatch M WHERE M.FuelYardTransID = T.FuelYardTransID) AND ABS(DATEDIFF(day, T.TransDate, :cd)) <= 7 ORDER BY ABS(T.Litres - :cl), ABS(DATEDIFF(day, T.TransDate, :cd2))");
            $q->execute([':cd' => $cf['D'], ':cl' => (float)$cf['L'], ':cd2' => $cf['D']]); $rows = $q->fetchAll(PDO::FETCH_ASSOC); $ref = ['litres' => (float)$cf['L'], 'day' => (string)$cf['D']];
        } else out(['success' => false, 'error' => 'Nothing to look up'], 400);
        out(['success' => true, 'rows' => $rows, 'ref' => $ref]);
    } catch (Throwable $e) { error_log('fuel/yard-check/confirm.php candidates: ' . $e->getMessage()); out(['success' => false, 'error' => 'Could not look up candidates'], 500); }
}
if ($act === 'link' || $act === 'unlink') {   // pair a pump fill with a card row by hand (match pass 9), or take the pair apart; then re-run the match so the page is current
    try {
        $pdo = get_pdo_fuel(); $it = $items[0]; $t = (int)($it['t'] ?? 0); $d = (int)($it['d'] ?? 0); $note = substr(trim((string)($it['n'] ?? '')), 0, 200);
        if ($act === 'link') {
            if ($t <= 0 || $d <= 0) out(['success' => false, 'error' => 'Pick both sides'], 400);
            $pdo->prepare('DELETE FROM dbo.FuelYardManualMatch WHERE FuelYardTransID = :t OR FuelDetailID = :d')->execute([':t' => $t, ':d' => $d]);
            $pdo->prepare('INSERT INTO dbo.FuelYardManualMatch (FuelYardTransID, FuelDetailID, Note, ChangedBy) VALUES (:t, :d, :n, :w)')->execute([':t' => $t, ':d' => $d, ':n' => $note !== '' ? $note : null, ':w' => $who]);
        } else {
            $pdo->prepare('DELETE FROM dbo.FuelYardManualMatch WHERE (:t > 0 AND FuelYardTransID = :t2) OR (:d > 0 AND FuelDetailID = :d2)')->execute([':t' => $t, ':t2' => $t, ':d' => $d, ':d2' => $d]);
        }
        $pdo->exec('EXEC dbo.usp_FuelYardMatch');
        foreach (['intranet_yardcheck_months.json', 'intranet_yardcheck_pool3.json'] as $cfn) @unlink(sys_get_temp_dir() . '/' . $cfn);   // the page keeps these for 5 minutes
        out(['success' => true, 'changed' => 1]);
    } catch (Throwable $e) { error_log('fuel/yard-check/confirm.php link: ' . $e->getMessage()); out(['success' => false, 'error' => 'Could not save (has sql/250 been run?)'], 500); }
}
if ($act === 'reassign' || $act === 'unassign') {
    try {
        $pdo = get_pdo_fuel(); $ro = get_pdo(); $n = 0;
        foreach ($items as $it) {
            $t = (int)($it['t'] ?? 0); if ($t <= 0) continue;
            if ($act === 'unassign') { $d = $pdo->prepare('DELETE FROM dbo.FuelYardFillUnit WHERE FuelYardTransID = :t'); $d->execute([':t' => $t]); $n++; continue; }
            $unit = strtoupper(trim((string)($it['u'] ?? ''))); $note = substr(trim((string)($it['n'] ?? '')), 0, 200);
            if ($unit === '' || !preg_match('/^[A-Z0-9][A-Z0-9 .-]{0,19}$/', $unit)) out(['success' => false, 'error' => 'Enter a unit number'], 400);
            $c = $ro->prepare('SELECT COUNT(*) FROM dbo.VehicleAssetInfo WHERE UPPER(LTRIM(RTRIM(Number))) = :u'); $c->execute([':u' => $unit]);
            if ((int)$c->fetchColumn() === 0) out(['success' => false, 'error' => 'Unit ' . $unit . ' is not on the asset list (Lists > Vehicles): add it there first'], 400);
            try { $o = $ro->prepare('SELECT OrigVehicleNumber FROM dbo.vFuelYardTrans WHERE FuelYardTransID = :t'); $o->execute([':t' => $t]); $orig = $o->fetchColumn(); }
            catch (Throwable $e0) { out(['success' => false, 'error' => 'Run sql/249 first (the pump view has no OrigVehicleNumber yet)'], 500); }
            if ($orig === false) out(['success' => false, 'error' => 'That pump fill was not found'], 404);
            $orig = trim((string)$orig);
            $pdo->prepare('DELETE FROM dbo.FuelYardFillUnit WHERE FuelYardTransID = :t')->execute([':t' => $t]);
            if (strcasecmp($orig, $unit) !== 0) { $pdo->prepare('INSERT INTO dbo.FuelYardFillUnit (FuelYardTransID, OrigUnit, ActualUnit, Note, ChangedBy) VALUES (:t, :o, :u, :n, :w)')->execute([':t' => $t, ':o' => $orig, ':u' => $unit, ':n' => $note !== '' ? $note : null, ':w' => $who]); }
            $n++;
        }
        foreach (['intranet_yardcheck_months.json', 'intranet_yardcheck_pool3.json'] as $cfn) @unlink(sys_get_temp_dir() . '/' . $cfn);
        out(['success' => true, 'changed' => $n]);
    } catch (Throwable $e) {
        error_log('fuel/yard-check/confirm.php reassign: ' . $e->getMessage());
        out(['success' => false, 'error' => 'Could not save (has sql/249 been run?)'], 500);
    }
}
try {
    $pdo = get_pdo_fuel(); $n = 0;
    $ck = $pdo->prepare('SELECT COUNT(*) FROM dbo.FuelYardConfirm WHERE FuelYardTransID = :t AND FuelDetailID = :d');
    $ins = $pdo->prepare('INSERT INTO dbo.FuelYardConfirm (FuelYardTransID, FuelDetailID, MatchStatus, ConfirmedBy, Kind) VALUES (:t, :d, :s, :w, :k)');
    $del = $pdo->prepare('DELETE FROM dbo.FuelYardConfirm WHERE FuelYardTransID = :t AND FuelDetailID = :d');
    foreach ($items as $it) {
        $t = (int)($it['t'] ?? 0); $d = (int)($it['d'] ?? 0); $s = substr(trim((string)($it['s'] ?? '')), 0, 30);
        if ($t <= 0 && $d <= 0) continue;
        if ($act === 'undo') { $del->execute([':t' => $t, ':d' => $d]); $n++; continue; }
        $ck->execute([':t' => $t, ':d' => $d]);
        if ((int)$ck->fetchColumn() === 0) { $ins->execute([':t' => $t, ':d' => $d, ':s' => $s, ':w' => $who, ':k' => $act === 'remove' ? 'Removed' : 'Confirmed']); $n++; }
    }
    foreach (['intranet_yardcheck_months.json', 'intranet_yardcheck_pool3.json'] as $cfn) @unlink(sys_get_temp_dir() . '/' . $cfn);
    out(['success' => true, 'changed' => $n]);
} catch (Throwable $e) {
    error_log('fuel/yard-check/confirm.php: ' . $e->getMessage());
    out(['success' => false, 'error' => 'Could not save (have sql/197 and sql/200 been run?)'], 500);
}
