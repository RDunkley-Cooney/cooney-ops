<?php
/**
 * Payroll > Overview: the Fuel Overview look (blue menu, header card, one tile per Payroll page showing figures from that page, a Needs attention bar).
 * Read only (report_ro). Broker pay: dbo.BrokerPaySettlement / vBrokerPayLineCheck; driver pay: dbo.vDriverPayCheck; repeats: BrokerPaySettlementDeleted / BrokerPayRepeatConfirm.
 */
$pageTitle = 'Payroll';
require __DIR__ . '/../includes/functions.php';
if (is_file(__DIR__ . '/../includes/hub-side.php')) require_once __DIR__ . '/../includes/hub-side.php';
require_page_access('payroll');
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../includes/payroll-shell.php';   // payroll_menu(); dc_css / dc_side (the Data Check look)
$pdo = get_pdo();
$realToday = date('Y-m-d'); $errs = [];
$one = function (string $sql, array $p = []) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($p); $r = $st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); return $r; };
$fd = function ($s) { $t = strtotime((string)$s); return $t ? date('D, M j', $t) . (date('Y', $t) !== date('Y') ? ', ' . date('Y', $t) : '') : '-'; };
$n0 = function ($v) { return number_format((float)$v); };
$m0 = function ($v) { return ($v < 0 ? '-' : '') . '$' . number_format(abs((float)$v), 0); };
$m2 = function ($v) { return ($v < 0 ? '-' : '') . '$' . number_format(abs((float)$v), 2); };
$stN = 0; $stripDays = []; $to = $realToday;
$tiles = []; $hs = [];
$yr = date('Y');

// ---- 1. Broker Pay: the latest pay period imported ----
$bp = ['P' => '', 'PD' => '', 'U' => 0, 'E' => 0.0, 'D' => 0.0, 'N' => 0.0, 'Rev' => 0, 'Lines' => 0];
try {
    $r = $one("SELECT TOP (1) CONVERT(varchar(10), PayPeriodEnd, 23) AS P FROM dbo.BrokerPaySettlement GROUP BY PayPeriodEnd ORDER BY PayPeriodEnd DESC"); $bp['P'] = (string)($r[0]['P'] ?? '');
    if ($bp['P'] !== '') {
        $r = $one("SELECT MAX(CONVERT(varchar(10), PayDate, 23)) AS PD, COUNT(*) AS U, SUM(TotalEarnings) AS E, SUM(Deductions) AS D, SUM(NetPay) AS N, SUM(PaymentLines) AS L FROM dbo.BrokerPaySettlement WHERE PayPeriodEnd = :p", [':p' => $bp['P']]);
        $bp['PD'] = (string)($r[0]['PD'] ?? ''); $bp['U'] = (int)($r[0]['U'] ?? 0); $bp['E'] = (float)($r[0]['E'] ?? 0); $bp['D'] = (float)($r[0]['D'] ?? 0); $bp['N'] = (float)($r[0]['N'] ?? 0); $bp['Lines'] = (int)($r[0]['L'] ?? 0);
        try { $r = $one("SELECT COUNT(*) AS N FROM dbo.vBrokerPayLineCheck v JOIN dbo.BrokerPaySettlement s ON s.SettlementID = v.SettlementID WHERE s.PayPeriodEnd = :p AND v.[Check Status] NOT IN ('OK', 'No order')", [':p' => $bp['P']]); $bp['Rev'] = (int)($r[0]['N'] ?? 0); } catch (Throwable $e2) { $bp['Rev'] = 0; }
    }
} catch (Throwable $e) { $errs[] = 'Broker Pay: ' . safe_err($e); }
$tiles[] = [BASE_URL . '/payroll/brokers/', 'Broker Pay', $bp['P'] === '' ? 'na' : ($bp['Rev'] > 0 ? 'warn' : 'ok'), $bp['P'] === '' ? 'No data' : ($bp['Rev'] > 0 ? $bp['Rev'] . ' lines to look at' : '✓ Lines check out'), [
    ['Latest pay period ends', $bp['P'] !== '' ? $fd($bp['P']) : '-'], ['Paid', $bp['PD'] !== '' ? $fd($bp['PD']) : '-'], ['Units paid', $n0($bp['U'])], ['Total earnings', $m0($bp['E'])], ['Deductions', $m0($bp['D'])], ['Net pay', $m0($bp['N'])], ['Payment lines', $n0($bp['Lines'])], ['Lines not matching TMW', (string)$bp['Rev'], 'warn']], null, 'payroll-brokers'];
