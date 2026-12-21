<?php
/**
 * Annual Safety Status -- one row per unit from dbo.AnnualSafety (rebuilt daily): when each
 * unit last had its annual safety, when the next one is due, and how far through its
 * interval it is. All three measures describe progress through the current cycle:
 *   Interval             length of the cycle (365 days for an Annual Safety; other PMs use miles)
 *   Utilization          how much of it is used since the last one (days since the last safety)
 *   Utilization Balance  Interval - Utilization: what is left; NEGATIVE = overdue
 *   Due %                Utilization / Interval; 100% = due, over 100% = overdue
 *   Due Date             Last Safety + Interval Everything is embedded once and filtered/sorted in the browser, same
 * approach as the Fuel reports (fuel/broker-chargeback).
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('maintenance-annual-safety');
require __DIR__ . '/../_asset.php';

$rows = [];
$loadError = null;
$refreshed = null;
try {
    $pdo = get_pdo();
    $num = function ($v) { return $v === null ? null : (float)$v; };
    // The four open-work-order columns were added to dbo.AnnualSafety later; until the table has been
    // rebuilt with them, fall back to the query without them so the page keeps working.
    $build = function (bool $withOpen) {
        return "
        SELECT a.[Unit], a.[Unit Type], a.[Unit Status], a.[Description],
               CONVERT(varchar(10), a.[Last Safety], 120) AS LastSafety,
               a.[Due %], a.[Interval], a.[Utilization], a.[Utilization Balance],
               CONVERT(varchar(10), a.[Due Date], 120) AS DueDate,
               a.[Safety Status],
               CONVERT(varchar(19), a.[Refreshed At], 120) AS RefreshedAt,
               " . ($withOpen ? "a.[Open Work Orders] AS OpenWOs, a.[Latest Open WO] AS LatestOpenWO,
               CONVERT(varchar(10), a.[Open Since], 120) AS OpenSince, a.[Annual On Open WO] AS AnnualOnWO," : "") . "
               " . asset_select_sql() . "
        FROM dbo.AnnualSafety a
        " . asset_apply_sql('a') . "
        ORDER BY a.[Unit]";
    };
    $hasOpen = true;
    try {
        $stmt = $pdo->query($build(true));
    } catch (Throwable $e) {
        if (stripos($e->getMessage(), 'Invalid column name') === false) throw $e;
        $hasOpen = false;
        $stmt = $pdo->query($build(false));
    }
    foreach ($stmt->fetchAll() as $r) {
        // Units in the asset tables, plus any not-yet-added unit marked Include on Maintenance > Missing Assets.
        if (!asset_keep($r)) continue;
        $rows[] = [
            'unit' => trim((string)$r['Unit']), 'type' => $r['Unit Type'], 'ustatus' => $r['Unit Status'],
            'desc' => $r['Description'], 'last' => $r['LastSafety'],
            'duePct' => $num($r['Due %']), 'interval' => $num($r['Interval']), 'util' => $num($r['Utilization']),
            'balance' => $num($r['Utilization Balance']), 'due' => $r['DueDate'], 'status' => $r['Safety Status'],
            'openWO' => $hasOpen && $r['OpenWOs'] !== null ? (int)$r['OpenWOs'] : null,
            'latestWO' => $hasOpen ? $r['LatestOpenWO'] : null,
            'openSince' => $hasOpen ? $r['OpenSince'] : null,
            'annualWO' => $hasOpen ? ($r['AnnualOnWO'] === null ? null : trim((string)$r['AnnualOnWO'])) : null,
        ] + asset_pick($r);
        $iv = $num($r['Interval']);
        $last = count($rows) - 1;
        $rows[$last]['utilPct'] = ($iv && $iv > 0 && $rows[$last]['util'] !== null) ? round($rows[$last]['util'] * 100 / $iv, 1) : null;
        $rows[$last]['balPct'] = ($iv && $iv > 0 && $rows[$last]['balance'] !== null) ? round($rows[$last]['balance'] * 100 / $iv, 1) : null;
        if ($r['RefreshedAt'] !== null && ($refreshed === null || $r['RefreshedAt'] > $refreshed)) $refreshed = $r['RefreshedAt'];
    }
    // The open work order columns saved in dbo.AnnualSafety are only as fresh as the last time the outside job rebuilt that
    // table, so they can disagree with dbo.OpenWorkOrders (which the click-through reads). Use the current open work order
    // list for the count / latest / since, like PM Status does. A unit with none open cannot have its annual on an open WO.
    $liveWO = open_wo_by_unit($pdo);
    if ($liveWO !== null) {
        open_wo_apply($rows, $liveWO);
        foreach ($rows as &$rw) { if ($rw['openWO'] === 0) $rw['annualWO'] = 'No'; }
        unset($rw);
    }
} catch (Throwable $e) {
    $loadError = safe_err($e);
}
$breadcrumb = '<a href="' . BASE_URL . '/maintenance/">Maintenance</a> / Annual Safety Status';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Annual Safety Status</title>
<?php require __DIR__ . '/../_style.php'; ?>
<style>
  tr.wo-clk{cursor:pointer;} tr.wo-clk:hover td,tr.wo-clk.wo-on td{background:#f3efe2;}
  tr.wo-detail > td{padding:0; background:#faf8f1; text-align:left;} .wo-box{padding:6px 10px 8px 28px; font-size:11px;}
  .wo-tbl{border-collapse:collapse; width:auto;} .wo-tbl th,.wo-tbl td{padding:3px 10px; border-bottom:1px solid var(--line); white-space:nowrap; text-align:right;} .wo-tbl th.l,.wo-tbl td.l{text-align:left;} .wo-tbl th{font-size:9px; text-transform:uppercase; color:var(--muted); position:static;}
  .grp-row td{background:#e9edf3; color:var(--navy); font-size:12.5px; padding:7px 10px; border-top:2px solid var(--navy2); text-align:left;}
  .grp-row{cursor:pointer; user-select:none;} .grp-row:hover td{background:#dde3ec;}
  .grp-chev{display:inline-block; width:16px; color:var(--navy2);}
  .grp-row .grp-meta{margin-left:14px; font-weight:400; color:var(--muted);}
</style>
</head>
<body data-page="annual-safety">
<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><?= $breadcrumb ?></nav>
  </div>
  <header id="reportHeader">
    <button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
    </button>
    <div class="controls">
      <div class="control-group">
        <span class="control-group-label">Safety Status</span>
        <div class="control-group-row"><div class="seg" id="statusSeg"><button data-status="" class="active">All</button></div></div>
      </div>
      <div class="control-group">
        <span class="control-group-label">Unit Type</span>
        <div class="control-group-row"><select id="typeSel" class="unit-select"></select></div>
      </div>
      <div class="control-group">
        <span class="control-group-label">Unit Status</span>
        <div class="control-group-row"><select id="ustatusSel" class="unit-select"></select></div>
      </div>
      <div class="control-group" id="annualWOGroup">
        <span class="control-group-label" title="Yes = an open repair order for the unit has an Annual Safety section that is not finished, so the annual is already in the shop">Annual In Shop</span>
        <div class="control-group-row"><select id="annualWOSel" class="unit-select"></select></div>
      </div>
      <div class="control-group">
        <span class="control-group-label">Find Unit</span>
        <div class="control-group-row"><input type="text" id="searchInput" class="text-input" placeholder="Unit or description&hellip;"></div>
      </div>
    </div>
  </header>
  <div class="stat-bar" id="statBar"></div>
  <div class="body">
    <div class="table-search">
      <div class="seg small" id="groupSeg" title="Group the rows by the month the annual safety is due">
        <button data-group="" class="active">No Grouping</button>
        <button data-group="month">By Due Month</button>
      </div>
      <span id="groupBtns" style="display:none;gap:6px;">
        <button type="button" class="small-btn" id="expandAllBtn" style="background:var(--navy2);color:#d8dee8;border:none;border-radius:5px;padding:6px 10px;font-size:11px;cursor:pointer;">Expand all</button>
        <button type="button" class="small-btn" id="collapseAllBtn" style="background:var(--navy2);color:#d8dee8;border:none;border-radius:5px;padding:6px 10px;font-size:11px;cursor:pointer;">Collapse all</button>
      </span>
      <span class="count-note" id="countNote"></span>
      <span class="spacer"></span>
      <div style="position:relative;">
        <button type="button" id="columnsBtn" class="small-btn" style="background:var(--navy2);color:#d8dee8;border:none;border-radius:5px;padding:6px 10px;font-size:11px;cursor:pointer;">Choose Columns&hellip;</button>
        <div class="columns-popover" id="columnsPopover" style="display:none;"></div>
      </div>
    </div>
    <div class="table-wrap">
      <?php if ($loadError): ?>
        <div class="load-error"><strong>Couldn't load Annual Safety.</strong><br><?= h($loadError) ?><br><br>
        If this says the SELECT permission was denied, run <code>sql/58_Maintenance-AnnualSafety-Indexes-And-Grants.sql</code>.</div>
      <?php else: ?>
      <table id="tbl">
        <thead><tr id="headRow"></tr></thead>
        <tbody id="tbody"></tbody>
      </table>
      <div class="empty-state" id="emptyState" style="display:none;">No units match the current filters.</div>
      <?php endif; ?>
    </div>
  </div>
</div>
<script>
(function () {
  "use strict";
<?php readfile(__DIR__ . '/../_common.js'); ?>

  var ALL = <?= json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  var REFRESHED = <?= json_encode($refreshed) ?>;
  if (<?= $loadError ? 'true' : 'false' ?>) return;

  var state = { annualWO: '', group: '', status: '', type: '', ustatus: '', q: '', sortKey: 'duePct', sortDir: -1 };
  var openGroups = {};   // month keys the user has expanded; every group starts collapsed
  var today = new Date().toISOString().slice(0, 10);
  var HAS_OPEN = ALL.some(function (r) { return r.openWO !== null; });
  ALL.forEach(function (r) { r.openDays = r.openSince ? Math.max(0, Math.round((Date.parse(today) - Date.parse(r.openSince)) / 86400000)) : null; });

  var COLS = [
    { k: 'unit', t: 'Unit', l: 1 }, { k: 'type', t: 'Unit Type', l: 1 }, { k: 'ustatus', t: 'Unit Status', l: 1 }, { k: 'desc', t: 'Description', l: 1 },
    { k: 'make', t: 'Make', l: 1 }, { k: 'model', t: 'Model', l: 1 }, { k: 'year', t: 'Year' },
    { k: 'atype', t: 'Asset Type', l: 1, tip: 'Cab type for a tractor (Daycab/Bunk), trailer type for a trailer' },
    { k: 'active', t: 'Asset Active', tip: 'Active flag on the asset record' },
    { k: 'engine', t: 'Engine', l: 1 }, { k: 'axles', t: 'Axles' }, { k: 'serial', t: 'Serial Number', l: 1 }, { k: 'inservice', t: 'In Service' },
    { k: 'last', t: 'Last Safety' },
    { k: 'due', t: 'Due Date', tip: 'Last Safety plus the Interval.' },
    { k: 'duePct', t: 'Due %', tip: 'Utilization divided by Interval. 100% = due, over 100% = overdue.' },
    { k: 'interval', t: 'Interval (days)', tip: 'Length of the cycle: 365 days for an Annual Safety.' },
    { k: 'util', t: 'Utilization (days)', tip: 'Days used since the last annual safety.' },
    { k: 'utilPct', t: 'Utilization %', tip: 'Utilization divided by Interval: share of the cycle already used.' },
    { k: 'balance', t: 'Days Remaining', tip: 'Interval minus Utilization: days left until due. Negative = overdue.' },
    { k: 'balPct', t: 'Days Remaining %', tip: 'Days Remaining divided by Interval: share of the cycle left. Negative = overdue.' },
    { k: 'openWO', t: 'Open Work Orders', tip: 'OPEN or PENDING repair orders the unit has right now (from TMT).' },
    { k: 'latestWO', t: 'Latest Open WO', l: 1, tip: 'Work order number of the most recently opened open repair order.' },
    { k: 'openSince', t: 'Open Since', tip: 'Date the oldest open work order was opened. Orders that were never closed show as long-open.' },
    { k: 'openDays', t: 'Days Open', tip: 'Days since Open Since (today minus that date).' },
    { k: 'annualWO', t: 'Annual On Open WO', l: 1, tip: 'Yes = an open repair order has an Annual Safety section that is not finished yet, so the annual is already in the shop.' },
    { k: 'status', t: 'Safety Status', l: 1 }
  ];
  var chooser = setupColumnChooser({ btn: 'columnsBtn', pop: 'columnsPopover', cols: COLS, storageKey: 'maintenance-annual-safety-columns',
    defaultHidden: ['atype', 'engine', 'axles', 'serial', 'inservice', 'model', 'latestWO', 'openSince'], onChange: function () { render(); } });

  // ---- controls
  var statuses = uniq(ALL, 'status');
  var seg = document.getElementById('statusSeg');
  statuses.forEach(function (s) { var b = document.createElement('button'); b.dataset.status = s; b.textContent = s; seg.appendChild(b); });
  seg.addEventListener('click', function (e) {
    var b = e.target.closest('button'); if (!b) return;
    state.status = b.dataset.status;
    [].forEach.call(seg.children, function (x) { x.classList.toggle('active', x === b); });
    render();
  });
  fillSelect('typeSel', uniq(ALL, 'type'), 'All Unit Types');
  document.getElementById('annualWOSel').innerHTML = '<option value="">All</option><option value="Yes">Yes &ndash; annual on an open WO</option><option value="open">Has any open WO</option><option value="No">No open WO</option>';
  document.getElementById('annualWOSel').addEventListener('change', function () { state.annualWO = this.value; render(); });
  if (!ALL.some(function (r) { return r.openWO !== null; })) document.getElementById('annualWOGroup').style.display = 'none';
  fillSelect('ustatusSel', uniq(ALL, 'ustatus'), 'All Unit Statuses');
  document.getElementById('typeSel').addEventListener('change', function () { state.type = this.value; render(); });
  document.getElementById('ustatusSel').addEventListener('change', function () { state.ustatus = this.value; render(); });
  document.getElementById('searchInput').addEventListener('input', function () { state.q = this.value.trim().toLowerCase(); render(); });
  document.getElementById('headRow').addEventListener('click', function (e) {
    var th = e.target.closest('th[data-sort-key]'); if (!th) return;
    var k = th.dataset.sortKey;
    if (state.sortKey === k) state.sortDir = -state.sortDir; else { state.sortKey = k; state.sortDir = 1; }
    render();
  });

  function filtered(){
    return ALL.filter(function (r) {
      if (state.status && r.status !== state.status) return false;
      if (state.type && r.type !== state.type) return false;
      if (state.ustatus && r.ustatus !== state.ustatus) return false;
      if (state.annualWO === 'Yes' && r.annualWO !== 'Yes') return false;
      if (state.annualWO === 'open' && !(r.openWO > 0)) return false;
      if (state.annualWO === 'No' && r.openWO > 0) return false;
      if (state.q && (String(r.unit) + ' ' + (r.desc || '')).toLowerCase().indexOf(state.q) === -1) return false;
      return true;
    });
  }
  function cmp(a, b){
    var k = state.sortKey, x = a[k], y = b[k];
    if (x === null || x === undefined || x === '') return (y === null || y === undefined || y === '') ? 0 : 1;   // blanks last
    if (y === null || y === undefined || y === '') return -1;
    var r = (typeof x === 'number' && typeof y === 'number') ? x - y : String(x).localeCompare(String(y), undefined, { numeric: true });
    return r * state.sortDir;
  }

  function renderStats(rows){
    var avg = rows.filter(function (r) { return r.duePct !== null; });
    var avgPct = avg.length ? avg.reduce(function (s, r) { return s + r.duePct; }, 0) / avg.length : null;
    var overdue = rows.filter(function (r) { return (r.duePct !== null && r.duePct > 100) || (r.balance !== null && r.balance < 0); }).length;
    var soon = rows.filter(function (r) { return r.balance !== null && r.balance >= 0 && r.balance <= 30; }).length;
    var html = '<div class="stat"><div class="k">Units</div><div class="v">' + rows.length.toLocaleString() + '</div></div>';
    statuses.forEach(function (s) {
      var n = rows.filter(function (r) { return r.status === s; }).length;
      html += '<div class="stat clickable' + (state.status === s ? ' active' : '') + '" data-status="' + esc(s) + '" title="Show only ' + esc(s) + '"><div class="k">' + esc(s) + '</div><div class="v">' + n.toLocaleString() + '</div></div>';
    });
    if (HAS_OPEN) {
      var withWO = rows.filter(function (r) { return r.openWO > 0; }).length;
      var inShop = rows.filter(function (r) { return r.annualWO === 'Yes'; }).length;
      html += '<div class="stat" title="Units with at least one open or pending repair work order"><div class="k">With Open WO</div><div class="v">' + withWO.toLocaleString() + '</div></div>';
      html += '<div class="stat" title="Open work order with an unfinished Annual Safety section"><div class="k">Annual In Shop</div><div class="v">' + inShop.toLocaleString() + '</div></div>';
    }
    html += '<div class="stat" title="Average of Utilization / Interval across these units"><div class="k">Avg Due %</div><div class="v">' + (avgPct === null ? '&mdash;' : fmtNum(avgPct, 1) + '%') + '</div></div>';
    html += '<div class="stat" title="Due % over 100 (days remaining below zero)"><div class="k">Overdue (&gt;100%)</div><div class="v' + (overdue ? ' flag' : '') + '">' + overdue.toLocaleString() + '</div></div>';
    html += '<div class="stat" title="Not overdue yet, but 30 days or fewer remaining"><div class="k">Due in 30 Days</div><div class="v">' + soon.toLocaleString() + '</div></div>';
    html += '<div class="stat"><div class="k">Data Refreshed</div><div class="v" style="font-size:12px;">' + esc(fmtStamp(REFRESHED) || 'unknown') + '</div></div>';
    document.getElementById('statBar').innerHTML = html;
  }
  document.getElementById('statBar').addEventListener('click', function (e) {
    var t = e.target.closest('.stat.clickable'); if (!t) return;
    var s = t.dataset.status;
    state.status = state.status === s ? '' : s;
    [].forEach.call(seg.children, function (x) { x.classList.toggle('active', x.dataset.status === state.status); });
    render();
  });

  document.getElementById('groupSeg').addEventListener('click', function (e) {
    var b = e.target.closest('button'); if (!b) return;
    state.group = b.dataset.group;
    [].forEach.call(this.children, function (x) { x.classList.toggle('active', x === b); });
    render();
  });
  var lastGroupKeys = [];
  var woOpen = {}, woData = {};   // units whose work orders are showing; fetched results by unit
  function woHtml(u){
    var d = woData[u];
    if (!d) return '<div class="wo-box">Loading&hellip;</div>';
    if (d.error) return '<div class="wo-box num-bad">' + esc(d.error) + '</div>';
    if (!d.rows.length) return '<div class="wo-box">No open work orders found for unit ' + esc(u) + ' in the open work order table (the count above may be from an earlier refresh).</div>';
    var h = '<div class="wo-box"><table class="wo-tbl"><thead><tr><th class="l">Work Order</th><th class="l">Status</th><th class="l">Shop</th><th class="l">Priority</th><th>Opened</th><th>Days Open</th><th class="l">Annual Section</th><th>Sections</th><th>Work Items</th><th class="l">Created By</th><th>Last Modified</th><th class="l">Modified By</th></tr></thead><tbody>';
    d.rows.forEach(function (w) {
      h += '<tr><td class="l"><strong>' + esc(w.wo) + '</strong></td><td class="l">' + esc(w.status || '') + '</td><td class="l">' + esc(w.shop || '') + '</td><td class="l">' + esc(w.priority || '') + '</td>' +
        '<td>' + fmtDate(w.opened) + '</td><td' + (w.days > 90 ? ' class="num-bad"' : '') + '>' + (w.days == null ? '&mdash;' : fmtNum(Number(w.days), 0)) + '</td>' +
        '<td class="l">' + esc(w.annual || '') + '</td><td>' + esc(w.sections == null ? '' : w.sections) + '</td><td>' + esc(w.items == null ? '' : w.items) + '</td>' +
        '<td class="l">' + esc(w.createdBy || '') + '</td><td>' + (w.modified ? fmtStamp(w.modified) : '') + '</td><td class="l">' + esc(w.modifiedBy || '') + '</td></tr>';
    });
    return h + '</tbody></table></div>';
  }
  document.getElementById('tbody').addEventListener('click', function (e) {
    var wr = e.target.closest('tr.wo-clk');
    if (wr) {
      var u = wr.dataset.unit; woOpen[u] = !woOpen[u];
      if (woOpen[u] && !woData[u]) {
        fetch('open-wo.php?unit=' + encodeURIComponent(u), { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (j) { woData[u] = j.success ? { rows: j.rows } : { error: j.error || 'Could not load work orders' }; render(); })
          .catch(function () { woData[u] = { error: 'Could not load work orders' }; render(); });
      }
      render(); return;
    }
    var tr = e.target.closest('tr.grp-row'); if (!tr) return;
    var k = tr.dataset.grp; openGroups[k] = !openGroups[k]; render();
  });
  document.getElementById('expandAllBtn').addEventListener('click', function () { lastGroupKeys.forEach(function (k) { openGroups[k] = true; }); render(); });
  document.getElementById('collapseAllBtn').addEventListener('click', function () { openGroups = {}; render(); });
  var MONTHS = ['January','February','March','April','May','June','July','August','September','October','November','December'];
  function monthLabel(key){ return key === '' ? 'No due date' : MONTHS[Number(key.slice(5, 7)) - 1] + ' ' + key.slice(0, 4); }
  function groupHeaderRow(key, label, rows, span){
    var pcts = rows.filter(function (r) { return r.duePct !== null; });
    var avg = pcts.length ? pcts.reduce(function (s, r) { return s + r.duePct; }, 0) / pcts.length : null;
    var over = rows.filter(function (r) { return (r.duePct !== null && r.duePct > 100) || (r.balance !== null && r.balance < 0); }).length;
    return '<tr class="grp-row" data-grp="' + esc(key) + '"><td colspan="' + span + '"><span class="grp-chev">' + (openGroups[key] ? '\u25BE' : '\u25B8') + '</span><strong>' + esc(label) + '</strong>' +
      '<span class="grp-meta">' + rows.length.toLocaleString() + ' unit' + (rows.length === 1 ? '' : 's') +
      (avg === null ? '' : ' &middot; avg Due % ' + fmtNum(avg, 1) + '%') +
      (over ? ' &middot; <span class="num-bad">' + over.toLocaleString() + ' overdue</span>' : '') + '</span></td></tr>';
  }

  function render(){
    var rows = filtered();
    renderStats(rows);
    rows.sort(cmp);
    drawHead();
    document.getElementById('countNote').textContent = rows.length.toLocaleString() + ' of ' + ALL.length.toLocaleString() + ' units';
    document.getElementById('emptyState').style.display = rows.length ? 'none' : 'block';
    var vis = COLS.filter(function (c) { return chooser.visible(c.k); });
    function rowHtml(r){
      var clk = r.openWO > 0;
      var h = '<tr' + (clk ? ' class="wo-clk' + (woOpen[r.unit] ? ' wo-on' : '') + '" data-unit="' + esc(r.unit) + '" title="Click to ' + (woOpen[r.unit] ? 'hide' : 'show') + ' the open work orders"' : '') + '>' + vis.map(function (c) { return cell(c, r); }).join('') + '</tr>';
      if (clk && woOpen[r.unit]) h += '<tr class="wo-detail"><td colspan="' + vis.length + '">' + woHtml(r.unit) + '</td></tr>';
      return h;
    }
    document.getElementById('groupBtns').style.display = state.group === 'month' ? 'inline-flex' : 'none';
    if (state.group === 'month') {
      var by = {};
      rows.forEach(function (r) { var k = r.due ? r.due.slice(0, 7) : ''; (by[k] = by[k] || []).push(r); });
      var keys = Object.keys(by).sort(function (a, b) { return a === '' ? 1 : (b === '' ? -1 : (a < b ? -1 : 1)); });
      document.getElementById('tbody').innerHTML = keys.map(function (k) {
        return groupHeaderRow(k, monthLabel(k), by[k], vis.length) + (openGroups[k] ? by[k].map(rowHtml).join('') : '');
      }).join('');
      lastGroupKeys = keys;
    } else {
      document.getElementById('tbody').innerHTML = rows.map(rowHtml).join('');
    }
  }
  function drawHead(){
    document.getElementById('headRow').innerHTML = COLS.filter(function (c) { return chooser.visible(c.k); }).map(function (c) {
      var on = state.sortKey === c.k;
      return '<th class="' + (c.l ? 'l ' : '') + (on ? 'sorted' : '') + '"' + (c.tip ? ' title="' + esc(c.tip) + '"' : '') + ' data-sort-key="' + c.k + '">' + esc(c.t) +
        '<span class="sort-arrow">' + (on ? (state.sortDir > 0 ? '\u25B2' : '\u25BC') : '') + '</span></th>';
    }).join('');
  }
  function cell(c, r){
    var pc = r.duePct, cls = pc === null ? '' : (pc > 100 ? 'bad' : (pc >= 90 ? 'warn' : ''));
    var v = r[c.k];
    switch (c.k) {
      case 'unit': return '<td class="l"><strong>' + esc(v) + '</strong></td>';
      case 'last': return '<td>' + fmtDate(v) + '</td>';
      case 'inservice': return '<td>' + fmtDate(v) + '</td>';
      case 'due': return '<td' + (v && v < today ? ' class="num-bad"' : '') + '>' + fmtDate(v) + '</td>';
      case 'duePct': return '<td' + (cls === 'bad' ? ' class="num-bad"' : '') + '>' + (pc === null ? '&mdash;' : fmtNum(pc, 2) + '%') +
        (pc === null ? '' : '<span class="bar ' + cls + '"><i style="width:' + Math.max(0, Math.min(100, pc)) + '%"></i></span>') + '</td>';
      case 'interval': case 'util': return '<td>' + fmtNum(v, 0) + '</td>';
      case 'utilPct': return '<td' + (v !== null && v > 100 ? ' class="num-bad"' : '') + '>' + (v === null ? '&mdash;' : fmtNum(v, 1) + '%') + '</td>';
      case 'balPct': return '<td' + (v !== null && v < 0 ? ' class="num-bad"' : '') + '>' + (v === null ? '&mdash;' : fmtNum(v, 1) + '%') + '</td>';
      case 'balance': return '<td' + (v !== null && v < 0 ? ' class="num-bad"' : '') + '>' + fmtNum(v, 0) + '</td>';
      case 'year': case 'axles': return '<td>' + (v === null || v === undefined ? '&mdash;' : esc(v)) + '</td>';
      case 'active': return '<td>' + (v === null || v === undefined ? '&mdash;' : (v ? 'Yes' : '<span class="num-bad">No</span>')) + '</td>';
      case 'openWO': return '<td>' + (v === null || v === undefined ? '&mdash;' : (v > 0 ? '<strong>' + v + '</strong>' : '0')) + '</td>';
      case 'latestWO': return '<td class="l">' + esc(v == null ? '' : v) + '</td>';
      case 'openSince': return '<td>' + fmtDate(v) + '</td>';
      case 'openDays': return '<td' + (v !== null && v > 90 ? ' class="num-bad" title="Open over 90 days - may be a stale order"' : '') + '>' + (v === null ? '&mdash;' : fmtNum(v, 0)) + '</td>';
      case 'annualWO': return '<td class="l">' + (v === 'Yes' ? '<span class="pill warn">Yes</span>' : esc(v == null ? '' : v)) + '</td>';
      case 'status': return '<td class="l">' + (v ? '<span class="pill ' + statusClass(v) + '">' + esc(v) + '</span>' : '') + '</td>';
      default: return '<td class="l">' + esc(v == null ? '' : v) + '</td>';
    }
  }
  render();
})();
</script>
</body>
</html>
