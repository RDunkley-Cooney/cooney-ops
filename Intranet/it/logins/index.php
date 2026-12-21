<?php
/**
 * Login Activity Report.
 *
 * dbo.LoginActivity logs one row per login (logType='I') or logoff (logType='O') event,
 * not one row per session -- the matching event for a login is a separate row, same shape
 * as dbo.GateData's in/out gate scans. See it/logins/api/data.php for how those get paired
 * into sessions (reusing the self-correcting matching approach built for
 * gate/activity/api/data.php) and for what counts as "Unusual" here.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('it-logins');
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Login Activity Report</title>
<style>
  :root{
    --navy:#12233d; --navy2:#1c3457; --paper:#f6f4ee; --ink:#1b2430; --muted:#6b7686;
    --amber:#e8964a; --amber2:#c9762c; --line:#dedad0; --green2:#2c6e46; --red:#c1443f;
  }
  *{box-sizing:border-box;}
  html,body{margin:0;padding:0;height:100%;background:var(--paper);font-family:'Iowan Old Style','Georgia',serif;color:var(--ink);}
  #app{display:flex;flex-direction:column;height:100vh;}

  /* Same topbar used across every other report hub (includes/header.php) -- a plain div
     here (not a <header> element) so it doesn't pick up the report header{} rules below. */
  .topbar{
    background:#17212B; color:#fff; padding:10.5px 24px; flex-shrink:0;
    display:flex; align-items:baseline; gap:16px;
    font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
  }
  .topbar-home{ color:#fff; text-decoration:none; font-weight:600; letter-spacing:.01em; }
  .topbar .breadcrumb{ color:#C7D2DB; font-size:13px; }
  .topbar .breadcrumb a{ color:#C7D2DB; text-decoration:none; }
  .topbar .breadcrumb a:hover{ text-decoration:underline; }

  header{
    position:relative; min-height:44px; box-sizing:border-box;
    padding:14px 44px 12px 20px; background:var(--navy); color:#f2ede1;
    display:flex; flex-direction:column; gap:10px; justify-content:center;
    border-bottom:3px solid var(--amber);
  }
  header.collapsed{padding-top:10px; padding-bottom:10px;}
  header.collapsed .controls{display:none;}
  .filters-toggle{
    position:absolute; top:50%; right:14px; transform:translateY(-50%);
    width:26px; height:26px; padding:0;
    background:rgba(255,255,255,.08); border:1px solid #33507a; border-radius:6px;
    color:#d8dee8; cursor:pointer; display:flex; align-items:center; justify-content:center;
  }
  .filters-toggle:hover{background:rgba(255,255,255,.16);}
  .filters-toggle svg{width:13px; height:13px; transition:transform .15s ease;}
  header.collapsed .filters-toggle svg{transform:rotate(180deg);}

  .controls{display:flex; flex-wrap:wrap; align-items:flex-start; gap:10px; font-family:'Helvetica Neue',Arial,sans-serif;}
  .control-group{
    display:flex; flex-direction:column; align-items:center; gap:5px; padding:6px 10px;
    border:1px solid #33507a; border-radius:8px; background:rgba(28,52,87,.35);
    justify-content:flex-start;
  }
  .control-group-label{
    font-size:9px; text-transform:uppercase; letter-spacing:.07em; color:#9aa5bb;
    white-space:nowrap; text-align:center;
  }
  .control-group-row{display:flex; align-items:center; gap:8px; flex-wrap:wrap; justify-content:center;}
  .seg{display:flex; border:1px solid #33507a; border-radius:6px; overflow:hidden;}
  .seg button{
    background:var(--navy2); color:#d8dee8; border:none; padding:6px 12px; font-size:11.5px;
    cursor:pointer; letter-spacing:.02em; font-family:'Helvetica Neue',Arial,sans-serif; border-right:1px solid #33507a;
  }
  .seg button:last-child{border-right:none;}
  .seg button.active{background:var(--amber); color:#241300; font-weight:700;}
  .seg button:hover:not(.active){background:#243f66;}
  .date-input, .filter-select{
    background:#0e1a2e; color:#f2ede1; border:1px solid #33507a; border-radius:5px;
    padding:5px 7px; font-size:11px; font-family:'Helvetica Neue',Arial,sans-serif; color-scheme:dark;
  }
  .month-select{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px;
    padding:6px 10px; font-size:11.5px; font-family:'Helvetica Neue',Arial,sans-serif; cursor:pointer; max-width:160px;
  }
  .month-select:focus{outline:2px solid var(--amber);}
  .date-range-box{
    display:flex; align-items:center; gap:6px; background:var(--navy2); border:1px solid #33507a;
    border-radius:6px; padding:5px 8px;
  }
  .date-input{padding:4px 6px; font-size:11px;}
  .date-range-sep{color:#9aa5bb; font-size:10.5px;}

  .stat-bar{display:flex; gap:0; flex:0 0 auto; background:#efece2; border-bottom:1px solid var(--line); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; overflow-x:auto;}
  .stat{padding:6.75px 18px; border-right:1px solid var(--line); flex-shrink:0; min-width:110px;} .stat[data-v]{cursor:pointer;} .stat[data-v]:hover{background:#e6e2d4;}
  .stat .k{display:block; font-size:9.5px; text-transform:uppercase; letter-spacing:.07em; color:#6b7686; white-space:nowrap;}
  .stat .v{display:block; font-size:16px; font-weight:700; color:#12233d; font-family:inherit; white-space:nowrap;} .stat .v.flag{color:#c0392b;}
  #statBar{background:#efece2 !important; border-bottom:1px solid #d7d2c3 !important;} #statBar .stat{border-right:1px solid #d7d2c3;}
  #statBar .stat .k{color:#6b7686 !important;} #statBar .stat .v{color:#12233d !important;} #statBar .stat .v.flag{color:#c0392b !important;}
  #statBar .stat.on{background:#dfe8f5 !important; box-shadow:inset 0 -3px 0 #12233d;}

  .body{flex:1; display:flex; flex-direction:column; min-height:0; background:#fff;}
  .table-wrap{flex:1; overflow:auto;}
  table{width:100%; border-collapse:collapse; font-size:12px; font-family:'Helvetica Neue',Arial,sans-serif;}
  th{
    position:sticky; top:0; background:#faf8f2; border-bottom:2px solid var(--line); text-align:left;
    padding:8px 12px; font-size:10.5px; text-transform:uppercase; letter-spacing:.05em; color:var(--muted); white-space:nowrap;
  }
  th.sortable{cursor:pointer; user-select:none;}
  th.sortable:hover{color:var(--navy);}
  th.sortable::after{content:'\2195'; margin-left:5px; opacity:.35; font-size:10px;}
  th.sortable.sorted::after{opacity:1; content:'\2191';}
  th.sortable.sorted.desc::after{content:'\2193';}
  td{padding:7px 12px; border-bottom:1px solid var(--line); white-space:nowrap;}
  tr:hover td{background:#faf8f2;}
  .empty-state{padding:40px; text-align:center; color:var(--muted); font-style:italic;}
  .onsite-badge{background:#E5F3EC; color:#1F7A4D; font-size:10.5px; font-weight:700; padding:3px 8px; border-radius:4px;}
  .unknown-badge{background:#EEF1F3; color:#4B5A6B; font-size:10.5px; font-weight:700; padding:3px 8px; border-radius:4px;}
  .flag-pill{
    display:inline-block; background:#FBEAE8; color:var(--red); font-size:10px; font-weight:700;
    padding:2px 7px; border-radius:4px; margin:1px 3px 1px 0;
  }
  .num{text-align:right; font-variant-numeric:tabular-nums;}
  .user-expand{
    background:none; border:none; cursor:pointer; padding:0; font:inherit; color:inherit;
    display:flex; align-items:center; gap:6px;
  }
  .user-link{color:inherit; text-decoration:none;} .user-link:hover{color:var(--navy2); text-decoration:underline;}
  .user-expand:hover{color:var(--navy2); text-decoration:underline;}
  .expand-arrow{display:inline-block; width:10px; transition:transform .12s ease; color:var(--muted);}
  .expand-arrow.open{transform:rotate(90deg);}
  .detail-row td{background:#faf8f2; padding:0;}
  .detail-table{width:100%; border-collapse:collapse;}
  .detail-table th{position:static; background:#f2efe6; font-size:9.5px;}
  .detail-table td{padding:6px 12px 6px 40px; border-bottom:1px solid #ece8dc;}
  .detail-table tr:last-child td{border-bottom:none;}
  .detail-loading{padding:10px 12px 10px 40px; color:var(--muted); font-style:italic; font-size:11.5px;}

  /* ---- Chart panel ---- */
  .chart-panel{
    background:#fff; border-bottom:1px solid var(--line); flex-shrink:0;
    font-family:'Helvetica Neue',Arial,sans-serif;
  }
  .chart-header{
    display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px;
    padding:10px 18px 4px;
  }
  .chart-title{font-size:10.5px; text-transform:uppercase; letter-spacing:.07em; color:var(--muted);}
  .chart-svg-wrap{position:relative; padding:2px 18px 14px;}
  .chart-svg-wrap svg{display:block; width:100%; height:180px;}
  .chart-empty{padding:30px 18px; text-align:center; color:var(--muted); font-style:italic; font-size:12px;}
  .chart-tooltip{
    position:absolute; pointer-events:none; background:var(--navy); color:#f2ede1;
    border-radius:6px; padding:6px 10px; font-size:11px; line-height:1.5; white-space:nowrap;
    transform:translate(-50%, -100%); margin-top:-10px; opacity:0; transition:opacity .08s ease;
    box-shadow:0 2px 8px rgba(0,0,0,.25); z-index:5;
  }
  .chart-tooltip.visible{opacity:1;}
  .chart-tooltip .t-date{color:#9aa5bb; font-size:9.5px; text-transform:uppercase; letter-spacing:.05em;}
  .chart-tooltip .t-val{font-weight:700;}
</style>
<?php require __DIR__ . '/../../telematics/_filters.php'; ?>
</head>
<body>
<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><a href="<?= h(BASE_URL) ?>/it/">IT Reports</a> / Login Activity</nav>
  </div>
  <header id="reportHeader">
    <button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
    </button>
    <div class="controls">
      <div class="control-group" id="dateSelectionsGroup">
        <div class="control-group-label">Date Selections</div>
        <div class="control-group-row">
          <select id="dateSeg" class="month-select" style="width:100%; max-width:none;">
            <option value="custom">Custom Range</option>
            <option value="today">Today</option>
            <option value="yesterday" selected>Yesterday</option>
            <option value="thisweek">This Week</option>
            <option value="thismonth">This Month</option>
            <option value="thisyear">This Year</option>
            <option value="lastyear">Last Year</option>
          </select>
        </div>
        <div class="control-group-row">
          <div class="date-range-box">
            <input type="date" id="startDt" class="date-input">
            <span class="date-range-sep">to</span>
            <input type="date" id="endDt" class="date-input">
          </div>
        </div>
      </div>
      <div class="control-group">
        <div class="control-group-label">User</div>
        <div class="control-group-row"><select id="userSelect" class="filter-select"><option value="">All</option></select></div>
      </div>
      <div class="control-group">
        <div class="control-group-label">Machine</div>
        <div class="control-group-row"><select id="machineSelect" class="filter-select"><option value="">All</option></select></div>
      </div>
      <div class="control-group">
        <div class="control-group-label">View</div>
        <div class="control-group-row">
          <div class="seg" id="viewSeg">
            <button type="button" data-view="all" class="active">All Sessions</button>
            <button type="button" data-view="current">Currently Logged In</button>
            <button type="button" data-view="unusual">Unusual</button>
          </div>
        </div>
      </div>
      <div class="control-group">
        <div class="control-group-label">Group</div>
        <div class="control-group-row">
          <div class="seg" id="groupSeg">
            <button type="button" data-group="none" class="active">Sessions</button>
            <button type="button" data-group="user">By User</button>
          </div>
        </div>
      </div>
    </div>
  </header>

  <div class="stat-bar" id="statBar">
    <div class="stat" data-v="all" title="Click to filter"><div class="k">Total Sessions</div><div class="v" id="statTotal">--</div></div>
    <div class="stat" data-v="current" title="Click to filter"><div class="k">Currently Logged In</div><div class="v" id="statCurrent">--</div></div>
    <div class="stat" data-v="unusual" title="Click to filter"><div class="k">Unusual</div><div class="v" id="statUnusual">--</div></div>
    <div class="stat"><div class="k" title="Average of the per-day total durations over the selected range (days with completed sessions)">Avg Daily Total</div><div class="v" id="statAvgDur">--</div></div>
  </div>

  <div class="chart-panel">
    <div class="chart-header">
      <div class="chart-title" id="chartTitle">Logins per day</div>
      <div class="seg" id="chartSeg">
        <button type="button" data-metric="login" class="active">Logins</button>
        <button type="button" data-metric="out">Logouts</button>
        <button type="button" data-metric="duration">Total Duration</button>
      </div>
    </div>
    <div class="chart-svg-wrap" id="chartWrap">
      <div class="chart-tooltip" id="chartTooltip"></div>
    </div>
  </div>

  <div class="body">
    <div class="table-wrap">
      <table id="sessionsTable">
        <thead id="tableHead"></thead>
        <tbody id="tableBody"><tr><td class="empty-state">Loading&hellip;</td></tr></tbody>
      </table>
    </div>
  </div>
</div>

<script>
(function () {
  "use strict";
  var API_URL = <?= json_encode(BASE_URL . '/it/logins/api/data.php') ?>;

  var FLAG_LABELS = {
    'out-only': 'No matching login',
    'stuck-open': 'Still open, unusually long',
    'short-session': 'Very short session',
    'new-machine': 'First time on this machine',
    'new-ip': 'First time from this IP'
  };

  var state = { view: 'all', group: 'none', user: '', machine: '', chartMetric: 'login' };
  // One hue per metric, from the app's fixed categorical order (slot 1/2/3) -- since only
  // one metric is charted at a time there's no adjacency/legend concern, but keeping each
  // metric pinned to its own hue (rather than reusing one color for all three) means the
  // color stays a stable identity cue for that metric across switches.
  var CHART_METRICS = {
    login: { key: 'LoginCount', label: 'Logins', color: '#2a78d6', title: 'Logins per day', fmt: fmtCount },
    out: { key: 'LogoutCount', label: 'Logouts', color: '#eb6834', title: 'Logouts per day', fmt: fmtCount },
    duration: { key: 'TotalDurationMin', label: 'Total Duration', color: '#1baf7a', title: 'Total session duration per day', fmt: fmtDurChartVal }
  };
  var lastChartDays = [];
  // Sorting is done client-side against whatever rows the last fetch returned, kept
  // separately per table shape so switching Sessions <-> By User remembers each one's
  // own sort. Username expand/collapse (By User table only) fetches that one user's
  // individual sessions on first expand and caches them, since the summary row itself
  // doesn't carry the underlying records.
  var sortState = { sessions: { key: null, dir: 'asc' }, user: { key: null, dir: 'asc' } };
  var lastRows = [];
  var lastGroup = 'none';
  var expandedUsers = new Set();
  var userDetailCache = new Map(); // userName -> session rows (cleared whenever filters change)

  var startDtEl = document.getElementById('startDt');
  var endDtEl = document.getElementById('endDt');
  var userSelect = document.getElementById('userSelect');
  var machineSelect = document.getElementById('machineSelect');
  var viewSeg = document.getElementById('viewSeg');
  var groupSeg = document.getElementById('groupSeg');
  var dateSeg = document.getElementById('dateSeg');
  var tableHead = document.getElementById('tableHead');
  var tableBody = document.getElementById('tableBody');
  var chartSeg = document.getElementById('chartSeg');
  var chartWrap = document.getElementById('chartWrap');
  var chartTitle = document.getElementById('chartTitle');
  var chartTooltip = document.getElementById('chartTooltip');
  var reportHeader = document.getElementById('reportHeader');
  var filtersToggle = document.getElementById('filtersToggle');

  // ---- Filters collapse/expand -- remembered across visits so a collapsed choice sticks. ----
  var FILTERS_COLLAPSED_KEY = 'it-logins-filters-collapsed';
  function setFiltersCollapsed(collapsed) {
    reportHeader.classList.toggle('collapsed', collapsed);
    filtersToggle.title = collapsed ? 'Show filters' : 'Hide filters';
    filtersToggle.setAttribute('aria-label', filtersToggle.title);
    try { localStorage.setItem(FILTERS_COLLAPSED_KEY, collapsed ? '1' : '0'); } catch (e) { /* private mode, etc -- fine to skip */ }
  }
  filtersToggle.addEventListener('click', function () {
    setFiltersCollapsed(!reportHeader.classList.contains('collapsed'));
  });
  (function () {
    var saved;
    try { saved = localStorage.getItem(FILTERS_COLLAPSED_KEY); } catch (e) { saved = null; }
    if (saved === '1') setFiltersCollapsed(true);
  })();

  // ---- Date Selections presets -- same ranges/behavior as the Gate Activity Report's
  // Date Selections control. ----
  function ymd(d) { return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
  function presetRange(p) {   // the same presets as Telematics / Driver Log (local dates)
    var t = new Date(), y = t.getFullYear(), today = ymd(t);
    if (p === 'today') return { start: today, end: today };
    if (p === 'yesterday') { var yd = new Date(t); yd.setDate(t.getDate() - 1); return { start: ymd(yd), end: ymd(yd) }; }
    if (p === 'thisweek') { var m = new Date(t); m.setDate(t.getDate() - ((t.getDay() + 6) % 7)); return { start: ymd(m), end: today }; }
    if (p === 'thismonth') return { start: ymd(new Date(y, t.getMonth(), 1)), end: today };
    if (p === 'thisyear') return { start: ymd(new Date(y, 0, 1)), end: today };
    return { start: (y - 1) + '-01-01', end: (y - 1) + '-12-31' };   // lastyear
  }
  function applyDateRange(start, end) {
    startDtEl.value = start;
    endDtEl.value = end;
    load();
  }
  // Defaults to Yesterday.
  (function () { var r = presetRange('yesterday'); startDtEl.value = r.start; endDtEl.value = r.end; })();

  function fmtDt(s) {
    if (!s) return '';
    var d = new Date(s.replace(' ', 'T'));
    if (isNaN(d.getTime())) return s;
    return d.toLocaleString(undefined, { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
  }
  function fmtDurMin(mins) {
    if (mins === null || mins === undefined) return '';
    mins = Math.round(mins);
    var h = Math.floor(mins / 60), m = mins % 60;
    return (h < 10 ? '0' + h : h) + ':' + (m < 10 ? '0' + m : m);
  }
  function fmtCount(n) {
    return Math.round(n || 0).toLocaleString();
  }
  function fmtDurChartVal(n) {
    return n === null || n === undefined ? 'no completed sessions' : fmtDurMin(n);
  }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  }
  function flagsHtml(flagsStr) {
    if (!flagsStr) return '';
    return flagsStr.split(',').filter(Boolean).map(function (f) {
      return '<span class="flag-pill">' + esc(FLAG_LABELS[f] || f) + '</span>';
    }).join('');
  }

  // ---- Generic client-side column sorting -- numeric-aware, nulls sort last regardless
  // of direction so "still open" / "no record" rows don't scatter through a numeric sort. ----
  function compareRows(a, b, key, dir) {
    var va = a[key], vb = b[key];
    var aNull = va === null || va === undefined, bNull = vb === null || vb === undefined;
    if (aNull && bNull) return 0;
    if (aNull) return 1;
    if (bNull) return -1;
    var cmp;
    if (typeof va === 'number' && typeof vb === 'number') cmp = va - vb;
    else cmp = String(va).localeCompare(String(vb), undefined, { numeric: true, sensitivity: 'base' });
    return dir === 'asc' ? cmp : -cmp;
  }
  function sortedRows(rows, sort) {
    if (!sort.key) return rows;
    return rows.slice().sort(function (a, b) { return compareRows(a, b, sort.key, sort.dir); });
  }
  function markSortedHeader(sort) {
    tableHead.querySelectorAll('th[data-sort]').forEach(function (th) {
      th.classList.remove('sorted', 'desc');
      if (th.dataset.sort === sort.key) {
        th.classList.add('sorted');
        if (sort.dir === 'desc') th.classList.add('desc');
      }
    });
  }
  function wireSortHeaders(sort, renderFn) {
    tableHead.querySelectorAll('th[data-sort]').forEach(function (th) {
      th.addEventListener('click', function () {
        var key = th.dataset.sort;
        if (sort.key === key) sort.dir = sort.dir === 'asc' ? 'desc' : 'asc';
        else { sort.key = key; sort.dir = 'asc'; }
        renderFn();
      });
    });
    markSortedHeader(sort);
  }

  function buildParams(extra) {
    var p = new URLSearchParams({
      startDt: startDtEl.value, endDt: endDtEl.value,
      user: state.user, machine: state.machine,
      view: state.view, group: state.group
    });
    Object.keys(extra || {}).forEach(function (k) { p.set(k, extra[k]); });
    return p;
  }

  function renderStats(stats) {
    document.getElementById('statTotal').textContent = (stats.TotalSessions || 0).toLocaleString();
    document.getElementById('statCurrent').textContent = (stats.CurrentlyLoggedIn || 0).toLocaleString();
    document.getElementById('statUnusual').textContent = (stats.UnusualCount || 0).toLocaleString();
    document.getElementById('statAvgDur').textContent = stats.AvgDailyDurationMin ? fmtDurMin(stats.AvgDailyDurationMin) : '--';
    syncTiles();
  }
  // Stat tiles are quick filters (same as the Lists tabs): a click sets the View; the lit tile goes back to All Sessions
  function syncTiles() {
    document.querySelectorAll('#statBar .stat[data-v]').forEach(function (t) {
      t.classList.toggle('on', t.dataset.v !== 'all' && state.view === t.dataset.v);
    });
  }
  document.getElementById('statBar').addEventListener('click', function (e) {
    var t = e.target.closest('.stat[data-v]'); if (!t) return;
    var v = t.dataset.v;
    state.view = (v !== 'all' && state.view !== v) ? v : 'all';
    [...viewSeg.children].forEach(function (b) { b.classList.toggle('active', b.dataset.view === state.view); });
    load();
  });

  function sessionRowHtml(r, indent) {
    var logoutCell = r.MatchType === 'in-only'
      ? '<span class="onsite-badge">Still logged in</span>'
      : (r.LogoutTime ? esc(fmtDt(r.LogoutTime)) : '<span class="unknown-badge" title="A logoff was logged but no matching login was found">No login record</span>');
    var durCell = r.DurationMin != null ? esc(fmtDurMin(r.DurationMin))
      : (r.MatchType === 'in-only' ? '<span class="onsite-badge">On going</span>' : '');
    return '<tr>' +
      (indent ? '' : '<td><a href="#" class="user-link" data-user="' + esc(r.UserName) + '" title="Show only this user">' + esc(r.UserName) + '</a></td>') +
      '<td>' + esc(r.UserMachine) + '</td>' +
      '<td>' + (r.LoginTime ? esc(fmtDt(r.LoginTime)) : '') + '</td>' +
      '<td>' + logoutCell + '</td>' +
      '<td>' + durCell + '</td>' +
      '<td>' + esc(r.LoginIP) + '</td>' +
      '<td>' + flagsHtml(r.Flags) + '</td>' +
      '</tr>';
  }

  function renderSessionsTable() {
    var rows = sortedRows(lastRows, sortState.sessions);
    tableHead.innerHTML =
      '<tr>' +
      '<th class="sortable" data-sort="UserName">User</th>' +
      '<th class="sortable" data-sort="UserMachine">Machine</th>' +
      '<th class="sortable" data-sort="LoginTime">Login</th>' +
      '<th class="sortable" data-sort="LogoutTime">Logout</th>' +
      '<th class="sortable" data-sort="DurationMin">Duration</th>' +
      '<th class="sortable" data-sort="LoginIP">Login IP</th>' +
      '<th>Flags</th>' +
      '</tr>';
    if (!rows.length) {
      tableBody.innerHTML = '<tr><td colspan="7" class="empty-state">No sessions match these filters.</td></tr>';
    } else {
      tableBody.innerHTML = rows.map(function (r) { return sessionRowHtml(r, false); }).join('');
      tableBody.querySelectorAll('.user-link').forEach(function (a) {
        a.addEventListener('click', function (e) {
          e.preventDefault();
          state.user = a.dataset.user; userSelect.value = state.user; load();
        });
      });
    }
    wireSortHeaders(sortState.sessions, renderSessionsTable);
  }

  function userDetailRowsHtml(userName) {
    var cached = userDetailCache.get(userName);
    if (!cached) {
      return '<tr class="detail-row"><td colspan="7"><div class="detail-loading">Loading sessions&hellip;</div></td></tr>';
    }
    if (!cached.length) {
      return '<tr class="detail-row"><td colspan="7"><div class="detail-loading">No sessions for this user in range.</div></td></tr>';
    }
    var body = cached.map(function (r) { return sessionRowHtml(r, true); }).join('');
    return '<tr class="detail-row"><td colspan="7">' +
      '<table class="detail-table"><thead><tr>' +
      '<th>Machine</th><th>Login</th><th>Logout</th><th>Duration</th><th>Login IP</th><th>Flags</th>' +
      '</tr></thead><tbody>' + body + '</tbody></table>' +
      '</td></tr>';
  }

  function toggleUserExpand(userName) {
    if (expandedUsers.has(userName)) {
      expandedUsers.delete(userName);
      renderUserTable();
      return;
    }
    expandedUsers.add(userName);
    renderUserTable();
    if (!userDetailCache.has(userName)) {
      var p = buildParams({ group: 'none', user: userName });
      fetch(API_URL + '?' + p.toString())
        .then(function (res) { return res.json(); })
        .then(function (data) {
          if (data.error) throw new Error(data.error);
          userDetailCache.set(userName, data.rows || []);
          if (expandedUsers.has(userName)) renderUserTable();
        })
        .catch(function (err) {
          console.error('user detail load failed', err);
          userDetailCache.set(userName, []);
          if (expandedUsers.has(userName)) renderUserTable();
        });
    }
  }

  function renderUserTable() {
    var rows = sortedRows(lastRows, sortState.user);
    tableHead.innerHTML =
      '<tr>' +
      '<th class="sortable" data-sort="UserName">User</th>' +
      '<th class="sortable num" data-sort="SessionCount">Sessions</th>' +
      '<th class="sortable num" data-sort="CompletedCount">Completed</th>' +
      '<th class="sortable num" data-sort="StillOpenCount">Still Open</th>' +
      '<th class="sortable num" data-sort="UnusualCount">Unusual</th>' +
      '<th class="sortable num" data-sort="TotalDurationMin">Total Time</th>' +
      '<th class="sortable num" data-sort="AvgDurationMin">Avg Duration</th>' +
      '</tr>';
    if (!rows.length) {
      tableBody.innerHTML = '<tr><td colspan="7" class="empty-state">No sessions match these filters.</td></tr>';
    } else {
      tableBody.innerHTML = rows.map(function (r) {
        var isOpen = expandedUsers.has(r.UserName);
        var mainRow = '<tr>' +
          '<td><button type="button" class="user-expand" data-user="' + esc(r.UserName) + '">' +
          '<span class="expand-arrow' + (isOpen ? ' open' : '') + '">&#9656;</span>' + esc(r.UserName) +
          '</button></td>' +
          '<td class="num">' + (r.SessionCount || 0).toLocaleString() + '</td>' +
          '<td class="num">' + (r.CompletedCount || 0).toLocaleString() + '</td>' +
          '<td class="num">' + (r.StillOpenCount || 0).toLocaleString() + '</td>' +
          '<td class="num">' + (r.UnusualCount || 0).toLocaleString() + '</td>' +
          '<td class="num">' + esc(fmtDurMin(r.TotalDurationMin || 0)) + '</td>' +
          '<td class="num">' + (r.AvgDurationMin ? esc(fmtDurMin(r.AvgDurationMin)) : '--') + '</td>' +
          '</tr>';
        return mainRow + (isOpen ? userDetailRowsHtml(r.UserName) : '');
      }).join('');
      tableBody.querySelectorAll('.user-expand').forEach(function (btn) {
        btn.addEventListener('click', function () { toggleUserExpand(btn.dataset.user); });
      });
    }
    wireSortHeaders(sortState.user, renderUserTable);
  }

  // ---- Chart: a single-metric line chart over the selected date range (one series
  // shown at a time via the Logins/Logouts/Avg Duration selector, so there's no legend
  // to draw -- the header title above the chart names the metric currently plotted). ----
  function fmtChartDate(dayStr, opts) {
    var d = new Date(dayStr + 'T00:00:00Z');
    if (isNaN(d.getTime())) return dayStr;
    opts = opts || { weekday: 'short', month: 'short', day: 'numeric' };
    opts.timeZone = 'UTC';
    return d.toLocaleDateString(undefined, opts);
  }

  function renderChart() {
    var metric = CHART_METRICS[state.chartMetric];
    chartTitle.textContent = metric.title;
    var days = lastChartDays;
    var tooltip = document.createElement('div');
    tooltip.className = 'chart-tooltip';
    tooltip.id = 'chartTooltip';

    var values = days.map(function (d) { return d[metric.key]; });
    var hasAny = values.some(function (v) { return v !== null && v !== undefined; });
    if (!days.length || !hasAny) {
      chartWrap.innerHTML = '<div class="chart-empty">No data to chart for this range.</div>';
      chartWrap.appendChild(tooltip);
      chartTooltip = tooltip;
      return;
    }

    var W = 800, H = 180, padL = 42, padR = 14, padT = 14, padB = 26;
    var plotW = W - padL - padR, plotH = H - padT - padB;
    var maxVal = Math.max.apply(null, values.filter(function (v) { return v !== null && v !== undefined; }));
    if (maxVal <= 0) maxVal = 1;
    maxVal *= 1.12; // headroom so the line/label at the peak isn't clipped against the top

    var n = days.length;
    function xAt(i) { return n > 1 ? padL + (i / (n - 1)) * plotW : padL + plotW / 2; }
    function yAt(v) { return padT + plotH - (v / maxVal) * plotH; }

    // Gridlines at 0/25/50/75/100% of the scale, with the value labeled on the axis --
    // in the same units as the metric itself (HH:MM for duration, a plain count otherwise),
    // not the raw underlying number.
    var axisFmt = state.chartMetric === 'duration' ? fmtDurMin : fmtCount;
    var gridSteps = [0, 0.25, 0.5, 0.75, 1];
    var gridSvg = gridSteps.map(function (t) {
      var y = padT + plotH - t * plotH;
      var val = t * maxVal;
      return '<line x1="' + padL + '" y1="' + y + '" x2="' + (W - padR) + '" y2="' + y + '" stroke="#e1e0d9" stroke-width="1"/>' +
        '<text x="' + (padL - 6) + '" y="' + (y + 3) + '" text-anchor="end" font-size="9" fill="#898781">' + esc(axisFmt(val)) + '</text>';
    }).join('');

    // Path built as separate segments broken at null/undefined values (a day with no
    // completed sessions, for the duration metric) so a gap in the data reads as a gap
    // in the line rather than a misleading dip to zero.
    var segments = [];
    var current = [];
    values.forEach(function (v, i) {
      if (v === null || v === undefined) {
        if (current.length) segments.push(current);
        current = [];
      } else {
        current.push([xAt(i), yAt(v)]);
      }
    });
    if (current.length) segments.push(current);
    var pathSvg = segments.map(function (seg) {
      var d = seg.map(function (p, i) { return (i === 0 ? 'M' : 'L') + p[0].toFixed(1) + ',' + p[1].toFixed(1); }).join(' ');
      return '<path d="' + d + '" fill="none" stroke="' + metric.color + '" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>';
    }).join('');

    // Direct label on the last known point -- always visible (not just on hover), which
    // is also the relief this palette's aqua (duration) hue needs since it's a touch
    // below the 3:1 contrast floor against a white chart surface on its own.
    var lastIdx = -1;
    for (var li = values.length - 1; li >= 0; li--) { if (values[li] !== null && values[li] !== undefined) { lastIdx = li; break; } }
    var lastLabelSvg = '';
    if (lastIdx >= 0) {
      var lx = xAt(lastIdx), ly = yAt(values[lastIdx]);
      var labelText = metric.fmt(values[lastIdx]);
      lastLabelSvg = '<circle cx="' + lx + '" cy="' + ly + '" r="3" fill="' + metric.color + '"/>' +
        '<text x="' + Math.min(lx + 6, W - padR - 4) + '" y="' + Math.max(ly - 6, padT + 8) + '" font-size="10" font-weight="700" fill="' + metric.color + '" text-anchor="' + (lx > W - padR - 60 ? 'end' : 'start') + '">' + esc(labelText) + '</text>';
    }

    // X-axis: a handful of evenly spaced date labels rather than one per day, so this
    // stays readable whether the range is a week or a full year.
    var maxTicks = Math.min(n, W < 500 ? 4 : 8);
    var tickEvery = Math.max(1, Math.round((n - 1) / Math.max(1, maxTicks - 1)));
    var tickSvg = '';
    for (var i = 0; i < n; i += tickEvery) {
      tickSvg += '<text x="' + xAt(i) + '" y="' + (H - 6) + '" font-size="9" fill="#898781" text-anchor="middle">' + esc(fmtChartDate(days[i].Day)) + '</text>';
    }
    if ((n - 1) % tickEvery !== 0) {
      tickSvg += '<text x="' + xAt(n - 1) + '" y="' + (H - 6) + '" font-size="9" fill="#898781" text-anchor="middle">' + esc(fmtChartDate(days[n - 1].Day)) + '</text>';
    }

    chartWrap.innerHTML =
      '<svg viewBox="0 0 ' + W + ' ' + H + '" preserveAspectRatio="none">' +
      gridSvg +
      '<line x1="' + padL + '" y1="' + (padT + plotH) + '" x2="' + (W - padR) + '" y2="' + (padT + plotH) + '" stroke="#c3c2b7" stroke-width="1"/>' +
      pathSvg + lastLabelSvg + tickSvg +
      '<g id="chartHoverLayer"></g>' +
      '</svg>';
    chartWrap.appendChild(tooltip);
    chartTooltip = tooltip;

    wireChartHover(chartWrap.querySelector('svg'), days, values, metric, { padL: padL, padR: padR, padT: padT, plotH: plotH, W: W, xAt: xAt, yAt: yAt });
  }

  function wireChartHover(svg, days, values, metric, geo) {
    var hoverLayer = svg.querySelector('#chartHoverLayer');
    var n = days.length;
    svg.addEventListener('mousemove', function (e) {
      var rect = svg.getBoundingClientRect();
      var scaleX = geo.W / rect.width;
      var svgX = (e.clientX - rect.left) * scaleX;
      var i = n > 1 ? Math.round(((svgX - geo.padL) / (geo.W - geo.padL - geo.padR)) * (n - 1)) : 0;
      i = Math.max(0, Math.min(n - 1, i));
      var v = values[i];
      var x = geo.xAt(i);
      hoverLayer.innerHTML = '<line x1="' + x + '" y1="' + geo.padT + '" x2="' + x + '" y2="' + (geo.padT + geo.plotH) + '" stroke="#c3c2b7" stroke-width="1" stroke-dasharray="2,2"/>' +
        (v !== null && v !== undefined ? '<circle cx="' + x + '" cy="' + geo.yAt(v) + '" r="4" fill="' + metric.color + '" stroke="#fff" stroke-width="1.5"/>' : '');
      chartTooltip.innerHTML = '<div class="t-date">' + esc(fmtChartDate(days[i].Day, { weekday: 'short', month: 'short', day: 'numeric' })) + '</div>' +
        '<div class="t-val">' + metric.label + ': ' + esc(metric.fmt(v)) + '</div>';
      chartTooltip.classList.add('visible');
      var wrapRect = chartWrap.getBoundingClientRect();
      var px = rect.left - wrapRect.left + (x / geo.W) * rect.width;
      var py = rect.top - wrapRect.top + (geo.yAt(v !== null && v !== undefined ? v : 0) / 180) * rect.height;
      chartTooltip.style.left = px + 'px';
      chartTooltip.style.top = py + 'px';
    });
    svg.addEventListener('mouseleave', function () {
      hoverLayer.innerHTML = '';
      chartTooltip.classList.remove('visible');
    });
  }

  function loadChart() {
    var p = new URLSearchParams({
      mode: 'chart', startDt: startDtEl.value, endDt: endDtEl.value,
      user: state.user, machine: state.machine
    });
    fetch(API_URL + '?' + p.toString())
      .then(function (res) { return res.json(); })
      .then(function (data) {
        if (data.error) throw new Error(data.error);
        lastChartDays = data.days || [];
        renderChart();
      })
      .catch(function (err) {
        console.error('chart load failed', err);
        chartWrap.innerHTML = '<div class="chart-empty">Couldn\'t load the chart -- try again.</div>';
        var tooltip = document.createElement('div');
        tooltip.className = 'chart-tooltip';
        chartWrap.appendChild(tooltip);
        chartTooltip = tooltip;
      });
  }

  chartSeg.addEventListener('click', function (e) {
    var btn = e.target.closest('button'); if (!btn) return;
    [...chartSeg.children].forEach(function (b) { b.classList.remove('active'); });
    btn.classList.add('active');
    state.chartMetric = btn.dataset.metric;
    renderChart();
  });

  // More than one day selected: list by user (click a user to expand their login/logout records)
  // until the Group buttons have been used by hand.
  var groupTouched = false;
  function autoGroup() {
    if (groupTouched) return;
    var multi = startDtEl.value && endDtEl.value && startDtEl.value !== endDtEl.value;
    state.group = multi ? 'user' : 'none';
    [...groupSeg.children].forEach(function (b) { b.classList.toggle('active', b.dataset.group === state.group); });
  }
  function load() {
    autoGroup();
    tableBody.innerHTML = '<tr><td class="empty-state">Loading&hellip;</td></tr>';
    expandedUsers.clear();
    userDetailCache.clear();
    loadChart();
    fetch(API_URL + '?' + buildParams().toString())
      .then(function (res) { return res.json(); })
      .then(function (data) {
        if (data.error) throw new Error(data.error);
        renderStats(data.stats || {});
        lastRows = data.rows || [];
        lastGroup = data.group || 'none';
        if (lastGroup === 'user') renderUserTable();
        else renderSessionsTable();
      })
      .catch(function (err) {
        console.error(err);
        tableBody.innerHTML = '<tr><td class="empty-state">Couldn\'t load login activity -- try again.</td></tr>';
      });
  }

  function loadLookups() {
    fetch(API_URL + '?mode=lookups')
      .then(function (res) { return res.json(); })
      .then(function (data) {
        (data.users || []).forEach(function (u) {
          var opt = document.createElement('option'); opt.value = u; opt.textContent = u;
          userSelect.appendChild(opt);
        });
        (data.machines || []).forEach(function (m) {
          var opt = document.createElement('option'); opt.value = m; opt.textContent = m;
          machineSelect.appendChild(opt);
        });
      })
      .catch(function (err) { console.error('lookups failed', err); });
  }

  dateSeg.addEventListener('change', function () {
    if (dateSeg.value === 'custom') return;
    var range = presetRange(dateSeg.value);
    applyDateRange(range.start, range.end);
  });
  ['startDt', 'endDt'].forEach(function (id) {
    document.getElementById(id).addEventListener('change', function () {
      // A preset only if the two dates match one exactly, otherwise Custom Range.
      var m = 'custom';
      ['today', 'yesterday', 'thisweek', 'thismonth', 'thisyear', 'lastyear'].forEach(function (k) { var r = presetRange(k); if (m === 'custom' && r.start === startDtEl.value && r.end === endDtEl.value) m = k; });
      dateSeg.value = m;
      load();
    });
  });
  userSelect.addEventListener('change', function () { state.user = userSelect.value; load(); });
  machineSelect.addEventListener('change', function () { state.machine = machineSelect.value; load(); });
  viewSeg.addEventListener('click', function (e) {
    var btn = e.target.closest('button'); if (!btn) return;
    [...viewSeg.children].forEach(function (b) { b.classList.remove('active'); });
    btn.classList.add('active');
    state.view = btn.dataset.view;
    load();
  });
  groupSeg.addEventListener('click', function (e) {
    var btn = e.target.closest('button'); if (!btn) return;
    [...groupSeg.children].forEach(function (b) { b.classList.remove('active'); });
    btn.classList.add('active');
    state.group = btn.dataset.group;
    groupTouched = true;
    load();
  });

  loadLookups();
  load();
})();
</script>
</body>
</html>
