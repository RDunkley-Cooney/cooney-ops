<?php
require __DIR__ . '/../includes/functions.php';
require_page_access('customer-summary');
require_page_access('cs-lanes');
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Lane Analysis — Origin - Destination Summary</title>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.css" />
<script src="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js"></script>
<script src="<?= BASE_URL ?>/assets/vendor/xlsx.full.min.js"></script>
<style>
  :root{
    --navy:#12233d; --navy2:#1c3457; --paper:#f6f4ee; --ink:#1b2430; --muted:#6b7686;
    --amber:#e8964a; --amber2:#c9762c; --line:#dedad0; --green:#3f8f5f; --red:#c1443f;
  }
  *{box-sizing:border-box;}
  html,body{height:100%; margin:0;}
  body{background:var(--paper); color:var(--ink); font-family:'Helvetica Neue',Arial,sans-serif; display:flex; flex-direction:column;}
  /* Same topbar used across Import/Gate/Telematics Reports (includes/header.php) - a plain
     div (not a <header> element) so it doesn't pick up the report header{} rules below. */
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
    padding:14px 20px 12px; background:var(--navy); color:#f2ede1;
    display:flex; flex-direction:column; align-items:stretch; gap:10px;
    border-bottom:3px solid var(--amber);
  }
  header .title-block{display:flex; flex-direction:column; gap:2px;}
  header h1{margin:0; font-size:18px; letter-spacing:.03em; font-weight:600; font-family:'Iowan Old Style','Georgia',serif;}

  /* Collapsible filter header - same chevron control as the Fuel/Telematics reports. */
  header{position:relative; padding-right:52px;}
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
  header .sub{font-size:11.5px; color:#c8cfdb; font-family:'Helvetica Neue',Arial,sans-serif; letter-spacing:.02em;}
  .controls{display:flex; align-items:center; gap:10px; flex-wrap:wrap; font-size:12.5px;}
  .controls label{color:#c8cfdb; font-size:11px; text-transform:uppercase; letter-spacing:.03em;}
  select, input[type=text]{
    background:#fff; border:1px solid var(--line); border-radius:6px; padding:6px 10px;
    font-size:11.5px; font-family:inherit; color:var(--ink);
  }
  .origin-select{min-width:260px;}
  .seg{display:flex; border:1px solid #33507a; border-radius:6px; overflow:hidden;}
  .seg button{
    background:var(--navy2); color:#c8cfdb; border:none; padding:6px 12px; font-size:11.5px;
    cursor:pointer; font-family:inherit; font-weight:600; border-right:1px solid #33507a;
  }
  .seg button:last-child{border-right:none;}
  .seg button.active{background:var(--amber); color:#241300;}
  .seg button:hover:not(.active){background:#243f66;}
  .control-group{
    display:flex; flex-direction:column; align-items:center; gap:5px; padding:6px 10px;
    border:1px solid #33507a; border-radius:8px; background:rgba(28,52,87,.35);
  }
  .control-group-label{
    font-size:9px; text-transform:uppercase; letter-spacing:.07em; color:#9aa5bb;
    white-space:nowrap; text-align:center;
  }
  .control-group-row{display:flex; align-items:center; gap:8px; flex-wrap:wrap; justify-content:center;}
  .month-select{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px;
    padding:6px 10px; font-size:11.5px; font-family:inherit; cursor:pointer;
  }
  .month-select:focus{outline:2px solid var(--amber);}
  .date-range-box{
    display:flex; align-items:center; gap:6px; background:var(--navy2); border:1px solid #33507a;
    border-radius:6px; padding:5px 8px;
  }
  .date-input{
    background:#0e1a2e; color:#f2ede1; border:1px solid #33507a; border-radius:5px;
    padding:4px 6px; font-size:11px; font-family:inherit; color-scheme:dark;
  }
  .date-range-sep{color:#9aa5bb; font-size:10.5px;}
  .pick-btn{
    background:var(--amber); color:#241300; border:none; border-radius:5px; padding:5px 10px;
    font-size:11px; font-weight:700; cursor:pointer; font-family:inherit;
  }
  .pick-btn:hover{background:var(--amber2);}
  .small-btn{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:5px;
    padding:5px 9px; font-size:11px; cursor:pointer; font-family:inherit;
  }
  .stat-bar{display:flex; flex-wrap:wrap; gap:0; background:#efece2; border-bottom:1px solid var(--line); font-family:'Helvetica Neue',Arial,sans-serif; flex-shrink:0;}
  .stat-bar .stat{padding:6.75px 18px; border-right:1px solid var(--line); flex-shrink:0; min-width:120px;}
  .stat-bar .stat .k{font-size:9.5px; text-transform:uppercase; letter-spacing:.07em; color:var(--muted);}
  .stat-bar .stat .v{font-size:16px; font-weight:700; color:var(--navy); font-family:'Iowan Old Style',Georgia,serif;}
  .body{flex:1; display:flex; min-height:0;}
  .body.view-map .side{display:none;}
  .body.view-map #map{flex:1 1 100%;}
  .body.view-table #map{display:none;}
  .body.view-table .side{flex:1 1 100%; max-width:none;}
  #tableColumnsFilter{display:none;}
  .body.view-table #tableColumnsFilter{display:inline-block;}
  #map{flex:1.4; min-width:0;}
  .side{
    flex:0 1 auto; min-width:300px; max-width:480px; display:flex; flex-direction:column;
    border-left:1px solid var(--line); background:#fff;
  }
  .side-header{padding:14px 18px 10px; border-bottom:1px solid var(--line);}
  .side-header .n{font-size:22px; font-weight:700; color:var(--navy); font-family:'Iowan Old Style','Georgia',serif;}
  .side-header .l{font-size:11.5px; color:var(--muted);}
  .table-search{padding:10px 18px; border-bottom:1px solid var(--line); display:flex; gap:8px; position:relative;}
  .table-search input{flex:1;}
  .columns-btn{
    background:var(--navy2); border:1px solid #33507a; border-radius:6px; padding:6px 12px;
    font-size:11.5px; font-family:inherit; cursor:pointer; color:#d8dee8; white-space:nowrap;
  }
  .columns-btn:hover{border-color:var(--amber);}
  .columns-btn.filtered{background:var(--amber); border-color:var(--amber2); color:#241300;}
  .columns-filter{position:relative;}
  .columns-panel{
    display:none; position:absolute; top:calc(100% + 4px); right:0; z-index:2000;
    background:#fff; border:1px solid var(--line); border-radius:8px; box-shadow:0 6px 18px rgba(18,35,61,.15);
    padding:8px; min-width:190px; max-width:420px; width:max-content; text-align:left; box-sizing:border-box; max-height:320px; overflow-y:auto; overflow-x:hidden;
  }
  .columns-panel.align-left{ right:auto; left:0; }
  .columns-panel.open{display:block;}
  .columns-panel-actions{display:flex; gap:8px; margin-bottom:6px; padding-bottom:6px; border-bottom:1px solid var(--line);}
  .columns-panel-actions button{
    background:none; border:none; color:var(--navy); font-size:10.5px; font-weight:700; cursor:pointer;
    text-decoration:underline; padding:2px 4px; font-family:inherit;
  }
  .columns-option{
    display:flex !important; flex-direction:row !important; align-items:center !important;
    justify-content:flex-start !important; gap:7px; padding:4px 2px; font-size:11.5px;
    border-radius:5px; cursor:pointer; text-align:left !important; color:var(--ink) !important;
    width:100%; box-sizing:border-box;
  }
  .columns-option span{color:var(--ink) !important; text-align:left !important; flex:1 1 auto; display:inline-block !important;}
  .columns-option:hover{background:#faf8f2;}
  .columns-option input[type=checkbox]{margin:0; flex-shrink:0; width:14px; height:14px;}
  .table-wrap{flex:1; overflow:auto;}
  table{width:auto; min-width:100%; border-collapse:collapse; font-size:12.5px;}
  th{
    text-align:right; padding:8px 12px; background:#f6f4ee; color:var(--navy); font-size:10.5px;
    text-transform:uppercase; letter-spacing:.03em; font-weight:700; position:sticky; top:0;
    border-bottom:1px solid var(--line); cursor:pointer; user-select:none;
  }
  th:first-child, th:nth-child(2){text-align:left;}
  th:hover{background:#efece2;}
  th.sorted::after{content:' \25be'; color:var(--amber2);}
  td{padding:7px 12px; border-top:1px solid var(--line); text-align:right; white-space:nowrap;}
  td:first-child, td:nth-child(2){text-align:left; white-space:normal;}
  tr:hover td{background:#faf8f2;}
  tr.hovered td{background:#fdf0dd;}
  /* Freeze the Destination column so it stays visible while scrolling horizontally through the
     other metric columns. th:first-child needs a higher z-index than a plain th since it's
     sticky on both axes (top AND left) at once, layering above both scrolling rows and the
     other sticky column headers. */
  td:first-child{position:sticky; left:0; z-index:2; background:#fff; border-right:1px solid var(--line);}
  th:first-child{position:sticky; left:0; z-index:15; background:#f6f4ee; border-right:1px solid var(--line);}
  tr:hover td:first-child{background:#faf8f2;}
  tr.hovered td:first-child{background:#fdf0dd;}
  .dest-name{font-weight:600; color:var(--navy);}
  .dest-city{color:var(--muted); font-size:11.5px;}
  .empty-state{text-align:center; padding:60px 20px; color:var(--muted); font-size:13px;}
  .delta-pos{color:var(--green); font-weight:600;}
  .delta-neg{color:var(--red); font-weight:600;}
  .delta-new{color:var(--amber2); font-weight:600;}
  .delta-flat{color:var(--muted);}
  .prior-cell{color:var(--muted); font-style:italic;}
  .compare-note{
    padding:10px 18px; font-size:11.5px; color:var(--amber2); background:#fbeed9;
    border-bottom:1px solid var(--line);
  }
  .lane-popup{min-width:210px;}
  .popup-title{font-family:'Iowan Old Style',Georgia,serif; font-weight:700; font-size:14px; color:var(--navy); margin-bottom:4px;}
  .popup-row{font-size:11.5px; color:#444; margin:2px 0; display:flex; justify-content:space-between; gap:14px;}
  .popup-row b{color:var(--ink);}
  .popup-tag{
    display:inline-block; font-size:9.5px; text-transform:uppercase; letter-spacing:.05em;
    background:var(--amber); color:#241300; padding:1px 6px; border-radius:3px; margin-bottom:5px; font-weight:700;
  }
  .popup-tag.customer{background:var(--green); color:#08210f;}
  .popup-tag-row{display:flex; align-items:center; justify-content:space-between; gap:8px; margin-bottom:5px;}
  .popup-tag-row .popup-tag{margin-bottom:0;}
  .popup-id{font-size:10px; color:var(--muted); font-weight:600;}
  .popup-total-row{font-weight:700; border-top:1px solid var(--line); padding-top:4px; margin-top:4px; color:var(--navy);}
</style>
</head>
<body>
  <div class="topbar">
    <a class="topbar-home" href="../">Intranet</a>
    <nav class="breadcrumb"><a href="./">Customer Summary</a> &rsaquo; Lane Analysis</nav>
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
      var KEY = 'customer-summary-lanes-filters-collapsed';
      function setCollapsed(collapsed) {
        header.classList.toggle('collapsed', collapsed);
        btn.title = collapsed ? 'Show filters' : 'Hide filters';
        btn.setAttribute('aria-label', btn.title);
        try { localStorage.setItem(KEY, collapsed ? '1' : '0'); } catch (e) { /* private mode - fine to skip */ }
        // The map/table area below grows or shrinks with the header; let Leaflet re-measure.
        setTimeout(function () { try { if (typeof map !== 'undefined' && map.invalidateSize) map.invalidateSize(); } catch (e) {} }, 60);
      }
      btn.addEventListener('click', function () { setCollapsed(!header.classList.contains('collapsed')); });
      try { if (localStorage.getItem(KEY) === '1') setCollapsed(true); } catch (e) { /* ignore */ }
    })();
    </script>
    <div class="controls">
      <div class="control-group" id="filterSelectionsGroup">
        <div style="display:flex; align-items:center; justify-content:space-between; width:100%; gap:8px;">
          <span class="control-group-label">Customer Selections</span>
          <button id="resetSelectionsBtn" title="Reset origin, Bill To, Commodity and Destination back to their original state" style="background:none; border:none; color:var(--amber); font-size:9px; text-transform:uppercase; letter-spacing:.05em; text-decoration:underline; cursor:pointer; font-family:inherit; padding:0;">Reset</button>
        </div>
        <div class="control-group-row">
          <div class="columns-filter">
            <button class="columns-btn" id="originBtn">Origin: Select&hellip; &#9662;</button>
            <div class="columns-panel align-left" id="originPanel">
              <div class="columns-panel-actions">
                <button id="originAllBtn">Select all</button>
                <button id="originNoneBtn">Clear</button>
              </div>
              <div id="originOptions"></div>
            </div>
          </div>
        </div>
        <div class="control-group-row">
          <div class="columns-filter">
            <button class="columns-btn" id="billtoBtn">Bill To: All &#9662;</button>
            <div class="columns-panel align-left" id="billtoPanel">
              <div class="columns-panel-actions">
                <button id="billtoAllBtn">Select all</button>
                <button id="billtoNoneBtn">Clear</button>
              </div>
              <div id="billtoOptions"></div>
            </div>
          </div>
        </div>
        <div class="control-group-row">
          <div class="columns-filter">
            <button class="columns-btn" id="commodityBtn">Commodity: All &#9662;</button>
            <div class="columns-panel align-left" id="commodityPanel">
              <div class="columns-panel-actions">
                <button id="commodityAllBtn">Select all</button>
                <button id="commodityNoneBtn">Clear</button>
              </div>
              <div id="commodityOptions"></div>
            </div>
          </div>
        </div>
        <div class="control-group-row">
          <div class="columns-filter">
            <button class="columns-btn" id="regionBtn">Region: All &#9662;</button>
            <div class="columns-panel align-left" id="regionPanel">
              <div class="columns-panel-actions">
                <button id="regionAllBtn">Select all</button>
                <button id="regionNoneBtn">Clear</button>
              </div>
              <div id="regionOptions"></div>
            </div>
          </div>
          <div class="columns-filter">
            <button class="columns-btn" id="destBtn">Destination: All &#9662;</button>
            <div class="columns-panel align-left" id="destPanel" style="max-height:none;overflow:visible;width:max-content;min-width:300px;max-width:92vw;">
              <div class="columns-panel-actions">
                <button id="destAllBtn">Select all</button>
                <button id="destNoneBtn">Clear</button>
              </div>
              <input type="search" id="destSearch" placeholder="Search name, street or city&hellip;" autocomplete="off" style="width:100%;box-sizing:border-box;margin:4px 0;padding:4px 6px;font:inherit;font-size:11.5px;">
              <div id="destHint" style="font-size:10.5px;color:#667389;margin-bottom:2px;"></div>
              <div id="destOptions" style="max-height:340px;overflow-y:auto;overflow-x:hidden;"></div>
            </div>
          </div>
        </div>
      </div>
      <div class="control-group" id="dateSelectionsGroup">
        <span class="control-group-label">Date Selections</span>
        <div class="control-group-row">
          <div class="seg" id="yearSeg">
            <button data-year="all" class="active">All Data</button>
            <!-- Prior-year/current-year(YTD) buttons are inserted here by
                 setupYearButtons() below, computed from today's date so this
                 never needs hand-editing at year-end. -->
            <button id="customRangeBtn">Custom Range</button>
          </div>
          <div class="date-range-box" id="dateRangeBox" style="display:none;">
            <input type="date" id="rangeStart" class="date-input">
            <span class="date-range-sep">to</span>
            <input type="date" id="rangeEnd" class="date-input">
            <button class="pick-btn" id="applyRangeBtn">Apply</button>
            <button class="small-btn" id="cancelRangeBtn">&#10005;</button>
          </div>
        </div>
        <div class="control-group-row">
          <select id="monthSelect" class="month-select">
            <option value="all">All Months</option>
            <option value="1">January</option>
            <option value="2">February</option>
            <option value="3">March</option>
            <option value="4">April</option>
            <option value="5">May</option>
            <option value="6">June</option>
            <option value="7">July</option>
            <option value="8">August</option>
            <option value="9">September</option>
            <option value="10">October</option>
            <option value="11">November</option>
            <option value="12">December</option>
          </select>
          <select id="quarterSelect" class="month-select">
            <option value="all">All Quarters</option>
            <option value="Q1">Q1 (Jan&ndash;Mar)</option>
            <option value="Q2">Q2 (Apr&ndash;Jun)</option>
            <option value="Q3">Q3 (Jul&ndash;Sep)</option>
            <option value="Q4">Q4 (Oct&ndash;Dec)</option>
          </select>
        </div>
      </div>
      <div class="control-group" id="currencyGroup">
        <span class="control-group-label">Currency</span>
        <div class="control-group-row">
          <div class="seg" id="currencySeg">
            <button data-currency="all" class="active">Both</button>
            <button data-currency="CAD">CA$</button>
            <button data-currency="USD">US$</button>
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
      <div class="control-group" id="metricGroup">
        <span class="control-group-label">Line Weight</span>
        <div class="control-group-row">
          <div class="seg" id="metricSeg">
            <button data-metric="Orders" class="active">Orders</button>
            <button data-metric="Revenue">Revenue</button>
            <button data-metric="Weight">Weight</button>
            <button data-metric="BilledMiles">Miles</button>
          </div>
        </div>
      </div>
      <div class="control-group" id="compareGroup">
        <span class="control-group-label">Compare</span>
        <div class="control-group-row">
          <div class="seg" id="compareSeg">
            <button data-compare="none" class="active">None</button>
            <button data-compare="yoy">YoY</button>
            <button data-compare="mom">MoM</button>
            <button data-compare="qtr">Qtr</button>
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
  <div class="body">
    <div id="map"></div>
    <div class="side">
      <div class="table-search">
        <div class="seg" id="laneExpandCollapseSeg" style="flex-shrink:0;">
          <button data-expand-action="all">+ All</button>
          <button data-expand-action="none">- All</button>
        </div>
        <div class="seg" id="laneGroupBySeg" style="flex-shrink:0;">
          <button data-group="billto">Bill To</button>
          <button data-group="customer" class="active">Customer</button>
          <button data-group="day">Day</button>
          <button data-group="month">Month</button>
          <button data-group="commodity">Commodity</button>
          <button data-group="region">Region</button>
        </div>
        <span id="laneChainNote" style="font-size:11px; color:#667389; align-self:center; max-width:420px;"></span>
        <div class="seg" id="laneOrdersGroupSeg" style="flex-shrink:0;display:none;">
          <button data-orders-group="commodity" class="active">By Commodity</button>
          <button data-orders-group="flat">List Orders</button>
        </div>
        <div class="columns-filter" id="tableColumnsFilter">
          <button class="columns-btn" id="columnsBtn">Columns &#9662;</button>
          <div class="columns-panel" id="columnsPanel">
            <div class="columns-panel-actions">
              <button id="columnsAllBtn">Select all</button>
              <button id="columnsNoneBtn">Clear</button>
            </div>
            <div id="columnsOptions"></div>
          </div>
        </div>
        <div class="seg" id="laneExportSeg" style="flex-shrink:0;">
          <button data-export="1">Export to Excel</button>
        </div>
      </div>
      <div class="compare-note" id="compareNote" style="display:none;"></div>
      <div class="table-wrap" id="tableWrap">
        <div class="empty-state">Select an origin above to see its lanes.</div>
      </div>
    </div>
  </div>

<script>
// ---- Minimal shared query-building logic, matching index.html/failures.html, so precise
// positions can be looked up from the same shared geocode cache. ----
const CA_POSTAL_RE = /^[A-Za-z]\d[A-Za-z]\s?\d[A-Za-z]\d$/;
const US_ZIP_RE = /^\d{5}(-\d{4})?$/;
function fixOLZeroTypo(p) {
  const compact = p.replace(/\s/g, '');
  if (compact.length === 6) {
    const chars = compact.split('');
    [1, 4].forEach(idx => { if (chars[idx] === 'O') chars[idx] = '0'; });
    return chars[0] + chars[1] + chars[2] + ' ' + chars[3] + chars[4] + chars[5];
  }
  return p;
}
function cleanPostal(raw) {
  const p = String(raw || '').trim();
  if (CA_POSTAL_RE.test(p)) return { postal: p.toUpperCase(), country: 'CA' };
  const fixed = fixOLZeroTypo(p);
  if (CA_POSTAL_RE.test(fixed)) return { postal: fixed.toUpperCase(), country: 'CA' };
  if (US_ZIP_RE.test(p)) return { postal: p, country: 'US' };
  return { postal: null, country: null };
}
function buildGeocodeQuery(street, city, province, postal) {
  const { postal: postalClean, country } = cleanPostal(postal);
  const parts = [];
  if (street) parts.push(String(street).trim());
  parts.push(String(city).trim());
  if (province) parts.push(String(province).trim());
  if (postalClean) {
    parts.push(postalClean);
    parts.push(country === 'US' ? 'USA' : 'Canada');
  } else {
    parts.push('Canada');
  }
  return parts.filter(Boolean).join(', ');
}

const MONTH_NAMES = ['','January','February','March','April','May','June','July','August','September','October','November','December'];
function fmtNum(n){ return Math.round(n).toLocaleString('en-US'); }
function fmtMoney(n){ return '$' + Math.round(n).toLocaleString('en-US'); }
function fmtRate(n){ return isFinite(n) ? '$' + n.toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2}) : '&mdash;'; }
function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }

// Distance unit toggle — data is always stored in miles; conversion only happens at display
// time, matching the same approach used on the main map.
let distanceUnit = 'mi'; // 'mi' | 'km'
const MILES_TO_KM = 1.60934;
function convertDistance(miles){ return distanceUnit === 'km' ? (miles || 0) * MILES_TO_KM : (miles || 0); }
function distanceUnitShort(){ return distanceUnit === 'km' ? 'Km' : 'Miles'; }
function distanceUnitShortSingular(){ return distanceUnit === 'km' ? 'Km' : 'Mile'; }
function fmtDistance(miles){ return fmtNum(convertDistance(miles)); }

let allRows = [];
let geoCache = {};
let geoOverrides = {}; // geocode query -> manually-corrected {lat,lon}, set on the Regions report's map
let selectedOrigins = new Set(); // empty = nothing chosen yet (shows the empty state), unlike Bill To/Commodity where empty means "all deselected"
let currentMetric = 'Orders';
let currentLanes = [];
let currentLaneCount = 0; // distinct destination lanes in the table — folded into the stat bar as "Destination Lanes" (the standalone count box above the table was removed)
let sortKey = 'name';
let sortDir = 1;
let laneLayers = {}; // consigneeId -> {line, marker}

// The Date Selections row only ever offers "last year" (a full year) and
// "this year" (YTD) as quick-pick buttons alongside "All Data" -- computed
// from today's date rather than hardcoded, so Jan 1 rolls both forward on
// their own instead of leaving a stale year sitting in the UI.
const CUR_YEAR = new Date().getUTCFullYear();
const PREV_YEAR = CUR_YEAR - 1;
// Date / currency filter state — same semantics as the main map.
let currentYear = 'all';
let currentMonth = 'all';
let currentQuarter = 'all'; // 'all' | 'Q1' | 'Q2' | 'Q3' | 'Q4' — mutually exclusive with currentMonth
const QUARTER_MONTHS = {Q1:[1,2,3], Q2:[4,5,6], Q3:[7,8,9], Q4:[10,11,12]};
function activeMonthsList(){
  if (currentQuarter !== 'all') return QUARTER_MONTHS[currentQuarter];
  if (currentMonth !== 'all') return [Number(currentMonth)];
  return null;
}
let dateRangeActive = false;
let dateRangeStart = null;
let dateRangeEnd = null;
let currentCurrency = 'all';
let compareMode = 'none'; // 'none' | 'yoy' | 'mom'
let MASTER_ORIGINS = []; // never narrowed - the full origin list, built once at load
let MASTER_BILLTOS = []; // never narrowed - the full Bill To list
let MASTER_COMMODITIES = []; // never narrowed - the full commodity list
let ALL_BILLTOS = [];
let selectedBillTos = new Set();
let ALL_COMMODITIES = []; // list of {code, label}
let selectedCommodities = new Set();

// ---- Destination Region (Ontario operating regions, matching a trucking-operations reference
// map rather than Government of Ontario administrative boundaries) - same classification logic
// as regions.html/failures.html, kept in sync by hand. ----
const DEST_REGIONS = ['Central Ontario', 'GTA', 'Eastern Ontario', 'Northern Ontario', 'Western Ontario', 'United States', 'Other'];
let selectedRegions = new Set(DEST_REGIONS); // default: all selected = no filter
// ---- Destination (consignee) filter: any set of receiving customers, keyed by Consignee ID. All selected = no filter. ----
let MASTER_DESTS = [];            // [{id, label, hay}] every consignee in the orders
let selectedDests = new Set();
function isDestFiltered(){ return MASTER_DESTS.length > 0 && selectedDests.size < MASTER_DESTS.length; }
function destMatches(r){ return selectedDests.has(r['Consignee ID'] || ''); }
function isRegionFiltered(){ return selectedRegions.size < DEST_REGIONS.length; }
// Named-municipality lookup, keyed by city name (lowercase) - the authoritative source of
// classification wherever the destination city is on this list, matching an operational
// trucking-regions map rather than pure lat/lon. This deliberately puts some cities in a
// region that plain geography wouldn't (Hamilton/Niagara/Woodstock/London/Sarnia/Windsor are
// Western Ontario despite being close to or west of the GTA; Peterborough is Eastern Ontario
// even though it sits geographically closer to Central). A city not on this list falls back to
// the lat/lon bounding logic below.
const ONTARIO_CITY_REGION = {
  // GTA - City of Toronto, Peel, York, Durham, Halton
  'toronto':'GTA','north york':'GTA','scarborough':'GTA','etobicoke':'GTA','east york':'GTA','york':'GTA',
  'mississauga':'GTA','brampton':'GTA','caledon':'GTA',
  'vaughan':'GTA','markham':'GTA','richmond hill':'GTA','aurora':'GTA','newmarket':'GTA','king city':'GTA','king':'GTA',
  'whitchurch-stouffville':'GTA','stouffville':'GTA','east gwillimbury':'GTA','georgina':'GTA',
  'pickering':'GTA','ajax':'GTA','whitby':'GTA','oshawa':'GTA','clarington':'GTA','bowmanville':'GTA','courtice':'GTA',
  'newcastle':'GTA','uxbridge':'GTA','scugog':'GTA','port perry':'GTA','brock':'GTA','beaverton':'GTA',
  'oakville':'GTA','burlington':'GTA','milton':'GTA','halton hills':'GTA','georgetown':'GTA','acton':'GTA',
  'orangeville':'GTA',
  // Eastern Ontario - Peterborough, Kawartha Lakes, Northumberland, Hastings, Belleville, PEC,
  // Lennox & Addington, Frontenac, Kingston, Leeds & Grenville, Lanark, Renfrew, Ottawa,
  // Prescott-Russell, SDG
  'peterborough':'Eastern Ontario','lakefield':'Eastern Ontario','havelock':'Eastern Ontario','apsley':'Eastern Ontario',
  'kawartha lakes':'Eastern Ontario','fenelon falls':'Eastern Ontario','bobcaygeon':'Eastern Ontario',
  'cobourg':'Eastern Ontario','port hope':'Eastern Ontario','colborne':'Eastern Ontario','brighton':'Eastern Ontario',
  'campbellford':'Eastern Ontario','warkworth':'Eastern Ontario',
  'belleville':'Eastern Ontario','trenton':'Eastern Ontario','quinte west':'Eastern Ontario','tweed':'Eastern Ontario',
  'madoc':'Eastern Ontario','marmora':'Eastern Ontario','bancroft':'Eastern Ontario',
  'picton':'Eastern Ontario','prince edward county':'Eastern Ontario',
  'napanee':'Eastern Ontario','deseronto':'Eastern Ontario','bath':'Eastern Ontario',
  'kingston':'Eastern Ontario','gananoque':'Eastern Ontario',
  'brockville':'Eastern Ontario','prescott':'Eastern Ontario','smiths falls':'Eastern Ontario','merrickville':'Eastern Ontario',
  'perth':'Eastern Ontario','carleton place':'Eastern Ontario','almonte':'Eastern Ontario',
  'arnprior':'Eastern Ontario','renfrew':'Eastern Ontario','pembroke':'Eastern Ontario','petawawa':'Eastern Ontario',
  'deep river':'Eastern Ontario','barrys bay':'Eastern Ontario','chalk river':'Eastern Ontario',
  'ottawa':'Eastern Ontario','kanata':'Eastern Ontario','orleans':'Eastern Ontario','nepean':'Eastern Ontario',
  'gloucester':'Eastern Ontario','stittsville':'Eastern Ontario','manotick':'Eastern Ontario','barrhaven':'Eastern Ontario',
  'cornwall':'Eastern Ontario','alexandria':'Eastern Ontario','hawkesbury':'Eastern Ontario','rockland':'Eastern Ontario',
  'casselman':'Eastern Ontario','winchester':'Eastern Ontario','morrisburg':'Eastern Ontario','iroquois':'Eastern Ontario',
  // Central Ontario - Simcoe County, Barrie, Orillia, Muskoka, Haliburton
  'barrie':'Central Ontario','orillia':'Central Ontario','midland':'Central Ontario','penetanguishene':'Central Ontario',
  'collingwood':'Central Ontario','wasaga beach':'Central Ontario','stayner':'Central Ontario','elmvale':'Central Ontario',
  'lindsay':'Central Ontario',
  'alliston':'Central Ontario','angus':'Central Ontario','bradford':'Central Ontario','innisfil':'Central Ontario',
  'new tecumseth':'Central Ontario','bradford west gwillimbury':'Central Ontario',
  'springwater':'Central Ontario','essa':'Central Ontario','clearview':'Central Ontario','oro-medonte':'Central Ontario',
  'ramara':'Central Ontario','severn':'Central Ontario','tay':'Central Ontario','tiny':'Central Ontario',
  'adjala-tosorontio':'Central Ontario',
  'huntsville':'Central Ontario','bracebridge':'Central Ontario','gravenhurst':'Central Ontario','port carling':'Central Ontario',
  'bala':'Central Ontario','baysville':'Central Ontario','dorset':'Central Ontario','muskoka':'Central Ontario',
  'muskoka lakes':'Central Ontario','georgian bay':'Central Ontario','lake of bays':'Central Ontario',
  'haliburton':'Central Ontario','minden':'Central Ontario','carnarvon':'Central Ontario','minden hills':'Central Ontario',
  'dysart et al':'Central Ontario','highlands east':'Central Ontario','algonquin highlands':'Central Ontario',
  // Western Ontario - Hamilton, Niagara, Brant, Waterloo, Wellington, Dufferin, Haldimand,
  // Norfolk, Oxford, Perth, Middlesex, London, Elgin, Chatham-Kent, Lambton, Essex, Huron,
  // Grey, Bruce
  'hamilton':'Western Ontario','stoney creek':'Western Ontario','ancaster':'Western Ontario','dundas':'Western Ontario',
  'waterdown':'Western Ontario','flamborough':'Western Ontario',
  'niagara falls':'Western Ontario','st catharines':'Western Ontario','st. catharines':'Western Ontario','welland':'Western Ontario',
  'fort erie':'Western Ontario','niagara-on-the-lake':'Western Ontario','thorold':'Western Ontario','grimsby':'Western Ontario',
  'lincoln':'Western Ontario','pelham':'Western Ontario','west lincoln':'Western Ontario','port colborne':'Western Ontario',
  'wainfleet':'Western Ontario',
  'brantford':'Western Ontario','paris':'Western Ontario','brant':'Western Ontario','burford':'Western Ontario',
  'cambridge':'Western Ontario','kitchener':'Western Ontario','waterloo':'Western Ontario','elmira':'Western Ontario',
  'new hamburg':'Western Ontario',
  'guelph':'Western Ontario','fergus':'Western Ontario','elora':'Western Ontario','centre wellington':'Western Ontario',
  'erin':'Western Ontario','rockwood':'Western Ontario',
  'shelburne':'Western Ontario','grand valley':'Western Ontario',
  'hagersville':'Western Ontario','caledonia':'Western Ontario','dunnville':'Western Ontario',
  'simcoe':'Western Ontario','delhi':'Western Ontario','port dover':'Western Ontario','tillsonburg':'Western Ontario',
  'woodstock':'Western Ontario','ingersoll':'Western Ontario','tavistock':'Western Ontario',
  'stratford':'Western Ontario','st marys':'Western Ontario','st. marys':'Western Ontario','mitchell':'Western Ontario',
  'listowel':'Western Ontario','milverton':'Western Ontario',
  'london':'Western Ontario','st thomas':'Western Ontario','st. thomas':'Western Ontario','strathroy':'Western Ontario',
  'dorchester':'Western Ontario','lucan':'Western Ontario','aylmer':'Western Ontario',
  'chatham':'Western Ontario','chatham-kent':'Western Ontario','wallaceburg':'Western Ontario','tilbury':'Western Ontario',
  'blenheim':'Western Ontario','ridgetown':'Western Ontario',
  'sarnia':'Western Ontario','petrolia':'Western Ontario','corunna':'Western Ontario','point edward':'Western Ontario',
  'forest':'Western Ontario',
  'windsor':'Western Ontario','tecumseh':'Western Ontario','lasalle':'Western Ontario','amherstburg':'Western Ontario',
  'leamington':'Western Ontario','kingsville':'Western Ontario','essex':'Western Ontario','belle river':'Western Ontario',
  'goderich':'Western Ontario','clinton':'Western Ontario','seaforth':'Western Ontario','wingham':'Western Ontario',
  'exeter':'Western Ontario',
  'owen sound':'Western Ontario','hanover':'Western Ontario','wiarton':'Western Ontario','southampton':'Western Ontario',
  'kincardine':'Western Ontario','port elgin':'Western Ontario','saugeen shores':'Western Ontario','walkerton':'Western Ontario',
  'durham':'Western Ontario','meaford':'Western Ontario','thornbury':'Western Ontario','markdale':'Western Ontario',
  'mount forest':'Western Ontario','arthur':'Western Ontario','harriston':'Western Ontario','palmerston':'Western Ontario',
  'minto':'Western Ontario',
  // Northern Ontario - Algoma, Cochrane, Manitoulin, Nipissing, Parry Sound, Sudbury,
  // Timiskaming, Thunder Bay, Kenora, Rainy River
  'sudbury':'Northern Ontario','greater sudbury':'Northern Ontario','north bay':'Northern Ontario',
  'sault ste marie':'Northern Ontario','sault ste. marie':'Northern Ontario',
  'timmins':'Northern Ontario','thunder bay':'Northern Ontario','kenora':'Northern Ontario','dryden':'Northern Ontario',
  'elliot lake':'Northern Ontario','espanola':'Northern Ontario','manitoulin':'Northern Ontario','gore bay':'Northern Ontario',
  'little current':'Northern Ontario',
  'parry sound':'Northern Ontario','sturgeon falls':'Northern Ontario','mattawa':'Northern Ontario',
  'temiskaming shores':'Northern Ontario','new liskeard':'Northern Ontario','kirkland lake':'Northern Ontario',
  'cochrane':'Northern Ontario','moosonee':'Northern Ontario','hearst':'Northern Ontario','kapuskasing':'Northern Ontario',
  'chapleau':'Northern Ontario',
  'wawa':'Northern Ontario','marathon':'Northern Ontario','terrace bay':'Northern Ontario','nipigon':'Northern Ontario',
  'red lake':'Northern Ontario','sioux lookout':'Northern Ontario','fort frances':'Northern Ontario',
  'rainy river':'Northern Ontario','atikokan':'Northern Ontario',
  'blind river':'Northern Ontario','iron bridge':'Northern Ontario','thessalon':'Northern Ontario',
};
// country comes from cleanPostal(postal).country - 'US' vs 'CA' is decided by postal/zip code
// format, which is far more reliable than a lat/lon bounding box (US destinations near the
// border easily fall inside the same lat/lon range used for southern/eastern Ontario).
function classifyDestRegion(city, lat, lon, country){
  if (country === 'US') return 'United States';
  const named = ONTARIO_CITY_REGION[String(city || '').trim().toLowerCase()];
  if (named) return named;
  // Fallback for any city not in the named-municipality list above, using rough geography.
  if (lat == null || lon == null) return 'Other';
  if (lat < 41.5 || lat > 57 || lon < -95.5 || lon > -74) return 'Other';
  if (lat >= 45.6) return 'Northern Ontario';
  if (lat >= 43.2 && lat <= 44.1 && lon >= -80.05 && lon <= -78.9) return 'GTA';
  if (lon >= -78.3) return 'Eastern Ontario';
  if (lat >= 44.0) return 'Central Ontario';
  return 'Western Ontario';
}
function regionMatches(r){ return selectedRegions.size === DEST_REGIONS.length || selectedRegions.has(r.DestRegion); }
function isBillToFiltered(){ return selectedBillTos.size < ALL_BILLTOS.length; }
function isCommodityFiltered(){ return selectedCommodities.size < ALL_COMMODITIES.length; }

const map = L.map('map', {zoomControl:false}).setView([44.5, -79.5], 6);
L.control.zoom({ position: 'bottomright' }).addTo(map);
let streetLayer = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
  subdomains:'abc', attribution:'&copy; OpenStreetMap contributors', maxZoom:18,
}).addTo(map);

// Light shaded circles giving a rough visual sense of each Ontario region's general area - these
// are approximate orientation guides only, not precise boundaries matching the lat/lon
// classification logic in classifyDestRegion() exactly. Non-interactive so they never intercept
// clicks meant for lane/origin markers underneath them.
const REGION_SHADING = [
  { name: 'Central Ontario', lat: 44.2, lon: -79.3, radiusKm: 130, color: '#e8964a' },
  { name: 'GTA', lat: 43.75, lon: -79.4, radiusKm: 42, color: '#1f9e8c' },
  { name: 'Eastern Ontario', lat: 45.1, lon: -75.8, radiusKm: 140, color: '#3f8f5f' },
  { name: 'Northern Ontario', lat: 48.5, lon: -83.5, radiusKm: 320, color: '#5f7fb8' },
  { name: 'Western Ontario', lat: 42.9, lon: -81.5, radiusKm: 100, color: '#a85f9e' },
];
const regionShadingLayer = L.layerGroup().addTo(map);
REGION_SHADING.forEach(region => {
  L.circle([region.lat, region.lon], {
    radius: region.radiusKm * 1000, // Leaflet circle radius is in meters
    color: region.color,
    weight: 1,
    opacity: 0.35,
    fillColor: region.color,
    fillOpacity: 0.08,
    interactive: false,
  }).addTo(regionShadingLayer);
  L.marker([region.lat, region.lon], {
    icon: L.divIcon({
      className: 'region-label',
      html: `<div style="color:${esc(region.color)}; font-weight:700; font-size:11px; text-shadow:0 0 3px #fff, 0 0 3px #fff, 0 0 3px #fff;">${esc(region.name)}</div>`,
      iconSize: [140, 16],
      iconAnchor: [70, 8],
    }),
    interactive: false,
  }).addTo(regionShadingLayer);
});
let satelliteLayer = null;
let satelliteRoadsLayer = null;
let satelliteLabelsLayer = null;
function setBasemap(mode){
  if (mode === 'satellite') {
    if (streetLayer) map.removeLayer(streetLayer);
    if (!satelliteLayer) {
      satelliteLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
        attribution: 'Tiles &copy; Esri &mdash; Source: Esri, Maxar, Earthstar Geographics, and the GIS User Community',
        maxZoom: 19,
      });
    }
    if (!satelliteRoadsLayer) {
      satelliteRoadsLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Transportation/MapServer/tile/{z}/{y}/{x}', {
        maxZoom: 19,
      });
    }
    if (!satelliteLabelsLayer) {
      satelliteLabelsLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}', {
        maxZoom: 19,
      });
    }
    satelliteLayer.addTo(map);
    satelliteRoadsLayer.addTo(map);
    satelliteLabelsLayer.addTo(map);
  } else {
    if (satelliteLayer) map.removeLayer(satelliteLayer);
    if (satelliteRoadsLayer) map.removeLayer(satelliteRoadsLayer);
    if (satelliteLabelsLayer) map.removeLayer(satelliteLabelsLayer);
    streetLayer.addTo(map);
  }
}
document.getElementById('basemapSeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.basemap) return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  setBasemap(e.target.dataset.basemap);
});
let originMarkers = [];
const laneLayerGroup = L.layerGroup().addTo(map);

function entityCoords(query){
  const c = geoOverrides[query] || geoCache[query];
  return c ? [c.lat, c.lon] : null;
}

async function init(){
  const [rowsRes, cacheRes, overridesRes, geoOverridesRes] = await Promise.all([
    fetch('api/rows.php'), fetch('api/geocode-cache.php'), fetch('api/region-overrides.php'), fetch('api/geo-overrides.php'),
  ]);
  allRows = await rowsRes.json();
  geoCache = await cacheRes.json();
  geoOverrides = await geoOverridesRes.json(); // geocode query -> manually-corrected {lat,lon}, set on the Regions report's map
  const regionOverrides = await overridesRes.json(); // Consignee ID -> manually-set region, from the Geocode Status page

  // Precompute each row's destination region once (rather than on every filter check) - looks up
  // the destination's geocoded lat/lon and classifies it into an Ontario quadrant, or "Other" if
  // not yet geocoded or outside Ontario entirely. A manual override for that customer (set on
  // the Geocode Status page) always wins over the automatic lat/lon classification.
  allRows.forEach(r => {
    const destQuery = buildGeocodeQuery(r['Consignee Street Address'], r['Consignee City'], r['Consignee Province'], r['Consignee Postal']);
    const coords = entityCoords(destQuery);
    const { country } = cleanPostal(r['Consignee Postal']);
    r.DestRegion = regionOverrides[r['Consignee ID']] || classifyDestRegion(r['Consignee City'], coords ? coords[0] : null, coords ? coords[1] : null, country);
  });

  const origins = new Map();
  allRows.forEach(r => {
    if (!r['Shipper ID']) return;
    if (!origins.has(r['Shipper ID'])) {
      origins.set(r['Shipper ID'], {
        id: r['Shipper ID'], name: r['Shipper'], city: r['Shipper City'],
        query: buildGeocodeQuery(r['Shipper Street Address'], r['Shipper City'], r['Shipper Province'], r['Shipper Postal']),
      });
    }
  });
  MASTER_ORIGINS = [...origins.values()].sort((a, b) => a.name.localeCompare(b.name));
  rebuildOriginOptions(null); // null = no narrowing yet, show every origin

  const billtoSet = new Set();
  const commodityMap = new Map(); // code -> label
  allRows.forEach(r => {
    if (r['Bill To']) billtoSet.add(r['Bill To']);
    if (r['CommodityCode'] && !commodityMap.has(r['CommodityCode'])) {
      commodityMap.set(r['CommodityCode'], r['CommodityCode'] + (r['CommodityDescription'] ? ' - ' + r['CommodityDescription'] : ''));
    }
  });
  MASTER_BILLTOS = [...billtoSet].sort();
  MASTER_COMMODITIES = [...commodityMap.entries()].map(([code, label]) => ({code, label})).sort((a, b) => a.label.localeCompare(b.label));
  ALL_BILLTOS = MASTER_BILLTOS;
  selectedBillTos = new Set(ALL_BILLTOS);
  ALL_COMMODITIES = MASTER_COMMODITIES;
  selectedCommodities = new Set(ALL_COMMODITIES.map(c => c.code));
  renderBilltoOptions();
  renderCommodityOptions();
  updateBilltoButtonLabel();
  updateCommodityButtonLabel();

  const destMap = new Map();
  allRows.forEach(r => {
    const id = r['Consignee ID'] || '';
    if (destMap.has(id)) return;
    const nm = r['Consignee'] || (id ? id : '(no consignee)');
    const where = [r['Consignee Street Address'], r['Consignee City']].filter(Boolean).join(', ');
    const label = (id || '(no ID)') + ' \u2014 ' + nm + (where ? ' \u2014 ' + where : '');
    destMap.set(id, {id, label, name: nm, hay: label.toLowerCase()});
  });
  MASTER_DESTS = [...destMap.values()].sort((a, b) => a.label.localeCompare(b.label));
  selectedDests = new Set(MASTER_DESTS.map(d => d.id));
  renderDestOptions();
  updateDestButtonLabel();

  updateSubtitle();
  updateStatBar();
}

function getRowYear(r){
  const d = new Date(r['Delivery Date Only']);
  return isNaN(d.getTime()) ? null : d.getUTCFullYear();
}
function getRowMonth(r){
  if (r['Delivery Month Only']) return r['Delivery Month Only'];
  const d = new Date(r['Delivery Date Only']);
  return isNaN(d.getTime()) ? null : (d.getUTCMonth() + 1);
}

function getYtdCutoffMonth(yearToCheck){
  // Only applies when the SPECIFIC year actually being evaluated - the primary selection's year,
  // or an override's year when checking a comparison period - is the current real-world year
  // (i.e., genuinely "YTD"). Must use the year actually being checked here, not always the
  // primary selection's year: for a comparison like QoQ on Q1 2026, the override often lands in
  // a DIFFERENT year (Q4 2025) than the primary selection (2026) - applying 2026's cutoff to
  // 2025's data would incorrectly exclude all of Q4 2025 (Oct/Nov/Dec, all past the Aug cutoff),
  // even though that data has nothing to do with 2026 being partway through the year.
  const thisYear = new Date().getUTCFullYear();
  const y = yearToCheck !== undefined ? yearToCheck : currentYear;
  if (y !== 'all' && Number(y) === thisYear) {
    return new Date().getUTCMonth() + 1;
  }
  return null;
}
// Builds the "last year" / "this year YTD" buttons from CUR_YEAR/PREV_YEAR
// rather than hand-coding specific years, so the Date Selections row rolls
// forward on its own every January instead of needing a code change.
function setupYearButtons(){
  const seg = document.getElementById('yearSeg');
  const customBtn = document.getElementById('customRangeBtn');
  const prevBtn = document.createElement('button');
  prevBtn.dataset.year = String(PREV_YEAR);
  prevBtn.textContent = String(PREV_YEAR);
  const curBtn = document.createElement('button');
  curBtn.dataset.year = String(CUR_YEAR);
  curBtn.textContent = `${CUR_YEAR} YTD`;
  seg.insertBefore(prevBtn, customBtn);
  seg.insertBefore(curBtn, customBtn);
}

let narrowingOptions = false;
function rowMatchesFilters(r, override, exclude){
  if (currentCurrency !== 'all') {
    const wantCurrency = currentCurrency === 'CAD' ? 'CA$' : 'US$';
    if (r['Currency'] !== wantCurrency) return false;
  }
  if (exclude !== 'billto' && isBillToFiltered() && !selectedBillTos.has(r['Bill To'])) return false;
  if (exclude !== 'commodity' && isCommodityFiltered() && !selectedCommodities.has(r['CommodityCode'])) return false;
  // While the other picklists' options are being narrowed, an emptied Region/Destination (Clear) counts as
  // "no constraint" so clearing one picklist doesn't wipe out the Origin / Bill To / Commodity selections.
  if (isRegionFiltered() && !(narrowingOptions && selectedRegions.size === 0) && !regionMatches(r)) return false;
  if (isDestFiltered() && !(narrowingOptions && selectedDests.size === 0) && !destMatches(r)) return false;
  if (!override && dateRangeActive) {
    const d = new Date(r['Delivery Date Only']);
    if (isNaN(d.getTime())) return false;
    if (dateRangeStart && d < dateRangeStart) return false;
    if (dateRangeEnd && d > dateRangeEnd) return false;
    return true;
  }
  const y = override ? override.year : currentYear;
  const months = override ? override.months : activeMonthsList();
  if (y !== 'all') {
    const rowY = getRowYear(r);
    if (String(rowY) !== String(y)) return false;
    const cutoffMonth = getYtdCutoffMonth(y);
    if (cutoffMonth != null) {
      const rowM = getRowMonth(r);
      if (rowM > cutoffMonth) return false;
    }
  }
  if (months) {
    const rowM = getRowMonth(r);
    if (!months.includes(rowM)) return false;
  }
  return true;
}

function getCompareValidation(){
  if (compareMode === 'yoy') {
    if (dateRangeActive) return 'Custom date ranges cannot be compared YoY \u2014 pick a specific year instead.';
    if (currentYear === 'all') return 'Select a specific year (not "All Data") to enable Year-over-Year comparison.';
    return null;
  }
  if (compareMode === 'mom') {
    if (dateRangeActive) return 'Custom date ranges cannot be compared MoM \u2014 pick a specific year and month instead.';
    if (currentYear === 'all') return 'Select a specific year to enable Month-over-Month comparison.';
    if (currentMonth === 'all') return 'Select a specific month (not a quarter) to enable Month-over-Month comparison.';
    return null;
  }
  if (compareMode === 'qtr') {
    if (dateRangeActive) return 'Custom date ranges cannot be compared quarter-over-quarter \u2014 pick a specific year and quarter instead.';
    if (currentYear === 'all') return 'Select a specific year to enable Quarter-over-Quarter comparison.';
    if (currentQuarter === 'all') return 'Select a specific quarter (not a month) to enable Quarter-over-Quarter comparison.';
    return null;
  }
  return null;
}

function getComparisonOverride(){
  if (compareMode === 'yoy') {
    // activeMonthsList() only reflects an explicit month/quarter pick - for a bare "2026 YTD"
    // selection (no month/quarter chosen) it returns null, meaning "no month restriction" on the
    // prior year. Combined with getYtdCutoffMonth() only ever applying its cutoff to the actual
    // current real-world year (by design - see its own comment), a plain YTD YoY compare would
    // otherwise pull in ALL 12 months of the prior year instead of just Jan-through-the-same-
    // cutoff-month, so e.g. "2026 YTD" (Jan-Sep so far) vs 2025 would wrongly include Oct-Dec
    // 2025 too - showing up as day/lane groups with prior-year-only data and no 2026 counterpart,
    // which looks like the report is somehow comparing against dates that haven't happened yet.
    // So when there's no explicit month/quarter, cap the prior year at the same YTD cutoff month
    // the current year itself is using.
    let months = activeMonthsList();
    if (!months) {
      const ytdCutoff = getYtdCutoffMonth(currentYear);
      if (ytdCutoff != null) months = Array.from({length: ytdCutoff}, (_, i) => i + 1);
    }
    return { year: String(Number(currentYear) - 1), months };
  }
  if (compareMode === 'mom') {
    // Compares the selected month against the SAME month one year prior (e.g. March 2026 vs
    // March 2025) - not the immediately preceding month. Matches how Year mode already compares
    // like-for-like periods a year apart, just at month granularity.
    return { year: String(Number(currentYear) - 1), months: [Number(currentMonth)] };
  }
  if (compareMode === 'qtr') {
    // Compares the selected quarter against the SAME quarter one year prior (e.g. Q1 2026 vs
    // Q1 2025) - not the immediately preceding quarter. Same reasoning as MoM above.
    return { year: String(Number(currentYear) - 1), months: QUARTER_MONTHS[currentQuarter] };
  }
  return null;
}

// A specific, human-readable label for whatever period is actually being compared against -
// "2025" for YoY, "Jul 2025" for MoM, "Q1 2025" for QoQ - rather than a generic "Prior Year"/
// "Prior Month"/"Prior Qtr" placeholder that doesn't say which one.
function getComparisonPeriodLabel(){
  const override = getComparisonOverride();
  if (!override) return 'Prior';
  if (compareMode === 'yoy') return override.year;
  if (compareMode === 'mom') return MONTH_NAMES[override.months[0]] + ' ' + override.year;
  if (compareMode === 'qtr') {
    const qKey = Object.keys(QUARTER_MONTHS).find(q => QUARTER_MONTHS[q].join(',') === override.months.join(','));
    return (qKey || 'Prior Qtr') + ' ' + override.year;
  }
  return 'Prior';
}

function mergeLanesForCompare(current, prior){
  const priorById = new Map(prior.map(l => [l.id, l]));
  const usedPriorIds = new Set();
  const merged = current.map(l => {
    const p = priorById.get(l.id);
    if (p) usedPriorIds.add(l.id);
    return Object.assign({}, l, { prior: p || null });
  });
  // Destinations that existed in the PRIOR period but not the current one still show up (with
  // zeroed current values) rather than silently disappearing — a lane that dropped to zero is
  // exactly the kind of thing this comparison should surface, not hide.
  prior.forEach(p => {
    if (!usedPriorIds.has(p.id)) {
      merged.push({
        id: p.id, name: p.name, city: p.city, street: p.street, query: p.query,
        Orders: 0, Revenue: 0, Weight: 0, BilledMiles: 0, Fuel: 0, Acc: 0, TaxOut: 0, STax: 0,
        prior: p,
      });
    }
  });
  return merged;
}

function deltaPct(curVal, priorVal){
  curVal = curVal || 0; priorVal = priorVal || 0;
  if (priorVal === 0 && curVal === 0) return {text: '\u2014', cls: 'delta-flat'};
  if (priorVal === 0) return {text: 'New', cls: 'delta-new'};
  if (curVal === 0) return {text: 'Lost', cls: 'delta-neg'};
  const pct = ((curVal - priorVal) / priorVal) * 100;
  const sign = pct > 0 ? '+' : '';
  const cls = pct > 0.5 ? 'delta-pos' : (pct < -0.5 ? 'delta-neg' : 'delta-flat');
  return {text: `${sign}${pct.toFixed(0)}%`, cls};
}

// Numeric percentage-change value, for sorting the Delta columns - separate from deltaPct()'s
// display text ("New"/"Lost"/"+12%") since a sort needs an actual number to order by. "New"
// (prior was zero) sorts as the largest possible increase; "Lost" (current is zero) as exactly
// -100%, matching what "Lost" means numerically.
function deltaSortValue(curVal, priorVal){
  curVal = curVal || 0; priorVal = priorVal || 0;
  if (priorVal === 0 && curVal === 0) return 0;
  if (priorVal === 0) return Infinity;
  if (curVal === 0) return -100;
  return ((curVal - priorVal) / priorVal) * 100;
}

function aggregateLanesForOrigin(originId, override){
  const rows = allRows.filter(r => r['Shipper ID'] === originId && rowMatchesFilters(r, override));
  const byConsignee = new Map();
  rows.forEach(r => {
    const id = r['Consignee ID'];
    if (!byConsignee.has(id)) {
      byConsignee.set(id, {
        id, name: r['Consignee'], city: r['Consignee City'], street: r['Consignee Street Address'],
        query: buildGeocodeQuery(r['Consignee Street Address'], r['Consignee City'], r['Consignee Province'], r['Consignee Postal']),
        Orders: 0, Revenue: 0, Weight: 0, BilledMiles: 0, Fuel: 0, Acc: 0, TaxOut: 0, STax: 0,
      });
    }
    const v = byConsignee.get(id);
    v.Orders += 1;
    v.Revenue += (r['Line Haul Revenue'] || 0);
    v.Weight += (r['Total Weight'] || 0);
    v.BilledMiles += (r['Billed Miles'] || 0);
    v.Fuel += (r['Fuel Surcharge'] || 0); v.Acc += (r['Accessorials'] || 0); v.TaxOut += (r['Total Revenue Tax Out'] || 0); v.STax += (r['Sales Tax'] || 0);
  });
  return [...byConsignee.values()];
}

// One destination lane per origin - used to draw individual lines, so a destination served by
// multiple selected origins shows multiple distinct lines rather than one blended one.
function computeLanesByOrigin(originIds, override){
  const result = {};
  originIds.forEach(originId => { result[originId] = aggregateLanesForOrigin(originId, override); });
  return result;
}

// Destination totals summed ACROSS all selected origins - one row per destination, used for the
// table and for sizing destination markers on the map.
function computeLanes(originIds, override){
  const byConsignee = new Map();
  originIds.forEach(originId => {
    aggregateLanesForOrigin(originId, override).forEach(lane => {
      if (!byConsignee.has(lane.id)) {
        byConsignee.set(lane.id, {
          id: lane.id, name: lane.name, city: lane.city, street: lane.street, query: lane.query,
          Orders: 0, Revenue: 0, Weight: 0, BilledMiles: 0, Fuel: 0, Acc: 0, TaxOut: 0, STax: 0,
        });
      }
      const v = byConsignee.get(lane.id);
      v.Orders += lane.Orders;
      v.Revenue += lane.Revenue;
      v.Weight += lane.Weight;
      v.BilledMiles += lane.BilledMiles;
      v.Fuel += lane.Fuel; v.Acc += lane.Acc; v.TaxOut += lane.TaxOut; v.STax += lane.STax;
    });
  });
  return [...byConsignee.values()];
}

function renderMap(originIds, lanesByOrigin, aggregatedLanes){
  map.invalidateSize();
  laneLayerGroup.clearLayers();
  laneLayers = {};
  originMarkers.forEach(m => map.removeLayer(m));
  originMarkers = [];

  const bounds = [];
  const originPositions = {};
  originIds.forEach(originId => {
    const originRow = allRows.find(r => r['Shipper ID'] === originId);
    if (!originRow) return;
    const originQuery = buildGeocodeQuery(originRow['Shipper Street Address'], originRow['Shipper City'], originRow['Shipper Province'], originRow['Shipper Postal']);
    const pos = entityCoords(originQuery);
    if (!pos) return;
    originPositions[originId] = pos;
    const marker = L.circleMarker(pos, {
      radius: 8, color:'#1d4a2c', weight:2, fillColor:'#3f8f5f', fillOpacity:0.9,
    }).addTo(map);
    marker.bindTooltip(originRow['Shipper'] || 'Origin', {permanent:false});
    originMarkers.push(marker);
    bounds.push(pos);
  });

  // Destination markers are sized by the AGGREGATED total across all selected origins.
  const maxAggVal = Math.max(1, ...aggregatedLanes.map(l => l[currentMetric]));
  aggregatedLanes.forEach(l => {
    const destPos = entityCoords(l.query);
    if (!destPos) return;
    bounds.push(destPos);
    const marker = L.circleMarker(destPos, {
      radius: 4 + (l[currentMetric] / maxAggVal) * 6, color:'#8a4a1d', weight:1,
      fillColor:'#e8964a', fillOpacity:0.85,
    }).addTo(laneLayerGroup);
    marker.bindPopup(lanePopupHtml(l));
    laneLayers[l.id] = { lines: [], marker };
  });

  // Lines are drawn PER (origin, destination) pair - weighted relative to the largest single
  // pair, not the aggregated total, so one heavy origin-destination pair doesn't wash out the
  // visual difference between lighter ones.
  let maxPairVal = 1;
  originIds.forEach(originId => {
    (lanesByOrigin[originId] || []).forEach(l => { if (l[currentMetric] > maxPairVal) maxPairVal = l[currentMetric]; });
  });
  originIds.forEach(originId => {
    const originPos = originPositions[originId];
    if (!originPos) return;
    const originRow = allRows.find(r => r['Shipper ID'] === originId);
    const originName = originRow ? originRow['Shipper'] : originId;
    (lanesByOrigin[originId] || []).forEach(l => {
      const destPos = entityCoords(l.query);
      if (!destPos) return;
      const weight = 1 + (l[currentMetric] / maxPairVal) * 7;
      const opacity = 0.25 + (l[currentMetric] / maxPairVal) * 0.55;
      const line = L.polyline([originPos, destPos], {
        color: '#c9762c', weight, opacity, lineCap:'round',
      }).addTo(laneLayerGroup);
      line.bindPopup(lanePopupHtml(l, originName));
      if (laneLayers[l.id]) laneLayers[l.id].lines.push(line);
    });
  });

  if (bounds.length > 1) map.fitBounds(bounds, {padding:[40, 40]});
  else if (bounds.length === 1) map.setView(bounds[0], 10);
}

function lanePopupHtml(l, originName){
  const addressLine = (l.street ? l.street + ', ' : '') + (l.city || '');
  const revPlusFuel = l.Revenue + (l.Fuel || 0);
  const fromRow = originName ? `<div class="popup-row"><span>From</span><b>${esc(originName)}</b></div>` : '';
  return `<div class="lane-popup">
    <div class="popup-tag-row"><span class="popup-tag customer">Customer</span><span class="popup-id">${esc(l.id)}</span></div>
    <div class="popup-title">${esc(l.name)}</div>
    ${fromRow}
    <div class="popup-row"><span>Address</span><b>${esc(addressLine)}</b></div>
    <div class="popup-row"><span>Orders</span><b>${fmtNum(l.Orders)}</b></div>
    <div class="popup-row"><span>Weight</span><b>${fmtNum(l.Weight)}</b></div>
    <div class="popup-row"><span>${distanceUnitShort()}</span><b>${fmtDistance(l.BilledMiles)}</b></div>
    <div class="popup-row"><span>Revenue</span><b>${fmtMoney(l.Revenue)}</b></div>
    <div class="popup-row"><span>Fuel</span><b>${fmtMoney(l.Fuel || 0)}</b></div>
    <div class="popup-row popup-total-row"><span>Revenue + Fuel</span><b>${fmtMoney(revPlusFuel)}</b></div>
    <div class="popup-row"><span>Accessorials</span><b>${fmtMoney(l.Acc || 0)}</b></div>
    <div class="popup-row"><span>Revenue (tax out)</span><b>${fmtMoney(l.TaxOut || 0)}</b></div>
    <div class="popup-row"><span>Sales tax</span><b>${fmtMoney(l.STax || 0)}</b></div>
  </div>`;
}

// ===================== Breakdown table (Origin-first nested grouping, mirrors daily.html) =====================

function laneDateStr(r){
  const d = new Date(r['Delivery Date Only']);
  return isNaN(d.getTime()) ? '' : d.toISOString().slice(0, 10);
}
function formatLaneDayLabel(dateStr){
  const d = new Date(dateStr + 'T00:00:00Z');
  if (isNaN(d.getTime())) return dateStr;
  return d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' });
}
function formatLaneMonthLabel(ym){
  const d = new Date(ym + '-01T00:00:00Z');
  if (isNaN(d.getTime())) return ym || '(no date)';
  return d.toLocaleDateString('en-US', { month: 'long', year: 'numeric', timeZone: 'UTC' });
}
function formatLaneShortDateLabel(dateStr){
  const d = new Date(dateStr + 'T00:00:00Z');
  if (isNaN(d.getTime())) return dateStr;
  return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', timeZone: 'UTC' });
}

// Same shape as daily.html's DAILY_DIMENSIONS, but reading lanes.html's raw XLSX-column rows
// directly rather than a normalized row shape, and with an extra "origin" dimension prepended -
// this page's whole point is a specific set of origins, so Origin leads every hierarchy below.
const LANE_DIMENSIONS = {
  origin: { key: r => r['Shipper ID'], label: r => r['Shipper'] + (r['Shipper City'] ? ', ' + r['Shipper City'] : ''), colLabel: 'Origin' },
  billto: { key: r => r['Bill To'], label: r => r['Bill To'] + (r['Bill To ID'] ? ' (' + r['Bill To ID'] + ')' : ''), colLabel: 'Bill To' },
  customer: { key: r => r['Consignee ID'], label: r => r['Consignee'] + ', ' + (r['Consignee City'] || '') + ' (' + r['Consignee ID'] + ')', colLabel: 'Customer' },
  month: { key: r => laneDateStr(r).slice(0, 7), label: r => formatLaneMonthLabel(laneDateStr(r).slice(0, 7)), colLabel: 'Month' },
  day: { key: r => laneDateStr(r), label: r => formatLaneDayLabel(laneDateStr(r)), colLabel: 'Day' },
  commodity: { key: r => r['CommodityCode'], label: r => (r['CommodityDescription'] || r['CommodityCode']) + ' (' + r['CommodityCode'] + ')', colLabel: 'Commodity' },
  region: { key: r => r.DestRegion, label: r => r.DestRegion, colLabel: 'Region' },
  orders: { key: r => r['Order Number'], label: r => (r['Order Number'] || '\u2014') + ' (' + (r['Shipper City'] || '') + ') - ' + formatLaneShortDateLabel(laneDateStr(r)), colLabel: 'Order #' },
};

const LANE_GROUP_HIERARCHIES = {
  customer: ['origin', 'billto', 'day', 'customer', 'commodity'],
  day: ['origin', 'day', 'billto', 'customer', 'commodity'],
  month: ['origin', 'month', 'billto', 'customer', 'commodity'],
  commodity: ['origin', 'commodity', 'day', 'billto', 'customer'],
};

let laneOrdersGroupByCommodity = true;
// The Bill To level is dropped when the rows being shown (and the comparison period's rows) all belong
// to one Bill To - it would just be a single repeated row between the period/origin and the customer.
function getLaneHierarchy(mode, rows, priorRows){
  const dims = getLaneHierarchyFull(mode);
  if (!rows) return dims;
  const bts = new Set();
  for (const list of [rows, priorRows || []]) {
    for (const r of list) { bts.add(r['Bill To ID'] || r['Bill To'] || ''); if (bts.size > 1) return dims; }
  }
  return dims.filter(d => d !== 'billto');
}
// The grouping order is whatever the user has clicked in the Group bar (laneChain, in click order), with Origin always
// on top and the order rows always at the bottom. Levels the user didn't pick are filled in the way the old single
// modes did: Bill To then Customer after the chosen levels (Bill To sits just above Customer when Customer is chosen),
// then Commodity when "By Commodity" is on.
let laneChain = ['customer'];
function getLaneHierarchyFull(mode){
  const dims = laneChain.slice();
  if (!dims.includes('billto')) {
    const ci = dims.indexOf('customer');
    if (ci >= 0) dims.splice(ci, 0, 'billto'); else dims.push('billto');
  }
  if (!dims.includes('customer')) dims.push('customer');
  if (laneOrdersGroupByCommodity && !dims.includes('commodity')) dims.push('commodity');
  return ['origin'].concat(dims, ['orders']);
}

// Weight used for the per-tonne rates: each order counts at least 35 MT, so a group's rate is revenue over the
// sum of its orders' floored weights (matches the single-order rows). Falls back to the group total if absent.
function revWeightDen(l){ return l.BillWeight != null ? Math.max(l.BillWeight, 1e-9) : Math.max(l.Weight, 35); }
function aggregateLaneRowsStats(rows){
  const s = {Orders: 0, Revenue: 0, Weight: 0, BilledMiles: 0, Fuel: 0, Acc: 0, TaxOut: 0, STax: 0, BillWeight: 0};
  // Per-day order counts, to derive the low/high day columns below - the low/high are always
  // relative to whichever days this specific group actually has rows on, not the wider period.
  const dayOrderCounts = new Map();
  rows.forEach(r => {
    s.Orders += 1;
    s.Revenue += (r['Line Haul Revenue'] || 0);
    s.Weight += (r['Total Weight'] || 0);
    s.BillWeight += Math.max(r['Total Weight'] || 0, 35); // 35 MT minimum applies per order, not to the group total
    s.BilledMiles += (r['Billed Miles'] || 0);
    s.Fuel += (r['Fuel Surcharge'] || 0); s.Acc += (r['Accessorials'] || 0); s.TaxOut += (r['Total Revenue Tax Out'] || 0); s.STax += (r['Sales Tax'] || 0);
    const d = new Date(r['Delivery Date Only']);
    if (!isNaN(d.getTime())) {
      const dayKey = d.toISOString().slice(0, 10);
      dayOrderCounts.set(dayKey, (dayOrderCounts.get(dayKey) || 0) + 1);
    }
  });
  const dayCounts = [...dayOrderCounts.values()];
  s.OrdersDayMin = dayCounts.length ? Math.min(...dayCounts) : 0;
  s.OrdersDayMax = dayCounts.length ? Math.max(...dayCounts) : 0;
  return s;
}

function groupLaneRowsByDimension(rows, dimName){
  const dim = LANE_DIMENSIONS[dimName];
  const groups = new Map();
  rows.forEach(r => {
    const k = dim.key(r);
    if (!groups.has(k)) groups.set(k, { key: k, label: dim.label(r), rows: [] });
    groups.get(k).rows.push(r);
  });
  return [...groups.values()];
}

// Union-of-keys version for compare mode: a group present in either period shows up, even if it
// has zero rows in the other one - a Bill To/Customer/etc. that existed last year but dropped to
// zero this year (or vice versa) should surface as "Lost"/"New" rather than silently vanishing,
// same principle as the old flat table's mergeLanesForCompare().
function groupLaneRowsForCompare(rows, priorRows, dimName){
  const dim = LANE_DIMENSIONS[dimName];
  const groups = new Map();
  rows.forEach(r => {
    const k = dim.key(r);
    if (!groups.has(k)) groups.set(k, { key: k, label: dim.label(r), rows: [], priorRows: [] });
    groups.get(k).rows.push(r);
  });
  // Month/Day groups: line the prior period's rows up with the same month/day of the current period
  // (Jan 2025 beside Jan 2026) instead of listing them as separate prior-only rows marked "Lost".
  let yearShift = 0;
  if (dimName === 'month' || dimName === 'day') {
    const ov = getComparisonOverride();
    const sh = ov ? Number(currentYear) - Number(ov.year) : NaN;
    if (isFinite(sh)) yearShift = sh;
  }
  priorRows.forEach(r => {
    let k = dim.key(r);
    let label = null;
    if (yearShift && k && /^\d{4}-/.test(k)) {
      k = String(Number(k.slice(0, 4)) + yearShift) + k.slice(4);
      label = dimName === 'month' ? formatLaneMonthLabel(k) : formatLaneDayLabel(k);
    }
    if (!groups.has(k)) groups.set(k, { key: k, label: label || dim.label(r), rows: [], priorRows: [] });
    groups.get(k).priorRows.push(r);
  });
  return [...groups.values()];
}

let laneExpandedPaths = new Set();
let laneSortKey = 'name';
let laneSortDir = 1;
let laneGroupBy = 'customer'; // legacy: first level of laneChain

let laneExportState = null; // {dimensions, displayRows, displayPriorRows, cols, showCompare} snapshot from the most recent renderTable(), used by the Export to Excel button

// Data-only counterpart to renderLaneGroupLevel() - same grouping/sort/compare logic, but
// collects plain row objects instead of HTML, and only recurses into branches that are
// currently expanded (so the export matches exactly what's visible on screen).
function collectVisibleLaneRowsForExport(rows, priorRows, dimensions, levelIdx, pathPrefix, cols, indentLevel, outRows, showCompare){
  const dimName = dimensions[levelIdx];
  const isLeafLevel = levelIdx === dimensions.length - 1;
  const isOrdersLeaf = isLeafLevel && dimName === 'orders';
  // Same reasoning as renderLaneGroupLevel() above: union in prior-period orders whenever
  // compare is active so a "Lost" branch's export still lists what was actually lost, instead
  // of exporting an empty leaf for it.
  const applyCompareHere = showCompare && dimName !== 'orders';
  const groups = showCompare
    ? groupLaneRowsForCompare(rows, priorRows, dimName)
    : groupLaneRowsByDimension(rows, dimName).map(g => Object.assign(g, {priorRows: []}));
  groups.forEach(g => {
    g.isPriorOnlyOrder = isOrdersLeaf && !g.rows.length && !!g.priorRows.length;
    g.stats = g.isPriorOnlyOrder ? aggregateLaneRowsStats(g.priorRows) : aggregateLaneRowsStats(g.rows);
    if (applyCompareHere) g.priorStats = aggregateLaneRowsStats(g.priorRows);
  });
  groups.sort((a, b) => {
    if ((dimName === 'day' || dimName === 'month') && laneSortKey === 'name') {
      return (a.key < b.key ? -1 : a.key > b.key ? 1 : 0) * laneSortDir;
    }
    if (dimName === 'orders' && laneSortKey === 'name') {
      const aCity = (a.rows[0] && a.rows[0]['Shipper City']) || '';
      const bCity = (b.rows[0] && b.rows[0]['Shipper City']) || '';
      const cityCmp = aCity.localeCompare(bCity);
      if (cityCmp !== 0) return cityCmp * laneSortDir;
      return ((Number(a.key) || 0) - (Number(b.key) || 0)) * laneSortDir;
    }
    const av = getLaneGroupSortValue(a, laneSortKey);
    const bv = getLaneGroupSortValue(b, laneSortKey);
    if (typeof av === 'string' || typeof bv === 'string') return String(av || '').localeCompare(String(bv || '')) * laneSortDir;
    return ((av || 0) - (bv || 0)) * laneSortDir;
  });
  groups.forEach(g => {
    const path = (pathPrefix ? pathPrefix + '|' : '') + dimName + ':' + g.key;
    const isExpanded = laneExpandedPaths.has(path);
    const groupLabel = g.isPriorOnlyOrder ? `${g.label} (${getComparisonPeriodLabel()} only - Lost)` : g.label;
    const rowObj = { Level: indentLevel, Type: LANE_DIMENSIONS[dimName].colLabel, Group: groupLabel };
    cols.forEach(col => {
      if (col.isPrior) {
        // Multiple metrics can each have a Prior column, all sharing the same UI label (the
        // period name, e.g. "2025") - use the underlying metric key instead so export columns
        // don't collide with each other.
        const baseColDef = getTableColumnDefs().find(c => c.key === col.baseKey);
        rowObj[col.baseKey + ' (Prior)'] = applyCompareHere && baseColDef ? baseColDef.value(g.priorStats) : null;
      } else if (col.baseKey) {
        // Delta column - same collision issue as Prior above, so key by baseKey too. Exported as
        // a plain numeric percent (not the New/Lost/— text shown in the UI) where it's meaningful.
        if (applyCompareHere) {
          const baseColDef = getTableColumnDefs().find(c => c.key === col.baseKey);
          const curVal = baseColDef ? baseColDef.value(g.stats) : 0;
          const priorVal = baseColDef ? baseColDef.value(g.priorStats) : 0;
          rowObj[col.baseKey + ' \u0394%'] = priorVal ? ((curVal - priorVal) / priorVal * 100) : null;
        } else {
          rowObj[col.baseKey + ' \u0394%'] = null;
        }
      } else {
        rowObj[col.label] = col.value(g.stats);
      }
    });
    outRows.push(rowObj);
    if (!isLeafLevel && isExpanded) {
      collectVisibleLaneRowsForExport(g.rows, g.priorRows, dimensions, levelIdx + 1, path, cols, indentLevel + 1, outRows, showCompare);
    }
  });
}

function exportLaneTableToExcel(){
  if (!laneExportState || !laneExportState.displayRows.length) { alert('Nothing to export - the table is empty.'); return; }
  const { dimensions, displayRows, displayPriorRows, cols, showCompare } = laneExportState;
  const outRows = [];
  collectVisibleLaneRowsForExport(displayRows, displayPriorRows, dimensions, 0, '', cols, 0, outRows, showCompare);
  const ws = XLSX.utils.json_to_sheet(outRows);
  const wb = XLSX.utils.book_new();
  XLSX.utils.book_append_sheet(wb, ws, 'Lanes');
  const today = new Date().toISOString().slice(0, 10);
  XLSX.writeFile(wb, `lane-breakdown-${today}.xlsx`);
}
document.getElementById('laneExportSeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.export) return;
  exportLaneTableToExcel();
});

function collectAllLanePaths(rows, priorRows, dimensions, levelIdx, pathPrefix, pathsOut, showCompare){
  const isLeafLevel = levelIdx === dimensions.length - 1;
  if (isLeafLevel) return;
  const dimName = dimensions[levelIdx];
  const applyCompareHere = showCompare && dimName !== 'orders';
  const groups = applyCompareHere
    ? groupLaneRowsForCompare(rows, priorRows, dimName)
    : groupLaneRowsByDimension(rows, dimName).map(g => Object.assign(g, {priorRows: []}));
  groups.forEach(g => {
    const path = (pathPrefix ? pathPrefix + '|' : '') + dimName + ':' + g.key;
    pathsOut.add(path);
    collectAllLanePaths(g.rows, g.priorRows, dimensions, levelIdx + 1, path, pathsOut, showCompare);
  });
}

// Group-level equivalent of getSortValue() (used by the compare columns) - same Prior/Delta key
// suffix convention, just reading a group's stats/priorStats instead of a flat lane row.
function getLaneGroupSortValue(g, key){
  if (key === 'name') return g.label;
  const priorFallback = {Orders:0, Revenue:0, Weight:0, BilledMiles:0, Fuel: 0, Acc: 0, TaxOut: 0, STax: 0};
  if (key.endsWith('Prior')) {
    const baseKey = key.slice(0, -'Prior'.length);
    const colDef = getTableColumnDefs().find(c => c.key === baseKey);
    return colDef ? colDef.value(g.priorStats || priorFallback) : 0;
  }
  if (key.endsWith('Delta')) {
    const baseKey = key.slice(0, -'Delta'.length);
    const colDef = getTableColumnDefs().find(c => c.key === baseKey);
    if (!colDef) return 0;
    return deltaSortValue(colDef.value(g.stats), colDef.value(g.priorStats || priorFallback));
  }
  const colDef = getTableColumnDefs().find(c => c.key === key);
  return colDef ? colDef.value(g.stats) : 0;
}

function renderLaneGroupLevel(rows, priorRows, dimensions, levelIdx, pathPrefix, cols, indentPx, showCompare){
  const dimName = dimensions[levelIdx];
  const isLeafLevel = levelIdx === dimensions.length - 1;
  const isOrdersLeaf = isLeafLevel && dimName === 'orders';
  // Orders are individual transactions - there's no meaningful "prior version" of a specific
  // order to compare against, so compare COLUMNS (Prior/Delta) stop one level above the order
  // list. The GROUPING still unions in prior-period orders whenever compare is active, though
  // (same groupLaneRowsForCompare() used everywhere else) - otherwise a group that's fully
  // "Lost" (all its activity was in the prior period, none in the current one) would have
  // nothing in `rows` to group by the time you drill down to individual orders, and the order
  // list would just silently go empty instead of showing what was actually lost.
  const applyCompareHere = showCompare && dimName !== 'orders';
  const groups = showCompare
    ? groupLaneRowsForCompare(rows, priorRows, dimName)
    : groupLaneRowsByDimension(rows, dimName).map(g => Object.assign(g, {priorRows: []}));
  groups.forEach(g => {
    // A prior-period-only order (nothing in `rows`, only in `priorRows`) has nothing to
    // aggregate its displayed figures from - fall back to its own prior-period numbers so the
    // row shows what that order actually was, not a row of zeroes.
    g.isPriorOnlyOrder = isOrdersLeaf && !g.rows.length && !!g.priorRows.length;
    g.stats = g.isPriorOnlyOrder ? aggregateLaneRowsStats(g.priorRows) : aggregateLaneRowsStats(g.rows);
    if (applyCompareHere) g.priorStats = aggregateLaneRowsStats(g.priorRows);
  });
  groups.sort((a, b) => {
    if ((dimName === 'day' || dimName === 'month') && laneSortKey === 'name') {
      return (a.key < b.key ? -1 : a.key > b.key ? 1 : 0) * laneSortDir;
    }
    if (dimName === 'orders' && laneSortKey === 'name') {
      const aCity = (a.rows[0] && a.rows[0]['Shipper City']) || '';
      const bCity = (b.rows[0] && b.rows[0]['Shipper City']) || '';
      const cityCmp = aCity.localeCompare(bCity);
      if (cityCmp !== 0) return cityCmp * laneSortDir;
      return ((Number(a.key) || 0) - (Number(b.key) || 0)) * laneSortDir;
    }
    const av = getLaneGroupSortValue(a, laneSortKey);
    const bv = getLaneGroupSortValue(b, laneSortKey);
    if (typeof av === 'string' || typeof bv === 'string') return String(av || '').localeCompare(String(bv || '')) * laneSortDir;
    return ((av || 0) - (bv || 0)) * laneSortDir;
  });

  let html = '';
  groups.forEach(g => {
    const path = (pathPrefix ? pathPrefix + '|' : '') + dimName + ':' + g.key;
    const isExpanded = laneExpandedPaths.has(path);
    const shaded = indentPx > 0 ? ' style="background:#faf8f2;"' : '';
    const priorOnlyStyle = g.isPriorOnlyOrder ? ' style="color:var(--muted);font-style:italic;"' : '';
    html += `<tr class="daily-group-row"${shaded}><td style="padding-left:${indentPx}px;"${priorOnlyStyle}>`;
    if (!isLeafLevel) {
      html += `<span class="daily-caret" data-path="${esc(path)}" style="display:inline-block;width:14px;cursor:pointer;color:var(--muted);user-select:none;">${isExpanded ? '\u25be' : '\u25b8'}</span>`;
    } else {
      html += `<span style="display:inline-block;width:14px;"></span>`;
    }
    // A prior-only order has no current-period counterpart at all - tag it so it doesn't read
    // as a normal current-period order that just happens to be styled differently.
    const priorBadge = g.isPriorOnlyOrder
      ? ` <span class="delta-neg" style="font-size:9px;text-transform:uppercase;letter-spacing:.04em;">(${esc(getComparisonPeriodLabel())} only - Lost)</span>`
      : '';
    html += `<div class="dest-name" style="display:inline-block;">${esc(g.label)}${priorBadge}</div></td>`;
    cols.forEach(col => {
      if (col.isPrior) {
        html += `<td class="prior-cell">${applyCompareHere ? col.cell(g.priorStats) : '\u2014'}</td>`;
      } else if (col.baseKey) {
        // Delta column
        if (applyCompareHere) {
          const d = deltaPct(col.value(g.stats), col.value(g.priorStats));
          html += `<td class="${d.cls}">${d.text}</td>`;
        } else {
          html += `<td>\u2014</td>`;
        }
      } else {
        html += `<td${priorOnlyStyle}>${col.cell(g.stats)}</td>`;
      }
    });
    html += `</tr>`;
    if (!isLeafLevel && isExpanded) {
      html += renderLaneGroupLevel(g.rows, g.priorRows, dimensions, levelIdx + 1, path, cols, indentPx + 18, showCompare);
    }
  });
  return html;
}

// Numbers each picked Group button in click order and spells the full grouping out beside the bar.
function updateLaneChainUi(){
  document.querySelectorAll('#laneGroupBySeg button').forEach(b => {
    if (!b.dataset.label) b.dataset.label = b.textContent;
    const at = laneChain.indexOf(b.dataset.group);
    b.classList.toggle('active', at >= 0);
    b.textContent = at >= 0 ? (at + 1) + ' \u00b7 ' + b.dataset.label : b.dataset.label;
  });
  const note = document.getElementById('laneChainNote');
  if (note) note.textContent = '';
}
function updateLaneOrdersToggleVisibility(){
  const relevant = !laneChain.includes('commodity');
  document.getElementById('laneOrdersGroupSeg').style.display = relevant ? 'flex' : 'none';
}

function renderTable(){
  const noteEl = document.getElementById('compareNote');
  const showCompare = compareMode !== 'none' && !getCompareValidation();
  if (compareMode !== 'none') {
    const validationMsg = getCompareValidation();
    if (validationMsg) {
      noteEl.textContent = validationMsg;
      noteEl.style.display = 'block';
    } else {
      noteEl.style.display = 'none';
    }
  } else {
    noteEl.style.display = 'none';
  }

  const originIds = [...selectedOrigins];
  const rows = allRows.filter(r => originIds.includes(r['Shipper ID']) && rowMatchesFilters(r));
  // Distinct calendar days actually present in the current filtered rows - used as the shared
  // denominator for the "Orders / Day" column below, so every group's daily average is relative
  // to the same period length regardless of which branch of the hierarchy it's in.
  const distinctDays = new Set(rows.map(r => {
    const d = new Date(r['Delivery Date Only']);
    return isNaN(d.getTime()) ? null : d.toISOString().slice(0, 10);
  }).filter(Boolean));
  laneTotalDaysInPeriod = Math.max(distinctDays.size, 1);
  const priorRows = showCompare
    ? allRows.filter(r => originIds.includes(r['Shipper ID']) && rowMatchesFilters(r, getComparisonOverride()))
    : [];
  const dimensions = getLaneHierarchy(laneGroupBy, rows, priorRows);
  const displayRows = rows;
  const displayPriorRows = priorRows;

  currentLaneCount = groupLaneRowsByDimension(rows, 'customer').length;

  const container = document.getElementById('tableWrap');
  if (!displayRows.length) {
    // Nothing is listed until an origin is picked (the figures in the bar above cover every origin), so say that
    // instead of the generic "no rows" message.
    container.innerHTML = originIds.length
      ? '<div class="empty-state">No rows match the current filters.</div>'
      : '<div class="empty-state">Select an origin above to see its lanes. The totals in the bar above include every origin; the table lists only the origins you pick.</div>';
    laneExportState = null;
    return;
  }
  const isTableOnly = document.querySelector('.body').classList.contains('view-table');
  const dataCols = isTableOnly
    ? getTableColumnDefs().filter(c => selectedColumns.has(c.key))
    : getTableColumnDefs().filter(c => COMPACT_COLUMN_KEYS.includes(c.key));
  const priorLabel = showCompare ? getComparisonPeriodLabel() : '';
  const cols = [];
  dataCols.forEach(c => {
    cols.push(c);
    if (showCompare) {
      cols.push({key: c.key + 'Prior', baseKey: c.key, label: priorLabel, cell: c.cell, isPrior:true});
      cols.push({key: c.key + 'Delta', baseKey: c.key, value: c.value, label: '\u0394 %'});
    }
  });
  laneExportState = { dimensions, displayRows, displayPriorRows, cols, showCompare }; // snapshot for the Export button

  const firstColLabel = LANE_DIMENSIONS[dimensions[0]].colLabel;
  let html = '<table><thead><tr><th data-key="name" class="' + (laneSortKey === 'name' ? 'sorted' : '') + '">' + firstColLabel + '</th>';
  cols.forEach(c => { html += `<th data-key="${c.key}" class="${laneSortKey === c.key ? 'sorted' : ''}">${c.label}</th>`; });
  html += '</tr></thead><tbody>';
  html += renderLaneGroupLevel(displayRows, displayPriorRows, dimensions, 0, '', cols, 0, showCompare);
  html += '</tbody></table>';
  container.innerHTML = html;

  container.querySelectorAll('th[data-key]').forEach(th => {
    th.addEventListener('click', () => {
      const key = th.dataset.key;
      if (laneSortKey === key) laneSortDir *= -1; else { laneSortKey = key; laneSortDir = -1; }
      renderTable();
    });
  });
  container.querySelectorAll('.daily-caret').forEach(caret => {
    caret.addEventListener('click', e => {
      e.stopPropagation();
      const path = caret.dataset.path;
      if (laneExpandedPaths.has(path)) laneExpandedPaths.delete(path); else laneExpandedPaths.add(path);
      renderTable();
    });
  });
}

updateLaneChainUi();
document.getElementById('laneGroupBySeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.group) return;
  const g = e.target.dataset.group;
  const at = laneChain.indexOf(g);
  if (at >= 0) laneChain.splice(at, 1); else laneChain.push(g);
  if (!laneChain.length) laneChain = ['customer'];
  laneGroupBy = laneChain[0];
  updateLaneChainUi();
  laneExpandedPaths.clear();
  laneSortKey = 'name';
  laneSortDir = 1;
  updateLaneOrdersToggleVisibility();
  renderTable();
});
document.getElementById('laneOrdersGroupSeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.ordersGroup) return;
  laneOrdersGroupByCommodity = e.target.dataset.ordersGroup === 'commodity';
  updateLaneChainUi();
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  laneExpandedPaths.clear();
  renderTable();
});
document.getElementById('laneExpandCollapseSeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.expandAction) return;
  if (e.target.dataset.expandAction === 'all') {
    const originIds = [...selectedOrigins];
    const showCompare = compareMode !== 'none' && !getCompareValidation();
    const rows = allRows.filter(r => originIds.includes(r['Shipper ID']) && rowMatchesFilters(r));
    const priorRows = showCompare
      ? allRows.filter(r => originIds.includes(r['Shipper ID']) && rowMatchesFilters(r, getComparisonOverride()))
      : [];
    const dimensions = getLaneHierarchy(laneGroupBy, rows, priorRows);
    const allPaths = new Set();
    collectAllLanePaths(rows, priorRows, dimensions, 0, '', allPaths, showCompare);
    laneExpandedPaths = allPaths;
  } else {
    laneExpandedPaths.clear();
  }
  renderTable();
});


