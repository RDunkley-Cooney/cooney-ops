<?php
/**
 * Driver Reports - Driver Scorecard.
 *
 * dbo.PNetDriverData is one row per Driver per ReportDate, already a period
 * summary just like dbo.PNetTruckData is for trucks -- no coordinates, so
 * unlike GPS Reports there's no map here, same as Truck Reports. This page
 * duplicates Truck Reports' format/architecture (stat bar + sortable/
 * groupable table, Columns picker, expand/collapse, pagination), with
 * Driver+Terminal in place of Unit+VehicleType.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('telematics-driver');

$drivers = [];
$terminals = [];
$dbError = null;
try {
    $pdo = get_pdo();
    $drivers = $pdo->query("
        SELECT DISTINCT DriverIDAlpha, DriverName
        FROM dbo.PNetDriverData
        WHERE DriverIDAlpha IS NOT NULL AND DriverIDAlpha <> ''
        ORDER BY DriverName
    ")->fetchAll(PDO::FETCH_ASSOC);

    $terminals = $pdo->query("
        SELECT DISTINCT Terminal
        FROM dbo.PNetDriverData
        WHERE Terminal IS NOT NULL AND Terminal <> ''
        ORDER BY Terminal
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
<title>Driver Reports - Driver Scorecard</title>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.css" />
<script src="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js"></script>
<style>
  :root{
    --navy:#12233d; --navy2:#1c3457; --paper:#f6f4ee; --ink:#1b2430; --muted:#6b7686;
    --amber:#e8964a; --amber2:#c9762c; --line:#dedad0; --green:#3f8f5f; --green2:#2c6e46; --red:#c1443f;
  }
  *{box-sizing:border-box;}
  html,body{margin:0;padding:0;height:100%;background:var(--paper);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;color:var(--ink);}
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

  .controls{display:flex; flex-wrap:wrap; align-items:stretch; gap:10px; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  .control-stack{display:flex; flex-direction:column; gap:8px;}
  .control-group{
    display:flex; flex-direction:column; align-items:center; gap:5px; padding:6px 10px;
    border:1px solid #33507a; border-radius:8px; background:rgba(28,52,87,.35);
    justify-content:space-between;
  }
  .controls{align-items:flex-start;}
  .control-group{justify-content:flex-start; gap:4px;}
  .control-stack{justify-content:flex-start; gap:6px;}
  .control-stack .control-group{flex:0 0 auto;}
  .control-group-row.stacked{display:grid; grid-template-columns:1fr 1fr; gap:6px; width:400px; max-width:100%;}
  .control-group-row.stacked .asset-search{grid-column:1 / -1;}
  #assetSelectionsGroup .month-select, #assetSelectionsGroup .asset-search-input{padding:4px 8px;}
  #dateSelectionsGroup .month-select{padding:4px 8px;}
  #dateSelectionsGroup .date-range-box{padding:3px 6px;}
  .control-group.mbox{align-items:stretch; gap:5px;}
  .mbox > .control-group-label{text-align:left; font-weight:700;}
  .mbox .mrow{display:flex; align-items:center; justify-content:space-between; gap:12px;}
  .mbox .mrow .control-group-label{min-width:62px; text-align:left;}
  .control-group-label{
    font-size:9px; text-transform:uppercase; letter-spacing:.07em; color:#9aa5bb;
    white-space:nowrap; text-align:center;
  }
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
    padding:6px 10px; font-size:11.5px; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; cursor:pointer; max-width:170px;
  }
  .control-group-row.stacked .month-select{max-width:none; width:100%; min-width:150px;}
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

  .stat-bar{display:flex; gap:0; background:#efece2; border-bottom:1px solid var(--line); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; overflow-x:auto;}
  .stat{padding:6.75px 18px; border-right:1px solid var(--line); flex-shrink:0; min-width:100px;}
  .stat .k{font-size:9.5px; text-transform:uppercase; letter-spacing:.07em; color:var(--muted);}
  .stat .v{font-size:16px; font-weight:700; color:var(--navy); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}

  .body{flex:1; display:flex; flex-direction:column; min-height:0; background:#fff;}
  .side-header{padding:12px 18px 8px; border-bottom:1px solid var(--line); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  .side-header .n{font-size:22px; font-weight:700; color:var(--navy); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  .side-header .l{font-size:11.5px; color:var(--muted);}
  .table-search{
    padding:8px 14px; border-bottom:1px solid var(--line); display:flex; gap:8px; flex-wrap:wrap;
    align-items:center; position:relative; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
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
  table{width:auto; min-width:100%; border-collapse:collapse; font-size:12px; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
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
  .pager{
    display:flex; align-items:center; justify-content:space-between; gap:10px; padding:8px 14px;
    border-top:1px solid var(--line); font-size:11px; color:var(--muted); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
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
    font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; font-size:12px; display:flex; align-items:center; gap:9px;
    z-index:3000; opacity:0; pointer-events:none; transition:opacity .15s ease, transform .15s ease;
  }
  .loading-toast.visible{opacity:1; transform:translateX(-50%) translateY(0);}
  .loading-toast-spinner{
    width:12px; height:12px; border-radius:50%; border:2px solid rgba(242,237,225,.35);
    border-top-color:var(--amber); animation:loading-toast-spin .7s linear infinite; flex-shrink:0;
  }
  @keyframes loading-toast-spin{ to{ transform:rotate(360deg); } }

  /* GPS Pings popout - same modal format as Truck Reports' (telematics/truck/index.php). */
  .modal-overlay{
    position:fixed; inset:0; z-index:3000; background:rgba(18,35,61,0.55);
    display:flex; align-items:center; justify-content:center; padding:24px;
  }
  .modal-box{
    background:var(--paper); border-radius:12px; width:100%; max-width:1000px; width:94vw; max-height:85vh;
    display:flex; flex-direction:column; box-shadow:0 12px 40px rgba(0,0,0,.35); overflow:hidden;
  }
  .modal-header{
    display:flex; align-items:flex-start; justify-content:space-between; gap:12px;
    padding:16px 20px; background:var(--navy); color:#f2ede1; border-bottom:3px solid var(--amber);
  }
  .modal-eyebrow{font-size:9.5px; text-transform:uppercase; letter-spacing:.06em; color:#c8cfdb; margin-bottom:3px; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  .modal-header h3{margin:0; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; font-size:16px; line-height:1.35; max-width:480px;}
  .modal-header-actions{display:flex; align-items:center; gap:8px; flex-wrap:wrap; justify-content:flex-end;}
  .modal-close{
    background:none; border:none; color:#f2ede1; font-size:16px; cursor:pointer; line-height:1;
    padding:4px 6px; border-radius:5px;
  }
  .modal-close:hover{background:rgba(255,255,255,.12);}
  .modal-body{padding:16px 20px; overflow-y:auto; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  .ping-btn{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:5px;
    padding:3px 9px; font-size:10px; cursor:pointer; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; white-space:nowrap;
  }
  .ping-btn:hover{border-color:var(--amber); color:#fff;}
  td.ping-cell{text-align:center; white-space:nowrap;}
  .pings-map{height:320px; border-radius:8px; margin-bottom:12px; border:1px solid var(--line);}
  /* Basemap/View controls for the GPS Pings popout - same Map/Satellite +
     Both/Map Only/Table Only pattern as the Customer Summary map report
     (customer-summary/map) and the GPS telematics report. */
  .pings-modal-body.view-map .pings-table-wrap{display:none;}
  .pings-modal-body.view-map .pings-map{height:60vh; margin-bottom:0;}
  .pings-modal-body.view-table .pings-map{display:none; margin-bottom:0;}
</style>
</head>
<body>

<?php if ($dbError): ?>
<div style="background:#fdf3e3; border-bottom:2px solid #c9762c; color:#5a3b12; padding:10px 20px; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; font-size:12.5px;">
  Driver/Terminal dropdowns couldn't load (database error): <?= h($dbError) ?>
  &mdash; the table below will still try to load independently.
</div>
<?php endif; ?>

<div id="gpsPingsOverlay" class="modal-overlay" style="display:none;">
  <div class="modal-box" style="max-width:1600px; width:97vw;">
    <div class="modal-header">
      <div>
        <div class="modal-eyebrow">Driver Reports &middot; GPS Pings</div>
        <h3 id="gpsPingsTitle">Driver day</h3>
      </div>
      <div class="modal-header-actions">
        <div class="seg small" id="pingsBasemapSeg" title="Basemap">
          <button data-basemap="street" class="active">Map</button>
          <button data-basemap="satellite">Satellite</button>
        </div>
        <div class="seg small" id="pingsViewSeg" title="View">
          <button data-view="both" class="active">Both</button>
          <button data-view="map">Map Only</button>
          <button data-view="table">Table Only</button>
        </div>
        <button class="modal-close" id="gpsPingsClose">&#10005;</button>
      </div>
    </div>
    <div class="modal-body">
      <p id="gpsPingsSummary" style="margin:0 0 12px; font-size:12.5px; color:var(--muted);">Loading&hellip;</p>
      <div id="gpsPingsBody" class="pings-modal-body view-both">
        <div id="gpsPingsMap" class="pings-map"></div>
        <div class="pings-table-wrap" style="overflow:auto; max-height:45vh;">
          <table id="gpsPingsTable" style="width:100%; font-size:12px;">
            <thead>
              <tr>
                <th style="text-align:left;">Time</th>
                <th style="text-align:left;">Vehicle</th>
                <th>Speed</th>
                <th>Heading</th>
                <th style="text-align:left;">Ignition</th>
                <th style="text-align:left;">Location</th>
                <th>Odometer</th>
                <th>Lat</th>
                <th>Lng</th>
              </tr>
            </thead>
            <tbody id="gpsPingsTableBody"></tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</div>

<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><a href="../">Telematics Reports</a> &rsaquo; Driver Reports</nav>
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
      var KEY = 'telematics-driver-filters-collapsed';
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
          <button id="resetSelectionsBtn" title="Reset Driver and Terminal back to All" style="background:none; border:none; color:var(--amber); font-size:9px; text-transform:uppercase; letter-spacing:.05em; text-decoration:underline; cursor:pointer; font-family:inherit; padding:0;">Reset</button>
        </div>
        <div class="control-group-row stacked">
          <div id="terminalSelect" class="msel-host"></div>
          <div id="driverSelect" class="msel-host"></div>
          <div class="asset-search" id="assetSearch">
            <input type="text" id="assetSearchInput" class="asset-search-input" placeholder="Search driver&hellip;" autocomplete="off">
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
          <span class="control-group-label">Fuel Economy</span>
          <div class="seg" id="economyUnitSeg">
            <button data-unit="mpg" class="active">Mpg</button>
            <button data-unit="l100km">L/100km</button>
          </div>
        </div>
      </div>
      <div class="control-group" id="zeroMilesGroup" title="Hide days with 0 recorded distance from the table AND from every stat/aggregate calculation - not just a display filter.">
        <span class="control-group-label">0-Distance Days</span>
        <div class="control-group-row">
          <div class="seg" id="zeroMilesSeg">
            <button data-zero="show" class="active">Show</button>
            <button data-zero="hide">Hide</button>
          </div>
        </div>
      </div>
    </div>
  </header>
  <div class="stat-bar" id="statBar"></div>
  <div class="body" id="driverBody">
    <div class="side-header">
      <div class="n" id="rowCount">0</div>
      <div class="l" id="rowCountLabel">Driver Days</div>
    </div>
    <div class="table-search">
      <div class="seg small" id="expandCollapseSeg">
        <button data-action="all">+ All</button>
        <button data-action="none">- All</button>
      </div>
      <div class="seg small" id="groupBySeg">
        <button data-group="none" class="active">All Days</button>
        <button data-group="driver">By Driver</button>
        <button data-group="day">By Day</button>
      </div>
      <div class="columns-filter" id="columnsFilter">
        <button class="columns-btn" id="columnsBtn" title="Applies to daily scorecard rows - All Days mode, or once you expand a group down to individual days.">Columns &#9662;</button>
        <div class="columns-panel" id="columnsPanel"></div>
      </div>
    </div>
    <div class="table-wrap-outer">
      <div class="loading-veil" id="tableVeil"></div>
      <div class="table-wrap">
        <table id="driverTable">
          <thead id="driverTableHead"></thead>
          <tbody id="driverTableBody">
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
<?php require __DIR__ . '/../_msel.php'; ?>
<script>
const API_URL = 'api/data.php';
let ALL_DRIVERS = <?= json_encode($drivers) ?>;
let ALL_TERMINALS = <?= json_encode($terminals) ?>;

// Optional columns the user can show/hide, grouped by category for the picker.
// Core columns (Driver, Day) are always shown and not in this list.
const COLUMN_DEFS = [
  // Derived, not stored on PNetDriverData itself (which has no vehicle
  // column at all) -- the server resolves this per driver-day from
  // dbo.vGPSPosition's raw pings for that driver across the whole
  // ReportDate. Comma-separated when a day shows more than one vehicle (a
  // truck swap) -- deliberately not collapsed to a single "the" vehicle.
  // rawText so a single-vehicle value like "1234" never gets treated as a
  // number to format/round.
  { key: 'vehicles', label: 'Vehicle(s)', category: 'Summary', hiddenByDefault: false, rawText: true, left: true },
  { key: 'distanceMiles', altKey: 'distanceKm', unitGroup: 'distance', sortKey: 'distance', label: 'Distance', category: 'Summary', hiddenByDefault: false },
  { key: 'fuelEconomyMpg', altKey: 'fuelEconomyL100km', unitGroup: 'economy', sortKey: 'economy', label: 'Fuel Economy', category: 'Summary', hiddenByDefault: false },
  { key: 'totalScore', sortKey: 'totalscore', label: 'Total Score', category: 'Summary', hiddenByDefault: false, decimals: 2 },

  { key: 'movingFuelEconomyMpg', altKey: 'movingFuelEconomyL100km', unitGroup: 'economy', sortKey: 'movingeconomy', label: 'Moving Fuel Economy', category: 'Summary', hiddenByDefault: true },
  { key: 'overRpmPercent', label: 'Over RPM %', category: 'Speed / RPM', hiddenByDefault: true, decimals: 2, suffix: '%' },
  { key: 'overSpeedPercent', label: 'Over Speed %', category: 'Speed / RPM', hiddenByDefault: true, decimals: 2, suffix: '%' },
  { key: 'excessSpeedPercent', label: 'Excess Speed %', category: 'Speed / RPM', hiddenByDefault: true, decimals: 2, suffix: '%' },
  { key: 'longIdlePercent', label: 'Long Idle %', category: 'Idle', hiddenByDefault: true, decimals: 2, suffix: '%' },

  { key: 'suddenStartAlarms', label: 'Sudden Start Alarms', category: 'Alarms', hiddenByDefault: true, decimals: 0 },
  { key: 'suddenStopAlarms', label: 'Sudden Stop Alarms', category: 'Alarms', hiddenByDefault: true, decimals: 0 },
  { key: 'overSpeedAlarms', label: 'Over Speed Alarms', category: 'Alarms', hiddenByDefault: true, decimals: 0 },
  { key: 'hosViolations', label: 'HOS Violations', category: 'Alarms', hiddenByDefault: true, decimals: 0 },

  { key: 'fuelEconomyScore', label: 'Fuel Economy Score', category: 'Scores', hiddenByDefault: true, decimals: 2 },
  { key: 'movingFuelEconomyScore', label: 'Moving Fuel Economy Score', category: 'Scores', hiddenByDefault: true, decimals: 2 },
  { key: 'overRpmScore', label: 'Over RPM Score', category: 'Scores', hiddenByDefault: true, decimals: 2 },
  { key: 'longIdleScore', label: 'Long Idle Score', category: 'Scores', hiddenByDefault: true, decimals: 2 },
  { key: 'overSpeedScore', label: 'Over Speed Score', category: 'Scores', hiddenByDefault: true, decimals: 2 },
  { key: 'excessSpeedScore', label: 'Excess Speed Score', category: 'Scores', hiddenByDefault: true, decimals: 2 },
  { key: 'suddenStartAlarmsScore', label: 'Sudden Start Score', category: 'Scores', hiddenByDefault: true, decimals: 2 },
  { key: 'suddenStopAlarmsScore', label: 'Sudden Stop Score', category: 'Scores', hiddenByDefault: true, decimals: 2 },
  { key: 'overSpeedAlarmsScore', label: 'Over Speed Alarms Score', category: 'Scores', hiddenByDefault: true, decimals: 2 },
  { key: 'hosViolationsScore', label: 'HOS Violations Score', category: 'Scores', hiddenByDefault: true, decimals: 2 },

  { key: 'driverCompany', label: 'Driver Company', category: 'Misc', hiddenByDefault: true, left: true },
  { key: 'terminal', label: 'Terminal', category: 'Misc', hiddenByDefault: true, left: true },
];
const hiddenColumns = new Set(COLUMN_DEFS.filter(c => c.hiddenByDefault).map(c => c.key));

const GROUP_LABELS = { driver: 'Driver', day: 'Day' };

const state = {
  start: null, end: null, preset: 'today',
  driver: 'ALL', terminal: 'ALL',
  distanceUnit: 'mi', economyUnit: 'mpg', excludeZeroMiles: false,
  group: 'none', sort: 'day', dir: 'desc', page: 1,
};
let lastStats = null;
let lastFlatRows = [];
let lastGroups = [];
const groupDetailCache = {};

function esc(v){
  if(v === null || v === undefined) return '';
  return String(v).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
}
function formatDayLabel(dayStr){
  if(!dayStr) return '';
  const d = new Date(dayStr.slice(0, 10) + 'T00:00:00Z');
  if(isNaN(d.getTime())) return dayStr;
  const o = { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' };
  if(d.getUTCFullYear() !== new Date().getFullYear()) o.year = 'numeric';   // year only when it isn't the current year
  return d.toLocaleDateString('en-US', o);
}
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

function distLabel(){ return state.distanceUnit === 'km' ? 'Km' : 'Miles'; }
function distToDisplay(miles, km){
  if(state.distanceUnit === 'km') return km != null ? Number(km) : (miles != null ? Number(miles) * 1.60934 : null);
  return miles != null ? Number(miles) : (km != null ? Number(km) / 1.60934 : null);
}
// Raw pings only ever come back in mph -- follows the same Distance Unit
// toggle (Miles/Km) as everything else on the page, same convention as
// telematics/combined/index.php's speedToDisplay/speedUnitLabel.
function speedToDisplay(mph){
  if(mph === null || mph === undefined || mph === '') return null;
  return state.distanceUnit === 'km' ? Number(mph) * 1.60934 : Number(mph);
}
function speedUnitLabel(){ return state.distanceUnit === 'km' ? 'km/h' : 'mph'; }
function economyLabel(){ return state.economyUnit === 'l100km' ? 'L/100km' : 'Mpg'; }
function economyToDisplay(mpg, l100km){
  // Independently-sourced columns, not a simple inverse of each other -
  // always prefer whichever the DB actually has for the requested unit.
  if(state.economyUnit === 'l100km') return l100km != null ? Number(l100km) : null;
  return mpg != null ? Number(mpg) : null;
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
    const label = c.unitGroup === 'distance' ? `${c.label} (${distLabel()})`
      : c.unitGroup === 'economy' ? `${c.label} (${economyLabel()})`
      : c.label;
    html += `
      <label class="columns-option">
        <input type="checkbox" data-col="${c.key}" ${hiddenColumns.has(c.key) ? '' : 'checked'}>
        ${esc(label)}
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
  if(c.rawText) return esc(r[c.key]);
  let v;
  if(c.unitGroup === 'distance') v = distToDisplay(r[c.key], r[c.altKey]);
  else if(c.unitGroup === 'economy') v = economyToDisplay(r[c.key], r[c.altKey]);
  else v = r[c.key];
  if(v === null || v === undefined || v === '') return '';
  const num = Number(v);
  if(isNaN(num)) return esc(v);
  const decimals = c.decimals != null ? c.decimals
    : c.unitGroup === 'distance' ? 1
    : c.unitGroup === 'economy' ? 2
    : 0;
  return fmtNum(num, decimals) + (c.suffix || '');
}
function columnHeaderLabel(c){
  if(c.unitGroup === 'distance') return `${c.label} (${distLabel()})`;
  if(c.unitGroup === 'economy') return `${c.label} (${economyLabel()})`;
  return c.label;
}

// ---- Table: head ----
function renderTableHead(group){
  const g = group ?? state.group;
  const thead = document.getElementById('driverTableHead');
  if(g === 'none'){
    thead.innerHTML = `<tr>
      <th data-sort="driver" style="text-align:left;">Driver</th>
      <th data-sort="day" class="sorted">Day</th>
      ${visibleColumnDefs().map(c => `<th data-sort="${c.sortKey || c.key}" ${c.left ? 'style="text-align:left;"' : ''}>${columnHeaderLabel(c)}</th>`).join('')}
      <th>GPS</th>
    </tr>`;
  } else {
    const label = GROUP_LABELS[g];
    const secondaryLabel = g === 'driver' ? 'Days' : 'Drivers';
    thead.innerHTML = `<tr>
      <th data-sort="label" style="text-align:left;">${label}</th>
      <th data-sort="secondary">${secondaryLabel}</th>
      <th data-sort="distance">${distLabel()}</th>
      <th data-sort="economy">Fuel Economy (${economyLabel()})</th>
      <th data-sort="score">Avg Score</th>
      <th data-sort="first">First Day</th>
      <th data-sort="last">Last Day</th>
    </tr>`;
  }
  markSortedHeader();
}
function markSortedHeader(){
  const thead = document.getElementById('driverTableHead');
  [...thead.querySelectorAll('th')].forEach(th => {
    th.classList.remove('sorted', 'asc');
    if(th.dataset.sort === state.sort){
      th.classList.add('sorted');
      if(state.dir === 'asc') th.classList.add('asc');
    }
  });
}

// ---- Table: flat scorecard rows ----
function dayRowHTML(r, hideDriver, hideDay){
  return `
    <tr>
      ${hideDriver ? '' : `<td>${esc(r.driver)}</td>`}
      ${hideDay ? '' : `<td>${formatDayLabel(r.day)}</td>`}
      ${visibleColumnDefs().map(c => `<td>${columnCellValue(r, c)}</td>`).join('')}
      <td class="ping-cell"><button class="ping-btn" data-driver-id="${esc(r.driverId)}" data-day="${esc(r.day)}" data-driver-name="${esc(r.driver)}">Pings</button></td>
    </tr>
  `;
}
function leafThClass(sortState, key){
  if(!sortState || sortState.sort !== key) return '';
  return 'sorted' + (sortState.dir === 'asc' ? ' asc' : '');
}
function leafSortValue(r, key){
  if(key === 'driver') return r.driver;
  if(key === 'day') return r.day;
  const c = COLUMN_DEFS.find(cd => cd.key === key);
  if(!c) return r[key];
  if(c.rawText) return r[key];
  if(c.unitGroup === 'distance') return distToDisplay(r[c.key], r[c.altKey]);
  if(c.unitGroup === 'economy') return economyToDisplay(r[c.key], r[c.altKey]);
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
function dayDetailTableHTML(rows, hideDriver, hideDay, sortState){
  const st = sortState || { sort: hideDay ? 'driver' : 'day', dir: 'asc' };
  const sorted = [...rows].sort((a, b) => compareForLeafSort(a, b, st.sort, st.dir));
  return `
    <table>
      <thead><tr>
        ${hideDriver ? '' : `<th data-sort="driver" class="${leafThClass(st, 'driver')}" style="text-align:left;">Driver</th>`}
        ${hideDay ? '' : `<th data-sort="day" class="${leafThClass(st, 'day')}">Day</th>`}
        ${visibleColumnDefs().map(c => `<th data-sort="${c.key}" class="${leafThClass(st, c.key)}" ${c.left ? 'style="text-align:left;"' : ''}>${columnHeaderLabel(c)}</th>`).join('')}
        <th>GPS</th>
      </tr></thead>
      <tbody>${sorted.map(r => dayRowHTML(r, hideDriver, hideDay)).join('')}</tbody>
    </table>
  `;
}
function renderFlatTable(rows){
  lastFlatRows = rows;
  const tbody = document.getElementById('driverTableBody');
  const colCount = 3 + visibleColumnDefs().length;
  if(!rows.length){
    tbody.innerHTML = `<tr><td colspan="${colCount}" class="empty-state">No days match these filters.</td></tr>`;
    return;
  }
  tbody.innerHTML = rows.map(r => dayRowHTML(r, false)).join('');
}

// ---- Table: grouped summary rows ----
function groupRowHTML(g){
  const displayLabel = state.group === 'day' ? formatDayLabel(g.label) : g.label;
  const distVal = state.distanceUnit === 'km' ? g.totalKm : g.totalMiles;
  const economyVal = state.economyUnit === 'l100km' ? g.avgL100km : g.avgMpg;
  return `
    <tr class="group-row" data-key="${esc(g.key)}">
      <td><span class="chevron">&#9656;</span>${esc(displayLabel)}</td>
      <td>${g.secondaryCount.toLocaleString()}</td>
      <td>${fmtNum(distVal, 1)}</td>
      <td>${fmtNum(economyVal, 2)}</td>
      <td>${fmtNum(g.avgScore, 2)}</td>
      <td>${formatDayLabel(g.firstDay)}</td>
      <td>${formatDayLabel(g.lastDay)}</td>
    </tr>
    <tr class="group-detail-row" data-detail-for="${esc(g.key)}" style="display:none;">
      <td colspan="7"><div class="group-detail-wrap"></div></td>
    </tr>
  `;
}
function renderGroupTable(groups){
  lastGroups = groups;
  const tbody = document.getElementById('driverTableBody');
  if(!groups.length){
    tbody.innerHTML = `<tr><td colspan="7" class="empty-state">No days match these filters.</td></tr>`;
    return;
  }
  tbody.innerHTML = groups.map(groupRowHTML).join('');
}

// ---- Expand: scorecard leaf rows for a Driver or Day group ----
const leafSortState = {}; // cacheKey -> { sort, dir } - each expanded group sorts independently
function renderDayDetailInto(wrapEl, data, hideDriver, hideDay, cacheKey){
  if(!leafSortState[cacheKey]) leafSortState[cacheKey] = { sort: hideDay ? 'driver' : 'day', dir: 'asc' };
  let html = dayDetailTableHTML(data.rows, hideDriver, hideDay, leafSortState[cacheKey]);
  if(data.truncated){
    html += `<div class="group-detail-note">Showing the first ${data.rows.length.toLocaleString()} of ${data.totalInGroup.toLocaleString()} days &mdash; narrow the date range or filters to see the rest.</div>`;
  }
  wrapEl.innerHTML = html;
}
function loadGroupDetail(groupType, groupValue, wrapEl, cacheKey){
  wrapEl.innerHTML = '<div class="group-detail-loading">Loading days&hellip;</div>';
  const params = new URLSearchParams({
    mode: 'group_detail', groupType, groupValue,
    start: state.start, end: state.end, driver: state.driver, terminal: state.terminal,
    excludeZeroMiles: state.excludeZeroMiles ? '1' : '0',
  });
  fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(!data.ok){ wrapEl.innerHTML = `<div class="group-detail-note">Couldn't load: ${esc(data.error)}</div>`; return; }
      groupDetailCache[cacheKey] = data;
      renderDayDetailInto(wrapEl, data, groupType === 'driver', groupType === 'day', cacheKey);
    })
    .catch(err => { wrapEl.innerHTML = `<div class="group-detail-note">Couldn't load days.</div>`; console.error(err); });
}
function toggleGroupRow(row){
  const key = row.dataset.key;
  const detailRow = document.querySelector(`.group-detail-row[data-detail-for="${CSS.escape(key)}"]`);
  if(!detailRow) return;
  const opening = detailRow.style.display === 'none';
  detailRow.style.display = opening ? 'table-row' : 'none';
  row.classList.toggle('expanded', opening);
  if(!opening) return;
  const wrapEl = detailRow.querySelector('.group-detail-wrap');
  if(groupDetailCache[key]) renderDayDetailInto(wrapEl, groupDetailCache[key], state.group === 'driver', state.group === 'day', key);
  else loadGroupDetail(state.group, key, wrapEl, key);
}
document.getElementById('expandCollapseSeg').addEventListener('click', e => {
  const btn = e.target.closest('button');
  if(!btn) return;
  const expand = btn.dataset.action === 'all';
  document.querySelectorAll('#driverTableBody > tr.group-row').forEach(row => {
    const key = row.dataset.key;
    const detailRow = document.querySelector(`.group-detail-row[data-detail-for="${CSS.escape(key)}"]`);
    if(!detailRow) return;
    const alreadyOpen = detailRow.style.display !== 'none';
    if(expand && !alreadyOpen) toggleGroupRow(row);
    if(!expand && alreadyOpen) toggleGroupRow(row);
  });
});

function clearDetailCaches(){
  for(const k in groupDetailCache) delete groupDetailCache[k];
  for(const k in leafSortState) delete leafSortState[k];
}

function rerenderTableInPlace(){
  renderTableHead();
  if(state.group === 'none'){
    renderFlatTable(lastFlatRows);
    return;
  }
  const openKeys = [...document.querySelectorAll('#driverTableBody > tr.group-detail-row')]
    .filter(tr => tr.style.display !== 'none')
    .map(tr => tr.dataset.detailFor);
  renderGroupTable(lastGroups);
  openKeys.forEach(key => {
    const row = document.querySelector(`#driverTableBody > tr.group-row[data-key="${CSS.escape(key)}"]`);
    const detailRow = document.querySelector(`#driverTableBody > tr.group-detail-row[data-detail-for="${CSS.escape(key)}"]`);
    if(!row || !detailRow) return;
    detailRow.style.display = 'table-row';
    row.classList.add('expanded');
    const wrapEl = detailRow.querySelector('.group-detail-wrap');
    if(groupDetailCache[key]) renderDayDetailInto(wrapEl, groupDetailCache[key], state.group === 'driver', state.group === 'day', key);
  });
}

document.getElementById('driverTableBody').addEventListener('click', e => {
  const leafTh = e.target.closest('.group-detail-wrap th[data-sort]');
  if(leafTh){
    const wrapEl = leafTh.closest('.group-detail-wrap');
    const detailRow = wrapEl.closest('tr.group-detail-row');
    const cacheKey = detailRow.dataset.detailFor;
    const data = groupDetailCache[cacheKey];
    if(!data) return;
    const st = leafSortState[cacheKey] || (leafSortState[cacheKey] = { sort: state.group === 'day' ? 'driver' : 'day', dir: 'asc' });
    if(st.sort === leafTh.dataset.sort){
      st.dir = st.dir === 'asc' ? 'desc' : 'asc';
    } else {
      st.sort = leafTh.dataset.sort;
      st.dir = 'asc';
    }
    renderDayDetailInto(wrapEl, data, state.group === 'driver', state.group === 'day', cacheKey);
    return;
  }
  const groupRow = e.target.closest('tr.group-row');
  if(groupRow) toggleGroupRow(groupRow);
});

// ---- GPS Pings popout (raw dbo.vGPSPosition pings for one specific
// driver-day scorecard row, same source the Vehicle(s) column is derived
// from, just at ping granularity instead of collapsed to a vehicle list) ----
// "Mon, Nov 2 12:19" -- the year only when it isn't the current one
function fmtDateTime(t){
  if(!t) return '';
  const p = String(t).replace('T', ' ');
  return formatDayLabel(p.slice(0, 10)) + ' ' + p.slice(11, 16);
}
// Map created lazily on first open (Leaflet needs a real, visible container
// to size against) and reused/invalidateSize()'d on every later open, same
// pattern as the GPS report's own map (telematics/gps/index.php).
let pingsMap = null;
let pingsMapLayer = null;
// Same tile providers/fallback + Map/Satellite pattern as the Customer
// Summary map report (customer-summary/map) and the GPS telematics report:
// OpenStreetMap tries first, falls back to CARTO on tile error, and
// Satellite swaps in three stacked Esri/ArcGIS layers (imagery + roads +
// place labels).
const pingsTileProviders = [
  { url: 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', opts: { subdomains: 'abc', attribution: '&copy; OpenStreetMap contributors', maxZoom: 19 } },
  { url: 'https://{s}.basemaps.cartocdn.com/light_all/{z}/{x}/{y}{r}.png', opts: { subdomains: 'abcd', attribution: '&copy; OpenStreetMap contributors &copy; CARTO', maxZoom: 19 } },
];
let pingsProviderIdx = 0;
let pingsTileLayer = null;
let pingsTileLoadedOK = false;
function tryPingsTileProvider(idx){
  if(pingsTileLayer) pingsMap.removeLayer(pingsTileLayer);
  const p = pingsTileProviders[idx];
  pingsTileLayer = L.tileLayer(p.url, p.opts);
  pingsTileLayer.on('load', () => { pingsTileLoadedOK = true; });
  pingsTileLayer.on('tileerror', () => {
    if(pingsTileLoadedOK) return;
    if(idx < pingsTileProviders.length - 1){ pingsProviderIdx = idx + 1; tryPingsTileProvider(pingsProviderIdx); }
  });
  pingsTileLayer.addTo(pingsMap);
}
let pingsSatelliteLayer = null, pingsSatelliteRoadsLayer = null, pingsSatelliteLabelsLayer = null;
function setPingsBasemap(mode){
  if(mode === 'satellite'){
    if(pingsTileLayer) pingsMap.removeLayer(pingsTileLayer);
    if(!pingsSatelliteLayer){
      pingsSatelliteLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
        attribution: 'Tiles &copy; Esri &mdash; Source: Esri, Maxar, Earthstar Geographics, and the GIS User Community', maxZoom: 19,
      });
    }
    if(!pingsSatelliteRoadsLayer){
      pingsSatelliteRoadsLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Transportation/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19 });
    }
    if(!pingsSatelliteLabelsLayer){
      pingsSatelliteLabelsLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19 });
    }
    pingsSatelliteLayer.addTo(pingsMap);
    pingsSatelliteRoadsLayer.addTo(pingsMap);
    pingsSatelliteLabelsLayer.addTo(pingsMap);
  } else {
    if(pingsSatelliteLayer) pingsMap.removeLayer(pingsSatelliteLayer);
    if(pingsSatelliteRoadsLayer) pingsMap.removeLayer(pingsSatelliteRoadsLayer);
    if(pingsSatelliteLabelsLayer) pingsMap.removeLayer(pingsSatelliteLabelsLayer);
    if(pingsTileLayer) pingsTileLayer.addTo(pingsMap); else tryPingsTileProvider(pingsProviderIdx);
  }
}
function ensurePingsMap(){
  if(pingsMap) return pingsMap;
  pingsMap = L.map('gpsPingsMap', { zoomControl: false }).setView([44.4, -78.5], 7);
  L.control.zoom({ position: 'bottomright' }).addTo(pingsMap);
  tryPingsTileProvider(0);
  pingsMapLayer = L.layerGroup().addTo(pingsMap);
  return pingsMap;
}
function renderPingsMap(rows){
  const map = ensurePingsMap();
  pingsMapLayer.clearLayers();
  const pts = rows.filter(r => r.lat != null && r.lng != null);
  if(!pts.length) return;
  const latlngs = pts.map(p => [p.lat, p.lng]);
  L.polyline(latlngs, { color: '#2c5f8a', weight: 3, opacity: 0.7, lineJoin: 'round' }).addTo(pingsMapLayer);
  pts.forEach((p, i) => {
    const isFirst = i === 0, isLast = i === pts.length - 1;
    const color = isFirst ? '#2c6e46' : isLast ? '#a8362f' : '#c9762c';
    const fillColor = isFirst ? '#3f8f5f' : isLast ? '#c1443f' : '#e8964a';
    const marker = L.circleMarker([p.lat, p.lng], { radius: (isFirst || isLast) ? 7 : 4, weight: 2, color, fillColor, fillOpacity: 0.85 });
    marker.bindPopup(`
      <div style="font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; font-size:11.5px;">
        ${isFirst ? '<b>Day Start</b><br>' : isLast ? '<b>Day End</b><br>' : ''}
        <b>Time:</b> ${fmtDateTime(p.time)}<br>
        <b>Vehicle:</b> ${esc(p.unit || '') || '&mdash;'}<br>
        <b>Speed:</b> ${p.gpsSpeed != null && p.gpsSpeed !== '' ? Math.round(speedToDisplay(p.gpsSpeed)) + ' ' + speedUnitLabel() : '&mdash;'}
      </div>
    `);
    marker.addTo(pingsMapLayer);
  });
  map.fitBounds(latlngs, { padding: [24, 24] });
}
let gpsPingsFetchSeq = 0;
function renderGpsPings(data){
  const body = document.getElementById('gpsPingsTableBody');
  const summary = document.getElementById('gpsPingsSummary');
  if(!body || !summary) return;
  if(!data){
    summary.textContent = 'Loading…';
    body.innerHTML = '';
    if(pingsMapLayer) pingsMapLayer.clearLayers();
    return;
  }
  if(!data.rows.length){
    summary.textContent = 'No GPS pings found for this driver on this day.';
    body.innerHTML = '';
    if(pingsMapLayer) pingsMapLayer.clearLayers();
    return;
  }
  summary.textContent = `${data.total.toLocaleString()} ping${data.total === 1 ? '' : 's'} on ${formatDayLabel(data.day)}.` +
    (data.truncated ? ` Showing the first ${data.rows.length.toLocaleString()} only.` : '');
  try { renderPingsMap(data.rows); } catch(err){ console.error('renderPingsMap failed:', err); }
  body.innerHTML = data.rows.map(r => `
    <tr>
      <td style="text-align:left; white-space:nowrap;">${fmtDateTime(r.time)}</td>
      <td style="text-align:left;">${esc(r.unit || '')}</td>
      <td>${r.gpsSpeed ?? ''}</td>
      <td>${r.heading ?? ''}</td>
      <td style="text-align:left;">${esc(r.ignition || '')}</td>
      <td style="text-align:left; white-space:normal; word-break:break-word; min-width:180px;">${esc(r.location || '')}</td>
      <td>${r.odometer != null ? fmtNum(r.odometer, 1) : ''}</td>
      <td>${r.lat != null ? r.lat.toFixed(5) : ''}</td>
      <td>${r.lng != null ? r.lng.toFixed(5) : ''}</td>
    </tr>
  `).join('');
}
function fetchGpsPings(driverId, day){
  const seq = ++gpsPingsFetchSeq;
  renderGpsPings(null);
  const params = new URLSearchParams({ mode: 'driver_pings', driverId, day });
  fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(seq !== gpsPingsFetchSeq) return;
      if(!data.ok){ console.error(data.error); return; }
      renderGpsPings(data);
    })
    .catch(err => console.error(err));
}
document.getElementById('driverTableBody').addEventListener('click', e => {
  const btn = e.target.closest('.ping-btn');
  if(!btn) return;
  document.getElementById('gpsPingsTitle').textContent = `${btn.dataset.driverName || btn.dataset.driverId} — ${formatDayLabel(btn.dataset.day)}`;
  document.getElementById('gpsPingsOverlay').style.display = 'flex';
  // Data fetch always runs, whatever happens with the map -- a Leaflet
  // failure (CDN blocked, container sizing) must never leave the table
  // stuck on "Loading..." just because the map above it couldn't init.
  fetchGpsPings(btn.dataset.driverId, btn.dataset.day);
  try {
    ensurePingsMap();
    setTimeout(() => { try { pingsMap.invalidateSize(); } catch(err){ console.error('pingsMap.invalidateSize failed:', err); } }, 0);
  } catch(err){
    console.error('ensurePingsMap failed:', err);
  }
});
document.getElementById('gpsPingsClose').addEventListener('click', () => {
  document.getElementById('gpsPingsOverlay').style.display = 'none';
});
document.getElementById('gpsPingsOverlay').addEventListener('click', e => {
  if(e.target.id === 'gpsPingsOverlay'){
    document.getElementById('gpsPingsOverlay').style.display = 'none';
  }
});
document.getElementById('pingsBasemapSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  try { setPingsBasemap(e.target.dataset.basemap); } catch(err){ console.error('setPingsBasemap failed:', err); }
});
document.getElementById('pingsViewSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  const el = document.getElementById('gpsPingsBody');
  el.classList.remove('view-both', 'view-map', 'view-table');
  el.classList.add('view-' + e.target.dataset.view);
  setTimeout(() => { try { pingsMap.invalidateSize(); } catch(err){} }, 0);
});

