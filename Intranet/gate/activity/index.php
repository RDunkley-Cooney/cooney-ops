<?php
/**
 * Gate Activity Report.
 *
 * dbo.GateData is one row per gate event (a truck's in/out pass through a gate) -- no
 * odometer/fuel/idle telemetry like the Telematics tables, so this is a simpler cousin of
 * Truck Reports: same stat bar + sortable/groupable table + Columns picker shell, but no
 * unit-conversion controls (no miles/fuel/economy toggles needed here).
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('gate-activity');

$companies = [];
$locations = [];
$dbError = null;
try {
    $pdo = get_pdo();
    $companies = $pdo->query("
        SELECT DISTINCT Company
        FROM dbo.GateData
        WHERE Company IS NOT NULL AND Company <> ''
        ORDER BY Company
    ")->fetchAll(PDO::FETCH_COLUMN);

    $locations = $pdo->query("
        SELECT DISTINCT Gate_Location
        FROM dbo.GateData
        WHERE Gate_Location IS NOT NULL AND Gate_Location <> ''
        ORDER BY Gate_Location
    ")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {
    $dbError = safe_err($e);
}
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Gate Activity Report</title>
<style>
  :root{
    --navy:#12233d; --navy2:#1c3457; --paper:#f6f4ee; --ink:#1b2430; --muted:#6b7686;
    --amber:#e8964a; --amber2:#c9762c; --line:#dedad0; --green:#3f8f5f; --green2:#2c6e46; --red:#c1443f;
  }
  *{box-sizing:border-box;}
  html,body{margin:0;padding:0;height:100%;background:var(--paper);font-family:'Iowan Old Style','Georgia',serif;color:var(--ink);}
  #app{display:flex;flex-direction:column;height:100vh;}

  /* Same topbar used across Import/Gate/Telematics Reports (includes/header.php) - a plain
     div here (not a <header> element) so it doesn't pick up the report header{} rules below. */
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
  header .title-block{display:flex; flex-direction:column; gap:2px;}
  header h1{ margin:0; font-size:18px; letter-spacing:.03em; font-weight:600; font-family:'Iowan Old Style','Georgia',serif;}
  header .sub{font-size:11.5px; color:#c8cfdb; font-family:'Helvetica Neue',Arial,sans-serif; letter-spacing:.02em;}

  .controls{display:flex; flex-wrap:wrap; align-items:stretch; gap:10px; font-family:'Helvetica Neue',Arial,sans-serif;}
  .control-group{
    display:flex; flex-direction:column; align-items:center; gap:5px; padding:6px 10px;
    border:1px solid #33507a; border-radius:8px; background:rgba(28,52,87,.35);
    justify-content:space-between;
  }
  /* View group sits right after Date Selections and is condensed to a
     single row (label + segmented buttons side by side, not stacked) --
     it sits above the search box in its own column instead of taking a
     full control-group slot in the main flex-wrap row. */
  .view-search-col{display:flex; flex-direction:column; gap:8px; align-items:flex-start;}
  .control-group.inline-row{flex-direction:row; align-items:center; gap:9px;}
  .control-group.inline-row .control-group-label{white-space:nowrap;}
  .control-group-label{
    font-size:9px; text-transform:uppercase; letter-spacing:.07em; color:#9aa5bb;
    white-space:nowrap; text-align:center;
  }
  .control-group-row{display:flex; align-items:center; gap:8px; flex-wrap:wrap; justify-content:center;}
  .control-group-row.stacked{flex-direction:column; align-items:stretch; width:100%;}
  .seg{display:flex; border:1px solid #33507a; border-radius:6px; overflow:hidden;}
  .seg button{
    background:var(--navy2); color:#d8dee8; border:none; padding:6px 12px; font-size:11.5px;
    cursor:pointer; letter-spacing:.02em; font-family:'Helvetica Neue',Arial,sans-serif; border-right:1px solid #33507a;
  }
  .seg button:last-child{border-right:none;}
  .seg button.active{background:var(--amber); color:#241300; font-weight:700;}
  .seg button:hover:not(.active){background:#243f66;}
  .seg.small button{padding:5px 10px; font-size:10.5px;}
  .month-select{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px;
    padding:6px 10px; font-size:11.5px; font-family:'Helvetica Neue',Arial,sans-serif; cursor:pointer; max-width:180px;
  }
  .control-group-row.stacked .month-select{max-width:none; width:100%; min-width:150px;}
  .month-select:focus{outline:2px solid var(--amber);}
  /* Asset Selection: two dropdowns per row, all the same width and height, 8px apart */
  .control-group-row.asset-grid{display:grid; grid-template-columns:repeat(2, 170px); gap:8px; align-items:stretch; justify-content:center; width:auto;}
  .control-group-row.asset-grid .month-select{width:100%; min-width:0; max-width:none; height:30px; box-sizing:border-box; text-overflow:ellipsis;}
  .date-range-box{
    display:flex; align-items:center; gap:6px; background:var(--navy2); border:1px solid #33507a;
    border-radius:6px; padding:5px 8px;
  }
  .date-input{
    background:#0e1a2e; color:#f2ede1; border:1px solid #33507a; border-radius:5px;
    padding:4px 6px; font-size:11px; font-family:'Helvetica Neue',Arial,sans-serif; color-scheme:dark;
  }
  .date-range-sep{color:#9aa5bb; font-size:10.5px;}
  .asset-search{position:relative; font-family:'Helvetica Neue',Arial,sans-serif; align-self:flex-start;}
  .asset-search-input{
    background:var(--navy2); color:#f2ede1; border:1px solid #33507a; border-radius:6px;
    padding:6px 10px; font-size:11.5px; width:170px; font-family:'Helvetica Neue',Arial,sans-serif;
  }
  .asset-search-input::placeholder{color:#9aa5bb;}
  .asset-search-input:focus{outline:2px solid var(--amber); width:210px;}
  .asset-search-results{
    display:none; position:absolute; top:calc(100% + 6px); left:0; z-index:900;
    background:#fff; border:1px solid var(--line); border-radius:8px; box-shadow:0 6px 20px rgba(18,35,61,0.28);
    width:220px; max-height:320px; overflow-y:auto;
  }
  .asset-search-results.open{display:block;}
  .asset-result-item{padding:8px 12px; border-bottom:1px solid var(--line); cursor:pointer; font-family:'Helvetica Neue',Arial,sans-serif;}
  .asset-result-item:last-child{border-bottom:none;}
  .asset-result-item:hover{background:#f2f0e8;}
  .asset-result-name{font-weight:700; font-size:12px; color:var(--navy); font-family:'Iowan Old Style',Georgia,serif;}
  .asset-result-sub{font-size:9px; text-transform:uppercase; letter-spacing:.05em; color:#7a869c;}
  .asset-result-empty{padding:10px 12px; font-size:11px; color:var(--muted); font-style:italic;}

  .stat-bar{display:flex; gap:0; background:#efece2; border-bottom:1px solid var(--line); font-family:'Helvetica Neue',Arial,sans-serif; overflow-x:auto;}
  .stat{padding:6.75px 18px; border-right:1px solid var(--line); flex-shrink:0; min-width:100px;}
  .stat .k{font-size:9.5px; text-transform:uppercase; letter-spacing:.07em; color:var(--muted);}
  .stat .v{font-size:16px; font-weight:700; color:var(--navy); font-family:'Iowan Old Style',Georgia,serif;}

  .body{flex:1; display:flex; flex-direction:column; min-height:0; background:#fff;}
  .side-header{padding:12px 18px 8px; border-bottom:1px solid var(--line); font-family:'Helvetica Neue',Arial,sans-serif;}
  .side-header .n{font-size:22px; font-weight:700; color:var(--navy); font-family:'Iowan Old Style','Georgia',serif;}
  .side-header .l{font-size:11.5px; color:var(--muted);}
  .table-search{
    padding:8px 14px; border-bottom:1px solid var(--line); display:flex; gap:8px; flex-wrap:wrap;
    align-items:center; position:relative; font-family:'Helvetica Neue',Arial,sans-serif;
  }
  .columns-filter{position:relative; margin-left:auto;}
  .columns-btn{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px; padding:6px 12px;
    font-size:11px; font-family:inherit; cursor:pointer; white-space:nowrap;
  }
  .columns-btn:hover{border-color:var(--amber);}
  .columns-panel{
    display:none; position:absolute; top:calc(100% + 4px); right:0; z-index:2000;
    background:#fff; border:1px solid var(--line); border-radius:8px; box-shadow:0 6px 18px rgba(18,35,61,.15);
    padding:8px; min-width:220px; max-height:70vh; overflow-y:auto;
  }
  .columns-panel.open{display:block;}
  .columns-category{font-size:9px; text-transform:uppercase; letter-spacing:.06em; color:var(--muted); padding:8px 4px 3px; border-top:1px solid var(--line); margin-top:4px;}
  .columns-category:first-child{border-top:none; margin-top:0;}
  .columns-option{display:flex; align-items:center; gap:7px; padding:4px 2px; font-size:11.5px; cursor:pointer; color:var(--ink);}
  .columns-option:hover{background:#faf8f2;}
  .columns-option input{margin:0;}
  .table-wrap-outer{position:relative; flex:1; min-height:0; display:flex;}
  .table-wrap{flex:1; overflow:auto;}
  table{width:auto; min-width:100%; border-collapse:collapse; font-size:12px; font-family:'Helvetica Neue',Arial,sans-serif;}
  th{
    text-align:right; padding:8px 10px; background:#f6f4ee; color:var(--navy); font-size:10px;
    text-transform:uppercase; letter-spacing:.03em; font-weight:700; position:sticky; top:0;
    border-bottom:1px solid var(--line); cursor:pointer; user-select:none; white-space:nowrap;
  }
  th:first-child{text-align:left; position:sticky; left:0; z-index:15; background:#f6f4ee; border-right:1px solid var(--line);}
  th:hover{background:#efece2;}
  th.sorted::after{content:' \25be'; color:var(--amber2);}
  th.sorted.asc::after{content:' \25b4';}
  td{padding:6px 10px; border-top:1px solid var(--line); text-align:right; white-space:nowrap;}
  td:first-child{text-align:left; white-space:normal; position:sticky; left:0; z-index:2; background:#fff; border-right:1px solid var(--line);}
  tr{cursor:default;}
  tr:hover td{background:#faf8f2;}
  .empty-state{text-align:center; padding:60px 20px; color:var(--muted); font-size:13px;}
  .group-row{cursor:pointer;}
  .group-row td:first-child{display:flex; align-items:center; gap:6px; font-weight:600; color:var(--navy);}
  .group-row .chevron{display:inline-block; width:10px; color:var(--amber2); transition:transform .12s; flex-shrink:0;}
  .group-row.expanded .chevron{transform:rotate(90deg);}
  .group-detail-row td{padding:0; border-top:none; background:#faf9f5; cursor:default;}
  .group-detail-row:hover td{background:#faf9f5;}
  .group-detail-wrap{padding:2px 10px 10px 30px;}
  .group-detail-wrap table{width:100%; font-size:12px; margin-top:4px;}
  .group-detail-wrap th{position:static; background:#efece2; font-size:10px; cursor:default;}
  .group-detail-note{font-size:10.5px; color:var(--muted); padding:4px 2px 0; font-style:italic;}
  .group-detail-loading{font-size:11px; color:var(--muted); padding:6px 2px; font-style:italic;}
  .onsite-badge{color:var(--amber2); font-weight:700;}
  .unknown-badge{color:var(--muted); font-style:italic; cursor:help; border-bottom:1px dotted var(--muted);}
  .pager{
    display:flex; align-items:center; justify-content:space-between; gap:10px; padding:8px 14px;
    border-top:1px solid var(--line); font-size:11px; color:var(--muted); font-family:'Helvetica Neue',Arial,sans-serif;
  }
  .pager button{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:5px;
    padding:5px 10px; font-size:11px; cursor:pointer; font-family:inherit;
  }
  .pager button:disabled{opacity:.4; cursor:default;}
  .loading-veil{position:absolute; inset:0; background:rgba(246,244,238,.55); z-index:50; display:none;}
  .loading-veil.active{display:block;}
  .loading-toast{
    position:fixed; left:50%; bottom:22px; transform:translateX(-50%) translateY(12px);
    background:var(--navy); color:#f2ede1; padding:9px 16px; border-radius:999px;
    border:1px solid var(--amber); box-shadow:0 6px 18px rgba(18,35,61,.35);
    font-family:'Helvetica Neue',Arial,sans-serif; font-size:12px; display:flex; align-items:center; gap:9px;
    z-index:3000; opacity:0; pointer-events:none; transition:opacity .15s ease, transform .15s ease;
  }
  .loading-toast.visible{opacity:1; transform:translateX(-50%) translateY(0);}
  .loading-toast-spinner{
    width:12px; height:12px; border-radius:50%; border:2px solid rgba(242,237,225,.35);
    border-top-color:var(--amber); animation:loading-toast-spin .7s linear infinite; flex-shrink:0;
  }
  @keyframes loading-toast-spin{ to{ transform:rotate(360deg); } }
</style>
</head>
<body>

<?php if ($dbError): ?>
<div style="background:#fdf3e3; border-bottom:2px solid #c9762c; color:#5a3b12; padding:10px 20px; font-family:'Helvetica Neue',Arial,sans-serif; font-size:12.5px;">
  Company/Location dropdowns couldn't load (database error): <?= h($dbError) ?>
  &mdash; the table below will still try to load independently.
</div>
<?php endif; ?>
<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><a href="../">Gate Reports</a> &rsaquo; Gate Activity</nav>
  </div>
  <header id="reportHeader">
    <button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
    </button>
    <script>
    (function () {
      "use strict";
      var header = document.getElementById('reportHeader');
      var btn = document.getElementById('filtersToggle');
      var KEY = 'gate-activity-filters-collapsed';
      function setCollapsed(collapsed) {
        header.classList.toggle('collapsed', collapsed);
        btn.title = collapsed ? 'Show filters' : 'Hide filters';
        btn.setAttribute('aria-label', btn.title);
        try { localStorage.setItem(KEY, collapsed ? '1' : '0'); } catch (e) { /* private mode, etc -- fine to skip */ }
      }
      btn.addEventListener('click', function () { setCollapsed(!header.classList.contains('collapsed')); });
      try { if (localStorage.getItem(KEY) === '1') setCollapsed(true); } catch (e) { /* ignore */ }
    })();
    </script>
    <div class="controls">
      <div class="control-group" id="assetSelectionsGroup">
        <div style="display:flex; align-items:center; justify-content:space-between; width:100%; gap:8px;">
          <span class="control-group-label">Asset Selection</span>
          <button id="resetSelectionsBtn" title="Reset Company/Location/Driver/Truck back to All" style="background:none; border:none; color:var(--amber); font-size:9px; text-transform:uppercase; letter-spacing:.05em; text-decoration:underline; cursor:pointer; font-family:inherit; padding:0;">Reset</button>
        </div>
        <div class="control-group-row stacked asset-grid">
          <select id="companySelect" class="month-select">
            <option value="ALL">Company: All</option>
            <?php foreach ($companies as $c): ?>
              <option value="<?= h($c) ?>"><?= h($c) ?></option>
            <?php endforeach; ?>
          </select>
          <select id="locationSelect" class="month-select">
            <option value="ALL">Location: All</option>
            <?php foreach ($locations as $l): ?>
              <option value="<?= h($l) ?>"><?= h($l) ?></option>
            <?php endforeach; ?>
          </select>
          <select id="driverSelect" class="month-select">
            <option value="ALL">Driver: All</option>
          </select>
          <select id="truckSelect" class="month-select">
            <option value="ALL">Truck: All</option>
          </select>
        </div>
      </div>
      <div class="control-group" id="dateSelectionsGroup">
        <span class="control-group-label">Date Selections</span>
        <div class="control-group-row">
          <div class="seg" id="dateSeg">
            <button data-preset="yesterday" class="active">Yesterday</button>
            <button data-preset="thisweek">This Week</button>
            <button data-preset="thismonth">This Month</button>
            <button data-preset="thisyear">This Year</button>
          </div>
        </div>
        <div class="control-group-row">
          <div class="date-range-box">
            <input type="date" id="startDateInput" class="date-input">
            <span class="date-range-sep">to</span>
            <input type="date" id="endDateInput" class="date-input">
          </div>
        </div>
      </div>
      <div class="view-search-col">
        <div class="control-group inline-row" id="viewGroup" title="In: every entry scan on its own, no merging. Out: every exit scan on its own, no merging. Both: every record with an In side, an Out side, or both -- exactly as imported, one row per record. Combined: best-effort merge of an entry scan with its exit scan for the same truck, when one can be found.">
          <span class="control-group-label">View</span>
          <div class="seg" id="viewSeg">
            <button data-view="in">In</button>
            <button data-view="out">Out</button>
            <button data-view="both">Both</button>
            <button data-view="combined" class="active">Combined</button>
          </div>
        </div>
        <div class="asset-search" id="assetSearch">
          <input type="text" id="assetSearchInput" class="asset-search-input" placeholder="Search company, driver or truck&hellip;" autocomplete="off">
          <div class="asset-search-results" id="assetSearchResults"></div>
        </div>
      </div>
    </div>
  </header>
  <div class="stat-bar" id="statBar"></div>
  <div class="body" id="gateBody">
    <div class="side-header">
      <div class="n" id="rowCount">0</div>
      <div class="l" id="rowCountLabel">Gate Events</div>
    </div>
    <div class="table-search">
      <div class="seg small" id="expandCollapseSeg">
        <button data-action="all">+ All</button>
        <button data-action="none">- All</button>
      </div>
      <div class="seg small" id="groupBySeg">
        <button data-group="none" class="active">All Events</button>
        <button data-group="company">By Company</button>
        <button data-group="location">By Location</button>
        <button data-group="day">By Day</button>
      </div>
      <div class="columns-filter" id="columnsFilter">
        <button class="columns-btn" id="columnsBtn" title="Applies to event rows - All Events mode, or once you expand a group down to individual events.">Columns &#9662;</button>
        <div class="columns-panel" id="columnsPanel"></div>
      </div>
    </div>
    <div class="table-wrap-outer">
      <div class="loading-veil" id="tableVeil"></div>
      <div class="table-wrap">
        <table id="gateTable">
          <thead id="gateTableHead"></thead>
          <tbody id="gateTableBody">
            <tr><td class="empty-state">Loading&hellip;</td></tr>
          </tbody>
        </table>
      </div>
    </div>
    <div class="pager">
      <span id="pagerLabel">Page 1 of 1</span>
      <div>
        <button id="pagerPrev">&larr; Prev</button>
        <button id="pagerNext">Next &rarr;</button>
      </div>
    </div>
  </div>
  <div class="loading-toast" id="loadingToast">
    <span class="loading-toast-spinner"></span>
    Loading data&hellip; this range may take a moment
  </div>
</div>
<script>
const API_URL = 'api/data.php';
let ALL_COMPANIES = <?= json_encode($companies) ?>;
let ALL_LOCATIONS = <?= json_encode($locations) ?>;
let ALL_DRIVERS = [];
let ALL_TRUCKS = [];

// Optional columns the user can show/hide, grouped by category for the picker.
// Core columns (Company, Truck, In, Out, Duration) are always shown and not in this list.
const COLUMN_DEFS = [
  { key: 'inLocation', label: 'In Location', category: 'Event Detail', hiddenByDefault: false, left: true },
  { key: 'outLocation', label: 'Out Location', category: 'Event Detail', hiddenByDefault: false, left: true },
  { key: 'driver', label: 'Driver', category: 'Event Detail', hiddenByDefault: false, left: true },
  { key: 'trailer', label: 'Trailer', category: 'Event Detail', hiddenByDefault: false, left: true },
  { key: 'operator', label: 'Operator', category: 'Event Detail', hiddenByDefault: true, left: true },
  { key: 'idVerified', label: 'ID Verified', category: 'Event Detail', hiddenByDefault: true, left: true },
  { key: 'comment', label: 'Comment', category: 'Event Detail', hiddenByDefault: true, left: true },
  { key: 'dateLog', label: 'Logged', category: 'Event Detail', hiddenByDefault: true, left: true, isDateTime: true },
  { key: 'matchType', label: 'Match Type', category: 'Merge Info', hiddenByDefault: true, left: true },
];
const hiddenColumns = new Set(COLUMN_DEFS.filter(c => c.hiddenByDefault).map(c => c.key));

const GROUP_LABELS = { company: 'Company', location: 'Location', day: 'Day' };
const LEVEL_LABELS = { company: 'Company', location: 'Location', day: 'Day', truck: 'Truck' };
// What each top-level "Group By" selection drills down into, one level at a time, always
// bottoming out at Truck (raw events live one level below that).
const SUB_LEVELS = {
  company: ['truck'],
  location: ['company', 'truck'],
  day: ['location', 'company', 'truck'],
};
function fullHierarchy(){
  return [state.group, ...(SUB_LEVELS[state.group] || [])];
}
const MATCH_TYPE_LABELS = { native: 'Single record', paired: 'Merged (in + out)', 'in-only': 'In only', 'out-only': 'Out only' };

const state = {
  start: null, end: null, preset: 'yesterday',
  company: 'ALL', location: 'ALL', driver: 'ALL', truck: 'ALL', view: 'combined',
  group: 'none', sort: 'in', dir: 'desc', page: 1,
};
let lastStats = null;
let lastFlatRows = [];
let lastGroups = [];

function esc(v){
  if(v === null || v === undefined) return '';
  return String(v).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
}
function fmtDateTime(t){
  if(!t) return '';
  return t.replace('T', ' ').slice(0, 16);
}
function formatDayLabel(dayStr){
  if(!dayStr) return '';
  const d = new Date(dayStr + 'T00:00:00Z');
  if(isNaN(d.getTime())) return dayStr;
  return d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' });
}
function fmtDateOnly(t){
  if(!t) return '';
  return formatDayLabel(t.slice(0, 10));
}
function fmtTimeOnly(t){
  if(!t) return '';
  const timePart = t.replace('T', ' ').split(' ')[1] || '';
  return timePart.slice(0, 5);
}
// Duration/in/out rendering has to account for three shapes now, not just "has an out
// or doesn't": both sides known (compute it), only an In known (still on site), or only
// an Out known (a truck we know left, but with no In on file to measure from -- NOT the
// same as "on site", so it gets its own label rather than silently showing nothing).
function fmtDurationCell(r){
  if(r.durationMin !== null && r.durationMin !== undefined){
    const m = Number(r.durationMin);
    if(isNaN(m)) return '';
    if(m < 0) return '<span class="unknown-badge" title="Out time is earlier than In time -- check this record">Invalid</span>';
    if(m < 60) return `${m}m`;
    const h = Math.floor(m / 60), rem = m % 60;
    return `${h}h ${rem}m`;
  }
  if(r.in && !r.out) return '<span class="onsite-badge">On site</span>';
  if(r.out && !r.in) return '<span class="unknown-badge" title="An exit was logged but no matching entry was found">No In record</span>';
  return '';
}
function fmtSideDate(value, otherValue, missingLabel){
  if(value) return fmtDateOnly(value);
  if(otherValue) return `<span class="unknown-badge" title="${esc(missingLabel)}">&mdash;</span>`;
  return '';
}
function fmtSideTime(value){
  return value ? fmtTimeOnly(value) : '';
}
function dateStrOffset(daysAgo){
  const d = new Date();
  d.setUTCDate(d.getUTCDate() - daysAgo);
  return d.toISOString().slice(0, 10);
}
function thisWeekRange(){
  const today = new Date();
  const dayOfWeek = today.getUTCDay();
  const daysSinceMonday = (dayOfWeek + 6) % 7;
  const monday = new Date(today);
  monday.setUTCDate(today.getUTCDate() - daysSinceMonday);
  return { start: monday.toISOString().slice(0, 10), end: today.toISOString().slice(0, 10) };
}
function thisMonthRange(){
  const today = new Date();
  const firstOfMonth = new Date(Date.UTC(today.getUTCFullYear(), today.getUTCMonth(), 1));
  return { start: firstOfMonth.toISOString().slice(0, 10), end: today.toISOString().slice(0, 10) };
}
function thisYearRange(){
  const today = new Date();
  const firstOfYear = new Date(Date.UTC(today.getUTCFullYear(), 0, 1));
  return { start: firstOfYear.toISOString().slice(0, 10), end: today.toISOString().slice(0, 10) };
}
function fmtNum(v, decimals){
  if(v === null || v === undefined || isNaN(v)) return '';
  return Number(v).toLocaleString(undefined, { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
}

// ---- Columns picker ----
function renderColumnsPanel(){
  let html = '';
  let lastCategory = null;
  COLUMN_DEFS.forEach(c => {
    if(c.category !== lastCategory){
      html += `<div class="columns-category">${esc(c.category)}</div>`;
      lastCategory = c.category;
    }
    html += `
      <label class="columns-option">
        <input type="checkbox" data-col="${c.key}" ${hiddenColumns.has(c.key) ? '' : 'checked'}>
        ${esc(c.label)}
      </label>
    `;
  });
  document.getElementById('columnsPanel').innerHTML = html;
}
renderColumnsPanel();
document.getElementById('columnsBtn').addEventListener('click', e => {
  e.stopPropagation();
  document.getElementById('columnsPanel').classList.toggle('open');
});
document.getElementById('columnsPanel').addEventListener('change', e => {
  const key = e.target.dataset.col;
  if(!key) return;
  if(e.target.checked) hiddenColumns.delete(key); else hiddenColumns.add(key);
  rerenderTableInPlace();
});
document.addEventListener('click', e => {
  if(!document.getElementById('columnsFilter').contains(e.target)){
    document.getElementById('columnsPanel').classList.remove('open');
  }
});
function visibleColumnDefs(){
  return COLUMN_DEFS.filter(c => !hiddenColumns.has(c.key));
}
function columnCellValue(r, c){
  const v = r[c.key];
  if(v === null || v === undefined || v === '') return '';
  if(c.isDateTime) return esc(fmtDateTime(v));
  if(c.key === 'matchType') return esc(MATCH_TYPE_LABELS[v] || v);
  return esc(v);
}
// Plain "Xh Ym" formatting for an average -- no on-site/no-record badges, since a group
// average isn't any single event's duration.
function fmtMinutes(mins){
  if(mins === null || mins === undefined || isNaN(Number(mins))) return '&mdash;';
  const m = Number(mins);
  if(m < 60) return `${Math.round(m)}m`;
  const h = Math.floor(m / 60), rem = Math.round(m % 60);
  return `${h}h ${rem}m`;
}

// ---- Table: head ----
function renderTableHead(group){
  const g = group ?? state.group;
  const thead = document.getElementById('gateTableHead');
  if(g === 'none'){
    thead.innerHTML = `<tr>
      <th data-sort="company" style="text-align:left;">Company</th>
      <th data-sort="truck" style="text-align:left;">Truck</th>
      <th data-sort="in" class="sorted">In Date</th>
      <th data-sort="in">In Time</th>
      <th data-sort="out">Out Date</th>
      <th data-sort="out">Out Time</th>
      <th data-sort="duration">Duration</th>
      ${visibleColumnDefs().map(c => `<th data-sort="${c.key}" ${c.left ? 'style="text-align:left;"' : ''}>${esc(c.label)}</th>`).join('')}
    </tr>`;
  } else {
    const label = GROUP_LABELS[g];
    thead.innerHTML = `<tr>
      <th data-sort="label" style="text-align:left;">${label}</th>
      <th data-sort="events">Events</th>
      <th data-sort="trucks">Trucks</th>
      <th data-sort="duration">Avg Duration</th>
      <th data-sort="onsite">Still On Site</th>
      <th data-sort="unmatched">Unmatched</th>
      <th data-sort="first">First</th>
      <th data-sort="last">Last</th>
    </tr>`;
  }
  markSortedHeader();
}
function markSortedHeader(){
  const thead = document.getElementById('gateTableHead');
  [...thead.querySelectorAll('th')].forEach(th => {
    th.classList.remove('sorted', 'asc');
    if(th.dataset.sort === state.sort){
      th.classList.add('sorted');
      if(state.dir === 'asc') th.classList.add('asc');
    }
  });
}

// ---- Table: flat gate-event rows ----
function eventRowHTML(r, hideCompany){
  return `
    <tr>
      ${hideCompany ? '' : `<td>${esc(r.company)}</td>`}
      <td>${esc(r.truck)}</td>
      <td>${fmtSideDate(r.in, r.out, 'An exit was logged but no matching entry was found')}</td>
      <td>${fmtSideTime(r.in)}</td>
      <td>${fmtSideDate(r.out, r.in, 'Still on site -- no exit logged yet')}</td>
      <td>${fmtSideTime(r.out)}</td>
      <td>${fmtDurationCell(r)}</td>
      ${visibleColumnDefs().map(c => `<td>${columnCellValue(r, c)}</td>`).join('')}
    </tr>
  `;
}
function leafThClass(sortState, key){
  if(!sortState || sortState.sort !== key) return '';
  return 'sorted' + (sortState.dir === 'asc' ? ' asc' : '');
}
function leafSortValue(r, key){
  if(key === 'company') return r.company;
  if(key === 'truck') return r.truck;
  if(key === 'in') return r.in;
  if(key === 'out') return r.out;
  if(key === 'duration') return r.durationMin;
  const c = COLUMN_DEFS.find(cd => cd.key === key);
  if(c) return r[key];
  return r[key];
}
function compareForLeafSort(a, b, key, dir){
  let va = leafSortValue(a, key), vb = leafSortValue(b, key);
  if(va === null || va === undefined) va = '';
  if(vb === null || vb === undefined) vb = '';
  let cmp;
  if(typeof va === 'number' && typeof vb === 'number') cmp = va - vb;
  else cmp = String(va).localeCompare(String(vb), undefined, { numeric: true });
  return dir === 'asc' ? cmp : -cmp;
}
// Same idea as compareForLeafSort, but for the aggregated group/sub-group rows (Company,
// Location, Day, or Truck sub-groups) rather than individual events.
function groupSortValue(g, key){
  if(key === 'label') return g.label;
  if(key === 'events') return g.eventCount;
  if(key === 'trucks') return g.truckCount;
  if(key === 'duration') return g.avgDurationMin;
  if(key === 'onsite') return g.stillOnSite;
  if(key === 'unmatched') return g.unmatched;
  if(key === 'first') return g.firstEvent;
  if(key === 'last') return g.lastEvent;
  return g[key];
}
function compareForGroupSort(a, b, key, dir){
  let va = groupSortValue(a, key), vb = groupSortValue(b, key);
  if(va === null || va === undefined) va = '';
  if(vb === null || vb === undefined) vb = '';
  let cmp;
  if(typeof va === 'number' && typeof vb === 'number') cmp = va - vb;
  else cmp = String(va).localeCompare(String(vb), undefined, { numeric: true });
  return dir === 'asc' ? cmp : -cmp;
}
function eventDetailTableHTML(rows, hideCompany, sortState){
  const st = sortState || { sort: 'in', dir: 'asc' };
  const sorted = [...rows].sort((a, b) => compareForLeafSort(a, b, st.sort, st.dir));
  return `
    <table>
      <thead><tr>
        ${hideCompany ? '' : `<th data-sort="company" class="${leafThClass(st, 'company')}" style="text-align:left;">Company</th>`}
        <th data-sort="truck" class="${leafThClass(st, 'truck')}" style="text-align:left;">Truck</th>
        <th data-sort="in" class="${leafThClass(st, 'in')}">In Date</th>
        <th data-sort="in" class="${leafThClass(st, 'in')}">In Time</th>
        <th data-sort="out" class="${leafThClass(st, 'out')}">Out Date</th>
        <th data-sort="out" class="${leafThClass(st, 'out')}">Out Time</th>
        <th data-sort="duration" class="${leafThClass(st, 'duration')}">Duration</th>
        ${visibleColumnDefs().map(c => `<th data-sort="${c.key}" class="${leafThClass(st, c.key)}" ${c.left ? 'style="text-align:left;"' : ''}>${esc(c.label)}</th>`).join('')}
      </tr></thead>
      <tbody>${sorted.map(r => eventRowHTML(r, hideCompany)).join('')}</tbody>
    </table>
  `;
}
function renderFlatTable(rows){
  lastFlatRows = rows;
  const tbody = document.getElementById('gateTableBody');
  const colCount = 7 + visibleColumnDefs().length;
  if(!rows.length){
    tbody.innerHTML = `<tr><td colspan="${colCount}" class="empty-state">No gate events match these filters.</td></tr>`;
    return;
  }
  tbody.innerHTML = rows.map(r => eventRowHTML(r, false)).join('');
}

// ---- Table: grouped summary rows, recursively -----------------------------------------
// The top-level table (rendered here) and every drill-down level underneath it (Company ->
// Truck, Location -> Company -> Truck, Day -> Location -> Company -> Truck) share the same
// row shape and the same expand/sort behavior. A "path" is the chain of {type, value}
// ancestor selections that got you to a given row; its length says how deep it is in the
// hierarchy, which also picks what expanding it fetches next (another drill-down level, or
// -- once the path reaches Truck, the last level -- the individual events).
function nodeCacheKey(path){
  return path.map(p => p.type + ':' + p.value).join('>');
}
const nodeCache = {};      // cacheKey -> { kind: 'groups'|'events', path, levelType?, rows|data, ... }
const nodeSortState = {};  // cacheKey -> { sort, dir } - each expanded row sorts independently

function subGroupRowHTML(g, path, levelType){
  const cacheKey = nodeCacheKey(path);
  const pathAttr = esc(JSON.stringify(path));
  const displayLabel = levelType === 'day' ? formatDayLabel(g.label) : g.label;
  return `
    <tr class="group-row" data-cache-key="${esc(cacheKey)}" data-path='${pathAttr}'>
      <td><span class="chevron">&#9656;</span>${esc(displayLabel)}</td>
      <td>${g.eventCount.toLocaleString()}</td>
      <td>${g.truckCount}</td>
      <td>${fmtMinutes(g.avgDurationMin)}</td>
      <td>${g.stillOnSite ? `<span class="onsite-badge">${g.stillOnSite}</span>` : '0'}</td>
      <td>${g.unmatched ? `<span class="unknown-badge">${g.unmatched}</span>` : '0'}</td>
      <td>${fmtDateTime(g.firstEvent)}</td>
      <td>${fmtDateTime(g.lastEvent)}</td>
    </tr>
    <tr class="group-detail-row" data-detail-for="${esc(cacheKey)}" style="display:none;">
      <td colspan="8"><div class="group-detail-wrap"></div></td>
    </tr>
  `;
}
function groupRowHTML(g){
  return subGroupRowHTML(g, [{ type: state.group, value: g.key }], state.group);
}
function renderGroupTable(groups){
  lastGroups = groups;
  const tbody = document.getElementById('gateTableBody');
  if(!groups.length){
    tbody.innerHTML = `<tr><td colspan="8" class="empty-state">No gate events match these filters.</td></tr>`;
    return;
  }
  tbody.innerHTML = groups.map(groupRowHTML).join('');
}
// A drill-down level's own mini table -- same 8 columns as the top-level grouped table,
// sorted client-side (like the leaf event table) since everything for one level is fetched
// in a single call.
function subGroupTableHTML(rows, path, levelType, sortState){
  const st = sortState || { sort: 'label', dir: 'asc' };
  const sorted = [...rows].sort((a, b) => compareForGroupSort(a, b, st.sort, st.dir));
  const label = LEVEL_LABELS[levelType];
  return `
    <table>
      <thead><tr>
        <th data-sort="label" class="${leafThClass(st, 'label')}" style="text-align:left;">${esc(label)}</th>
        <th data-sort="events" class="${leafThClass(st, 'events')}">Events</th>
        <th data-sort="trucks" class="${leafThClass(st, 'trucks')}">Trucks</th>
        <th data-sort="duration" class="${leafThClass(st, 'duration')}">Avg Duration</th>
        <th data-sort="onsite" class="${leafThClass(st, 'onsite')}">Still On Site</th>
        <th data-sort="unmatched" class="${leafThClass(st, 'unmatched')}">Unmatched</th>
        <th data-sort="first" class="${leafThClass(st, 'first')}">First</th>
        <th data-sort="last" class="${leafThClass(st, 'last')}">Last</th>
      </tr></thead>
      <tbody>${sorted.map(g => subGroupRowHTML(g, [...path, { type: levelType, value: g.key }], levelType)).join('')}</tbody>
    </table>
  `;
}

// ---- Expand: another drill-down level, or (once the path reaches Truck) leaf events ----
function renderNodeInto(wrapEl, cacheKey){
  const node = nodeCache[cacheKey];
  if(!node) return;
  if(node.kind === 'groups'){
    if(!nodeSortState[cacheKey]) nodeSortState[cacheKey] = { sort: 'label', dir: 'asc' };
    let html = subGroupTableHTML(node.rows, node.path, node.levelType, nodeSortState[cacheKey]);
    if(node.truncated){
      html += `<div class="group-detail-note">Showing the first ${node.rows.length.toLocaleString()} of ${node.totalSubGroups.toLocaleString()} ${esc(LEVEL_LABELS[node.levelType].toLowerCase())} groups &mdash; narrow the date range or filters to see the rest.</div>`;
    }
    wrapEl.innerHTML = html;
  } else {
    if(!nodeSortState[cacheKey]) nodeSortState[cacheKey] = { sort: 'in', dir: 'asc' };
    const hideCompany = node.path.some(p => p.type === 'company');
    let html = eventDetailTableHTML(node.data.rows, hideCompany, nodeSortState[cacheKey]);
    if(node.data.truncated){
      html += `<div class="group-detail-note">Showing the first ${node.data.rows.length.toLocaleString()} of ${node.data.totalInGroup.toLocaleString()} events &mdash; narrow the date range or filters to see the rest.</div>`;
    }
    wrapEl.innerHTML = html;
  }
}
// Returns the fetch's promise (resolved once the node is loaded, cached, and rendered)
// so callers -- notably expandRowRecursive() below -- can wait for a level to actually
// be in the DOM before drilling into whatever it contains.
function loadNode(path, wrapEl, cacheKey){
  wrapEl.innerHTML = '<div class="group-detail-loading">Loading&hellip;</div>';
  const hierarchy = fullHierarchy();
  const nextLevelIndex = path.length;
  const baseParams = {
    view: state.view, start: state.start, end: state.end,
    company: state.company, location: state.location, driver: state.driver, truck: state.truck, path: JSON.stringify(path),
  };
  if(nextLevelIndex < hierarchy.length){
    // Still more levels to drill through before reaching individual events.
    const levelType = hierarchy[nextLevelIndex];
    const params = new URLSearchParams({ mode: 'subgroup', levelType, ...baseParams });
    return fetch(API_URL + '?' + params.toString())
      .then(r => r.json())
      .then(data => {
        if(!data.ok){ wrapEl.innerHTML = `<div class="group-detail-note">Couldn't load: ${esc(data.error)}</div>`; return; }
        nodeCache[cacheKey] = { kind: 'groups', path, levelType, rows: data.groups, truncated: data.truncated, totalSubGroups: data.totalSubGroups };
        renderNodeInto(wrapEl, cacheKey);
      })
      .catch(err => { wrapEl.innerHTML = `<div class="group-detail-note">Couldn't load.</div>`; console.error(err); });
  } else {
    // Path already names a Truck (the last level) -- fetch its individual events.
    const params = new URLSearchParams({ mode: 'group_detail', ...baseParams });
    return fetch(API_URL + '?' + params.toString())
      .then(r => r.json())
      .then(data => {
        if(!data.ok){ wrapEl.innerHTML = `<div class="group-detail-note">Couldn't load: ${esc(data.error)}</div>`; return; }
        nodeCache[cacheKey] = { kind: 'events', path, data };
        renderNodeInto(wrapEl, cacheKey);
      })
      .catch(err => { wrapEl.innerHTML = `<div class="group-detail-note">Couldn't load events.</div>`; console.error(err); });
  }
}
// Opens one group-row (idempotent -- does nothing if already open) and returns a
// promise that resolves once its detail content is loaded and rendered. Split out from
// toggleGroupRow() so expandRowRecursive() below can await a level before drilling into
// whatever group-rows that level's own detail table just rendered.
function openGroupRow(row){
  const cacheKey = row.dataset.cacheKey;
  const path = JSON.parse(row.dataset.path);
  const detailRow = document.querySelector(`tr.group-detail-row[data-detail-for="${CSS.escape(cacheKey)}"]`);
  if(!detailRow) return Promise.resolve();
  const alreadyOpen = detailRow.style.display !== 'none';
  if(alreadyOpen) return Promise.resolve();
  detailRow.style.display = 'table-row';
  row.classList.add('expanded');
  const wrapEl = detailRow.querySelector('.group-detail-wrap');
  if(nodeCache[cacheKey]){ renderNodeInto(wrapEl, cacheKey); return Promise.resolve(); }
  return Promise.resolve(loadNode(path, wrapEl, cacheKey));
}
function closeGroupRow(row){
  const cacheKey = row.dataset.cacheKey;
  const detailRow = document.querySelector(`tr.group-detail-row[data-detail-for="${CSS.escape(cacheKey)}"]`);
  if(!detailRow) return;
  detailRow.style.display = 'none';
  row.classList.remove('expanded');
}
function toggleGroupRow(row){
  const cacheKey = row.dataset.cacheKey;
  const detailRow = document.querySelector(`tr.group-detail-row[data-detail-for="${CSS.escape(cacheKey)}"]`);
  if(!detailRow) return;
  const isOpen = detailRow.style.display !== 'none';
  if(isOpen) closeGroupRow(row); else openGroupRow(row);
}
// "+ All" needs to open every level, not just the top one -- Location, then whatever
// Company rows that reveals, then whatever Truck rows THAT reveals, bottoming out once a
// level's detail table holds individual events (which render as plain rows, not
// tr.group-row, so the recursion just stops there naturally). Each row's own children
// only exist in the DOM after its fetch resolves and renderNodeInto() runs, so this has
// to await openGroupRow() one level at a time; sibling rows at the same level still
// expand concurrently via Promise.all.
async function expandRowRecursive(row){
  await openGroupRow(row);
  const cacheKey = row.dataset.cacheKey;
  const detailRow = document.querySelector(`tr.group-detail-row[data-detail-for="${CSS.escape(cacheKey)}"]`);
  if(!detailRow) return;
  const wrapEl = detailRow.querySelector('.group-detail-wrap');
  const childRows = [...wrapEl.querySelectorAll('tr.group-row')];
  await Promise.all(childRows.map(expandRowRecursive));
}
document.getElementById('expandCollapseSeg').addEventListener('click', e => {
  const btn = e.target.closest('button');
  if(!btn) return;
  const expand = btn.dataset.action === 'all';
  document.querySelectorAll('#gateTableBody > tr.group-row').forEach(row => {
    if(expand){
      // Always recurse, even if this top-level row is already open -- openGroupRow() is a
      // no-op when it's already expanded, but expandRowRecursive() still walks into
      // whatever's already rendered underneath to pick up any levels that weren't opened
      // yet (e.g. a prior "+ All" that only got partway, or a row someone opened by hand).
      expandRowRecursive(row);
    } else {
      const cacheKey = row.dataset.cacheKey;
      const detailRow = document.querySelector(`tr.group-detail-row[data-detail-for="${CSS.escape(cacheKey)}"]`);
      if(detailRow && detailRow.style.display !== 'none') closeGroupRow(row);
    }
  });
});

function clearDetailCaches(){
  for(const k in nodeCache) delete nodeCache[k];
  for(const k in nodeSortState) delete nodeSortState[k];
}

function rerenderTableInPlace(){
  renderTableHead();
  if(state.group === 'none'){
    renderFlatTable(lastFlatRows);
    return;
  }
  // Re-opening a node requires its parent to already be back in the DOM, so walk the
  // previously-open cache keys shallowest-first (fewer ">"-separated path segments first).
  const openKeys = [...document.querySelectorAll('#gateTableBody tr.group-detail-row')]
    .filter(tr => tr.style.display !== 'none')
    .map(tr => tr.dataset.detailFor)
    .sort((a, b) => a.split('>').length - b.split('>').length);
  renderGroupTable(lastGroups);
  openKeys.forEach(key => {
    const row = document.querySelector(`#gateTableBody tr.group-row[data-cache-key="${CSS.escape(key)}"]`);
    const detailRow = document.querySelector(`#gateTableBody tr.group-detail-row[data-detail-for="${CSS.escape(key)}"]`);
    if(!row || !detailRow) return;
    detailRow.style.display = 'table-row';
    row.classList.add('expanded');
    const wrapEl = detailRow.querySelector('.group-detail-wrap');
    if(nodeCache[key]) renderNodeInto(wrapEl, key);
  });
}

document.getElementById('gateTableBody').addEventListener('click', e => {
  // A sort click inside any nested drill-down table (sub-group summaries or, at the
  // bottom, individual events) -- re-sorts that one node from its cached data, no refetch.
  const th = e.target.closest('.group-detail-wrap th[data-sort]');
  if(th){
    const detailRow = th.closest('tr.group-detail-row');
    const cacheKey = detailRow.dataset.detailFor;
    const node = nodeCache[cacheKey];
    if(!node) return;
    const st = nodeSortState[cacheKey] || (nodeSortState[cacheKey] = { sort: node.kind === 'events' ? 'in' : 'label', dir: 'asc' });
    if(st.sort === th.dataset.sort){
      st.dir = st.dir === 'asc' ? 'desc' : 'asc';
    } else {
      st.sort = th.dataset.sort;
      st.dir = 'asc';
    }
    renderNodeInto(th.closest('.group-detail-wrap'), cacheKey);
    return;
  }
  const groupRow = e.target.closest('tr.group-row');
  if(groupRow) toggleGroupRow(groupRow);
});

document.getElementById('gateTableHead').addEventListener('click', e => {
  const th = e.target.closest('th');
  if(!th || !th.dataset.sort) return;
  if(state.sort === th.dataset.sort){
    state.dir = state.dir === 'asc' ? 'desc' : 'asc';
  } else {
    state.sort = th.dataset.sort;
    state.dir = 'desc';
  }
  state.page = 1;
  markSortedHeader();
  fetchData();
});

document.getElementById('pagerPrev').addEventListener('click', () => {
  if(state.page > 1){ state.page--; fetchData(); }
});
document.getElementById('pagerNext').addEventListener('click', () => {
  state.page++; fetchData();
});

document.getElementById('groupBySeg').addEventListener('click', e => {
  const btn = e.target.closest('button');
  if(!btn) return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  btn.classList.add('active');
  state.group = btn.dataset.group;
  state.sort = state.group === 'none' ? 'in' : 'label';
  state.dir = state.group === 'none' ? 'desc' : 'asc';
  state.page = 1;
  clearDetailCaches();
  fetchData();
});

// ---- Stat bar ----
function renderStats(stats){
  lastStats = stats;
  const rows = [
    ['Gate Events', stats.eventCount.toLocaleString()],
    ['Unique Companies', stats.uniqueCompanies.toLocaleString()],
    ['Unique Trucks', stats.uniqueTrucks.toLocaleString()],
    ['Avg Duration', fmtMinutes(stats.avgDurationMin).replace(/&mdash;/, '&ndash;')],
    ['Still On Site', stats.stillOnSite.toLocaleString()],
    ['Unmatched', stats.unmatched.toLocaleString()],
  ];
  document.getElementById('statBar').innerHTML = rows.map(([k, v]) => `
    <div class="stat"><div class="k">${k}</div><div class="v">${v}</div></div>
  `).join('');
}

// ---- Filters ----
document.getElementById('dateSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  const preset = e.target.dataset.preset;
  const range = preset === 'yesterday' ? { start: dateStrOffset(1), end: dateStrOffset(1) }
    : preset === 'thisweek' ? thisWeekRange()
    : preset === 'thismonth' ? thisMonthRange()
    : thisYearRange();
  applyDateRange(range.start, range.end);
});

document.getElementById('viewSeg').addEventListener('click', e => {
  const btn = e.target.closest('button');
  if(!btn) return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  btn.classList.add('active');
  state.view = btn.dataset.view;
  // "in"/"out" sort by the field that view guarantees is populated; "both" and "combined"
  // default to sorting by In since that's usually the more complete side.
  if(state.group === 'none'){
    state.sort = state.view === 'out' ? 'out' : 'in';
    state.dir = 'desc';
  }
  state.page = 1;
  clearDetailCaches();
  refreshLookups().then(() => fetchData());
});

function applyDateRange(start, end){
  state.start = start; state.end = end;
  document.getElementById('startDateInput').value = start;
  document.getElementById('endDateInput').value = end;
  state.page = 1;
  clearDetailCaches();
  refreshLookups().then(() => fetchData());
}

function populateCompanySelect(companies, keepValue){
  const sel = document.getElementById('companySelect');
  const valid = companies.includes(keepValue);
  sel.innerHTML = '<option value="ALL">Company: All</option>' +
    companies.map(c => `<option value="${esc(c)}">${esc(c)}</option>`).join('');
  sel.value = valid ? keepValue : 'ALL';
  return sel.value;
}
function populateLocationSelect(locations, keepValue){
  const sel = document.getElementById('locationSelect');
  const valid = locations.includes(keepValue);
  sel.innerHTML = '<option value="ALL">Location: All</option>' +
    locations.map(l => `<option value="${esc(l)}">${esc(l)}</option>`).join('');
  sel.value = valid ? keepValue : 'ALL';
  return sel.value;
}
function populateDriverSelect(drivers, keepValue){
  const sel = document.getElementById('driverSelect');
  const valid = drivers.includes(keepValue);
  sel.innerHTML = '<option value="ALL">Driver: All</option>' +
    drivers.map(d => `<option value="${esc(d)}">${esc(d)}</option>`).join('');
  sel.value = valid ? keepValue : 'ALL';
  return sel.value;
}
function populateTruckSelect(trucks, keepValue){
  const sel = document.getElementById('truckSelect');
  const valid = trucks.includes(keepValue);
  sel.innerHTML = '<option value="ALL">Truck: All</option>' +
    trucks.map(t => `<option value="${esc(t)}">${esc(t)}</option>`).join('');
  sel.value = valid ? keepValue : 'ALL';
  return sel.value;
}
let lookupsSeq = 0;
function refreshLookups(){
  const seq = ++lookupsSeq;
  const params = new URLSearchParams({
    mode: 'lookups', start: state.start, end: state.end, view: state.view,
    company: state.company, location: state.location, driver: state.driver, truck: state.truck,
  });
  return fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(seq !== lookupsSeq || !data.ok) return;
      ALL_COMPANIES = data.companies;
      ALL_LOCATIONS = data.locations;
      state.company = populateCompanySelect(data.companies, state.company);
      state.location = populateLocationSelect(data.locations, state.location);
      ALL_DRIVERS = data.drivers || [];
      state.driver = populateDriverSelect(ALL_DRIVERS, state.driver);
      ALL_TRUCKS = data.trucks || [];
      state.truck = populateTruckSelect(ALL_TRUCKS, state.truck);
    })
    .catch(err => console.error(err));
}

['startDateInput', 'endDateInput'].forEach(id => {
  document.getElementById(id).addEventListener('change', () => {
    const s = document.getElementById('startDateInput').value;
    const en = document.getElementById('endDateInput').value;
    if(!s || !en) return;
    document.getElementById('dateSeg').querySelectorAll('button').forEach(b => b.classList.remove('active'));
    state.start = s; state.end = en; state.page = 1;
    clearDetailCaches();
    refreshLookups().then(() => fetchData());
  });
});

document.getElementById('companySelect').addEventListener('change', e => {
  state.company = e.target.value; state.page = 1;
  clearDetailCaches();
  refreshLookups().then(() => fetchData()); // narrows Location to what this company actually uses
});
document.getElementById('locationSelect').addEventListener('change', e => {
  state.location = e.target.value; state.page = 1;
  clearDetailCaches();
  refreshLookups().then(() => fetchData()); // narrows Company to carriers seen at this location
});
document.getElementById('driverSelect').addEventListener('change', e => {
  state.driver = e.target.value; state.page = 1;
  clearDetailCaches();
  refreshLookups().then(() => fetchData()); // narrows Company and Location to what this driver's trucks used
});
document.getElementById('truckSelect').addEventListener('change', e => {
  state.truck = e.target.value; state.page = 1;
  clearDetailCaches();
  refreshLookups().then(() => fetchData());
});
document.getElementById('resetSelectionsBtn').addEventListener('click', () => {
  state.company = 'ALL'; state.location = 'ALL'; state.driver = 'ALL'; state.truck = 'ALL';
  state.page = 1;
  clearDetailCaches();
  refreshLookups().then(() => fetchData());
});

// ---- Search (company and driver) ----
const searchInput = document.getElementById('assetSearchInput');
const searchResults = document.getElementById('assetSearchResults');
function renderSearchResults(query){
  const q = query.trim().toLowerCase();
  if(!q){ searchResults.classList.remove('open'); return; }
  const hits = [
    ...ALL_COMPANIES.filter(c => c.toLowerCase().includes(q)).slice(0, 10).map(c => ({ type: 'company', value: c, label: c, sub: 'Company' })),
    ...ALL_DRIVERS.filter(d => d.toLowerCase().includes(q)).slice(0, 10).map(d => ({ type: 'driver', value: d, label: d, sub: 'Driver' })),
    ...ALL_TRUCKS.filter(t => t.toLowerCase().includes(q)).slice(0, 10).map(t => ({ type: 'truck', value: t, label: t, sub: 'Truck' })),
  ];
  searchResults.innerHTML = hits.length
    ? hits.map(h => `<div class="asset-result-item" data-type="${h.type}" data-value="${esc(h.value)}"><div class="asset-result-name">${esc(h.label)}</div><div class="asset-result-sub">${h.sub}</div></div>`).join('')
    : '<div class="asset-result-empty">No matches</div>';
  searchResults.classList.add('open');
}
searchInput.addEventListener('input', e => renderSearchResults(e.target.value));
searchInput.addEventListener('focus', e => { if(e.target.value.trim()) renderSearchResults(e.target.value); });
searchResults.addEventListener('click', e => {
  const item = e.target.closest('.asset-result-item');
  if(!item || !item.dataset.value) return;
  if(item.dataset.type === 'truck'){
    state.truck = item.dataset.value;
    document.getElementById('truckSelect').value = item.dataset.value;
  } else if(item.dataset.type === 'driver'){
    state.driver = item.dataset.value;
    document.getElementById('driverSelect').value = item.dataset.value;
  } else {
    state.company = item.dataset.value;
    document.getElementById('companySelect').value = item.dataset.value;
  }
  state.page = 1;
  searchResults.classList.remove('open');
  searchInput.value = '';
  clearDetailCaches();
  refreshLookups().then(() => fetchData());
});
document.addEventListener('click', e => {
  if(!document.getElementById('assetSearch').contains(e.target)) searchResults.classList.remove('open');
});

// ---- Loading feedback ----
let loadingToastTimer = null;
function showLoadingStarted(){
  document.getElementById('tableVeil').classList.add('active');
  clearTimeout(loadingToastTimer);
  loadingToastTimer = setTimeout(() => {
    document.getElementById('loadingToast').classList.add('visible');
  }, 500);
}
function showLoadingFinished(){
  document.getElementById('tableVeil').classList.remove('active');
  clearTimeout(loadingToastTimer);
  document.getElementById('loadingToast').classList.remove('visible');
}

// ---- Fetch + render ----
let fetchSeq = 0;
function fetchData(){
  const seq = ++fetchSeq;
  showLoadingStarted();
  const params = new URLSearchParams({
    start: state.start, end: state.end, company: state.company, location: state.location, driver: state.driver, truck: state.truck,
    view: state.view, group: state.group, sort: state.sort, dir: state.dir, page: state.page,
  });
  fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      showLoadingFinished();
      if(seq !== fetchSeq) return;
      if(!data.ok){ console.error(data.error); return; }
      renderStats(data.stats);
      renderTableHead(data.group);
      if(data.group === 'none'){
        renderFlatTable(data.rows);
        document.getElementById('rowCount').textContent = data.totalRows.toLocaleString();
        document.getElementById('rowCountLabel').textContent = 'Gate Events';
        document.getElementById('pagerLabel').textContent = `Page ${data.page} of ${data.totalPages}`;
        document.getElementById('pagerPrev').disabled = data.page <= 1;
        document.getElementById('pagerNext').disabled = data.page >= data.totalPages;
      } else {
        renderGroupTable(data.groups);
        document.getElementById('rowCount').textContent = data.totalGroups.toLocaleString();
        document.getElementById('rowCountLabel').textContent = GROUP_LABELS[data.group] + ' groups';
        document.getElementById('pagerLabel').textContent = `Page ${data.page} of ${data.totalPages}`;
        document.getElementById('pagerPrev').disabled = data.page <= 1;
        document.getElementById('pagerNext').disabled = data.page >= data.totalPages;
      }
    })
    .catch(err => {
      showLoadingFinished();
      if(seq !== fetchSeq) return;
      console.error(err);
    });
}

renderTableHead();
const defaultDay = dateStrOffset(1);
applyDateRange(defaultDay, defaultDay);
</script>
</body>
</html>