function updateStatBar(){
  // Totals under ALL active filters, including the Origin selection - now that Origin is a
  // genuine multi-select filter (same as Bill To/Commodity), the stat bar should respect it
  // for consistency, unlike its old role as a single "which lanes to view" selector where
  // showing a global overview regardless of that choice made more sense.
  const rows = allRows.filter(r => rowMatchesFilters(r) && originMatches(r));
  const totalOrders = rows.length;
  const totalRevenue = rows.reduce((s, r) => s + (r['Line Haul Revenue'] || 0), 0);
  const totalWeight = rows.reduce((s, r) => s + (r['Total Weight'] || 0), 0);
  const totalFuel = rows.reduce((s, r) => s + (r['Fuel Surcharge'] || 0), 0);
  const totalAcc = rows.reduce((s, r) => s + (r['Accessorials'] || 0), 0);
  const totalTaxOut = rows.reduce((s, r) => s + (r['Total Revenue Tax Out'] || 0), 0);
  const totalSTax = rows.reduce((s, r) => s + (r['Sales Tax'] || 0), 0);
  const totalMiles = rows.reduce((s, r) => s + (r['Billed Miles'] || 0), 0);

  // Destination Cities counts from currentLanes (the same list the table renders), not from raw
  // rows - in YoY/MoM/Qtr compare mode currentLanes includes "Lost" lanes (prior-period activity
  // with zero current-period orders), which the raw-rows count would silently drop, disagreeing
  // with the "N Destination lanes" heading directly above the table.
  const citySet = new Set(currentLanes.map(l => l.city).filter(Boolean));
  const activeCustomerSet = new Set(rows.map(r => r['Consignee ID']).filter(Boolean));
  const activeOriginSet = new Set(rows.map(r => r['Shipper ID']).filter(Boolean));
  const allCustomerSet = new Set(allRows.map(r => r['Consignee ID']).filter(Boolean));
  const allOriginSet = new Set(allRows.map(r => r['Shipper ID']).filter(Boolean));

  const stats = [
    {k: 'Destination Lanes', v: fmtNum(currentLaneCount)},
    {k: 'Orders', v: fmtNum(totalOrders)},
    {k: 'Weight', v: fmtNum(totalWeight)},
    {k: distanceUnitShort(), v: fmtDistance(totalMiles)},
    {k: 'Revenue', v: fmtMoney(totalRevenue)},
    {k: 'Fuel', v: fmtMoney(totalFuel)},
    {k: 'Total Revenue', v: fmtMoney(totalRevenue + totalFuel)},
    {k: 'Accessorials', v: fmtMoney(totalAcc)},
    {k: 'Revenue (Tax Out)', v: fmtMoney(totalTaxOut)},
    {k: 'Sales Tax', v: fmtMoney(totalSTax)},
    {k: 'Destination Cities', v: citySet.size},
    {k: 'Active Customers', v: fmtNum(activeCustomerSet.size) + ' / ' + allCustomerSet.size},
    {k: 'Active Origins', v: fmtNum(activeOriginSet.size) + ' / ' + allOriginSet.size},
  ];
  document.getElementById('statBar').innerHTML = stats.map(s => `<div class="stat"><div class="k">${s.k}</div><div class="v">${s.v}</div></div>`).join('');
}

