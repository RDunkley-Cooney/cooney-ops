<?php
// HTML fragment for one billed shift's GPS records, opened as a layer under the shift row on Service Driver Invoices (?shift=<ShiftID>).
// Read only (report_ro). The full page with the route map is gps.php.
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
if (!user_can_access_page('utilization-service-revenue')) require_page_access_json('utilization-service-invoices');   // also used by the utilization-service-revenue page
require __DIR__ . '/lib.php';
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
$sid = (int)($_GET['shift'] ?? 0);
try {
    $pdo = get_pdo();
    $st = $pdo->prepare("SELECT CONVERT(varchar(10), WorkDate, 23) AS WorkDate FROM dbo.ServiceDriverShift WHERE ShiftID = :s");
    $st->execute([':s' => $sid]);
    $wd = (string)$st->fetchColumn();
    $q1 = "SELECT Seq, CONVERT(varchar(19), [GPS Time], 120) AS T, [Period] AS Period, [Vehicle] AS Veh, [GPS Speed] AS Spd, [ECM Speed] AS Ecm, [Moving] AS Mv,
                                Ignition AS Ign, Location AS Loc, [Minutes Since Previous] AS Gap, Latitude AS Lat, Longitude AS Lon";
    $q2 = " FROM dbo.vServiceDriverShiftGPS WHERE ShiftID = :s ORDER BY [GPS Time]";
    try { $st = $pdo->prepare($q1 . ", [Source] AS Src, [Trailer] AS Trl, [Duty Status] AS Duty" . $q2); $st->execute([':s' => $sid]); }   // Source / Trailer / Duty Status: added 2026-11-04
    catch (Throwable $e0) { $st = $pdo->prepare($q1 . $q2); $st->execute([':s' => $sid]); }
    $pts = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('payables/service-drivers/gps-rows.php: ' . $e->getMessage());
    echo '<p class="empty">The GPS detail could not be read (has dbo.vServiceDriverShiftGPS been created and SELECT granted to report_ro?)<br><small>' . h(safe_err($e)) . '</small></p>';
    exit;
}
if (!$pts) { echo '<p class="empty" style="margin:6px 0">No PeopleNet records for this driver in the shift\'s window (3 hours either side of the billed hours). Check the PeopleNet ID on the Service Driver ID Map.</p>'; exit; }
// Billed vs orders vs GPS on one time axis (from the saved shift check; the live view if it is not set up)
$tl = null;
try {
    $cols = "CONVERT(varchar(19), [Shift Start], 120) AS BS, CONVERT(varchar(19), [Shift End], 120) AS BE, CONVERT(varchar(19), [First Stop], 120) AS OS, CONVERT(varchar(19), [Last Stop], 120) AS OE,
             CONVERT(varchar(19), [GPS First], 120) AS GS, CONVERT(varchar(19), [GPS Last], 120) AS GE, CONVERT(varchar(19), [First Moving], 120) AS MS, CONVERT(varchar(19), [Last Moving], 120) AS ME, [TMW Driver ID] AS Tmw, [PNet Driver ID] AS Pnet, Hours, [GPS Hours] AS GH, [Driving Span Hours] AS DH, [Stops In Shift] AS SI";
    try { $q = $pdo->prepare("SELECT $cols FROM dbo.ServiceDriverShiftCheckSnap WHERE ShiftID = :s"); $q->execute([':s' => $sid]); $tl = $q->fetch(PDO::FETCH_ASSOC) ?: null; }
    catch (Throwable $e3) { $q = $pdo->prepare("SELECT $cols FROM dbo.vServiceDriverShiftCheck WHERE ShiftID = :s"); $q->execute([':s' => $sid]); $tl = $q->fetch(PDO::FETCH_ASSOC) ?: null; }
} catch (Throwable $e4) { $tl = null; }
// TMW legs for this driver around the shift (dbo.OrderLegs, sql/93): loaded and empty, so moves with no order show too
$legs = []; $legErr = false;
if ($tl && sg_tsx($tl['BS']) !== null && trim((string)($tl['Tmw'] ?? '')) !== '') {
    try {
        $q = $pdo->prepare("SELECT [Leg Number] AS Leg, [Order Number] AS Ord, [Leg Type] AS LType, [Status] AS St, CONVERT(varchar(19), [Leg Start], 120) AS LS, CONVERT(varchar(19), [Leg End], 120) AS LE,
                                   Tractor AS Tr, [Trailer] AS Trl, [Start Company] AS FromCo, [Start Province] AS FromPr, [End Company] AS ToCo, [End Province] AS ToPr, [Stops] AS Stp,
                                   [Loaded Miles] AS LM, [Empty Miles] AS EM, [Total Miles] AS TM
                            FROM dbo.OrderLegs WHERE [Status] IN ('STD','CMP') AND [Driver ID] = :d AND [Leg Start] < :we AND ISNULL([Leg End], SYSDATETIME()) > :ws ORDER BY [Leg Start]");
        $q->execute([':d' => trim((string)$tl['Tmw']), ':ws' => date('Y-m-d H:i:s', sg_tsx($tl['BS']) - 10800), ':we' => date('Y-m-d H:i:s', sg_tsx($tl['BE']) + 10800)]);
        $legs = $q->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e5) { $legErr = true; }
}
// Platform Science ELD (dbo.vPSDriverLog): On duty / Driving segments around the shift, the same ID the GPS lookup uses (PeopleNet ID, else the TMW ID)
$eld = [];
if ($tl && sg_tsx($tl['BS']) !== null) {
    $eid = trim((string)($tl['Pnet'] ?? '')) !== '' ? trim((string)$tl['Pnet']) : trim((string)($tl['Tmw'] ?? ''));
    if ($eid !== '') {
        try {
            $ws = date('Y-m-d H:i:s', strtotime((string)$tl['BS']) - 10800); $we = date('Y-m-d H:i:s', strtotime((string)$tl['BE']) + 10800);
            $q = $pdo->prepare("SELECT Status AS St, CONVERT(varchar(19), EffectiveAtLocal, 120) AS S, CONVERT(varchar(19), EndAtLocal, 120) AS E
                                FROM dbo.vPSDriverLog WHERE RecordKind = 'Status' AND Status IN ('Driving', 'On') AND DriverUsername = :d
                                  AND EffectiveAtLocal < :we AND ISNULL(EndAtLocal, :we2) > :ws ORDER BY EffectiveAtLocal");
            $q->execute([':d' => $eid, ':ws' => $ws, ':we' => $we, ':we2' => $we]);
            $eld = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e6) { $eld = []; }
    }
}
// Pre- / post-trip inspections (Platform Science, dbo.PSInspection: the same data as Maintenance > Inspections) for this driver or the vehicles in the GPS records, around the shift
$insp = []; $inspDef = []; $MOM_T = ['preTrip' => 'Pre-trip', 'interTrip' => 'Inter-trip', 'postTrip' => 'Post-trip'];
if ($tl && sg_tsx($tl['BS']) !== null) {
    try {
        $veh = []; foreach ($pts as $p) { $v = trim((string)$p['Veh']); if ($v !== '') $veh[$v] = 1; }
        $ph = []; $par = [':ws' => date('Y-m-d H:i:s', sg_tsx($tl['BS']) - 10800), ':we' => date('Y-m-d H:i:s', sg_tsx($tl['BE']) + 10800), ':u' => isset($eid) ? (string)$eid : ''];
        $k = 0; foreach (array_keys($veh) as $v) { $ph[] = ':v' . $k; $par[':v' . $k] = $v; $k++; }
        $inV = $ph ? 'LTRIM(RTRIM(i.EquipmentID)) IN (' . implode(',', $ph) . ')' : '1 = 0';
        $q = $pdo->prepare("SELECT i.InspectionID AS ID, i.EquipmentID AS Eq, i.EquipmentType AS Ty, i.InspectionMoment AS Mo, CONVERT(varchar(19), i.InspectionEndLocal, 120) AS Fin, i.DurationSeconds AS Dur,
                                   CAST(i.DriverLoggedIn AS varchar(100)) AS DL, i.IsSafe AS Safe, i.NumberOfDefects AS Nd, i.NumberOfMajorDefects AS Nm, LTRIM(RTRIM(ISNULL(i.InspectedByLastName, '') + ', ' + ISNULL(i.InspectedByFirstName, ''))) AS Who
                            FROM dbo.PSInspection i
                            WHERE i.InspectionEndLocal >= :ws AND i.InspectionEndLocal <= :we AND ISNULL(i.UnitMatch, '') <> 'Test' AND i.EquipmentID NOT IN ('Instinct', 'test')
                              AND (CAST(i.DriverLoggedIn AS varchar(100)) = :u OR $inV) ORDER BY i.InspectionEndLocal");
        $q->execute($par);
        $insp = $q->fetchAll(PDO::FETCH_ASSOC);
        $ids = array_filter(array_map('intval', array_column($insp, 'ID')));
        if ($ids) {
            $dq = $pdo->query("SELECT d.InspectionID AS ID, d.ComponentName AS C, d.Description AS Ds, d.IsMajor AS Mj FROM dbo.PSInspectionDefect d WHERE d.InspectionID IN (" . implode(',', $ids) . ") ORDER BY d.IsMajor DESC, d.ComponentName");
            foreach ($dq->fetchAll(PDO::FETCH_ASSOC) as $d) $inspDef[(int)$d['ID']][] = $d;
        }
    } catch (Throwable $e7) { $insp = []; }
}
// Truck log-ins / log-outs (Platform Science, dbo.PSLogin: the same data as Driver Log) for this driver around the shift
$logins = []; $duty = [];
if ($tl && sg_tsx($tl['BS']) !== null) {
    $ids = []; foreach ([trim((string)($tl['Pnet'] ?? '')), trim((string)($tl['Tmw'] ?? ''))] as $x) if ($x !== '') $ids[$x] = 1;
    foreach ($insp as $iv) { $x = trim((string)($iv['DL'] ?? '')); if ($x !== '' && strlen($x) <= 20) $ids[$x] = 1; }   // the ELD username Platform Science recorded on the inspections found above
    $ids = array_keys($ids);
    $w0 = date('Y-m-d H:i:s', sg_tsx($tl['BS']) - 10800); $w1 = date('Y-m-d H:i:s', sg_tsx($tl['BE']) + 10800);
    $in = []; $pr = [':ws' => $w0, ':we' => $w1]; foreach ($ids as $k => $x) { $in[] = ':i' . $k; $pr[':i' . $k] = $x; }
    if ($in) {
        try {   // truck log-ins / log-outs (dbo.PSLogin, the same data as Driver Log), by either of the driver's IDs
            $q = $pdo->prepare("SELECT EventType AS Ev, CONVERT(varchar(19), EffectiveAtLocal, 120) AS T, PowerUnit AS Unit, OdometerMiles AS Odo, City AS City, StateCode AS Prov
                                FROM dbo.PSLogin WHERE DriverUsername IN (" . implode(',', $in) . ") AND EventType IN ('Login', 'Logout') AND EffectiveAtLocal >= :ws AND EffectiveAtLocal <= :we ORDER BY EffectiveAtLocal");
            $q->execute($pr); $logins = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e8) { $logins = []; }
        try {   // every duty status change (dbo.vPSDriverLog): Off duty, Sleeper, On duty, Driving ...
            $q = $pdo->prepare("SELECT Status AS St, CONVERT(varchar(19), EffectiveAtLocal, 120) AS T, CONVERT(varchar(19), EndAtLocal, 120) AS E
                                FROM dbo.vPSDriverLog WHERE RecordKind = 'Status' AND DriverUsername IN (" . implode(',', $in) . ") AND EffectiveAtLocal >= :ws AND EffectiveAtLocal <= :we ORDER BY EffectiveAtLocal");
            $q->execute($pr); $duty = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e9) { $duty = []; }
    }
}
function sg_trailer(array $legs, ?int $t, string $veh, int $slack = 0): string {
    if ($t === null) return '';
    $any = '';
    foreach ($legs as $lg) {
        $tl2 = trim((string)($lg['Trl'] ?? '')); if ($tl2 === '') continue;
        $a = sg_tsx($lg['LS']); $b = sg_tsx($lg['LE']) ?? PHP_INT_MAX;
        if ($a === null || $t < $a - $slack || $t > $b + ($b === PHP_INT_MAX ? 0 : $slack)) continue;
        $tr = trim((string)($lg['Tr'] ?? ''));
        if ($veh !== '' && $tr === $veh) return $tl2;
        if ($any === '') $any = $tl2;
    }
    return $any;
}
function sg_tsx($v) { return ($v === null || $v === '') ? null : strtotime((string)$v); }
$bs = $tl ? sg_tsx($tl['BS']) : null; $be = $tl ? sg_tsx($tl['BE']) : null; $os = $tl ? sg_tsx($tl['OS']) : null; $oe = $tl ? sg_tsx($tl['OE']) : null;
$ms = $tl ? sg_tsx($tl['MS']) : null; $me = $tl ? sg_tsx($tl['ME']) : null; $gs = $tl ? sg_tsx($tl['GS']) : null; $ge = $tl ? sg_tsx($tl['GE']) : null;
/** Dots for every bar on the timeline that a GPS record's time falls inside: billed (or outside it), orders, TMW leg, moving span, pre- / post-trip. */
function sg_cover(?int $t, $bs, $be, $os, $oe, $ms, $me, $gs, $ge, array $legs): string {
    if ($t === null) return '';
    $d = function ($cls, $style, $tip) { return '<i class="sg-dot ' . $cls . '" style="' . $style . '" title="' . h($tip) . '"></i>'; };
    $o = '';
    if ($bs !== null && $be !== null) $o .= ($t >= $bs && $t <= $be) ? $d('', 'background:#3b78c8', 'Inside the billed hours') : $d('', 'background:#d6a028', 'Outside the billed hours');
    if ($os !== null && $oe !== null && $t >= $os && $t <= $oe) $o .= $d('', 'background:#7b5ea7', 'Between the first and last order stop');
    foreach ($legs as $lg) {
        $a = sg_tsx($lg['LS']); $b = sg_tsx($lg['LE']) ?? PHP_INT_MAX;
        if ($a !== null && $t >= $a && $t <= $b) { $o .= $d('', 'background:' . ($lg['LType'] === 'Empty' ? '#9aa5b1' : '#7b5ea7') . ';border-radius:2px', ($lg['LType'] === 'Empty' ? 'Empty' : 'Loaded') . ' TMW leg ' . $lg['Leg']); break; }
    }
    if ($ms !== null && $me !== null && $t >= $ms && $t <= $me) $o .= $d('', 'background:#2e8b57', 'Between first and last movement');
    elseif ($gs !== null && $ms !== null && $t >= $gs && $t < $ms) $o .= $d('trip', '', 'Pre-trip: logged in before the truck first moved');
    elseif ($me !== null && $ge !== null && $t > $me && $t <= $ge) $o .= $d('trip', '', 'Post-trip: logged in after the last movement');
    return $o;
}
function sg_ts($v) { return ($v === null || $v === '') ? null : strtotime((string)$v); }
function sg_bar(?int $a, ?int $b, int $x0, int $x1, string $cls, string $label, ?int $clipA = null, ?int $clipB = null): string {
    if ($a === null || $b === null || $b < $a) return '';
    $span = max(1, $x1 - $x0);
    // split into before / in / after the billed hours (clip = billed start, end) so time outside them stands out
    $segs = [];
    if ($clipA === null) { $segs[] = [$a, $b, $cls]; }
    else {
        if ($a < $clipA) $segs[] = [$a, min($b, $clipA), 'out'];
        if ($b > $clipA && $a < $clipB) $segs[] = [max($a, $clipA), min($b, $clipB), $cls];
        if ($b > $clipB) $segs[] = [max($a, $clipB), $b, 'out'];
    }
    $o = '';
    foreach ($segs as [$s0, $s1, $c]) {
        $o .= '<div class="tl-bar ' . $c . '" style="left:' . round(($s0 - $x0) / $span * 100, 3) . '%;width:' . max(0.4, round(($s1 - $s0) / $span * 100, 3)) . '%"></div>';
    }
    $sp = ($a - $x0) / $span * 100; $ep = ($b - $x0) / $span * 100;
    if ($ep - $sp < 16) {   // too short to hold the text: put it beside the bar, in dark text
        return $o . ($sp > 55 ? '<div class="tl-lab dk" style="right:' . round(100 - $sp, 3) . '%">' : '<div class="tl-lab dk" style="left:' . round($ep, 3) . '%">') . h($label) . '</div>';
    }
    return $o . ($sp > 55 ? '<div class="tl-lab r" style="right:' . round(100 - $ep, 3) . '%">' : '<div class="tl-lab" style="left:' . round($sp, 3) . '%">') . h($label) . '</div>';
}
/** Striped block for pre-trip (logged in before the truck first moved) or post-trip (logged in after its last movement), laid over the GPS logged-in bar. */
function sg_trip(?int $a, ?int $b, int $x0, int $x1, string $name): string {
    if ($a === null || $b === null || $b <= $a) return '';
    $span = max(1, $x1 - $x0); $mins = (int)round(($b - $a) / 60);
    $txt = $name . ' ' . ($mins >= 60 ? intdiv($mins, 60) . ':' . str_pad((string)($mins % 60), 2, '0', STR_PAD_LEFT) : $mins . ' m');
    $w = ($b - $a) / $span * 100;
    return '<div class="tl-bar trip" style="left:' . round(($a - $x0) / $span * 100, 3) . '%;width:' . max(0.5, round($w, 3)) . '%" title="' . h($txt . ': ' . date('g:i A', $a) . ' - ' . date('g:i A', $b)) . '">'
        . ($w >= 9 ? '<span>' . h($txt) . '</span>' : '') . '</div>';
}
$cnt = ['Before shift' => 0, 'In shift' => 0, 'After shift' => 0];
foreach ($pts as $p) { if (isset($cnt[$p['Period']])) $cnt[$p['Period']]++; }
?>
<?php if ($tl && sg_ts($tl['BS']) !== null):
    $bs = sg_ts($tl['BS']); $be = sg_ts($tl['BE']); $os = sg_ts($tl['OS']); $oe = sg_ts($tl['OE']); $gs = sg_ts($tl['GS']); $ge = sg_ts($tl['GE']); $ms = sg_ts($tl['MS']); $me = sg_ts($tl['ME']);
    $all = array_filter([$bs, $be, $os, $oe, $gs, $ge, $ms, $me], function ($x) { return $x !== null; });
    foreach ($legs as $lg) { foreach ([sg_tsx($lg['LS']), sg_tsx($lg['LE'])] as $lx) { if ($lx !== null) $all[] = $lx; } }
    $eldOn = 0; $eldDrv = 0;
    foreach ($eld as $k => $ev) {
        $a = sg_tsx($ev['S']); $b = sg_tsx($ev['E']) ?? $be; if ($a === null || $b === null || $b <= $a) { unset($eld[$k]); continue; }
        $eld[$k]['a'] = $a; $eld[$k]['b'] = $b; $all[] = $a; $all[] = $b;
        $ov = (int)max(0, min($b, $be) - max($a, $bs)) / 60; $eldOn += $ov; if ($ev['St'] === 'Driving') $eldDrv += $ov;
    }
    $x0 = (int)(floor((min($all) - 900) / 3600) * 3600); $x1 = (int)(ceil((max($all) + 900) / 3600) * 3600); $span = $x1 - $x0;
    $t = function ($a, $b) { return $a === null || $b === null ? '' : sd_time(date('Y-m-d H:i:s', $a), date('Y-m-d', $a)) . ' - ' . sd_time(date('Y-m-d H:i:s', $b), date('Y-m-d', $a)); };
    $dur = function ($h) { return ($h === null || $h === '') ? '' : ' (' . sd_hm($h) . ')'; };
?>
<div class="tl">
    <div class="tl-axis"><?php for ($x = $x0; $x <= $x1; $x += 3600): $pc = ($x - $x0) / $span * 100; ?><span style="left:<?= round($pc, 3) ?>%"><?= h(date('g A', $x)) ?></span><?php endfor; ?></div>
    <div class="tl-row"><div class="tl-name">Billed</div><div class="tl-track"><?= sg_bar($bs, $be, $x0, $x1, 'bill', $t($bs, $be) . $dur($tl['Hours'])) ?></div></div>
    <div class="tl-row"><div class="tl-name">Orders <span class="dim">first to last stop</span></div><div class="tl-track"><?= sg_bar($os, $oe, $x0, $x1, 'ord', $t($os, $oe) . ((int)$tl['SI'] > 0 ? ' (' . (int)$tl['SI'] . ((int)$tl['SI'] === 1 ? ' stop)' : ' stops)') : ''), $bs, $be) ?></div></div>
    <?php if ($legs): $lm = 0; $em = 0; foreach ($legs as $lg) { $lm += (int)$lg['LM']; $em += (int)$lg['EM']; } ?>
    <div class="tl-row"><div class="tl-name">TMW legs <span class="dim" title="<?= count($legs) ?> legs: <?= $lm ?> loaded miles, <?= $em ?> empty miles"><?= count($legs) ?> legs, <?= $lm ?>/<?= $em ?> mi</span></div><div class="tl-track"><?php
        foreach ($legs as $lg) { $a = sg_tsx($lg['LS']); $b = sg_tsx($lg['LE']) ?? $a; if ($a === null) continue; $sp = max(1, $x1 - $x0);
            echo '<div class="tl-bar ' . ($lg['LType'] === 'Empty' ? 'legE' : 'legL') . '" style="left:' . round(($a - $x0) / $sp * 100, 3) . '%;width:' . max(0.5, round(($b - $a) / $sp * 100, 3)) . '%" title="'
                . h(($lg['LType'] === 'Empty' ? 'Empty' : 'Loaded') . ' leg ' . $lg['Leg'] . ($lg['Ord'] !== '' && $lg['Ord'] !== null ? ' / order ' . trim((string)$lg['Ord']) : '') . ': ' . date('g:i A', $a) . ' - ' . date('g:i A', $b) . ', ' . $lg['FromCo'] . ' to ' . $lg['ToCo']) . '"></div>'; } ?></div></div>
    <?php endif; ?>
    <?php if ($eld): $spE = max(1, $x1 - $x0); ?>
    <div class="tl-row"><div class="tl-name">ELD on duty <span class="dim" title="Platform Science log: On duty + Driving inside the billed hours"><?= h(sd_hm(round($eldOn / 60, 2))) ?> in shift</span></div><div class="tl-track"><?php
        foreach ($eld as $ev) { $a = max($ev['a'], $x0); $b = min($ev['b'], $x1);
            echo '<div class="tl-bar" style="left:' . round(($a - $x0) / $spE * 100, 3) . '%;width:' . max(0.4, round(($b - $a) / $spE * 100, 3)) . '%;background:' . ($ev['St'] === 'Driving' ? '#2f9e5a' : '#3b78c4') . '" title="'
                . h(($ev['St'] === 'Driving' ? 'Driving ' : 'On duty ') . date('g:i A', $ev['a']) . ' - ' . date('g:i A', $ev['b'])) . '"></div>'; } ?></div></div>
    <?php endif; ?>
    <div class="tl-row"><div class="tl-name">GPS logged in</div><div class="tl-track"><?= sg_bar($gs, $ge, $x0, $x1, 'gps', $t($gs, $ge) . $dur($tl['GH']), $bs, $be) ?><?= ($gs !== null && $ms !== null) ? sg_trip($gs, $ms, $x0, $x1, 'Pre-trip') : '' ?><?= ($me !== null && $ge !== null) ? sg_trip($me, $ge, $x0, $x1, 'Post-trip') : '' ?></div></div>
    <div class="tl-row"><div class="tl-name">GPS moving <span class="dim">first to last</span></div><div class="tl-track"><?= sg_bar($ms, $me, $x0, $x1, 'mov', $t($ms, $me) . $dur($tl['DH']), $bs, $be) ?></div></div>
    <div class="tl-note"><?= $eld ? 'ELD on duty: blue = on duty, green = driving. ' : '' ?>TMW legs: purple = loaded, grey = empty (miles loaded/empty). Striped blocks on the GPS bar: <b>pre-trip</b> = logged in before the truck first moved, <b>post-trip</b> = logged in after its last movement.</div>
    <?php for ($x = $x0 + 3600; $x < $x1; $x += 3600): ?><i class="tl-grid" style="left:calc(130px + (100% - 130px) * <?= round(($x - $x0) / $span, 4) ?>)"></i><?php endfor; ?>
    <?php if ($bs !== null && $be !== null): ?><i class="tl-edge" style="left:calc(130px + (100% - 130px) * <?= round(($bs - $x0) / $span, 4) ?>)"></i><i class="tl-edge" style="left:calc(130px + (100% - 130px) * <?= round(($be - $x0) / $span, 4) ?>)"></i><?php endif; ?>
</div>
<?php endif; ?>
<?php if ($legs): ?>
<div class="sg-legs"><table class="report-table sg-table"><thead><tr><th>Leg</th><th>Order</th><th>Type</th><th>Start</th><th>End</th><th>From</th><th>To</th><th class="num">Stops</th><th class="num">Loaded mi</th><th class="num">Empty mi</th><th>Tractor</th><th>Trailer</th></tr></thead><tbody>
<?php foreach ($legs as $lg): ?><tr class="<?= $lg['LType'] === 'Empty' ? 'sg-empty' : '' ?>"><td><?= h($lg['Leg']) ?></td><td><?= h(trim((string)$lg['Ord'])) ?></td><td><?= h($lg['LType']) ?><?= $lg['St'] === 'STD' ? ' (under way)' : '' ?></td>
<td><?= h(sd_time($lg['LS'], $wd)) ?></td><td><?= h(sd_time($lg['LE'], $wd)) ?></td><td><?= h(trim($lg['FromCo'] . ($lg['FromPr'] ? ', ' . $lg['FromPr'] : ''))) ?></td><td><?= h(trim($lg['ToCo'] . ($lg['ToPr'] ? ', ' . $lg['ToPr'] : ''))) ?></td>
<td class="num"><?= h((string)$lg['Stp']) ?></td><td class="num"><?= h((string)$lg['LM']) ?></td><td class="num"><?= h((string)$lg['EM']) ?></td><td><?= h($lg['Tr']) ?></td><td><?= h(trim((string)($lg['Trl'] ?? ''))) ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php elseif ($legErr): ?><div class="tl-note" style="margin-left:0">TMW legs could not be read (run sql/93 to grant SELECT on dbo.OrderLegs to report_ro).</div><?php endif; ?>
<div class="sg-head"><span><b><?= count($pts) ?></b> records &middot; before <b><?= $cnt['Before shift'] ?></b> &middot; in shift <b><?= $cnt['In shift'] ?></b> &middot; after <b><?= $cnt['After shift'] ?></b> &middot; amber rows are outside the billed hours</span><?php if ($tl) { $nt = []; $nt[] = count($insp) . ' inspections'; $nt[] = count($logins) . ' log-ins/outs'; $nt[] = count($duty) . ' duty changes'; echo ' <span class="muted" style="margin-left:10px" title="Platform Science rows found for ' . h(implode(', ', $ids ?? [])) . ' within 3 hours of the billed hours">+ ' . h(implode(', ', $nt)) . ' from Platform Science</span>'; } ?>
</div>
<?php $mp = []; $hasMap = false;
foreach ($pts as $p) { $ok = $p['Lat'] !== null && $p['Lat'] !== '' && $p['Lon'] !== null && $p['Lon'] !== ''; if ($ok) $hasMap = true;
    $mp[] = ['la' => $ok ? (float)$p['Lat'] : null, 'lo' => $ok ? (float)$p['Lon'] : null, 'in' => $p['Period'] === 'In shift', 'mv' => (int)$p['Mv'], 't' => sd_time($p['T'], $wd), 'l' => (string)$p['Loc']]; } ?>
<?php $hasXY = function ($p) { return $p['Lat'] !== null && $p['Lat'] !== '' && $p['Lon'] !== null && $p['Lon'] !== ''; };
$firstPos = null; $lastPos = null; foreach ($pts as $i => $p) { if ($hasXY($p)) { if ($firstPos === null) $firstPos = $i; $lastPos = $i; } } ?>
<div class="sg-wrap">
<div class="sg-scroll"><table class="report-table sg-table">
<thead><tr><th class="num">#</th><th>Time</th><th>Period</th><th>Vehicle</th><th>Source</th><th>Trailer</th><th>Duty status</th><th class="num">mph</th><th>Moving</th><th>Ign</th><th title="Which bars on the timeline this record falls inside: billed (blue, amber if outside), orders (purple), TMW leg (purple loaded, grey empty), moving span (green), pre- / post-trip (striped)">Covers</th><th class="num">Since prev</th><th>Location</th></tr></thead>
<tbody>
<?php
// Pre- / inter- / post-trip inspections sit in the table at the time they finished, as their own highlighted rows
$inspRow = function ($iv) use ($wd, $bs, $be, $legs) {
    $ie = sg_tsx($iv['Fin']); $nd = (int)$iv['Nd']; $nm = (int)$iv['Nm']; $dur = (int)$iv['Dur']; $safe = (string)$iv['Safe'];
    $per = ($bs !== null && $ie !== null && $ie < $bs) ? 'Before shift' : (($be !== null && $ie !== null && $ie > $be) ? 'After shift' : 'In shift');
    $mo = ['preTrip' => 'Pre-trip', 'interTrip' => 'Inter-trip', 'postTrip' => 'Post-trip'][$iv['Mo']] ?? (string)$iv['Mo'];
    $res = ($safe === '0' ? '<b style="color:#9b2f2a">Not safe</b>' : ($safe === '1' ? '<b style="color:#1f6b3b">Safe</b>' : '')) . ' &middot; ' . ($nd ? $nd . ' defect' . ($nd > 1 ? 's' : '') . ($nm ? ' <b style="color:#9b2f2a">(' . $nm . ' major)</b>' : '') : 'no defects')
         . ($dur > 0 ? ' &middot; took ' . intdiv($dur, 60) . ':' . str_pad((string)($dur % 60), 2, '0', STR_PAD_LEFT) : '') . (trim($iv['Who'], ' ,') !== '' ? ' &middot; ' . h(trim($iv['Who'], ' ,')) : '');
    foreach ($GLOBALS['inspDef'][(int)$iv['ID']] ?? [] as $df) $res .= '<br><span style="color:#6b7686">' . ((int)$df['Mj'] ? '<span style="color:#9b2f2a">&#9650;</span> ' : '') . h($df['C']) . ($df['Ds'] ? ' &mdash; ' . h($df['Ds']) : '') . '</span>';
    return '<tr class="sg-insp" style="background:#eaf1fb"><td class="num"></td><td>' . h(sd_time($iv['Fin'], $wd)) . '</td><td>' . h($per) . '</td><td>' . h(trim((string)$iv['Eq'])) . '</td><td>Inspection</td><td title="Trailer from the TMW leg" style="color:#6b7686">' . h(sg_trailer($legs, $ie, trim((string)$iv['Eq']), 7200)) . '</td><td><b>' . h($mo) . '</b></td><td colspan="6">' . $res . '</td></tr>' . "\n";
};
$loginRow = function ($lv) use ($wd, $bs, $be, $legs) {
    $ie = sg_tsx($lv['T']); $in = $lv['Ev'] === 'Login';
    $per = ($bs !== null && $ie !== null && $ie < $bs) ? 'Before shift' : (($be !== null && $ie !== null && $ie > $be) ? 'After shift' : 'In shift');
    $where = trim(trim((string)$lv['City']) . (trim((string)$lv['Prov']) !== '' ? ', ' . trim((string)$lv['Prov']) : ''), ', ');
    $res = ($where !== '' ? h($where) : '') . ($lv['Odo'] !== null && $lv['Odo'] !== '' ? ($where !== '' ? ' &middot; ' : '') . 'odometer ' . number_format((float)$lv['Odo']) : '');
    return '<tr class="sg-insp" style="background:#edf6ee"><td class="num"></td><td>' . h(sd_time($lv['T'], $wd)) . '</td><td>' . h($per) . '</td><td>' . h(trim((string)$lv['Unit'])) . '</td><td>Login</td><td title="Trailer from the TMW leg" style="color:#6b7686">' . h(sg_trailer($legs, $ie, trim((string)$lv['Unit']), 7200)) . '</td><td><b>' . ($in ? 'Logged in' : 'Logged out') . '</b></td><td colspan="6">' . $res . '</td></tr>' . "\n";
};
$dutyRow = function ($dv) use ($wd, $bs, $be, $legs) {
    $ie = sg_tsx($dv['T']); $en = sg_tsx($dv['E']);
    $per = ($bs !== null && $ie !== null && $ie < $bs) ? 'Before shift' : (($be !== null && $ie !== null && $ie > $be) ? 'After shift' : 'In shift');
    $lbl = ['On' => 'On duty', 'Off' => 'Off duty', 'Driving' => 'Driving', 'Sleeper' => 'Sleeper', 'SB' => 'Sleeper', 'PC' => 'Personal conveyance', 'YM' => 'Yard move'][trim((string)$dv['St'])] ?? trim((string)$dv['St']);
    $len = ($ie !== null && $en !== null && $en > $ie) ? intdiv($en - $ie, 3600) . 'h ' . str_pad((string)(intdiv($en - $ie, 60) % 60), 2, '0', STR_PAD_LEFT) . 'm' : '';
    $res = $en !== null ? 'until ' . h(sd_time($dv['E'], $wd)) . ($len !== '' ? ' &middot; ' . $len : '') : 'current';
    return '<tr class="sg-insp" style="background:#fbf6e6"><td class="num"></td><td>' . h(sd_time($dv['T'], $wd)) . '</td><td>' . h($per) . '</td><td></td><td>ELD</td><td title="Trailer from the TMW leg" style="color:#6b7686">' . h(sg_trailer($legs, $ie, '', 0)) . '</td><td><b>' . h($lbl) . '</b></td><td colspan="6">' . $res . '</td></tr>' . "\n";
};
// inspections and log-ins merged by time, shown between the GPS records
$inspQ = [];
foreach ($insp as $iv) $inspQ[] = ['Fin' => $iv['Fin'], 'f' => $inspRow, 'r' => $iv];
foreach ($logins as $lv) $inspQ[] = ['Fin' => $lv['T'], 'f' => $loginRow, 'r' => $lv];
foreach ($duty as $dv) $inspQ[] = ['Fin' => $dv['T'], 'f' => $dutyRow, 'r' => $dv];
usort($inspQ, function ($a, $b) { return strcmp((string)$a['Fin'], (string)$b['Fin']); });
$emitQ = function (array &$q, $upto) { $o = ''; while ($q && ($upto === null || sg_tsx($q[0]['Fin']) <= $upto)) { $e = array_shift($q); $o .= $e['f']($e['r']); } return $o; };
?>
<?php foreach ($pts as $i => $p): $gap = ($p['Gap'] !== null && $p['Gap'] !== '') ? (int)$p['Gap'] : null;
    echo $emitQ($inspQ, sg_tsx($p['T'])); ?>
<tr class="<?= $p['Period'] === 'In shift' ? '' : 'sg-out' ?> sg-row" data-i="<?= $i ?>">
    <td class="num"><?= (int)$p['Seq'] ?></td><td><?= h(sd_time($p['T'], $wd)) ?></td><td><?= h($p['Period']) ?></td><td><?= h($p['Veh']) ?></td><td><?= h($p['Src'] ?? '') ?></td><?php $trl = trim((string)($p['Trl'] ?? '')); $trlTmw = ''; if ($trl === '') $trlTmw = sg_trailer($legs, sg_tsx($p['T']), trim((string)$p['Veh'])); ?><td<?= $trlTmw !== '' ? ' title="Trailer from the TMW leg" style="color:#6b7686"' : '' ?>><?= h($trl !== '' ? $trl : $trlTmw) ?></td><td><?= h($p['Duty'] ?? '') ?></td>
    <td class="num"><?= h((string)$p['Spd']) ?></td><td><?= (int)$p['Mv'] === 1 ? 'Moving' : 'Stopped' ?></td><td><?= h($p['Ign']) ?></td><td class="sg-cov"><?= sg_cover(sg_tsx($p['T']), $bs, $be, $os, $oe, $ms, $me, $gs, $ge, $legs) ?></td>
    <td class="num<?= $gap !== null && $gap > 30 ? ' bad' : '' ?>"><?= $gap === null ? '' : h($gap . ' m') ?></td><td><?= h($p['Loc']) ?></td>
</tr>
<?php endforeach; echo $emitQ($inspQ, null); ?>
</tbody></table></div>
<?php if ($hasMap): ?><div class="sg-map" data-pts="<?= h(json_encode($mp)) ?>"></div><?php endif; ?>
</div>