document.getElementById('driverTableHead').addEventListener('click', e => {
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
  state.sort = state.group === 'none' ? 'day' : 'label';
  state.dir = state.group === 'none' ? 'desc' : 'asc';
  state.page = 1;
  clearDetailCaches();
  fetchData();
});

// ---- Stat bar ----
function renderStats(stats){
  lastStats = stats;
  const dist = state.distanceUnit === 'km' ? stats.totalKm : stats.totalMiles;
  const economy = state.economyUnit === 'l100km' ? stats.avgL100km : stats.avgMpg;
  const rows = [
    ['Driver Days', stats.dayCount.toLocaleString()],
    ['Active Drivers', stats.activeDrivers.toLocaleString()],
    [distLabel(), Math.round(dist).toLocaleString()],
    ['Avg Economy', economy + ' ' + economyLabel()],
    ['Avg Score', stats.avgScore],
    ['Sudden Start', stats.suddenStart.toLocaleString()],
    ['Sudden Stop', stats.suddenStop.toLocaleString()],
    ['Over Speed Alarms', stats.overSpeedAlarms.toLocaleString()],
    ['HOS Violations', stats.hosViolations.toLocaleString()],
  ];
  document.getElementById('statBar').innerHTML = rows.map(([k, v]) => `
    <div class="stat"><div class="k">${k}</div><div class="v">${v}</div></div>
  `).join('');
}

