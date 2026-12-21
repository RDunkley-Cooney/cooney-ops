<?php
/**
 * Telematics Reports - Vehicle Activity map + table.
 *
 * Standalone page (same pattern as the Customer Summary reports) but backed
 * by live queries against dbo.vGPSPosition through api/data.php, rather than
 * a pre-baked export file - GPS ping volume doesn't suit loading everything
 * into the browser at once.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('telematics-gps');

// Dropdown source lists, loaded once on page load. Placeholder/excluded
// vehicles are already filtered out at import time, so no extra WHERE needed.
// Wrapped so a DB hiccup here shows a real message instead of a bare 500 -
// the map/table themselves load their own data separately via api/data.php.
$units = [];
$drivers = [];
$terminals = [];
$dbError = null;
try {
    $pdo = get_pdo();
    $units = $pdo->query("SELECT VehicleNumber FROM dbo.vGPSUnitList ORDER BY SortKey")->fetchAll(PDO::FETCH_COLUMN);
    $drivers = $pdo->query("SELECT DriverIDAlpha, DriverName FROM dbo.vGPSDriverList ORDER BY DriverName")->fetchAll(PDO::FETCH_ASSOC);
    $terminals = $pdo->query("SELECT DISTINCT Terminal FROM dbo.PNetDriverData WHERE Terminal IS NOT NULL AND Terminal <> '' ORDER BY Terminal")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {
    $dbError = safe_err($e);
}
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Telematics Reports - Vehicle Activity</title>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.css" />
<script src="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js"></script>
<script src="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet-heat.js"></script>
<style>
  :root{
    --navy:#12233d; --navy2:#1c3457; --paper:#f6f4ee; --ink:#1b2430; --muted:#6b7686;
    --amber:#e8964a; --amber2:#c9762c; --line:#dedad0; --green:#3f8f5f; --green2:#2c6e46; --red:#c1443f;
  }
  *{box-sizing:border-box;}
  html,body{margin:0;padding:0;height:100%;background:var(--paper);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;color:var(--ink);}
  #app{display:flex;flex-direction:column;height:100vh;}

  /* Same topbar used across Import/Gate Reports (includes/header.php) - a plain div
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
  header .title-block{display:flex; flex-direction:column; gap:2px;}
  header h1{ margin:0; font-size:18px; letter-spacing:.03em; font-weight:600; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  header .sub{font-size:11.5px; color:#c8cfdb; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; letter-spacing:.02em;}

  .controls{
    display:flex; flex-wrap:wrap; align-items:stretch; gap:10px;
    font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
  }
  .control-stack{display:flex; flex-direction:column; justify-content:flex-start; gap:6px;}
  .control-group{
    display:flex; flex-direction:column; align-items:center; gap:5px; padding:6px 10px;
    border:1px solid #33507a; border-radius:8px; background:rgba(28,52,87,.35);
    justify-content:space-between;
  }
  .control-group-label{
    font-size:9px; text-transform:uppercase; letter-spacing:.07em; color:#9aa5bb;
    white-space:nowrap; text-align:center;
  }
  .control-group.mbox{align-items:stretch; gap:5px;}
  .mbox > .control-group-label{text-align:left; font-weight:700;}
  .mbox .mrow{display:flex; align-items:center; justify-content:space-between; gap:12px;}
  .mbox .mrow .control-group-label{min-width:62px; text-align:left;}
  .control-group-row{display:flex; align-items:center; gap:8px; flex-wrap:wrap; justify-content:center;}
  .control-group-row.stacked{flex-direction:column; align-items:stretch; width:100%;}
  .seg{display:flex; border:1px solid #33507a; border-radius:6px; overflow:hidden;}
  .seg button{
    background:var(--navy2); color:#d8dee8; border:none; padding:6px 12px; font-size:11.5px;
    cursor:pointer; letter-spacing:.02em; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; border-right:1px solid #33507a;
  }
  .seg button:last-child{border-right:none;}
  .seg button.active{background:var(--amber); color:#241300; font-weight:700;}
  .seg button:hover:not(.active){background:#243f66;}
  .seg.small button{padding:5px 10px; font-size:10.5px;}
  .month-select{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px;
    padding:6px 10px; font-size:11.5px; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; cursor:pointer; max-width:160px;
  }
  .control-group-row.stacked .month-select{max-width:none; width:100%; min-width:150px;}
  #assetSelectionsGroup .control-group-row.stacked .asset-search-input:focus{width:100%;}
  .controls{align-items:flex-start;}
  .control-group{justify-content:flex-start; gap:4px;}
  .control-stack .control-group{flex:0 0 auto;}
  #assetSelectionsGroup .month-select, #assetSelectionsGroup .asset-search-input{padding:4px 8px;}
  #dateSelectionsGroup .month-select{padding:4px 8px;}
  #dateSelectionsGroup .date-range-box{padding:3px 6px;}
  .month-select:focus{outline:2px solid var(--amber);}
  .date-range-box{
    display:flex; align-items:center; gap:6px; background:var(--navy2); border:1px solid #33507a;
    border-radius:6px; padding:5px 8px;
  }
  .date-input{
    background:#0e1a2e; color:#f2ede1; border:1px solid #33507a; border-radius:5px;
    padding:4px 6px; font-size:11px; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; color-scheme:dark;
  }
  .date-range-sep{color:#9aa5bb; font-size:10.5px;}
  .asset-search{position:relative; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; width:100%;}
  .asset-search-input{
    background:var(--navy2); color:#f2ede1; border:1px solid #33507a; border-radius:6px;
    padding:6px 10px; font-size:11.5px; width:100%; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
  }
  .asset-search-input::placeholder{color:#9aa5bb;}
  .asset-search-input:focus{outline:2px solid var(--amber);}
  .asset-search-results{
    display:none; position:absolute; top:calc(100% + 6px); left:0; z-index:900;
    background:#fff; border:1px solid var(--line); border-radius:8px; box-shadow:0 6px 20px rgba(18,35,61,0.28);
    width:260px; max-height:320px; overflow-y:auto;
  }
  .asset-search-results.open{display:block;}
  .asset-result-item{padding:8px 12px; border-bottom:1px solid var(--line); cursor:pointer; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  .asset-result-item:last-child{border-bottom:none;}
  .asset-result-item:hover{background:#f2f0e8;}
  .asset-result-name{font-weight:700; font-size:12px; color:var(--navy); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  .asset-result-meta{font-size:10.5px; color:var(--muted); margin-top:1px;}
  .asset-result-empty{padding:10px 12px; font-size:11px; color:var(--muted); font-style:italic;}

  #map{flex:1; min-height:0; background:#eae6d9;}

  .stat-bar{display:flex; gap:0; background:#efece2; border-bottom:1px solid var(--line); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; overflow-x:auto;}
  .stat{padding:6.75px 18px; border-right:1px solid var(--line); flex-shrink:0; min-width:110px;}
  .stat .k{font-size:9.5px; text-transform:uppercase; letter-spacing:.07em; color:var(--muted);}
  .stat .v{font-size:16px; font-weight:700; color:var(--navy); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  .body{flex:1; display:flex; min-height:0;}
  .body.view-map .side{display:none;}
  .body.view-map > div:first-child{flex:1 1 100%;}
  .body.view-table > div:first-child{display:none;}
  .body.view-table .side{flex:1 1 100%; max-width:none;}
  .side{
    flex:0 1 auto; min-width:380px; max-width:760px; display:flex; flex-direction:column;
    border-left:1px solid var(--line); background:#fff; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
  }
  .side .side-header{padding:12px 18px 8px; border-bottom:1px solid var(--line); display:flex; justify-content:space-between; align-items:flex-end; gap:10px;}
  .side .side-header .n{font-size:22px; font-weight:700; color:var(--navy); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  .side .side-header .l{font-size:11.5px; color:var(--muted);}
  .table-search{
    padding:8px 14px; border-bottom:1px solid var(--line); display:flex; gap:8px; flex-wrap:wrap;
    align-items:center; position:relative;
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
    padding:8px; min-width:170px;
  }
  .columns-panel.open{display:block;}
  .columns-option{display:flex; align-items:center; gap:7px; padding:4px 2px; font-size:11.5px; cursor:pointer; color:var(--ink);}
  .columns-option:hover{background:#faf8f2;}
  .columns-option input{margin:0;}
  .side .table-wrap{flex:1; overflow:auto;}
  .side table{width:auto; min-width:100%; border-collapse:collapse; font-size:12px;}
  .side th{
    text-align:right; padding:8px 10px; background:#f6f4ee; color:var(--navy); font-size:10px;
    text-transform:uppercase; letter-spacing:.03em; font-weight:700; position:sticky; top:0;
    border-bottom:1px solid var(--line); cursor:pointer; user-select:none; white-space:nowrap;
  }
  .side th:first-child{text-align:left; position:sticky; left:0; z-index:15; background:#f6f4ee; border-right:1px solid var(--line);}
  .side th:hover{background:#efece2;}
  .side th.sorted::after{content:' \25be'; color:var(--amber2);}
  .side th.sorted.asc::after{content:' \25b4';}
  .side td{padding:6px 10px; border-top:1px solid var(--line); text-align:right; white-space:nowrap;}
  .side td:first-child{text-align:left; white-space:normal; position:sticky; left:0; z-index:2; background:#fff; border-right:1px solid var(--line);}
  .side tr{cursor:pointer;}
  .side tr:hover td{background:#faf8f2;}
  .side .empty-state{text-align:center; padding:60px 20px; color:var(--muted); font-size:13px;}
  .group-row td:first-child{display:flex; align-items:center; gap:6px; font-weight:600; color:var(--navy);}
  .group-row .chevron{display:inline-block; width:10px; color:var(--amber2); transition:transform .12s; flex-shrink:0;}
  .group-row.expanded .chevron{transform:rotate(90deg);}
  .group-row.nested td:first-child{font-weight:500; color:var(--ink);}
  .group-detail-row td{padding:0; border-top:none; background:#faf9f5; cursor:default;}
  .group-detail-row:hover td{background:#faf9f5;}
  .group-detail-wrap{padding:2px 10px 10px 10px;}
  .group-detail-wrap table{width:100%; font-size:12px; margin-top:4px;}
  .group-detail-wrap th{position:static; background:#efece2; font-size:10px; cursor:default;}
  .group-detail-wrap th:first-child{position:static;}
  .group-detail-wrap td:first-child{position:static;}
  .group-detail-note{font-size:10.5px; color:var(--muted); padding:4px 2px 0; font-style:italic;}
  .group-detail-loading{font-size:11px; color:var(--muted); padding:6px 2px; font-style:italic;}
  .pager{
    display:flex; align-items:center; justify-content:space-between; gap:10px; padding:8px 14px;
    border-top:1px solid var(--line); font-size:11px; color:var(--muted);
  }
  .pager button{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:5px;
    padding:5px 10px; font-size:11px; cursor:pointer; font-family:inherit;
  }
  .pager button:disabled{opacity:.4; cursor:default;}
  #pingTableBody tr.ev-start td{background:#e2f3e7;}
  #pingTableBody tr.ev-stop td{background:#fbe4e2;}
  #pingTableBody tr.sel td{background:#fbe9d2;}
  .ignition-on{color:var(--green2); font-weight:700;}
  .ignition-off{color:var(--muted);}
  .loading-veil{position:absolute; inset:0; background:rgba(246,244,238,.55); z-index:50; display:none;}
  .loading-veil.active{display:block;}
  .table-wrap-outer{position:relative; flex:1; min-height:0; display:flex;}
  .table-wrap-outer .table-wrap{flex:1;}
  .loading-toast{
    position:fixed; left:50%; bottom:22px; transform:translateX(-50%) translateY(12px);
    background:var(--navy); color:#f2ede1; padding:9px 16px; border-radius:999px;
    border:1px solid var(--amber); box-shadow:0 6px 18px rgba(18,35,61,.35);
    font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; font-size:12px; display:flex; align-items:center; gap:9px;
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
<div style="background:#fdf3e3; border-bottom:2px solid #c9762c; color:#5a3b12; padding:10px 20px; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; font-size:12.5px;">
  Driver/Unit dropdowns couldn't load (database error): <?= h($dbError) ?>
  &mdash; the map and table below will still try to load independently.
</div>
<?php endif; ?>
<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><a href="../">Telematics Reports</a> &rsaquo; GPS Reports</nav>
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
      var KEY = 'telematics-gps-filters-collapsed';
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
          <span class="control-group-label">Asset Selections</span>
          <button id="resetSelectionsBtn" title="Reset Terminal, Driver and Unit back to All" style="background:none; border:none; color:var(--amber); font-size:9px; text-transform:uppercase; letter-spacing:.05em; text-decoration:underline; cursor:pointer; font-family:inherit; padding:0;">Reset</button>
        </div>
        <div class="control-group-row stacked" style="display:grid; grid-template-columns:1fr 1fr; gap:6px; width:400px; max-width:100%;">
          <div id="terminalSelect" class="msel-host"></div>
          <div id="driverSelect" class="msel-host"></div>
          <div id="unitSelect" class="msel-host"></div>
          <div class="asset-search" id="assetSearch">
            <input type="text" id="assetSearchInput" class="asset-search-input" placeholder="Search driver or unit&hellip;" autocomplete="off">
            <div class="asset-search-results" id="assetSearchResults"></div>
          </div>
        </div>
      </div>
      <div class="control-group" id="dateSelectionsGroup">
        <span class="control-group-label">Date Selections</span>
        <div class="control-group-row">
          <select id="dateSelect" class="month-select" style="width:100%; max-width:none;">
            <option value="custom">Custom Range</option>
            <option value="today" selected>Today</option>
            <option value="yesterday">Yesterday</option>
            <option value="thisweek">This Week</option>
            <option value="thismonth">This Month</option>
            <option value="thisyear">This Year</option>
            <option value="lastyear">Last Year</option>
          </select>
        </div>
        <div class="control-group-row">
          <div class="date-range-box">
            <input type="date" id="startDateInput" class="date-input">
            <span class="date-range-sep">to</span>
            <input type="date" id="endDateInput" class="date-input">
          </div>
        </div>
      </div>
      <div class="control-group mbox" id="unitsGroup">
        <span class="control-group-label">Units</span>
        <div class="mrow">
          <span class="control-group-label">Distance</span>
          <div class="seg" id="distanceUnitSeg">
            <button data-unit="mi" class="active">Miles</button>
            <button data-unit="km">Km</button>
          </div>
        </div>
        <div class="mrow">
          <span class="control-group-label">Speed</span>
          <div class="seg" id="speedUnitSeg">
            <button data-unit="mph" class="active">Mph</button>
            <button data-unit="kmh">Km/h</button>
          </div>
        </div>
      </div>
      <div class="control-group mbox" id="showGroup">
        <span class="control-group-label">Show</span>
        <div class="mrow" title="Limit the pings to those inside our yards, as listed on the Yard Check page.">
          <span class="control-group-label">Yards</span>
          <div class="seg" id="yardSeg">
            <button data-yard="" class="active">All</button>
            <button data-yard="in">In Yards</button>
          </div>
        </div>
        <div class="mrow" title="Affects the map and any ping-level rows (All Pings mode, or once you expand a group down to individual pings). Group-summary aggregate numbers (ping count, distance, etc.) always reflect all pings, not just Start/Stop.">
          <span class="control-group-label">Trip Points</span>
          <div class="seg" id="tripPointsSeg">
            <button data-points="all" class="active">All</button>
            <button data-points="startstop">Start/Stop Only</button>
          </div>
        </div>
        <div class="mrow" title="Draws each vehicle's route as a connecting line, in the order it actually drove it. Narrow to a single Unit for the cleanest trail if several vehicles are shown at once.">
          <span class="control-group-label">Trail</span>
          <div class="seg" id="trailSeg">
            <button data-trail="off" class="active">Off</button>
            <button data-trail="on">On</button>
          </div>
        </div>
      </div>
      <div class="control-group mbox" id="mapGroup">
        <span class="control-group-label">Map</span>
        <div class="mrow">
          <span class="control-group-label">Basemap</span>
          <div class="seg" id="basemapSeg">
            <button data-basemap="street" class="active">Map</button>
            <button data-basemap="satellite">Satellite</button>
          </div>
        </div>
        <div class="mrow">
          <span class="control-group-label">View</span>
          <div class="seg" id="viewSeg">
            <button data-view="both" class="active">Both</button>
            <button data-view="map">Map Only</button>
            <button data-view="table">Table Only</button>
          </div>
        </div>
      </div>
    </div>
  </header>
  <div class="stat-bar" id="statBar"></div>
  <div class="body view-both" id="telematicsBody">
    <div style="position:relative; flex:1.4; min-height:0; min-width:0;">
      <div class="loading-veil" id="mapVeil"></div>
      <div id="map" style="position:absolute; inset:0;"></div>
    </div>
    <div class="side" id="telematicsSide">
      <div class="side-header">
        <div>
          <div class="n" id="rowCount">0</div>
          <div class="l" id="rowCountLabel">GPS pings</div>
        </div>
      </div>
      <div class="table-search">
        <div class="seg small" id="expandCollapseSeg">
          <button data-action="all">+ All</button>
          <button data-action="none">- All</button>
        </div>
        <div class="seg small" id="groupBySeg">
          <button data-group="none" class="active">All Pings</button>
          <button data-group="unit">By Unit</button>
          <button data-group="driver">By Driver</button>
          <button data-group="day">By Day</button>
        </div>
        <div class="columns-filter" id="columnsFilter">
          <button class="columns-btn" id="columnsBtn" title="Applies to ping-level rows - All Pings mode, or once you expand a group down to individual pings. It won't change the aggregate columns on a group summary row.">Columns &#9662;</button>
          <div class="columns-panel" id="columnsPanel"></div>
        </div>
      </div>
      <div class="table-wrap-outer">
        <div class="loading-veil" id="tableVeil"></div>
        <div class="table-wrap">
          <table id="pingTable">
            <thead id="pingTableHead"></thead>
            <tbody id="pingTableBody">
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
  </div>
  <div class="loading-toast" id="loadingToast">
    <span class="loading-toast-spinner"></span>
    Loading data&hellip; this range may take a moment
  </div>
</div>
<?php require __DIR__ . '/../_msel.php'; ?>
<script>
const API_URL = 'api/data.php';
let ALL_UNITS = <?= json_encode($units) ?>;
let ALL_DRIVERS = <?= json_encode($drivers) ?>;
const ALL_TERMINALS = <?= json_encode($terminals) ?>;

// Optional ping-level columns the user can show/hide (Columns picker). Time/Unit/Driver
// are always shown as the three "core" identifying columns, in both the flat table and
// any expanded group's detail rows.
const COLUMN_DEFS = [
  { key: 'gpsSpeed', sortKey: 'speed',    label: 'Speed', hiddenByDefault: false },
  { key: 'heading',  sortKey: 'heading',  label: 'Heading', hiddenByDefault: false },
  { key: 'ignition', sortKey: 'ignition', label: 'Ignition', hiddenByDefault: false },
  { key: 'odometer', sortKey: 'odometer', label: 'Odometer', hiddenByDefault: false },
  { key: 'location', sortKey: 'location', label: 'Location', hiddenByDefault: false, left: true },
  { key: 'locSrc', sortKey: 'locsrc', label: 'Place source', hiddenByDefault: false, left: true },
];
const hiddenColumns = new Set(COLUMN_DEFS.filter(c => c.hiddenByDefault).map(c => c.key));

const GROUP_LABELS = { unit: 'Unit', driver: 'Driver', day: 'Day' };

const state = {
  start: null, end: null, preset: 'today',
  unit: 'ALL', driver: 'ALL', terminal: 'ALL',
  distanceUnit: 'mi', speedUnit: 'mph', points: 'all', yard: '', trail: false, group: 'none', sort: 'datetime', dir: 'desc', page: 1,
  view: 'both',
};
let lastStats = null;
let lastFlatRows = [];
let lastGroups = [];
const groupDetailCache = {}; // key -> { rows, truncated, totalInGroup } - ping-level leaves at any nesting depth
const dayUnitsCache = {}; // day -> [{unit, pingCount, ...}] - Unit sub-groups shown under a Day group
const subDaysCache = {}; // "unit:X" or "driver:X" -> [{day, pingCount, ...}] - Day sub-groups shown under a Unit/Driver group

function clearDetailCaches(){
  for(const k in groupDetailCache) delete groupDetailCache[k];
  for(const k in dayUnitsCache) delete dayUnitsCache[k];
  for(const k in subDaysCache) delete subDaysCache[k];
}

// ---- Date helpers (UTC-based, matching the rest of the portal's report pages) ----
function dateStrOffset(daysAgo){   // local (Toronto) date, so Today is right in the evening too
  const d = new Date();
  d.setDate(d.getDate() - daysAgo);
  return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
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
function lastYearRange(){
  const y = parseInt(dateStrOffset(0).slice(0, 4), 10) - 1;
  return { start: y + '-01-01', end: y + '-12-31' };
}
function thisYearRange(){
  const today = new Date();
  const firstOfYear = new Date(Date.UTC(today.getUTCFullYear(), 0, 1));
  return { start: firstOfYear.toISOString().slice(0, 10), end: today.toISOString().slice(0, 10) };
}

// ---- Map setup (same tile providers/fallback pattern as the Customer Summary reports) ----
const map = L.map('map', { zoomControl: false }).setView([44.4, -78.5], 7);
L.control.zoom({ position: 'bottomright' }).addTo(map);
const tileProviders = [
  { url: 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', opts: { subdomains: 'abc', attribution: '&copy; OpenStreetMap contributors', maxZoom: 19 } },
  { url: 'https://{s}.basemaps.cartocdn.com/light_all/{z}/{x}/{y}{r}.png', opts: { subdomains: 'abcd', attribution: '&copy; OpenStreetMap contributors &copy; CARTO', maxZoom: 19 } },
];
let tileLayer = L.tileLayer(tileProviders[0].url, tileProviders[0].opts).addTo(map);
let satelliteLayer = null;
let markerLayer = L.layerGroup().addTo(map);
let breadcrumbLayer = L.layerGroup().addTo(map);
let pageLayer = L.layerGroup().addTo(map);      // the pings on the current page of the flat table (All Pings view), one dot per table row
let pageMarkers = [], selRing = null, lastPageKey = '';
let groupLayer = L.layerGroup().addTo(map);     // the route of the group (driver / unit / day) opened in the table
let focusedKey = null, focusSeq = 0, bulkToggle = false, pageRows = [], focusRing = null;
let arrowLayer = L.layerGroup().addTo(map), focusRoutes = [];
let selLayer = L.layerGroup().addTo(map);   // the ping picked from an opened group's list: a highlighted pin and its popup
// Direction arrows along the opened route: one every ~60 px (so they respace as you zoom), pointing the way the truck drove
function drawArrows(){
  arrowLayer.clearLayers();
  if(focusedKey === null) return;
  focusRoutes.forEach(route => {
    let acc = 0;
    for(let i = 1; i < route.length; i++){
      const p0 = map.latLngToLayerPoint(route[i - 1]), p1 = map.latLngToLayerPoint(route[i]);
      const dx = p1.x - p0.x, dy = p1.y - p0.y, d = Math.hypot(dx, dy);
      acc += d;
      if(acc >= 60 && d >= 4){
        acc = 0;
        const mid = L.latLng((route[i - 1][0] + route[i][0]) / 2, (route[i - 1][1] + route[i][1]) / 2);
        const ang = Math.atan2(dx, -dy) * 180 / Math.PI;
        L.marker(mid, { interactive: false, keyboard: false, icon: L.divIcon({ className: '', iconSize: [14, 14], iconAnchor: [7, 7],
          html: '<div style="width:14px;height:14px;line-height:14px;text-align:center;font-size:13px;color:#12233d;text-shadow:0 0 2px #fff,0 0 3px #fff;transform:rotate(' + ang + 'deg)">&#9650;</div>' }) }).addTo(arrowLayer);
      }
    }
  });
}
map.on('zoomend', drawArrows);
let heatLayer = null;

function setBasemap(mode){
  if(mode === 'satellite'){
    map.removeLayer(tileLayer);
    if(!satelliteLayer){
      satelliteLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
        attribution: 'Tiles &copy; Esri &mdash; Source: Esri, Maxar, Earthstar Geographics, and the GIS User Community',
        maxZoom: 19,
      });
    }
    satelliteLayer.addTo(map);
  } else {
    if(satelliteLayer) map.removeLayer(satelliteLayer);
    tileLayer.addTo(map);
  }
}

function ignitionClass(val){
  const v = (val || '').toString().trim().toLowerCase();
  if(v === 'on' || v === 'y' || v === 'yes' || v === '1') return 'ignition-on';
  return 'ignition-off';
}
function esc(v){
  if(v === null || v === undefined) return '';
  return String(v).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
}
// "Mon, Nov 2 12:19" -- the year only when it isn't the current one
function fmtTime(t){
  if(!t) return '';
  const p = t.replace('T', ' ');
  return formatDayLabel(p.slice(0, 10)) + ' ' + p.slice(11, 16);
}
function fmtTimeOnly(t){
  if(!t) return '';
  const timePart = t.replace('T', ' ').split(' ')[1] || '';
  return timePart.slice(0, 5);
}
function formatDayLabel(dayStr){
  if(!dayStr) return '';
  const d = new Date(dayStr + 'T00:00:00Z');
  if(isNaN(d.getTime())) return dayStr;
  const o = { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' };
  if(d.getUTCFullYear() !== new Date().getFullYear()) o.year = 'numeric';   // year only when it isn't the current year
  return d.toLocaleDateString('en-US', o);
}

let lastMarkersData = [];
let lastHeatData = [];

function groupMarkersByUnit(markers){
  const byUnit = {};
  (markers || []).forEach(m => {
    if(!byUnit[m.unit]) byUnit[m.unit] = { unit: m.unit, points: [] };
    byUnit[m.unit].points.push(m);
  });
  return Object.values(byUnit);
}

function renderMarkers(markers){
  lastMarkersData = markers;
  if(state.view === 'table') return; // map is display:none - Leaflet ops on a hidden/zero-size container can throw
  try {
    markerLayer.clearLayers();
    markers.forEach(m => {
      const isStart = m.eventType === 'Start';
      const isStop = m.eventType === 'Stop';
      const color = isStart ? '#2c6e46' : isStop ? '#a8362f' : '#c9762c';
      const fillColor = isStart ? '#3f8f5f' : isStop ? '#c1443f' : '#e8964a';
      const marker = L.circleMarker([m.lat, m.lng], {
        radius: 7, weight: 2, color, fillColor, fillOpacity: 0.9,
      });
      const eventLine = m.eventType
        ? `<div style="font-size:11.5px; margin:2px 0;"><b>Event:</b> <span style="color:${isStart ? '#2c6e46' : '#a8362f'}; font-weight:700;">${esc(m.eventType)}</span></div>`
        : '';
      marker.bindPopup(`
        <div style="font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;">
          <div style="font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; font-weight:700; font-size:14px; color:#12233d; margin-bottom:4px;">Unit ${esc(m.unit)}</div>
          ${eventLine}
          <div style="font-size:11.5px; margin:2px 0;"><b>Driver:</b> ${esc(m.driver || m.driverId) || '&mdash;'}</div>
          <div style="font-size:11.5px; margin:2px 0;"><b>Speed:</b> ${m.speed != null ? Math.round(speedToDisplay(m.speed)) + ' ' + speedUnitLabel() : '&mdash;'}</div>
          <div style="font-size:11.5px; margin:2px 0;"><b>Ignition:</b> ${esc(m.ignition) || '&mdash;'}</div>
          <div style="font-size:11.5px; margin:2px 0;"><b>${m.eventType ? 'Time' : 'Last update'}:</b> ${esc(fmtTime(m.time)) || '&mdash;'}</div>
          <div style="font-size:11.5px; margin:2px 0;"><b>Location:</b> ${esc(m.location) || '&mdash;'}</div>
        </div>
      `);
      marker.addTo(markerLayer);
    });
  } catch(err){
    // A map-rendering failure should never take the stat bar / table down with it.
    console.error('renderMarkers failed:', err);
  }
}

function renderHeat(points){
  lastHeatData = points;
  if(state.view === 'table') return; // same reasoning as renderMarkers above
  try {
    if(heatLayer) map.removeLayer(heatLayer);
    if(points.length){
      heatLayer = L.heatLayer(points, { radius: 14, blur: 18, maxZoom: 12 }).addTo(map);
    }
  } catch(err){
    console.error('renderHeat failed:', err);
  }
}

let lastBreadcrumbsData = [];
function renderTrail(breadcrumbs){
  lastBreadcrumbsData = breadcrumbs;
  if(state.view === 'table') return; // same reasoning as renderMarkers above
  try {
    breadcrumbLayer.clearLayers();
    if(!state.trail) return;
    breadcrumbs.forEach(b => {
      if(b.points.length < 2) return; // nothing to draw a line between
      const latlngs = b.points.map(p => [p.lat, p.lng]);
      L.polyline(latlngs, {
        color: '#2c5f8a', weight: 3, opacity: 0.65, lineJoin: 'round',
      }).addTo(breadcrumbLayer);
    });
  } catch(err){
    console.error('renderTrail failed:', err);
  }
}

function fitToData(markers, heat, breadcrumbs){
  // Markers alone aren't enough to represent the real extent of the data - in
  // normal (non Start/Stop) mode there's only ONE marker per unit (its latest
  // position), so with a single unit selected the bounds would collapse to a
  // single point and zoom in tight, ignoring how widely its pings actually
  // spread. Fold in the heat sample and any breadcrumb points too.
  const points = [];
  (markers || []).forEach(m => points.push([m.lat, m.lng]));
  (heat || []).forEach(h => points.push([h[0], h[1]]));
  (breadcrumbs || []).forEach(b => (b.points || []).forEach(p => points.push([p.lat, p.lng])));
  if(!points.length) return;
  const bounds = L.latLngBounds(points);
  map.fitBounds(bounds, { padding: [30, 30], maxZoom: 13 });
}

// ---- Stat bar ----
function milesToDisplay(miles){
  return state.distanceUnit === 'km' ? (miles * 1.60934) : miles;
}
function speedToDisplay(mph){
  return state.speedUnit === 'kmh' ? (mph * 1.60934) : mph;
}
function speedUnitLabel(){
  return state.speedUnit === 'kmh' ? 'km/h' : 'mph';
}
function renderStats(stats){
  lastStats = stats;
  const distLabel = state.distanceUnit === 'km' ? 'Km' : 'Miles';
  const rows = [
    ['GPS Pings', stats.totalPings.toLocaleString()],
    ['Active Units', stats.activeUnits.toLocaleString()],
    ['Active Drivers', stats.activeDrivers.toLocaleString()],
    [distLabel, Math.round(milesToDisplay(stats.distanceMiles)).toLocaleString()],
    ['Avg Speed', Math.round(speedToDisplay(stats.avgSpeed) * 10) / 10 + ' ' + speedUnitLabel()],
    ['Max Speed', Math.round(speedToDisplay(stats.maxSpeed)) + ' ' + speedUnitLabel()],
  ];
  document.getElementById('statBar').innerHTML = rows.map(([k, v]) => `
    <div class="stat"><div class="k">${k}</div><div class="v">${v}</div></div>
  `).join('');
}

// ---- Columns picker ----
function renderColumnsPanel(){
  document.getElementById('columnsPanel').innerHTML = COLUMN_DEFS.map(c => `
    <label class="columns-option">
      <input type="checkbox" data-col="${c.key}" ${hiddenColumns.has(c.key) ? '' : 'checked'}>
      ${columnHeaderLabel(c)}
    </label>
  `).join('');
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
  rerenderTableInPlace(); // no refetch - just redraw with the already-loaded data
});
document.addEventListener('click', e => {
  if(!document.getElementById('columnsFilter').contains(e.target)){
    document.getElementById('columnsPanel').classList.remove('open');
  }
});

function visibleColumnDefs(){
  return COLUMN_DEFS.filter(c => !hiddenColumns.has(c.key));
}
function columnHeaderLabel(c){
  if(c.key === 'gpsSpeed' || c.key === 'ecmSpeed') return speedUnitLabel().toUpperCase();
  return c.label;
}
function pingCellValue(r, key){
  if(key === 'ignition') return `<span class="${ignitionClass(r.ignition)}">${esc(r.ignition)}</span>`;
  if(key === 'gpsSpeed' || key === 'ecmSpeed'){
    const v = r[key];
    if(v === null || v === undefined || v === '') return '';
    return Math.round(speedToDisplay(Number(v))).toLocaleString();
  }
  if(key === 'odometer'){
    const v = r[key];
    if(v === null || v === undefined || v === '') return '';
    return Number(v).toLocaleString(undefined, { minimumFractionDigits: 1, maximumFractionDigits: 1 });
  }
  if(key === 'locSrc') return esc({Place: 'Site', Town: 'Nearest town', PNet: 'PeopleNet'}[r[key]] || r[key]);
  return esc(r[key]);
}

// ---- Table: head ----
function renderTableHead(group){
  const g = group ?? state.group;
  const thead = document.getElementById('pingTableHead');
  if(g === 'none'){
    thead.innerHTML = `<tr>
      <th data-sort="datetime" class="sorted">Time</th>
      ${state.points === 'startstop' ? '<th style="text-align:left;">Type</th>' : ''}
      <th data-sort="unit" style="text-align:left;">Unit</th>
      <th data-sort="driver" style="text-align:left;">Driver</th>
      ${visibleColumnDefs().map(c => `<th data-sort="${c.sortKey}" style="${c.left ? 'text-align:left;' : ''}${c.key === 'odometer' ? 'padding-right:28px;' : ''}">${columnHeaderLabel(c)}</th>`).join('')}
    </tr>`;
  } else {
    const label = GROUP_LABELS[g];
    const otherCountLabel = g === 'unit' ? 'Drivers' : 'Units';
    const otherCountSort = g === 'unit' ? 'drivers' : 'units';
    thead.innerHTML = `<tr>
      <th data-sort="label" style="text-align:left;">${label}</th>
      <th data-sort="count">Pings</th>
      <th data-sort="${otherCountSort}">${otherCountLabel}</th>
      <th data-sort="distance">${state.distanceUnit === 'km' ? 'Km' : 'Miles'}</th>
      <th data-sort="avgspeed">Avg Spd (${speedUnitLabel()})</th>
      <th data-sort="maxspeed">Max Spd (${speedUnitLabel()})</th>
      <th data-sort="first">First Ping</th>
      <th data-sort="last">Last Ping</th>
    </tr>`;
  }
  markSortedHeader();
}
function markSortedHeader(){
  const thead = document.getElementById('pingTableHead');
  [...thead.querySelectorAll('th')].forEach(th => {
    th.classList.remove('sorted', 'asc');
    if(th.dataset.sort === state.sort){
      th.classList.add('sorted');
      if(state.dir === 'asc') th.classList.add('asc');
    }
  });
}

// ---- Table: flat ping rows ----
function eventTypeBadge(eventType){
  if(!eventType) return '';
  const style = eventType === 'Start' ? 'color:#2c6e46; font-weight:700;' : 'color:#a8362f; font-weight:700;';
  return `<span style="${style}">${esc(eventType)}</span>`;
}
const pingById = {};
function pingPopupHTML(r){
  return `<div style="font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;">
    <div style="font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; font-weight:700; font-size:14px; color:#12233d; margin-bottom:4px;">Unit ${esc(r.unit)}</div>
    <div style="font-size:11.5px; margin:2px 0;"><b>Driver:</b> ${esc(r.driver || r.driverId) || '&mdash;'}</div>
    <div style="font-size:11.5px; margin:2px 0;"><b>Time:</b> ${esc(fmtTime(r.time)) || '&mdash;'}</div>
    <div style="font-size:11.5px; margin:2px 0;"><b>Speed:</b> ${r.gpsSpeed != null ? Math.round(speedToDisplay(r.gpsSpeed)) + ' ' + speedUnitLabel() : '&mdash;'}</div>
    <div style="font-size:11.5px; margin:2px 0;"><b>Ignition:</b> ${esc(r.ignition) || '&mdash;'}</div>
    <div style="font-size:11.5px; margin:2px 0;"><b>Location:</b> ${esc(r.location) || '&mdash;'}</div></div>`;
}
// ---- Start/Stop colouring and Time Gap for a group's ping list (same rules as the Combined report) ----
const STOP_THRESHOLD_SECONDS = 180;
function ignOn(v){ v = (v || '').toString().trim().toLowerCase(); return v === 'on' || v === 'y' || v === 'yes' || v === '1'; }
function pingMs(p){ const t = new Date(String(p.time).replace(' ', 'T')); return isNaN(t.getTime()) ? 0 : t.getTime(); }
function pingIslands(group){
  const islands = [];
  group.forEach((p, i) => {
    // A silent gap (no pings for 3+ min) with no movement means the unit sat still, whatever the last ping's speed said
    const nx = group[i + 1];
    let sat = false;
    if(nx && (pingMs(nx) - pingMs(p)) / 1000 >= STOP_THRESHOLD_SECONDS){
      const oa = p.odometer, ob = nx.odometer;
      sat = (oa != null && oa !== '' && ob != null && ob !== '') ? Number(oa) === Number(ob)
          : (p.lat != null && nx.lat != null && Math.abs(p.lat - nx.lat) < 0.0005 && Math.abs(p.lng - nx.lng) < 0.0005);
    }
    const moving = ignOn(p.ignition) && Number(p.gpsSpeed) > 0 && !sat;
    const last = islands[islands.length - 1];
    if(last && last.moving === moving) last.pings.push(p); else islands.push({ moving, pings: [p] });
  });
  islands.forEach(isl => { isl.startMs = pingMs(isl.pings[0]); isl.endMs = pingMs(isl.pings[isl.pings.length - 1]); isl.hasIgnOff = isl.pings.some(p => !ignOn(p.ignition)); });
  islands.forEach((isl, i) => {
    if(isl.moving){ isl.qualifies = null; return; }
    const next = islands[i + 1];
    isl.qualifies = isl.hasIgnOff || ((next ? next.startMs : isl.endMs) - isl.startMs) / 1000 >= STOP_THRESHOLD_SECONDS;
  });
  return islands;
}
function pingEventMap(group){
  const ev = new Map(), islands = pingIslands(group);
  islands.forEach((isl, i) => {
    const prev = islands[i - 1];
    if(!isl.moving && isl.qualifies) ev.set(isl.pings[0], 'Stop');
    else if(isl.moving && (!prev || prev.qualifies)) ev.set(isl.pings[0], 'Start');
  });
  if(group.length){ if(!ev.has(group[0])) ev.set(group[0], 'Start'); if(!ev.has(group[group.length - 1])) ev.set(group[group.length - 1], 'Stop'); }
  return ev;
}
// Always in minutes (65 min, not 1h 05m)
function fmtGap(sec){
  if(sec === null || sec === undefined || isNaN(sec)) return '';
  const m = Math.round(Math.max(0, sec) / 60);
  return m < 1 ? '<1 min' : m.toLocaleString() + ' min';
}
function fmtTimeSec(t){ return t ? (t.replace('T', ' ').split(' ')[1] || '').slice(0, 8) : ''; }
// Event (Start/Stop) and gap to the same unit's previous ping, for every row of an opened group's list
function pingListContext(rows){
  const byUnit = {}; rows.forEach(r => { (byUnit[r.unit] = byUnit[r.unit] || []).push(r); });
  const ev = new Map(), gap = new Map(), dur = new Map();
  Object.values(byUnit).forEach(g => {
    g.sort((a, b) => pingMs(a) - pingMs(b));
    pingEventMap(g).forEach((v, k) => ev.set(k, v));
    g.forEach((r, i) => gap.set(r, i ? (pingMs(r) - pingMs(g[i - 1])) / 1000 : null));
    // Duration: on a Start row = time stopped (since previous Stop); on a Stop row = time driven (since previous Start)
    let prevType = null, prevMs = 0;
    g.forEach(r => {
      const e = state.points === 'startstop' ? r.eventType : ev.get(r);
      if(e !== 'Start' && e !== 'Stop') return;
      const ms = pingMs(r);
      if(prevType && prevType !== e) dur.set(r, { label: e === 'Start' ? 'Stopped' : 'Drove', sec: (ms - prevMs) / 1000 });
      prevType = e; prevMs = ms;
    });
  });
  return { ev, gap, dur };
}
// Duration as hours + minutes (e.g. 1 h 25 min)
function fmtDur(sec){
  const m = Math.round(Math.max(0, sec) / 60);
  if(m < 1) return '<1 min';
  return m >= 60 ? Math.floor(m / 60) + ' h ' + (m % 60) + ' min' : m + ' min';
}
function pingRowHTML(r, timeOnly, hideUnit, hideDriver, ctx){
  if(r.id != null) pingById[r.id] = r;
  const evt = ctx ? ctx.ev.get(r) : null;
  const rowBg = ctx && state.points !== 'startstop' ? (evt === 'Start' ? ' class="ev-start"' : evt === 'Stop' ? ' class="ev-stop"' : '') : '';
  return `
    <tr${rowBg} data-lat="${r.lat ?? ''}" data-lng="${r.lng ?? ''}" data-pid="${r.id ?? ''}">
      <td>${timeOnly ? fmtTimeOnly(r.time) : fmtTime(r.time)}</td>
      ${ctx ? `<td style="text-align:right; padding-right:28px; white-space:nowrap;">${ctx.gap.get(r) === null ? '&mdash;' : esc(fmtGap(ctx.gap.get(r)))}</td>` : ''}
      ${ctx ? (d => `<td style="white-space:nowrap; padding-right:20px;">${d ? `<span style="color:${d.label === 'Stopped' ? '#a8362f' : '#2c6e46'}; font-weight:600;">${d.label}</span> ${esc(fmtDur(d.sec))}` : '&mdash;'}</td>`)(ctx.dur.get(r)) : ''}
      ${state.points === 'startstop' ? `<td>${eventTypeBadge(r.eventType)}</td>` : ''}
      ${hideUnit ? '' : `<td>${esc(r.unit)}</td>`}
      ${hideDriver ? '' : `<td>${esc(r.driver || r.driverId)}</td>`}
      ${visibleColumnDefs().map(c => `<td style="${c.left ? 'text-align:left;' : ''}${c.key === 'odometer' ? 'padding-right:28px;' : ''}">${pingCellValue(r, c.key)}</td>`).join('')}
    </tr>
  `;
}
function pingDetailTableHTML(rows, timeOnly, hideUnit, hideDriver){
  return `
    <table>
      <thead><tr>
        <th>Time</th>
        <th style="text-align:right; padding-right:28px;">Time Gap</th>
        <th style="text-align:left; padding-right:20px;">Duration</th>
        ${state.points === 'startstop' ? '<th style="text-align:left;">Type</th>' : ''}
        ${hideUnit ? '' : '<th style="text-align:left;">Unit</th>'}
        ${hideDriver ? '' : '<th style="text-align:left;">Driver</th>'}
        ${visibleColumnDefs().map(c => `<th style="${c.left ? 'text-align:left;' : ''}${c.key === 'odometer' ? 'padding-right:28px;' : ''}">${columnHeaderLabel(c)}</th>`).join('')}
      </tr></thead>
      <tbody>${(ctx => rows.map(r => pingRowHTML(r, timeOnly, hideUnit, hideDriver, ctx)).join(''))(pingListContext(rows))}</tbody>
    </table>
  `;
}
function renderFlatTable(rows){
  lastFlatRows = rows;
  const tbody = document.getElementById('pingTableBody');
  const colCount = 3 + visibleColumnDefs().length + (state.points === 'startstop' ? 1 : 0);
  if(!rows.length){
    tbody.innerHTML = `<tr><td colspan="${colCount}" class="empty-state">No GPS pings match these filters.</td></tr>`;
    return;
  }
  tbody.innerHTML = rows.map(r => pingRowHTML(r, false, false, false)).join(''); // All Pings mode always shows Unit + Driver
  [...tbody.rows].forEach((tr, i) => { tr.dataset.i = i; });
  renderPageDots(rows);
}
// One dot per ping on the current table page, so the map matches the table. Clicking a row (or a dot) highlights it, opens its details and centres the map on it.
function renderPageDots(rows){
  pageLayer.clearLayers(); pageMarkers = []; selRing = null; pageRows = rows;
  if(state.view === 'table') return;
  const pts = [];
  rows.forEach((r, i) => {
    const lat = parseFloat(r.lat), lng = parseFloat(r.lng);
    if(!isFinite(lat) || !isFinite(lng) || !(lat || lng)){ pageMarkers[i] = null; return; }
    const m = L.circleMarker([lat, lng], { radius: 4, weight: 1, color: '#8a4b0f', fillColor: '#e8964a', fillOpacity: 0.9 });
    m.bindPopup(`
      <div style="font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;">
        <div style="font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; font-weight:700; font-size:14px; color:#12233d; margin-bottom:4px;">Unit ${esc(r.unit)}</div>
        <div style="font-size:11.5px; margin:2px 0;"><b>Driver:</b> ${esc(r.driver || r.driverId) || '&mdash;'}</div>
        <div style="font-size:11.5px; margin:2px 0;"><b>Time:</b> ${esc(fmtTime(r.time)) || '&mdash;'}</div>
        <div style="font-size:11.5px; margin:2px 0;"><b>Speed:</b> ${r.gpsSpeed != null ? Math.round(speedToDisplay(r.gpsSpeed)) + ' ' + speedUnitLabel() : '&mdash;'}</div>
        <div style="font-size:11.5px; margin:2px 0;"><b>Ignition:</b> ${esc(r.ignition) || '&mdash;'}</div>
        <div style="font-size:11.5px; margin:2px 0;"><b>Location:</b> ${esc(r.location) || '&mdash;'}</div>
      </div>`);
    m.on('click', () => selectPageRow(i, false));
    m.addTo(pageLayer); pageMarkers[i] = m; pts.push([lat, lng]);
  });
  // Re-centre on the page's pings when the page, sort or filters changed (not on a re-render of the same page)
  const key = [state.page, state.sort, state.dir, state.start, state.end, state.unit, state.driver, state.terminal].join('|');
  if(key !== lastPageKey){ lastPageKey = key; if(pts.length) map.fitBounds(L.latLngBounds(pts).pad(0.2), { maxZoom: 15 }); }
}
// Selecting a ping (table row or dot) shows only that ping's driver on the map -- every ping of theirs in the range, zoomed to fit -- and drops the other drivers' pins and hotspots. Selecting it again goes back to everyone.
function selectPageRow(i, pan){
  const m = pageMarkers[i]; if(!m) return;
  const r = pageRows[i] || {};
  const tr = document.querySelector('#pingTableBody tr[data-i="' + i + '"]');
  const gType = r.driverId ? 'driver' : 'unit', gVal = r.driverId || r.unit, fk = 'ping:' + gType + ':' + gVal;
  const sel = { ll: m.getLatLng(), html: m.getPopup().getContent() };
  const wasSel = !!(tr && tr.classList.contains('sel'));
  document.querySelectorAll('#pingTableBody tr.sel').forEach(t => t.classList.remove('sel'));
  if(wasSel && pan && focusedKey === fk){ clearFocus(); return; }   // clicking the selected row again goes back to everyone
  if(tr){ tr.classList.add('sel'); if(!pan) tr.scrollIntoView({ block: 'nearest' }); }
  if(state.view === 'table') return;
  if(focusedKey === fk){ showFocusSel(sel, true); return; }   // same driver: keep the zoom, just move the highlight
  focusGroup(fk, gType, gVal, '', sel);
}

// ---- Opening a group row in the table shows just that group on the map ----
function clearFocus(){
  focusSeq++; focusedKey = null; groupLayer.clearLayers(); arrowLayer.clearLayers(); selLayer.clearLayers(); focusRoutes = [];
  if(state.view === 'table') return;
  if(typeof lastHeatData !== 'undefined' && lastHeatData) renderHeat(lastHeatData);
  if(typeof lastMarkersData !== 'undefined' && lastMarkersData) renderMarkers(lastMarkersData);
  if(typeof lastBreadcrumbsData !== 'undefined' && lastBreadcrumbsData){ renderTrail(lastBreadcrumbsData); }
  focusRing = null; map.closePopup();
  if(!map.hasLayer(pageLayer)) map.addLayer(pageLayer);
}
function showFocusSel(sel, pan){
  if(focusRing) groupLayer.removeLayer(focusRing);
  focusRing = L.circleMarker(sel.ll, { radius: 11, weight: 3, color: '#c9762c', fillOpacity: 0, interactive: false }).addTo(groupLayer);
  L.popup().setLatLng(sel.ll).setContent(sel.html).openOn(map);
  if(pan) map.panTo(sel.ll);
}
function focusGroup(key, groupType, groupValue, withinDay, sel){
  if(state.view === 'table') return;
  focusedKey = key; const seq = ++focusSeq;
  const p = { mode: 'group_detail', track: '1', groupType, groupValue, start: state.start, end: state.end,
    unit: state.unit, driver: state.driver, terminal: state.terminal, yard: state.yard };
  if(withinDay) p.withinDay = withinDay;
  fetch(API_URL + '?' + new URLSearchParams(p).toString()).then(r => r.json()).then(data => {
    if(seq !== focusSeq || !data.ok) return;
    groupLayer.clearLayers(); selLayer.clearLayers();
    if(heatLayer) map.removeLayer(heatLayer);
    markerLayer.clearLayers(); breadcrumbLayer.clearLayers(); map.removeLayer(pageLayer);
    const byUnit = {}, all = [];
    (data.rows || []).forEach(r => {
      const lat = parseFloat(r.lat), lng = parseFloat(r.lng);
      if(!isFinite(lat) || !isFinite(lng)) return;
      (byUnit[r.unit] = byUnit[r.unit] || []).push({ r, ll: [lat, lng] }); all.push([lat, lng]);
    });
    const popup = r => `<div style="font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;">
      <div style="font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; font-weight:700; font-size:14px; color:#12233d; margin-bottom:4px;">Unit ${esc(r.unit)}</div>
      <div style="font-size:11.5px; margin:2px 0;"><b>Driver:</b> ${esc(r.driver || r.driverId) || '&mdash;'}</div>
      <div style="font-size:11.5px; margin:2px 0;"><b>Time:</b> ${esc(fmtTime(r.time)) || '&mdash;'}</div>
      <div style="font-size:11.5px; margin:2px 0;"><b>Speed:</b> ${r.gpsSpeed != null ? Math.round(speedToDisplay(r.gpsSpeed)) + ' ' + speedUnitLabel() : '&mdash;'}</div>
      <div style="font-size:11.5px; margin:2px 0;"><b>Location:</b> ${esc(r.location) || '&mdash;'}</div></div>`;
    try { Object.values(byUnit).forEach(pts => {
      L.polyline(pts.map(x => x.ll), { color: '#2c5f8a', weight: 3, opacity: 0.8 }).addTo(groupLayer);
      pts.forEach(x => L.circleMarker(x.ll, { radius: 3, weight: 1, color: '#12233d', fillColor: '#2c5f8a', fillOpacity: 0.9 }).bindPopup(popup(x.r)).addTo(groupLayer));
      const a = pts[0], z = pts[pts.length - 1];
      L.circleMarker(a.ll, { radius: 7, weight: 2, color: '#2c6e46', fillColor: '#3f8f5f', fillOpacity: 0.95 }).bindPopup(popup(a.r)).addTo(groupLayer);
      if(pts.length > 1) L.circleMarker(z.ll, { radius: 7, weight: 2, color: '#a8362f', fillColor: '#c1443f', fillOpacity: 0.95 }).bindPopup(popup(z.r)).addTo(groupLayer);
    }); } catch(err){ console.error('focusGroup draw failed:', err); }
    map.closePopup();
    map.invalidateSize();
    if(all.length) map.fitBounds(L.latLngBounds(all).pad(0.15), { maxZoom: 15, animate: false });
    focusRoutes = Object.values(byUnit).map(pts => pts.map(x => x.ll));
    drawArrows();
    if(sel) showFocusSel(sel, false);
  }).catch(err => console.error('focusGroup failed:', err));
}

// ---- Table: grouped summary rows ----
function groupRowHTML(g){
  const otherCount = state.group === 'unit' ? g.driverCount : g.unitCount;
  const displayLabel = state.group === 'day' ? formatDayLabel(g.label) : g.label;
  const fmtFirstLast = state.group === 'day' ? fmtTimeOnly : fmtTime;
  return `
    <tr class="group-row" data-key="${esc(g.key)}">
      <td><span class="chevron">&#9656;</span>${esc(displayLabel)}</td>
      <td>${g.pingCount.toLocaleString()}</td>
      <td>${otherCount}</td>
      <td>${Math.round(milesToDisplay(g.distanceMiles)).toLocaleString()}</td>
      <td>${Math.round(speedToDisplay(g.avgSpeed) * 10) / 10} ${speedUnitLabel()}</td>
      <td>${Math.round(speedToDisplay(g.maxSpeed))} ${speedUnitLabel()}</td>
      <td>${fmtFirstLast(g.firstPing)}</td>
      <td>${fmtFirstLast(g.lastPing)}</td>
    </tr>
    <tr class="group-detail-row" data-detail-for="${esc(g.key)}" style="display:none;">
      <td colspan="8"><div class="group-detail-wrap"></div></td>
    </tr>
  `;
}
function renderGroupTable(groups){
  lastGroups = groups;
  const tbody = document.getElementById('pingTableBody');
  if(!groups.length){
    tbody.innerHTML = `<tr><td colspan="8" class="empty-state">No GPS pings match these filters.</td></tr>`;
    return;
  }
  tbody.innerHTML = groups.map(groupRowHTML).join('');
}

// ---- Table: nested Unit sub-groups, shown when a Day group is expanded ----
function dayUnitRowHTML(day, u){
  const nestedKey = 'day:' + day + '__' + u.unit;
  return `
    <tr class="group-row nested" data-key="${esc(nestedKey)}" data-leaf-group-type="unit" data-leaf-group-value="${esc(u.unit)}" data-leaf-within-day="${esc(day)}">
      <td><span class="chevron">&#9656;</span>${esc(u.unit)}</td>
      <td>${u.pingCount.toLocaleString()}</td>
      <td>${u.driverCount}</td>
      <td>${Math.round(milesToDisplay(u.distanceMiles)).toLocaleString()}</td>
      <td>${Math.round(speedToDisplay(u.avgSpeed) * 10) / 10} ${speedUnitLabel()}</td>
      <td>${Math.round(speedToDisplay(u.maxSpeed))} ${speedUnitLabel()}</td>
      <td>${fmtTimeOnly(u.firstPing)}</td>
      <td>${fmtTimeOnly(u.lastPing)}</td>
    </tr>
    <tr class="group-detail-row" data-detail-for="${esc(nestedKey)}" style="display:none;">
      <td colspan="8"><div class="group-detail-wrap"></div></td>
    </tr>
  `;
}
function dayUnitsTableHTML(day, units){
  if(!units.length) return '<div class="group-detail-note">No units recorded for this day.</div>';
  return `
    <table>
      <thead><tr>
        <th style="text-align:left;">Unit</th><th>Pings</th><th>Drivers</th>
        <th>${state.distanceUnit === 'km' ? 'Km' : 'Miles'}</th>
        <th>Avg Spd (${speedUnitLabel()})</th><th>Max Spd (${speedUnitLabel()})</th><th>First Ping</th><th>Last Ping</th>
      </tr></thead>
      <tbody>${units.map(u => dayUnitRowHTML(day, u)).join('')}</tbody>
    </table>
  `;
}
function renderDayUnitsInto(wrapEl, day, units){
  wrapEl.innerHTML = dayUnitsTableHTML(day, units);
}
function loadDayUnits(day, wrapEl){
  wrapEl.innerHTML = '<div class="group-detail-loading">Loading units&hellip;</div>';
  const params = new URLSearchParams({ mode: 'day_units', day, unit: state.unit, driver: state.driver, terminal: state.terminal, yard: state.yard });
  fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(!data.ok){ wrapEl.innerHTML = `<div class="group-detail-note">Couldn't load: ${esc(data.error)}</div>`; return; }
      dayUnitsCache[day] = data.units;
      renderDayUnitsInto(wrapEl, day, data.units);
    })
    .catch(err => { wrapEl.innerHTML = `<div class="group-detail-note">Couldn't load units.</div>`; console.error(err); });
}

// ---- Table: nested Day sub-groups, shown when a Unit or Driver group is expanded ----
function subDayRowHTML(parentType, parentValue, d){
  const nestedKey = parentType + ':' + parentValue + '__' + d.day;
  const otherCount = parentType === 'unit' ? d.driverCount : d.unitCount;
  return `
    <tr class="group-row nested" data-key="${esc(nestedKey)}" data-leaf-group-type="${parentType}" data-leaf-group-value="${esc(parentValue)}" data-leaf-within-day="${esc(d.day)}">
      <td><span class="chevron">&#9656;</span>${esc(formatDayLabel(d.day))}</td>
      <td>${d.pingCount.toLocaleString()}</td>
      <td>${otherCount}</td>
      <td>${Math.round(milesToDisplay(d.distanceMiles)).toLocaleString()}</td>
      <td>${Math.round(speedToDisplay(d.avgSpeed) * 10) / 10} ${speedUnitLabel()}</td>
      <td>${Math.round(speedToDisplay(d.maxSpeed))} ${speedUnitLabel()}</td>
      <td>${fmtTimeOnly(d.firstPing)}</td>
      <td>${fmtTimeOnly(d.lastPing)}</td>
    </tr>
    <tr class="group-detail-row" data-detail-for="${esc(nestedKey)}" style="display:none;">
      <td colspan="8"><div class="group-detail-wrap"></div></td>
    </tr>
  `;
}
function subDaysTableHTML(parentType, parentValue, days){
  if(!days.length) return '<div class="group-detail-note">No days recorded.</div>';
  const otherLabel = parentType === 'unit' ? 'Drivers' : 'Units';
  return `
    <table>
      <thead><tr>
        <th style="text-align:left;">Day</th><th>Pings</th><th>${otherLabel}</th>
        <th>${state.distanceUnit === 'km' ? 'Km' : 'Miles'}</th>
        <th>Avg Spd (${speedUnitLabel()})</th><th>Max Spd (${speedUnitLabel()})</th><th>First Ping</th><th>Last Ping</th>
      </tr></thead>
      <tbody>${days.map(d => subDayRowHTML(parentType, parentValue, d)).join('')}</tbody>
    </table>
  `;
}
function renderSubDaysInto(wrapEl, parentType, parentValue, days){
  wrapEl.innerHTML = subDaysTableHTML(parentType, parentValue, days);
}
function loadSubDays(parentType, parentValue, wrapEl){
  wrapEl.innerHTML = '<div class="group-detail-loading">Loading days&hellip;</div>';
  const params = new URLSearchParams({
    mode: 'sub_days', parentType, parentValue,
    start: state.start, end: state.end, unit: state.unit, driver: state.driver, terminal: state.terminal, yard: state.yard,
  });
  fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(!data.ok){ wrapEl.innerHTML = `<div class="group-detail-note">Couldn't load: ${esc(data.error)}</div>`; return; }
      subDaysCache[parentType + ':' + parentValue] = data.days;
      renderSubDaysInto(wrapEl, parentType, parentValue, data.days);
    })
    .catch(err => { wrapEl.innerHTML = `<div class="group-detail-note">Couldn't load days.</div>`; console.error(err); });
}

// ---- Table: the ping-level detail shown at the bottom of any expand chain ----
function renderPingDetailInto(wrapEl, data){
  let html = pingDetailTableHTML(data.rows, data.timeOnly, data.hideUnit, data.hideDriver);
  if(data.truncated){
    html += `<div class="group-detail-note">Showing the first ${data.rows.length.toLocaleString()} of ${data.totalInGroup.toLocaleString()} pings &mdash; narrow the date range or filters to see the rest.</div>`;
  }
  wrapEl.innerHTML = html;
}
function loadPingDetail(groupType, groupValue, wrapEl, extra, cacheKey){
  wrapEl.innerHTML = '<div class="group-detail-loading">Loading pings&hellip;</div>';
  // withinDay means the date is already fixed by the row you drilled into (either
  // Day > Unit or Unit/Driver > Day both land here), so no need to repeat it.
  const timeOnly = !!(extra && extra.withinDay);
  // Whichever dimension you drilled into is constant across every row here, so
  // there's no need to repeat it on each line.
  const hideUnit = groupType === 'unit';
  const hideDriver = groupType === 'driver';
  const paramsObj = Object.assign({
    mode: 'group_detail', groupType, groupValue,
    start: state.start, end: state.end, unit: state.unit, driver: state.driver, terminal: state.terminal, yard: state.yard,
    points: state.points,
  }, extra || {});
  fetch(API_URL + '?' + new URLSearchParams(paramsObj).toString())
    .then(r => r.json())
    .then(data => {
      if(!data.ok){ wrapEl.innerHTML = `<div class="group-detail-note">Couldn't load: ${esc(data.error)}</div>`; return; }
      data.timeOnly = timeOnly;
      data.hideUnit = hideUnit;
      data.hideDriver = hideDriver;
      groupDetailCache[cacheKey] = data;
      renderPingDetailInto(wrapEl, data);
    })
    .catch(err => { wrapEl.innerHTML = `<div class="group-detail-note">Couldn't load pings.</div>`; console.error(err); });
}

// ---- Expand/collapse: routes to the right loader depending on nesting level ----
function toggleGroupRow(row){
  const key = row.dataset.key;
  const detailRow = document.querySelector(`.group-detail-row[data-detail-for="${CSS.escape(key)}"]`);
  if(!detailRow) return;
  const opening = detailRow.style.display === 'none';
  detailRow.style.display = opening ? 'table-row' : 'none';
  row.classList.toggle('expanded', opening);
  if(!opening){ if(focusedKey === key && !bulkToggle) clearFocus(); return; }
  if(bulkToggle){ /* + All: no single group to show on the map */ }
  else if(row.dataset.leafGroupType) focusGroup(key, row.dataset.leafGroupType, row.dataset.leafGroupValue, row.dataset.leafWithinDay);
  else if(state.group !== 'none') focusGroup(key, state.group, key, '');

  const wrapEl = detailRow.querySelector('.group-detail-wrap');
  if(row.dataset.leafGroupType){
    // Level 2: this row already points straight at a ping-level leaf, regardless
    // of which order got us here (Day > Unit, Unit > Day, or Driver > Day).
    const gt = row.dataset.leafGroupType, gv = row.dataset.leafGroupValue, wd = row.dataset.leafWithinDay;
    if(groupDetailCache[key]) renderPingDetailInto(wrapEl, groupDetailCache[key]);
    else loadPingDetail(gt, gv, wrapEl, wd ? { withinDay: wd } : {}, key);
  } else if(state.group === 'day'){
    // Level 1 under By Day: show Unit sub-groups for this day, not raw pings.
    if(dayUnitsCache[key]) renderDayUnitsInto(wrapEl, key, dayUnitsCache[key]);
    else loadDayUnits(key, wrapEl);
  } else if(state.group === 'unit' || state.group === 'driver'){
    // Level 1 under By Unit / By Driver: show Day sub-groups, then the pings of the day.
    const cacheKey = state.group + ':' + key;
    if(subDaysCache[cacheKey]) renderSubDaysInto(wrapEl, state.group, key, subDaysCache[cacheKey]);
    else loadSubDays(state.group, key, wrapEl);
  }}

