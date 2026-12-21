<?php
/**
 * Executive Summary - Maintenance -- one page per month, quarter or year to date for Maintenance, built to be read at
 * a glance and printed (letter, landscape). Same layout and period choices as Executive Summary - Operations.
 *   - PM items completed and how many were on time: dbo.PMHistory (true history for any month)
 *   - PM / annual-safety status and open work orders at period end: dbo.MaintenanceSnapshot (sql/78, one row per day;
 *     history starts the day the nightly capture is first scheduled). The current month falls back to live numbers
 *     from dbo.PMDue / dbo.OpenWorkOrders when no snapshot exists yet.
 * There is no repair-cost source in the database, so maintenance cost is shown as not connected.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('executive-maintenance');
require __DIR__ . '/../../maintenance/_asset.php';

$curMonth = (new DateTime('today'))->format('Y-m');
$isYtd = (($_GET['m'] ?? '') === 'ytd');           // year to date: January 1 through the end of the last full month, against the same months last year
// A quarter ("2026-Q3"): that quarter's months so far, against the prior quarter and the same quarter last year.
$qParam = (!$isYtd && preg_match('/^(\d{4})-Q([1-4])$/', $_GET['m'] ?? '', $qm)) ? $qm[0] : '';
$qStart = $qEnd = null;
if ($qParam !== '') {
    $qStart = sprintf('%04d-%02d', (int)$qm[1], ((int)$qm[2] - 1) * 3 + 1);
    $qEnd = sprintf('%04d-%02d', (int)$qm[1], (int)$qm[2] * 3);
    if ($qStart > $curMonth) { $qParam = ''; }
}
$sel = $isYtd ? (new DateTime('first day of last month'))->format('Y-m') : ($qParam !== '' ? min($qEnd, $curMonth) : ((isset($_GET['m']) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $_GET['m'])) ? $_GET['m'] : (new DateTime('first day of last month'))->format('Y-m')));
if ($sel > $curMonth) $sel = $curMonth;
$selStart = new DateTime($sel . '-01');
$selEnd = (clone $selStart)->modify('last day of this month');
// A month: 13 months, same month last year .. the selected month. Year to date: January of last year .. this month.
$firstMonth = $isYtd ? new DateTime((((int)$selStart->format('Y')) - 1) . '-01-01')
    : ($qParam !== '' ? (new DateTime($qStart . '-01'))->modify('-12 months') : (clone $selStart)->modify('-12 months'));
$months = [];
for ($d = clone $firstMonth; $d->format('Y-m') <= $sel; $d->modify('+1 month')) $months[] = $d->format('Y-m');

$maint = ['months' => [], 'snapErr' => null, 'histErr' => null, 'liveErr' => null];
foreach ($months as $m) $maint['months'][$m] = ['pmDone' => null, 'pmOnTime' => null, 'pmLate' => null, 'avgLate' => null, 'snap' => null, 'live' => false];

try {
    $pdo = get_pdo();
    $num = function ($v) { return $v === null ? null : (float)$v; };

    // ---- PM items completed per month (dbo.PMHistory) ----
    try {
        $stmt = $pdo->prepare("
            SELECT h.[Unit], h.[Unit Type], CONVERT(varchar(7), h.[Completed Date], 120) AS Mth, h.[Days Late],
                   " . asset_select_sql() . "
            FROM dbo.PMHistory h
            " . asset_apply_sql('h') . "
            WHERE h.[Completed Date] >= :a AND h.[Completed Date] < DATEADD(day, 1, CAST(:b AS date))");
        $stmt->execute([':a' => $firstMonth->format('Y-m-d'), ':b' => $selEnd->format('Y-m-d')]);
        $agg = [];
        foreach ($stmt->fetchAll() as $r) {
            if (!asset_keep($r)) continue;
            $k = $r['Mth'];
            if (!isset($maint['months'][$k])) continue;
            $a = &$agg[$k];
            if ($a === null) $a = ['n' => 0, 'on' => 0, 'late' => 0, 'lateDays' => 0];
            $a['n']++;
            $dl = $num($r['Days Late']);
            if ($dl !== null) { if ($dl > 0) { $a['late']++; $a['lateDays'] += $dl; } else $a['on']++; }
            unset($a);
        }
        foreach ($maint['months'] as $k => &$mm) {
            $a = $agg[$k] ?? ['n' => 0, 'on' => 0, 'late' => 0, 'lateDays' => 0];
            $mm['pmDone'] = $a['n']; $mm['pmOnTime'] = $a['on']; $mm['pmLate'] = $a['late'];
            $mm['avgLate'] = $a['late'] ? round($a['lateDays'] / $a['late'], 1) : null;
        }
        unset($mm);
    } catch (Throwable $e) { $maint['histErr'] = safe_err($e); }

    // ---- Month-end position (dbo.MaintenanceSnapshot): the last snapshot on or before each month end ----
    try {
        $stmt = $pdo->prepare("SELECT CONVERT(varchar(10), SnapshotDate, 120) AS d, * FROM dbo.MaintenanceSnapshot
                               WHERE SnapshotDate >= :a AND SnapshotDate <= :b ORDER BY SnapshotDate");
        $stmt->execute([':a' => $firstMonth->format('Y-m-d'), ':b' => $selEnd->format('Y-m-d')]);
        foreach ($stmt->fetchAll() as $r) {
            $k = substr($r['d'], 0, 7);
            if (!isset($maint['months'][$k])) continue;
            $maint['months'][$k]['snap'] = [
                'date' => $r['d'], 'pmItems' => (int)$r['PmItems'], 'pmUnits' => (int)$r['PmUnits'], 'pmOverdue' => (int)$r['PmOverdue'],
                'pmDueSoon' => (int)$r['PmDueSoon'], 'pmOk' => (int)$r['PmOk'], 'annItems' => (int)$r['AnnualItems'],
                'annOverdue' => (int)$r['AnnualOverdue'], 'annDueSoon' => (int)$r['AnnualDueSoon'], 'wo' => (int)$r['OpenWOs'],
                'woUnits' => (int)$r['OpenWOUnits'], 'wo30' => (int)$r['OpenWOOver30'], 'wo60' => (int)$r['OpenWOOver60'],
                'wo90' => (int)$r['OpenWOOver90'], 'woAvg' => $num($r['OpenWOAvgDays']),
            ];
        }
    } catch (Throwable $e) { $maint['snapErr'] = safe_err($e); }

    // ---- Current month with no snapshot yet: live numbers from PMDue / OpenWorkOrders ----
    if ($sel === $curMonth && $maint['months'][$sel]['snap'] === null) {
        try {
            $pmN = 0; $units = []; $ov = 0; $ds = 0; $ok = 0; $aN = 0; $aOv = 0; $aDs = 0;
            $stmt = $pdo->query("SELECT a.[Unit], a.[Unit Type], a.[Component], a.[Due %], " . asset_select_sql() . "
                                 FROM dbo.PMDue a " . asset_apply_sql('a'));
            foreach ($stmt->fetchAll() as $r) {
                if (!asset_keep($r)) continue;
                $pmN++; $units[trim((string)$r['Unit'])] = 1;
                $p = $num($r['Due %']); $isA = stripos((string)$r['Component'], 'annual') !== false;
                if ($isA) $aN++;
                if ($p === null) continue;
                if ($p > 100) { $ov++; if ($isA) $aOv++; } elseif ($p >= 90) { $ds++; if ($isA) $aDs++; } else $ok++;
            }
            $w = $pdo->query("SELECT COUNT(*) AS n, COUNT(DISTINCT [Unit]) AS u,
                                     SUM(CASE WHEN [Days Open] > 30 THEN 1 ELSE 0 END) AS o30, SUM(CASE WHEN [Days Open] > 60 THEN 1 ELSE 0 END) AS o60,
                                     SUM(CASE WHEN [Days Open] > 90 THEN 1 ELSE 0 END) AS o90, AVG(CAST([Days Open] AS float)) AS av
                              FROM dbo.OpenWorkOrders")->fetch();
            $maint['months'][$sel]['snap'] = [
                'date' => (new DateTime('today'))->format('Y-m-d'), 'pmItems' => $pmN, 'pmUnits' => count($units), 'pmOverdue' => $ov, 'pmDueSoon' => $ds, 'pmOk' => $ok,
                'annItems' => $aN, 'annOverdue' => $aOv, 'annDueSoon' => $aDs, 'wo' => (int)$w['n'], 'woUnits' => (int)$w['u'],
                'wo30' => (int)$w['o30'], 'wo60' => (int)$w['o60'], 'wo90' => (int)$w['o90'], 'woAvg' => $w['av'] === null ? null : round((float)$w['av'], 1),
            ];
            $maint['months'][$sel]['live'] = true;
        } catch (Throwable $e) { $maint['liveErr'] = safe_err($e); }
    }
} catch (Throwable $e) {
    $maint['histErr'] = $maint['snapErr'] = safe_err($e);
}
$breadcrumb = '<a href="' . BASE_URL . '/executive/">Executive Summaries</a> / Maintenance';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Executive Summary - Maintenance</title>
<style>
  :root{
    --navy:#12233d; --amber:#e8964a; --amber2:#c9762c; --green2:#2c6e46; --red:#c1443f;
    --paper:#f4f2ec; --ink:#1b2430; --muted:#5c6b82; --line:#e4e0d6; --card:#fff;
  }
  *{box-sizing:border-box;}
  body{margin:0; background:var(--paper); color:var(--ink); font-family:'Helvetica Neue',Arial,sans-serif;}
  .topbar{
    background:#17212B; color:#fff; padding:10.5px 24px; display:flex; align-items:baseline; gap:16px;
    font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
  }
  .topbar-home{ color:#fff; text-decoration:none; font-weight:600; letter-spacing:.01em; }
  .topbar .breadcrumb{ color:#C7D2DB; font-size:13px; }
  .topbar .breadcrumb a{ color:#C7D2DB; text-decoration:none; } .topbar .breadcrumb a:hover{ color:#fff; }
  .wrap{max-width:none; margin:0; padding:28px 24px 30px;}
  .head{display:flex; align-items:flex-end; justify-content:space-between; gap:16px; flex-wrap:wrap; margin-bottom:16px;}
  h1{font-family:'Iowan Old Style','Georgia',serif; font-size:32px; font-weight:700; margin:0 0 4px; color:var(--navy);}
  .subtitle{font-size:14px; color:var(--muted); margin:0;}
  .controls{display:flex; gap:10px; align-items:center;}
  .controls select, .controls button{font:inherit; font-size:14px; padding:7px 10px; border:1px solid var(--line); border-radius:8px; background:#fff; color:var(--ink);}
  .controls button{cursor:pointer; background:var(--navy); color:#fff; border-color:var(--navy);}
  .kpis{display:grid; grid-template-columns:repeat(4, 1fr); gap:12px; margin-bottom:14px;}
  .kpi{background:var(--card); border-radius:12px; padding:12px 14px; box-shadow:0 1px 3px rgba(18,35,61,.08); min-width:0;}
  .kpi .k{font-size:11px; letter-spacing:.06em; text-transform:uppercase; color:var(--muted); font-weight:700;}
  .kpi .v{font-family:'Iowan Old Style','Georgia',serif; font-size:28px; font-weight:700; color:var(--navy); margin:2px 0;}
  .kpi.lead{border-top:3px solid var(--amber);}
  .kpi .d{font-size:12px; color:var(--muted); line-height:1.5;}
  .kpi svg{display:block; margin-top:6px; width:100%; height:26px;}
  .up{color:var(--green2); font-weight:700;} .down{color:var(--red); font-weight:700;} .flat{color:var(--muted);}
  .cols{display:grid; grid-template-columns:repeat(4, 1fr); gap:12px;}
  .col{background:var(--card); border-radius:12px; padding:14px 16px; box-shadow:0 1px 3px rgba(18,35,61,.08); min-width:0;}
  .col h2{font-family:'Iowan Old Style','Georgia',serif; font-size:18px; margin:0 0 8px; color:var(--navy); padding-bottom:6px; border-bottom:2px solid var(--amber);}
  .col h3{font-size:11px; letter-spacing:.06em; text-transform:uppercase; color:var(--muted); margin:12px 0 4px;}
  table{width:100%; border-collapse:collapse; font-size:13px;}
  td, th{padding:3px 0; text-align:left; vertical-align:baseline;}
  td.n, th.n{text-align:right; font-variant-numeric:tabular-nums; white-space:nowrap; padding-left:8px;}
  td.name{overflow:hidden; text-overflow:ellipsis; max-width:170px; white-space:nowrap;}
  .bar{height:5px; background:#e9e5da; border-radius:3px; margin:0 0 4px;}
  .bar i{display:block; height:5px; background:var(--navy); border-radius:3px;}
  .watch{background:var(--card); border-radius:12px; padding:12px 16px; margin-top:12px; box-shadow:0 1px 3px rgba(18,35,61,.08);}
  .watch h2{font-family:'Iowan Old Style','Georgia',serif; font-size:16px; margin:0 0 6px; color:var(--navy);}
  .watch ul{margin:0; padding-left:18px; font-size:13px; line-height:1.55;}
  .note{font-size:12px; color:var(--muted); line-height:1.45; margin-top:8px;}
  tr.gap td{padding-top:10px;}
  .msg{font-size:13px; color:var(--muted); background:#faf8f2; border:1px dashed var(--line); border-radius:8px; padding:10px;}
  .foot{margin-top:10px; font-size:11px; color:var(--muted);}
  @media (max-width:1300px){ .cols{grid-template-columns:repeat(2, 1fr);} }
  @media (max-width:1000px){ .kpis{grid-template-columns:repeat(2, 1fr);} .cols{grid-template-columns:1fr;} }
  @media print{
    @page{size:letter landscape; margin:8mm;}
    body{background:#fff; -webkit-print-color-adjust:exact; print-color-adjust:exact; font-size:11px;}
    .topbar, .controls{display:none;}
    .wrap{max-width:none; padding:0;}
    h1{font-size:24px;}
    .kpi, .col, .watch{box-shadow:none; border:1px solid var(--line); break-inside:avoid;}
    .kpi .v{font-size:22px;}
    table{font-size:10.5px;}
    td, th{padding:1px 0;}
    .head{margin-bottom:6px;} h1{margin:0;} .subtitle{font-size:12px;}
    .kpis, .cols{gap:8px; margin-bottom:8px;} .kpi{padding:8px 10px;} .col{padding:8px 12px;} .col h2{font-size:15px; margin-bottom:4px;}
    .col h3{margin:7px 0 2px;} .bar{margin:0 0 2px;} .watch{margin-top:8px; padding:8px 12px;} .watch ul{font-size:11px; line-height:1.4;}
    .msg{padding:6px;} .foot{margin-top:4px;}
    .cols, .kpis{grid-template-columns:repeat(4, 1fr);}
    body{font-size:10px;} table{font-size:9.5px;} .kpi .d, .note{font-size:9.5px; line-height:1.35;} .kpi .k, .col h3{font-size:8.5px; letter-spacing:.04em;}
    .kpi .v{font-size:19px;} .kpi svg{height:18px; margin-top:3px;} .col h2{font-size:13px;} td.name{max-width:105px;}
    .kpi{padding:6px 8px;} .col{padding:6px 9px;} .col h3{margin:5px 0 1px;} .bar{height:4px; margin:0 0 1px;} tr.gap td{padding-top:5px;}
    .watch h2{font-size:13px; margin-bottom:3px;} .watch ul{font-size:10px; line-height:1.3;} .foot{font-size:9px;} h1{font-size:20px;}
  }
</style>
</head>
<body>
<header class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><?= $breadcrumb ?></nav>
</header>
<div class="wrap">
  <div class="head">
    <div>
      <h1>Executive Summary - Maintenance</h1>
      <p class="subtitle" id="sub"></p>
    </div>
    <form class="controls" method="get">
      <label for="m" class="note">Period</label>
      <select id="m" name="m" onchange="this.form.submit()">
        <option value="ytd"<?= $isYtd ? ' selected' : '' ?>>Year to date (through <?= h((new DateTime('first day of last month'))->format('F Y')) ?>)</option>
        <optgroup label="Quarters">
        <?php
        $qy = (int)(new DateTime('today'))->format('Y'); $qq = (int)ceil((int)(new DateTime('today'))->format('n') / 3);
        for ($i = 0; $i < 12; $i++) {
            $v = $qy . '-Q' . $qq;
            echo '<option value="' . h($v) . '"' . ($qParam === $v ? ' selected' : '') . '>Q' . $qq . ' ' . $qy . ($i === 0 ? ' (to date)' : '') . '</option>';
            if (--$qq < 1) { $qq = 4; $qy--; }
        }
        ?>
        </optgroup>
        <optgroup label="Months">
        <?php
        $opt = new DateTime($curMonth . '-01');
        for ($i = 0; $i < 36; $i++, $opt->modify('-1 month')) {
            $v = $opt->format('Y-m');
            echo '<option value="' . h($v) . '"' . (!$isYtd && $qParam === '' && $v === $sel ? ' selected' : '') . '>' . h($opt->format('F Y')) . ($v === $curMonth ? ' (to date)' : '') . '</option>';
        }
        ?>
        </optgroup>
      </select>
      <button type="button" onclick="window.print()">Print / PDF</button>
    </form>
  </div>

  <div class="kpis" id="kpis"></div>
  <div class="cols">
    <section class="col" id="colPm"><h2>PM Compliance</h2></section>
    <section class="col" id="colPos"><h2>PM &amp; Annual Safety</h2></section>
    <section class="col" id="colWo"><h2>Open Work Orders</h2></section>
    <section class="col" id="colCost"><h2>Maintenance Cost</h2></section>
  </div>
  <div class="watch"><h2>Watch items</h2><ul id="watch"><li class="note">Loading&hellip;</li></ul></div>
  <div class="foot" id="foot"></div>
</div>

<div id="cfg" hidden data-sel="<?= h($sel) ?>" data-ytd="<?= $isYtd ? '1' : '0' ?>" data-q="<?= h($qParam) ?>" data-today="<?= h((new DateTime('today'))->format('Y-m-d')) ?>" data-cur="<?= h($curMonth) ?>" data-months="<?= h(json_encode($months)) ?>" data-maint="<?= h(json_encode($maint)) ?>" data-base="<?= h(rtrim(BASE_URL, '/')) ?>" data-fend="<?= h($selEnd->format('Y-m-d')) ?>"></div>
<script>
(function () {
  var CFG = document.getElementById('cfg').dataset;
  var SEL = CFG.sel, CUR = CFG.cur, ALLM = JSON.parse(CFG.months), MAINT = JSON.parse(CFG.maint), BASE = CFG.base;
  var YTD = CFG.ytd === '1', TODAY = CFG.today;
  var MONTHS = ALLM.slice(-13);                              // the 12 month trend lines
  var FSTART = ALLM[0] + '-01', FEND = CFG.fend;
  var PRIOR = MONTHS[11], LASTYEAR = MONTHS[0];
  var CURY = SEL.slice(0, 4), LYY = String(Number(CURY) - 1);
  // The period being reported and what it is compared with: one month vs the prior month, or year to date vs the same period last year.
  var QTR = CFG.q || '', QY = QTR.slice(0, 4), QN = Number(QTR.slice(6) || 0);
  function qMonths(y, n){ var a = []; for (var i = 1; i <= 3; i++) a.push(y + '-' + String((n - 1) * 3 + i).padStart(2, '0')); return a; }
  function inAll(a){ return a.filter(function (k) { return ALLM.indexOf(k) >= 0; }); }
  var curKeys, cmpKeys, lyKeys;
  if (YTD) {
    curKeys = ALLM.filter(function (k) { return k.slice(0, 4) === CURY; });
    cmpKeys = ALLM.filter(function (k) { return k.slice(0, 4) === LYY && k.slice(5) <= SEL.slice(5); }); lyKeys = cmpKeys;
  } else if (QTR) {
    curKeys = inAll(qMonths(QY, QN)).filter(function (k) { return k <= SEL; });
    var pqY = QN === 1 ? String(Number(QY) - 1) : QY, pqN = QN === 1 ? 4 : QN - 1;
    cmpKeys = inAll(qMonths(pqY, pqN)); lyKeys = inAll(qMonths(String(Number(QY) - 1), QN)).filter(function (k) { return k.slice(5) <= SEL.slice(5); });
  } else { curKeys = [SEL]; cmpKeys = [PRIOR]; lyKeys = [LASTYEAR]; }

  function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function $(id){ return document.getElementById(id); }
  function money(v){ if (v == null) return '—'; var a = Math.abs(v); return (v < 0 ? '-' : '') + '$' + (a >= 1e6 ? (a / 1e6).toFixed(2) + 'M' : a >= 1e4 ? Math.round(a / 1e3) + 'K' : Math.round(a).toLocaleString()); }
  function int(v){ return v == null ? '—' : Math.round(v).toLocaleString(); }
  function pct(v, d){ return v == null ? '—' : v.toFixed(d == null ? 1 : d) + '%'; }
  var CURL, CMPL, VSP;
  function monthName(k){ var m = ['January','February','March','April','May','June','July','August','September','October','November','December']; return m[Number(k.slice(5, 7)) - 1] + ' ' + k.slice(0, 4); }
  // change vs a comparison value; goodUp = true when an increase is good
  function delta(cur, prev, goodUp, label){
    if (cur == null || prev == null || prev === 0) return '';
    var p = (cur - prev) / Math.abs(prev) * 100, cls = Math.abs(p) < 0.5 ? 'flat' : ((p > 0) === goodUp ? 'up' : 'down');
    return '<span class="' + cls + '">' + (p > 0 ? '▲ ' : p < 0 ? '▼ ' : '') + Math.abs(p).toFixed(1) + '%</span> ' + label;
  }
  function spark(vals){
    var pts = vals.map(function (v, i) { return v == null ? null : [i, v]; }).filter(Boolean);
    if (pts.length < 2) return '';
    var lo = Math.min.apply(null, pts.map(function (p) { return p[1]; })), hi = Math.max.apply(null, pts.map(function (p) { return p[1]; }));
    var W = 200, H = 26, n = vals.length - 1, rng = hi - lo || 1;
    var xy = pts.map(function (p) { return [(p[0] / n * (W - 6) + 3), H - 3 - (p[1] - lo) / rng * (H - 6)]; });
    var last = xy[xy.length - 1];
    return '<svg viewBox="0 0 ' + W + ' ' + H + '" preserveAspectRatio="none" role="img" aria-label="12 month trend"><polyline fill="none" stroke="#12233d" stroke-width="2" stroke-linejoin="round" points="' +
      xy.map(function (p) { return p[0].toFixed(1) + ',' + p[1].toFixed(1); }).join(' ') + '"/><circle cx="' + last[0].toFixed(1) + '" cy="' + last[1].toFixed(1) + '" r="3" fill="#c9762c"/></svg>';
  }
  function noAccess(what, status){ return '<div class="msg">' + (status === 401 || status === 403 ? 'You do not have access to ' + esc(what) + '.' : esc(what) + ' could not be loaded.') + '</div>'; }

  var YL = QTR ? 'Q' + QN + ' ' + (Number(QY) - 1) : monthName(LASTYEAR);
  var YR = 'Jan\u2013' + monthName(SEL).slice(0, 3);
  CURL = YTD ? 'Year to date, ' + YR + ' ' + CURY : QTR ? 'Q' + QN + ' ' + QY + (SEL === CUR ? ' to date' : '') : monthName(SEL);
  CMPL = YTD ? YR + ' ' + LYY : QTR ? 'Q' + (QN === 1 ? 4 : QN - 1) + ' ' + (QN === 1 ? Number(QY) - 1 : QY) : monthName(PRIOR);
  VSP = YTD ? 'vs last year' : QTR ? 'vs prior quarter' : 'vs prior month';
  $('sub').textContent = QTR ? CURL + ' \u2022 compared with ' + CMPL + ' and ' + YL : YTD ? 'Year to date ' + CURY + ' (January 1 to ' + monthName(SEL).split(' ')[0] + ' ' + FEND.slice(8).replace(/^0/, '') + ') \u2022 compared with ' + YR + ' ' + LYY
    : monthName(SEL) + (SEL === CUR ? ' (month to date)' : '') + ' \u2022 compared with ' + monthName(PRIOR) + ' and ' + monthName(LASTYEAR);

  var kp = { pm: null, over: null, ann: null, wo: null };   // KPI tile html
  var watch = [];

  var mm = MAINT.months;
  function sumM(keys){
    var o = { pmDone: 0, pmOnTime: 0, pmLate: 0, lateDays: 0 };
    keys.forEach(function (k) { var m = mm[k]; if (!m) return; o.pmDone += m.pmDone || 0; o.pmOnTime += m.pmOnTime || 0; o.pmLate += m.pmLate || 0; o.lateDays += (m.avgLate || 0) * (m.pmLate || 0); });
    o.avgLate = o.pmLate ? Math.round(o.lateDays / o.pmLate * 10) / 10 : null;
    return o;
  }
  function onTimePct(o){ var d = (o.pmOnTime || 0) + (o.pmLate || 0); return d ? o.pmOnTime / d * 100 : null; }
  function snapOf(keys){ var k = keys[keys.length - 1]; return k && mm[k] ? mm[k].snap : null; }
  var c = sumM(curKeys), p = sumM(cmpKeys), y = YTD ? p : sumM(lyKeys);
  var live = !!(mm[SEL] && mm[SEL].live);
  var sn = (mm[SEL] || {}).snap, sp = snapOf(cmpKeys), sy = YTD ? sp : snapOf(lyKeys);
  function v(o, f){ return o ? f(o) : null; }
  var ot = onTimePct(c), pot = onTimePct(p), yot = onTimePct(y);
  var rowsOf = function (f, fmt) { return '<tr><td>' + esc(CURL) + '</td><td class="n"><b>' + fmt(v(sn, f)) + '</b></td></tr>' +
    '<tr><td>' + esc(CMPL) + '</td><td class="n">' + fmt(v(sp, f)) + '</td></tr>' + (YTD ? '' : '<tr><td>' + esc(YL) + '</td><td class="n">' + fmt(v(sy, f)) + '</td></tr>'); };
  var noSnap = '<div class="msg">' + (MAINT.snapErr ? 'The snapshot table is not set up yet (run sql/78).' : 'No snapshot was captured for this period.') + '</div>';
  var snapNote = function (extra) { return '<div class="note">' + extra + (sn ? (live ? ' Live numbers; period end is captured once the nightly snapshot is running.' : ' As of ' + esc(sn.date) + '.') : '') + '</div>'; };

  // PM compliance (history)
  if (MAINT.histErr) $('colPm').innerHTML = '<h2>PM Compliance</h2><div class="msg">PM history could not be loaded.</div>';
  else $('colPm').innerHTML = '<h2>PM Compliance</h2><h3>PM completed on time</h3><table><tr><td>' + esc(CURL) + '</td><td class="n"><b>' + pct(ot) + '</b></td></tr>' +
    '<tr><td>' + esc(CMPL) + '</td><td class="n">' + pct(pot) + '</td></tr>' + (YTD ? '' : '<tr><td>' + esc(YL) + '</td><td class="n">' + pct(yot) + '</td></tr>') +
    '<tr class="gap"><td>PM items completed</td><td class="n">' + int(c.pmDone) + '</td></tr>' +
    '<tr><td>Completed on time</td><td class="n">' + int(c.pmOnTime) + '</td></tr>' +
    '<tr><td>Completed late</td><td class="n">' + int(c.pmLate) + '</td></tr>' +
    '<tr><td>Average days late</td><td class="n">' + (c.avgLate == null ? '—' : c.avgLate) + '</td></tr></table>' +
    '<div class="note">' + delta(ot, pot, true, 'on-time ' + VSP) + (YTD ? '' : '<br>' + delta(ot, yot, true, 'on-time vs last year')) +
    '<br>' + delta(c.pmDone, p.pmDone, true, 'items completed ' + VSP) + (YTD ? '' : '<br>' + delta(c.pmDone, y.pmDone, true, 'items completed vs last year')) + '</div>';

  // PM & annual safety position
  $('colPos').innerHTML = '<h2>PM &amp; Annual Safety</h2>' + (!sn ? noSnap :
    '<h3>PM items overdue</h3><table>' + rowsOf(function (o) { return o.pmOverdue; }, int) +
    '<tr class="gap"><td>PM items in scope</td><td class="n">' + int(sn.pmItems) + ' on ' + int(sn.pmUnits) + ' units</td></tr>' +
    '<tr><td>Overdue as % of items</td><td class="n">' + (sn.pmItems ? pct(sn.pmOverdue / sn.pmItems * 100) : '—') + '</td></tr>' +
    '<tr><td>PM items due soon</td><td class="n">' + int(sn.pmDueSoon) + '</td></tr></table>' +
    '<h3>Annual safeties overdue</h3><table>' + rowsOf(function (o) { return o.annOverdue; }, int) +
    '<tr class="gap"><td>Annual safeties in scope</td><td class="n">' + int(sn.annItems) + '</td></tr>' +
    '<tr><td>Annual safeties due soon</td><td class="n">' + int(sn.annDueSoon) + '</td></tr></table>' +
    snapNote(delta(sn.pmOverdue, sp && sp.pmOverdue, false, 'PM overdue ' + VSP) + (YTD ? '' : '<br>' + delta(sn.pmOverdue, sy && sy.pmOverdue, false, 'PM overdue vs last year')) +
      '<br>' + delta(sn.annOverdue, sp && sp.annOverdue, false, 'annual overdue ' + VSP) + (YTD ? '' : '<br>' + delta(sn.annOverdue, sy && sy.annOverdue, false, 'annual overdue vs last year')) + '<br>'));

  // Open work orders
  $('colWo').innerHTML = '<h2>Open Work Orders</h2>' + (!sn ? noSnap :
    '<h3>Open work orders</h3><table>' + rowsOf(function (o) { return o.wo; }, int) +
    '<tr class="gap"><td>Units with open work orders</td><td class="n">' + int(sn.woUnits) + '</td></tr>' +
    '<tr><td>Open over 30 days</td><td class="n">' + int(sn.wo30) + '</td></tr>' +
    '<tr><td>Open over 60 days</td><td class="n">' + int(sn.wo60) + '</td></tr>' +
    '<tr><td>Open over 90 days</td><td class="n">' + int(sn.wo90) + '</td></tr>' +
    '<tr><td>Average days open</td><td class="n">' + (sn.woAvg == null ? '—' : sn.woAvg) + '</td></tr></table>' +
    snapNote(delta(sn.wo, sp && sp.wo, false, 'open WOs ' + VSP) + (YTD ? '' : '<br>' + delta(sn.wo, sy && sy.wo, false, 'open WOs vs last year')) +
      '<br>' + delta(sn.wo30, sp && sp.wo30, false, 'open over 30 days ' + VSP) + '<br>'));

  // Maintenance cost (no data source yet)
  $('colCost').innerHTML = '<h2>Maintenance Cost</h2><div class="msg">Not connected — the database has no repair or parts cost data yet.</div>';

  // KPI tiles + watch items
  kp.pm = '<div class="kpi lead"><div class="k">PM on time</div><div class="v">' + pct(ot, 0) + '</div><div class="d">' + int(c.pmDone) + ' items completed<br>' + delta(ot, pot, true, VSP) + (YTD ? '' : '<br>' + delta(ot, yot, true, 'vs last year')) + '</div>' +
    spark(MONTHS.map(function (k) { return onTimePct(mm[k] || {}); })) + '</div>';
  function snapSer(f){ return spark(MONTHS.map(function (k) { return mm[k] && mm[k].snap ? f(mm[k].snap) : null; })); }
  kp.over = '<div class="kpi"><div class="k">PM items overdue</div><div class="v">' + (sn ? int(sn.pmOverdue) : '—') + '</div><div class="d">' + (sn ? 'of ' + int(sn.pmItems) + ' items (' + (sn.pmItems ? pct(sn.pmOverdue / sn.pmItems * 100) : '—') + ')<br>' + delta(sn.pmOverdue, sp && sp.pmOverdue, false, VSP) + (YTD ? '' : '<br>' + delta(sn.pmOverdue, sy && sy.pmOverdue, false, 'vs last year')) : 'no snapshot') + '</div>' + snapSer(function (s) { return s.pmOverdue; }) + '</div>';
  kp.ann = '<div class="kpi"><div class="k">Annual safeties overdue</div><div class="v">' + (sn ? int(sn.annOverdue) : '—') + '</div><div class="d">' + (sn ? 'of ' + int(sn.annItems) + ' • ' + int(sn.annDueSoon) + ' due soon<br>' + delta(sn.annOverdue, sp && sp.annOverdue, false, VSP) + (YTD ? '' : '<br>' + delta(sn.annOverdue, sy && sy.annOverdue, false, 'vs last year')) : 'no snapshot') + '</div>' + snapSer(function (s) { return s.annOverdue; }) + '</div>';
  kp.wo = '<div class="kpi"><div class="k">Open work orders</div><div class="v">' + (sn ? int(sn.wo) : '—') + '</div><div class="d">' + (sn ? int(sn.wo30) + ' over 30 days<br>' + delta(sn.wo, sp && sp.wo, false, VSP) + (YTD ? '' : '<br>' + delta(sn.wo, sy && sy.wo, false, 'vs last year')) : 'no snapshot') + '</div>' + snapSer(function (s) { return s.wo; }) + '</div>';

  if (ot != null && pot != null && ot < pot - 3) watch.push('PM on-time completion fell to <b>' + pct(ot, 0) + '</b> from ' + pct(pot, 0) + '.');
  if (sn) {
    if (sn.pmOverdue > 0) watch.push('<b>' + int(sn.pmOverdue) + '</b> PM item' + (sn.pmOverdue === 1 ? ' is' : 's are') + ' overdue' + (sp ? ' (' + (sn.pmOverdue - sp.pmOverdue >= 0 ? '+' : '') + (sn.pmOverdue - sp.pmOverdue) + ' ' + VSP + ')' : '') + '.');
    if (sn.annOverdue > 0) watch.push('<b>' + int(sn.annOverdue) + '</b> annual safeties are overdue.');
    if (sn.wo60 > 0) watch.push('<b>' + int(sn.wo60) + '</b> work orders have been open more than 60 days.');
  }

  function paintKpis(){
    $('kpis').innerHTML = kp.pm + kp.over + kp.ann + kp.wo;
    $('watch').innerHTML = watch.length ? watch.map(function (w) { return '<li>' + w + '</li>'; }).join('') : '<li class="note">Nothing flagged.</li>';
  }
  paintKpis();
  $('foot').textContent = 'PM completion comes from PM History (any month). Overdue and open work order counts are the position at period end, taken from the daily snapshot (dbo.MaintenanceSnapshot), so history starts when the nightly capture began. Overdue = Due % over 100; due soon = 90 to 100.';
})();
</script>
</body>
</html>
