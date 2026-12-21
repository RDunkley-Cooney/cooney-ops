<?php
/**
 * JSON endpoint for the driver days-off calendar on the hub pages (includes/hub-calendar.php).
 * GET  ?month=YYYY-MM          -> { entries[], drivers[], reasons[] }
 * POST {action:'add', driver, emp, date, through?, reason, notes}  -> adds one row per day (through is optional, max 31 days)
 * POST {action:'delete', id}   -> removes a row
 * POST {action:'update', ids[], date, through?, reason, notes}  -> edits one leave (the rows in ids): dates added or removed, reason and notes changed (needs sql/222)
 * Reads and writes dbo.DriverDayOff through fuel_editor (sql/193). Same access as the Payroll hub.
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../includes/functions.php';
if (!user_can_see_calendar()) { http_response_code(403); header('Content-Type: application/json'); echo json_encode(['success' => false, 'error' => 'Not permitted']); exit; }
header('Content-Type: application/json');
function out(array $a, int $code = 200) { http_response_code($code); echo json_encode($a); exit; }
$u = current_user(); if (!$u) out(['success' => false, 'error' => 'Sign in again'], 401);
try {
    $pdo = get_pdo_fuel();
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $act = (string)($in['action'] ?? '');
        if ($act === 'delete') {
            $id = (int)($in['id'] ?? 0); if ($id <= 0) out(['success' => false, 'error' => 'Entry required'], 400);
            $pdo->prepare('DELETE FROM dbo.DriverDayOff WHERE DayOffID = :i')->execute([':i' => $id]);
            out(['success' => true]);
        }
        if ($act === 'update') {
            if (!(int)$pdo->query("SELECT CASE WHEN COL_LENGTH('dbo.DriverDayOff', 'ModifiedBy') IS NOT NULL THEN 1 ELSE 0 END")->fetchColumn()) out(['success' => false, 'error' => 'Editing needs sql/222 to be run first'], 500);
            $ids = array_values(array_unique(array_filter(array_map('intval', (array)($in['ids'] ?? [])), function ($x) { return $x > 0; })));
            if (!$ids || count($ids) > 62) out(['success' => false, 'error' => 'Entry required'], 400);
            $rs = trim((string)($in['reason'] ?? '')); $notes = trim((string)($in['notes'] ?? ''));
            $d1 = DateTime::createFromFormat('!Y-m-d', (string)($in['date'] ?? ''));
            $d2 = ($in['through'] ?? '') !== '' ? DateTime::createFromFormat('!Y-m-d', (string)$in['through']) : $d1;
            if (!$d1 || !$d2) out(['success' => false, 'error' => 'Enter a valid date'], 400);
            if ($d2 < $d1) out(['success' => false, 'error' => 'The through date is before the start date'], 400);
            if ($d1->diff($d2)->days > 62) out(['success' => false, 'error' => 'A leave can cover at most 63 days'], 400);
            if ($rs === '') out(['success' => false, 'error' => 'Choose a reason'], 400);
            if (mb_strlen($notes) > 200) out(['success' => false, 'error' => 'Notes can be 200 characters at most'], 400);
            $ck = $pdo->prepare('SELECT 1 FROM dbo.DayOffReason WHERE ReasonCode = :r AND Active = 1'); $ck->execute([':r' => $rs]);
            if (!$ck->fetchColumn()) out(['success' => false, 'error' => 'Unknown reason'], 400);
            $in2 = implode(',', $ids);
            $ex = $pdo->query("SELECT DayOffID, DriverName, EmpNo, CONVERT(varchar(10), DayOffDate, 23) AS dt FROM dbo.DriverDayOff WHERE DayOffID IN ($in2)")->fetchAll(PDO::FETCH_ASSOC);
            if (!$ex) out(['success' => false, 'error' => 'That leave no longer exists'], 404);
            $drv = $ex[0]['DriverName']; $emp = $ex[0]['EmpNo'];
            foreach ($ex as $r) if ($r['DriverName'] !== $drv) out(['success' => false, 'error' => 'Those entries are for different drivers'], 400);
            // a leave entered Monday to Friday only (it spans a weekend with no weekend rows) keeps skipping weekends when it is extended
            $hasWe = false; $dts = []; foreach ($ex as $r) { $dts[] = $r['dt']; if (in_array((int)date('w', strtotime($r['dt'])), [0, 6], true)) $hasWe = true; }
            sort($dts); $skipWe = !$hasWe && count($dts) > 1 && (strtotime(end($dts)) - strtotime($dts[0])) / 86400 >= (count($dts) - 1) + 1;
            $want = []; for ($d = clone $d1; $d <= $d2; $d->modify('+1 day')) { if ($skipWe && in_array((int)$d->format('w'), [0, 6], true)) continue; $want[$d->format('Y-m-d')] = true; }
            $by = (string)($u['DisplayName'] ?: $u['Username']);
            $pdo->beginTransaction();
            $keep = []; $removed = 0; $changed = 0; $added = 0; $skipped = 0;
            $del = $pdo->prepare('DELETE FROM dbo.DriverDayOff WHERE DayOffID = :i');
            $upd = $pdo->prepare('UPDATE dbo.DriverDayOff SET ReasonCode = :r, Notes = :n, ModifiedBy = :u, ModifiedAt = GETDATE() WHERE DayOffID = :i AND (ReasonCode <> :r2 OR ISNULL(Notes, \'\') <> :n2)');
            foreach ($ex as $r) {
                if (!isset($want[$r['dt']])) { $del->execute([':i' => $r['DayOffID']]); $removed++; continue; }
                $keep[$r['dt']] = true;
                $upd->execute([':r' => $rs, ':n' => $notes === '' ? null : $notes, ':u' => $by, ':i' => $r['DayOffID'], ':r2' => $rs, ':n2' => $notes]); $changed += $upd->rowCount();
            }
            $has = $pdo->prepare('SELECT COUNT(*) FROM dbo.DriverDayOff WHERE DriverName = :d AND DayOffDate = :dt');
            $ins = $pdo->prepare('INSERT INTO dbo.DriverDayOff (EmpNo, DriverName, DayOffDate, ReasonCode, Notes, EnteredBy) VALUES (:e, :d, :dt, :r, :n, :u)');
            foreach (array_keys($want) as $dt) {
                if (isset($keep[$dt])) continue;
                $has->execute([':d' => $drv, ':dt' => $dt]); if ((int)$has->fetchColumn() > 0) { $skipped++; continue; }
                $ins->execute([':e' => $emp, ':d' => $drv, ':dt' => $dt, ':r' => $rs, ':n' => $notes === '' ? null : $notes, ':u' => $by]); $added++;
            }
            $pdo->commit();
            out(['success' => true, 'added' => $added, 'removed' => $removed, 'changed' => $changed, 'skipped' => $skipped]);
        }
        if ($act !== 'add') out(['success' => false, 'error' => 'Unknown action'], 400);
        $drv = trim((string)($in['driver'] ?? '')); $emp = trim((string)($in['emp'] ?? '')); $rs = trim((string)($in['reason'] ?? '')); $notes = trim((string)($in['notes'] ?? ''));
        $d1 = DateTime::createFromFormat('!Y-m-d', (string)($in['date'] ?? ''));
        $d2 = ($in['through'] ?? '') !== '' ? DateTime::createFromFormat('!Y-m-d', (string)$in['through']) : $d1;
        if ($drv === '' || mb_strlen($drv) > 100) out(['success' => false, 'error' => 'Choose a driver'], 400);
        if (!$d1 || !$d2) out(['success' => false, 'error' => 'Enter a valid date'], 400);
        if ($d2 < $d1) out(['success' => false, 'error' => 'The through date is before the start date'], 400);
        if ($d1->diff($d2)->days > 30) out(['success' => false, 'error' => 'A single entry can cover at most 31 days'], 400);
        if ($rs === '') out(['success' => false, 'error' => 'Choose a reason'], 400);
        if (mb_strlen($notes) > 200) out(['success' => false, 'error' => 'Notes can be 200 characters at most'], 400);
        $ck = $pdo->prepare('SELECT 1 FROM dbo.DayOffReason WHERE ReasonCode = :r AND Active = 1'); $ck->execute([':r' => $rs]);
        if (!$ck->fetchColumn()) out(['success' => false, 'error' => 'Unknown reason'], 400);
        $has = $pdo->prepare('SELECT COUNT(*) FROM dbo.DriverDayOff WHERE DriverName = :d AND DayOffDate = :dt');
        $ins = $pdo->prepare('INSERT INTO dbo.DriverDayOff (EmpNo, DriverName, DayOffDate, ReasonCode, Notes, EnteredBy) VALUES (:e, :d, :dt, :r, :n, :u)');
        $added = 0; $skipped = 0;
        for ($d = clone $d1; $d <= $d2; $d->modify('+1 day')) {
            $dt = $d->format('Y-m-d');
            $has->execute([':d' => $drv, ':dt' => $dt]);
            if ((int)$has->fetchColumn() > 0) { $skipped++; continue; }
            $ins->execute([':e' => $emp === '' ? null : $emp, ':d' => $drv, ':dt' => $dt, ':r' => $rs, ':n' => $notes === '' ? null : $notes, ':u' => (string)($u['DisplayName'] ?: $u['Username'])]);
            $added++;
        }
        out(['success' => true, 'added' => $added, 'skipped' => $skipped]);
    }
    $m = (string)($_GET['month'] ?? date('Y-m'));
    $first = DateTime::createFromFormat('!Y-m-d', $m . '-01'); if (!$first) $first = new DateTime('first day of this month');
    $last = (clone $first)->modify('last day of this month');
    $hasMod = false; try { $hasMod = (bool)$pdo->query("SELECT CASE WHEN COL_LENGTH('dbo.DriverDayOff', 'ModifiedBy') IS NOT NULL THEN 1 ELSE 0 END")->fetchColumn(); } catch (Throwable $e) { }
    $st = $pdo->prepare('SELECT d.DayOffID AS id, CONVERT(varchar(10), d.DayOffDate, 23) AS date, d.DriverName AS driver, d.EmpNo AS emp, d.ReasonCode AS reason, r.Description AS rdesc, d.Notes AS notes, d.EnteredBy AS enteredBy, CONVERT(varchar(19), d.EnteredAt, 120) AS enteredAt'
        . ($hasMod ? ', d.ModifiedBy AS modBy, CONVERT(varchar(19), d.ModifiedAt, 120) AS modAt' : '') . '
        FROM dbo.DriverDayOff d LEFT JOIN dbo.DayOffReason r ON r.ReasonCode = d.ReasonCode
        WHERE d.DayOffDate BETWEEN :a AND :b ORDER BY d.DayOffDate, d.DriverName');
    $st->execute([':a' => $first->format('Y-m-d'), ':b' => $last->format('Y-m-d')]);
    $entries = $st->fetchAll(PDO::FETCH_ASSOC);
    $drivers = [];
    foreach ($pdo->query("SELECT LTRIM(RTRIM(Driver)) AS n, MIN(LTRIM(RTRIM(CAST([Emp #] AS varchar(20))))) AS e FROM dbo.DriverAssetInfo
        WHERE LeaveReason IS NULL AND ISNULL(LTRIM(RTRIM(Driver)), '') <> '' GROUP BY LTRIM(RTRIM(Driver)) ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC) as $r) $drivers[] = ['n' => $r['n'], 'e' => $r['e']];
    $reasons = $pdo->query('SELECT ReasonCode AS code, Description AS descr FROM dbo.DayOffReason WHERE Active = 1 ORDER BY SortOrder, ReasonCode')->fetchAll(PDO::FETCH_ASSOC);
    out(['success' => true, 'month' => $first->format('Y-m'), 'entries' => $entries, 'drivers' => $drivers, 'reasons' => $reasons]);
} catch (Throwable $e) {
    error_log('days-off/api.php: ' . $e->getMessage());
    out(['success' => false, 'error' => 'Could not load or save (has sql/193 been run?)'], 500);
}