document.getElementById('expandCollapseSeg').addEventListener('click', e => {
  const btn = e.target.closest('button');
  if(!btn) return;
  const expand = btn.dataset.action === 'all';
  // Only the top-level rows - deliberately not cascading into any already-opened
  // nested sub-rows, so "+ All" can't accidentally fire off a fetch per
  // day per unit (or vice versa) all at once.
  document.querySelectorAll('#pingTableBody > tr.group-row').forEach(row => {
    const key = row.dataset.key;
    const detailRow = document.querySelector(`.group-detail-row[data-detail-for="${CSS.escape(key)}"]`);
    if(!detailRow) return;
    const alreadyOpen = detailRow.style.display !== 'none';
    bulkToggle = true;
    if(expand && !alreadyOpen) toggleGroupRow(row);
    if(!expand && alreadyOpen) toggleGroupRow(row);
    bulkToggle = false;
  });
  if(!expand) clearFocus();
});

// ---- Re-render currently-loaded data without refetching (used by the Columns picker) ----
function rerenderTableInPlace(){
  renderTableHead();
  if(state.group === 'none'){
    renderFlatTable(lastFlatRows);
    return;
  }
  // Remember which top-level groups were expanded, since rebuilding the table
  // always starts every row collapsed - then restore them from cache (no need
  // to refetch; a Columns change doesn't affect the underlying data).
  const openKeys = [...document.querySelectorAll('#pingTableBody > tr.group-detail-row')]
    .filter(tr => tr.style.display !== 'none')
    .map(tr => tr.dataset.detailFor);

  renderGroupTable(lastGroups);

  openKeys.forEach(key => {
    const row = document.querySelector(`#pingTableBody > tr.group-row[data-key="${CSS.escape(key)}"]`);
    const detailRow = document.querySelector(`#pingTableBody > tr.group-detail-row[data-detail-for="${CSS.escape(key)}"]`);
    if(!row || !detailRow) return;
    detailRow.style.display = 'table-row';
    row.classList.add('expanded');
    const wrapEl = detailRow.querySelector('.group-detail-wrap');
    if(state.group === 'day' && dayUnitsCache[key]) renderDayUnitsInto(wrapEl, key, dayUnitsCache[key]);
    else if((state.group === 'unit' || state.group === 'driver') && subDaysCache[state.group + ':' + key]){
      renderSubDaysInto(wrapEl, state.group, key, subDaysCache[state.group + ':' + key]);
    }
  });
}

