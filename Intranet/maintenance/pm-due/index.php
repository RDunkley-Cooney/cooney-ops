<?php
/**
  * PM Status -- one row per unit + component from dbo.PMDue (rebuilt daily): the preventative-maintenance
 * items each unit has, when each was last done, when it is next due and how far through its interval it is.
 * Same layout and behaviour as Annual Safety Status (maintenance/annual-safety). The measures:
 *   Interval             length of the cycle (miles, hours or days -- see the Meter column)
 *   Utilization          how much of it is used since the item was last done
 *   Utilization Balance  Interval - Utilization: what is left; NEGATIVE = overdue
 *   Due %                Utilization / Interval; 100% = due, over 100% = overdue
 * dbo.PMDue has no status column, so Status is worked out here from Due %: over 100 Overdue,
 * 90 to 100 Due Soon, otherwise OK. Embedded once and filtered/sorted in the browser.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('maintenance-pm-due');
require __DIR__ . '/../_asset.php';

$rows = [];
$loadError = null;
$refreshed = null;
try {
    $pdo = get_pdo();
    $num = function ($v) { return $v === null ? null : (float)$v; };
    $stmt = $pdo->query("
        SELECT a.[Unit], a.[Unit Type], a.[Unit Status], a.[Activity], a.[Component Code], a.[Component],
               CONVERT(varchar(10), a.[Last Done], 120) AS LastDone,
               a.[Due %], a.[Interval], a.[Utilization], a.[Utilization Balance], a.[Meter],
               CONVERT(varchar(10), a.[Due Date], 120) AS DueDate,
               a.[Location Status], a.[Shop],
               CONVERT(varchar(19), a.[Refreshed At], 120) AS RefreshedAt,
               " . asset_select_sql() . "
        FROM dbo.PMDue a
        " . asset_apply_sql('a') . "
        ORDER BY a.[Unit], a.[Component Code]
    ");
    foreach ($stmt->fetchAll() as $r) {
        // Units in the asset tables, plus any not-yet-added unit marked Include on Maintenance > Missing Assets.
        if (!asset_keep($r)) continue;
        $pct = $num($r['Due %']);
        $rows[] = [
            'unit' => trim((string)$r['Unit']), 'type' => $r['Unit Type'], 'ustatus' => $r['Unit Status'],
            'activity' => $r['Activity'], 'code' => $r['Component Code'], 'comp' => $r['Component'],
            'last' => $r['LastDone'], 'duePct' => $pct, 'interval' => $num($r['Interval']), 'util' => $num($r['Utilization']),
            'balance' => $num($r['Utilization Balance']), 'meter' => $r['Meter'], 'due' => $r['DueDate'],
            'loc' => $r['Location Status'], 'shop' => $r['Shop'],
            'status' => $pct === null ? null : ($pct > 100 ? 'Overdue' : ($pct >= 90 ? 'Due Soon' : 'OK')),
        ] + asset_pick($r);
        $iv = $num($r['Interval']);
        $last = count($rows) - 1;
        $rows[$last]['utilPct'] = ($iv && $iv > 0 && $rows[$last]['util'] !== null) ? round($rows[$last]['util'] * 100 / $iv, 1) : null;
        $rows[$last]['balPct'] = ($iv && $iv > 0 && $rows[$last]['balance'] !== null) ? round($rows[$last]['balance'] * 100 / $iv, 1) : null;
        if ($r['RefreshedAt'] !== null && ($refreshed === null || $r['RefreshedAt'] > $refreshed)) $refreshed = $r['RefreshedAt'];
    }

    // A, B, DT, Annual (and Trailer Service on trailers) that a unit has no PMDue row for: fill from the unit's
    // last completed record of that service in dbo.PMHistory. Best effort -- the page works without it.
    try {
        $svcKey = function ($name) { return strtolower(preg_replace('/\s+/', ' ', trim((string)$name))); };
        $tractorSvc = ['a service' => 'A Service', 'b service' => 'B Service', 'dt service' => 'DT Service', 'annual safety' => 'Annual Safety'];
        $trailerSvc = ['trailer service' => 'Trailer Service', 'annual safety' => 'Annual Safety'];
        $have = []; $proto = [];
        foreach ($rows as $r) { $have[$r['unit']][$svcKey($r['comp'])] = true; if (!isset($proto[$r['unit']])) $proto[$r['unit']] = $r; }
        $hs = $pdo->query("
            SELECT x.[Unit], x.[Component Code], x.[Component], x.[Work Order], x.CompletedDate
            FROM (SELECT h.[Unit], h.[Component Code], h.[Component], h.[Work Order],
                         CONVERT(varchar(10), h.[Completed Date], 120) AS CompletedDate,
                         ROW_NUMBER() OVER (PARTITION BY h.[Unit], h.[Component] ORDER BY h.[Completed Date] DESC, h.[Work Order] DESC) AS rn
                  FROM dbo.PMHistory h
                  WHERE h.[Completed Date] IS NOT NULL
                    AND (h.[Component] LIKE '%Service%' OR h.[Component] LIKE '%Annual%')) x
            WHERE x.rn = 1");
        foreach ($hs->fetchAll() as $hr) {
            $u = trim((string)$hr['Unit']); $k = $svcKey($hr['Component']);
            if (!isset($proto[$u]) || isset($have[$u][$k])) continue;
            $isTrailer = asset_type_is_trailer($proto[$u]['type']);
            if (!isset(($isTrailer ? $trailerSvc : $tractorSvc)[$k])) continue;
            $row = $proto[$u];
            foreach (['duePct', 'interval', 'util', 'balance', 'due', 'utilPct', 'balPct', 'status', 'meter', 'loc', 'shop'] as $f) $row[$f] = null;
            $row['code'] = $hr['Component Code']; $row['comp'] = $hr['Component'];
            $row['last'] = $hr['CompletedDate']; $row['hist'] = trim((string)$hr['Work Order']);
            $rows[] = $row; $have[$u][$k] = true;
        }
    } catch (Throwable $e) { /* PMHistory not readable yet: leave the gaps */ }
} catch (Throwable $e) {
    $loadError = safe_err($e);
}
$breadcrumb = '<a href="' . BASE_URL . '/maintenance/">Maintenance</a> / PM Status';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>PM Status</title>
<?php require __DIR__ . '/../_style.php'; ?>
<style>
  .grp-row td{background:#e9edf3; color:var(--navy); font-size:12.5px; padding:7px 10px; border-top:2px solid var(--navy2); text-align:left;}
  .grp-row{cursor:pointer; user-select:none;} .grp-row:hover td{background:#dde3ec;}
  .grp-chev{display:inline-block; width:16px; color:var(--navy2);}
  .grp-row .grp-meta{margin-left:14px; font-weight:400; color:var(--muted);}
</style>
</head>
<body data-page="pm-due">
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
        <span class="control-group-label" title="Over 100% Overdue, 90 to 100% Due Soon, otherwise OK">Status</span>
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
      <div class="control-group">
        <span class="control-group-label">Activity</span>
        <div class="control-group-row"><select id="activitySel" class="unit-select"></select></div>
      </div>
      <div class="control-group">
        <span class="control-group-label">Meter</span>
        <div class="control-group-row"><select id="meterSel" class="unit-select"></select></div>
      </div>
      <div class="control-group">
        <span class="control-group-label">Shop</span>
        <div class="control-group-row"><select id="shopSel" class="unit-select"></select></div>
      </div>
      <div class="control-group" id="rowsGroup">
        <span class="control-group-label" title="Applies while Status is All. Pick Due Soon, OK or Overdue to see every component with that status.">Rows (Status: All)</span>
        <div class="control-group-row">
          <div class="seg" id="rowsSeg">
            <button data-main="1" class="active">A, B, DT, Annual</button>
            <button data-main="">Every Component</button>
          </div>
        </div>
      </div>
      <div class="control-group">
        <span class="control-group-label">Find</span>
        <div class="control-group-row"><input type="text" id="searchInput" class="text-input" placeholder="Unit or component&hellip;"></div>
      </div>
    </div>
  </header>
  <div class="stat-bar" id="statBar"></div>
  <div class="body">
    <div class="table-search">
      <div class="seg small" id="groupSeg" title="Fold the rows into expandable groups (starts collapsed)">
        <button data-group="" class="active">No Grouping</button>
        <button data-group="month">By Due Month</button>
        <button data-group="unit">By Unit</button>
        <button data-group="comp">By Component</button>
        <button data-group="shop">By Shop</button>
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
        <div class="load-error"><strong>Couldn't load PM Status.</strong><br><?= h($loadError) ?><br><br>
        If this says the SELECT permission was denied, run <code>sql/61_Maintenance-PMDue-Indexes-And-Grants.sql</code>.</div>
      <?php else: ?>
      <table id="tbl">
        <thead><tr id="headRow"></tr></thead>
        <tbody id="tbody"></tbody>
      </table>
      <div class="empty-state" id="emptyState" style="display:none;">No PM items match the current filters.</div>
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

  var state = { main: '1', group: '', activity: '', meter: '', shop: '', status: '', type: '', ustatus: '', q: '', sortKey: 'duePct', sortDir: -1 };
  var openGroups = {};   // month keys the user has expanded; every group starts collapsed
  var today = new Date().toISOString().slice(0, 10);

  var COLS = [
    { k: 'unit', t: 'Unit', l: 1 }, { k: 'type', t: 'Unit Type', l: 1 }, { k: 'ustatus', t: 'Unit Status', l: 1 },
    { k: 'make', t: 'Make', l: 1 }, { k: 'model', t: 'Model', l: 1 }, { k: 'year', t: 'Year' },
    { k: 'atype', t: 'Asset Type', l: 1, tip: 'Cab type for a tractor (Daycab/Bunk), trailer type for a trailer' },
    { k: 'active', t: 'Asset Active', tip: 'Active flag on the asset record' },
    { k: 'engine', t: 'Engine', l: 1 }, { k: 'axles', t: 'Axles' }, { k: 'serial', t: 'Serial Number', l: 1 }, { k: 'inservice', t: 'In Service' },
    { k: 'activity', t: 'Activity', l: 1 }, { k: 'code', t: 'Component Code', l: 1 }, { k: 'comp', t: 'Component', l: 1 },
    { k: 'last', t: 'Last Done' },
    { k: 'due', t: 'Due Date', tip: 'Last Done plus the Interval (when the meter is days).' },
    { k: 'duePct', t: 'Due %', tip: 'Utilization divided by Interval. 100% = due, over 100% = overdue.' },
    { k: 'meter', t: 'Meter', l: 1, tip: 'What Interval, Utilization and Remaining are measured in.' },
    { k: 'interval', t: 'Interval', tip: 'Length of the cycle, in the Meter unit.' },
    { k: 'util', t: 'Utilization', tip: 'Amount of the interval used since the item was last done.' },
    { k: 'utilPct', t: 'Utilization %', tip: 'Utilization divided by Interval: share of the cycle already used.' },
    { k: 'balance', t: 'Remaining', tip: 'Interval minus Utilization: what is left until due. Negative = overdue.' },
    { k: 'balPct', t: 'Remaining %', tip: 'Remaining divided by Interval: share of the cycle left. Negative = overdue.' },
    { k: 'loc', t: 'Location Status', l: 1 }, { k: 'shop', t: 'Shop', l: 1 },
    { k: 'status', t: 'Status', l: 1 }
  ];
  var chooser = setupColumnChooser({ btn: 'columnsBtn', pop: 'columnsPopover', cols: COLS, storageKey: 'maintenance-pm-due-columns',
    defaultHidden: ['atype', 'engine', 'axles', 'serial', 'inservice', 'model', 'active', 'code'], onChange: function () { render(); } });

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
  fillSelect('ustatusSel', uniq(ALL, 'ustatus'), 'All Unit Statuses');
  document.getElementById('typeSel').addEventListener('change', function () { state.type = this.value; render(); });
  [['activitySel', 'activity', 'All Activities', 'activity'], ['meterSel', 'meter', 'All Meters', 'meter'], ['shopSel', 'shop', 'All Shops', 'shop']].forEach(function (p) {
    fillSelect(p[0], uniq(ALL, p[1]), p[2]);
    document.getElementById(p[0]).addEventListener('change', function () { state[p[3]] = this.value; render(); });
  });
  document.getElementById('ustatusSel').addEventListener('change', function () { state.ustatus = this.value; render(); });
  document.getElementById('searchInput').addEventListener('input', function () { state.q = this.value.trim().toLowerCase(); render(); });
  document.getElementById('headRow').addEventListener('click', function (e) {
    var th = e.target.closest('th[data-sort-key]'); if (!th) return;
    var k = th.dataset.sortKey;
    if (state.sortKey === k) state.sortDir = -state.sortDir; else { state.sortKey = k; state.sortDir = 1; }
    render();
  });

  function filtered(withHist){
    return ALL.filter(function (r) {
      if (r.hist && !withHist) return false;   // rows filled from PMHistory only appear in the A/B/DT/Annual view
      if (state.status && r.status !== state.status) return false;
      if (state.type && r.type !== state.type) return false;
      if (state.ustatus && r.ustatus !== state.ustatus) return false;
      if (state.activity && r.activity !== state.activity) return false;
      if (state.meter && r.meter !== state.meter) return false;
      if (state.shop && r.shop !== state.shop) return false;
      if (state.q && (String(r.unit) + ' ' + (r.comp || '') + ' ' + (r.code || '')).toLowerCase().indexOf(state.q) === -1) return false;
      return true;
    });
  }
  // The main services per unit: A, B and DT Service, Annual Safety (and Trailer Service for trailers).
  function isMain(r){ return /^\s*(a|b|dt|trailer)\s+service\s*$/i.test(r.comp || '') || /^\s*annual\s+safety\s*$/i.test(r.comp || ''); }
  document.getElementById('rowsSeg').addEventListener('click', function (e) {
    var b = e.target.closest('button'); if (!b) return;
    state.main = b.dataset.main;
    [].forEach.call(this.children, function (x) { x.classList.toggle('active', x === b); });
    render();
  });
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
    var in30 = new Date(Date.now() + 30 * 86400000).toISOString().slice(0, 10);
    var soon = rows.filter(function (r) { return r.due && r.due >= today && r.due <= in30; }).length;
    var units = {}; rows.forEach(function (r) { units[r.unit] = 1; });
    var html = '<div class="stat"><div class="k">PM Items</div><div class="v">' + rows.length.toLocaleString() + '</div></div>';
    html += '<div class="stat"><div class="k">Units</div><div class="v">' + Object.keys(units).length.toLocaleString() + '</div></div>';
    statuses.forEach(function (s) {
      var n = rows.filter(function (r) { return r.status === s; }).length;
      html += '<div class="stat clickable' + (state.status === s ? ' active' : '') + '" data-status="' + esc(s) + '" title="Show only ' + esc(s) + '"><div class="k">' + esc(s) + '</div><div class="v">' + n.toLocaleString() + '</div></div>';
    });
    html += '<div class="stat" title="Average of Utilization / Interval across these items"><div class="k">Avg Due %</div><div class="v">' + (avgPct === null ? '&mdash;' : fmtNum(avgPct, 1) + '%') + '</div></div>';
    html += '<div class="stat" title="Due % over 100 (remaining below zero)"><div class="k">Overdue (&gt;100%)</div><div class="v' + (overdue ? ' flag' : '') + '">' + overdue.toLocaleString() + '</div></div>';
    html += '<div class="stat" title="Items whose Due Date falls in the next 30 days"><div class="k">Due Date in 30 Days</div><div class="v">' + soon.toLocaleString() + '</div></div>';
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
  document.getElementById('tbody').addEventListener('click', function (e) {
    var tr = e.target.closest('tr.grp-row'); if (!tr) return;
    var k = tr.dataset.grp; openGroups[k] = !openGroups[k]; render();
  });
  document.getElementById('expandAllBtn').addEventListener('click', function () { lastGroupKeys.forEach(function (k) { openGroups[k] = true; }); render(); });
  document.getElementById('collapseAllBtn').addEventListener('click', function () { openGroups = {}; render(); });
  var MONTHS = ['January','February','March','April','May','June','July','August','September','October','November','December'];
  function groupKey(r){
    if (state.group === 'month') return r.due ? r.due.slice(0, 7) : '';
    if (state.group === 'unit') return r.unit || '';
    if (state.group === 'shop') return r.shop || '';
    return r.comp || r.code || '';
  }
  function groupLabel(k){
    if (k === '') return state.group === 'month' ? 'No due date' : '(none)';
    return state.group === 'month' ? monthLabel(k) : k;
  }
  function monthLabel(key){ return key === '' ? 'No due date' : MONTHS[Number(key.slice(5, 7)) - 1] + ' ' + key.slice(0, 4); }
  function groupHeaderRow(key, label, rows, span){
    var pcts = rows.filter(function (r) { return r.duePct !== null; });
    var avg = pcts.length ? pcts.reduce(function (s, r) { return s + r.duePct; }, 0) / pcts.length : null;
    var over = rows.filter(function (r) { return (r.duePct !== null && r.duePct > 100) || (r.balance !== null && r.balance < 0); }).length;
    return '<tr class="grp-row" data-grp="' + esc(key) + '"><td colspan="' + span + '"><span class="grp-chev">' + (openGroups[key] ? '\u25BE' : '\u25B8') + '</span><strong>' + esc(label) + '</strong>' +
      '<span class="grp-meta">' + rows.length.toLocaleString() + ' item' + (rows.length === 1 ? '' : 's') +
      (avg === null ? '' : ' &middot; avg Due % ' + fmtNum(avg, 1) + '%') +
      (over ? ' &middot; <span class="num-bad">' + over.toLocaleString() + ' overdue</span>' : '') + '</span></td></tr>';
  }

  function render(){
    var rows = filtered();
    renderStats(rows);   // tiles count every component, so they match what a status click shows
    var narrowing = !state.status && state.main === '1';
    document.getElementById('rowsGroup').style.opacity = state.status ? '.45' : '';
    var before = rows.length;
    if (narrowing) rows = filtered(true).filter(isMain);
    rows.sort(cmp);
    drawHead();
    document.getElementById('countNote').textContent = rows.length.toLocaleString() + (narrowing ? ' A, B, DT and Annual items (from ' + before.toLocaleString() + ' PM items; missing ones filled from PM History) of ' : ' of ') + ALL.filter(function (x) { return !x.hist; }).length.toLocaleString() + ' PM items';
    document.getElementById('emptyState').style.display = rows.length ? 'none' : 'block';
    var vis = COLS.filter(function (c) { return chooser.visible(c.k); });
    function rowHtml(r){ return '<tr>' + vis.map(function (c) { return cell(c, r); }).join('') + '</tr>'; }
    document.getElementById('groupBtns').style.display = state.group ? 'inline-flex' : 'none';
    if (state.group) {
      var by = {};
      rows.forEach(function (r) { var k = groupKey(r); (by[k] = by[k] || []).push(r); });
      var keys = Object.keys(by).sort(function (a, b) { return a === '' ? 1 : (b === '' ? -1 : a.localeCompare(b, undefined, { numeric: true })); });
      document.getElementById('tbody').innerHTML = keys.map(function (k) {
        return groupHeaderRow(k, groupLabel(k), by[k], vis.length) + (openGroups[k] ? by[k].map(rowHtml).join('') : '');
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
      case 'status': if (r.hist) return '<td class="l"><span class="pill" style="background:#ece9df;color:#6b6759;" title="Not in the current PM list. Last done on work order ' + esc(r.hist) + ' (from PM History).">Last done (history)</span></td>'; return '<td class="l">' + (v ? '<span class="pill ' + statusClass(v) + '">' + esc(v) + '</span>' : '') + '</td>';
      default: return '<td class="l">' + esc(v == null ? '' : v) + '</td>';
    }
  }
  render();
})();
</script>
</body>
</html>
