<?php
// JSON POST endpoint for Broker Pay Fuel Check: merge a pay-sheet fuel purchase with a fuel record by hand (a keying error in payroll), or unmerge it.
// POST: action = merge | unmerge | accept | unaccept | noteonly | unnote | moveunit | unmoveunit, fuel_id = dbo.BrokerPayFuel.FuelID, rec_id = dbo.FuelDetail.id (merge only), note = optional (200 characters).
// Moving a fuel record to another unit (company trucks included) goes through dbo.usp_FuelTransactionUnitSet, which keeps the change through every refresh; a record with no FuelTransactionID, and "Hide", still use dbo.BrokerFuelUnitMove (sql/279).
// Both rows are read again here (report_ro) and must belong to the same unit; the merge is written through get_pdo_fuel() (fuel_editor, granted by sql/99).
define('API_ENDPOINT', true);
require __DIR__ . '/../includes/functions.php';
require_page_access_json('fuel-broker-pay-fuel');
header('Content-Type: application/json');
function bad(string $m, int $code = 400) { http_response_code($code); echo json_encode(['success' => false, 'error' => $m]); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$action = (string)($_POST['action'] ?? ''); $fid = (int)($_POST['fuel_id'] ?? 0); $rid = (int)($_POST['rec_id'] ?? 0); $note = trim((string)($_POST['note'] ?? ''));
$moveAct = in_array($action, ['moveunit', 'unmoveunit', 'units'], true);   // move fuel records to another unit: rec_ids = comma list of dbo.FuelDetail.id, to_unit (moveunit), written to dbo.BrokerFuelUnitMove (sql/279)
if (!$moveAct && (!in_array($action, ['merge', 'unmerge', 'accept', 'unaccept', 'noteonly', 'unnote'], true) || $fid < 1)) bad('fuel_id and action are required');
if ($moveAct && $action !== 'units') {   // ids as the Broker Pay Fuel Check shows them: FuelDetail.id, or minus the FuelTransactionID for a card purchase with no FuelDetail row
    $recIds = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_POST['rec_ids'] ?? ''))), fn($v) => $v !== 0)));
    if (!$recIds) bad('Pick at least one fuel record');
    if (count($recIds) > 200) bad('Pick 200 fuel records or fewer at a time');
    $toUnit = trim((string)($_POST['to_unit'] ?? ''));
    $fromUnit = strtoupper(trim((string)($_POST['from_unit'] ?? '')));   // the unit whose page the purchase was ticked on (the same purchase can also have a row on another unit)
    $hide = ($toUnit === 'NONE');   // not this unit's fuel at all (a leftover duplicate): it leaves the unit and shows nowhere
    if ($action === 'moveunit' && !$hide && !preg_match('/^[A-Za-z0-9][A-Za-z0-9 \-]{0,29}$/', $toUnit)) bad('Enter the unit to move them to (letters and numbers, up to 30 characters)');
}
if ($action === 'merge' && $rid < 1) bad('rec_id is required');
if (mb_strlen($note) > 200) bad('The note must be 200 characters or fewer');
$user = current_user(); if (!$user) bad('Sign in again', 401);
$who = trim((string)($user['DisplayName'] ?? '')) !== '' ? trim((string)$user['DisplayName']) : trim((string)$user['Username']);
$bare = function (string $u) { $u = trim($u); return strtoupper(substr($u, -1)) === 'T' ? substr($u, 0, -1) : $u; };
try {
    $pdo = get_pdo_fuel();
    $tidOf = function (array $ids): array {   // the FuelTransactionID (as vFuelTransaction lists it) behind each id the page shows (FuelDetail.id, or minus the FuelTransactionID); a record with no such ID is left out and uses the older move
        $cand = []; $pos = []; foreach ($ids as $i) { if ($i < 0) $cand[$i][] = -$i; else $pos[] = $i; }
        if ($pos) { try { $ph = implode(',', array_fill(0, count($pos), '?')); $q = get_pdo()->prepare("SELECT DISTINCT COALESCE(p.FuelDetailID, -p.FuelTransactionID) AS id, p.FuelTransactionID AS tid FROM dbo.vFuelPurchaseAll p WHERE COALESCE(p.FuelDetailID, -p.FuelTransactionID) IN ($ph) AND p.FuelTransactionID IS NOT NULL"); $q->execute($pos);
            foreach ($q->fetchAll() as $r) $cand[(int)$r['id']][] = (int)$r['tid']; } catch (Throwable $e) { /* no transaction ids: the older move is used */ } }
        $all = []; foreach ($cand as $c) foreach ($c as $t) $all[$t] = true;
        $known = null;   // only an ID that vFuelTransaction lists is one the procedure knows ("No fuel transaction with that ID" otherwise)
        if ($all) { try { $ph = implode(',', array_fill(0, count($all), '?')); $q = get_pdo()->prepare("SELECT FuelTransactionID FROM dbo.vFuelTransaction WHERE FuelTransactionID IN ($ph)"); $q->execute(array_keys($all)); $known = []; foreach ($q->fetchAll() as $r) $known[(int)$r['FuelTransactionID']] = true; } catch (Throwable $e) { $known = null; } }
        $out = [];
        foreach ($cand as $id => $list) foreach ($list as $t) if ($known === null || isset($known[$t])) { $out[$id] = $t; break; }
        return $out;
    };
    $setUnit = function (int $tid, ?string $truck, string $reason) use ($pdo, $who) {   // dbo.usp_FuelTransactionUnitSet: a NULL truck takes the fix off
        static $set = false; if (!$set) { $pdo->exec('SET ANSI_NULLS ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET CONCAT_NULL_YIELDS_NULL ON; SET QUOTED_IDENTIFIER ON; SET ARITHABORT ON'); $set = true; }   // the fuel tables carry an indexed view / filtered index, and this connection has these off
        $q = $pdo->prepare("EXEC dbo.usp_FuelTransactionUnitSet @FuelTransactionID = :t, @VehicleNumber = :v, @Reason = :r, @By = :b");
        $q->bindValue(':t', $tid, PDO::PARAM_INT); $q->bindValue(':v', $truck === null ? null : mb_substr($truck, 0, 20), $truck === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $q->bindValue(':r', $reason === '' ? null : mb_substr($reason, 0, 200), $reason === '' ? PDO::PARAM_NULL : PDO::PARAM_STR); $q->bindValue(':b', mb_substr($who, 0, 50));
        try { $q->execute(); try { do { try { $q->fetchAll(); } catch (Throwable $e) { } } while ($q->nextRowset()); } catch (Throwable $e) { } $q->closeCursor(); }
        catch (Throwable $e) {   // say what the database said (its own message, not the statement), so a refused or missing procedure can be fixed
            error_log('fuel/match-save.php usp_FuelTransactionUnitSet ' . $tid . ': ' . $e->getMessage());
            $m = $e->getMessage(); if (preg_match('/General error: \d+ (.*?) \[\d+\]/s', $m, $x)) $m = $x[1]; elseif (preg_match('/\]:?\s*(.*)$/s', $m, $x)) $m = $x[1];
            throw new RuntimeException('FIXMSG:' . mb_substr(trim(preg_replace('/\s+/', ' ', $m)), 0, 220) . ' (FuelTransactionID sent: ' . $tid . ', unit: ' . ($truck === null ? 'none' : $truck) . ')');
        }
    };
    if ($action === 'unmoveunit') {   // put the purchases back on the unit they were bought on
        $tid = $tidOf($recIds); $has = $pdo->prepare("SELECT COUNT(*) FROM dbo.BrokerFuelUnitMove WHERE RecID = :r"); $d = $pdo->prepare("DELETE FROM dbo.BrokerFuelUnitMove WHERE RecID = :r");
        foreach ($recIds as $r) {
            $has->bindValue(':r', $r, PDO::PARAM_INT); $has->execute(); $legacy = (int)$has->fetchColumn() > 0;
            if ($legacy) { $d->bindValue(':r', $r, PDO::PARAM_INT); $d->execute(); }
            elseif (isset($tid[$r])) $setUnit($tid[$r], null, '');
        }
        echo json_encode(['success' => true]); exit;
    }
    $unitList = function () {   // the units that exist: the broker pay sheets' units and the vehicle assets (tractors, broker and company owned)
        $ro = get_pdo(); $u = [];
        foreach ($ro->query("SELECT DISTINCT LTRIM(RTRIM(Unit)) AS U FROM dbo.BrokerPaySettlement WHERE Unit IS NOT NULL AND LTRIM(RTRIM(Unit)) <> ''")->fetchAll() as $r) $u[strtoupper(trim((string)$r['U']))] = true;
        try { foreach ($ro->query("SELECT CAST(Number AS varchar(20)) AS U FROM dbo.VehicleAssetInfo WHERE Owned IN ('Broker', 'Company') AND Number IS NOT NULL")->fetchAll() as $r) { $x = strtoupper(trim((string)$r['U'])); if ($x !== '') $u[$x] = true; } } catch (Throwable $e) { /* the pay sheets' units are enough */ }
        $k = array_map('strval', array_keys($u)); natsort($k); return array_values($k);   // numeric unit numbers come back from array_keys as ints
    };
    if ($action === 'units') { echo json_encode(['success' => true, 'units' => $unitList()]); exit; }
    if ($action === 'moveunit') {
        $ro = get_pdo(); $ph = implode(',', array_fill(0, count($recIds), '?'));
        if (!$hide && !in_array(strtoupper($toUnit), $unitList(), true)) bad('Unit ' . $toUnit . ' was not found. Pick one from the list');
        try { $q = $ro->prepare("SELECT COALESCE(p.FuelDetailID, -p.FuelTransactionID) AS id, UPPER(LTRIM(RTRIM(p.UnitNumber))) AS U FROM dbo.vFuelPurchaseAll p WHERE COALESCE(p.FuelDetailID, -p.FuelTransactionID) IN ($ph)"); $q->execute($recIds); }
        catch (Throwable $e) { $q = $ro->prepare("SELECT id, UPPER(LTRIM(RTRIM(VehicleNumber))) AS U FROM dbo.FuelDetail WHERE id IN ($ph)"); $q->execute($recIds); }
        $all = []; foreach ($q->fetchAll() as $row) $all[(int)$row['id']][] = strtoupper(trim((string)$row['U']));   // a purchase can have rows on two units when the fuel tax import relocated it
        $own = [];
        foreach ($recIds as $r) {
            if (empty($all[$r])) bad('One of those fuel records was not found', 404);
            $others = array_values(array_filter($all[$r], fn($x) => $x !== strtoupper($toUnit)));
            if ($fromUnit !== '' && strcasecmp($fromUnit, $toUnit) === 0) bad('Those fuel records are already on unit ' . $toUnit . ' on this page');
            if (!$others && !$hide) bad('One of those fuel records was already bought on unit ' . $toUnit);
            $own[$r] = ($fromUnit !== '' && in_array($fromUnit, $all[$r], true)) ? $fromUnit : ($others ? $others[0] : $all[$r][0]);
        }
        $tid = $hide ? [] : $tidOf($recIds); $del = $pdo->prepare("DELETE FROM dbo.BrokerFuelUnitMove WHERE RecID = :r");
        $u = $pdo->prepare("IF EXISTS (SELECT 1 FROM dbo.BrokerFuelUnitMove WHERE RecID = :e) UPDATE dbo.BrokerFuelUnitMove SET ToUnit = :t1, Note = :n1, MovedBy = :w1, MovedAt = GETDATE() WHERE RecID = :r1
                           ELSE INSERT INTO dbo.BrokerFuelUnitMove (RecID, FromUnit, ToUnit, Note, MovedBy) VALUES (:r2, :f, :t2, :n2, :w2)");
        foreach ($recIds as $r) {
            if (isset($tid[$r])) {   // the unit goes on the fuel record itself, so it holds through every refresh and works for company trucks too
                $setUnit($tid[$r], strtoupper($toUnit), $note === '' ? 'Moved on the Broker Pay Fuel Check' : $note);
                $del->bindValue(':r', $r, PDO::PARAM_INT); $del->execute();   // an earlier move of this record on this page would otherwise move it twice
                continue;
            }
            foreach ([':e', ':r1', ':r2'] as $k) $u->bindValue($k, $r, PDO::PARAM_INT);
            $u->bindValue(':f', $own[$r]); $u->bindValue(':t1', strtoupper($toUnit)); $u->bindValue(':t2', strtoupper($toUnit)); $u->bindValue(':w1', $who); $u->bindValue(':w2', $who);
            foreach ([':n1', ':n2'] as $k) $u->bindValue($k, $note === '' ? null : $note, $note === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $u->execute();
        }
        echo json_encode(['success' => true, 'moved' => count($recIds)]); exit;
    }
    if ($action === 'unnote') {   // count a line marked "note only" again
        $d = $pdo->prepare("DELETE FROM dbo.BrokerPayFuelNote WHERE FuelID = :f"); $d->execute([':f' => $fid]);
        echo json_encode(['success' => true]); exit;
    }
    if ($action === 'noteonly') {   // a pay-sheet fuel line that carried no deduction (a reminder to take it next pay): left out of the totals and the checks (sql/236)
        $ro = get_pdo(); $c = $ro->prepare("SELECT COUNT(*) FROM dbo.BrokerPayFuel WHERE FuelID = :f"); $c->execute([':f' => $fid]);
        if (!(int)$c->fetchColumn()) bad('That pay-sheet purchase was not found', 404);
        $i = $pdo->prepare("IF NOT EXISTS (SELECT 1 FROM dbo.BrokerPayFuelNote WHERE FuelID = :f1) INSERT INTO dbo.BrokerPayFuelNote (FuelID, Note, CreatedBy) VALUES (:f2, :n, :w)");
        $i->bindValue(':f1', $fid, PDO::PARAM_INT); $i->bindValue(':f2', $fid, PDO::PARAM_INT);
        $i->bindValue(':n', $note === '' ? null : $note, $note === '' ? PDO::PARAM_NULL : PDO::PARAM_STR); $i->bindValue(':w', $who); $i->execute();
        echo json_encode(['success' => true]); exit;
    }
    if ($action === 'unaccept') {
        $d = $pdo->prepare("DELETE FROM dbo.BrokerPayFuelAccept WHERE FuelID = :f"); $d->execute([':f' => $fid]);
        echo json_encode(['success' => true]); exit;
    }
    if ($action === 'accept') {   // a purchase charged on a pay from another pay period, and that was correct: its fuel record then counts toward this pay's totals (sql/108)
        $ro = get_pdo(); $c = $ro->prepare("SELECT COUNT(*) FROM dbo.BrokerPayFuel WHERE FuelID = :f"); $c->execute([':f' => $fid]);
        if (!(int)$c->fetchColumn()) bad('That pay-sheet purchase was not found', 404);
        $i = $pdo->prepare("IF NOT EXISTS (SELECT 1 FROM dbo.BrokerPayFuelAccept WHERE FuelID = :f1) INSERT INTO dbo.BrokerPayFuelAccept (FuelID, Note, ConfirmedBy) VALUES (:f2, :n, :w)");
        $i->bindValue(':f1', $fid, PDO::PARAM_INT); $i->bindValue(':f2', $fid, PDO::PARAM_INT);
        $i->bindValue(':n', $note === '' ? null : $note, $note === '' ? PDO::PARAM_NULL : PDO::PARAM_STR); $i->bindValue(':w', $who); $i->execute();
        echo json_encode(['success' => true]); exit;
    }
    if ($action === 'unmerge') {
        $d = $pdo->prepare("DELETE FROM dbo.BrokerPayFuelMatch WHERE FuelID = :f"); $d->execute([':f' => $fid]);
        echo json_encode(['success' => true]); exit;
    }
    $ro = get_pdo();
    $a = $ro->prepare("SELECT LTRIM(RTRIM(s.Unit)) AS Unit FROM dbo.BrokerPayFuel f JOIN dbo.BrokerPaySettlement s ON s.SettlementID = f.SettlementID WHERE f.FuelID = :f");
    $a->execute([':f' => $fid]); $su = $a->fetchColumn();
    $b = $ro->prepare("SELECT LTRIM(RTRIM(VehicleNumber)) FROM dbo.FuelDetail WHERE id = :r");
    $b->execute([':r' => $rid]); $ru = $b->fetchColumn();
    if ($su === false || $ru === false) bad('That purchase or fuel record was not found', 404);
    if ($bare((string)$su) !== $bare((string)$ru)) bad('The pay-sheet purchase and the fuel record are for different units');
    $i = $pdo->prepare("INSERT INTO dbo.BrokerPayFuelMatch (FuelID, FuelDetailID, Unit, Note, CreatedBy) VALUES (:f, :r, :u, :n, :w)");
    $i->bindValue(':f', $fid, PDO::PARAM_INT); $i->bindValue(':r', $rid, PDO::PARAM_INT); $i->bindValue(':u', $bare((string)$su));
    $i->bindValue(':n', $note === '' ? null : $note, $note === '' ? PDO::PARAM_NULL : PDO::PARAM_STR); $i->bindValue(':w', $who);
    $i->execute();
    echo json_encode(['success' => true]);
} catch (Throwable $e) {
    error_log('fuel/match-save.php: ' . $e->getMessage());
    if ($e instanceof RuntimeException && strpos($e->getMessage(), 'FIXMSG:') === 0) bad('The unit could not be changed. The database said: ' . substr($e->getMessage(), 7), 500);
    $m = safe_err($e);
    bad(stripos($m, 'UX_BrokerPayFuelMatch') !== false || stripos($m, 'duplicate') !== false ? 'One of those is already merged with something else' : 'database error (has sql/99 / sql/108 / sql/236 / sql/279 been run, and does fuel_editor have EXECUTE on usp_FuelTransactionUnitSet?)', 500);
}