document.getElementById('pingTableBody').addEventListener('click', e => {
  const groupRow = e.target.closest('tr.group-row');
  if(groupRow){ toggleGroupRow(groupRow); return; }
  const row = e.target.closest('tr');
  if(row && row.dataset.i !== undefined && pageMarkers[+row.dataset.i]){ selectPageRow(+row.dataset.i, true); return; }
  if(!row || row.classList.contains('group-detail-row') || !row.dataset.lat) return;
  const lat = parseFloat(row.dataset.lat), lng = parseFloat(row.dataset.lng);
  if(!isFinite(lat) || !isFinite(lng)) return;
  // A ping in an opened group's list: highlight the row, highlight its pin on the map and open the pin's popup
  document.querySelectorAll('#pingTableBody tr.sel').forEach(t => t.classList.remove('sel'));
  row.classList.add('sel');
  if(state.view === 'table') return;
  const r = pingById[row.dataset.pid] || { lat, lng };
  selLayer.clearLayers();
  L.circleMarker([lat, lng], { radius: 11, weight: 3, color: '#c9762c', fillOpacity: 0, interactive: false }).addTo(selLayer);
  L.circleMarker([lat, lng], { radius: 6, weight: 2, color: '#8a4b0f', fillColor: '#f5b042', fillOpacity: 1, interactive: false }).addTo(selLayer);
  map.setView([lat, lng], Math.max(map.getZoom(), 13));
  L.popup({ offset: [0, -6] }).setLatLng([lat, lng]).setContent(pingPopupHTML(r)).openOn(map);
});

