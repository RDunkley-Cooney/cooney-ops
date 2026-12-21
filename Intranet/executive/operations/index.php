<?php
/**
 * Executive Summary - Operations -- one page per month, quarter or year to date across Customer Summary and Fuel Reporting,
 * built to be read at a glance and printed (letter, landscape). Columns: Customer (line haul revenue), Accessorials,
 * Fuel. Maintenance is left out for now (a separate maintenance summary is planned; dbo.MaintenanceSnapshot, sql/78,
 * keeps month-end history for it).
 *
 * Everything is read in the browser from the endpoints those reports already use (customer-summary/api/rows.php and
 * fuel/summary/api/data.php?mode=trend), so the numbers always match the reports. If the person cannot open one of
 * those reports its column says so.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('executive-operations');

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

$breadcrumb = '<a href="' . BASE_URL . '/executive/">Executive Summaries</a> / Operations';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Executive Summary - Operations</title>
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
      <h1>Executive Summary - Operations</h1>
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
    <section class="col" id="colCust"><h2>Customer</h2><div class="msg">Loading&hellip;</div></section>
    <section class="col" id="colAcc"><h2>Accessorials</h2><div class="msg">Loading&hellip;</div></section>
    <section class="col" id="colFuel"><h2>Fuel Cost</h2><div class="msg">Loading&hellip;</div></section>
    <section class="col" id="colCons"><h2>Fuel Consumption</h2><div class="msg">Loading&hellip;</div></section>
  </div>
  <div class="watch"><h2>Watch items</h2><ul id="watch"><li class="note">Loading&hellip;</li></ul></div>
  <div class="foot" id="foot"></div>
</div>

<div id="cfg" hidden data-sel="<?= h($sel) ?>" data-ytd="<?= $isYtd ? '1' : '0' ?>" data-q="<?= h($qParam) ?>" data-today="<?= h((new DateTime('today'))->format('Y-m-d')) ?>" data-cur="<?= h($curMonth) ?>" data-months="<?= h(json_encode($months)) ?>" data-base="<?= h(rtrim(BASE_URL, '/')) ?>" data-fend="<?= h($selEnd->format('Y-m-d')) ?>"></div>
<script>
(function () {
  var CFG = document.getElementById('cfg').dataset;
  var SEL = CFG.sel, CUR = CFG.cur, ALLM = JSON.parse(CFG.months), BASE = CFG.base;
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

  var kp = { rev: null, orders: null, acc: null, fsc: null };   // KPI tile html, filled as data arrives
  var watch = [];
  var cust = null, fuel = null;

  // ---------------- Render the KPI strip + watch list ----------------
  function paintKpis(){
    $('kpis').innerHTML = (kp.rev || '<div class="kpi lead"><div class="k">Revenue</div><div class="v">—</div></div>') + (kp.orders || '<div class="kpi"><div class="k">Orders delivered</div><div class="v">—</div></div>') +
      (kp.acc || '<div class="kpi"><div class="k">Accessorials</div><div class="v">—</div></div>') + (kp.fsc || '<div class="kpi"><div class="k">Fuel recovery vs cost</div><div class="v">—</div></div>');
    $('watch').innerHTML = watch.length ? watch.map(function (w) { return '<li>' + w + '</li>'; }).join('') : '<li class="note">Nothing flagged.</li>';
  }
  paintKpis();

  // ---------------- Customer (orders cache) ----------------
  var custWatch = [], fuelWatch = [];
  // S-invoice accessorial charges that could not be linked to an order (not in the per-order totals); optional.
  var pUnl = fetch(BASE + '/executive/api/unlinked.php?start=' + FSTART + '&end=' + FEND, { credentials: 'same-origin' })
    .then(function (res) { return res.ok ? res.json() : null; }).then(function (j) { return j && j.ok ? j.months : null; }).catch(function () { return null; });
  var pCust = Promise.all([fetch(BASE + '/customer-summary/api/rows.php', { credentials: 'same-origin' }).then(function (res) {
    if (!res.ok) { var e = new Error('x'); e.status = res.status; throw e; }
    return res.json();
  }), pUnl]).then(function (rs) {
    var rows = rs[0], unl = rs[1];
    function unlSum(keys){ var a = 0, n = 0; keys.forEach(function (k) { var m = unl && unl[k]; if (m) { a += m.amount; n += m.lines; } }); return { amount: a, lines: n }; }
    var by = {};
    function mk(){ return { rev: 0, fsc: 0, acc: 0, n: 0, miles: 0, wt: 0, bw: 0, cust: {}, acust: {}, accN: 0 }; }
    ALLM.forEach(function (k) { by[k] = mk(); });
    by.cur = mk(); by.cmp = mk();
    var curStart = CURY + '-01-01', cmpStart = LYY + '-01-01', cmpEnd = LYY + '-' + SEL.slice(5) + '-' + String(new Date(Number(LYY), Number(SEL.slice(5)), 0).getDate()).padStart(2, '0');
    rows.forEach(function (r) {
      var ds = String(r['Delivery Date Only'] || ''), iso;
      if (/^\d{4}-\d{2}-\d{2}/.test(ds)) iso = ds.slice(0, 10);
      else { var d = new Date(ds); if (isNaN(d)) return; iso = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
      var lh = Number(r['Line Haul Revenue']) || 0, f = Number(r['Fuel Surcharge']) || 0, mi = Number(r['Billed Miles']) || 0, wt = Number(r['Total Weight']) || 0, acc = Number(r['Accessorials']) || 0, cn = r['Bill To'] || '(none)';
      function add(b){ b.rev += lh; b.fsc += f; b.acc += acc; b.n++; b.miles += mi; b.wt += wt; b.bw += Math.max(wt, 35); b.cust[cn] = (b.cust[cn] || 0) + lh; if (acc) { b.accN++; b.acust[cn] = (b.acust[cn] || 0) + acc; } }
      if (by[iso.slice(0, 7)]) add(by[iso.slice(0, 7)]);
      if (YTD) { if (iso >= curStart && iso <= FEND) add(by.cur); if (iso >= cmpStart && iso <= cmpEnd) add(by.cmp); }
    });
    function mergeB(keys){ var o = mk(); keys.forEach(function (k) { var b = by[k]; if (!b) return; o.rev += b.rev; o.fsc += b.fsc; o.acc += b.acc; o.n += b.n; o.miles += b.miles; o.wt += b.wt; o.bw += b.bw; o.accN += b.accN; Object.keys(b.acust).forEach(function (c) { o.acust[c] = (o.acust[c] || 0) + b.acust[c]; }); Object.keys(b.cust).forEach(function (c) { o.cust[c] = (o.cust[c] || 0) + b.cust[c]; }); }); return o; }
    if (!YTD) { by.cur = mergeB(curKeys); by.cmp = mergeB(cmpKeys); }
    by.ly = YTD ? by.cmp : mergeB(lyKeys);
    cust = by;
    var c = by.cur, p = by.cmp, y = by.ly;
    kp.rev = '<div class="kpi lead"><div class="k">Revenue</div><div class="v">' + money(c.rev) + '</div><div class="d">' + delta(c.rev, p.rev, true, VSP) + (YTD ? '' : '<br>' + delta(c.rev, y.rev, true, 'vs last year')) + '</div>' + spark(MONTHS.map(function (k) { return by[k].n ? by[k].rev : null; })) + '</div>';
    kp.orders = '<div class="kpi"><div class="k">Orders delivered</div><div class="v">' + int(c.n) + '</div><div class="d">' + ((c.miles || c.wt) ? [c.miles ? '$' + (c.rev / c.miles).toFixed(2) + ' / mile' : '', c.wt ? '$' + (c.rev / c.bw).toFixed(2) + ' / MT' : ''].filter(Boolean).join(' &nbsp;\u2022&nbsp; ') + ' revenue<br>' : '') + delta(c.n, p.n, true, VSP) + (YTD ? '' : '<br>' + delta(c.n, y.n, true, 'vs last year')) + '</div>' + spark(MONTHS.map(function (k) { return by[k].n || null; })) + '</div>';
    var top = Object.keys(c.cust).map(function (k) { return [k, c.cust[k], p.cust[k] || 0]; }).sort(function (a, b) { return b[1] - a[1]; });
    var pos = top.filter(function (x) { return x[1] > 0; });
    var t5 = pos.slice(0, 4), t5sum = t5.reduce(function (s, x) { return s + x[1]; }, 0), mx = t5.length ? t5[0][1] : 1;
    function custRows(list){ return list.map(function (x) { return '<tr><td class="name" title="' + esc(x[0]) + '">' + esc(x[0]) + '</td><td class="n">' + money(x[1]) + '</td><td class="n">' + (x[2] ? delta(x[1], x[2], true, '') : '') + '</td></tr><tr><td colspan="3"><div class="bar"><i style="width:' + Math.max(2, x[1] / mx * 100).toFixed(0) + '%"></i></div></td></tr>'; }).join(''); }
    // Customers to contact: biggest revenue drop against the prior month (includes customers with nothing this month).
    var names = {}; Object.keys(c.cust).forEach(function (k) { names[k] = 1; }); Object.keys(p.cust).forEach(function (k) { names[k] = 1; });
    var drops = Object.keys(names).map(function (k) { var a = c.cust[k] || 0, b = p.cust[k] || 0; return [k, a, b, a - b]; })
      .filter(function (x) { return x[2] > 0 && x[3] < 0; }).sort(function (x, y) { return x[3] - y[3]; }).slice(0, 3);
    var contactHtml = '<h3>Customers to contact \u2014 revenue down vs ' + esc(CMPL) + '</h3>' + (drops.length ? '<table>' + drops.map(function (x) {
      return '<tr><td class="name" title="' + esc(x[0]) + '">' + esc(x[0]) + '</td><td class="n down">' + money(x[3]) + '</td><td class="n">' + (x[1] === 0 ? 'none this month' : money(x[1]) + ' from ' + money(x[2])) + '</td></tr>'; }).join('') + '</table>' + (YTD ? '<div class="note">Full months only.</div>' : SEL === CUR ? '<div class="note">Month to date, so a partial month.</div>' : '') : '<div class="note">No customer is down on the prior month.</div>');
    var revH = '<h3>Revenue — line haul only</h3><table><tr><td>' + esc(CURL) + '</td><td class="n"><b>' + money(c.rev) + '</b></td></tr>' +
      '<tr><td>' + esc(CMPL) + '</td><td class="n">' + money(p.rev) + '</td></tr>' + (YTD ? '' : '<tr><td>' + esc(YL) + '</td><td class="n">' + money(y.rev) + '</td></tr>') +
      '</table>' +
      '<div class="note">' + delta(c.rev, p.rev, true, 'line haul revenue ' + VSP) + (YTD ? '' : '<br>' + delta(c.rev, y.rev, true, 'line haul revenue vs last year')) + '</div>';
    var topH = '<h3>Top 4 customers' + (c.rev ? ' — ' + pct(t5sum / c.rev * 100, 0) + ' of revenue' : '') + '</h3><table>' +
      custRows(t5) + '</table>';
    var h = topH + revH + contactHtml;
    $('colCust').innerHTML = '<h2>Customer</h2>' + h;

    // ---- Accessorials: same layout as the Customer box, on the accessorial charges only ----
    var atop = Object.keys(c.acust).map(function (k) { return [k, c.acust[k], p.acust[k] || 0]; }).sort(function (a, b) { return b[1] - a[1]; }).filter(function (x) { return x[1] > 0; }).slice(0, 4);
    var amx = atop.length ? atop[0][1] : 1, atsum = atop.reduce(function (t, x) { return t + x[1]; }, 0);
    function accRows(list){ return list.map(function (x) { return '<tr><td class="name" title="' + esc(x[0]) + '">' + esc(x[0]) + '</td><td class="n">' + money(x[1]) + '</td><td class="n">' + (x[2] ? delta(x[1], x[2], true, '') : '') + '</td></tr><tr><td colspan="3"><div class="bar"><i style="width:' + Math.max(2, x[1] / amx * 100).toFixed(0) + '%"></i></div></td></tr>'; }).join(''); }
    var accRevH = '<h3>Accessorial revenue</h3><table><tr><td>' + esc(CURL) + '</td><td class="n"><b>' + money(c.acc) + '</b></td></tr>' +
      '<tr><td>' + esc(CMPL) + '</td><td class="n">' + money(p.acc) + '</td></tr>' + (YTD ? '' : '<tr><td>' + esc(YL) + '</td><td class="n">' + money(y.acc) + '</td></tr>') +
      '<tr class="gap"><td>As % of line haul revenue</td><td class="n">' + (c.rev ? pct(c.acc / c.rev * 100) : '\u2014') + '</td></tr>' +
      '<tr><td>Orders with accessorials</td><td class="n">' + int(c.accN) + (c.n ? ' of ' + int(c.n) : '') + '</td></tr>' +
      '<tr><td>Average per order with accessorials</td><td class="n">' + (c.accN ? money(c.acc / c.accN) : '\u2014') + '</td></tr>' +
      (unl ? '<tr class="gap"><td title="S-invoice charges the refresh could not link to an order, so they are not in the figures above: accessorials, plus fuel when the S-invoice is fuel only. Tax is excluded. By S-invoice bill date.">Unmatched S-invoice charges</td><td class="n">' + money(unlSum(curKeys).amount) + (unlSum(curKeys).lines ? ' (' + int(unlSum(curKeys).lines) + ' lines)' : '') + '</td></tr>' +
        '<tr><td><b>Total including unmatched</b></td><td class="n"><b>' + money(c.acc + unlSum(curKeys).amount) + '</b></td></tr>' : '') + '</table>' +
      '<div class="note">' + delta(c.acc, p.acc, true, 'accessorial revenue ' + VSP) + (YTD ? '' : '<br>' + delta(c.acc, y.acc, true, 'accessorial revenue vs last year')) + '</div>';
    var accTopH = '<h3>Top 4 customers' + (c.acc ? ' \u2014 ' + pct(atsum / c.acc * 100, 0) + ' of accessorials' : '') + '</h3><table>' + accRows(atop) + '</table>';
    var ah = accTopH + accRevH;
    $('colAcc').innerHTML = '<h2>Accessorials</h2>' + ah;
    kp.acc = '<div class="kpi"><div class="k">Accessorials</div><div class="v">' + money(c.acc) + '</div><div class="d">' + (c.rev ? pct(c.acc / c.rev * 100) + ' of line haul revenue<br>' : '') + delta(c.acc, p.acc, true, VSP) + (YTD ? '' : '<br>' + delta(c.acc, y.acc, true, 'vs last year')) + '</div>' + spark(MONTHS.map(function (k) { return by[k].n ? by[k].acc : null; })) + '</div>';
    if (p.acc && Math.abs((c.acc - p.acc) / p.acc) >= 0.1) watch.push('Accessorials are <b>' + (c.acc > p.acc ? 'up ' : 'down ') + Math.abs((c.acc - p.acc) / p.acc * 100).toFixed(1) + '%</b> on ' + esc(CMPL) + '.');
    if (p.rev && Math.abs((c.rev - p.rev) / p.rev) >= 0.05) watch.unshift('Revenue is <b>' + (c.rev > p.rev ? 'up ' : 'down ') + Math.abs((c.rev - p.rev) / p.rev * 100).toFixed(1) + '%</b> on ' + esc(CMPL) + (!YTD && SEL === CUR ? ' (month to date, so a partial month)' : '') + '.');
    if (drops.length) watch.push('Contact <b>' + esc(drops[0][0]) + '</b>: revenue is down ' + money(-drops[0][3]) + ' on ' + esc(CMPL) + '.');
    var share = c.rev ? t5[0] && t5[0][1] / c.rev * 100 : 0;
    if (share > 25) watch.push('<b>' + esc(t5[0][0]) + '</b> is ' + pct(share, 0) + ' of ' + (YTD ? 'year-to-date' : 'the month’s') + ' revenue.');
  }).catch(function (e) { $('colCust').innerHTML = '<h2>Customer</h2>' + noAccess('Customer Summary', e && e.status); $('colAcc').innerHTML = '<h2>Accessorials</h2>' + noAccess('Customer Summary', e && e.status); });

  // ---------------- Fuel (Fuel Summary trend) ----------------
  var FURL = BASE + '/fuel/summary/api/data.php?mode=trend&start=' + FSTART + '&end=' + FEND;
  function ftrend(extra){
    return fetch(FURL + extra, { credentials: 'same-origin' }).then(function (res) {
      if (!res.ok) { var e = new Error('x'); e.status = res.status; throw e; }
      return res.json();
    });
  }
  // Broker chargeback = the Broker-rate fuel cost of Broker-owned trucks (what Fuel > Broker Chargeback bills as "Total Owed").
  var pBroker = ftrend('&vehicleType=Broker').catch(function () { return null; });
  var pFuel = Promise.all([ftrend(''), pBroker, pCust.catch(function () { return null; })]).then(function (rs) {
    var j = rs[0], bj = rs[1];
    if (!j.ok) throw new Error(j.error || 'x');
    var fm = {}; (j.months || []).forEach(function (m) { fm[m.month] = m; });
    var bm = null; if (bj && bj.ok) { bm = {}; (bj.months || []).forEach(function (m) { bm[m.month] = m.totalCostBroker; }); Object.keys(fm).forEach(function (k) { fm[k].chg = bm[k] != null ? bm[k] : 0; }); }
    fuel = fm;
    function fsum(keys){
      var o = { totalCostCombined: null, orderFuel: null, chg: null, totalMiles: 0, totalLitres: 0, totalGallons: 0, unitCount: 0 };
      keys.forEach(function (k) { var m = fm[k]; if (!m) return;
        if (m.totalCostCombined != null) o.totalCostCombined = (o.totalCostCombined || 0) + m.totalCostCombined;
        if (m.orderFuel != null) o.orderFuel = (o.orderFuel || 0) + m.orderFuel;
        if (m.chg != null) o.chg = (o.chg || 0) + m.chg;
        o.totalMiles += m.totalMiles || 0; o.totalLitres += m.totalLitres || 0; o.totalGallons += m.totalGallons || 0; o.unitCount = Math.max(o.unitCount, m.unitCount || 0); });
      o.avgMpg = o.totalGallons ? o.totalMiles / o.totalGallons : 0;
      return o;
    }
    var c = fsum(curKeys), p = fsum(cmpKeys), y = YTD ? p : fsum(lyKeys);
    function recOf(o){ return (o.orderFuel == null && o.chg == null) ? null : (o.orderFuel || 0) + (o.chg || 0); }
    var cost = c.totalCostCombined, pc = p.totalCostCombined, rec = recOf(c), prec = recOf(p);
    var h = '<h3>Fuel cost</h3><table><tr><td>' + esc(CURL) + '</td><td class="n"><b>' + money(cost) + '</b></td></tr>' +
      '<tr><td>' + esc(CMPL) + '</td><td class="n">' + money(pc) + '</td></tr>' + (YTD ? '' : '<tr><td>' + esc(YL) + '</td><td class="n">' + money(y.totalCostCombined) + '</td></tr>') +
      '<tr class="gap"><td>Fuel surcharge on orders</td><td class="n">' + money(c.orderFuel) + '</td></tr>' +
      (bm ? '<tr><td>Broker chargeback</td><td class="n">' + money(c.chg) + '</td></tr><tr><td>Total recovered</td><td class="n"><b>' + money(rec) + '</b></td></tr>' : '') +
      '<tr><td>Recovered less fuel cost</td><td class="n">' + (cost != null && rec != null ? money(rec - cost) : '\u2014') + '</td></tr>' +
      '<tr><td>Recovered as % of fuel cost</td><td class="n">' + (cost && rec != null ? pct(rec / cost * 100, 0) : '\u2014') + '</td></tr></table>' +
      '<div class="note">' + delta(cost, pc, false, 'fuel cost ' + VSP) + (YTD ? '' : '<br>' + delta(cost, y.totalCostCombined, false, 'fuel cost vs last year')) +
      (rec != null ? '<br>' + delta(rec, prec, true, 'recovered ' + VSP) + (YTD ? '' : '<br>' + delta(rec, recOf(y), true, 'recovered vs last year')) : '') + '</div>';
    var cm = cust ? { c: cust.cur.miles, p: cust.cmp.miles, y: cust.ly.miles } : null;
    function mpgF(o){ return o.avgMpg ? Number(o.avgMpg).toFixed(2) : '\u2014'; }
    var hc = '<h3>Fuel economy (mpg)</h3><table><tr><td>' + esc(CURL) + '</td><td class="n"><b>' + mpgF(c) + '</b></td></tr>' +
      '<tr><td>' + esc(CMPL) + '</td><td class="n">' + mpgF(p) + '</td></tr>' + (YTD ? '' : '<tr><td>' + esc(YL) + '</td><td class="n">' + mpgF(y) + '</td></tr>') +
      '<tr class="gap"><td>Miles driven</td><td class="n">' + int(c.totalMiles) + '</td></tr>' +
      (cm ? '<tr><td title="Billed miles on delivered orders">Miles charged (order miles)</td><td class="n">' + int(cm.c) + '</td></tr>' +
        '<tr><td title="Order miles as a share of miles driven">Charged as % of driven</td><td class="n">' + (c.totalMiles ? pct(cm.c / c.totalMiles * 100, 0) : '\u2014') + '</td></tr>' : '') +
      '<tr><td>Fuel used (litres)</td><td class="n">' + int(c.totalLitres) + '</td></tr>' +
      '<tr><td>Cost per mile driven</td><td class="n">' + (cost != null && c.totalMiles ? '$' + (cost / c.totalMiles).toFixed(2) : '\u2014') + '</td></tr>' +
      (cm ? '<tr><td title="Fuel cost divided by order miles">Cost per mile charged</td><td class="n">' + (cost != null && cm.c ? '$' + (cost / cm.c).toFixed(2) : '\u2014') + '</td></tr>' : '') +
      '<tr><td>' + (YTD ? 'Units fuelled (busiest month)' : 'Units fuelled') + '</td><td class="n">' + int(c.unitCount) + '</td></tr></table>' +
      '<div class="note">' + delta(c.avgMpg, p.avgMpg, true, 'mpg ' + VSP) + (YTD ? '' : '<br>' + delta(c.avgMpg, y.avgMpg, true, 'mpg vs last year')) +
      '<br>' + delta(c.totalMiles, p.totalMiles, true, 'miles driven ' + VSP) + (YTD ? '' : '<br>' + delta(c.totalMiles, y.totalMiles, true, 'miles driven vs last year')) +
      (cm ? '<br>' + delta(cm.c, cm.p, true, 'miles charged ' + VSP) + (YTD ? '' : '<br>' + delta(cm.c, cm.y, true, 'miles charged vs last year')) : '') + '</div>';
    var unm = '';
    $('colFuel').innerHTML = '<h2>Fuel Cost</h2>' + h;
    $('colCons').innerHTML = '<h2>Fuel Consumption</h2>' + hc;
    kp.fsc = '<div class="kpi"><div class="k">Fuel recovery vs cost</div><div class="v">' + (cost && rec != null ? pct(rec / cost * 100, 0) : '—') + '</div><div class="d">' + money(rec) + ' recovered of ' + money(cost) + '<br>' + delta(cost, pc, false, 'fuel cost ' + VSP) + (YTD ? '' : '<br>' + delta(cost, y.totalCostCombined, false, 'fuel cost vs last year')) + '</div>' +
      spark(MONTHS.map(function (k) { var m = fm[k]; return m && m.totalCostCombined && (m.orderFuel != null || m.chg != null) ? ((m.orderFuel || 0) + (m.chg || 0)) / m.totalCostCombined * 100 : null; })) + '</div>';
    if (cost && rec != null && p.totalCostCombined && prec != null) {
      var r1 = rec / cost * 100, r0 = prec / p.totalCostCombined * 100;
      if (Math.abs(r1 - r0) >= 3) watch.push('Fuel recovery (surcharge' + (bm ? ' + broker chargeback' : '') + ') <b>' + (r1 < r0 ? 'fell' : 'rose') + '</b> to ' + pct(r1, 0) + ' of fuel cost (from ' + pct(r0, 0) + ').');
    }
    if (c.avgMpg && p.avgMpg && (c.avgMpg - p.avgMpg) / p.avgMpg <= -0.03) watch.push('Fuel economy dropped to <b>' + Number(c.avgMpg).toFixed(2) + ' mpg</b> from ' + Number(p.avgMpg).toFixed(2) + '.');
  }).catch(function (e) { $('colFuel').innerHTML = '<h2>Fuel Cost</h2>' + noAccess('Fuel Summary', e && e.status); $('colCons').innerHTML = '<h2>Fuel Consumption</h2>' + noAccess('Fuel Summary', e && e.status); });

  Promise.all([pCust, pFuel]).then(function () { paintKpis(); });
  $('foot').textContent = 'Revenue = line haul only (fuel surcharge is shown under Fuel; accessorials have their own column). Fuel cost uses the Fuel Summary combined rate; fuel recovery = order fuel surcharge + broker chargeback (Broker-owned trucks at the Broker rate).';
})();
</script>
</body>
</html>
