<?php
/**
 * Fuel > Yard Dips and Deliveries: the daily manual dip of the two Belleville yard tanks (key in both tanks; the page and reports use ONE combined volume), Brantford's daily inventory, and the deliveries into each yard.
 * Reads dbo.vFuelYardDipDaily (report_ro); saves through save.php (fuel_editor). Litres. sql/209 creates the table, the view and registers the page.
 */
$pageTitle = 'Yard Dips and Deliveries';
require __DIR__ . '/../../includes/functions.php';
require_page_access('fuel-yard-dips');
require __DIR__ . '/lib.php';
require_once __DIR__ . '/../../includes/fuel-shell.php';   // the blue Fuel menu and header card, as on the Fuel Dashboard
$rows = []; $err = '';
try {
    $sel = "SELECT TOP 120 CONVERT(varchar(10), DipDate, 120) AS D, %s Tank1L, Tank2L, TanksKeyed, TotalL, CONVERT(varchar(10), PrevDate, 120) AS PD, ChangeL, Note, EnteredBy FROM dbo.vFuelYardDipDaily WHERE Site = 'Belleville' ORDER BY DipDate DESC";
    try { $rows = get_pdo()->query(sprintf($sel, "CONVERT(varchar(5), DipTime, 108) AS Tm,"))->fetchAll(PDO::FETCH_ASSOC); }
    catch (Throwable $e1) { $rows = get_pdo()->query(sprintf($sel, "NULL AS Tm,"))->fetchAll(PDO::FETCH_ASSOC); }   // before sql/210 is run
} catch (Throwable $e) { $err = 'The dip list could not be read (has sql/209 been run?)'; error_log('fuel/yard-dips: ' . $e->getMessage()); }
$isDate = function ($s) { return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4)); };
$realToday = date('Y-m-d');
$to = $isDate($_GET['to'] ?? '') ? $_GET['to'] : $realToday;
$defFrom = date('Y-m-d', strtotime($to . ' -6 days'));
$from = $isDate($_GET['from'] ?? '') ? $_GET['from'] : $defFrom;   // default: the last 7 days
if ($from > $to) { $t0 = $from; $from = $to; $to = $t0; }
$tRows = [];   // the list below follows the dates; the tiles above keep looking at the latest dips
try {
    $sel2 = "SELECT TOP 500 CONVERT(varchar(10), DipDate, 120) AS D, %s Tank1L, Tank2L, TanksKeyed, TotalL, CONVERT(varchar(10), PrevDate, 120) AS PD, ChangeL, Note, EnteredBy FROM dbo.vFuelYardDipDaily WHERE Site = 'Belleville' AND DipDate >= :a AND DipDate < DATEADD(day, 1, CAST(:b AS date)) ORDER BY DipDate DESC";
    foreach ([ "CONVERT(varchar(5), DipTime, 108) AS Tm,", "NULL AS Tm," ] as $tmx) {
        try { $st2 = get_pdo()->prepare(sprintf($sel2, $tmx)); $st2->execute([':a' => $from, ':b' => $to]); $tRows = $st2->fetchAll(PDO::FETCH_ASSOC); break; } catch (Throwable $e2) { }
    }
} catch (Throwable $e) { }
$fd = function ($s) { $t = strtotime((string)$s); return $t ? date('D, M j', $t) . (date('Y', $t) !== date('Y') ? ', ' . date('Y', $t) : '') : ''; };
$ft = function ($hm) { $t = strtotime('2000-01-01 ' . $hm); return $hm !== null && $hm !== '' && $t ? date('g:i A', $t) : ''; };
$n0 = function ($v) { return $v === null || $v === '' ? '' : number_format((float)$v); };
$today = date('Y-m-d');
// ---- the figures in the tiles under the title ----
$sFull = null; foreach ($rows as $r0) if ((int)$r0['TanksKeyed'] === 2) { $sFull = $r0; break; }
$sLast = $rows[0] ?? null; $sDays = $sLast ? (int)floor((strtotime($today) - strtotime($sLast['D'])) / 86400) : null;
$s30 = count($tRows);
$sAvg = null; $sLeft = null;
if ($sFull) {   // litres a day out of the yard tanks over the last 14 days, as the Yard Tanks page works days left out
    try { $q = get_pdo()->query("SELECT SUM(Litres) AS S FROM " . fuel_pump_src() . " WHERE UPPER(LTRIM(RTRIM(Site))) LIKE 'BELLE%' AND ProductType = 'Diesel' AND TransDate >= DATEADD(day, -14, CAST(GETDATE() AS date)) AND TransDate < CAST(GETDATE() AS date)")->fetch(PDO::FETCH_ASSOC);
        if (isset($q['S']) && (float)$q['S'] > 0) { $sAvg = (float)$q['S'] / 14; $sLeft = (float)$sFull['TotalL'] / $sAvg; } } catch (Throwable $e) { }
}