function updateSubtitle(){
  const el = document.getElementById('statusNote');
  if (!el) return;
  // "2026 (Jan-Aug)" used to be hardcoded here, which drifted stale the moment the calendar
  // moved past August - it now reads off CUR_YEAR/PREV_YEAR and getYtdCutoffMonth() so the
  // label always matches whatever year/month the "YTD" cutoff (and the getComparisonOverride()
  // YoY fix above) actually use, with no year-end code change needed.
  const ytdCutoffLabel = () => { const m = getYtdCutoffMonth(String(CUR_YEAR)); return m ? ('Jan\u2013' + MONTH_NAMES[m]) : 'full year'; };
  const yearTxt = dateRangeActive ? ('Custom range: ' + document.getElementById('rangeStart').value + ' to ' + document.getElementById('rangeEnd').value) :
    (currentYear === 'all' ? (`All data (${PREV_YEAR} \u2013 ${CUR_YEAR} ` + ytdCutoffLabel() + ')') : (currentYear === String(CUR_YEAR) ? (`${CUR_YEAR} (` + ytdCutoffLabel() + ')') : `${PREV_YEAR} (full year)`));
  const monthTxt = dateRangeActive ? '' : (currentQuarter !== 'all' ? ' \u00b7 ' + currentQuarter + ' only' : (currentMonth === 'all' ? '' : ' \u00b7 ' + MONTH_NAMES[Number(currentMonth)] + ' only'));
  const currTxt = currentCurrency === 'all' ? '' : (currentCurrency === 'CAD' ? ' \u00b7 CA$ orders only' : ' \u00b7 US$ orders only');
  const btTxt = isBillToFiltered()
    ? (selectedBillTos.size === 0 ? ' \u00b7 no Bill To selected'
      : selectedBillTos.size === 1 ? ' \u00b7 Bill To: ' + [...selectedBillTos][0]
      : ' \u00b7 ' + selectedBillTos.size + ' Bill To accounts selected')
    : '';
  const destTxt = isDestFiltered()
    ? (selectedDests.size === 0 ? ' \u00b7 no destination selected'
      : selectedDests.size === 1 ? ' \u00b7 Destination: ' + ((MASTER_DESTS.find(d => selectedDests.has(d.id)) || {}).label || '')
      : ' \u00b7 ' + selectedDests.size + ' destinations selected')
    : '';
  const commTxt = isCommodityFiltered() ? ' \u00b7 ' + selectedCommodities.size + ' commodity code' + (selectedCommodities.size === 1 ? '' : 's') + ' selected' : '';
  const originTxt = selectedOrigins.size === 0 ? '' :
    (selectedOrigins.size === 1
      ? ' \u00b7 Origin: ' + (MASTER_ORIGINS.find(o => o.id === [...selectedOrigins][0]) || {}).name
      : ' \u00b7 ' + selectedOrigins.size + ' origins selected');
  const compareTxt = (compareMode !== 'none' && !getCompareValidation()) ? ' \u00b7 comparing ' + ({yoy: 'YoY', mom: 'MoM', qtr: 'QoQ'}[compareMode] || '') : '';
  const metricLabels = {Orders: 'Orders', Revenue: 'Revenue', Weight: 'Weight', BilledMiles: distanceUnitShort()};

  let laneTxt;
  if (selectedOrigins.size === 0) {
    laneTxt = `${MASTER_ORIGINS.length} origins, ${allRows.length.toLocaleString()} orders loaded`;
  } else {
    const missing = currentLanes.filter(l => !entityCoords(l.query)).length;
    const geoTxt = missing ? `, ${missing} not yet geocoded` : '';
    laneTxt = `${currentLanes.length.toLocaleString()} lanes${geoTxt}`;
  }
  el.innerHTML = `Weighted by <b>${metricLabels[currentMetric]}</b> \u00b7 ${yearTxt}${monthTxt}${currTxt}${originTxt}${btTxt}${destTxt}${commTxt}${compareTxt} \u00b7 ${laneTxt}`;
}