document.getElementById('pingTableHead').addEventListener('click', e => {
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

// ---- Group By ----
document.getElementById('groupBySeg').addEventListener('click', e => {
  const btn = e.target.closest('button');
  if(!btn) return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  btn.classList.add('active');
  state.group = btn.dataset.group;
  state.sort = state.group === 'none' ? 'datetime' : 'label';
  state.dir = state.group === 'none' ? 'desc' : 'asc';
  state.page = 1;
  clearDetailCaches();
  fetchData(true);
});

// ---- Date / Asset filters ----
document.getElementById('dateSelect').addEventListener('change', e => {
  const preset = e.target.value;
  state.preset = preset;
  if(preset === 'custom') return; // picked only via the date inputs below; nothing to apply here
  const range = preset === 'today' ? { start: dateStrOffset(0), end: dateStrOffset(0) }
    : preset === 'yesterday' ? { start: dateStrOffset(1), end: dateStrOffset(1) }
    : preset === 'thisweek' ? thisWeekRange()
    : preset === 'thismonth' ? thisMonthRange()
    : preset === 'lastyear' ? lastYearRange()
    : thisYearRange();
  applyDateRange(range.start, range.end);
});

function applyDateRange(start, end, shouldFit){
  state.start = start; state.end = end;
  document.getElementById('startDateInput').value = start;
  document.getElementById('endDateInput').value = end;
  state.page = 1;
  clearDetailCaches();
  // Refresh the Driver/Unit dropdowns for this range first (resetting the
  // selection to All if it no longer exists in-range), THEN fetch the main
  // data - so the main request always uses a selection that's actually valid
  // for the range it's about to query.
  refreshLookups().then(() => fetchData(shouldFit !== false));
}

function populateUnitSelect(units, keepValue){
  TMS.setOptions('unitSelect', TMS.plainOpts(units), TMS.arr(keepValue));
  return TMS.val('unitSelect');
}
function populateDriverSelect(drivers, keepValue){
  TMS.setOptions('driverSelect', TMS.driverOpts(drivers), TMS.arr(keepValue));
  return TMS.val('driverSelect');
}
// Tick lists, Terminal first then Driver then Unit; the page refreshes when a list is closed after a change
function assetChanged(){
  state.terminal = TMS.val('terminalSelect'); state.driver = TMS.val('driverSelect'); state.unit = TMS.val('unitSelect');
  state.page = 1;
  clearDetailCaches();
  refreshLookups().then(() => fetchData(true)); // narrows the other lists, and zooms the map to the selection
}
TMS.init('terminalSelect', 'Terminal', assetChanged);
TMS.init('driverSelect', 'Driver', assetChanged);
TMS.init('unitSelect', 'Unit', assetChanged);
TMS.setOptions('terminalSelect', TMS.plainOpts(ALL_TERMINALS));
populateDriverSelect(ALL_DRIVERS, 'ALL');
populateUnitSelect(ALL_UNITS, 'ALL');

let lookupsSeq = 0;
function refreshLookups(){
  const seq = ++lookupsSeq;
  const params = new URLSearchParams({
    mode: 'lookups', start: state.start, end: state.end, unit: state.unit, driver: state.driver, terminal: state.terminal,
  });
  return fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(seq !== lookupsSeq || !data.ok) return; // superseded by a newer change
      ALL_UNITS = data.units;
      ALL_DRIVERS = data.drivers;
      state.unit = populateUnitSelect(data.units, state.unit);
      state.driver = populateDriverSelect(data.drivers, state.driver);
    })
    .catch(err => console.error(err));
}