// ---- Filters ----
document.getElementById('dateSelect').addEventListener('change', e => {
  const preset = e.target.value;
  state.preset = preset;
  if(preset === 'custom') return; // picked only via the date inputs below
  const range = preset === 'today' ? { start: dateStrOffset(0), end: dateStrOffset(0) }
    : preset === 'yesterday' ? { start: dateStrOffset(1), end: dateStrOffset(1) }
    : preset === 'thisweek' ? thisWeekRange()
    : preset === 'thismonth' ? thisMonthRange()
    : preset === 'lastyear' ? lastYearRange()
    : thisYearRange();
  applyDateRange(range.start, range.end);
});

function applyDateRange(start, end){
  state.start = start; state.end = end;
  document.getElementById('startDateInput').value = start;
  document.getElementById('endDateInput').value = end;
  state.page = 1;
  clearDetailCaches();
  refreshLookups().then(() => fetchData());
}

function populateDriverSelect(drivers, keepValue){
  TMS.setOptions('driverSelect', TMS.driverOpts(drivers), TMS.arr(keepValue));
  return TMS.val('driverSelect');
}
function populateTerminalSelect(terminals, keepValue){
  TMS.setOptions('terminalSelect', TMS.plainOpts(terminals), TMS.arr(keepValue));
  return TMS.val('terminalSelect');
}
// Tick lists, Terminal first then Driver; the page refreshes when a list is closed after a change
function assetChanged(){
  state.terminal = TMS.val('terminalSelect'); state.driver = TMS.val('driverSelect');
  state.page = 1;
  clearDetailCaches();
  refreshLookups().then(() => fetchData()); // Terminal narrows Driver, Driver narrows Terminal
}
TMS.init('terminalSelect', 'Terminal', assetChanged);
TMS.init('driverSelect', 'Driver', assetChanged);
populateTerminalSelect(ALL_TERMINALS, 'ALL');
populateDriverSelect(ALL_DRIVERS, 'ALL');
let lookupsSeq = 0;
function refreshLookups(){
  const seq = ++lookupsSeq;
  const params = new URLSearchParams({
    mode: 'lookups', start: state.start, end: state.end,
    driver: state.driver, terminal: state.terminal,
  });
  return fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(seq !== lookupsSeq || !data.ok) return;
      ALL_DRIVERS = data.drivers;
      ALL_TERMINALS = data.terminals;
      state.driver = populateDriverSelect(data.drivers, state.driver);
      state.terminal = populateTerminalSelect(data.terminals, state.terminal);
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
    refreshLookups().then(() => fetchData());
  });
});