function refreshCurrentOrigin(){
  if (selectedOrigins.size === 0) {
    laneLayerGroup.clearLayers();
    originMarkers.forEach(m => map.removeLayer(m));
    originMarkers = [];
    currentLanes = [];
    document.getElementById('tableWrap').innerHTML = '<div class="empty-state">Select one or more origins above to see their lanes.</div>';
    currentLaneCount = 0;
    updateSubtitle();
    updateStatBar();
    return;
  }

  const originIds = [...selectedOrigins];
  const lanesByOrigin = computeLanesByOrigin(originIds);
  let lanes = computeLanes(originIds);

  const noteEl = document.getElementById('compareNote');
  if (compareMode !== 'none') {
    const validationMsg = getCompareValidation();
    if (validationMsg) {
      noteEl.textContent = validationMsg;
      noteEl.style.display = 'block';
    } else {
      noteEl.style.display = 'none';
      const override = getComparisonOverride();
      const priorLanes = computeLanes(originIds, override);
      lanes = mergeLanesForCompare(lanes, priorLanes);
    }
  } else {
    noteEl.style.display = 'none';
  }

  currentLanes = lanes;
  renderMap(originIds, lanesByOrigin, currentLanes);
  renderTable();
  updateSubtitle();
  updateStatBar();
}
document.getElementById('originBtn').addEventListener('click', () => {
  document.getElementById('originPanel').classList.toggle('open');
});
document.getElementById('originAllBtn').addEventListener('click', () => {
  selectedOrigins.clear();
  MASTER_ORIGINS.forEach(o => selectedOrigins.add(o.id));
  refreshFilterOptions();
  refreshCurrentOrigin();
});
document.getElementById('originNoneBtn').addEventListener('click', () => {
  selectedOrigins.clear();
  refreshFilterOptions();
  refreshCurrentOrigin();
});
document.getElementById('metricSeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON') return;
  currentMetric = e.target.dataset.metric;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  refreshCurrentOrigin();
});

