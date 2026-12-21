<?php
/**
 * IT > Data Check > Job activity: every scheduled task, import and export (dbo.TaskHeader, judged against its own schedule), with its run history and log lines.
 * Replaces the old IT > Job Activity Report. The list is read once by jobs-data.php; the tiles and filters work on it in the browser, so they are instant.
 * Open a task to see its runs (dbo.TaskDetails), open a run to see its log lines (dbo.TaskExecutionLog). Administrators can disable or enable a task (jobs-toggle.php).
 */
$pageTitle = 'Data Check - Job activity';
require __DIR__ . '/../../includes/functions.php';
require_page_access('it-deliveries');
require_once __DIR__ . '/../../includes/ui.php';
require_once __DIR__ . '/nav.php';
require_once __DIR__ . '/jobs-lib.php';   // jw_counts(): real warnings in the last 24 hours
$jwc = jw_counts(get_pdo(), 0);   // from midnight, so the number matches what Exceptions shows for Today
$self = BASE_URL . '/it/deliveries/';
$__u = current_user(); $canToggle = $__u && (int)$__u['IsAdmin'];   // only an administrator sees the Disable / Enable button
$breadcrumb = '<a href="' . BASE_URL . '/it/">IT</a> / <a href="' . h($self) . '">Data Check</a> / Job activity';
require __DIR__ . '/../../includes/header.php';
?>
<style>
.dim { color: var(--ink-soft); }
.bp-table th, .bp-table td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; }
.bp-table th { padding: 5px 8px; }
.bp-table td.num, .bp-table th.num { text-align: right; font-family: var(--font-mono); }
.bp-link { color: var(--accent); font-weight: 600; text-decoration: none; }
.dv-pill { display: inline-block; font-size: 11px; font-weight: 700; padding: 1px 8px; border-radius: 9px; }
.dv-pill.ok { background: #cfe9d8; color: #1f5f3a; } .dv-pill.bad { background: #f6cfc9; color: #8f2a20; } .dv-pill.warn { background: #fbeabd; color: #7a5300; } .dv-pill.na { background: #eceff3; color: #5b6472; }
.jb-panes { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; align-items: stretch; padding: 8px 12px 14px; grid-auto-rows: var(--ph, 60vh); }
.jb-pane { background: #fff; border: 1px solid var(--line); border-radius: 8px; padding: 10px 12px; min-width: 0; min-height: 0; display: flex; flex-direction: column; overflow: hidden; }
.jb-pane .table-scroll { flex: 1 1 auto; min-height: 0; max-height: none !important; height: auto !important; overflow-x: hidden; overflow-y: auto; }
.jb-pane h3 { margin: 0 0 6px; font-size: 12px; font-weight: 700; color: var(--ink-soft); text-transform: uppercase; letter-spacing: .04em; display: flex; align-items: center; gap: 8px; } .jb-pane h3 .dv-pill { text-transform: none; letter-spacing: 0; }
.jb-xb { margin-left: auto; font: inherit; font-size: 11px; font-weight: 600; text-transform: none; letter-spacing: 0; padding: 1px 8px; border: 1px solid var(--line); border-radius: 6px; background: var(--panel, #fff); color: var(--accent); cursor: pointer; } .jb-xb:hover { background: var(--accent-soft, #E5EDF3); }
.jb-panes.jb-focus { grid-template-columns: minmax(0, 1fr); grid-auto-rows: var(--pf, 80vh); } .jb-panes.jb-focus .jb-pane:not(.jb-xl) { display: none; }
.jb-pane .bp-table { width: 100%; table-layout: auto; } .jb-pane .bp-table th, .jb-pane .bp-table td { white-space: normal; vertical-align: top; } .jb-pane .bp-table td:first-child, .jb-pane .bp-table th:first-child { white-space: nowrap; }
.jb-pane .bp-table thead th { white-space: nowrap; padding: 2px 8px; line-height: 1.2; height: 22px; cursor: pointer; user-select: none; } .jb-pane .bp-table thead th:hover { text-decoration: underline; }
.jb-pane .bp-table thead th.s-asc::after { content: " \25B2"; font-size: 9px; } .jb-pane .bp-table thead th.s-desc::after { content: " \25BC"; font-size: 9px; }
.jb-sub { display: block; color: var(--ink-soft); font-weight: 400; word-break: break-word; }
.jb-open { background: none; border: 0; padding: 0; font: inherit; font-weight: 600; color: var(--accent); cursor: pointer; text-align: left; } .jb-open:hover { text-decoration: underline; }
.jb-arrow { display: inline-block; width: 10px; color: var(--ink-soft); transition: transform .12s ease; } .jb-arrow.open { transform: rotate(90deg); }
.jb-toggle { font: inherit; font-size: 11px; font-weight: 600; padding: 1px 8px; cursor: pointer; background: #fff; color: #34465c; border: 1px solid #c9d2dd; border-radius: 6px; } .jb-toggle:hover { background: #eef2f7; }
.jb-pane .jb-detail > td { padding: 0 0 6px 18px; background: #f7f9fc; }
.jb-pane .jb-inner { width: 100%; border-collapse: collapse; } .jb-pane .jb-inner th, .jb-pane .jb-inner td { padding: 2px 8px; border-bottom: 1px solid var(--line); font-size: 12px; }
.jb-pane .jb-inner th { background: #eef2f9; height: 20px; white-space: nowrap; } .jb-pane .jb-inner th.num, .jb-pane .jb-inner td.num { text-align: right; font-family: var(--font-mono); }
.jb-msg { color: var(--ink-soft); padding: 6px 8px; }
.jb-lvl-error { color: #b23a2e; font-weight: 700; } .jb-lvl-warn { color: #8a5a00; font-weight: 700; }
</style>
<div class="pp-full"></div>
<?php require_once __DIR__ . "/nav.php"; dc_start(); ?>
<header class="ui-filters" id="jbFilters"><button type="button" class="filters-toggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button><div class="controls">
<div class="control-group"><span class="control-group-label" title="Scopes the run history you see when you open a task. The task list itself always shows every task with its latest result.">From</span><div class="control-group-row">
<select id="jbPeriod" class="month-select" style="display:none"><option value="today" selected>Today</option><option value="yesterday">Yesterday</option><option value="thisweek">This week</option><option value="thismonth">This month</option><option value="thisyear">This year</option><option value="lastyear">Last year</option><option value="custom">Custom range</option></select>
<input type="date" id="jbFrom" class="month-select" style="padding:2px 6px"></div><span class="control-group-label">To</span><div class="control-group-row"><input type="date" id="jbTo" class="month-select" style="padding:2px 6px"></div></div>
<div class="control-group"><span class="control-group-label">Show</span><div class="control-group-row">
<select id="jbServer" class="month-select"><option value="">All servers</option></select>
<select id="jbShow" class="month-select"><option value="all">All tasks</option><option value="active">Active</option><option value="disabled">Disabled</option></select>
<input type="text" id="jbQ" class="text-input" placeholder="Search task, name, type, server" style="width:210px"></div></div>
</div></header>
<div class="stat-bar" id="jbTiles">
<a class="stat" data-f="" href="#" title="Show every task" style="text-decoration:none;color:inherit;cursor:pointer"><span class="k">Tasks</span><span class="v" data-n="all">&ndash;</span></a>
<a class="stat" data-f="Failed" href="#" title="Show only these" style="text-decoration:none;color:inherit;cursor:pointer"><span class="k">Failed</span><span class="v" data-n="Failed">&ndash;</span></a>
<a class="stat" data-f="Overdue" href="#" title="Show only these" style="text-decoration:none;color:inherit;cursor:pointer"><span class="k">Overdue</span><span class="v" data-n="Overdue">&ndash;</span></a>
<a class="stat" data-f="Due" href="#" title="Show only these" style="text-decoration:none;color:inherit;cursor:pointer"><span class="k">Due</span><span class="v" data-n="Due">&ndash;</span></a>
<a class="stat" data-f="Never Run" href="#" title="Show only these" style="text-decoration:none;color:inherit;cursor:pointer"><span class="k">Never run</span><span class="v" data-n="Never Run">&ndash;</span></a>
<a class="stat" data-f="Disabled" href="#" title="Show only these" style="text-decoration:none;color:inherit;cursor:pointer"><span class="k">Disabled</span><span class="v" data-n="Disabled">&ndash;</span></a>
<a class="stat" data-f="FailedRuns" href="#" title="Tasks with at least one failed run in the selected dates" style="text-decoration:none;color:inherit;cursor:pointer"><span class="k">Tasks with a failed run</span><span class="v" data-n="FailedRuns">&ndash;</span></a>
<a class="stat" id="jbWarn" href="#" title="Warnings in the selected dates (routine ones the Data chat ignores are left out)" style="text-decoration:none;color:inherit;cursor:default"><span class="k">Warnings, period</span><span class="v" id="jbWarnN">&ndash;</span></a>
</div>
<?php dc_tabs('jobs'); ?>
<div id="jbWrap"><p class="dim" style="margin:6px 12px">Loading&hellip;</p></div>
<script>
(function () {
  "use strict";
  var EXC = <?= json_encode($self . 'exceptions.php') ?>, API = <?= json_encode($self . 'jobs-data.php') ?>, TOGGLE = <?= json_encode($self . 'jobs-toggle.php') ?>, CAN_TOGGLE = <?= json_encode((bool)$canToggle) ?>;
  var wrap = document.getElementById('jbWrap'), tiles = document.querySelectorAll('#jbTiles a.stat[data-f]');
  var allRows = [], st = { f: '', server: '', show: 'all', q: '' }, sort = { key: 'sev', dir: 'asc' }, openPane = '', openTasks = new Set(), openRuns = new Set();
  var runCache = new Map(), logCache = new Map(), hdrCache = new Map(), deep = null;
  var SEV = { 'Failed': 0, 'Overdue': 1, 'Due': 2, 'Unrecognized': 3, 'Never Run': 4, 'No Data': 5, 'OK': 6, 'Disabled': 7 };
  var LABEL = { 'Never Run': 'Never run', 'Unrecognized': 'Unrecognized schedule', 'No Data': 'No data' };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function fmt(s) { if (!s) return ''; var d = new Date(String(s).replace(' ', 'T')); return isNaN(d.getTime()) ? s : d.toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }); }
  function pc(status) { return status === 'OK' ? 'ok' : (status === 'Failed' || status === 'Overdue') ? 'bad' : (status === 'Due' || status === 'Warning' || status === 'Stopped') ? 'warn' : 'na'; }
  function pill(status, title) { return '<span class="dv-pill ' + pc(status) + '"' + (title ? ' title="' + esc(title) + '"' : '') + '>' + esc(LABEL[status] || status || '') + '</span>'; }
  function statusTitle(r) { return r.Status === 'Failed' ? (r.LastMessage || 'The last run failed') : r.Status === 'Disabled' && r.DisabledDate ? 'Disabled ' + fmt(r.DisabledDate) : r.ExpectedLastRun ? 'Expected by ' + fmt(r.ExpectedLastRun) : ''; }
  function key(r) { return r.Kind + '|' + r.JobID; }
  function ymd(d) { return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
  function preset(p) { var t = new Date(), y = t.getFullYear(), today = ymd(t);
    if (p === 'today') return [today, today]; if (p === 'yesterday') { var yd = new Date(t); yd.setDate(t.getDate() - 1); return [ymd(yd), ymd(yd)]; }
    if (p === 'thisweek') { var m = new Date(t); m.setDate(t.getDate() - ((t.getDay() + 6) % 7)); return [ymd(m), today]; }
    if (p === 'thismonth') return [ymd(new Date(y, t.getMonth(), 1)), today]; if (p === 'thisyear') return [ymd(new Date(y, 0, 1)), today];
    return [(y - 1) + '-01-01', (y - 1) + '-12-31']; }
  var per = document.getElementById('jbPeriod'), from = document.getElementById('jbFrom'), to = document.getElementById('jbTo');
  (function () { var r = preset('today'); from.value = r[0]; to.value = r[1];
    var q = new URLSearchParams(location.search), t = q.get('task');   // deep link: ?task=7&from=yyyy-mm-dd&to=yyyy-mm-dd opens that task's runs
    if (t && /^\d+$/.test(t)) { deep = 'Task|' + t; var f = q.get('from'), e = q.get('to'); if (/^\d{4}-\d{2}-\d{2}$/.test(f || '') && /^\d{4}-\d{2}-\d{2}$/.test(e || '')) { from.value = f; to.value = e; per.value = 'custom'; } } })();
  function rangeChanged() { runCache.clear(); logCache.clear(); openRuns.clear(); load(); Array.from(openTasks).forEach(fetchRuns); }
  per.addEventListener('change', function () { if (per.value === 'custom') return; var r = preset(per.value); from.value = r[0]; to.value = r[1]; rangeChanged(); });
  [from, to].forEach(function (i) { i.addEventListener('change', function () { var m = 'custom'; ['today', 'yesterday', 'thisweek', 'thismonth', 'thisyear', 'lastyear'].forEach(function (k) { var r = preset(k); if (m === 'custom' && r[0] === from.value && r[1] === to.value) m = k; }); per.value = m; rangeChanged(); }); });

  function visible() {   // after server, show and search; before the tile filter, so the boxes and the tile numbers stay put
    var q = st.q.toLowerCase();
    return allRows.filter(function (r) {
      if (st.server && r.ServerName !== st.server) return false;
      if (st.show === 'active' && r.Status === 'Disabled') return false; if (st.show === 'disabled' && r.Status !== 'Disabled') return false;
      if (q) { var hit = false; ['TaskNumber', 'Name', 'SubType', 'Description', 'ServerName'].forEach(function (k) { if (String(r[k] == null ? '' : r[k]).toLowerCase().indexOf(q) !== -1) hit = true; }); if (!hit) return false; }
      return true; });
  }
  function cmp(a, b) { var d = sort.dir === 'asc' ? 1 : -1, c;
    if (sort.key === 'sev') c = (SEV[a.Status] == null ? 9 : SEV[a.Status]) - (SEV[b.Status] == null ? 9 : SEV[b.Status]);
    else if (sort.key === 'last') c = String(a.LastRunTime || '').localeCompare(String(b.LastRunTime || ''));
    else c = String(a.Name || '').localeCompare(String(b.Name || ''), undefined, { numeric: true, sensitivity: 'base' });
    if (c === 0) c = String(a.Name || '').localeCompare(String(b.Name || ''), undefined, { numeric: true, sensitivity: 'base' }); return c * d; }

  var tileCls = { 'FailedRuns': 'bad', 'Failed': 'bad', 'Overdue': 'bad', 'Due': 'warn', 'Never Run': 'na', 'Disabled': 'na' };
  function detailHtml(r, ncols) {
    var k = key(r), runs = runCache.get(k);
    if (!runs) return '<tr class="jb-detail"><td colspan="' + ncols + '"><div class="jb-msg">Loading run history&hellip;</div></td></tr>';
    if (!runs.length) { var h = hdrCache.get(k), s = '';
      if (h && (h.LastChecked || h.LastStatus || h.LastMessage)) s = ' This task logs a check-in, not individual runs. Last check-in: ' + (h.LastChecked ? esc(fmt(h.LastChecked)) : 'none') + (h.LastStatus ? ', result ' + esc(h.LastStatus) : '') + (h.LastMessage ? '. ' + esc(h.LastMessage) : '');
      return '<tr class="jb-detail"><td colspan="' + ncols + '"><div class="jb-msg">No runs logged for this task in the selected dates.' + s + '</div></td></tr>'; }
    var body = runs.map(function (x) { var rk = k + ':' + x.TieID, o = openRuns.has(rk), start = x.StartTime ? esc(fmt(x.StartTime)) : '(unknown)';   // Result and Reason are shown exactly as the Data chat gives them
      var first = x.Agent ? start : '<button type="button" class="jb-open" data-run="' + esc(rk) + '" data-job="' + esc(k) + '" data-start="' + esc(x.StartTime || '') + '" data-end="' + esc(x.EndTime || x.LastLogAt || '') + '"><span class="jb-arrow' + (o ? ' open' : '') + '">&#9656;</span> ' + start + '</button>';
      var secs = x.Seconds != null ? x.Seconds : (x.Duration || ''), why = x.Reason != null ? x.Reason : (x.Description || '');
      var line = '<tr><td>' + (x.RunStatus ? pill(x.RunStatus, x.LastMessage || '') : '') + '</td><td>' + first + '</td><td' + (x.NextStartAt ? ' title="Next start ' + esc(fmt(x.NextStartAt)) + '"' : '') + '>' + (x.EndTime ? esc(fmt(x.EndTime)) : '') + '</td><td class="num">' + esc(secs) + '</td><td class="num">' + (x.Errors ? esc(x.Errors) : '') + '</td><td class="num">' + (x.Warnings ? esc(x.Warnings) : '') + '</td><td class="jb-wrap">' + esc(why) + '</td></tr>';
      if (o) { var lg = logCache.get(rk);
        if (!lg) line += '<tr><td colspan="7"><div class="jb-msg">Loading log lines&hellip;</div></td></tr>';
        else if (!lg.length) line += '<tr><td colspan="7"><div class="jb-msg">No log lines found for this run.</div></td></tr>';
        else line += '<tr><td colspan="7" style="padding:0 0 4px 16px"><table class="jb-inner"><thead><tr><th>Time</th><th>Level</th><th>Message</th></tr></thead><tbody>' + lg.map(function (y) { var l = String(y.LogLevel || '').toLowerCase();
          return '<tr><td>' + esc(fmt(y.LogDateTime)) + '</td><td class="' + (l === 'error' ? 'jb-lvl-error' : (l === 'warn' || l === 'warning') ? 'jb-lvl-warn' : '') + '">' + esc(y.LogLevel) + '</td><td>' + esc(y.LogMessage) + '</td></tr>'; }).join('') + '</tbody></table></td></tr>'; }
      return line; }).join('');
    return '<tr class="jb-detail"><td colspan="' + ncols + '"><table class="jb-inner"><thead><tr><th>Result</th><th>Started</th><th>Ended</th><th class="num">Seconds</th><th class="num">Errors</th><th class="num">Warnings</th><th>Reason</th></tr></thead><tbody>' + body + '</tbody></table></td></tr>';
  }
  function render() {
    var vis = visible(), counts = { all: vis.length, 'Failed': 0, 'Overdue': 0, 'Due': 0, 'Never Run': 0, 'Disabled': 0, 'FailedRuns': 0 };
    vis.forEach(function (r) { if (counts[r.Status] != null) counts[r.Status]++; if ((r.PFailed || 0) > 0) counts.FailedRuns++; });
    Array.prototype.forEach.call(document.querySelectorAll('#jbTiles [data-n]'), function (v) { var n = counts[v.getAttribute('data-n')] || 0; v.textContent = n.toLocaleString(); v.classList.toggle('flag', n > 0 && (v.getAttribute('data-n') === 'Failed' || v.getAttribute('data-n') === 'Overdue' || v.getAttribute('data-n') === 'FailedRuns')); });
    Array.prototype.forEach.call(tiles, function (a) { var f = a.getAttribute('data-f'); a.classList.toggle('on', f !== '' && f === st.f); });
    var byType = {}; vis.forEach(function (r) { var t = (r.SubType || '').trim() || 'Other'; (byType[t] = byType[t] || []).push(r); });
    var types = Object.keys(byType).sort(); if (!types.length) { wrap.innerHTML = '<p class="dim" style="margin:6px 12px">No tasks match these filters.</p>'; return; }
    var rowsN = Math.max(1, Math.ceil(types.length / 2)), hdr = function (k, label) { return '<th data-k="' + k + '" class="' + (sort.key === k ? (sort.dir === 'asc' ? 's-asc' : 's-desc') : '') + '">' + label + '</th>'; };
    var cols = CAN_TOGGLE ? 5 : 4, out = '<div class="jb-panes' + (openPane ? ' jb-focus' : '') + '" id="jbPanes" style="--ph: calc((100vh - 250px - ' + rowsN * 8 + 'px) / ' + rowsN + '); --pf: calc(100vh - 250px);">';
    types.forEach(function (t) { var all = byType[t], bad = all.filter(function (r) { return r.Status === 'Failed' || r.Status === 'Overdue'; }).length,
        shown = (st.f ? all.filter(function (r) { return st.f === 'FailedRuns' ? (r.PFailed || 0) > 0 : r.Status === st.f; }) : all).slice().sort(cmp),
        badge = st.f ? (shown.length ? '<span class="dv-pill ' + (tileCls[st.f] || 'bad') + '">' + shown.length + ' match' + (shown.length === 1 ? '' : 'es') + '</span>' : '<span class="dv-pill na">None</span>')
          : (bad ? '<span class="dv-pill bad">' + bad + ' need' + (bad === 1 ? 's' : '') + ' attention</span>' : '<span class="dv-pill ok">&#10003; All good</span>');
      out += '<div class="jb-pane' + (openPane === t ? ' jb-xl' : '') + '" data-t="' + esc(t) + '"><h3>' + esc(t) + ' <span class="dim">&middot; ' + all.length + ' task' + (all.length === 1 ? '' : 's') + '</span> ' + badge + '<button type="button" class="jb-xb">' + (openPane === t ? 'Collapse' : 'Expand') + '</button></h3>' +
        '<div class="table-scroll"><table class="report-table bp-table"><thead><tr>' + hdr('sev', 'Result') + hdr('name', 'Task') + hdr('last', 'Last run') + '<th>Runs in period</th>' + (CAN_TOGGLE ? '<th></th>' : '') + '</tr></thead><tbody>' +
        (shown.length ? shown.map(function (r) { var k = key(r), o = openTasks.has(k);
          return '<tr><td>' + pill(r.Status, statusTitle(r)) + '</td><td><button type="button" class="jb-open" data-job="' + esc(k) + '"><span class="jb-arrow' + (o ? ' open' : '') + '">&#9656;</span> ' + esc(r.Name) + '</button><span class="jb-sub">Task ' + esc(r.TaskNumber) + (r.ServerName ? ' &middot; ' + esc(r.ServerName) : '') + (r.Schedule ? ' &middot; ' + esc(r.Schedule) : '') + '</span>' + (r.Description ? '<span class="jb-sub">' + esc(r.Description) + '</span>' : '') + '</td>' +
            '<td>' + (r.LastRunTime ? esc(fmt(r.LastRunTime)) : '&ndash;') + '</td><td>' + (r.PRuns ? r.PRuns + ' run' + (r.PRuns === 1 ? '' : 's') : '<span class="dim">none</span>') + (r.PFailed ? ' <span class="dv-pill bad">' + r.PFailed + ' failed</span>' : '') + (r.PWarn ? ' <span class="dv-pill warn">' + r.PWarn + ' warning' + (r.PWarn === 1 ? '' : 's') + '</span>' : '') + '</td>' + (CAN_TOGGLE ? '<td>' + (r.TaskNumber != null ? '<button type="button" class="jb-toggle" data-task="' + esc(r.TaskNumber) + '" data-on="' + (r.Status === 'Disabled' ? '0' : '1') + '" title="' + (r.Status === 'Disabled' ? 'Turn this task back on in the Intranet reports' : 'Mark this task as disabled so it is no longer flagged overdue (the job itself keeps running)') + '">' + (r.Status === 'Disabled' ? 'Enable' : 'Disable') + '</button>' : '') + '</td>' : '') + '</tr>' + (o ? detailHtml(r, cols) : ''); }).join('') : '<tr><td colspan="' + cols + '" class="dim">Nothing matches.</td></tr>') +
        '</tbody></table></div></div>'; });
    var keepY = {}; Array.prototype.forEach.call(wrap.querySelectorAll('.jb-pane'), function (pn) { var sc = pn.querySelector('.table-scroll'); if (sc) keepY[pn.getAttribute('data-t')] = sc.scrollTop; });   // each box keeps its place when it is redrawn
    wrap.innerHTML = out + '</div>'; fit();
    Array.prototype.forEach.call(wrap.querySelectorAll('.jb-pane'), function (pn) { var sc = pn.querySelector('.table-scroll'), y = keepY[pn.getAttribute('data-t')]; if (sc && y) sc.scrollTop = y; });
  }
  function fit() { var g = document.getElementById('jbPanes'); if (!g) return; g.style.removeProperty('--ph'); g.style.removeProperty('--pf'); var n = g.children.length, cols = Math.max(1, getComputedStyle(g).gridTemplateColumns.split(' ').length), rows = Math.ceil(n / cols), top = g.getBoundingClientRect().top + window.pageYOffset, H = Math.max(360, window.innerHeight - top - 16);
    g.style.setProperty('--ph', Math.max(220, Math.floor((H - (rows - 1) * 8 - 22) / rows)) + 'px'); g.style.setProperty('--pf', (H - 22) + 'px'); }
  window.addEventListener('resize', fit);

  function split(k) { var i = k.indexOf('|'); return { kind: k.slice(0, i), id: k.slice(i + 1) }; }
  function fetchRuns(k) { var j = split(k), p = new URLSearchParams({ mode: 'detail', kind: j.kind, id: j.id, startDt: from.value, endDt: to.value });
    fetch(API + '?' + p).then(function (r) { return r.json(); }).then(function (d) { if (d.error) throw new Error(d.error); var rows = d.rows || []; rows.forEach(function (r) { if (r.TieID === undefined) r.TieID = Number(r.LogID); }); runCache.set(k, rows); hdrCache.set(k, d.header || null); render(); })
      .catch(function () { runCache.set(k, []); render(); }); }
  function fetchLog(k, rk, btn) { var j = split(k), p = new URLSearchParams({ mode: 'log', taskNumber: j.id }); if (btn.dataset.start) p.set('start', btn.dataset.start); if (btn.dataset.end) p.set('end', btn.dataset.end);
    fetch(API + '?' + p).then(function (r) { return r.json(); }).then(function (d) { if (d.error) throw new Error(d.error); logCache.set(rk, d.rows || []); render(); }).catch(function () { logCache.set(rk, []); render(); }); }

  wrap.addEventListener('click', function (e) {
    var b = e.target.closest('button, th'); if (!b) return;
    if (b.matches('.jb-xb')) { var p = b.closest('.jb-pane').getAttribute('data-t'); openPane = openPane === p ? '' : p; render(); return; }
    if (b.matches('th[data-k]')) { var k = b.getAttribute('data-k'); if (sort.key === k) sort.dir = sort.dir === 'asc' ? 'desc' : 'asc'; else { sort.key = k; sort.dir = 'asc'; } render(); return; }
    if (b.matches('.jb-toggle')) { var on = b.dataset.on === '0'; if (!on && !window.confirm('Mark task ' + b.dataset.task + ' as disabled? This only changes how the Intranet reports it; the job itself is not stopped.')) return; b.disabled = true;
      fetch(TOGGLE, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ taskNumber: Number(b.dataset.task), active: on ? 1 : 0 }) }).then(function (r) { return r.json(); })
        .then(function (j) { if (!j.success) { window.alert(j.error || 'Not saved'); b.disabled = false; return; } load(); }).catch(function () { window.alert('Not saved'); b.disabled = false; }); return; }
    if (b.matches('.jb-open[data-run]')) { var rk = b.dataset.run; if (openRuns.has(rk)) openRuns.delete(rk); else { openRuns.add(rk); if (!logCache.has(rk)) fetchLog(b.dataset.job, rk, b); } render(); return; }
    if (b.matches('.jb-open[data-job]')) { var jk = b.dataset.job; if (openTasks.has(jk)) openTasks.delete(jk); else { openTasks.add(jk); if (!runCache.has(jk)) fetchRuns(jk); } render(); }
  });
  Array.prototype.forEach.call(tiles, function (a) { a.addEventListener('click', function (e) { e.preventDefault(); var f = a.getAttribute('data-f'); st.f = (f !== '' && st.f !== f) ? f : ''; render(); }); });
  var qd = null; document.getElementById('jbQ').addEventListener('input', function (e) { clearTimeout(qd); var v = e.target.value; qd = setTimeout(function () { st.q = v; render(); }, 200); });
  document.getElementById('jbServer').addEventListener('change', function (e) { st.server = e.target.value; render(); });
  document.getElementById('jbShow').addEventListener('change', function (e) { st.show = e.target.value; render(); });

  function setWarn(n, f, t) { var a = document.getElementById('jbWarn'), v = document.getElementById('jbWarnN'); v.textContent = Number(n).toLocaleString(); v.classList.toggle('amber', n > 0); a.style.cursor = n > 0 ? 'pointer' : 'default';
    a.setAttribute('href', n > 0 ? EXC + '?type=warning&from=' + encodeURIComponent(f) + '&to=' + encodeURIComponent(t) : '#'); a.onclick = n > 0 ? null : function (e) { e.preventDefault(); }; }
  function load() {
    fetch(API + '?' + new URLSearchParams({ mode: 'summary', startDt: from.value, endDt: to.value })).then(function (r) { return r.json(); }).then(function (d) { if (d.error) throw new Error(d.error); allRows = d.rows || []; setWarn(d.warnings || 0, d.from, d.to); render();
      if (deep) { var dk = deep; deep = null; if (allRows.some(function (r) { return key(r) === dk; })) { openTasks.add(dk); fetchRuns(dk); render(); var el = wrap.querySelector('.jb-open[data-job="' + dk + '"]'); if (el && el.scrollIntoView) el.scrollIntoView({ block: 'center' }); } } })
      .catch(function () { wrap.innerHTML = '<p class="bad" style="margin:6px 12px">Job activity could not be loaded. Try again.</p>'; });
  }
  fetch(API + '?mode=lookups').then(function (r) { return r.json(); }).then(function (d) { var s = document.getElementById('jbServer'); (d.servers || []).forEach(function (n) { var o = document.createElement('option'); o.value = n; o.textContent = n; s.appendChild(o); }); }).catch(function () {});
  load();
})();
</script>
<?php dc_end(); require __DIR__ . '/../../includes/footer.php'; ?>