['startDateInput', 'endDateInput'].forEach(id => {
  document.getElementById(id).addEventListener('change', () => {
    const s = document.getElementById('startDateInput').value;
    const en = document.getElementById('endDateInput').value;
    if(!s || !en) return;
    document.getElementById('dateSelect').value = 'custom'; state.preset = 'custom';
    state.start = s; state.end = en; state.page = 1;
    clearDetailCaches();
    refreshLookups().then(() => fetchData(true));
  });
});

document.getElementById('resetSelectionsBtn').addEventListener('click', () => {
  state.driver = 'ALL'; state.unit = 'ALL'; state.terminal = 'ALL';
  TMS.set('terminalSelect', []); TMS.set('driverSelect', []); TMS.set('unitSelect', []);
  state.page = 1;
  clearDetailCaches();
  refreshLookups().then(() => fetchData(true)); // zoom back out to fit everything again
});

document.getElementById('distanceUnitSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.distanceUnit = e.target.dataset.unit;
  if(lastStats) renderStats(lastStats); // client-side conversion, no refetch needed
  if(state.group !== 'none') rerenderTableInPlace(); // group rows show a distance column too
});

document.getElementById('speedUnitSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.speedUnit = e.target.dataset.unit;
  if(lastStats) renderStats(lastStats); // client-side conversion, no refetch needed
  renderMarkers(lastMarkersData); // popups show speed too
  rerenderTableInPlace(); // GPS/ECM Spd show in flat mode too, not just grouped rows
});