// ---- Column selection ----
// Single source of truth for every selectable/displayable table column, used by both the table
// itself and the Columns picklist, so the two can never drift out of sync. Matches the Hotspot
// Map's Breakdown modal's column set and order exactly (Orders, Weight, Miles, Revenue, Fuel,
// Total Revenue, then the four rate metrics).
let laneTotalDaysInPeriod = 1; // distinct calendar days in the current filtered rows, set fresh by renderTable(); used as the "Orders / Day" column's denominator

function getTableColumnDefs(){
  const milesLabel = distanceUnitShort();
  const milesSingular = distanceUnitShortSingular();
  return [
    {key:'Orders', label:'Orders', value:l => l.Orders, cell:l => fmtNum(l.Orders)},
    {key:'OrdersPerDay', label:'Orders / Day', value:l => l.Orders / laneTotalDaysInPeriod, cell:l => (l.Orders / laneTotalDaysInPeriod).toFixed(1)},
    {key:'OrdersDayMin', label:'Orders Low/Day', value:l => l.OrdersDayMin, cell:l => fmtNum(l.OrdersDayMin)},
    {key:'OrdersDayMax', label:'Orders High/Day', value:l => l.OrdersDayMax, cell:l => fmtNum(l.OrdersDayMax)},
    {key:'Weight', label:'Weight', value:l => l.Weight, cell:l => fmtNum(l.Weight)},
    {key:'AvgWeight', label:'Avg Weight', value:l => (l.Orders > 0 ? l.Weight / l.Orders : 0), cell:l => (l.Orders > 0 ? l.Weight / l.Orders : 0).toLocaleString('en-US', {minimumFractionDigits:1, maximumFractionDigits:1})}, // true weights, no 35 MT floor
    {key:'BilledMiles', label: milesLabel, value:l => l.BilledMiles, cell:l => fmtDistance(l.BilledMiles)},
    {key:'Revenue', label:'Revenue', value:l => l.Revenue, cell:l => fmtMoney(l.Revenue)},
    {key:'Fuel', label:'Fuel', value:l => (l.Fuel || 0), cell:l => fmtMoney(l.Fuel || 0)},
    {key:'Acc', label:'Accessorials', value:l => (l.Acc || 0), cell:l => fmtMoney(l.Acc || 0)},
    {key:'TaxOut', label:'Revenue (Tax Out)', value:l => (l.TaxOut || 0), cell:l => fmtMoney(l.TaxOut || 0)},
    {key:'STax', label:'Sales Tax', value:l => (l.STax || 0), cell:l => fmtMoney(l.STax || 0)},
    {key:'TotalRevenue', label:'Total Revenue', value:l => l.Revenue + (l.Fuel || 0), cell:l => fmtMoney(l.Revenue + (l.Fuel || 0))},
    {key:'RevenuePerDistance', label:'Revenue / ' + milesSingular,
      value:l => { const den = convertDistance(l.BilledMiles); return den > 0 ? l.Revenue / den : 0; },
      cell:l => { const den = convertDistance(l.BilledMiles); return fmtRate(den > 0 ? l.Revenue / den : 0); }},
    {key:'RevenuePerTonne', label:'Revenue / MT',
      value:l => l.Revenue / revWeightDen(l),
      cell:l => fmtRate(l.Revenue / revWeightDen(l))},
    {key:'TotalRevenuePerDistance', label:'Total Revenue / ' + milesSingular,
      value:l => { const den = convertDistance(l.BilledMiles); const num = l.Revenue + (l.Fuel || 0); return den > 0 ? num / den : 0; },
      cell:l => { const den = convertDistance(l.BilledMiles); const num = l.Revenue + (l.Fuel || 0); return fmtRate(den > 0 ? num / den : 0); }},
    {key:'TotalRevenuePerTonne', label:'Total Revenue / MT',
      value:l => { const num = l.Revenue + (l.Fuel || 0); return num / revWeightDen(l); },
      cell:l => { const num = l.Revenue + (l.Fuel || 0); return fmtRate(num / revWeightDen(l)); }},
  ];
}
// The FIXED, always-shown set when the table is sharing space with the map (View: Both / Map
// Only). The full set above only becomes selectable once View: Table Only gives the table room
// to actually display more than a handful of columns.
const COMPACT_COLUMN_KEYS = ['Orders', 'Weight', 'BilledMiles', 'Revenue'];
let selectedColumns = new Set(getTableColumnDefs().map(c => c.key)); // all selected by default; only matters in Table Only mode
let ALL_ORIGINS = []; // narrowed list of {id, name, city, query} currently available given the Bill To/Commodity selection

