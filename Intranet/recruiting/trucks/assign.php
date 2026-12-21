<?php
// JSON POST endpoint for Recruiting > Trucks and drivers "Plan moves" > Apply.
// moves = JSON list of {emp, from, to}: sets DriverAssetInfo.Truck from `from` to `to` ('' = no truck). A move is skipped (reported back) when the
// driver's truck on file is no longer `from`, so someone else's change is never overwritten. Written through get_pdo_fuel() like lists/driver-assets/save.php,
// and only for people who may edit the Drivers list (page key it-drivers). plan_save / plan_delete keep named plans in dbo.TruckPlan (sql/186).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('recruiting-trucks');
header('Content-Type: application/json');
function respond(bool $ok, string $err = '', array $extra = []) { echo json_encode($ok ? (['success' => true] + $extra) : ['success' => false, 'error' => $err]); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); respond(false, 'POST required'); }
$action = trim((string)($_POST['action'] ?? 'apply'));
$me = function_exists('current_user') ? current_user() : null; $by = $me ? (string)($me['Username'] ?? '') : '';
if ($action === 'plan_save' || $action === 'plan_delete') {   // saved plans (sql/186): anyone who can use this page
    try {
        $pdo = get_pdo_fuel(); $id = (int)($_POST['id'] ?? 0);
        if ($action === 'plan_delete') { $pdo->prepare("DELETE FROM dbo.TruckPlan WHERE PlanID = :i")->execute([':i' => $id]); respond(true); }
        $name = trim((string)($_POST['name'] ?? '')); $mv = (string)($_POST['moves'] ?? '');
        $arr = json_decode($mv, true);
        if ($name === '' || mb_strlen($name) > 100) { http_response_code(400); respond(false, 'a plan name (100 characters or fewer) is required'); }
        if (!is_array($arr) || count($arr) > 400) { http_response_code(400); respond(false, 'no moves to save'); }
        if ($id > 0) { $st = $pdo->prepare("UPDATE dbo.TruckPlan SET Name = :n, Moves = :m, UpdatedBy = :b, UpdatedAt = SYSDATETIME() WHERE PlanID = :i"); $st->execute([':n' => $name, ':m' => $mv, ':b' => $by, ':i' => $id]); respond(true, '', ['id' => $id]); }
        $st = $pdo->prepare("INSERT INTO dbo.TruckPlan (Name, Moves, CreatedBy) OUTPUT INSERTED.PlanID VALUES (:n, :m, :b)"); $st->execute([':n' => $name, ':m' => $mv, ':b' => $by]);
        respond(true, '', ['id' => (int)$st->fetchColumn()]);
    } catch (Throwable $e) {
        error_log('recruiting/trucks/assign.php plan: ' . $e->getMessage());
        http_response_code(500); respond(false, strpos($e->getMessage(), 'TruckPlan') !== false ? 'saved plans are not set up yet (run sql/186)' : 'database error');
    }
}
if (!user_can_access_page('it-drivers')) { http_response_code(403); respond(false, 'only Drivers list editors can apply changes'); }
$moves = json_decode((string)($_POST['moves'] ?? ''), true);
if (!is_array($moves) || count($moves) > 300 || (!$moves && !trim((string)($_POST['spares'] ?? '')))) { http_response_code(400); respond(false, 'no moves, or more than 300 at once'); }
try {
    $valid = [];
    foreach (get_pdo()->query("SELECT UPPER(LTRIM(RTRIM(Number))) AS N FROM dbo.VehicleAssetInfo")->fetchAll(PDO::FETCH_COLUMN) as $n) $valid[$n] = 1;
    $pdo = get_pdo_fuel(); $done = 0; $skipped = [];
    $pdo->beginTransaction();
    $up = $pdo->prepare("UPDATE dbo.DriverAssetInfo SET [Truck] = :t, [UpdatedBy] = :by, [UpdatedAt] = SYSDATETIME() WHERE [Emp #] = :e AND UPPER(LTRIM(RTRIM(ISNULL([Truck], '')))) = :f");
    foreach ($moves as $m) {
        $e = trim((string)($m['emp'] ?? '')); $f = strtoupper(trim((string)($m['from'] ?? ''))); $t = strtoupper(trim((string)($m['to'] ?? '')));
        if ($e === '' || strlen($e) > 10 || strlen($t) > 10 || ($t !== '' && !isset($valid[$t]))) { $skipped[] = $e . ' (not a valid truck)'; continue; }
        $up->execute([':t' => $t === '' ? null : $t, ':by' => $by, ':e' => $e, ':f' => $f]);
        if ($up->rowCount() > 0) $done++; else $skipped[] = $e . ' (changed by someone else, or not found)';
    }
    $doms = ['Belleville', 'Brantford', 'Kingston', 'Montreal', 'Napanee', 'Ottawa', 'Prescott', 'Toronto'];   // truck status moves: a truck made a Spare (at a terminal), moved to another terminal, or put back to Active
    $spares = json_decode((string)($_POST['spares'] ?? ''), true); $sdone = 0;
    if (is_array($spares) && $spares) {
        $us = $pdo->prepare("UPDATE dbo.VehicleAssetInfo SET Status = :s, Active = CASE WHEN :pk = 1 THEN 0 ELSE Active END, Domicile = CASE WHEN :sp = 1 THEN :d ELSE Domicile END WHERE UPPER(LTRIM(RTRIM(Number))) = :n AND (CASE WHEN Status = 'Spare' THEN 1 ELSE 0 END) = :fsp AND (:fsp2 = 0 OR ISNULL(LTRIM(RTRIM(Domicile)), '') = :fd)");
        foreach (array_slice($spares, 0, 100) as $m) {
            $n = strtoupper(trim((string)($m['truck'] ?? ''))); $tsp = !empty($m['tsp']) ? 1 : 0; $tpk = !empty($m['tpk']) ? 1 : 0; if ($tpk) $tsp = 0; $fsp = !empty($m['fsp']) ? 1 : 0; $t = '';
            foreach ($doms as $dd) if (strcasecmp($dd, trim((string)($m['td'] ?? ''))) === 0) $t = $dd;
            if ($n === '' || !isset($valid[$n]) || ($tsp && $t === '')) { $skipped[] = 'truck ' . $n . ' (not a valid truck or terminal)'; continue; }
            $us->execute([':s' => $tpk ? 'Parked' : ($tsp ? 'Spare' : 'Active'), ':pk' => $tpk, ':sp' => $tsp, ':d' => $t, ':n' => $n, ':fsp' => $fsp, ':fsp2' => $fsp, ':fd' => trim((string)($m['fd'] ?? ''))]);
            if ($us->rowCount() > 0) $sdone++; else $skipped[] = 'truck ' . $n . ' (changed by someone else)';
        }
    }
    $done += $sdone;
    $pdo->commit();
    error_log('recruiting/trucks/assign.php: ' . $done . ' truck move(s) by ' . $by);
    respond(true, '', ['done' => $done, 'skipped' => $skipped]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('recruiting/trucks/assign.php: ' . $e->getMessage());
    http_response_code(500); respond(false, 'database error');
}