document.getElementById('tripPointsSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.points = e.target.dataset.points;
  state.page = 1;
  // Unlike Distance/Speed this changes what the server actually returns (a
  // different set of rows/markers entirely), so it needs a real refetch, and
  // any cached expand-panel data is now for the wrong point-set.
  clearDetailCaches();
  fetchData(true);
});

document.getElementById('basemapSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  setBasemap(e.target.dataset.basemap);
});

document.getElementById('trailSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.trail = e.target.dataset.trail === 'on';
  // Server-computed (per-vehicle sampled trail), so this needs a real fetch,
  // same as Trip Points - not something that can be re-derived client-side.
  fetchData(true);
});

document.getElementById('yardSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.yard = e.target.dataset.yard || '';
  state.page = 1;
  clearDetailCaches();
  fetchData(true);
});

document.getElementById('viewSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.view = e.target.dataset.view;
  const body = document.getElementById('telematicsBody');
  body.classList.remove('view-both', 'view-map', 'view-table');
  body.classList.add('view-' + e.target.dataset.view);
  if(state.view !== 'table'){
    // The map was possibly hidden (zero-size) while data arrived, so markers/heat
    // were skipped at the time - repaint them now that it has real dimensions again.
    setTimeout(() => {
      map.invalidateSize();
      renderMarkers(lastMarkersData);
      renderHeat(lastHeatData);
      renderTrail(lastBreadcrumbsData);
      if(state.group === 'none') renderPageDots(lastFlatRows);
    }, 60);
  }
});