function renderOriginOptions(){
  const container = document.getElementById('originOptions');
  container.innerHTML = ALL_ORIGINS.map(o => {
    const hasCoords = !!(geoOverrides[o.query] || geoCache[o.query]);
    const label = `${o.name} (${o.id})${hasCoords ? '' : ' \u2014 not yet geocoded'}`;
    return `
    <label class="columns-option" style="display:block !important;text-align:left !important;padding:4px 2px;cursor:pointer;box-sizing:border-box;">
      <input type="checkbox" data-origin="${esc(o.id)}" ${selectedOrigins.has(o.id) ? 'checked' : ''} style="vertical-align:middle;margin:0 7px 0 0;">
      <span style="vertical-align:middle;color:#1b2430;font-size:11.5px;white-space:nowrap;">${esc(label)}</span>
    </label>`;
  }).join('');
  container.querySelectorAll('input[type=checkbox]').forEach(cb => {
    cb.addEventListener('change', e => {
      const id = e.target.dataset.origin;
      if (e.target.checked) selectedOrigins.add(id); else selectedOrigins.delete(id);
      updateOriginButtonLabel();
      refreshFilterOptions();
      refreshCurrentOrigin();
    });
  });
}

function updateOriginButtonLabel(){
  const btn = document.getElementById('originBtn');
  const n = selectedOrigins.size;
  let label;
  if (n === 0) label = 'Origin: Select\u2026';
  else if (n === 1) {
    const o = MASTER_ORIGINS.find(x => x.id === [...selectedOrigins][0]);
    label = 'Origin: ' + (o ? o.name : [...selectedOrigins][0]);
  } else if (n === MASTER_ORIGINS.length) {
    label = 'Origin: All';
  } else {
    label = 'Origin: ' + n + ' selected';
  }
  btn.textContent = label + ' \u25be';
  btn.classList.toggle('filtered', n > 0);
}

