<?php
/**
 * JSON POST endpoint for Fuel > Fraud Charges: mark fuel charges as fraud, or unmark them. Writes dbo.FuelTransactionFraud through fuel_editor (sql/276).
 * POST JSON {action: 'mark', ids: [FuelTransactionID], reason} | {action: 'unmark', ids: [FraudID]}  (up to 200). The charge is read with report_ro first.
 * Marking also marks the other rows that duplicate the charge (the daily row and the monthly row of the same purchase, linked by MatchedToID), so it can't come back
 * when a monthly file replaces the daily one. Afterwards it runs dbo.usp_FuelFraudApply (the Data side's procedure that flags the charges in the fuel tables) so the reports change at once;
 * if that fails the reports change within the hour, and the page says so.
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
$act = (string)($in['action'] ?? '');
$ids = array_values(array_unique(array_filter(array_map('intval', is_array($in['ids'] ?? null) ? array_slice($in['ids'], 0, 200) : []), function ($v) { return $v > 0; })));
if (!in_array($act, ['mark', 'unmark'], true) || !$ids) out(['success' => false, 'error' => 'Nothing to do'], 400);
try {
    $w = get_pdo_fuel();
    // The Data side flags the charges in the fuel tables with this procedure (it also runs every hour); running it now makes the reports change at once.
    $apply = function (PDO $c) { try { $c->exec('EXEC dbo.usp_FuelFraudApply'); return true; } catch (Throwable $e) { error_log('fuel/fraud/save.php apply: ' . $e->getMessage()); return false; } };
    if ($act === 'unmark') {
        $del = $w->prepare('DELETE FROM dbo.FuelTransactionFraud WHERE FraudID = :i OR LinkedToID = (SELECT FuelTransactionID FROM dbo.FuelTransactionFraud WHERE FraudID = :j)');
        foreach ($ids as $i) $del->execute([':i' => $i, ':j' => $i]);
        out(['success' => true, 'changed' => count($ids), 'applied' => $apply($w)]);
    }
    $reason = substr(trim((string)($in['reason'] ?? '')), 0, 300);
    if ($reason === '') out(['success' => false, 'error' => 'Give a reason (for example "stolen card, reported Dec 8")'], 400);
    $r = get_pdo(); $n = 0; $linked = 0;
    $get = $r->prepare('SELECT FuelTransactionID, Source, Tier, CONVERT(varchar(10), TransDate, 120) AS TransDate, CONVERT(varchar(19), TransDateTime, 120) AS TransDateTime, CardNumber, VehicleNumber, DriverName, DocumentNo, Account, ProductType, Litres, Amount, MatchedToID FROM dbo.vFuelTransaction WHERE FuelTransactionID = :i');
    $dups = $r->prepare('SELECT FuelTransactionID, Source, Tier, CONVERT(varchar(10), TransDate, 120) AS TransDate, CONVERT(varchar(19), TransDateTime, 120) AS TransDateTime, CardNumber, VehicleNumber, DriverName, DocumentNo, Account, ProductType, Litres, Amount, MatchedToID FROM dbo.vFuelTransaction WHERE (MatchedToID = :a OR FuelTransactionID = :b OR (MatchedToID IS NOT NULL AND MatchedToID = :c)) AND FuelTransactionID <> :d');
    $ck = $w->prepare('SELECT COUNT(*) FROM dbo.FuelTransactionFraud WHERE FuelTransactionID = :i');
    $ins = $w->prepare('INSERT INTO dbo.FuelTransactionFraud (FuelTransactionID, Source, Tier, TransDate, TransDateTime, CardNumber, VehicleNumber, DriverName, DocumentNo, Account, ProductType, Litres, Amount, LinkedToID, Reason, MarkedBy)
        VALUES (:id, :s, :t, :d, :dt, :c, :v, :dr, :doc, :a, :p, :l, :am, :lk, :rs, :w)');
    $put = function (array $x, $linkedTo) use ($ck, $ins, $reason, $who) {
        $ck->execute([':i' => $x['FuelTransactionID']]); if ((int)$ck->fetchColumn() > 0) return 0;
        $ins->execute([':id' => $x['FuelTransactionID'], ':s' => $x['Source'], ':t' => $x['Tier'], ':d' => $x['TransDate'], ':dt' => $x['TransDateTime'], ':c' => $x['CardNumber'], ':v' => $x['VehicleNumber'], ':dr' => $x['DriverName'],
            ':doc' => $x['DocumentNo'], ':a' => $x['Account'], ':p' => $x['ProductType'], ':l' => $x['Litres'], ':am' => $x['Amount'], ':lk' => $linkedTo, ':rs' => $reason, ':w' => $who]);
        return 1;
    };
    foreach ($ids as $id) {
        $get->execute([':i' => $id]); $x = $get->fetch(PDO::FETCH_ASSOC); if (!$x) continue;
        $n += $put($x, null);
        $m = (int)($x['MatchedToID'] ?? 0);
        $dups->execute([':a' => $id, ':b' => $m, ':c' => $m, ':d' => $id]);
        foreach ($dups->fetchAll(PDO::FETCH_ASSOC) as $d) $linked += $put($d, $id);
    }
    out(['success' => true, 'changed' => $n, 'linked' => $linked, 'applied' => $apply($w)]);
} catch (Throwable $e) {
    error_log('fuel/fraud/save.php: ' . $e->getMessage());
    out(['success' => false, 'error' => 'Could not save (has sql/276 been run?)'], 500);
}