document.getElementById('resetSelectionsBtn').addEventListener('click', () => {
  state.driver = 'ALL'; state.terminal = 'ALL';
  TMS.set('terminalSelect', []); TMS.set('driverSelect', []);
  state.page = 1;
  clearDetailCaches();
  refreshLookups().then(() => fetchData());
});

document.getElementById('distanceUnitSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.distanceUnit = e.target.dataset.unit;
  if(lastStats) renderStats(lastStats);
  renderColumnsPanel();
  rerenderTableInPlace();
});
document.getElementById('economyUnitSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.economyUnit = e.target.dataset.unit;
  if(lastStats) renderStats(lastStats);
  renderColumnsPanel();
  rerenderTableInPlace();
});

document.getElementById('zeroMilesSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.excludeZeroMiles = e.target.dataset.zero === 'hide';
  state.page = 1;
  clearDetailCaches();
  fetchData();
});

// ---- Search (driver only) ----
const searchInput = document.getElementById('assetSearchInput');
const searchResults = document.getElementById('assetSearchResults');
function renderSearchResults(query){
  const q = query.trim().toLowerCase();
  if(!q){ searchResults.classList.remove('open'); return; }
  const hits = ALL_DRIVERS.filter(d => (d.DriverName || d.DriverIDAlpha || '').toLowerCase().includes(q)).slice(0, 10)
    .map(d => ({ value: d.DriverIDAlpha, label: TMS.driverLabel(d.DriverName, d.DriverIDAlpha), meta: 'Driver' }));
  searchResults.innerHTML = hits.length
    ? hits.map(h => `<div class="asset-result-item" data-value="${esc(h.value)}"><div class="asset-result-name">${esc(h.label)}</div><div class="asset-result-meta">${h.meta}</div></div>`).join('')
    : '<div class="asset-result-empty">No matches</div>';
  searchResults.classList.add('open');
}
searchInput.addEventListener('input', e => renderSearchResults(e.target.value));
searchInput.addEventListener('focus', e => { if(e.target.value.trim()) renderSearchResults(e.target.value); });
searchResults.addEventListener('click', e => {
  const item = e.target.closest('.asset-result-item');
  if(!item || !item.dataset.value) return;
  state.driver = item.dataset.value;
  TMS.set('driverSelect', [state.driver]);
  state.page = 1;
  searchResults.classList.remove('open');
  searchInput.value = '';
  clearDetailCaches();
  fetchData();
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
    start: state.start, end: state.end, driver: state.driver, terminal: state.terminal,
    excludeZeroMiles: state.excludeZeroMiles ? '1' : '0',
    group: state.group, sort: state.sort, dir: state.dir, page: state.page,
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
        document.getElementById('rowCountLabel').textContent = 'Driver Days';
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
const defaultDay = dateStrOffset(0);
applyDateRange(defaultDay, defaultDay);
</script>
</body>
</html>