// Keeps Origin's available options narrowed to the current Bill To/Commodity selection. Unlike
// Bill To/Commodity, an empty Origin selection is a normal, intended state (nothing chosen
// yet) rather than something to auto-fill back to "all" - so this only PRUNES any selections
// that are no longer valid under the narrowing, never adds ones the user didn't explicitly pick.
function rebuildOriginOptions(validOriginIds){
  ALL_ORIGINS = validOriginIds ? MASTER_ORIGINS.filter(o => validOriginIds.has(o.id)) : MASTER_ORIGINS;
  const validIds = new Set(ALL_ORIGINS.map(o => o.id));
  [...selectedOrigins].forEach(id => { if (!validIds.has(id)) selectedOrigins.delete(id); });
  renderOriginOptions();
  updateOriginButtonLabel();
}

// Keeps Origin, Bill To, and Commodity mutually consistent: each one's available options are
// narrowed to only what actually occurs given the CURRENT selections in the other two. Called
// whenever any of the three changes. Order matters a little (Origin narrows first, using
// Bill To/Commodity as they stood before this call; Bill To narrows next using the possibly-
// just-changed Origin; Commodity narrows last using both) but converges to a sensible result
// either way - this isn't solving anything ambiguous, just cascading three filters together.
// Empty selection is ambiguous on its own: it could mean "the user clicked Clear and wants
// nothing" (should stay empty, and correctly makes the lane table show zero results) or "a
// narrowing pass legitimately removed everything that was previously selected" (should fall
// back to selecting everything newly available, not stay stuck empty). These two helpers treat
// an empty set as "no constraint" specifically for narrowing the OTHER dimensions' available
// options, so clicking Clear on one picklist only empties that one — it doesn't cascade into
// wiping out Origin/Bill To/Commodity's options for each other.
function billToMatches(r){ return selectedBillTos.size === 0 || selectedBillTos.has(r['Bill To']); }
function commodityMatches(r){ return selectedCommodities.size === 0 || selectedCommodities.has(r['CommodityCode']); }

function originMatches(r){ return selectedOrigins.size === 0 || selectedOrigins.has(r['Shipper ID']); }

function refreshFilterOptions(){
  narrowingOptions = true;
  try { refreshFilterOptionsInner(); } finally { narrowingOptions = false; }
}
function refreshFilterOptionsInner(){
  // rowMatchesFilters() applies the current Currency/Date/Quarter/Month/Custom-Range selection -
  // included here (in addition to the Bill To/Origin/Commodity cross-checks already below) so
  // the picklist OPTIONS themselves narrow to what actually has data in the selected period, not
  // just what's compatible with the other two dimensions regardless of date. The final lane
  // numbers were always correct either way (computeLanes() applies this independently), but
  // without this the dropdowns could offer choices that would show zero results if picked.
  const originRowMatches = allRows.filter(r => rowMatchesFilters(r) && billToMatches(r) && commodityMatches(r));
  const validOriginIds = new Set(originRowMatches.map(r => r['Shipper ID']).filter(Boolean));
  rebuildOriginOptions(validOriginIds);

  const billtoWasEmpty = selectedBillTos.size === 0;
  const billtoRows = allRows.filter(r => rowMatchesFilters(r, undefined, 'billto') && originMatches(r) && commodityMatches(r));
  const validBillTos = new Set(billtoRows.map(r => r['Bill To']).filter(Boolean));
  ALL_BILLTOS = MASTER_BILLTOS.filter(bt => validBillTos.has(bt));
  const preservedBt = new Set([...selectedBillTos].filter(bt => ALL_BILLTOS.includes(bt)));
  selectedBillTos = billtoWasEmpty ? new Set() : (preservedBt.size > 0 ? preservedBt : new Set(ALL_BILLTOS));
  renderBilltoOptions();
  updateBilltoButtonLabel();

  const commodityWasEmpty = selectedCommodities.size === 0;
  const commodityRows = allRows.filter(r => rowMatchesFilters(r, undefined, 'commodity') && originMatches(r) && billToMatches(r));
  const validCommCodes = new Set(commodityRows.map(r => r['CommodityCode']).filter(Boolean));
  ALL_COMMODITIES = MASTER_COMMODITIES.filter(c => validCommCodes.has(c.code));
  const preservedComm = new Set([...selectedCommodities].filter(code => ALL_COMMODITIES.some(c => c.code === code)));
  selectedCommodities = commodityWasEmpty ? new Set() : (preservedComm.size > 0 ? preservedComm : new Set(ALL_COMMODITIES.map(c => c.code)));
  renderCommodityOptions();
  updateCommodityButtonLabel();
}

function renderBilltoOptions(){
  const container = document.getElementById('billtoOptions');
  container.innerHTML = ALL_BILLTOS.map(bt => `
    <label class="columns-option" style="display:block !important;text-align:left !important;padding:4px 2px;cursor:pointer;box-sizing:border-box;">
      <input type="checkbox" data-bt="${esc(bt)}" ${selectedBillTos.has(bt) ? 'checked' : ''} style="vertical-align:middle;margin:0 7px 0 0;">
      <span style="vertical-align:middle;color:#1b2430;font-size:11.5px;white-space:nowrap;">${esc(bt)}</span>
    </label>
  `).join('');
  container.querySelectorAll('input[type=checkbox]').forEach(cb => {
    cb.addEventListener('change', e => {
      const bt = e.target.dataset.bt;
      if (e.target.checked) selectedBillTos.add(bt); else selectedBillTos.delete(bt);
      refreshFilterOptions();
      refreshCurrentOrigin();
    });
  });
}
function updateBilltoButtonLabel(){
  const btn = document.getElementById('billtoBtn');
  const n = selectedBillTos.size;
  let label;
  if (n === ALL_BILLTOS.length) label = 'Bill To: All';
  else if (n === 0) label = 'Bill To: None';
  else if (n === 1) label = 'Bill To: ' + [...selectedBillTos][0];
  else label = 'Bill To: ' + n + ' selected';
  btn.textContent = label + ' \u25be';
  btn.classList.toggle('filtered', n !== ALL_BILLTOS.length);
}

function renderCommodityOptions(){
  const container = document.getElementById('commodityOptions');
  container.innerHTML = ALL_COMMODITIES.map(c => `
    <label class="columns-option" style="display:block !important;text-align:left !important;padding:4px 2px;cursor:pointer;box-sizing:border-box;">
      <input type="checkbox" data-code="${esc(c.code)}" ${selectedCommodities.has(c.code) ? 'checked' : ''} style="vertical-align:middle;margin:0 7px 0 0;">
      <span style="vertical-align:middle;color:#1b2430;font-size:11.5px;white-space:nowrap;">${esc(c.label)}</span>
    </label>
  `).join('');
  container.querySelectorAll('input[type=checkbox]').forEach(cb => {
    cb.addEventListener('change', e => {
      const code = e.target.dataset.code;
      if (e.target.checked) selectedCommodities.add(code); else selectedCommodities.delete(code);
      refreshFilterOptions();
      refreshCurrentOrigin();
    });
  });
}
function updateCommodityButtonLabel(){
  const btn = document.getElementById('commodityBtn');
  const n = selectedCommodities.size;
  let label;
  if (n === ALL_COMMODITIES.length) label = 'Commodity: All';
  else if (n === 0) label = 'Commodity: None';
  else if (n === 1) label = 'Commodity: ' + selectedCommodities.values().next().value;
  else label = 'Commodity: ' + n + ' selected';
  btn.textContent = label + ' \u25be';
  btn.classList.toggle('filtered', n !== ALL_COMMODITIES.length);
}