// ---- Search (driver name or unit number) ----
const searchInput = document.getElementById('assetSearchInput');
const searchResults = document.getElementById('assetSearchResults');
function renderSearchResults(query){
  const q = query.trim().toLowerCase();
  if(!q){ searchResults.classList.remove('open'); return; }
  const unitHits = ALL_UNITS.filter(u => u.toLowerCase().includes(q)).slice(0, 8)
    .map(u => ({ type: 'unit', value: u, label: 'Unit ' + u, meta: 'Vehicle' }));
  const driverHits = ALL_DRIVERS.filter(d => (d.DriverName || '').toLowerCase().includes(q) || (d.DriverIDAlpha || '').toLowerCase().includes(q))
    .slice(0, 8)
    .map(d => ({ type: 'driver', value: d.DriverIDAlpha, label: TMS.driverLabel(d.DriverName, d.DriverIDAlpha), meta: 'Driver' }));
  const hits = [...unitHits, ...driverHits];
  searchResults.innerHTML = hits.length
    ? hits.map(h => `<div class="asset-result-item" data-type="${h.type}" data-value="${esc(h.value)}"><div class="asset-result-name">${esc(h.label)}</div><div class="asset-result-meta">${h.meta}</div></div>`).join('')
    : '<div class="asset-result-empty">No matches</div>';
  searchResults.classList.add('open');
}
searchInput.addEventListener('input', e => renderSearchResults(e.target.value));
searchInput.addEventListener('focus', e => { if(e.target.value.trim()) renderSearchResults(e.target.value); });
searchResults.addEventListener('click', e => {
  const item = e.target.closest('.asset-result-item');
  if(!item || !item.dataset.value) return;
  if(item.dataset.type === 'unit'){
    state.unit = item.dataset.value; TMS.set('unitSelect', [state.unit]);
  } else {
    state.driver = item.dataset.value; TMS.set('driverSelect', [state.driver]);
  }
  state.page = 1;
  searchResults.classList.remove('open');
  searchInput.value = '';
  clearDetailCaches();
  refreshLookups().then(() => fetchData(true));
});
document.addEventListener('click', e => {
  if(!document.getElementById('assetSearch').contains(e.target)) searchResults.classList.remove('open');
});

