<?php
/**
 * GPS Pings - standalone page.
 *
 * The "Pings" popout on Truck Reports and Driver Reports each show this
 * same raw dbo.vGPSPosition data, scoped to one specific trip or driver-day.
 * This is that same data as its own page instead - Driver + Unit + Date
 * Selections up top (both together, not one or the other depending on
 * which report you came from), a map of whatever's on the current table
 * page, and the same raw ping columns. The two popouts are untouched by
 * this - this is an additional page, not a replacement.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('telematics-pings');

$units = [];
$drivers = [];
$dbError = null;
try {
    $pdo = get_pdo();
    $units = $pdo->query("SELECT VehicleNumber FROM dbo.vGPSUnitList ORDER BY SortKey")->fetchAll(PDO::FETCH_COLUMN);
    $drivers = $pdo->query("SELECT DriverIDAlpha, DriverName FROM dbo.vGPSDriverList ORDER BY DriverName")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $dbError = safe_err($e);
}
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>GPS Pings - Telematics Reports</title>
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
    flex:0 1 auto; min-width:420px; max-width:900px; display:flex; flex-direction:column;
    border-left:1px solid var(--line); background:#fff; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
  }
  .side .side-header{padding:12px 18px 8px; border-bottom:1px solid var(--line); display:flex; justify-content:space-between; align-items:flex-end; gap:10px;}
  .side .side-header .n{font-size:22px; font-weight:700; color:var(--navy); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  .side .side-header .l{font-size:11.5px; color:var(--muted);}
  .table-search{
    padding:8px 14px; border-bottom:1px solid var(--line); display:flex; gap:8px; flex-wrap:wrap;
    align-items:center; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
  }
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
  td.wrap-cell{white-space:normal; word-break:break-word; min-width:160px;}
  tr:hover td{background:#faf8f2;}
  .empty-state{text-align:center; padding:60px 20px; color:var(--muted); font-size:13px;}
  .pager{
    display:flex; align-items:center; justify-content:space-between; gap:10px; padding:8px 14px;
    border-top:1px solid var(--line); font-size:11px; color:var(--muted); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
  }
  .pager button{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:5px;
    padding:5px 10px; font-size:11px; cursor:pointer; font-family:inherit;
  }
  .pager button:disabled{opacity:.4; cursor:default;}
  .ignition-on{color:var(--green2); font-weight:700;}
  .ignition-off{color:var(--muted);}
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
  .map-page-note{font-size:10.5px; color:var(--muted); font-style:italic; padding:6px 14px 0;}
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
    <nav class="breadcrumb"><a href="../">Telematics Reports</a> &rsaquo; GPS Pings</nav>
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
      var KEY = 'telematics-pings-filters-collapsed';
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
          <button id="resetSelectionsBtn" title="Reset Driver and Unit back to All" style="background:none; border:none; color:var(--amber); font-size:9px; text-transform:uppercase; letter-spacing:.05em; text-decoration:underline; cursor:pointer; font-family:inherit; padding:0;">Reset</button>
        </div>
        <div class="control-group-row stacked">
          <select id="driverSelect" class="month-select">
            <option value="ALL">Driver: All</option>
            <?php foreach ($drivers as $d): ?>
              <option value="<?= h($d['DriverIDAlpha']) ?>"><?= h($d['DriverName'] ?: $d['DriverIDAlpha']) ?></option>
            <?php endforeach; ?>
          </select>
          <select id="unitSelect" class="month-select">
            <option value="ALL">Unit: All</option>
            <?php foreach ($units as $u): ?>
              <option value="<?= h($u) ?>"><?= h($u) ?></option>
            <?php endforeach; ?>
          </select>
          <div class="asset-search" id="assetSearch">
            <input type="text" id="assetSearchInput" class="asset-search-input" placeholder="Search driver or unit&hellip;" autocomplete="off">
            <div class="asset-search-results" id="assetSearchResults"></div>
          </div>
        </div>
      </div>
      <div class="control-group" id="dateSelectionsGroup">
        <span class="control-group-label">Date Selections</span>
        <div class="control-group-row">
          <div class="seg" id="dateSeg">
            <button data-preset="today">Today</button>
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
      <div class="control-group" id="distanceUnitGroup">
        <span class="control-group-label">Distance</span>
        <div class="control-group-row">
          <div class="seg" id="distanceUnitSeg">
            <button data-unit="mi" class="active">Miles</button>
            <button data-unit="km">Km</button>
          </div>
        </div>
      </div>
      <div class="control-group" id="basemapGroup">
        <span class="control-group-label">Basemap</span>
        <div class="control-group-row">
          <div class="seg" id="basemapSeg">
            <button data-basemap="street" class="active">Map</button>
            <button data-basemap="satellite">Satellite</button>
          </div>
        </div>
      </div>
      <div class="control-group" id="viewGroup">
        <span class="control-group-label">View</span>
        <div class="control-group-row">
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
  <div class="body view-both" id="pingsBody">
    <div style="position:relative; flex:1.4; min-height:0; min-width:0;">
      <div id="map"></div>
    </div>
    <div class="side">
      <div class="side-header">
        <div>
          <div class="n" id="rowCount">0</div>
          <div class="l">GPS pings</div>
        </div>
      </div>
      <p class="map-page-note">Map shows the pings on the current table page only &mdash; narrow the filters/date range for a cleaner route, or page through to see more.</p>
      <div class="table-search">
        <span style="font-size:11px; color:var(--muted);">Click a column to sort</span>
      </div>
      <div class="table-wrap-outer">
        <div class="loading-veil" id="tableVeil"></div>
        <div class="table-wrap">
          <table id="pingsTable">
            <thead id="pingsTableHead"></thead>
            <tbody id="pingsTableBody">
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
<script>
const API_URL = 'api/data.php';
let ALL_DRIVERS = <?= json_encode($drivers) ?>;
let ALL_UNITS = <?= json_encode($units) ?>;

const COLUMNS = [
  { key: 'time', label: 'Time', left: true, sortKey: 'time' },
  { key: 'driver', label: 'Driver', left: true, sortKey: 'driver' },
  { key: 'unit', label: 'Unit', left: true, sortKey: 'unit' },
  { key: 'gpsSpeed', label: 'GPS Speed', sortKey: 'gpsSpeed', decimals: 0 },
  { key: 'ecmSpeed', label: 'ECM Speed', sortKey: 'ecmSpeed', decimals: 0 },
  { key: 'heading', label: 'Heading', sortKey: 'heading', raw: true },
  { key: 'ignition', label: 'Ignition', left: true, sortKey: 'ignition', ignition: true },
  { key: 'location', label: 'Location', left: true, sortKey: 'location', wrap: true },
  { key: 'locSrc', label: 'Place source', left: true, sortKey: 'locSrc', title: 'Where the location text came from: Site (a yard or company), Nearest town, or PeopleNet street text' },
  { key: 'odometer', label: 'Odometer', sortKey: 'odometer', decimals: 1 },
  { key: 'lat', label: 'Lat', sortKey: 'lat', decimals: 5 },
  { key: 'lng', label: 'Lng', sortKey: 'lng', decimals: 5 },
];

const state = {
  start: null, end: null, preset: 'yesterday',
  driver: 'ALL', unit: 'ALL', distanceUnit: 'mi',
  sort: 'time', dir: 'desc', page: 1,
  basemap: 'street', view: 'both',
};
let lastRows = [];

function esc(v){
  if(v === null || v === undefined) return '';
  return String(v).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
}
function fmtDateTime(t){
  if(!t) return '';
  return String(t).replace('T', ' ').slice(0, 16);
}
function fmtNum(v, decimals){
  if(v === null || v === undefined || v === '' || isNaN(v)) return '';
  return Number(v).toLocaleString(undefined, { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
}
function distLabel(){ return state.distanceUnit === 'km' ? 'Km' : 'Miles'; }
function odometerToDisplay(miles){
  if(miles === null || miles === undefined) return null;
  return state.distanceUnit === 'km' ? Number(miles) * 1.60934 : Number(miles);
}
// Raw pings only ever come back in mph -- follows the same Distance Unit
// toggle (Miles/Km) as everything else on the page, same convention as
// telematics/combined/index.php's speedToDisplay/speedUnitLabel.
function speedToDisplay(mph){
  if(mph === null || mph === undefined || mph === '') return null;
  return state.distanceUnit === 'km' ? Number(mph) * 1.60934 : Number(mph);
}
function speedUnitLabel(){ return state.distanceUnit === 'km' ? 'km/h' : 'mph'; }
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
function thisYearRange(){
  const today = new Date();
  const firstOfYear = new Date(Date.UTC(today.getUTCFullYear(), 0, 1));
  return { start: firstOfYear.toISOString().slice(0, 10), end: today.toISOString().slice(0, 10) };
}
function ignitionClass(val){
  const v = (val || '').toString().trim().toLowerCase();
  if(v === 'on' || v === 'y' || v === 'yes' || v === '1') return 'ignition-on';
  return 'ignition-off';
}

// ---- Map: same tile-provider fallback + Satellite pattern as the GPS Pings
// popouts on Truck/Driver Reports and the Customer Summary map report ----
const map = L.map('map', { zoomControl: false }).setView([44.4, -78.5], 7);
L.control.zoom({ position: 'bottomright' }).addTo(map);
const tileProviders = [
  { url: 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', opts: { subdomains: 'abc', attribution: '&copy; OpenStreetMap contributors', maxZoom: 19 } },
  { url: 'https://{s}.basemaps.cartocdn.com/light_all/{z}/{x}/{y}{r}.png', opts: { subdomains: 'abcd', attribution: '&copy; OpenStreetMap contributors &copy; CARTO', maxZoom: 19 } },
];
let providerIdx = 0;
let tileLayer = null;
let tileLoadedOK = false;
function tryTileProvider(idx){
  if(tileLayer) map.removeLayer(tileLayer);
  const p = tileProviders[idx];
  tileLayer = L.tileLayer(p.url, p.opts);
  tileLayer.on('load', () => { tileLoadedOK = true; });
  tileLayer.on('tileerror', () => {
    if(tileLoadedOK) return;
    if(idx < tileProviders.length - 1){ providerIdx = idx + 1; tryTileProvider(providerIdx); }
  });
  tileLayer.addTo(map);
}
tryTileProvider(0);
let satelliteLayer = null, satelliteRoadsLayer = null, satelliteLabelsLayer = null;
function setBasemap(mode){
  if(mode === 'satellite'){
    if(tileLayer) map.removeLayer(tileLayer);
    if(!satelliteLayer){
      satelliteLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
        attribution: 'Tiles &copy; Esri &mdash; Source: Esri, Maxar, Earthstar Geographics, and the GIS User Community', maxZoom: 19,
      });
    }
    if(!satelliteRoadsLayer){
      satelliteRoadsLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Transportation/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19 });
    }
    if(!satelliteLabelsLayer){
      satelliteLabelsLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19 });
    }
    satelliteLayer.addTo(map);
    satelliteRoadsLayer.addTo(map);
    satelliteLabelsLayer.addTo(map);
  } else {
    if(satelliteLayer) map.removeLayer(satelliteLayer);
    if(satelliteRoadsLayer) map.removeLayer(satelliteRoadsLayer);
    if(satelliteLabelsLayer) map.removeLayer(satelliteLabelsLayer);
    if(tileLayer) tileLayer.addTo(map); else tryTileProvider(providerIdx);
  }
}
window.addEventListener('load', () => setTimeout(() => map.invalidateSize(), 50));
window.addEventListener('resize', () => map.invalidateSize());
let markerLayer = L.layerGroup().addTo(map);
function renderMap(rows){
  markerLayer.clearLayers();
  const pts = rows.filter(r => r.lat != null && r.lng != null);
  if(!pts.length) return;
  const latlngs = pts.map(p => [p.lat, p.lng]);
  L.polyline(latlngs, { color: '#2c5f8a', weight: 3, opacity: 0.7, lineJoin: 'round' }).addTo(markerLayer);
  pts.forEach((p, i) => {
    const isFirst = i === 0, isLast = i === pts.length - 1;
    const color = isFirst ? '#2c6e46' : isLast ? '#a8362f' : '#c9762c';
    const fillColor = isFirst ? '#3f8f5f' : isLast ? '#c1443f' : '#e8964a';
    const marker = L.circleMarker([p.lat, p.lng], { radius: (isFirst || isLast) ? 7 : 4, weight: 2, color, fillColor, fillOpacity: 0.85 });
    marker.bindPopup(`
      <div style="font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; font-size:11.5px;">
        <b>Time:</b> ${fmtDateTime(p.time)}<br>
        <b>Driver:</b> ${esc(p.driver || p.driverId || '') || '&mdash;'}<br>
        <b>Unit:</b> ${esc(p.unit || '') || '&mdash;'}<br>
        <b>Speed:</b> ${p.gpsSpeed != null && p.gpsSpeed !== '' ? Math.round(speedToDisplay(p.gpsSpeed)) + ' ' + speedUnitLabel() : '&mdash;'}
      </div>
    `);
    marker.addTo(markerLayer);
  });
  try { map.fitBounds(latlngs, { padding: [24, 24] }); } catch(err){}
}

// ---- Stat bar ----
function renderStatBar(stats){
  const bar = document.getElementById('statBar');
  if(!stats){ bar.innerHTML = ''; return; }
  const items = [
    ['GPS Pings', stats.pingCount.toLocaleString()],
    ['Active Units', stats.activeUnits.toLocaleString()],
    ['Active Drivers', stats.activeDrivers.toLocaleString()],
    ['Avg Speed', stats.avgSpeed ? `${fmtNum(stats.avgSpeed, 1)} mph` : '—'],
    ['Max Speed', stats.maxSpeed ? `${fmtNum(stats.maxSpeed, 1)} mph` : '—'],
  ];
  bar.innerHTML = items.map(([k, v]) => `<div class="stat"><div class="k">${esc(k)}</div><div class="v">${esc(v)}</div></div>`).join('');
}

// ---- Table ----
function renderTableHead(){
  const thead = document.getElementById('pingsTableHead');
  thead.innerHTML = `<tr>${COLUMNS.map(c => `<th data-sort="${c.sortKey}"${c.title ? ` title="${esc(c.title)}"` : ''} ${c.left ? 'style="text-align:left;"' : ''}>${esc(c.key === 'odometer' ? `Odometer (${distLabel()})` : c.label)}</th>`).join('')}</tr>`;
  markSortedHeader();
}
function markSortedHeader(){
  const thead = document.getElementById('pingsTableHead');
  [...thead.querySelectorAll('th')].forEach(th => {
    th.classList.remove('sorted', 'asc');
    if(th.dataset.sort === state.sort){
      th.classList.add('sorted');
      if(state.dir === 'asc') th.classList.add('asc');
    }
  });
}
function columnCellValue(r, c){
  if(c.key === 'odometer') return fmtNum(odometerToDisplay(r.odometer), c.decimals);
  if(c.raw) return esc(r[c.key]);
  if(c.ignition) return `<span class="${ignitionClass(r.ignition)}">${esc(r.ignition || '')}</span>`;
  if(c.key === 'time') return esc(fmtDateTime(r.time));
  const v = r[c.key];
  if(v === null || v === undefined || v === '') return '';
  if(c.key === 'locSrc') return esc({Place: 'Site', Town: 'Nearest town', PNet: 'PeopleNet'}[v] || v);
  if(c.decimals != null) return fmtNum(v, c.decimals);
  return esc(v);
}
function rowHTML(r){
  return `<tr>${COLUMNS.map(c => `<td${c.wrap ? ' class="wrap-cell"' : ''}>${columnCellValue(r, c)}</td>`).join('')}</tr>`;
}
function renderTable(rows){
  const body = document.getElementById('pingsTableBody');
  if(!rows.length){
    body.innerHTML = `<tr><td class="empty-state" colspan="${COLUMNS.length}">No GPS pings for these filters.</td></tr>`;
    return;
  }
  body.innerHTML = rows.map(rowHTML).join('');
}

// ---- Fetch ----
let fetchSeq = 0;
let loadingToastTimer = null;
function showLoadingToast(show){
  clearTimeout(loadingToastTimer);
  const el = document.getElementById('loadingToast');
  if(show){
    loadingToastTimer = setTimeout(() => el.classList.add('visible'), 400);
  } else {
    el.classList.remove('visible');
  }
}
function fetchData(){
  const seq = ++fetchSeq;
  document.getElementById('tableVeil').classList.add('active');
  showLoadingToast(true);
  const params = new URLSearchParams({
    mode: 'summary', start: state.start, end: state.end,
    driver: state.driver, unit: state.unit,
    sort: state.sort, dir: state.dir, page: state.page,
  });
  fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(seq !== fetchSeq) return;
      document.getElementById('tableVeil').classList.remove('active');
      showLoadingToast(false);
      if(!data.ok){ console.error(data.error); return; }
      lastRows = data.rows;
      renderStatBar(data.stats);
      document.getElementById('rowCount').textContent = data.totalRows.toLocaleString();
      renderTableHead();
      renderTable(data.rows);
      document.getElementById('pagerLabel').textContent = `Page ${data.page} of ${data.totalPages}`;
      document.getElementById('pagerPrev').disabled = data.page <= 1;
      document.getElementById('pagerNext').disabled = data.page >= data.totalPages;
      try { renderMap(data.rows); } catch(err){ console.error('renderMap failed:', err); }
    })
    .catch(err => {
      if(seq !== fetchSeq) return;
      document.getElementById('tableVeil').classList.remove('active');
      showLoadingToast(false);
      console.error(err);
    });
}
function fetchLookups(){
  const params = new URLSearchParams({ mode: 'lookups', start: state.start, end: state.end, driver: state.driver, unit: state.unit });
  fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(!data.ok) return;
      ALL_UNITS = data.units;
      ALL_DRIVERS = data.drivers;
      rebuildDropdown('unitSelect', ALL_UNITS.map(u => ({ value: u, label: u })), 'Unit: All', state.unit);
      rebuildDropdown('driverSelect', ALL_DRIVERS.map(d => ({ value: d.DriverIDAlpha, label: d.DriverName || d.DriverIDAlpha })), 'Driver: All', state.driver);
    })
    .catch(err => console.error(err));
}
function rebuildDropdown(selectId, options, allLabel, currentValue){
  const el = document.getElementById(selectId);
  const hasCurrentValue = currentValue === 'ALL' || options.some(o => o.value === currentValue);
  el.innerHTML = `<option value="ALL">${esc(allLabel)}</option>` + options.map(o => `<option value="${esc(o.value)}">${esc(o.label)}</option>`).join('');
  el.value = hasCurrentValue ? currentValue : 'ALL';
  if(!hasCurrentValue) currentValue = 'ALL';
}
function reloadAll(){
  state.page = 1;
  fetchLookups();
  fetchData();
}

// ---- Filters ----
document.getElementById('dateSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.preset = e.target.dataset.preset;
  let range;
  if(state.preset === 'today') range = { start: dateStrOffset(0), end: dateStrOffset(0) };
  else if(state.preset === 'yesterday') range = { start: dateStrOffset(1), end: dateStrOffset(1) };
  else if(state.preset === 'thisweek') range = thisWeekRange();
  else if(state.preset === 'thismonth') range = thisMonthRange();
  else range = thisYearRange();
  state.start = range.start; state.end = range.end;
  document.getElementById('startDateInput').value = state.start;
  document.getElementById('endDateInput').value = state.end;
  reloadAll();
});
function onCustomDateChange(){
  const s = document.getElementById('startDateInput').value;
  const e = document.getElementById('endDateInput').value;
  if(!s || !e) return;
  state.start = s; state.end = e;
  [...document.getElementById('dateSeg').children].forEach(b => b.classList.remove('active'));
  reloadAll();
}
document.getElementById('startDateInput').addEventListener('change', onCustomDateChange);
document.getElementById('endDateInput').addEventListener('change', onCustomDateChange);

document.getElementById('driverSelect').addEventListener('change', e => { state.driver = e.target.value; reloadAll(); });
document.getElementById('unitSelect').addEventListener('change', e => { state.unit = e.target.value; reloadAll(); });
document.getElementById('resetSelectionsBtn').addEventListener('click', () => {
  state.driver = 'ALL'; state.unit = 'ALL';
  document.getElementById('driverSelect').value = 'ALL';
  document.getElementById('unitSelect').value = 'ALL';
  reloadAll();
});
document.getElementById('distanceUnitSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.distanceUnit = e.target.dataset.unit;
  renderTableHead();
  renderTable(lastRows);
});
document.getElementById('basemapSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  try { setBasemap(e.target.dataset.basemap); } catch(err){ console.error('setBasemap failed:', err); }
});
document.getElementById('viewSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.view = e.target.dataset.view;
  const body = document.getElementById('pingsBody');
  body.classList.remove('view-both', 'view-map', 'view-table');
  body.classList.add('view-' + state.view);
  setTimeout(() => map.invalidateSize(), 50);
});
document.getElementById('pingsTableHead').addEventListener('click', e => {
  const th = e.target.closest('th');
  if(!th || !th.dataset.sort) return;
  if(state.sort === th.dataset.sort){
    state.dir = state.dir === 'asc' ? 'desc' : 'asc';
  } else {
    state.sort = th.dataset.sort;
    state.dir = 'asc';
  }
  state.page = 1;
  fetchData();
});
document.getElementById('pagerPrev').addEventListener('click', () => { if(state.page > 1){ state.page--; fetchData(); } });
document.getElementById('pagerNext').addEventListener('click', () => { state.page++; fetchData(); });

// ---- Asset search (matches driver by name/id, or unit by number) ----
const assetSearchInput = document.getElementById('assetSearchInput');
const assetSearchResults = document.getElementById('assetSearchResults');
assetSearchInput.addEventListener('input', () => {
  const q = assetSearchInput.value.trim().toLowerCase();
  if(!q){ assetSearchResults.classList.remove('open'); return; }
  const driverMatches = ALL_DRIVERS.filter(d => (d.DriverName || '').toLowerCase().includes(q) || (d.DriverIDAlpha || '').toLowerCase().includes(q)).slice(0, 8);
  const unitMatches = ALL_UNITS.filter(u => String(u).toLowerCase().includes(q)).slice(0, 8);
  let html = '';
  driverMatches.forEach(d => {
    html += `<div class="asset-result-item" data-kind="driver" data-value="${esc(d.DriverIDAlpha)}">
      <div class="asset-result-name">${esc(d.DriverName || d.DriverIDAlpha)}</div>
      <div class="asset-result-meta">Driver</div>
    </div>`;
  });
  unitMatches.forEach(u => {
    html += `<div class="asset-result-item" data-kind="unit" data-value="${esc(u)}">
      <div class="asset-result-name">Unit ${esc(u)}</div>
      <div class="asset-result-meta">Vehicle</div>
    </div>`;
  });
  if(!html) html = `<div class="asset-result-empty">No matches</div>`;
  assetSearchResults.innerHTML = html;
  assetSearchResults.classList.add('open');
});
assetSearchResults.addEventListener('click', e => {
  const item = e.target.closest('.asset-result-item');
  if(!item || !item.dataset.kind) return;
  if(item.dataset.kind === 'driver'){
    state.driver = item.dataset.value;
    document.getElementById('driverSelect').value = state.driver;
  } else {
    state.unit = item.dataset.value;
    document.getElementById('unitSelect').value = state.unit;
  }
  assetSearchInput.value = '';
  assetSearchResults.classList.remove('open');
  reloadAll();
});
document.addEventListener('click', e => {
  if(!assetSearchInput.contains(e.target) && !assetSearchResults.contains(e.target)){
    assetSearchResults.classList.remove('open');
  }
});

// ---- Init: default to Yesterday, same as the other telematics reports ----
state.start = dateStrOffset(1);
state.end = dateStrOffset(1);
document.getElementById('startDateInput').value = state.start;
document.getElementById('endDateInput').value = state.end;
renderTableHead();
fetchData();
</script>
</body>
</html>
