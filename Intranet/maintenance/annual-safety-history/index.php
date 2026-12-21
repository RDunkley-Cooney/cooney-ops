<?php
/**
 * Annual Safety History -- one row per annual-safety work order from dbo.AnnualSafetyHistory
 * (rebuilt daily): when it was opened/completed/closed, how long since the previous one,
 * and whether it was late. Embedded once and filtered/sorted/grouped in the browser. It always shows the
 * full history (no date picker).
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('maintenance-annual-safety-history');
require __DIR__ . '/../_asset.php';

$rows = [];
$loadError = null;
$refreshed = null;
try {
    $pdo = get_pdo();
    $num = function ($v) { return $v === null ? null : (float)$v; };
    $int = function ($v) { return $v === null ? null : (int)$v; };
    // The history tables now call it [Next Due Date]; older copies still say [Due Date].
    $dueCol = $pdo->query("SELECT CASE WHEN COL_LENGTH('dbo.AnnualSafetyHistory', 'Next Due Date') IS NOT NULL THEN 'Next Due Date' ELSE 'Due Date' END")->fetchColumn() ?: 'Next Due Date';
    $dueCol = $dueCol === 'Due Date' ? 'Due Date' : 'Next Due Date';
    $stmt = $pdo->query("
        SELECT h.[Unit], h.[Unit Type], h.[Work Order], h.[Job Status], h.[Order Status], h.[Section Status],
               CONVERT(varchar(10), h.[Opened Date], 120) AS OpenedDate,
               CONVERT(varchar(10), h.[Completed Date], 120) AS CompletedDate,
               CONVERT(varchar(10), h.[Closed Date], 120) AS ClosedDate,
               CONVERT(varchar(10), h.[Previous Completed], 120) AS PreviousCompleted,
               h.[Days Since Previous],
               CONVERT(varchar(10), h.[" . $dueCol . "], 120) AS DueDate,
               h.[Due % At Completion], h.[Days Late],
               CONVERT(varchar(19), h.[Refreshed At], 120) AS RefreshedAt,
               " . asset_select_sql() . "
        FROM dbo.AnnualSafetyHistory h
        " . asset_apply_sql('h') . "
        ORDER BY COALESCE(h.[Completed Date], h.[Opened Date]) DESC, h.[Unit]
    ");
    foreach ($stmt->fetchAll() as $r) {
        // Units in the asset tables, plus any not-yet-added unit marked Include on Maintenance > Missing Assets.
        if (!asset_keep($r)) continue;
        $rows[] = [
            'unit' => trim((string)$r['Unit']), 'type' => $r['Unit Type'],
            'wo' => $r['Work Order'], 'job' => $r['Job Status'], 'order' => $r['Order Status'], 'section' => $r['Section Status'],
            'opened' => $r['OpenedDate'], 'completed' => $r['CompletedDate'], 'closed' => $r['ClosedDate'],
            'prev' => $r['PreviousCompleted'], 'since' => $int($r['Days Since Previous']), 'due' => $r['DueDate'],
            'duePct' => $num($r['Due % At Completion']), 'late' => $int($r['Days Late']),
            'when' => $r['CompletedDate'] ?: $r['OpenedDate'],
        ] + asset_pick($r);
        if ($r['RefreshedAt'] !== null && ($refreshed === null || $r['RefreshedAt'] > $refreshed)) $refreshed = $r['RefreshedAt'];
    }
} catch (Throwable $e) {
    $loadError = safe_err($e);
}
$breadcrumb = '<a href="' . BASE_URL . '/maintenance/">Maintenance</a> / Annual Safety History';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Annual Safety History</title>
<?php require __DIR__ . '/../_style.php'; ?>
<style>
  .grp-row td{background:#e9edf3; color:var(--navy); font-size:12.5px; padding:7px 10px; border-top:2px solid var(--navy2); text-align:left;}
  .grp-row{cursor:pointer; user-select:none;} .grp-row:hover td{background:#dde3ec;}
  .grp-chev{display:inline-block; width:16px; color:var(--navy2);}
  .grp-row .grp-meta{margin-left:14px; font-weight:400; color:var(--muted);}
</style>
</head>
<body data-page="annual-safety-history">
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
        <span class="control-group-label">Unit Type</span>
        <div class="control-group-row"><select id="typeSel" class="unit-select"></select></div>
      </div>
      <div class="control-group">
        <span class="control-group-label" title="From the Active flag on the asset record">Unit Status</span>
        <div class="control-group-row"><select id="ustatusSel" class="unit-select"></select></div>
      </div>
      <div class="control-group">
        <span class="control-group-label">Owned</span>
        <div class="control-group-row"><select id="ownedSel" class="unit-select"></select></div>
      </div>
      <div class="control-group">
        <span class="control-group-label">Job Status</span>
        <div class="control-group-row"><select id="jobSel" class="unit-select"></select></div>
      </div>
      <div class="control-group">
        <span class="control-group-label">Timing</span>
        <div class="control-group-row">
          <div class="seg" id="lateSeg">
            <button data-late="" class="active">All</button>
            <button data-late="late">Late only</button>
            <button data-late="ontime">On time</button>
          </div>
        </div>
      </div>
      <div class="control-group">
        <span class="control-group-label">Find</span>
        <div class="control-group-row"><input type="text" id="searchInput" class="text-input" placeholder="Unit or work order&hellip;"></div>
      </div>
    </div>
  </header>
  <div class="stat-bar" id="statBar"></div>
  <div class="body">
    <div class="table-search">
      <div class="seg small" id="groupBySeg">
        <button data-group="none" class="active">All Rows</button>
        <button data-group="unit">By Unit</button>
        <button data-group="type">By Unit Type</button>
        <button data-group="owned">By Owned</button>
      </div>
      <div class="seg small" id="foldSeg" title="Fold the work orders into expandable groups (starts collapsed)">
        <button data-fold="" class="active">No Folding</button>
        <button data-fold="month">By Month</button>
        <button data-fold="unit">By Unit</button>
        <button data-fold="type">By Unit Type</button>
        <button data-fold="owned">By Owned</button>
      </div>
      <span id="foldBtns" style="display:none;gap:6px;">
        <button type="button" class="small-btn" id="expandAllBtn" style="background:var(--navy2);color:#d8dee8;border:none;border-radius:5px;padding:6px 10px;font-size:11px;cursor:pointer;">Expand all</button>
        <button type="button" class="small-btn" id="collapseAllBtn" style="background:var(--navy2);color:#d8dee8;border:none;border-radius:5px;padding:6px 10px;font-size:11px;cursor:pointer;">Collapse all</button>
      </span>
      <span class="count-note" id="countNote"></span>
      <span class="spacer"></span>
      <div style="position:relative;" id="columnsWrap">
        <button type="button" id="columnsBtn" class="small-btn" style="background:var(--navy2);color:#d8dee8;border:none;border-radius:5px;padding:6px 10px;font-size:11px;cursor:pointer;">Choose Columns&hellip;</button>
        <div class="columns-popover" id="columnsPopover" style="display:none;"></div>
      </div>
      <button type="button" class="small-btn" id="csvBtn" style="background:var(--navy2);color:#d8dee8;border:none;border-radius:5px;padding:6px 10px;font-size:11px;cursor:pointer;">Export CSV</button>
    </div>
    <div class="table-wrap">
      <?php if ($loadError): ?>
        <div class="load-error"><strong>Couldn't load Annual Safety History.</strong><br><?= h($loadError) ?><br><br>
        If this says the SELECT permission was denied, run <code>sql/58_Maintenance-AnnualSafety-Indexes-And-Grants.sql</code>.</div>
      <?php else: ?>
      <table id="tbl"><thead><tr id="headRow"></tr></thead><tbody id="tbody"></tbody></table>
      <div class="empty-state" id="emptyState" style="display:none;">No work orders match the current filters.</div>
      <div style="text-align:center;padding:10px;"><button type="button" id="moreBtn" class="pick-btn" style="display:none;">Show all rows</button></div>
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

  var ROW_LIMIT = 1000;
  var openGroups = {};   // fold keys the user has expanded; every group starts collapsed
  var state = { ustatus: '', fold: '',
                type: '', owned: '', job: '', late: '', q: '', group: 'none', showAll: false };
  var sort = { none: { key: 'when', dir: -1 }, unit: { key: 'unit', dir: 1 }, type: { key: 'name', dir: 1 }, owned: { key: 'name', dir: 1 } };

  var FLAT_COLS = [
    { k: 'unit', t: 'Unit', l: 1 }, { k: 'type', t: 'Unit Type', l: 1 },
    { k: 'make', t: 'Make', l: 1 }, { k: 'model', t: 'Model', l: 1 }, { k: 'year', t: 'Year' },
    { k: 'atype', t: 'Asset Type', l: 1, tip: 'Cab type for a tractor (Daycab/Bunk), trailer type for a trailer' },
    { k: 'owned', t: 'Owned', l: 1 }, { k: 'active', t: 'Asset Active', tip: 'Active flag on the asset record' },
    { k: 'engine', t: 'Engine', l: 1 }, { k: 'axles', t: 'Axles' }, { k: 'serial', t: 'Serial Number', l: 1 }, { k: 'inservice', t: 'In Service' },
    { k: 'wo', t: 'Work Order', l: 1 }, { k: 'job', t: 'Job Status', l: 1 }, { k: 'order', t: 'Order Status', l: 1 },
    { k: 'section', t: 'Section Status', l: 1 }, { k: 'opened', t: 'Opened' }, { k: 'completed', t: 'Completed' },
    { k: 'closed', t: 'Closed' }, { k: 'prev', t: 'Previous Completed' }, { k: 'since', t: 'Days Since Previous' },
    { k: 'due', t: 'Next Due Date', tip: 'The due date that applied to the next PM after this completion' }, { k: 'duePct', t: 'Due % At Completion', tip: 'Days used divided by the 365-day interval when the safety was done. Over 100% = done after it was due.' }, { k: 'late', t: 'Days Late', tip: 'Completion date minus (previous completion + the interval). Blank for a unit\'s first completion. Uses the schedule\'s current interval, so rows from before an interval change can be slightly off.' }
  ];
  var chooser = setupColumnChooser({ btn: 'columnsBtn', pop: 'columnsPopover', cols: FLAT_COLS, storageKey: 'maintenance-annual-safety-history-columns',
    defaultHidden: ['atype', 'engine', 'axles', 'serial', 'inservice', 'model', 'active'], onChange: function () { render(); } });
  function visCols(){ return FLAT_COLS.filter(function (c) { return chooser.visible(c.k); }); }
  function flatCell(c, r){
    var v = r[c.k], L = c.l ? ' class="l"' : '';
    switch (c.k) {
      case 'unit': return '<td class="l"><strong>' + esc(r.unit) + '</strong></td>';
      case 'opened': case 'completed': case 'closed': case 'prev': case 'due': return '<td>' + fmtDate(v) + '</td>';
      case 'since': return '<td>' + (v === null ? '&mdash;' : fmtNum(v, 0)) + '</td>';
      case 'duePct': return '<td' + (v !== null && v > 100 ? ' class="num-bad"' : '') + '>' + (v === null ? '&mdash;' : fmtNum(v, 2) + '%') + '</td>';
      case 'late': return '<td>' + lateCell(v) + '</td>';
      case 'active': return '<td>' + (v === null ? '&mdash;' : (v ? 'Yes' : 'No')) + '</td>';
      case 'inservice': return '<td>' + fmtDate(v) + '</td>';
      case 'year': case 'axles': return '<td>' + (v === null || v === undefined ? '&mdash;' : esc(v)) + '</td>';
      default: return '<td' + L + '>' + esc(v === null || v === undefined ? '' : v) + '</td>';
    }
  }
  var GROUP_COLS = [
    { k: 'name', t: 'Group', l: 1 }, { k: 'count', t: 'Work Orders' }, { k: 'units', t: 'Units' },
    { k: 'avgSince', t: 'Avg Days Since Previous' }, { k: 'lateCount', t: 'Late' }, { k: 'latePct', t: '% Late' },
    { k: 'avgLate', t: 'Avg Days Late (late only)' }, { k: 'maxLate', t: 'Max Days Late' },
    { k: 'avgDuePct', t: 'Avg Due % At Completion' }, { k: 'lastCompleted', t: 'Last Completed' }
  ];

  // ---- other filters
  fillSelect('typeSel', uniq(ALL, 'type'), 'All Unit Types');
  fillSelect('jobSel', uniq(ALL, 'job'), 'All Job Statuses');
  ALL.forEach(function (r) { r.ustatus = r.active === null || r.active === undefined ? 'No asset record' : (r.active ? 'Active' : 'Inactive'); });
  fillSelect('ustatusSel', uniq(ALL, 'ustatus'), 'All Unit Statuses');
  document.getElementById('ustatusSel').addEventListener('change', function () { state.ustatus = this.value; render(); });
  fillSelect('ownedSel', uniq(ALL, 'owned'), 'All Owners');
  [['typeSel', 'type'], ['ownedSel', 'owned'], ['jobSel', 'job']].forEach(function (p) {
    document.getElementById(p[0]).addEventListener('change', function () { state[p[1]] = this.value; render(); });
  });
  document.getElementById('searchInput').addEventListener('input', function () { state.q = this.value.trim().toLowerCase(); render(); });
  function bindSeg(id, attr, key, after){
    var seg = document.getElementById(id);
    seg.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) return;
      state[key] = b.dataset[attr]; state.showAll = false;
      [].forEach.call(seg.children, function (x) { x.classList.toggle('active', x === b); });
      render();
    });
  }
  bindSeg('lateSeg', 'late', 'late');
  bindSeg('groupBySeg', 'group', 'group');
  document.getElementById('moreBtn').addEventListener('click', function () { state.showAll = true; render(); });

  function filtered(){
    return ALL.filter(function (x) {
      if (state.type && x.type !== state.type) return false;
      if (state.owned && x.owned !== state.owned) return false;
      if (state.ustatus && x.ustatus !== state.ustatus) return false;
      if (state.job && x.job !== state.job) return false;
      if (state.late === 'late' && !(x.late > 0)) return false;
      if (state.late === 'ontime' && (x.late === null || x.late > 0)) return false;
      if (state.q && (String(x.unit) + ' ' + (x.wo || '')).toLowerCase().indexOf(state.q) === -1) return false;
      return true;
    });
  }
  function avg(arr){ return arr.length ? arr.reduce(function (s, v) { return s + v; }, 0) / arr.length : null; }
  function summarize(rows){
    var since = rows.filter(function (r) { return r.since !== null; }).map(function (r) { return r.since; });
    var lateRows = rows.filter(function (r) { return r.late !== null && r.late > 0; });
    var judged = rows.filter(function (r) { return r.late !== null; });
    var pct = rows.filter(function (r) { return r.duePct !== null; }).map(function (r) { return r.duePct; });
    var units = {}; rows.forEach(function (r) { units[r.unit] = 1; });
    var last = null; rows.forEach(function (r) { if (r.completed && (!last || r.completed > last)) last = r.completed; });
    return {
      count: rows.length, units: Object.keys(units).length, avgSince: avg(since), lateCount: lateRows.length,
      latePct: judged.length ? lateRows.length * 100 / judged.length : null,
      avgLate: avg(lateRows.map(function (r) { return r.late; })),
      maxLate: lateRows.length ? Math.max.apply(null, lateRows.map(function (r) { return r.late; })) : null,
      avgDuePct: avg(pct), lastCompleted: last
    };
  }
  function renderStats(rows){
    var s = summarize(rows);
    var tiles = [
      ['Work Orders', s.count.toLocaleString()], ['Units', s.units.toLocaleString()],
      ['Avg Days Since Previous', s.avgSince === null ? '&mdash;' : fmtNum(s.avgSince, 0)],
      ['Late', s.lateCount.toLocaleString(), s.lateCount > 0], ['% Late', s.latePct === null ? '&mdash;' : fmtNum(s.latePct, 1) + '%', s.latePct > 0],
      ['Avg Days Late (late only)', s.avgLate === null ? '&mdash;' : fmtNum(s.avgLate, 1)],
      ['Max Days Late', s.maxLate === null ? '&mdash;' : fmtNum(s.maxLate, 0)],
      ['Avg Due % At Completion', s.avgDuePct === null ? '&mdash;' : fmtNum(s.avgDuePct, 1) + '%'],
      ['Last Completed', s.lastCompleted ? esc(s.lastCompleted) : '&mdash;'],
      ['Data Refreshed', '<span style="font-size:12px;">' + esc(fmtStamp(REFRESHED) || 'unknown') + '</span>']
    ];
    document.getElementById('statBar').innerHTML = tiles.map(function (t) {
      return '<div class="stat"><div class="k">' + t[0] + '</div><div class="v' + (t[2] ? ' flag' : '') + '">' + t[1] + '</div></div>';
    }).join('');
  }
  function buildGroups(rows){
    var by = {};
    rows.forEach(function (r) { var k = state.group === 'unit' ? r.unit : (state.group === 'owned' ? (r.owned || '(no asset record)') : (r.type || '(none)')); (by[k] = by[k] || []).push(r); });
    return Object.keys(by).map(function (k) { var s = summarize(by[k]); s.name = k; return s; });
  }
  function cmpBy(key, dir){
    return function (a, b) {
      var x = a[key], y = b[key];
      var bx = x === null || x === undefined || x === '', by = y === null || y === undefined || y === '';
      if (bx) return by ? 0 : 1; if (by) return -1;
      var r = (typeof x === 'number' && typeof y === 'number') ? x - y : String(x).localeCompare(String(y), undefined, { numeric: true });
      return r * dir;
    };
  }
  function drawHead(cols, s){
    document.getElementById('headRow').innerHTML = cols.map(function (c) {
      var on = s.key === c.k;
      return '<th' + (c.tip ? ' title="' + esc(c.tip) + '"' : '') + (c.l ? ' class="l' + (on ? ' sorted' : '') + '"' : (on ? ' class="sorted"' : '')) + ' data-sort-key="' + c.k + '">' + esc(c.t) +
        '<span class="sort-arrow">' + (on ? (s.dir > 0 ? '▲' : '▼') : '') + '</span></th>';
    }).join('');
  }
  function lateCell(v){ return v === null ? '&mdash;' : (v > 0 ? '<span class="num-bad">' + v + '</span>' : String(v)); }

  var lastFoldKeys = [];
  var MONTHS = ['January','February','March','April','May','June','July','August','September','October','November','December'];
  function foldKey(r){
    if (state.fold === 'month') return r.when ? r.when.slice(0, 7) : '';
    if (state.fold === 'unit') return r.unit || '';
    if (state.fold === 'owned') return r.owned || '';
    return r.type || '';
  }
  function foldLabel(k){
    if (k === '') return state.fold === 'month' ? 'No date' : (state.fold === 'owned' ? '(no asset record)' : '(none)');
    return state.fold === 'month' ? MONTHS[Number(k.slice(5, 7)) - 1] + ' ' + k.slice(0, 4) : k;
  }
  function foldHeaderRow(k, rows, span){
    var sm = summarize(rows);
    return '<tr class="grp-row" data-grp="' + esc(k) + '"><td colspan="' + span + '"><span class="grp-chev">' + (openGroups[k] ? '\u25BE' : '\u25B8') + '</span><strong>' + esc(foldLabel(k)) + '</strong>' +
      '<span class="grp-meta">' + rows.length.toLocaleString() + ' work order' + (rows.length === 1 ? '' : 's') +
      (state.fold === 'unit' ? '' : ' &middot; ' + sm.units.toLocaleString() + ' unit' + (sm.units === 1 ? '' : 's')) +
      (sm.lateCount ? ' &middot; <span class="num-bad">' + sm.lateCount.toLocaleString() + ' late</span>' : '') +
      (sm.avgDuePct === null ? '' : ' &middot; avg Due % at completion ' + fmtNum(sm.avgDuePct, 1) + '%') + '</span></td></tr>';
  }
  document.getElementById('foldSeg').addEventListener('click', function (e) {
    var b = e.target.closest('button'); if (!b) return;
    state.fold = b.dataset.fold; openGroups = {};
    [].forEach.call(this.children, function (x) { x.classList.toggle('active', x === b); });
    render();
  });
  document.getElementById('tbody').addEventListener('click', function (e) {
    var tr = e.target.closest('tr.grp-row'); if (!tr) return;
    var k = tr.dataset.grp; openGroups[k] = !openGroups[k]; render();
  });
  document.getElementById('expandAllBtn').addEventListener('click', function () { lastFoldKeys.forEach(function (k) { openGroups[k] = true; }); render(); });
  document.getElementById('collapseAllBtn').addEventListener('click', function () { openGroups = {}; render(); });

  function render(){
    var rows = filtered();
    renderStats(rows);
    var body = document.getElementById('tbody'), more = document.getElementById('moreBtn');
    more.style.display = 'none';
    var s = sort[state.group];
    if (state.group === 'none') {
      drawHead(visCols(), s);
      document.getElementById('columnsWrap').style.display = '';
      rows.sort(cmpBy(s.key, s.dir));
      var vc = visCols();
      document.getElementById('foldSeg').style.display = '';
      document.getElementById('foldBtns').style.display = state.fold ? 'inline-flex' : 'none';
      if (state.fold) {
        var by = {};
        rows.forEach(function (r) { var k = foldKey(r); (by[k] = by[k] || []).push(r); });
        var keys = Object.keys(by).sort(function (a, b) {
          if (a === '') return 1; if (b === '') return -1;
          return (state.fold === 'month' ? -1 : 1) * a.localeCompare(b, undefined, { numeric: true });
        });
        lastFoldKeys = keys;
        document.getElementById('countNote').textContent = rows.length.toLocaleString() + ' work orders in ' + keys.length.toLocaleString() + ' groups';
        body.innerHTML = keys.map(function (k) {
          return foldHeaderRow(k, by[k], vc.length) + (openGroups[k] ? by[k].map(function (r) {
            return '<tr>' + vc.map(function (c) { return flatCell(c, r); }).join('') + '</tr>';
          }).join('') : '');
        }).join('');
      } else {
        var shown = state.showAll ? rows : rows.slice(0, ROW_LIMIT);
        document.getElementById('countNote').textContent = rows.length.toLocaleString() + ' work orders' + (shown.length < rows.length ? ' (showing first ' + shown.length.toLocaleString() + ')' : '');
        if (shown.length < rows.length) { more.style.display = 'inline-block'; more.textContent = 'Show all ' + rows.length.toLocaleString() + ' rows'; }
        body.innerHTML = shown.map(function (r) {
          return '<tr>' + vc.map(function (c) { return flatCell(c, r); }).join('') + '</tr>';
        }).join('');
      }
      document.getElementById('emptyState').style.display = rows.length ? 'none' : 'block';
    } else {
      drawHead(GROUP_COLS, s);
      document.getElementById('columnsWrap').style.display = 'none';
      document.getElementById('foldSeg').style.display = 'none';
      document.getElementById('foldBtns').style.display = 'none';
      var groups = buildGroups(rows).sort(cmpBy(s.key, s.dir));
      document.getElementById('countNote').textContent = groups.length.toLocaleString() + (state.group === 'unit' ? ' units' : (state.group === 'owned' ? ' owner groups' : ' unit types'));
      body.innerHTML = groups.map(function (g) {
        return '<tr><td class="l"><strong>' + esc(g.name) + '</strong></td><td>' + g.count.toLocaleString() + '</td><td>' + g.units.toLocaleString() + '</td>' +
          '<td>' + (g.avgSince === null ? '&mdash;' : fmtNum(g.avgSince, 0)) + '</td><td>' + (g.lateCount ? '<span class="num-bad">' + g.lateCount + '</span>' : '0') + '</td>' +
          '<td>' + (g.latePct === null ? '&mdash;' : fmtNum(g.latePct, 1) + '%') + '</td><td>' + (g.avgLate === null ? '&mdash;' : fmtNum(g.avgLate, 1)) + '</td>' +
          '<td>' + (g.maxLate === null ? '&mdash;' : fmtNum(g.maxLate, 0)) + '</td><td>' + (g.avgDuePct === null ? '&mdash;' : fmtNum(g.avgDuePct, 1) + '%') + '</td>' +
          '<td>' + fmtDate(g.lastCompleted) + '</td></tr>';
      }).join('');
      document.getElementById('emptyState').style.display = groups.length ? 'none' : 'block';
    }
  }
  document.getElementById('headRow').addEventListener('click', function (e) {
    var th = e.target.closest('th[data-sort-key]'); if (!th) return;
    var s = sort[state.group], k = th.dataset.sortKey;
    if (s.key === k) s.dir = -s.dir; else { s.key = k; s.dir = 1; }
    render();
  });
  document.getElementById('csvBtn').addEventListener('click', function () {
    var rows = filtered();
    if (state.group === 'none') {
      var s = sort.none; rows.sort(cmpBy(s.key, s.dir));
      var vc = visCols();
      downloadCsv('annual-safety-history.csv', vc.map(function (c) { return c.t; }),
        rows.map(function (r) { return vc.map(function (c) { return r[c.k]; }); }));
    } else {
      var gs = sort[state.group], groups = buildGroups(rows).sort(cmpBy(gs.key, gs.dir));
      downloadCsv('annual-safety-history-by-' + state.group + '.csv', GROUP_COLS.map(function (c) { return c.t; }),
        groups.map(function (g) { return GROUP_COLS.map(function (c) { return g[c.k]; }); }));
    }
  });
  render();
})();
</script>
</body>
</html>
