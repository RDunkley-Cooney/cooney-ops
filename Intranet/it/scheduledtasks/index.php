<?php
/**
 * Scheduled Task Activity Report.
 *
 * dbo.TaskHeader is one row per scheduled task (name, server, schedule, active/disabled).
 * dbo.TaskDetails is one row per logged run-step of a task, joined back to its TaskHeader
 * row via taskNumber. See it/scheduledtasks/api/data.php for the join and for how a
 * task's own ScheduleFrequency/ScheduleTime text is turned into an Overdue/Due/OK verdict
 * against its most recent TaskDetails run.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('it-scheduledtasks');
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Scheduled Task Activity Report</title>
<style>
  :root{
    --navy:#12233d; --navy2:#1c3457; --paper:#f6f4ee; --ink:#1b2430; --muted:#6b7686;
    --amber:#e8964a; --amber2:#c9762c; --line:#dedad0; --green2:#2c6e46; --red:#c1443f;
  }
  *{box-sizing:border-box;}
  html,body{margin:0;padding:0;height:100%;background:var(--paper);font-family:'Iowan Old Style','Georgia',serif;color:var(--ink);}
  #app{display:flex;flex-direction:column;height:100vh;}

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
  .filter-select, .text-input, .date-input{
    background:#0e1a2e; color:#f2ede1; border:1px solid #33507a; border-radius:5px;
    padding:5px 7px; font-size:11px; font-family:'Helvetica Neue',Arial,sans-serif; color-scheme:dark;
  }
  .text-input{min-width:160px;}
  .date-range-box{display:flex; align-items:center; gap:6px;}
  .date-range-sep{color:#9aa5bb; font-size:10.5px;}

  .stat-bar{display:flex; gap:0; background:#efece2; border-bottom:1px solid var(--line); font-family:'Helvetica Neue',Arial,sans-serif; overflow-x:auto;}
  .stat{padding:6.75px 18px; border-right:1px solid var(--line); flex-shrink:0; min-width:110px;}
  .stat .k{font-size:9.5px; text-transform:uppercase; letter-spacing:.07em; color:var(--muted);}
  .stat .v{font-size:16px; font-weight:700; color:var(--navy); font-family:'Iowan Old Style',Georgia,serif;}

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
  .num{text-align:right; font-variant-numeric:tabular-nums;}
  .desc-cell{max-width:320px; overflow:hidden; text-overflow:ellipsis; color:var(--muted);}
  .running-badge{background:#E5F3EC; color:#1F7A4D; font-size:10.5px; font-weight:700; padding:3px 8px; border-radius:4px;}
  .unknown-badge{background:#EEF1F3; color:#4B5A6B; font-size:10.5px; font-weight:700; padding:3px 8px; border-radius:4px;}
  .task-expand, .run-expand{
    background:none; border:none; cursor:pointer; padding:0; font:inherit; color:inherit;
    display:flex; align-items:center; gap:6px;
  }
  .task-expand:hover, .run-expand:hover{color:var(--navy2); text-decoration:underline;}
  .expand-arrow{display:inline-block; width:10px; transition:transform .12s ease; color:var(--muted);}
  .expand-arrow.open{transform:rotate(90deg);}
  .detail-row td{background:#faf8f2; padding:0;}
  .detail-table{width:100%; border-collapse:collapse;}
  .detail-table th{position:static; background:#f2efe6; font-size:9.5px;}
  .detail-table td{padding:6px 12px 6px 40px; border-bottom:1px solid #ece8dc;}
  .detail-table tr:last-child td{border-bottom:none;}
  .detail-loading{padding:10px 12px 10px 40px; color:var(--muted); font-style:italic; font-size:11.5px;}

  /* ---- Third drill-down layer: a run's dbo.TaskExecutionLog lines ---- */
  .log-row td{background:#f2efe4; padding:0;}
  .log-table{width:100%; border-collapse:collapse;}
  .log-table th{position:static; background:#e9e4d3; font-size:9px; padding:6px 12px 6px 70px;}
  .log-table td{padding:5px 12px 5px 70px; border-bottom:1px solid #e4dfcd; font-size:11px;}
  .log-table tr:last-child td{border-bottom:none;}
  .log-loading{padding:8px 12px 8px 70px; color:var(--muted); font-style:italic; font-size:11px;}
  .log-message{white-space:normal; word-break:break-word;}
  .log-level-error{color:var(--red); font-weight:700;}
  .log-level-warn, .log-level-warning{color:#9C6B12; font-weight:700;}

  .status-pill{
    display:inline-flex; align-items:center; gap:6px; font-size:10.5px; font-weight:700;
    padding:3px 9px 3px 7px; border-radius:3px; white-space:nowrap;
  }
  .status-dot{width:7px; height:7px; border-radius:50%; display:inline-block;}
  .status-OK{background:#E5F3EC; color:#1F7A4D;} .status-OK .status-dot{background:#1F7A4D;}
  .status-Due{background:#FBF3E1; color:#9C6B12;} .status-Due .status-dot{background:#9C6B12;}
  .status-Overdue{background:#FBEAE8; color:var(--red);} .status-Overdue .status-dot{background:var(--red);}
  .status-NeverRun{background:#EEF1F3; color:#4B5A6B;} .status-NeverRun .status-dot{background:#4B5A6B;}
  .status-Disabled{background:#EEF1F3; color:#4B5A6B;} .status-Disabled .status-dot{background:#4B5A6B;}
  .status-Unrecognized{background:#EEF1F3; color:#4B5A6B;} .status-Unrecognized .status-dot{background:#4B5A6B;}
</style>
</head>
<body>
<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><a href="<?= h(BASE_URL) ?>/it/">IT Reports</a> / Scheduled Task Activity</nav>
  </div>
  <header id="reportHeader">
    <button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
    </button>
    <div class="controls">
      <div class="control-group" id="dateSelectionsGroup">
        <div class="control-group-label" title="Scopes each task's run history when you expand it -- not the task list itself, which always reflects every task regardless of date.">Date Selections</div>
        <div class="control-group-row">
          <div class="seg" id="dateSeg">
            <button type="button" data-preset="yesterday" class="active">Yesterday</button>
            <button type="button" data-preset="thisweek">This Week</button>
            <button type="button" data-preset="thismonth">This Month</button>
            <button type="button" data-preset="thisyear">This Year</button>
          </div>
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
        <div class="control-group-label">Search</div>
        <div class="control-group-row"><input type="text" id="searchInput" class="text-input" placeholder="Name, description, server&hellip;"></div>
      </div>
      <div class="control-group">
        <div class="control-group-label">Server</div>
        <div class="control-group-row"><select id="serverSelect" class="filter-select"><option value="">All</option></select></div>
      </div>
      <div class="control-group">
        <div class="control-group-label">Active</div>
        <div class="control-group-row">
          <div class="seg" id="activeSeg">
            <button type="button" data-active="all" class="active">All</button>
            <button type="button" data-active="active">Active</button>
            <button type="button" data-active="disabled">Disabled</button>
          </div>
        </div>
      </div>
      <div class="control-group">
        <div class="control-group-label">Status</div>
        <div class="control-group-row">
          <div class="seg" id="statusSeg">
            <button type="button" data-status="all" class="active">All</button>
            <button type="button" data-status="overdue">Overdue</button>
            <button type="button" data-status="due">Due</button>
            <button type="button" data-status="neverrun">Never Run</button>
          </div>
        </div>
      </div>
    </div>
  </header>

  <div class="stat-bar" id="statBar">
    <div class="stat"><div class="k">Total Tasks</div><div class="v" id="statTotal">--</div></div>
    <div class="stat"><div class="k">Overdue</div><div class="v" id="statOverdue">--</div></div>
    <div class="stat"><div class="k">Due</div><div class="v" id="statDue">--</div></div>
    <div class="stat"><div class="k">Never Run</div><div class="v" id="statNeverRun">--</div></div>
    <div class="stat"><div class="k">Disabled</div><div class="v" id="statDisabled">--</div></div>
  </div>

  <div class="body">
    <div class="table-wrap">
      <table id="tasksTable">
        <thead id="tableHead"></thead>
        <tbody id="tableBody"><tr><td class="empty-state">Loading&hellip;</td></tr></tbody>
      </table>
    </div>
  </div>
</div>

<script>
(function () {
  "use strict";
  var API_URL = <?= json_encode(BASE_URL . '/it/scheduledtasks/api/data.php') ?>;

  var STATUS_LABELS = {
    'OK': 'OK', 'Due': 'Due', 'Overdue': 'Overdue', 'Never Run': 'Never Run',
    'Disabled': 'Disabled', 'Unrecognized': 'Unrecognized schedule'
  };
  function statusClass(status) {
    return 'status-' + String(status || '').replace(/\s+/g, '');
  }

  var state = { server: '', active: 'all', status: 'all', search: '' };
  var sortState = { key: null, dir: 'asc' };
  var lastRows = [];
  var expandedTasks = new Set();
  var taskDetailCache = new Map(); // taskNumber -> run-history rows
  var detailSortState = new Map(); // taskNumber -> {key, dir} -- each task's history sorts independently
  var expandedRuns = new Set(); // runKey ('taskNumber:TieID') -- which runs have their log lines open
  var logCache = new Map(); // runKey -> dbo.TaskExecutionLog rows for that run
  var searchDebounce = null;

  var searchInput = document.getElementById('searchInput');
  var serverSelect = document.getElementById('serverSelect');
  var activeSeg = document.getElementById('activeSeg');
  var statusSeg = document.getElementById('statusSeg');
  var dateSeg = document.getElementById('dateSeg');
  var startDtEl = document.getElementById('startDt');
  var endDtEl = document.getElementById('endDt');
  var tableHead = document.getElementById('tableHead');
  var tableBody = document.getElementById('tableBody');
  var reportHeader = document.getElementById('reportHeader');
  var filtersToggle = document.getElementById('filtersToggle');

  // ---- Date Selections -- same presets/behavior as the other reports' Date Selections
  // control, but here it only scopes a task's run history once expanded (see the label's
  // tooltip): the task list itself always shows every task regardless of date, since
  // Status is judged against each task's own schedule, not a selected range. ----
  function dateStrOffset(daysAgo) {
    var d = new Date();
    d.setUTCDate(d.getUTCDate() - daysAgo);
    return d.toISOString().slice(0, 10);
  }
  function thisWeekRange() {
    var today = new Date();
    var dayOfWeek = today.getUTCDay();
    var daysSinceMonday = (dayOfWeek + 6) % 7;
    var monday = new Date(today);
    monday.setUTCDate(today.getUTCDate() - daysSinceMonday);
    return { start: monday.toISOString().slice(0, 10), end: today.toISOString().slice(0, 10) };
  }
  function thisMonthRange() {
    var today = new Date();
    var firstOfMonth = new Date(Date.UTC(today.getUTCFullYear(), today.getUTCMonth(), 1));
    return { start: firstOfMonth.toISOString().slice(0, 10), end: today.toISOString().slice(0, 10) };
  }
  function thisYearRange() {
    var today = new Date();
    var firstOfYear = new Date(Date.UTC(today.getUTCFullYear(), 0, 1));
    return { start: firstOfYear.toISOString().slice(0, 10), end: today.toISOString().slice(0, 10) };
  }
  function applyDateRange(start, end) {
    startDtEl.value = start;
    endDtEl.value = end;
    onDateRangeChanged();
  }
  // Defaults to Yesterday, matching the other reports' Date Selections default.
  startDtEl.value = dateStrOffset(1);
  endDtEl.value = dateStrOffset(1);

  // The date range only affects already-cached/expanded task history, so changing it
  // clears that cache and re-fetches whichever tasks are currently expanded, without
  // re-fetching or re-rendering the task list/stats above (those aren't date-scoped).
  function onDateRangeChanged() {
    taskDetailCache.clear();
    detailSortState.clear();
    expandedRuns.clear();
    logCache.clear();
    var stillOpen = Array.from(expandedTasks);
    renderTable();
    stillOpen.forEach(function (taskNumber) { fetchTaskDetail(taskNumber); });
  }

  // ---- Filters collapse/expand -- remembered across visits so a collapsed choice sticks. ----
  var FILTERS_COLLAPSED_KEY = 'it-scheduledtasks-filters-collapsed';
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

  function fmtDt(s) {
    if (!s) return '';
    var d = new Date(s.replace(' ', 'T'));
    if (isNaN(d.getTime())) return s;
    return d.toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
  }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  }
  function scheduleText(r) {
    var freq = r.ScheduleFrequency || '—';
    var time = r.ScheduleTime || '';
    return esc(freq) + (time ? ' @ ' + esc(time) : '');
  }
  function statusPillHtml(r) {
    var label = STATUS_LABELS[r.Status] || r.Status || '—';
    var title = '';
    if (r.Status === 'Disabled' && r.DisabledDate) title = ' title="Disabled ' + esc(fmtDt(r.DisabledDate)) + '"';
    else if (r.ExpectedLastRun) title = ' title="Expected by ' + esc(fmtDt(r.ExpectedLastRun)) + '"';
    return '<span class="status-pill ' + statusClass(r.Status) + '"' + title + '><span class="status-dot" aria-hidden="true"></span>' + esc(label) + '</span>';
  }

  // ---- Generic client-side column sorting -- numeric-aware, nulls sort last regardless
  // of direction. ----
  function compareRows(a, b, key, dir) {
    var va = a[key], vb = b[key];
    var aNull = va === null || va === undefined || va === '', bNull = vb === null || vb === undefined || vb === '';
    if (aNull && bNull) return 0;
    if (aNull) return 1;
    if (bNull) return -1;
    var cmp;
    if (typeof va === 'number' && typeof vb === 'number') cmp = va - vb;
    else cmp = String(va).localeCompare(String(vb), undefined, { numeric: true, sensitivity: 'base' });
    return dir === 'asc' ? cmp : -cmp;
  }
  // tieKey (optional) breaks ties in the primary sort deterministically, always ascending
  // regardless of the primary direction -- e.g. the run-history table passes 'taskID' so
  // two steps logged at the same TaskTime (a Start Task and its End Task, both rounded to
  // the same minute) keep their actual logged order instead of an arbitrary one.
  function sortedRows(rows, sort, tieKey) {
    if (!sort.key) return rows;
    return rows.slice().sort(function (a, b) {
      var cmp = compareRows(a, b, sort.key, sort.dir);
      if (cmp !== 0 || !tieKey) return cmp;
      return compareRows(a, b, tieKey, 'asc');
    });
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
      server: state.server, active: state.active, status: state.status, search: state.search
    });
    Object.keys(extra || {}).forEach(function (k) { p.set(k, extra[k]); });
    return p;
  }

  function renderStats(stats) {
    document.getElementById('statTotal').textContent = (stats.Total || 0).toLocaleString();
    document.getElementById('statOverdue').textContent = (stats.Overdue || 0).toLocaleString();
    document.getElementById('statDue').textContent = (stats.Due || 0).toLocaleString();
    document.getElementById('statNeverRun').textContent = (stats.NeverRun || 0).toLocaleString();
    document.getElementById('statDisabled').textContent = (stats.Disabled || 0).toLocaleString();
  }

  function logRowsHtml(runKey) {
    var cached = logCache.get(runKey);
    if (!cached) {
      return '<tr class="log-row"><td colspan="7"><div class="log-loading">Loading log lines&hellip;</div></td></tr>';
    }
    if (!cached.length) {
      return '<tr class="log-row"><td colspan="7"><div class="log-loading">No log lines found for this run.</div></td></tr>';
    }
    var body = cached.map(function (r) {
      var lvl = String(r.LogLevel || '').toLowerCase();
      var levelCls = lvl === 'error' ? 'log-level-error' : (lvl === 'warn' || lvl === 'warning' ? 'log-level-warn' : '');
      return '<tr>' +
        '<td>' + (r.LogDateTime ? esc(fmtDt(r.LogDateTime)) : '') + '</td>' +
        '<td class="' + levelCls + '">' + esc(r.LogLevel) + '</td>' +
        '<td>' + esc(r.ServerName) + '</td>' +
        '<td>' + esc(r.ServerIPAddress) + '</td>' +
        '<td colspan="3" class="log-message">' + esc(r.LogMessage) + '</td>' +
        '</tr>';
    }).join('');
    return '<tr class="log-row"><td colspan="7">' +
      '<table class="log-table"><thead><tr>' +
      '<th>Time</th><th>Level</th><th>Server</th><th>IP</th><th colspan="3">Message</th>' +
      '</tr></thead><tbody>' + body + '</tbody></table>' +
      '</td></tr>';
  }

  function detailRowsHtml(taskNumber) {
    var cached = taskDetailCache.get(taskNumber);
    if (!cached) {
      return '<tr class="detail-row"><td colspan="8"><div class="detail-loading">Loading run history&hellip;</div></td></tr>';
    }
    if (!cached.length) {
      return '<tr class="detail-row"><td colspan="8"><div class="detail-loading">No run history logged for this task.</div></td></tr>';
    }
    var sort = detailSortState.get(taskNumber) || { key: null, dir: 'asc' };
    var rows = sortedRows(cached, sort, 'TieID');
    var body = rows.map(function (r) {
      var runKey = taskNumber + ':' + r.TieID;
      var isLogOpen = expandedRuns.has(runKey);
      var startContent = r.StartTime ? esc(fmtDt(r.StartTime))
        : (r.MatchType === 'end-only' ? '<span class="unknown-badge" title="An End Task was logged but no matching Start Task was found">No start logged</span>' : '(unknown)');
      var startCell = '<button type="button" class="run-expand" data-runkey="' + esc(runKey) + '" data-task="' + esc(taskNumber) + '" data-start="' + esc(r.StartTime || '') + '" data-end="' + esc(r.EndTime || '') + '">' +
        '<span class="expand-arrow' + (isLogOpen ? ' open' : '') + '">&#9656;</span>' + startContent +
        '</button>';
      var endCell = r.EndTime ? esc(fmtDt(r.EndTime))
        : (r.MatchType === 'start-only' ? '<span class="running-badge">Still running</span>' : '');
      var description = r.MatchType === 'other'
        ? '[' + esc(r.TaskStep) + '] ' + esc(r.Description)
        : esc(r.Description);
      var mainRow = '<tr>' +
        '<td>' + startCell + '</td>' +
        '<td>' + endCell + '</td>' +
        '<td>' + esc(r.ServerName) + '</td>' +
        '<td>' + esc(r.ServerIPAddress) + '</td>' +
        '<td>' + esc(r.Duration) + '</td>' +
        '<td colspan="2">' + description + '</td>' +
        '</tr>';
      return mainRow + (isLogOpen ? logRowsHtml(runKey) : '');
    }).join('');
    var sortedCls = function (key) {
      var cls = 'sortable';
      if (sort.key === key) cls += ' sorted' + (sort.dir === 'desc' ? ' desc' : '');
      return cls;
    };
    return '<tr class="detail-row" data-task="' + esc(taskNumber) + '"><td colspan="8">' +
      '<table class="detail-table"><thead><tr>' +
      '<th class="' + sortedCls('StartTime') + '" data-sort="StartTime">Start</th>' +
      '<th class="' + sortedCls('EndTime') + '" data-sort="EndTime">End</th>' +
      '<th class="' + sortedCls('ServerName') + '" data-sort="ServerName">Server</th>' +
      '<th class="' + sortedCls('ServerIPAddress') + '" data-sort="ServerIPAddress">IP</th>' +
      '<th class="' + sortedCls('Duration') + '" data-sort="Duration">Duration</th>' +
      '<th colspan="2" class="' + sortedCls('Description') + '" data-sort="Description">Description</th>' +
      '</tr></thead><tbody>' + body + '</tbody></table>' +
      '</td></tr>';
  }

  function fetchTaskDetail(taskNumber) {
    var p = new URLSearchParams({
      mode: 'detail', taskNumber: taskNumber,
      startDt: startDtEl.value, endDt: endDtEl.value
    });
    fetch(API_URL + '?' + p.toString())
      .then(function (res) { return res.json(); })
      .then(function (data) {
        if (data.error) throw new Error(data.error);
        taskDetailCache.set(taskNumber, data.rows || []);
        if (expandedTasks.has(taskNumber)) renderTable();
      })
      .catch(function (err) {
        console.error('task detail load failed', err);
        taskDetailCache.set(taskNumber, []);
        if (expandedTasks.has(taskNumber)) renderTable();
      });
  }

  function fetchRunLog(taskNumber, runKey, startTime, endTime) {
    var p = new URLSearchParams({ mode: 'log', taskNumber: taskNumber });
    if (startTime) p.set('start', startTime);
    if (endTime) p.set('end', endTime);
    fetch(API_URL + '?' + p.toString())
      .then(function (res) { return res.json(); })
      .then(function (data) {
        if (data.error) throw new Error(data.error);
        logCache.set(runKey, data.rows || []);
        if (expandedRuns.has(runKey)) renderTable();
      })
      .catch(function (err) {
        console.error('run log load failed', err);
        logCache.set(runKey, []);
        if (expandedRuns.has(runKey)) renderTable();
      });
  }

  function toggleRunExpand(taskNumber, runKey, startTime, endTime) {
    if (expandedRuns.has(runKey)) {
      expandedRuns.delete(runKey);
      renderTable();
      return;
    }
    expandedRuns.add(runKey);
    renderTable();
    if (!logCache.has(runKey)) {
      fetchRunLog(taskNumber, runKey, startTime, endTime);
    }
  }

  function toggleTaskExpand(taskNumber) {
    if (expandedTasks.has(taskNumber)) {
      expandedTasks.delete(taskNumber);
      renderTable();
      return;
    }
    expandedTasks.add(taskNumber);
    renderTable();
    if (!taskDetailCache.has(taskNumber)) {
      fetchTaskDetail(taskNumber);
    }
  }

  function renderTable() {
    var rows = sortedRows(lastRows, sortState);
    tableHead.innerHTML =
      '<tr>' +
      '<th class="sortable" data-sort="Name">Name</th>' +
      '<th class="sortable" data-sort="Type">Type</th>' +
      '<th class="sortable" data-sort="Description">Description</th>' +
      '<th class="sortable" data-sort="ServerName">Server</th>' +
      '<th>Schedule</th>' +
      '<th class="sortable" data-sort="LastRunTime">Last Run</th>' +
      '<th class="sortable" data-sort="Status">Status</th>' +
      '<th></th>' +
      '</tr>';
    if (!rows.length) {
      tableBody.innerHTML = '<tr><td colspan="8" class="empty-state">No scheduled tasks match these filters.</td></tr>';
    } else {
      tableBody.innerHTML = rows.map(function (r) {
        var isOpen = expandedTasks.has(r.taskNumber);
        var mainRow = '<tr>' +
          '<td><button type="button" class="task-expand" data-task="' + esc(r.taskNumber) + '">' +
          '<span class="expand-arrow' + (isOpen ? ' open' : '') + '">&#9656;</span>' + esc(r.Name) +
          '</button></td>' +
          '<td>' + esc(r.Type) + '</td>' +
          '<td class="desc-cell" title="' + esc(r.Description) + '">' + esc(r.Description) + '</td>' +
          '<td>' + esc(r.ServerName) + '</td>' +
          '<td>' + scheduleText(r) + '</td>' +
          '<td>' + (r.LastRunTime ? esc(fmtDt(r.LastRunTime)) : '—') + '</td>' +
          '<td>' + statusPillHtml(r) + '</td>' +
          '<td></td>' +
          '</tr>';
        return mainRow + (isOpen ? detailRowsHtml(r.taskNumber) : '');
      }).join('');
      tableBody.querySelectorAll('.task-expand').forEach(function (btn) {
        btn.addEventListener('click', function () { toggleTaskExpand(Number(btn.dataset.task)); });
      });
      tableBody.querySelectorAll('tr.detail-row[data-task]').forEach(function (detailRow) {
        var taskNumber = Number(detailRow.dataset.task);
        detailRow.querySelectorAll('th[data-sort]').forEach(function (th) {
          th.addEventListener('click', function () {
            var sort = detailSortState.get(taskNumber) || { key: null, dir: 'asc' };
            var key = th.dataset.sort;
            if (sort.key === key) sort.dir = sort.dir === 'asc' ? 'desc' : 'asc';
            else { sort.key = key; sort.dir = 'asc'; }
            detailSortState.set(taskNumber, sort);
            renderTable();
          });
        });
      });
      tableBody.querySelectorAll('.run-expand').forEach(function (btn) {
        btn.addEventListener('click', function () {
          toggleRunExpand(Number(btn.dataset.task), btn.dataset.runkey, btn.dataset.start, btn.dataset.end);
        });
      });
    }
    wireSortHeaders(sortState, renderTable);
  }

  function load() {
    tableBody.innerHTML = '<tr><td class="empty-state">Loading&hellip;</td></tr>';
    expandedTasks.clear();
    taskDetailCache.clear();
    detailSortState.clear();
    expandedRuns.clear();
    logCache.clear();
    fetch(API_URL + '?' + buildParams().toString())
      .then(function (res) { return res.json(); })
      .then(function (data) {
        if (data.error) throw new Error(data.error);
        renderStats(data.stats || {});
        lastRows = data.rows || [];
        renderTable();
      })
      .catch(function (err) {
        console.error(err);
        tableBody.innerHTML = '<tr><td class="empty-state">Couldn\'t load scheduled task activity -- try again.</td></tr>';
      });
  }

  function loadLookups() {
    fetch(API_URL + '?mode=lookups')
      .then(function (res) { return res.json(); })
      .then(function (data) {
        (data.servers || []).forEach(function (s) {
          var opt = document.createElement('option'); opt.value = s; opt.textContent = s;
          serverSelect.appendChild(opt);
        });
      })
      .catch(function (err) { console.error('lookups failed', err); });
  }

  searchInput.addEventListener('input', function () {
    clearTimeout(searchDebounce);
    searchDebounce = setTimeout(function () {
      state.search = searchInput.value;
      load();
    }, 300);
  });
  serverSelect.addEventListener('change', function () { state.server = serverSelect.value; load(); });
  activeSeg.addEventListener('click', function (e) {
    var btn = e.target.closest('button'); if (!btn) return;
    [...activeSeg.children].forEach(function (b) { b.classList.remove('active'); });
    btn.classList.add('active');
    state.active = btn.dataset.active;
    load();
  });
  statusSeg.addEventListener('click', function (e) {
    var btn = e.target.closest('button'); if (!btn) return;
    [...statusSeg.children].forEach(function (b) { b.classList.remove('active'); });
    btn.classList.add('active');
    state.status = btn.dataset.status;
    load();
  });
  dateSeg.addEventListener('click', function (e) {
    var btn = e.target.closest('button'); if (!btn) return;
    [...dateSeg.children].forEach(function (b) { b.classList.remove('active'); });
    btn.classList.add('active');
    var preset = btn.dataset.preset;
    var range = preset === 'yesterday' ? { start: dateStrOffset(1), end: dateStrOffset(1) }
      : preset === 'thisweek' ? thisWeekRange()
      : preset === 'thismonth' ? thisMonthRange()
      : thisYearRange();
    applyDateRange(range.start, range.end);
  });
  ['startDt', 'endDt'].forEach(function (id) {
    document.getElementById(id).addEventListener('change', function () {
      // Manually editing either date is no longer any of the presets above.
      dateSeg.querySelectorAll('button').forEach(function (b) { b.classList.remove('active'); });
      onDateRangeChanged();
    });
  });

  loadLookups();
  load();
})();
</script>
</body>
</html>