if ($bp['P'] !== '' && $bp['Lines'] > 0) $hs['Broker pay lines checked OK'] = [max(0, $bp['Lines'] - $bp['Rev']), $bp['Lines']];

// ---- 2. Broker Pay Analysis: this year to date ----
$ba = ['P' => 0, 'E' => 0.0, 'D' => 0.0, 'N' => 0.0, 'U' => 0, 'Un' => 0];
try {
    $r = $one("SELECT COUNT(DISTINCT PayPeriodEnd) AS P, SUM(TotalEarnings) AS E, SUM(Deductions) AS D, SUM(NetPay) AS N, COUNT(*) AS U, COUNT(DISTINCT LTRIM(RTRIM(Unit))) AS Un FROM dbo.BrokerPaySettlement WHERE YEAR(PayPeriodEnd) = :y", [':y' => (int)$yr]);
    $ba = ['P' => (int)($r[0]['P'] ?? 0), 'E' => (float)($r[0]['E'] ?? 0), 'D' => (float)($r[0]['D'] ?? 0), 'N' => (float)($r[0]['N'] ?? 0), 'U' => (int)($r[0]['U'] ?? 0), 'Un' => (int)($r[0]['Un'] ?? 0)];
} catch (Throwable $e) { $errs[] = 'Broker Pay Analysis: ' . safe_err($e); }
$tiles[] = [BASE_URL . '/payroll/brokers/analysis.php', 'Broker Pay Analysis', $ba['P'] > 0 ? 'ok' : 'na', $ba['P'] > 0 ? $yr . ' to date' : 'No data', [
    ['Pay periods', (string)$ba['P']], ['Units paid', $n0($ba['Un'])], ['Total earnings', $m0($ba['E'])], ['Deductions', $m0($ba['D'])], ['Net pay', $m0($ba['N'])], ['Average net per unit per period', $ba['U'] > 0 ? $m0($ba['N'] / $ba['U']) : '-']], null, 'payroll-broker-analysis'];

// ---- 3. Pay Repeats to Review ----
$rp = ['Del' => 0, 'Conf' => 0, 'ok' => true];
try { $rp['Del'] = (int)($one("SELECT COUNT(*) AS N FROM dbo.BrokerPaySettlementDeleted")[0]['N'] ?? 0); } catch (Throwable $e) { }
try { $rp['Conf'] = (int)($one("SELECT COUNT(*) AS N FROM dbo.BrokerPayRepeatConfirm")[0]['N'] ?? 0); } catch (Throwable $e) { }
$tiles[] = [BASE_URL . '/payroll/brokers/repeats.php', 'Pay Repeats to Review', 'na', 'Open to scan', [
    ['Repeats confirmed as correct', (string)$rp['Conf']], ['Duplicate pay sheets removed', (string)$rp['Del']]], null, 'payroll-broker-repeats'];