$chg = in_array($_GET['chg'] ?? '', ['inc', 'dec'], true) ? $_GET['chg'] : '';   // '' = both
$keepCh = function ($v) use ($chg) { return $chg === '' || ($v !== null && ($chg === 'inc' ? (float)$v > 10 : (float)$v < -10)); };   // a move of 10 L or less is reading noise, not an increase or a decrease
$tShow = array_values(array_filter($tRows, function ($r) use ($keepCh) { return $keepCh($r['ChangeL']); }));
// ---- Brantford: no hand dips, a tank monitor. Its daily inventory file (dbo.vFuelTankInventory) gives each tank's net litres; shown here beside the Belleville dips (read only) ----
$bt = []; $btTanks = []; $btLast = []; $btErr = '';
try {
    $q = get_pdo()->prepare("SELECT TankName, CONVERT(varchar(19), ReadingTime, 120) AS RT, NetL, GrossL, CapacityL, WaterL FROM dbo.vFuelTankInventory WHERE UPPER(LTRIM(RTRIM(Site))) LIKE 'BRA%' AND UPPER(TankName) NOT LIKE '%DEF%' AND ReadingTime >= DATEADD(day, -8, CAST(:a AS date)) AND ReadingTime < DATEADD(day, 1, CAST(:b AS date)) ORDER BY ReadingTime");
    $q->execute([':a' => $from, ':b' => $to]); $day = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $t = isset($r['RT']) ? strtotime((string)$r['RT']) : false; if (!$t) continue; $tn = trim((string)$r['TankName']); $btTanks[$tn] = 1;
        $day[date('Y-m-d', $t)][$tn] = ['net' => (float)$r['NetL'], 'gross' => (float)$r['GrossL'], 'cap' => (float)$r['CapacityL'], 'water' => (float)$r['WaterL'], 'tm' => date('H:i', $t)];   // the last reading of each day, per tank
    }
    ksort($btTanks); ksort($day); $prevC = null;
    foreach ($day as $d => $tk) {
        $c = 0.0; $cap = 0.0; $gr = 0.0; $w = 0.0; $n = 0; $tm = '';
        foreach ($tk as $x) { $c += $x['net']; $cap += $x['cap']; $gr += $x['gross']; $w += $x['water']; $n++; if ($x['tm'] > $tm) $tm = $x['tm']; }
        $full = $n === count($btTanks);   // every tank reported that day
        if ($d >= $from && $d <= $to) $bt[] = ['D' => $d, 'tm' => $tm, 'tk' => $tk, 'c' => $c, 'full' => $full, 'pct' => $cap > 0 ? $gr / $cap * 100 : null, 'ch' => ($full && $prevC !== null) ? $c - $prevC : null, 'w' => $w];
        if ($full) $prevC = $c;
    }
    $bt = array_reverse($bt); $bt = array_values(array_filter($bt, function ($r) use ($keepCh) { return $keepCh($r['ch']); }));
    $l = end($day); if ($l) { $btLast = ['D' => key($day), 'c' => 0.0, 'cap' => 0.0, 'gr' => 0.0]; foreach ($l as $x) { $btLast['c'] += $x['net']; $btLast['cap'] += $x['cap']; $btLast['gr'] += $x['gross']; } }
} catch (Throwable $eBt) { $btErr = 'The Brantford inventory could not be read'; error_log('fuel/yard-dips brantford: ' . $eBt->getMessage()); }
$btAvg = null; $btLeft = null;
if ($btLast) { try { $q = get_pdo()->query("SELECT SUM(Litres) AS S FROM " . fuel_pump_src() . " WHERE UPPER(LTRIM(RTRIM(Site))) LIKE 'BRA%' AND ProductType = 'Diesel' AND TransDate >= DATEADD(day, -14, CAST(GETDATE() AS date)) AND TransDate < CAST(GETDATE() AS date)")->fetch(PDO::FETCH_ASSOC); if (isset($q['S']) && (float)$q['S'] > 0) { $btAvg = (float)$q['S'] / 14; $btLeft = $btLast['c'] / $btAvg; } } catch (Throwable $eBa) { } }
// ---- deliveries, one tile per yard ----
// Brantford: the tank monitor. Belleville: a rise in the combined dip volume that the pumps do not explain. Both beside what ProFuel (the pump system) recorded and the matched supplier invoice; the same site within a day in two sources is one delivery.
function yd_ts($v) {
    $v = trim((string)$v); if ($v === '') return false;
    if (preg_match('/^([A-Za-z]{3})[A-Za-z]*\.?\s+(\d{1,2}),?\s+(\d{4})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?(?::\d{3})?\s*([AP]M)?)?/i', $v, $m)) {
        $h = isset($m[4]) && $m[4] !== '' ? (int)$m[4] : 0; $ap = strtoupper($m[7] ?? ''); if ($ap === 'PM' && $h < 12) $h += 12; if ($ap === 'AM' && $h === 12) $h = 0;
        $t = strtotime($m[2] . ' ' . $m[1] . ' ' . $m[3]); return $t ? $t + $h * 3600 + (int)($m[5] ?? 0) * 60 + (int)($m[6] ?? 0) : false;
    }
    return strtotime(preg_replace('/:\d{3}(?=\s*[AP]M)/i', '', $v));
}
$toX = date('Y-m-d', strtotime($to . ' +1 day')); $dvErr = ''; $pf = []; $bvTank = []; $bvEv = []; $dvInv = [];
$dipAtY = function ($d, $tm) { return strtotime($d . ' ' . (!empty($tm) ? $tm : '00:00') . ':00'); };
try {   // what ProFuel recorded (both yards), with the invoice it matched
    $q = get_pdo()->prepare("SELECT Site, CONVERT(varchar(10), DeliveryDate, 120) AS DeliveryDate, CONVERT(varchar(19), DeliveredAt, 120) AS DeliveredAt, CONVERT(varchar(19), LastEntryAt, 120) AS LastEntryAt, Tanks, Litres, Supplier, InvoiceNo, InvoiceLitres, InvoiceStatus
        FROM dbo.vFuelYardReceivedDelivery WHERE ProductType = 'Diesel' AND DeliveryDate >= DATEADD(day, -4, :f) AND DeliveryDate < DATEADD(day, 4, :t) ORDER BY DeliveredAt DESC");
    $q->execute([':f' => $from, ':t' => $toX]); $pf = $q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $pf = []; $dvErr = 'ProFuel deliveries are not available yet'; }
try {   // Brantford tank monitor
    $q = get_pdo()->prepare("SELECT * FROM dbo.vFuelTankDelivery WHERE UPPER(LTRIM(RTRIM(Site))) LIKE 'BRA%' AND UPPER(TankName) NOT LIKE '%DEF%' AND EndTime >= :f AND EndTime < :t ORDER BY EndTime DESC");
    $q->execute([':f' => $from, ':t' => $toX]); $bvTank = $q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $bvTank = []; }
try {   // supplier invoices, for a delivery ProFuel did not match
    $dvInv = get_pdo()->query("SELECT * FROM dbo.vFuelYardDeliveryInvoice")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $dvInv = []; }
try {   // Belleville: delivery = rise between two dips + litres pumped out in between
    $pumps = [];
    foreach (["SELECT CONVERT(varchar(19), TransDateTime, 120) AS T, Litres AS L", "SELECT CONVERT(varchar(10), TransDate, 120) + ' 00:00:00' AS T, Litres AS L"] as $sel0) {
        try { $q = get_pdo()->prepare($sel0 . " FROM " . fuel_pump_src() . " WHERE UPPER(LTRIM(RTRIM(Site))) LIKE 'BELLE%' AND ProductType = 'Diesel' AND TransDate >= DATEADD(day, -4, :a)"); $q->execute([':a' => $from]); foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $pumps[] = [strtotime($r['T']), (float)$r['L']]; break; } catch (Throwable $e) { $pumps = []; }
    }
    $dsel = "SELECT CONVERT(varchar(10), DipDate, 120) AS D, %s TanksKeyed, TotalL, CONVERT(varchar(10), PrevDate, 120) AS PD, %s ChangeL FROM dbo.vFuelYardDipDaily WHERE Site = 'Belleville' AND DipDate >= :a AND DipDate < :b ORDER BY DipDate";
    $dips = null;
    foreach ([["CONVERT(varchar(5), DipTime, 108) AS Tm,", "CONVERT(varchar(5), PrevTime, 108) AS PTm,"], ["NULL AS Tm,", "NULL AS PTm,"]] as $x) {
        try { $q = get_pdo()->prepare(sprintf($dsel, $x[0], $x[1])); $q->execute([':a' => $from, ':b' => $toX]); $dips = $q->fetchAll(PDO::FETCH_ASSOC); break; } catch (Throwable $e) { }
    }
    foreach ($dips ?: [] as $r) {
        if ((int)$r['TanksKeyed'] < 2 || !$r['PD'] || $r['ChangeL'] === null) continue;
        $t0 = $dipAtY($r['PD'], $r['PTm'] ?? null); $t1 = $dipAtY($r['D'], $r['Tm'] ?? null); $pu = 0.0; foreach ($pumps as $pp) if ($pp[0] >= $t0 && $pp[0] < $t1) $pu += $pp[1];
        $ch = (float)$r['ChangeL']; $dl = ($ch > 0 && $ch + $pu > 0.05 * max($pu, 1)) ? $ch + $pu : 0.0;
        if ($dl > 0) $bvEv[] = ['t0' => $t0, 't1' => $t1, 'tmA' => !empty($r['PTm']), 'tmB' => !empty($r['Tm']), 'dl' => $dl];
    }
} catch (Throwable $e) { $bvEv = []; }
$pfUsed = []; $pfT = function ($r, $k) { return !empty($r[$k]) ? (int)strtotime((string)$r[$k]) : 0; };
$pfFor = function ($site, $t0, $t1) use (&$pf, &$pfUsed, $pfT) {
    $best = null; $bd = PHP_INT_MAX;
    foreach ($pf as $k => $r) { if (isset($pfUsed[$k]) || strtoupper(trim((string)$r['Site'])) !== $site) continue; $t = $pfT($r, 'DeliveredAt'); if (!$t) continue; $d = $t < $t0 ? $t0 - $t : ($t > $t1 ? $t - $t1 : 0); if ($d <= 86400 && $d < $bd) { $bd = $d; $best = $k; } }
    if ($best !== null) $pfUsed[$best] = 1; return $best;
};
$invUsed = []; $gvY = function ($r, $n) { foreach ($r as $k => $v) if (strcasecmp($k, $n) === 0) return $v; return null; };
$invFor = function ($site, $t0, $t1) use (&$dvInv, &$invUsed, $gvY) {   // an unused invoice of the same site dated within 3 days of the delivery
    $best = null; $bd = 99;
    foreach ($dvInv as $k => $ir) { if (isset($invUsed[$k]) || strtoupper(trim((string)($gvY($ir, 'Site') ?: $gvY($ir, 'InvoiceSite')))) !== $site || trim((string)$gvY($ir, 'InvoiceNo')) === '') continue; $it = yd_ts($gvY($ir, 'DeliveryDate') ?: $gvY($ir, 'InvoiceDate')); if (!$it) continue; $dd = ($it < $t0 ? $t0 - $it : ($it > $t1 ? $it - $t1 : 0)) / 86400; if ($dd <= 3 && $dd < $bd) { $bd = $dd; $best = $k; } }
    if ($best !== null) $invUsed[$best] = 1; return $best === null ? null : $dvInv[$best];
};
$invCells = function ($pr, $ir) use ($gvY) {   // [supplier, invoice] as HTML: ProFuel's match first, then the invoice found by date
    if ($pr && trim((string)$pr['InvoiceNo']) !== '' && trim((string)$pr['InvoiceStatus']) !== 'No invoice found') return [h(trim((string)$pr['Supplier'])), h(trim((string)$pr['InvoiceNo'])), $pr['InvoiceLitres'] !== null && $pr['InvoiceLitres'] !== '' ? number_format((float)$pr['InvoiceLitres']) : ''];
    if ($ir) { $il = $gvY($ir, 'InvoiceLitres'); return [h(trim((string)($gvY($ir, 'InvoiceSupplier') ?? $gvY($ir, 'Supplier')))), h(trim((string)$gvY($ir, 'InvoiceNo'))), $il !== null && $il !== '' ? number_format((float)$il) : '']; }
    return ['', $pr ? '<span class="neg">no invoice found</span>' : '', ''];
};
$pfCellY = function ($r, $rowT = 0) { $t = strtotime((string)$r['DeliveredAt']); return '<span style="white-space:nowrap" title="When the delivery was entered in ProFuel (the first tank entry), which may be after the truck left. Tanks: ' . h(trim((string)$r['Tanks'])) . '">' . h($t ? date($rowT && date('Y-m-d', $t) === date('Y-m-d', $rowT) ? 'g:i A' : 'M j g:i A', $t) : '') . '</span>'; };
$dvRows = ['BELLEVILLE' => [], 'BRANTFORD' => []];
foreach ($bvTank as $r) {   // Brantford: tank monitor deliveries
    $en = yd_ts($r['EndTime']); $st = yd_ts($r['StartTime']) ?: $en; if (!$en) continue;
    $k = $pfFor('BRANTFORD', $st, $en); $pr = $k !== null ? $pf[$k] : null; $ir = ($pr && trim((string)$pr['InvoiceNo']) !== '' && trim((string)$pr['InvoiceStatus']) !== 'No invoice found') ? null : $invFor('BRANTFORD', $st, $en);
    $dvRows['BRANTFORD'][] = ['t' => $en, 'when' => date('g:i A', $st) . ' &ndash; ' . date('g:i A', $en), 'l' => (float)$r['DeliveredNetL'], 'pf' => $pr, 'inv' => $invCells($pr, $ir)];
}
foreach (array_reverse($bvEv) as $e) {   // Belleville: delivery found from the dips
    $k = $pfFor('BELLEVILLE', $e['t0'], $e['t1']); $pr = $k !== null ? $pf[$k] : null; $ir = ($pr && trim((string)$pr['InvoiceNo']) !== '' && trim((string)$pr['InvoiceStatus']) !== 'No invoice found') ? null : $invFor('BELLEVILLE', $e['t0'], $e['t1']);
    $dvRows['BELLEVILLE'][] = ['t' => $e['t1'], 'when' => 'dips ' . date('M j', $e['t0']) . ($e['tmA'] ? ' ' . date('g:i A', $e['t0']) : '') . ' to ' . date('M j', $e['t1']) . ($e['tmB'] ? ' ' . date('g:i A', $e['t1']) : ''), 'l' => $e['dl'], 'pf' => $pr, 'inv' => $invCells($pr, $ir)];
}
foreach ($pf as $k => $r) if (!isset($pfUsed[$k]) && $r['DeliveryDate'] >= $from && $r['DeliveryDate'] <= $to && isset($dvRows[strtoupper(trim((string)$r['Site']))])) {   // ProFuel only
    $dvRows[strtoupper(trim((string)$r['Site']))][] = ['t' => $pfT($r, 'DeliveredAt'), 'when' => 'ProFuel entry only', 'l' => null, 'pf' => $r, 'inv' => $invCells($r, null)];
}
foreach ($dvRows as $sk => $rr) { usort($dvRows[$sk], function ($a, $b) { return $b['t'] <=> $a['t']; }); }
$dvSum = [];   // per yard, for the stat pills: deliveries, litres, no invoice, latest
foreach ($dvRows as $sk => $rr) {
    $n = 0; $tl = 0.0; $ni = 0; $lt = null;
    foreach ($rr as $r) { $n++; $l = $r['l'] !== null ? (float)$r['l'] : ($r['pf'] ? (float)$r['pf']['Litres'] : 0.0); $tl += $l; if ($r['inv'][1] === '' || strpos($r['inv'][1], 'no invoice') !== false) $ni++; if ($lt === null) $lt = ['t' => $r['t'], 'l' => $l]; }
    $dvSum[$sk] = ['n' => $n, 'l' => $tl, 'ni' => $ni, 'last' => $lt];
}
$breadcrumb = '<a href="' . BASE_URL . '/fuel/">Fuel Reporting</a> / Yard Dips and Deliveries';
require __DIR__ . '/../../includes/header.php';
fuel_shell_start('fuel-yard-dips');
?>
<style>
.yd-form { display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end; margin:10px 0 12px; padding:10px 12px; background:#f5f3ea; border:1px solid #d9d4c2; border-radius:8px; }
.yd-form label { display:flex; flex-direction:column; gap:3px; font-size:11px; text-transform:uppercase; letter-spacing:.05em; color:#5d6575; font-weight:700; }
.yd-form input { height:24px; box-sizing:border-box; padding:0 6px; border:1px solid #c9c4b3; border-radius:4px; font-size:13px; background:#fff; color:#1b2230; }
.yd-form input[type=number] { width:120px; text-align:right; } .yd-form input.note { width:260px; }
.yd-tot { align-self:flex-end; padding:0 10px; height:24px; line-height:24px; font-size:13px; background:#fff; border:1px solid #c9c4b3; border-radius:4px; min-width:150px; }
.yd-tot b { font-size:15px; }
.yd-btn { height:24px; padding:0 14px; border:0; border-radius:4px; background:#1f5fae; color:#fff; font-weight:700; cursor:pointer; } .yd-btn.alt { background:#e8e4d6; color:#1b2230; }
.yd-msg { font-size:12px; margin-left:6px; align-self:center; }
.yd-t { border-collapse:collapse; font-size:13px; } .yd-t th, .yd-t td { padding:4px 10px; border-bottom:1px solid #e3dfd0; white-space:nowrap; } .yd-t th { text-align:left; font-size:11px; text-transform:uppercase; letter-spacing:.05em; color:#5d6575; }
.yd-t .n { text-align:right; } .yd-t td.tot { font-weight:700; } .yd-t .neg { color:#9b2f2a; } .yd-t .pos { color:#1f6b3b; } .yd-t .part { color:#8a5a00; }
#ydStats{display:grid !important; grid-template-columns:repeat(var(--n),minmax(0,1fr)) !important; gap:6px !important;} #ydStats .stat{padding:3px 8px 4px !important; height:auto !important; min-height:0 !important; overflow:visible !important; min-width:0;} #ydStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; overflow:hidden; text-overflow:ellipsis;} #ydStats .stat .v{font-size:17px !important; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;}
#ydStats .stat:nth-child(-n+9){border:2px solid #2e6db4 !important;} #ydStats .stat:nth-child(n+10){border:2px solid #d98a1c !important;}   /* Belleville pills blue, Brantford pills amber */
@media (max-width:1500px){ #ydStats{grid-template-columns:repeat(auto-fit,minmax(130px,1fr)) !important;} }
.yd-flow{display:grid; grid-template-columns:minmax(0,1.3fr) minmax(0,1fr); grid-template-rows:minmax(0,1.35fr) minmax(0,1fr); gap:6px; flex:1 1 auto; min-height:0; overflow:hidden;} .yd-flow > .fx-card{min-height:0; overflow:auto !important; display:flex; flex-direction:column; flex:none !important;} .yd-flow .table-fill{flex:1 1 0; min-height:0; max-height:none !important;} .yd-flow .yd-t th, .yd-flow .yd-t td{padding:4px 6px;} .yd-flow .yd-form{margin:8px 0 0; gap:8px; flex:none;} .yd-flow .yd-form input.note{width:160px;}
.yd-flow > .fx-card:nth-child(odd){border-top:3px solid #2e6db4;} .yd-flow > .fx-card:nth-child(even){border-top:3px solid #d98a1c;}   /* Belleville tiles blue, Brantford tiles amber */
.yd-h{display:flex; align-items:center; gap:8px;} .yd-h .fs-xb{margin-left:auto; font:inherit; font-size:11px; font-weight:600; padding:1px 8px; border:1px solid var(--line,#e1e6ef); border-radius:6px; background:var(--panel,#fff); color:var(--accent,#2b5d8a); cursor:pointer;} .yd-h .fs-xb:hover{background:#eef4fc;}
.yd-flow.yd-focus{grid-template-columns:minmax(0,1fr); grid-template-rows:minmax(0,1fr);} .yd-flow.yd-focus > .fx-card:not(.yd-xl){display:none;}
.yd-t .neg{color:#9b2f2a;}
@media (max-width:1100px){ .yd-flow{grid-template-columns:minmax(0,1fr); grid-template-rows:none; overflow:auto;} }
.yd-h { font-size:13px; font-weight:700; color:var(--navy,#0e1a2e); margin:2px 0 4px; }
.yd-t a { color:#1f5fae; cursor:pointer; text-decoration:underline; margin-left:8px; }
</style>
<?php $ctl = '<form method="get" id="ydRange" class="dbx-ctl"><label>From <input type="date" name="from" value="' . h($from) . '" max="' . h($realToday) . '" class="month-select" style="padding:2px 6px"></label><label>To <input type="date" name="to" value="' . h($to) . '" max="' . h($realToday) . '" class="month-select" style="padding:2px 6px">' . ($from !== $defFrom || $to !== $realToday ? ' <a class="bp-link" href="' . h(BASE_URL . '/fuel/yard-dips/') . '">Last 7 days</a>' : '') . '</label><select name="chg" class="month-select" style="padding:2px 6px" title="Show only the days the tanks went up (a delivery), only the days they went down (fuel used), or both. A move of 10 L or less counts as no change."><option value="">Increases and decreases</option><option value="inc"' . ($chg === 'inc' ? ' selected' : '') . '>Increases only</option><option value="dec"' . ($chg === 'dec' ? ' selected' : '') . '>Decreases only</option></select></form>';
fuel_shell_head('Yard Dips and Deliveries', $ctl); ?>
<?php $sT = function (string $k, string $v, string $cls = '', string $tip = '') { return '<div class="stat"' . ($tip !== '' ? ' title="' . h($tip) . '"' : '') . '><span class="k">' . h($k) . '</span><span class="v' . ($cls !== '' ? ' ' . $cls : '') . '">' . h($v) . '</span></div>'; };
$sCh = $sLast ? $sLast['ChangeL'] : null; ?>
<div class="stat-bar" id="ydStats" style="margin:0 !important; --n:14"><?= $sT('Last dip', $sLast ? $fd($sLast['D']) : '-', '', $sLast ? 'Keyed ' . $fd($sLast['D']) . ' ' . $ft($sLast['Tm']) : '') ?><?= $sT('Days since last dip', $sDays === null ? '-' : (string)$sDays, $sDays !== null && $sDays > 2 ? 'flag' : '', 'Flagged after 2 days, as on Yard Tanks') ?><?= $sT('Combined litres', $sFull ? $n0($sFull['TotalL']) : '-', '', 'Both tanks, latest dip with both keyed') ?><?= $sT('Full', $sFull ? number_format((float)$sFull['TotalL'] / (YD_TANK_CAPACITY_L * YD_TANK_COUNT) * 100, 0) . '%' : '-') ?><?= $sT('Change since previous dip', $sCh === null ? '-' : (($sCh > 0 ? '+' : '') . number_format((float)$sCh) . ' L'), '', 'Combined volume minus the previous day') ?><?= $sT('Days left', $sLeft === null ? '-' : number_format($sLeft, 1), $sLeft !== null && $sLeft < 5 ? 'flag' : '', $sAvg ? 'At ' . number_format($sAvg) . ' L a day (last 14 days of diesel out of the yard)' : 'No yard fuel out in the last 14 days') ?><?= $sT('Dips in these dates', (string)$s30) ?><?= $sT('Belleville deliveries', (string)$dvSum['BELLEVILLE']['n'], $dvSum['BELLEVILLE']['ni'] > 0 ? 'flag' : '', number_format($dvSum['BELLEVILLE']['l']) . ' L in these dates' . ($dvSum['BELLEVILLE']['ni'] > 0 ? '; ' . $dvSum['BELLEVILLE']['ni'] . ' with no invoice found' : '')) ?><?= $sT('Last delivery', $dvSum['BELLEVILLE']['last'] ? number_format($dvSum['BELLEVILLE']['last']['l']) . ' L' : '-', '', $dvSum['BELLEVILLE']['last'] ? date('D, M j', $dvSum['BELLEVILLE']['last']['t']) : '') ?><?= $sT('Brantford litres', $btLast ? number_format($btLast['c']) : '-', '', $btLast ? 'Net litres in the Brantford tanks at the latest reading, ' . $fd($btLast['D']) : '') ?><?= $sT('Brantford full', $btLast && $btLast['cap'] > 0 ? number_format($btLast['gr'] / $btLast['cap'] * 100, 0) . '%' : '-') ?><?= $sT('Brantford days left', $btLeft === null ? '-' : number_format($btLeft, 1), $btLeft !== null && $btLeft < 5 ? 'flag' : '', $btAvg ? 'At ' . number_format($btAvg) . ' L a day (last 14 days of diesel out of the Brantford yard)' : '') ?><?= $sT('Brantford deliveries', (string)$dvSum['BRANTFORD']['n'], $dvSum['BRANTFORD']['ni'] > 0 ? 'flag' : '', number_format($dvSum['BRANTFORD']['l']) . ' L in these dates' . ($dvSum['BRANTFORD']['ni'] > 0 ? '; ' . $dvSum['BRANTFORD']['ni'] . ' with no invoice found' : '')) ?><?= $sT('Last delivery', $dvSum['BRANTFORD']['last'] ? number_format($dvSum['BRANTFORD']['last']['l']) . ' L' : '-', '', $dvSum['BRANTFORD']['last'] ? date('D, M j', $dvSum['BRANTFORD']['last']['t']) : '') ?></div>
<div class="yd-flow">
<div class="fx-card">
<?php if ($err !== ''): ?><p class="empty"><?= h($err) ?></p><?php endif; ?>
<div class="yd-h">Belleville tanks &mdash; hand dips</div>

<?php if ($tShow): ?>
<div class="table-fill"><table class="yd-t" id="ydTable">
<thead><tr><th>Date</th><th>Time</th><th class="n">Tank 1 L</th><th class="n">Tank 2 L</th><th class="n">Combined L</th><th class="n" title="Combined litres against the two tanks' capacity">Full</th><th class="n" title="Combined volume minus the previous day that has both tanks: negative = fuel used, positive = a delivery arrived">Change L</th><th>Note</th><th>Keyed by</th><th></th></tr></thead>
<tbody>
<?php foreach ($tShow as $r): $part = (int)$r['TanksKeyed'] < 2; $ch = $r['ChangeL']; ?>
<tr data-d="<?= h($r['D']) ?>" data-t1="<?= h($r['Tank1L'] === null ? '' : rtrim(rtrim(number_format((float)$r['Tank1L'], 1, '.', ''), '0'), '.')) ?>" data-t2="<?= h($r['Tank2L'] === null ? '' : rtrim(rtrim(number_format((float)$r['Tank2L'], 1, '.', ''), '0'), '.')) ?>" data-time="<?= h((string)$r['Tm']) ?>" data-note="<?= h((string)$r['Note']) ?>">
    <td><?= h($fd($r['D'])) ?></td><td><?= h($ft($r['Tm'])) ?></td>
    <td class="n"><?= h($n0($r['Tank1L'])) ?></td><td class="n"><?= h($n0($r['Tank2L'])) ?></td>
    <td class="n tot<?= $part ? ' part' : '' ?>"><?= $part ? 'only 1 tank' : h($n0($r['TotalL'])) ?></td>
    <td class="n"><?= $part || $r['TotalL'] === null ? '' : h(number_format((float)$r['TotalL'] / (YD_TANK_CAPACITY_L * YD_TANK_COUNT) * 100, 0) . '%') ?></td>
    <td class="n <?= $ch !== null && (float)$ch < 0 ? 'neg' : ($ch !== null && (float)$ch > 0 ? 'pos' : '') ?>" <?= $r['PD'] ? 'title="Since ' . h($fd($r['PD'])) . '"' : '' ?>><?= $ch === null ? '' : h(($ch > 0 ? '+' : '') . number_format((float)$ch)) ?></td>
    <td><?= h((string)$r['Note']) ?></td><td><?= h((string)$r['EnteredBy']) ?></td>
    <td><a class="ydEdit">Edit</a><a class="ydDel">Delete</a></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php elseif ($err === ''): ?><p class="empty"><?= $tRows && $chg !== '' ? 'No ' . ($chg === 'inc' ? 'increases' : 'decreases') . ' in these dates.' : 'No dips keyed in for these dates.' ?></p><?php endif; ?>
<form class="yd-form" id="ydForm" autocomplete="off">
    <label>Dip date<input type="date" id="ydDate" value="<?= h($today) ?>" max="<?= h($today) ?>"></label>
    <label>Time<input type="time" id="ydTime" value="<?= h(date('H:i')) ?>"></label>
    <label>Tank 1 (L)<input type="number" id="ydT1" min="0" max="<?= YD_TANK_CAPACITY_L ?>" step="any" inputmode="decimal"></label>
    <label>Tank 2 (L)<input type="number" id="ydT2" min="0" max="<?= YD_TANK_CAPACITY_L ?>" step="any" inputmode="decimal"></label>
    <div class="yd-tot" id="ydTot">Combined: <b>-</b></div>
    <label>Note<input type="text" class="note" id="ydNote" maxlength="200" placeholder="optional"></label>
    <button type="submit" class="yd-btn" id="ydSave">Save dips</button><button type="button" class="yd-btn alt" id="ydCancel" style="display:none">Cancel edit</button>
    <span class="yd-msg" id="ydMsg"></span>
</form>
</div>
<div class="fx-card" id="btCard">
<div class="yd-h">Brantford tanks &mdash; daily inventory file</div>
<?php if ($btErr !== ''): ?><p class="empty"><?= h($btErr) ?></p>
<?php elseif ($bt): ?><div class="table-fill"><table class="yd-t" id="btTable">
<thead><tr><th>Date</th><th>Last reading</th><?php if (count($btTanks) > 1) foreach (array_keys($btTanks) as $tn): ?><th class="n"><?= h($tn) ?> L</th><?php endforeach; ?><th class="n"><?= count($btTanks) > 1 ? 'Combined L' : 'Diesel L' ?></th><th class="n" title="Gross litres against the tanks' capacity">Full</th><th class="n" title="Combined net litres minus the previous day: negative = fuel used, positive = a delivery arrived">Change L</th><th class="n" title="Litres of water found in the tanks">Water L</th></tr></thead>
<tbody>
<?php foreach ($bt as $r): $ch = $r['ch']; ?>
<tr><td><?= h($fd($r['D'])) ?></td><td><?= h($ft($r['tm'])) ?></td><?php if (count($btTanks) > 1) foreach (array_keys($btTanks) as $tn): ?><td class="n"><?= isset($r['tk'][$tn]) ? h(number_format($r['tk'][$tn]['net'])) : '' ?></td><?php endforeach; ?>
<td class="n tot<?= $r['full'] ? '' : ' part' ?>"><?= $r['full'] ? h(number_format($r['c'])) : 'a tank missing' ?></td><td class="n"><?= $r['pct'] === null || !$r['full'] ? '' : h(number_format($r['pct'], 0) . '%') ?></td>
<td class="n <?= $ch !== null && $ch < 0 ? 'neg' : ($ch !== null && $ch > 0 ? 'pos' : '') ?>"><?= $ch === null ? '' : h((round($ch) > 0 ? '+' : '') . number_format($ch)) ?></td><td class="n<?= $r['w'] > 0 ? ' neg' : '' ?>"><?= $r['w'] > 0 ? h(number_format($r['w'])) : '' ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php else: ?><p class="empty"><?= $chg !== '' ? 'No ' . ($chg === 'inc' ? 'increases' : 'decreases') . ' in these dates.' : 'No Brantford inventory readings for these dates.' ?></p><?php endif; ?>
</div>
<div class="fx-card" id="dvBELLEVILLE">
<div class="yd-h">Belleville deliveries &mdash; <?= count($dvRows['BELLEVILLE']) ?></div>
<?php if ($dvErr !== ''): ?><p class="empty" style="margin:0 0 4px"><?= h($dvErr) ?>.</p><?php endif; ?>
<?php if ($dvRows['BELLEVILLE']): ?><div class="table-fill"><table class="yd-t">
<thead><tr><th>Date</th><th>Found from the dips</th><th class="n" title="Delivered litres measured by the rise between two dips plus the litres pumped out in between">Measured L</th><th title="When the delivery was entered in ProFuel (the pump system)">ProFuel</th><th class="n" title="Litres ProFuel recorded for the delivery">ProFuel L</th><th>Supplier</th><th>Invoice</th><th class="n" title="Litres on the invoice">Invoice L</th></tr></thead>
<tbody>
<?php foreach ($dvRows['BELLEVILLE'] as $r): ?>
<tr><td><?= h(date('M j', $r['t'])) ?></td><td><?= $r['when'] ?></td><td class="n"><?= $r['l'] === null ? '' : h(number_format($r['l'])) ?></td><td><?= $r['pf'] ? $pfCellY($r['pf'], $r['t']) : '' ?></td><td class="n"><?= $r['pf'] ? h(number_format((float)$r['pf']['Litres'])) : '' ?></td><td><?= $r['inv'][0] ?></td><td><?= $r['inv'][1] ?></td><td class="n"><?= $r['inv'][2] ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php else: ?><p class="empty">No deliveries in these dates.</p><?php endif; ?>
</div>
<div class="fx-card" id="dvBRANTFORD">
<div class="yd-h">Brantford deliveries &mdash; <?= count($dvRows['BRANTFORD']) ?></div>
<?php if ($dvErr !== ''): ?><p class="empty" style="margin:0 0 4px"><?= h($dvErr) ?>.</p><?php endif; ?>
<?php if ($dvRows['BRANTFORD']): ?><div class="table-fill"><table class="yd-t">
<thead><tr><th>Date</th><th>Tank monitor</th><th class="n" title="Delivered litres measured by the tank monitor">Measured L</th><th title="When the delivery was entered in ProFuel (the pump system)">ProFuel</th><th class="n" title="Litres ProFuel recorded for the delivery">ProFuel L</th><th>Supplier</th><th>Invoice</th><th class="n" title="Litres on the invoice">Invoice L</th></tr></thead>
<tbody>
<?php foreach ($dvRows['BRANTFORD'] as $r): ?>
<tr><td><?= h(date('M j', $r['t'])) ?></td><td><?= $r['when'] ?></td><td class="n"><?= $r['l'] === null ? '' : h(number_format($r['l'])) ?></td><td><?= $r['pf'] ? $pfCellY($r['pf'], $r['t']) : '' ?></td><td class="n"><?= $r['pf'] ? h(number_format((float)$r['pf']['Litres'])) : '' ?></td><td><?= $r['inv'][0] ?></td><td><?= $r['inv'][1] ?></td><td class="n"><?= $r['inv'][2] ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php else: ?><p class="empty">No deliveries in these dates.</p><?php endif; ?>
</div>
</div>
<script>
(function () {
  "use strict";
  var SAVE = <?= json_encode(BASE_URL . '/fuel/yard-dips/save.php') ?>, CAP = <?= YD_TANK_CAPACITY_L ?>;
  var $ = function (i) { return document.getElementById(i); };
  var d = $("ydDate"), t1 = $("ydT1"), t2 = $("ydT2"), note = $("ydNote"), tm = $("ydTime"), msg = $("ydMsg"), tot = $("ydTot");
  function say(t, bad) { msg.textContent = t; msg.style.color = bad ? "#9b2f2a" : "#1f6b3b"; }
  function sum() { var a = parseFloat(t1.value), b = parseFloat(t2.value); tot.innerHTML = "Combined: <b>" + (isNaN(a) || isNaN(b) ? "-" : (Math.round((a + b) * 10) / 10).toLocaleString("en-CA") + " L") + "</b>" + (isNaN(a) || isNaN(b) ? "" : " &middot; " + Math.round((a + b) / (CAP * 2) * 100) + "% full"); }
  t1.addEventListener("input", sum); t2.addEventListener("input", sum);
  function post(data, ok) {
    var b = new URLSearchParams(data);
    fetch(SAVE, { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: b.toString() })
      .then(function (r) { return r.json().catch(function () { return { success: false, error: "Could not save" }; }); })
      .then(function (j) { if (j.success) ok(); else say(j.error || "Could not save", true); })
      .catch(function () { say("Could not save", true); });
  }
  $("ydForm").addEventListener("submit", function (e) {
    e.preventDefault(); if (!t1.value.trim() && !t2.value.trim()) { say("Key in at least one tank", true); return; }
    if (parseFloat(t1.value) > CAP || parseFloat(t2.value) > CAP) { say("A tank holds " + CAP.toLocaleString("en-CA") + " L at most", true); return; }
    say("Saving...", false);
    post({ action: "save", date: d.value, t1: t1.value, t2: t2.value, time: tm.value, note: note.value }, function () { say("Saved", false); location.reload(); });
  });
  var tb = $("ydTable");
  if (tb) tb.addEventListener("click", function (e) {
    var tr = e.target.closest("tr[data-d]"); if (!tr) return;
    if (e.target.classList.contains("ydEdit")) { d.value = tr.getAttribute("data-d"); t1.value = tr.getAttribute("data-t1"); t2.value = tr.getAttribute("data-t2"); tm.value = tr.getAttribute("data-time") || ""; note.value = tr.getAttribute("data-note"); sum(); cancel.style.display = ""; saveBtn.textContent = "Update dips"; say("Editing " + d.value + " - change the litres and press Update dips", false); t1.focus(); }
    if (e.target.classList.contains("ydDel")) { if (confirm("Delete both tank dips for " + tr.getAttribute("data-d") + "?")) post({ action: "delete", date: tr.getAttribute("data-d") }, function () { location.reload(); }); }
  });
  var cancel = $("ydCancel"), saveBtn = $("ydSave");
  function reset() { d.value = <?= json_encode($today) ?>; tm.value = <?= json_encode(date('H:i')) ?>; t1.value = ""; t2.value = ""; note.value = ""; cancel.style.display = "none"; saveBtn.textContent = "Save dips"; sum(); }
  cancel.addEventListener("click", function () { reset(); say("", false); });
})();
</script>
<script>(function () {   // Expand / Collapse on each of the four tiles
  var flow = document.querySelector(".yd-flow"); if (!flow) return;
  Array.prototype.forEach.call(flow.querySelectorAll(":scope > .fx-card"), function (card) {
    var h = card.querySelector(".yd-h"); if (!h) return; var b = document.createElement("button"); b.type = "button"; b.className = "fs-xb"; b.textContent = "Expand"; b.title = "Show this block at full size";
    b.addEventListener("click", function () { var on = !card.classList.contains("yd-xl"); Array.prototype.forEach.call(flow.children, function (c) { c.classList.remove("yd-xl"); var x = c.querySelector(".fs-xb"); if (x) x.textContent = "Expand"; }); if (on) { card.classList.add("yd-xl"); b.textContent = "Collapse"; } flow.classList.toggle("yd-focus", on); });
    h.appendChild(b); });
})();</script>
<script>(function () { var f = document.getElementById("ydRange"); if (f) Array.prototype.forEach.call(f.querySelectorAll("input, select"), function (i) { i.addEventListener("change", function () { f.submit(); }); }); })();</script>
<?php fuel_shell_end(); ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