// ---- Fetch + render ----
let fetchSeq = 0;
// ---- Loading feedback: veils over the map/table, plus a toast that only
// appears once a request has been running long enough to actually matter
// (Start/Stop mode and wide date ranges can take a few seconds) ----
let loadingToastTimer = null;
function showLoadingStarted(){
  document.getElementById('mapVeil').classList.add('active');
  document.getElementById('tableVeil').classList.add('active');
  clearTimeout(loadingToastTimer);
  loadingToastTimer = setTimeout(() => {
    document.getElementById('loadingToast').classList.add('visible');
  }, 500);
}
function showLoadingFinished(){
  document.getElementById('mapVeil').classList.remove('active');
  document.getElementById('tableVeil').classList.remove('active');
  clearTimeout(loadingToastTimer);
  document.getElementById('loadingToast').classList.remove('visible');
}

function fetchData(panToResult){
  const seq = ++fetchSeq; // this request's ticket number
  showLoadingStarted();
  const params = new URLSearchParams({
    start: state.start, end: state.end, unit: state.unit, driver: state.driver, terminal: state.terminal, yard: state.yard,
    group: state.group, sort: state.sort, dir: state.dir, page: state.page,
    points: state.points, breadcrumbs: state.trail ? '1' : '0',
  });
  fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      showLoadingFinished(); // always clear, even for a discarded response,
      // so the indicators don't get stuck up if a newer request is still in flight.
      if(seq !== fetchSeq){
        // A newer request has been issued since this one went out - it either already
        // rendered, or will shortly. Rendering this older response now would overwrite
        // that with stale data (this was the bug: the stat bar and table are built from
        // the same response object, but a slow, superseded response arriving after a
        // fast, current one made them show two different moments in time). Drop it.
        return;
      }
      if(!data.ok){ console.error(data.error); return; }
      focusSeq++; focusedKey = null; groupLayer.clearLayers(); arrowLayer.clearLayers(); selLayer.clearLayers(); focusRoutes = []; if(!map.hasLayer(pageLayer)) map.addLayer(pageLayer); // a fresh load drops any opened group's route
      renderStats(data.stats);
      renderMarkers(data.markers);
      renderHeat(data.heat);
      // In Start/Stop mode, Trail/Breadcrumbs should show the Start/Stop points
      // themselves, not an unrelated generic sample - group the flat markers
      // array back into the same {unit, points:[...]} shape breadcrumbs use.
      const breadcrumbSource = data.points === 'startstop'
        ? groupMarkersByUnit(data.markers)
        : (data.breadcrumbs || []);
      renderTrail(breadcrumbSource);
      // Render strictly from what THIS response says it's grouped by (data.group),
      // not the live state.group - if the person changed the Group By buttons again
      // while this request was still in flight, state.group has already moved on.
      renderTableHead(data.group);

      if(data.group === 'none'){
        renderFlatTable(data.rows);
        document.getElementById('rowCount').textContent = data.totalRows.toLocaleString();
        document.getElementById('rowCountLabel').textContent = data.points === 'startstop' ? 'Start/Stop events' : 'GPS pings';
        document.getElementById('pagerLabel').textContent = `Page ${data.page} of ${data.totalPages}`;
        document.getElementById('pagerPrev').disabled = data.page <= 1;
        document.getElementById('pagerNext').disabled = data.page >= data.totalPages;
      } else {
        pageLayer.clearLayers(); pageMarkers = []; selRing = null;
        renderGroupTable(data.groups);
        document.getElementById('rowCount').textContent = data.totalGroups.toLocaleString();
        document.getElementById('rowCountLabel').textContent = GROUP_LABELS[data.group] + ' groups';
        document.getElementById('pagerLabel').textContent = `Page ${data.page} of ${data.totalPages}`;
        document.getElementById('pagerPrev').disabled = data.page <= 1;
        document.getElementById('pagerNext').disabled = data.page >= data.totalPages;
      }
      if(panToResult) fitToData(data.markers, data.heat, data.breadcrumbs);
    })
    .catch(err => {
      showLoadingFinished();
      if(seq !== fetchSeq) return;
      console.error(err);
    });
}

setBasemap('street');
renderTableHead();
const defaultDay = dateStrOffset(0);
applyDateRange(defaultDay, defaultDay, false);
</script>
</body>
</html>