// ---- 4. Driver Pay: the latest pay period, workbook against the Paymate journal ----
$dp = ['P' => '', 'PD' => '', 'Dr' => 0, 'Wb' => 0.0, 'Jn' => 0.0, 'Look' => 0, 'ok' => false];
try {
    $r = $one("SELECT TOP (1) CONVERT(varchar(10), PayPeriodEnd, 23) AS P FROM dbo.vDriverPayCheck GROUP BY PayPeriodEnd ORDER BY PayPeriodEnd DESC"); $dp['P'] = (string)($r[0]['P'] ?? '');
    if ($dp['P'] !== '') {
        $r = $one("SELECT MAX(CONVERT(varchar(10), PayDate, 23)) AS PD, SUM(CASE WHEN Status <> 'Nothing to pay' THEN 1 ELSE 0 END) AS Dr, SUM(ISNULL(WorkbookTotal, 0)) AS Wb, SUM(ISNULL(JournalTotal, 0)) AS Jn,
                   SUM(CASE WHEN Status NOT IN ('OK', 'Nothing to pay', 'Vacation used for insurance') THEN 1 ELSE 0 END) AS Look FROM dbo.vDriverPayCheck WHERE PayPeriodEnd = :p", [':p' => $dp['P']]);
        $dp = ['P' => $dp['P'], 'PD' => (string)($r[0]['PD'] ?? ''), 'Dr' => (int)($r[0]['Dr'] ?? 0), 'Wb' => (float)($r[0]['Wb'] ?? 0), 'Jn' => (float)($r[0]['Jn'] ?? 0), 'Look' => (int)($r[0]['Look'] ?? 0), 'ok' => true];
    }
} catch (Throwable $e) { $errs[] = 'Driver Pay: ' . safe_err($e); }
$tiles[] = [BASE_URL . '/payroll/driver-pay/', 'Driver Pay', !$dp['ok'] ? 'na' : ($dp['Look'] > 0 ? 'warn' : 'ok'), !$dp['ok'] ? 'No data' : ($dp['Look'] > 0 ? $dp['Look'] . ' to look at' : '✓ Workbook matches Paymate'), [
    ['Latest pay period ends', $dp['P'] !== '' ? $fd($dp['P']) : '-'], ['Paid', $dp['PD'] !== '' ? $fd($dp['PD']) : '-'], ['Drivers paid', $n0($dp['Dr'])], ['Workbook total', $m0($dp['Wb'])], ['Paymate total', $m0($dp['Jn'])], ['Difference', $m2($dp['Wb'] - $dp['Jn']), abs($dp['Wb'] - $dp['Jn']) >= 1 ? 'warn' : ''], ['Drivers to look at', (string)$dp['Look'], 'warn']], null, 'payroll-driver-pay'];
if ($dp['ok'] && $dp['Dr'] > 0) $hs['Drivers matching Paymate'] = [max(0, $dp['Dr'] - $dp['Look']), $dp['Dr']];

// ---- 5. Driver Pay Analysis: this year to date ----
$da = ['P' => 0, 'Wb' => 0.0, 'Jn' => 0.0, 'Look' => 0, 'Dr' => 0];
try {
    $r = $one("SELECT COUNT(DISTINCT PayPeriodEnd) AS P, SUM(ISNULL(WorkbookTotal, 0)) AS Wb, SUM(ISNULL(JournalTotal, 0)) AS Jn, SUM(CASE WHEN Status NOT IN ('OK', 'Nothing to pay', 'Vacation used for insurance') THEN 1 ELSE 0 END) AS Look,
                      COUNT(DISTINCT CASE WHEN Status <> 'Nothing to pay' THEN DriverName END) AS Dr FROM dbo.vDriverPayCheck WHERE YEAR(PayPeriodEnd) = :y", [':y' => (int)$yr]);
    $da = ['P' => (int)($r[0]['P'] ?? 0), 'Wb' => (float)($r[0]['Wb'] ?? 0), 'Jn' => (float)($r[0]['Jn'] ?? 0), 'Look' => (int)($r[0]['Look'] ?? 0), 'Dr' => (int)($r[0]['Dr'] ?? 0)];
} catch (Throwable $e) { $errs[] = 'Driver Pay Analysis: ' . safe_err($e); }
$tiles[] = [BASE_URL . '/payroll/driver-pay/analysis.php', 'Driver Pay Analysis', $da['P'] > 0 ? ($da['Look'] > 0 ? 'warn' : 'ok') : 'na', $da['P'] > 0 ? $yr . ' to date' : 'No data', [
    ['Pay periods', (string)$da['P']], ['Drivers paid', $n0($da['Dr'])], ['Workbook total', $m0($da['Wb'])], ['Paymate total', $m0($da['Jn'])], ['Difference', $m2($da['Wb'] - $da['Jn']), abs($da['Wb'] - $da['Jn']) >= 1 ? 'warn' : ''], ['Driver lines still to look at', (string)$da['Look'], 'warn']], null, 'payroll-driver-pay-analysis'];

// ---- 6. Pay Period Imports: how current each import is (a period is paid every 14 days) ----
$im = ['B' => $bp['P'], 'D' => $dp['P'], 'Bn' => 0, 'Dn' => 0];
try { $im['Bn'] = (int)($one("SELECT COUNT(DISTINCT PayPeriodEnd) AS N FROM dbo.BrokerPaySettlement")[0]['N'] ?? 0); } catch (Throwable $e) { }
try { $im['Dn'] = (int)($one("SELECT COUNT(DISTINCT PayPeriodEnd) AS N FROM dbo.vDriverPayCheck")[0]['N'] ?? 0); } catch (Throwable $e) { }
$lateDays = function ($p) use ($realToday) { return $p === '' ? null : (int)floor((strtotime($realToday) - strtotime($p)) / 86400); };
$bLate = $lateDays($im['B']); $dLate = $lateDays($im['D']);   // days since the period ended: a new one ends every 14 days and is paid about 11 days later
$bOld = $bLate !== null && $bLate > 28; $dOld = $dLate !== null && $dLate > 28;
$tiles[] = [BASE_URL . '/payroll/imports.php', 'Pay Period Imports', ($im['B'] === '' && $im['D'] === '') ? 'na' : (($bOld || $dOld) ? 'warn' : 'ok'), ($im['B'] === '' && $im['D'] === '') ? 'No data' : (($bOld || $dOld) ? 'Import looks behind' : '✓ Up to date'), [
    ['Broker pay: latest period', $im['B'] !== '' ? $fd($im['B']) . ' (' . $bLate . ' d ago)' : '-', $bOld ? 'warn' : ''], ['Broker pay: periods imported', (string)$im['Bn']],
    ['Driver pay: latest period', $im['D'] !== '' ? $fd($im['D']) . ' (' . $dLate . ' d ago)' : '-', $dOld ? 'warn' : ''], ['Driver pay: periods imported', (string)$im['Dn']]], null, 'payroll-imports'];
if ($im['B'] !== '') $hs['Broker pay import current'] = [$bOld ? 0 : 1, 1];
if ($im['D'] !== '') $hs['Driver pay import current'] = [$dOld ? 0 : 1, 1];

// ---- 7. Union Contracts ----
$uc = [];
try { $uc = $one("SELECT LocalNo, Status, CONVERT(varchar(10), ExpiryDate, 23) AS X FROM dbo.UnionContract ORDER BY LocalNo"); } catch (Throwable $e) { }   // sql/285 not run yet: the tile says No data
$tiles[] = [BASE_URL . '/payroll/contracts/', 'Union Contracts', $uc ? 'ok' : 'na', $uc ? count($uc) . (count($uc) === 1 ? ' contract' : ' contracts') : 'No data',
    array_map(function ($c) use ($fd) { return ['Local ' . $c['LocalNo'] . ': ' . strtolower((string)$c['Status']), $c['X'] ? 'to ' . $fd($c['X']) : '-']; }, array_slice($uc, 0, 8)) ?: [['Contracts', '0']], null, 'payroll-contracts'];

// ---- Overall payroll health: the average of the shares above that have data ----
$hsFr = []; foreach ($hs as $l0 => [$g0, $t0]) if ($t0 > 0) $hsFr[$l0] = max(0, min(1, $g0 / $t0));
$hsScore = $hsFr ? (int)round(array_sum($hsFr) / count($hsFr) * 100) : 0; $hsTone = !$hsFr ? 'na' : ($hsScore >= 90 ? 'ok' : ($hsScore >= 60 ? 'warn' : 'bad'));
asort($hsFr);
$hsRows = [['Score', $hsScore . ' / 100']]; foreach ($hsFr as $l0 => $f0) { $pc0 = (int)floor($f0 * 100); $hsRows[] = [$l0, $pc0 . '%', $pc0 >= 90 ? 'ok' : ($pc0 >= 60 ? 'warn' : 'bad')]; }
$hsRows = array_slice($hsRows, 0, 6);
array_unshift($tiles, ['', 'Overall payroll health', $hsTone, !$hsFr ? 'No data' : ($hsTone === 'ok' ? '✓ Healthy' : ($hsTone === 'warn' ? 'Fair' : 'Poor')), $hsRows, null, '']);

$self = BASE_URL . '/payroll/';
$breadcrumb = 'Payroll / Overview';
require __DIR__ . '/../includes/header.php';
$ctl = '';
?>
<div class="pp-full"></div>
<?php dc_css(); ?>
<style>
.dbx-body { padding: 8px 12px 14px; display: flex; flex-direction: column; gap: 8px; }
#db.dbx-fit { height: var(--dbh, auto); overflow: hidden; }
#db.dbx-fit > * { flex: none; } #db.dbx-fit > .dbx-grid { flex: 1 1 0; min-height: 0; }
.dbx-pill { font-size: 11px; font-weight: 700; padding: 1px 8px; border-radius: 9px; white-space: nowrap; display: inline-block; } .dbx-pill.bad { background: #f6cfc9; color: #8f2a20; } .dbx-pill.warn { background: #fbeabd; color: #7a5300; } .dbx-pill.ok { background: #cfe9d8; color: #1f5f3a; }
.dbx-strip { display: grid; grid-template-columns: repeat(15, minmax(0, 1fr)); gap: 2px; } .dbx-strip i { display: block; width: auto; min-width: 0; height: 14px; margin: 0; padding: 0; border: 0; border-radius: 2px; background: #e3e7ee; font-style: normal; } .dbx-strip i.ok { background: #5cbd85; } .dbx-strip i.warn { background: #f0c040; } .dbx-strip i.bad { background: #e0604f; }
.dbx-head { background: var(--panel, #fff); border: 1px solid var(--line, #e1e6ef); border-radius: 10px; padding: 0 16px; box-sizing: border-box; height: 52px; min-height: 52px; flex-wrap: nowrap; } .dbx-head h2 small { font-size: 13px; font-weight: 500; color: var(--ink-soft); margin-left: 6px; } .dbx-ctl { display: flex; gap: 10px; margin: 0; } .dbx-ctl label { font-size: 11px; color: var(--ink-soft); display: flex; align-items: center; gap: 5px; } .dbx-ctl select { font-size: 12px; padding: 3px 6px; }
.dbx-head { display: flex; align-items: center; gap: 12px; flex-wrap: nowrap; } .dbx-head .dbx-ctl { margin-left: auto; } .dbx-head h2 { margin: 0 !important; padding: 0 !important; border: 0 !important; font-size: 18px; line-height: 1.2; } .dbx-head h2::before, .dbx-head h2::after { display: none !important; } .dbx-ttl { display: flex; align-items: baseline; gap: 12px; min-width: 0; } .dbx-head h2 { display: flex !important; align-items: baseline; gap: 8px; } .dbx-head h2 small { margin: 0 !important; line-height: 1.2; } .dbx-head > .dim { line-height: 1.2; } .dbx-hist { background: #fdf0d3; border: 1px solid #e8cf8f; color: #8a5a00; border-radius: 8px; padding: 6px 12px; font-size: 12px; } .dbx-head .dbx-pill { font-size: 12px; padding: 3px 11px; }
.dbx-menu { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; } @media (max-width: 1100px) { .dbx-menu { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
.dbx-mt { margin: 0 !important; align-self: stretch; box-sizing: border-box; display: flex; flex-direction: column; gap: 5px; text-decoration: none; color: inherit; background: #fff; border: 1px solid var(--line); border-radius: 8px; padding: 8px 12px 10px; box-shadow: 0 1px 3px rgba(20,40,70,.08); }
.dbx-mt:hover { box-shadow: 0 3px 10px rgba(20,40,70,.16); border-color: var(--accent); } div.dbx-mt:hover { box-shadow: 0 1px 3px rgba(20,40,70,.08); border-color: var(--line); }
#db.dbx-fit > .dbx-menu { flex: 1 1 0; min-height: 0; grid-template-rows: repeat(3, minmax(0, 1fr)); } #db.dbx-fit .dbx-mt { min-height: 0; overflow: hidden; }
.dbx-mt .hd { display: flex; justify-content: space-between; align-items: center; gap: 8px; } .dbx-mt .t { font-size: 12px; font-weight: 700; color: var(--ink-soft); text-transform: uppercase; letter-spacing: .04em; }
.dbx-mt .ch { display: flex; gap: 4px; flex-wrap: wrap; justify-content: flex-end; } .dbx-mt .ch { align-items: center; } .dbx-mt .dbx-pill { line-height: 16px; margin: 0 !important; padding: 1px 8px !important; border: 0 !important; height: auto !important; min-height: 0 !important; align-self: center; } .dbx-mt .r { min-height: 0; padding: 0; display: flex; flex: 1 1 0; align-items: center; justify-content: space-between; font-size: 13px; border-top: 1px solid #eef1f5; } .dbx-mt .r b { font-size: 13px; } .dbx-mt .sl { font-size: 10px; color: var(--ink-soft); line-height: 1; margin-top: 2px; } .dbx-mt .dbx-strip { flex: none; grid-template-columns: repeat(7, minmax(0, 1fr)); } .dbx-mt .dbx-strip i { height: 8px !important; } .dbx-mt .r b { font-variant-numeric: tabular-nums; }
 .dbx-strip i.ok { background: #5cbd85; } .dbx-strip i.warn { background: #f0c040; } .dbx-strip i.bad { background: #e0604f; }
.dbx-fixbar{display:flex; flex-wrap:wrap; align-items:center; gap:4px 6px; background:var(--panel,#fff); border:1px solid var(--line,#e1e6ef); border-radius:10px; padding:4px 12px; min-height:30px; box-sizing:border-box; font-size:12px;} .dbx-fixbar .lbl{font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:#5d6575; margin-right:4px;} .dbx-fixbar.has .lbl{color:#8f2a20;} .dbx-fixbar.none .lbl{color:#1f6b3b;} .dbx-fixbar .chip{border-radius:999px; padding:1px 10px; font-weight:600; text-decoration:none; white-space:nowrap;} .dbx-fixbar .chip.bad{background:#f6cfc9; color:#8f2a20;} .dbx-fixbar .chip.warn{background:#fbeabd; color:#7a5300;} .dbx-fixbar a.chip:hover{filter:brightness(.95);}
.dbx-mt .r{align-items:center !important; box-sizing:border-box;} .dbx-mt .r > span, .dbx-mt .r > b{display:flex; align-items:center; align-self:center; margin:0 !important; padding:0 !important; line-height:1.2 !important; height:auto;} .dbx-mt .r > .dbx-pill{padding:1px 8px !important; line-height:16px !important;}
.dbx-mt .rw{display:block; position:relative; flex:1 1 0; min-height:0; overflow:hidden;} .dbx-mt table.rt{position:absolute; top:0; left:0; width:100%; height:100%; border-collapse:collapse; table-layout:auto; margin:0;} .dbx-mt .rt td{vertical-align:middle !important; padding:0 !important; border:0 !important; border-top:1px solid #eef1f5 !important; font-size:13px; line-height:1.2; background:transparent; color:inherit;} .dbx-mt .rt td.vv{text-align:right; white-space:nowrap; padding-left:8px !important;} .dbx-mt .rt .c{display:inline-block; font-size:13px; line-height:1.2; margin:0; padding:0; font-weight:inherit;} .dbx-mt .rt b.c{font-weight:700; font-variant-numeric:tabular-nums;} .dbx-mt .rt td .dbx-pill{vertical-align:middle;}
.dbx-mt .rt tr.g-bel td.l{border-left:3px solid #2e6db4 !important; padding-left:7px !important;} .dbx-mt .rt tr.g-bra td.l{border-left:3px solid #d98a1c !important; padding-left:7px !important;}   /* Belleville rows blue, Brantford rows amber, as on Yard Dips */
.dbx-mt .rt tr.g-bel + tr.g-bra td{border-top:3px solid #5d6575 !important;}   /* a bold line between the two yards */
.dbx-pill.na { background: #e3e7ee; color: #45506a; }
</style>
<?php dc_side('Payroll', '<rect x="3" y="6" width="18" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/>', payroll_menu(), 'payroll-overview'); ?>
<div class="dbx-body" id="db">
<?php foreach ($errs as $e) echo '<p class="bad">' . h($e) . '</p>'; ?>
<div class="dbx-head"><div class="dbx-ttl"><h2>Overview <small><?= h(date('l, M j')) ?></small></h2><span class="dim">Contains driver names and pay: keep it to the people who need it.</span></div><span style="flex:1"></span><?= $ctl ?></div>
<?php // Needs attention: every tile or row flagged red/amber, as a link to the page where it gets fixed
$fix = [];
foreach ($tiles as [$mh, $mt, $mc, $mp, $mr, $mstrip, $mkey]) {
    $lk = $mh !== '' && ($mkey === '' || user_can_access_page($mkey)) ? $mh : '';
    $rowsFlag = 0;
    foreach ($mr as $mrow) { $tn = $mrow[2] ?? ''; $v = (string)$mrow[1]; if (in_array($tn, ['bad', 'warn'], true) && $v !== '0' && $v !== '-' && $v !== '') { $fix[] = [$tn, $mt . ': ' . $mrow[0] . ' ' . $v, $lk]; $rowsFlag++; } }
    if ($rowsFlag === 0 && in_array($mc, ['bad', 'warn'], true)) $fix[] = [$mc, $mt . ': ' . $mp, $lk];
} ?>
<div class="dbx-fixbar <?= $fix ? 'has' : 'none' ?>"><span class="lbl"><?= $fix ? 'Needs attention (' . count($fix) . ')' : '&#10003; Nothing needs attention' ?></span><?php foreach ($fix as [$ft2, $fx, $fl]): ?><<?= $fl !== '' ? 'a href="' . h($fl) . '"' : 'span' ?> class="chip <?= h($ft2) ?>"><?= h($fx) ?></<?= $fl !== '' ? 'a' : 'span' ?>><?php endforeach; ?></div>
<div class="dbx-menu"><?php foreach ($tiles as [$mh, $mt, $mc, $mp, $mr, $mstrip, $mkey]): $link = $mh !== '' && ($mkey === '' || user_can_access_page($mkey)); ?><<?= $link ? 'a' : 'div' ?> class="dbx-mt <?= h($mc) ?>"<?php if ($link): ?> href="<?= h($mh) ?>"<?php endif; ?>><span class="hd"><span class="t"><?= h($mt) ?></span><span class="dbx-pill <?= h($mc) ?>"><?= h($mp) ?></span></span>
<span class="rw"><table class="rt"><tbody><?php foreach ($mr as $mrow): $ml = $mrow[0]; $mv2 = $mrow[1]; $mtn = $mrow[2] ?? ''; ?><tr<?= !empty($mrow[3]) ? ' class="g-' . h($mrow[3]) . '"' : '' ?> style="height:<?= number_format(100 / max(1, count($mr)), 3, '.', '') ?>%"><td class="l"><span class="c"><?= h($ml) ?></span></td><td class="vv"><?php if ($mtn !== '' && ((string)$mv2 !== '0' || in_array($mtn, ['bad', 'warn'], true))): ?><span class="dbx-pill <?= h((string)$mv2 !== '0' ? $mtn : 'ok') ?>"><?= h((string)$mv2) ?></span><?php else: ?><b class="c"><?= h((string)$mv2) ?></b><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></span>
<?php if ($mstrip): ?><span class="sl">Last <?= (int)$stN ?> days, to <?= h(date('M j', strtotime($to))) ?></span><span class="dbx-strip" style="grid-template-columns:repeat(<?= (int)$stN ?>,minmax(0,1fr))"><?php foreach ($stripDays as $d) echo '<i class="' . h($mstrip[$d] ?? 'none') . '" title="' . h(date('D M j', strtotime($d))) . '"></i>'; ?></span><?php else: ?><span class="sl"><?= $mt === 'Overall payroll health' ? 'Follows the dates chosen, plus where things stand now' : ($mt === 'Fuel Reconciliation' || $mt === 'Yard Fuel Check' ? 'Follows the dates chosen' : ($mt === 'Chargeback by terminal' ? 'This year to date: the dates do not change this' : 'Where things stand now: the dates do not change this')) ?></span><?php endif; ?></<?= $link ? 'a' : 'div' ?>><?php endforeach; ?></div>
</div></div></div>
<script>(function () { var f = document.getElementById("fxForm"); if (f) Array.prototype.forEach.call(f.querySelectorAll("input"), function (i) { i.addEventListener("change", function () { f.submit(); }); }); })();</script>
<script>(function () { var db = document.getElementById("db"); if (!db) return;
  function fit() { if (window.innerWidth >= 1100 && window.innerHeight >= 620) { db.classList.remove("dbx-fit"); db.style.removeProperty("--dbh"); var top = db.getBoundingClientRect().top + window.pageYOffset; db.style.setProperty("--dbh", Math.max(520, window.innerHeight - top - 14) + "px"); db.classList.add("dbx-fit"); } else { db.classList.remove("dbx-fit"); } }
  fit(); window.addEventListener("resize", fit); window.addEventListener("load", fit); })();</script>
<script>(function () {
  // Optically centre each row's text: put the middle of the capital letters (not the font's line box) on the middle of the row, whatever font the browser ends up using.
  var cv = document.createElement("canvas").getContext("2d");
  function one(el) {
    var cs = getComputedStyle(el); el.style.transform = "";
    cv.font = cs.fontStyle + " " + cs.fontWeight + " " + cs.fontSize + " " + cs.fontFamily;
    var m = cv.measureText("H"); if (!m.fontBoundingBoxAscent || !m.actualBoundingBoxAscent) return;
    var fa = m.fontBoundingBoxAscent, fd = m.fontBoundingBoxDescent, cap = m.actualBoundingBoxAscent;
    var lh = parseFloat(cs.lineHeight); if (isNaN(lh)) lh = fa + fd;
    var base = (lh - (fa + fd)) / 2 + fa;              // baseline, measured down from the top of the line box
    var off = (base - cap / 2) - lh / 2;               // how far the capitals' middle sits below the box middle
    if (Math.abs(off) > 0.2) el.style.transform = "translateY(" + (-off).toFixed(2) + "px)";
  }
  function all() { Array.prototype.forEach.call(document.querySelectorAll(".dbx-mt .rt .c"), one); }
  all(); window.addEventListener("load", all); if (document.fonts && document.fonts.ready) document.fonts.ready.then(all);
})();</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