function renderRegionOptions(){
  const container = document.getElementById('regionOptions');
  container.innerHTML = DEST_REGIONS.map(region => `
    <label class="columns-option" style="display:block !important;text-align:left !important;padding:4px 2px;cursor:pointer;box-sizing:border-box;">
      <input type="checkbox" data-region="${esc(region)}" ${selectedRegions.has(region) ? 'checked' : ''} style="vertical-align:middle;margin:0 7px 0 0;">
      <span style="vertical-align:middle;color:#1b2430;font-size:11.5px;white-space:nowrap;">${esc(region)}</span>
    </label>
  `).join('');
  container.querySelectorAll('input[type=checkbox]').forEach(cb => {
    cb.addEventListener('change', e => {
      const region = e.target.dataset.region;
      if (e.target.checked) selectedRegions.add(region); else selectedRegions.delete(region);
      updateRegionButtonLabel();
      refreshFilterOptions();
      refreshCurrentOrigin();
    });
  });
}
function updateRegionButtonLabel(){
  const btn = document.getElementById('regionBtn');
  const n = selectedRegions.size;
  let label;
  if (n === DEST_REGIONS.length) label = 'Region: All';
  else if (n === 0) label = 'Region: None';
  else if (n === 1) label = 'Region: ' + [...selectedRegions][0];
  else label = 'Region: ' + n + ' selected';
  btn.textContent = label + ' \u25be';
  btn.classList.toggle('filtered', n !== DEST_REGIONS.length);
}
const DEST_SHOW_MAX = 200;
function destHintUpdate(total, shownN, searching){
  if (total === undefined) {
    const q = (document.getElementById('destSearch').value || '').trim().toLowerCase();
    total = q ? MASTER_DESTS.filter(d => d.hay.indexOf(q) >= 0).length : MASTER_DESTS.length;
    shownN = Math.min(total, DEST_SHOW_MAX); searching = !!q;
  }
  const m = total > shownN ? 'Showing the first ' + shownN + ' of ' + total + ' matches \u2014 type to narrow.' : (searching ? total + ' match' + (total === 1 ? '' : 'es') + '.' : '');
  document.getElementById('destAllBtn').textContent = searching ? 'Select only these ' + total : 'Select all';
  document.getElementById('destHint').textContent = (m ? m + ' ' : '') + selectedDests.size + ' of ' + MASTER_DESTS.length + ' selected. "Select only these" keeps just the matches; Clear empties the whole list.';
}
function renderDestOptions(){
  const container = document.getElementById('destOptions');
  const q = (document.getElementById('destSearch').value || '').trim().toLowerCase();
  const list = q ? MASTER_DESTS.filter(d => d.hay.indexOf(q) >= 0) : MASTER_DESTS;
  const shown = list.slice(0, DEST_SHOW_MAX);
  destHintUpdate(list.length, shown.length, !!q);
  container.innerHTML = shown.map(d => `
    <label class="columns-option" style="display:block !important;text-align:left !important;padding:4px 2px;cursor:pointer;box-sizing:border-box;">
      <input type="checkbox" data-dest="${esc(d.id)}" ${selectedDests.has(d.id) ? 'checked' : ''} style="vertical-align:middle;margin:0 7px 0 0;">
      <span style="vertical-align:middle;color:#1b2430;font-size:11.5px;white-space:nowrap;">${esc(d.label)}</span>
    </label>
  `).join('');
}
function destApplyChange(){
  destHintUpdate();
  updateDestButtonLabel();
  refreshFilterOptions();
  refreshCurrentOrigin();
}
function destVisible(){
  const q = (document.getElementById('destSearch').value || '').trim().toLowerCase();
  return q ? MASTER_DESTS.filter(d => d.hay.indexOf(q) >= 0) : MASTER_DESTS;
}
function updateDestButtonLabel(){
  const btn = document.getElementById('destBtn');
  const n = selectedDests.size;
  let label;
  if (!isDestFiltered()) label = 'Destination: All';
  else if (n === 0) label = 'Destination: None';
  else if (n === 1) label = 'Destination: ' + ((MASTER_DESTS.find(d => selectedDests.has(d.id)) || {}).name || '');
  else label = 'Destination: ' + n + ' selected';
  btn.textContent = label + ' \u25be';
  btn.classList.toggle('filtered', isDestFiltered());
}
document.getElementById('destOptions').addEventListener('change', e => {
  const id = e.target.dataset ? e.target.dataset.dest : undefined;
  if (id === undefined) return;
  if (e.target.checked) selectedDests.add(id); else selectedDests.delete(id);
  destApplyChange();
});
document.getElementById('destSearch').addEventListener('input', renderDestOptions);
document.getElementById('destBtn').addEventListener('click', () => {
  document.getElementById('destPanel').classList.toggle('open');
});
document.getElementById('destAllBtn').addEventListener('click', () => {
  const q = (document.getElementById('destSearch').value || '').trim();
  if (q) selectedDests = new Set(destVisible().map(d => d.id)); // searching: keep only the matches
  else MASTER_DESTS.forEach(d => selectedDests.add(d.id));
  renderDestOptions(); destApplyChange();
});
document.getElementById('destNoneBtn').addEventListener('click', () => {
  selectedDests.clear();
  renderDestOptions(); destApplyChange();
});
renderRegionOptions();
updateRegionButtonLabel();
document.getElementById('regionBtn').addEventListener('click', () => {
  document.getElementById('regionPanel').classList.toggle('open');
});
document.getElementById('regionAllBtn').addEventListener('click', () => {
  selectedRegions.clear();
  DEST_REGIONS.forEach(region => selectedRegions.add(region));
  renderRegionOptions();
  updateRegionButtonLabel();
  refreshFilterOptions();
  refreshCurrentOrigin();
});
document.getElementById('regionNoneBtn').addEventListener('click', () => {
  selectedRegions.clear();
  renderRegionOptions();
  updateRegionButtonLabel();
  refreshFilterOptions();
  refreshCurrentOrigin();
});

document.getElementById('billtoBtn').addEventListener('click', () => {
  document.getElementById('billtoPanel').classList.toggle('open');
});
document.getElementById('billtoAllBtn').addEventListener('click', () => {
  selectedBillTos.clear();
  ALL_BILLTOS.forEach(bt => selectedBillTos.add(bt));
  refreshFilterOptions();
  refreshCurrentOrigin();
});
document.getElementById('billtoNoneBtn').addEventListener('click', () => {
  selectedBillTos.clear();
  refreshFilterOptions();
  refreshCurrentOrigin();
});
document.getElementById('commodityBtn').addEventListener('click', () => {
  document.getElementById('commodityPanel').classList.toggle('open');
});
document.getElementById('commodityAllBtn').addEventListener('click', () => {
  selectedCommodities.clear();
  ALL_COMMODITIES.forEach(c => selectedCommodities.add(c.code));
  refreshFilterOptions();
  refreshCurrentOrigin();
});
document.getElementById('commodityNoneBtn').addEventListener('click', () => {
  selectedCommodities.clear();
  refreshFilterOptions();
  refreshCurrentOrigin();
});
function renderColumnsPanel(){
  const container = document.getElementById('columnsOptions');
  container.innerHTML = getTableColumnDefs().map(c => `
    <label class="columns-option" style="display:block !important;text-align:left !important;padding:4px 2px;cursor:pointer;box-sizing:border-box;">
      <input type="checkbox" data-col="${c.key}" ${selectedColumns.has(c.key) ? 'checked' : ''} style="vertical-align:middle;margin:0 7px 0 0;">
      <span style="vertical-align:middle;color:#1b2430;font-size:11.5px;">${c.label}</span>
    </label>
  `).join('');
  container.querySelectorAll('input[type=checkbox]').forEach(cb => {
    cb.addEventListener('change', e => {
      const key = e.target.dataset.col;
      if (e.target.checked) selectedColumns.add(key); else selectedColumns.delete(key);
      renderTable();
    });
  });
}
renderColumnsPanel();
document.getElementById('columnsBtn').addEventListener('click', () => {
  document.getElementById('columnsPanel').classList.toggle('open');
});
document.getElementById('columnsAllBtn').addEventListener('click', () => {
  selectedColumns.clear();
  getTableColumnDefs().forEach(c => selectedColumns.add(c.key));
  document.querySelectorAll('#columnsOptions input[type=checkbox]').forEach(cb => cb.checked = true);
  renderTable();
});
document.getElementById('columnsNoneBtn').addEventListener('click', () => {
  selectedColumns.clear();
  document.querySelectorAll('#columnsOptions input[type=checkbox]').forEach(cb => cb.checked = false);
  renderTable();
});
document.addEventListener('click', e => {
  const wrap = document.getElementById('columnsPanel').closest('.columns-filter');
  if (wrap && !wrap.contains(e.target)) document.getElementById('columnsPanel').classList.remove('open');
});
document.getElementById('resetSelectionsBtn').addEventListener('click', () => {
  selectedOrigins.clear();
  selectedBillTos = new Set(MASTER_BILLTOS);
  selectedCommodities = new Set(MASTER_COMMODITIES.map(c => c.code));
  ALL_ORIGINS = MASTER_ORIGINS;
  ALL_BILLTOS = MASTER_BILLTOS;
  ALL_COMMODITIES = MASTER_COMMODITIES;
  selectedDests = new Set(MASTER_DESTS.map(d => d.id));
  document.getElementById('destSearch').value = '';
  renderDestOptions();
  updateDestButtonLabel();
  renderOriginOptions();
  updateOriginButtonLabel();
  renderBilltoOptions();
  renderCommodityOptions();
  updateBilltoButtonLabel();
  updateCommodityButtonLabel();
  document.getElementById('originPanel').classList.remove('open');
  document.getElementById('billtoPanel').classList.remove('open');
  document.getElementById('commodityPanel').classList.remove('open');
  refreshCurrentOrigin();
});
document.addEventListener('click', e => {
  document.querySelectorAll('#originPanel, #billtoPanel, #commodityPanel, #regionPanel, #destPanel').forEach(panel => {
    const wrap = panel.closest('.columns-filter');
    if (wrap && !wrap.contains(e.target)) panel.classList.remove('open');
  });
});


// ---- Date Selections ----
document.getElementById('yearSeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.year) return;
  dateRangeActive = false;
  document.getElementById('dateRangeBox').style.display = 'none';
  document.getElementById('customRangeBtn').classList.remove('active');
  currentYear = e.target.dataset.year;
  [...document.getElementById('yearSeg').children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  refreshFilterOptions();
  refreshCurrentOrigin();
});
document.getElementById('customRangeBtn').addEventListener('click', () => {
  const box = document.getElementById('dateRangeBox');
  box.style.display = box.style.display === 'none' ? 'flex' : 'none';
});
document.getElementById('applyRangeBtn').addEventListener('click', () => {
  const startVal = document.getElementById('rangeStart').value;
  const endVal = document.getElementById('rangeEnd').value;
  if (!startVal && !endVal) return;
  dateRangeStart = startVal ? new Date(startVal + 'T00:00:00Z') : null;
  dateRangeEnd = endVal ? new Date(endVal + 'T23:59:59Z') : null;
  dateRangeActive = true;
  currentMonth = 'all'; currentQuarter = 'all';
  document.getElementById('monthSelect').value = 'all'; document.getElementById('monthSelect').disabled = true;
  document.getElementById('quarterSelect').value = 'all'; document.getElementById('quarterSelect').disabled = true;
  [...document.getElementById('yearSeg').children].forEach(b => b.classList.remove('active'));
  document.getElementById('customRangeBtn').classList.add('active');
  refreshFilterOptions();
  refreshCurrentOrigin();
});
document.getElementById('cancelRangeBtn').addEventListener('click', () => {
  document.getElementById('dateRangeBox').style.display = 'none';
  if (dateRangeActive) {
    dateRangeActive = false;
    document.getElementById('monthSelect').disabled = false;
    document.getElementById('quarterSelect').disabled = false;
    document.getElementById('customRangeBtn').classList.remove('active');
    document.querySelector('#yearSeg button[data-year="all"]').classList.add('active');
    currentYear = 'all';
    refreshFilterOptions();
    refreshCurrentOrigin();
  }
});
document.getElementById('monthSelect').addEventListener('change', e => {
  currentMonth = e.target.value;
  if (currentMonth !== 'all') {
    currentQuarter = 'all';
    document.getElementById('quarterSelect').value = 'all';
  }
  refreshFilterOptions();
  refreshCurrentOrigin();
});
document.getElementById('quarterSelect').addEventListener('change', e => {
  currentQuarter = e.target.value;
  if (currentQuarter !== 'all') {
    currentMonth = 'all';
    document.getElementById('monthSelect').value = 'all';
  }
  refreshFilterOptions();
  refreshCurrentOrigin();
});

// ---- Currency ----
document.getElementById('currencySeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON') return;
  currentCurrency = e.target.dataset.currency;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  refreshFilterOptions();
  refreshCurrentOrigin();
});

// ---- Distance unit ----
document.getElementById('distanceUnitSeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.unit) return;
  distanceUnit = e.target.dataset.unit;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  document.querySelector('#metricSeg button[data-metric="BilledMiles"]').textContent = distanceUnitShort();
  renderColumnsPanel();
  refreshCurrentOrigin();
});

// ---- Compare (YoY / MoM) ----
document.getElementById('compareSeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.compare) return;
  compareMode = e.target.dataset.compare;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  refreshCurrentOrigin();
});

let currentViewMode = 'both';
document.getElementById('viewSeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.view) return;
  const view = e.target.dataset.view;
  const wasTableOnly = currentViewMode === 'table';
  currentViewMode = view;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  const body = document.querySelector('.body');
  body.classList.remove('view-map', 'view-table');
  if (view === 'map') body.classList.add('view-map');
  else if (view === 'table') body.classList.add('view-table');
  if (wasTableOnly && view !== 'table') {
    // Leaving Table Only resets any column customization back to the default compact set,
    // rather than silently carrying it over - Table Only should always start fresh next time,
    // not remember whatever was left checked from an earlier session of it.
    selectedColumns = new Set(COMPACT_COLUMN_KEYS);
    renderColumnsPanel();
  }
  renderTable(); // column set depends on view mode (compact vs full selectable set)
  // A short delay lets the layout actually settle before touching the map, same fix already in
  // place for the header/stat-bar size changes. When the map becomes visible again (it may have
  // been hidden the whole time Table Only was active), a plain invalidateSize() isn't enough on
  // its own - it fixes rendering but not the viewport itself, since any earlier fitBounds() call
  // was computed against the map's old, hidden/narrow dimensions. Re-running the full render
  // recomputes and re-fits the bounds against the map's current, correct size.
  if (view === 'table') {
    setTimeout(() => map.invalidateSize(), 50);
  } else {
    setTimeout(() => { map.invalidateSize(); refreshCurrentOrigin(); }, 50);
  }
});

setupYearButtons();
init();

// The map's container height depends on the header/stat-bar layout above it, both of which
// have grown since this page's early versions (Bill To/Commodity picklists, the stat bar row).
// Leaflet caches its container size at init time and doesn't notice layout changes elsewhere
// on the page, which silently misaligns the overlay pane (lines, markers) even though the base
// tiles still look normal - invalidateSize() forces it to recheck. Called once after the
// initial layout settles, and again on any later resize.
window.addEventListener('load', () => setTimeout(() => map.invalidateSize(), 50));
window.addEventListener('resize', () => map.invalidateSize());
</script>
</body>
</html>
