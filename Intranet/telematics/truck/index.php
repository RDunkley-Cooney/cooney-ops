<?php
/**
 * Truck Reports - Trip Summary.
 *
 * dbo.PNetTruckData is one row per trip (per Rob: multiple trips per day per
 * vehicle), already a period summary - no coordinates, no driver column.
 * So unlike the Telematics report, there's no map here: this is a stat bar
 * + table page, reusing the same visual system and grouping/expand/Columns
 * mechanics.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('telematics-truck');

$units = [];
$vehicleTypes = [];
$dbError = null;
try {
    $pdo = get_pdo();
    $units = $pdo->query("
        SELECT DISTINCT VehicleNumber,
            CASE WHEN ISNUMERIC(VehicleNumber) = 1 THEN CAST(VehicleNumber AS INT) ELSE 999999999 END AS SortKey
        FROM dbo.vTruckData
        WHERE VehicleNumber IS NOT NULL AND VehicleNumber <> ''
        ORDER BY SortKey
    ")->fetchAll(PDO::FETCH_COLUMN);

    $vehicleTypes = $pdo->query("
        SELECT DISTINCT VehicleType
        FROM dbo.vTruckData
        WHERE VehicleType IS NOT NULL AND VehicleType <> ''
        ORDER BY VehicleType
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
<title>Truck Reports - Trip Summary</title>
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
    padding:6px 10px; font-size:11.5px; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; cursor:pointer; max-width:160px;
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

  /* Trend Chart pop-out modal - same format as the Day/Week/Month Customer
     Summary report's trend chart (customer-summary/daily.html): a centered
     overlay with a navy header (eyebrow + title + metric filter + close),
     and a Chart.js canvas in the body. */
  .modal-overlay{
    position:fixed; inset:0; z-index:3000; background:rgba(18,35,61,0.55);
    display:flex; align-items:center; justify-content:center; padding:24px;
  }
  .modal-box{
    background:var(--paper); border-radius:12px; width:100%; max-width:920px; max-height:85vh;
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
</style>
</head>
<body>

<div id="trendChartOverlay" class="modal-overlay" style="display:none;">
  <div class="modal-box" style="max-width:760px;">
    <div class="modal-header">
      <div>
        <div class="modal-eyebrow">Truck Reports</div>
        <h3>Trend by Day</h3>
      </div>
      <div class="modal-header-actions">
        <div class="seg" id="trendMetricSeg">
          <button data-trend-metric="all" class="active">All</button>
          <button data-trend-metric="distance">Distance</button>
          <button data-trend-metric="fuel">Fuel</button>
          <button data-trend-metric="economy">Fuel Economy</button>
          <button data-trend-metric="moving">Moving %</button>
          <button data-trend-metric="idle">Idle %</button>
          <button data-trend-metric="overspeed">Over Speed %</button>
        </div>
        <button class="modal-close" id="trendChartClose">&#10005;</button>
      </div>
    </div>
    <div class="modal-body">
      <div style="height:360px;"><canvas id="trendChartCanvas"></canvas></div>
    </div>
  </div>
</div>

<div id="anomaliesOverlay" class="modal-overlay" style="display:none;">
  <div class="modal-box" style="max-width:1400px; width:96vw;">
    <div class="modal-header">
      <div>
        <div class="modal-eyebrow">Truck Reports</div>
        <h3>Anomalies &mdash; Miles/Fuel Mismatch</h3>
      </div>
      <div class="modal-header-actions">
        <button class="modal-close" id="anomaliesClose">&#10005;</button>
      </div>
    </div>
    <div class="modal-body">
      <p id="anomaliesSummary" style="margin:0 0 12px; font-size:12.5px; color:var(--muted);">Loading&hellip;</p>
      <div style="overflow:auto; max-height:60vh;">
        <table id="anomaliesTable" style="width:100%; font-size:12px;">
          <thead>
            <tr>
              <th style="text-align:left;">Started</th>
              <th style="text-align:left;">Unit</th>
              <th>Miles</th>
              <th>Fuel</th>
              <th>PTO Time / Fuel</th>
              <th>Idle Time / Fuel</th>
              <th style="text-align:left;">Issue</th>
            </tr>
          </thead>
          <tbody id="anomaliesTableBody"></tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<div id="missingVehiclesOverlay" class="modal-overlay" style="display:none;">
  <div class="modal-box" style="max-width:700px; width:90vw;">
    <div class="modal-header">
      <div>
        <div class="modal-eyebrow">Truck Reports</div>
        <h3>Missing Vehicles &mdash; No Asset Info</h3>
      </div>
      <div class="modal-header-actions">
        <button class="modal-close" id="missingVehiclesClose">&#10005;</button>
      </div>
    </div>
    <div class="modal-body">
      <p id="missingVehiclesSummary" style="margin:0 0 12px; font-size:12.5px; color:var(--muted);">Loading&hellip;</p>
      <div style="overflow:auto; max-height:60vh;">
        <table id="missingVehiclesTable" style="width:100%; font-size:12px;">
          <thead>
            <tr>
              <th style="text-align:left;">Unit</th>
              <th style="text-align:left;">Type</th>
              <th>Trips</th>
              <th style="text-align:left;">Last Trip</th>
            </tr>
          </thead>
          <tbody id="missingVehiclesTableBody"></tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<div id="gpsPingsOverlay" class="modal-overlay" style="display:none;">
  <div class="modal-box" style="max-width:1600px; width:97vw;">
    <div class="modal-header">
      <div>
        <div class="modal-eyebrow">Truck Reports &middot; GPS Pings</div>
        <h3 id="gpsPingsTitle">Trip</h3>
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
                <th style="text-align:left;">Driver</th>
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

<?php if ($dbError): ?>
<div style="background:#fdf3e3; border-bottom:2px solid #c9762c; color:#5a3b12; padding:10px 20px; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; font-size:12.5px;">
  Unit dropdown couldn't load (database error): <?= h($dbError) ?>
  &mdash; the table below will still try to load independently.
</div>
<?php endif; ?>
<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><a href="../">Telematics Reports</a> &rsaquo; Truck Reports</nav>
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
      var KEY = 'telematics-truck-filters-collapsed';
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
          <button id="resetSelectionsBtn" title="Reset Unit/Type back to All" style="background:none; border:none; color:var(--amber); font-size:9px; text-transform:uppercase; letter-spacing:.05em; text-decoration:underline; cursor:pointer; font-family:inherit; padding:0;">Reset</button>
        </div>
        <div class="control-group-row stacked">
          <div id="unitSelect" class="msel-host"></div>
          <div id="vehicleTypeSelect" class="msel-host"></div>
          <div class="asset-search" id="assetSearch">
            <input type="text" id="assetSearchInput" class="asset-search-input" placeholder="Search unit&hellip;" autocomplete="off">
            <div class="asset-search-results" id="assetSearchResults"></div>
          </div>
        </div>
      </div>
      <div class="control-group" id="assetDetailsGroup">
        <div style="display:flex; align-items:center; justify-content:space-between; width:100%; gap:8px;">
          <span class="control-group-label">Asset Details</span>
          <button id="resetAssetDetailsBtn" title="Reset Make/Model/Year/Cab Type/Engine filters back to All" style="background:none; border:none; color:var(--amber); font-size:9px; text-transform:uppercase; letter-spacing:.05em; text-decoration:underline; cursor:pointer; font-family:inherit; padding:0;">Reset</button>
        </div>
        <div class="control-group-row" style="display:grid; grid-template-columns:1fr 1fr; gap:6px; width:100%;">
          <select id="assetMakeSelect" class="month-select" style="width:100%; max-width:none;">
            <option value="ALL">Make: All</option>
          </select>
          <select id="assetModelSelect" class="month-select" style="width:100%; max-width:none;">
            <option value="ALL">Model: All</option>
          </select>
          <select id="assetYearSelect" class="month-select" style="width:100%; max-width:none;">
            <option value="ALL">Year: All</option>
          </select>
          <select id="cabTypeSelect" class="month-select" style="width:100%; max-width:none;">
            <option value="ALL">Cab: All</option>
          </select>
          <select id="engineMakeSelect" class="month-select" style="width:100%; max-width:none;">
            <option value="ALL">Engine Make: All</option>
          </select>
          <select id="engineModelSelect" class="month-select" style="width:100%; max-width:none;">
            <option value="ALL">Engine Model: All</option>
          </select>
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
          <span class="control-group-label">Fuel</span>
          <div class="seg" id="fuelUnitSeg">
            <button data-unit="gal" class="active">Gallons</button>
            <button data-unit="l">Litres</button>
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
      <div class="control-group" id="zeroValueGroup" title="Each hides matching trips from the table AND from every stat/aggregate calculation - not just a display filter.">
        <span class="control-group-label">Zero-Value Trips</span>
        <div class="control-group-row" style="display:grid; grid-template-columns:1fr 1fr; gap:6px; width:100%;">
          <select id="zeroMilesSelect" class="month-select" style="width:100%; max-width:none;">
            <option value="show" selected>0 Miles: Show</option>
            <option value="hide">0 Miles: Hide</option>
          </select>
          <select id="zeroFuelSelect" class="month-select" style="width:100%; max-width:none;">
            <option value="show" selected>0 Fuel: Show</option>
            <option value="hide">0 Fuel: Hide</option>
          </select>
          <select id="zeroIdleFuelSelect" class="month-select" style="width:100%; max-width:none;">
            <option value="show" selected>0 Idle Fuel: Show</option>
            <option value="hide">0 Idle Fuel: Hide</option>
          </select>
          <select id="zeroPtoFuelSelect" class="month-select" style="width:100%; max-width:none;">
            <option value="show" selected>0 PTO Fuel: Show</option>
            <option value="hide">0 PTO Fuel: Hide</option>
          </select>
        </div>
      </div>
    </div>
  </header>
  <div class="stat-bar" id="statBar"></div>
  <div class="body" id="truckBody">
    <div class="side-header">
      <div class="n" id="rowCount">0</div>
      <div class="l" id="rowCountLabel">Trips</div>
    </div>
    <div class="table-search">
      <div class="seg small" id="expandCollapseSeg">
        <button data-action="all">+ All</button>
        <button data-action="none">- All</button>
      </div>
      <div class="seg small" id="groupBySeg">
        <button data-group="none" class="active">All Trips</button>
        <button data-group="unit">By Unit</button>
        <button data-group="day">By Day</button>
        <button data-group="make">By Make</button>
        <button data-group="model">By Model</button>
        <button data-group="year">By Year</button>
        <button data-group="engine">By Engine</button>
        <button data-group="cabtype">By Cab Type</button>
      </div>
      <div class="seg small" id="trendChartOpenSeg">
        <button data-open-trend-chart="1">Trend Chart</button>
      </div>
      <div class="seg small" id="anomaliesOpenSeg" title="Trips with 0 miles but fuel consumed, or miles driven but 0 fuel logged.">
        <button data-open-anomalies="1">Anomalies</button>
      </div>
      <div class="seg small" id="missingVehiclesOpenSeg" title="Units with trips in the current date range that have no matching row in dbo.VehicleAssetInfo yet.">
        <button data-open-missing-vehicles="1">Missing Vehicles</button>
      </div>
      <div class="columns-filter" id="columnsFilter">
        <button class="columns-btn" id="columnsBtn" title="Applies to trip rows - All Trips mode, or once you expand a group down to individual trips.">Columns &#9662;</button>
        <div class="columns-panel" id="columnsPanel"></div>
      </div>
    </div>
    <div class="table-wrap-outer">
      <div class="loading-veil" id="tableVeil"></div>
      <div class="table-wrap">
        <table id="tripTable">
          <thead id="tripTableHead"></thead>
          <tbody id="tripTableBody">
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
<script src="<?= BASE_URL ?>/assets/vendor/chart.umd.min.js"></script>
<?php require __DIR__ . '/../_msel.php'; ?>
<script>
const API_URL = 'api/data.php';
let ALL_UNITS = <?= json_encode($units) ?>;
let ALL_VEHICLE_TYPES = <?= json_encode($vehicleTypes) ?>;

// Optional columns the user can show/hide, grouped by category for the picker.
// Core columns (Unit, Start, End) are always shown and not in this list.
const COLUMN_DEFS = [
  // Derived, not stored on PNetTruckData itself (which has no driver column
  // at all) -- the server resolves this per trip from dbo.vGPSPosition's raw
  // pings for that vehicle during the trip's own time window. Comma-separated
  // when a trip shows more than one driver (mid-trip swap, or a bad driver
  // tag on some pings) -- deliberately not collapsed to a single "the"
  // driver. rawText so it never gets treated as a number to format/round.
  { key: 'drivers', label: 'Driver(s)', category: 'Trip Summary', hiddenByDefault: false, rawText: true, left: true },
  { key: 'miles', altKey: 'km', unitGroup: 'distance', sortKey: 'miles', label: 'Miles', category: 'Trip Summary', hiddenByDefault: false },
  { key: 'fuelG', altKey: 'fuelL', unitGroup: 'fuel', sortKey: 'fuel', label: 'Fuel', category: 'Trip Summary', hiddenByDefault: false },
  { key: 'fuelEconomyMpg', altKey: 'fuelEconomyL100km', unitGroup: 'economy', sortKey: 'economy', label: 'Fuel Economy', category: 'Trip Summary', hiddenByDefault: false },
  { key: 'movingTimePct', sortKey: 'moving', label: 'Moving %', category: 'Trip Summary', hiddenByDefault: false, decimals: 2, suffix: '%' },
  { key: 'totalIdlePct', sortKey: 'idle', label: 'Idle %', category: 'Trip Summary', hiddenByDefault: false, decimals: 2, suffix: '%' },
  { key: 'overSpeedPct', sortKey: 'overspeed', label: 'Over Speed %', category: 'Trip Summary', hiddenByDefault: false, decimals: 2, suffix: '%' },

  { key: 'odometerStart', altKey: 'odometerStartKm', unitGroup: 'distance', label: 'Odometer Start', category: 'Distance', hiddenByDefault: true },
  { key: 'odometerEnd', altKey: 'odometerEndKm', unitGroup: 'distance', label: 'Odometer End', category: 'Distance', hiddenByDefault: true },

  { key: 'movingFuelG', altKey: 'movingFuelL', unitGroup: 'fuel', label: 'Moving Fuel', category: 'Fuel', hiddenByDefault: true },
  { key: 'ptoFuelG', altKey: 'ptoFuelL', unitGroup: 'fuel', label: 'PTO Fuel', category: 'Fuel', hiddenByDefault: true },
  { key: 'shortIdleFuelG', altKey: 'shortIdleFuelL', unitGroup: 'fuel', label: 'Short Idle Fuel', category: 'Fuel', hiddenByDefault: true },
  { key: 'longIdleFuelG', altKey: 'longIdleFuelL', unitGroup: 'fuel', label: 'Long Idle Fuel', category: 'Fuel', hiddenByDefault: true },

  { key: 'movingFuelEconomyMpg', altKey: 'movingFuelEconomyL100km', unitGroup: 'economy', label: 'Moving Fuel Economy', category: 'Fuel Economy', hiddenByDefault: true },
  { key: 'topGearFuelEconomyMpg', altKey: 'topGearFuelEconomyL100km', unitGroup: 'economy', label: 'Top Gear Fuel Economy', category: 'Fuel Economy', hiddenByDefault: true },
  { key: 'cruiseFuelEconomyMpg', altKey: 'cruiseFuelEconomyL100km', unitGroup: 'economy', label: 'Cruise Fuel Economy', category: 'Fuel Economy', hiddenByDefault: true },

  { key: 'movingTimeMin', label: 'Moving Time (min)', category: 'Time', hiddenByDefault: true, decimals: 0 },
  { key: 'engineTimeMin', label: 'Engine Time (min)', category: 'Time', hiddenByDefault: true, decimals: 0 },
  { key: 'engineTimePct', label: 'Engine %', category: 'Time', hiddenByDefault: true, decimals: 2, suffix: '%' },

  { key: 'shortIdleMin', label: 'Short Idle (min)', category: 'Idle', hiddenByDefault: true, decimals: 0 },
  { key: 'shortIdlePct', label: 'Short Idle %', category: 'Idle', hiddenByDefault: true, decimals: 2, suffix: '%' },
  { key: 'longIdleMin', label: 'Long Idle (min)', category: 'Idle', hiddenByDefault: true, decimals: 0 },
  { key: 'longIdlePct', label: 'Long Idle %', category: 'Idle', hiddenByDefault: true, decimals: 2, suffix: '%' },
  { key: 'totalIdleMin', label: 'Total Idle (min)', category: 'Idle', hiddenByDefault: true, decimals: 0 },

  { key: 'ptoMin', label: 'PTO Time (min)', category: 'PTO', hiddenByDefault: true, decimals: 0 },
  { key: 'ptoPct', label: 'PTO %', category: 'PTO', hiddenByDefault: true, decimals: 2, suffix: '%' },

  { key: 'excessSpeedPct', label: 'Excess Speed %', category: 'Speed / RPM', hiddenByDefault: true, decimals: 2, suffix: '%' },
  { key: 'overRpmPct', label: 'Over RPM %', category: 'Speed / RPM', hiddenByDefault: true, decimals: 2, suffix: '%' },

  { key: 'topGearPct', label: 'Top Gear %', category: 'Top Gear / Cruise', hiddenByDefault: true, decimals: 2, suffix: '%' },
  { key: 'cruisePct', label: 'Cruise %', category: 'Top Gear / Cruise', hiddenByDefault: true, decimals: 2, suffix: '%' },

  { key: 'brakeApplications', label: 'Brake Applications', category: 'Braking', hiddenByDefault: true, decimals: 0 },
  { key: 'brakeAppliedMile', altKey: 'brakeAppliedKm', unitGroup: 'distance', label: 'Brake Applied / Mile', category: 'Braking', hiddenByDefault: true, decimals: 2 },

  { key: 'seatBeltPct', label: 'Seat Belt %', category: 'Vehicle Condition', hiddenByDefault: true, decimals: 2, suffix: '%' },
  { key: 'seatBeltReportedPct', label: 'Seat Belt Reported %', category: 'Vehicle Condition', hiddenByDefault: true, decimals: 2, suffix: '%' },
  { key: 'fuelLevel1Pct', label: 'Fuel Level 1 %', category: 'Vehicle Condition', hiddenByDefault: true, decimals: 2, suffix: '%' },
  { key: 'fuelLevel2Pct', label: 'Fuel Level 2 %', category: 'Vehicle Condition', hiddenByDefault: true, decimals: 2, suffix: '%' },
  { key: 'exhaustFuelTankPct', label: 'Exhaust Fuel Tank %', category: 'Vehicle Condition', hiddenByDefault: true, decimals: 2, suffix: '%' },

  { key: 'vehicleCompany', label: 'Vehicle Company', category: 'Misc', hiddenByDefault: true, left: true },
  { key: 'vehicleType', label: 'Vehicle Type', category: 'Misc', hiddenByDefault: true, left: true },
  { key: 'notes', label: 'Notes', category: 'Misc', hiddenByDefault: true, left: true },

  // Asset dimensions, from dbo.VehicleAssetInfo (manually-maintained make/model/
  // year/engine/cab type -- see the Asset Details filters above).
  { key: 'make', label: 'Make', category: 'Asset', hiddenByDefault: true, left: true },
  { key: 'model', label: 'Model', category: 'Asset', hiddenByDefault: true, left: true },
  { key: 'cabType', label: 'Cab Type', category: 'Asset', hiddenByDefault: true, left: true },
  { key: 'assetYear', label: 'Year', category: 'Asset', hiddenByDefault: true },
  { key: 'engineMake', label: 'Engine Make', category: 'Asset', hiddenByDefault: true, left: true },
  { key: 'engineModel', label: 'Engine Model', category: 'Asset', hiddenByDefault: true, left: true },
];
const hiddenColumns = new Set(COLUMN_DEFS.filter(c => c.hiddenByDefault).map(c => c.key));

const GROUP_LABELS = {
  unit: 'Unit', day: 'Day',
  make: 'Make', model: 'Model', year: 'Year', engine: 'Engine', cabtype: 'Cab Type',
};

const state = {
  start: null, end: null, preset: 'today',
  unit: 'ALL', vehicleType: 'ALL',
  assetMake: 'ALL', assetModel: 'ALL', assetYear: 'ALL', engineMake: 'ALL', engineModel: 'ALL', cabType: 'ALL',
  distanceUnit: 'mi', fuelUnit: 'gal', economyUnit: 'mpg', excludeZeroMiles: false,
  excludeZeroFuel: false, excludeZeroIdleFuel: false, excludeZeroPtoFuel: false,
  group: 'none', sort: 'start', dir: 'desc', page: 1,
};
let lastStats = null;
let lastFlatRows = [];
let lastGroups = [];
let lastTrendDays = [];
const groupDetailCache = {};

// ---- Trend Chart pop-out (Chart.js, matching the Day/Week/Month Customer
// Summary report's trend-chart modal format). Colors are the validated
// categorical order from the data-viz palette (fixed order, never cycled;
// passes the adjacent-pair CVD/contrast checks for a multi-line chart).
const TREND_METRICS = [
  { key: 'distance', title: 'Distance', unitGroup: 'distance', color: '#2a78d6', getVal: d => state.distanceUnit === 'km' ? d.totalKm : d.totalMiles },
  { key: 'fuel', title: 'Fuel', unitGroup: 'fuel', color: '#eb6834', getVal: d => state.fuelUnit === 'l' ? d.totalFuelL : d.totalFuelG },
  { key: 'economy', title: 'Fuel Economy', unitGroup: 'economy', color: '#1baf7a', getVal: d => state.economyUnit === 'l100km' ? d.avgL100km : d.avgMpg },
  { key: 'moving', title: 'Moving %', suffix: '%', color: '#eda100', getVal: d => d.avgMovingPct },
  { key: 'idle', title: 'Idle %', suffix: '%', color: '#e87ba4', getVal: d => d.avgIdlePct },
  { key: 'overspeed', title: 'Over Speed %', suffix: '%', color: '#008300', getVal: d => d.avgOverSpeedPct },
];

function esc(v){
  if(v === null || v === undefined) return '';
  return String(v).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
}
// "Mon, Nov 2 12:19" -- the year only when it isn't the current one
function fmtDateTime(t){
  if(!t) return '';
  const p = String(t).replace('T', ' ');
  return formatDayLabel(p.slice(0, 10)) + ' ' + p.slice(11, 16);
}
function formatDayLabel(dayStr){
  if(!dayStr) return '';
  const d = new Date(dayStr + 'T00:00:00Z');
  if(isNaN(d.getTime())) return dayStr;
  const o = { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' };
  if(d.getUTCFullYear() !== new Date().getFullYear()) o.year = 'numeric';   // year only when it isn't the current year
  return d.toLocaleDateString('en-US', o);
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
function fuelLabel(){ return state.fuelUnit === 'l' ? 'L' : 'Gal'; }
function fuelToDisplay(gal, l){
  if(state.fuelUnit === 'l') return l != null ? Number(l) : (gal != null ? Number(gal) * 3.78541 : null);
  return gal != null ? Number(gal) : (l != null ? Number(l) / 3.78541 : null);
}
function economyLabel(){ return state.economyUnit === 'l100km' ? 'L/100km' : 'Mpg'; }
function economyToDisplay(mpg, l100km){
  // These are independently-sourced/derived columns, not a simple inverse
  // conversion of each other - always prefer whichever the DB actually has
  // for the requested unit rather than computing our own conversion.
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
      : c.unitGroup === 'fuel' ? `${c.label} (${fuelLabel()})`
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
  else if(c.unitGroup === 'fuel') v = fuelToDisplay(r[c.key], r[c.altKey]);
  else if(c.unitGroup === 'economy') v = economyToDisplay(r[c.key], r[c.altKey]);
  else v = r[c.key];
  if(v === null || v === undefined || v === '') return '';
  const num = Number(v);
  if(isNaN(num)) return esc(v);
  // Per-column decimals wins (e.g. BrakeAppliedMile is decimal(5,2), not the
  // usual 1-decimal distance columns); otherwise fall back to what actually
  // matches the source column's type - fuel is decimal(8,3), economy and
  // percent fields are decimal(_,2), everything else defaults to whole numbers.
  const decimals = c.decimals != null ? c.decimals
    : c.unitGroup === 'distance' ? 1
    : c.unitGroup === 'fuel' ? 3
    : c.unitGroup === 'economy' ? 2
    : 0;
  return fmtNum(num, decimals) + (c.suffix || '');
}

// ---- Table: head ----
function renderTableHead(group){
  const g = group ?? state.group;
  const thead = document.getElementById('tripTableHead');
  if(g === 'none'){
    thead.innerHTML = `<tr>
      <th data-sort="unit" style="text-align:left;">Unit</th>
      <th data-sort="start" class="sorted">Start Date</th>
      <th data-sort="start">Start Time</th>
      <th data-sort="end">End Date</th>
      <th data-sort="end">End Time</th>
      ${visibleColumnDefs().map(c => `<th data-sort="${c.sortKey || c.key}" ${c.left ? 'style="text-align:left;"' : ''}>${columnHeaderLabel(c)}</th>`).join('')}
      <th>GPS</th>
    </tr>`;
  } else {
    const label = GROUP_LABELS[g];
    thead.innerHTML = `<tr>
      <th data-sort="label" style="text-align:left;">${label}</th>
      <th data-sort="trips">Trips</th>
      <th data-sort="units">Units</th>
      <th data-sort="miles">${distLabel()}</th>
      <th data-sort="fuel">Fuel (${fuelLabel()})</th>
      <th data-sort="economy">Fuel Economy (${economyLabel()})</th>
      <th data-sort="moving">Moving %</th>
      <th data-sort="idle">Idle %</th>
      <th data-sort="overspeed">Over Spd %</th>
      <th data-sort="first">First Trip</th>
      <th data-sort="last">Last Trip</th>
    </tr>`;
  }
  markSortedHeader();
}
function columnHeaderLabel(c){
  if(c.unitGroup === 'distance') return `${c.label} (${distLabel()})`;
  if(c.unitGroup === 'fuel') return `${c.label} (${fuelLabel()})`;
  if(c.unitGroup === 'economy') return `${c.label} (${economyLabel()})`;
  return c.label;
}
function markSortedHeader(){
  const thead = document.getElementById('tripTableHead');
  [...thead.querySelectorAll('th')].forEach(th => {
    th.classList.remove('sorted', 'asc');
    if(th.dataset.sort === state.sort){
      th.classList.add('sorted');
      if(state.dir === 'asc') th.classList.add('asc');
    }
  });
}

// ---- Table: flat trip rows ----
function tripRowHTML(r, hideUnit){
  return `
    <tr>
      ${hideUnit ? '' : `<td>${esc(r.unit)}</td>`}
      <td>${fmtDateOnly(r.start)}</td>
      <td>${fmtTimeOnly(r.start)}</td>
      <td>${fmtDateOnly(r.end)}</td>
      <td>${fmtTimeOnly(r.end)}</td>
      ${visibleColumnDefs().map(c => `<td>${columnCellValue(r, c)}</td>`).join('')}
      <td class="ping-cell"><button class="ping-btn" data-trip-id="${r.id}" data-unit="${esc(r.unit)}" data-start="${esc(r.start)}" data-end="${esc(r.end)}">Pings</button></td>
    </tr>
  `;
}
function leafThClass(sortState, key){
  if(!sortState || sortState.sort !== key) return '';
  return 'sorted' + (sortState.dir === 'asc' ? ' asc' : '');
}
function leafSortValue(r, key){
  if(key === 'unit') return r.unit;
  if(key === 'start') return r.start;
  if(key === 'end') return r.end;
  const c = COLUMN_DEFS.find(cd => cd.key === key);
  if(!c) return r[key];
  if(c.rawText) return r[key];
  if(c.unitGroup === 'distance') return distToDisplay(r[c.key], r[c.altKey]);
  if(c.unitGroup === 'fuel') return fuelToDisplay(r[c.key], r[c.altKey]);
  if(c.unitGroup === 'economy') return economyToDisplay(r[c.key], r[c.altKey]);
  return r[key];
}
function compareForLeafSort(a, b, key, dir){
  if(key === 'unit'){
    const na = parseInt(a.unit, 10), nb = parseInt(b.unit, 10);
    if(!isNaN(na) && !isNaN(nb)){
      return dir === 'asc' ? na - nb : nb - na;
    }
  }
  let va = leafSortValue(a, key), vb = leafSortValue(b, key);
  if(va === null || va === undefined) va = '';
  if(vb === null || vb === undefined) vb = '';
  let cmp;
  if(typeof va === 'number' && typeof vb === 'number') cmp = va - vb;
  else cmp = String(va).localeCompare(String(vb), undefined, { numeric: true });
  return dir === 'asc' ? cmp : -cmp;
}
function tripDetailTableHTML(rows, hideUnit, sortState){
  const st = sortState || { sort: 'start', dir: 'asc' };
  const sorted = [...rows].sort((a, b) => compareForLeafSort(a, b, st.sort, st.dir));
  return `
    <table>
      <thead><tr>
        ${hideUnit ? '' : `<th data-sort="unit" class="${leafThClass(st, 'unit')}" style="text-align:left;">Unit</th>`}
        <th data-sort="start" class="${leafThClass(st, 'start')}">Start Date</th>
        <th data-sort="start" class="${leafThClass(st, 'start')}">Start Time</th>
        <th data-sort="end" class="${leafThClass(st, 'end')}">End Date</th>
        <th data-sort="end" class="${leafThClass(st, 'end')}">End Time</th>
        ${visibleColumnDefs().map(c => `<th data-sort="${c.key}" class="${leafThClass(st, c.key)}" ${c.left ? 'style="text-align:left;"' : ''}>${columnHeaderLabel(c)}</th>`).join('')}
        <th>GPS</th>
      </tr></thead>
      <tbody>${sorted.map(r => tripRowHTML(r, hideUnit)).join('')}</tbody>
    </table>
  `;
}
function renderFlatTable(rows){
  lastFlatRows = rows;
  const tbody = document.getElementById('tripTableBody');
  const colCount = 6 + visibleColumnDefs().length;
  if(!rows.length){
    tbody.innerHTML = `<tr><td colspan="${colCount}" class="empty-state">No trips match these filters.</td></tr>`;
    return;
  }
  tbody.innerHTML = rows.map(r => tripRowHTML(r, false)).join('');
}

// ---- Table: grouped summary rows ----
function renderGroupTable(groups){
  lastGroups = groups;
  const tbody = document.getElementById('tripTableBody');
  if(!groups.length){
    tbody.innerHTML = `<tr><td colspan="11" class="empty-state">No trips match these filters.</td></tr>`;
    return;
  }
  tbody.innerHTML = groupRowsHTML(groups, [], state.group);
}

// ---- Expand: some groupings (Make/Model -> Unit; Year -> Model -> Cab Type
// -> Unit) drill through intermediate group levels before reaching individual
// trips, so an expanded row can hold either another (nested) group table or
// a leaf trip table. Every row, at any depth, is identified by its full
// ancestor "path" (an array of {type, value}), which is also what's sent to
// the server so it knows which level to return next.
function pathKey(path){
  return path.map(p => `${p.type}=${encodeURIComponent(String(p.value))}`).join('&');
}
function groupRowsHTML(groups, path, levelType){
  return groups.map(g => {
    const thisPath = [...path, { type: levelType, value: g.key }];
    const pk = pathKey(thisPath);
    const displayLabel = levelType === 'day' ? formatDayLabel(g.label) : g.label;
    const distVal = state.distanceUnit === 'km' ? g.totalKm : g.totalMiles;
    const fuelVal = state.fuelUnit === 'l' ? g.totalFuelL : g.totalFuelG;
    const economyVal = state.economyUnit === 'l100km' ? g.avgL100km : g.avgMpg;
    return `
      <tr class="group-row" data-pathkey="${esc(pk)}" data-path="${esc(encodeURIComponent(JSON.stringify(thisPath)))}">
        <td><span class="chevron">&#9656;</span>${esc(displayLabel)}</td>
        <td>${g.tripCount.toLocaleString()}</td>
        <td>${g.unitCount}</td>
        <td>${fmtNum(distVal, 1)}</td>
        <td>${fmtNum(fuelVal, 1)}</td>
        <td>${fmtNum(economyVal, 2)}</td>
        <td>${g.avgMovingPct}%</td>
        <td>${g.avgIdlePct}%</td>
        <td>${g.avgOverSpeedPct}%</td>
        <td>${fmtDateTime(g.firstTrip)}</td>
        <td>${fmtDateTime(g.lastTrip)}</td>
      </tr>
      <tr class="group-detail-row" data-detail-for="${esc(pk)}" style="display:none;">
        <td colspan="11"><div class="group-detail-wrap"></div></td>
      </tr>
    `;
  }).join('');
}
function groupTableHTML(groups, path, levelType){
  if(!groups.length) return `<div class="group-detail-note">No trips match these filters.</div>`;
  return `
    <table style="width:100%; font-size:12px;">
      <thead>
        <tr>
          <th style="text-align:left;">${esc(GROUP_LABELS[levelType] || levelType)}</th>
          <th>Trips</th><th>Units</th><th>${distLabel()}</th><th>Fuel (${fuelLabel()})</th>
          <th>Fuel Economy (${economyLabel()})</th><th>Moving %</th><th>Idle %</th><th>Over Spd %</th>
          <th>First Trip</th><th>Last Trip</th>
        </tr>
      </thead>
      <tbody>${groupRowsHTML(groups, path, levelType)}</tbody>
    </table>
  `;
}

const leafSortState = {}; // cacheKey (pathKey) -> { sort, dir } - each expanded leaf table sorts independently
function renderDetailInto(wrapEl, data, path, cacheKey){
  if(data.kind === 'groups'){
    let html = groupTableHTML(data.groups, path, data.nextType);
    if(data.truncated){
      html += `<div class="group-detail-note">Showing the first ${data.groups.length.toLocaleString()} groups &mdash; narrow the date range or filters to see the rest.</div>`;
    }
    wrapEl.innerHTML = html;
    return;
  }
  const hideUnit = path[path.length - 1].type === 'unit';
  if(!leafSortState[cacheKey]) leafSortState[cacheKey] = { sort: 'start', dir: 'asc' };
  let html = tripDetailTableHTML(data.rows, hideUnit, leafSortState[cacheKey]);
  if(data.truncated){
    html += `<div class="group-detail-note">Showing the first ${data.rows.length.toLocaleString()} of ${data.totalInGroup.toLocaleString()} trips &mdash; narrow the date range or filters to see the rest.</div>`;
  }
  wrapEl.innerHTML = html;
}
function loadGroupDetail(path, wrapEl, cacheKey){
  wrapEl.innerHTML = '<div class="group-detail-loading">Loading&hellip;</div>';
  const params = new URLSearchParams({
    mode: 'group_detail', groupPath: JSON.stringify(path),
    start: state.start, end: state.end, unit: state.unit, vehicleType: state.vehicleType,
    assetMake: state.assetMake, assetModel: state.assetModel, assetYear: state.assetYear,
    engineMake: state.engineMake, engineModel: state.engineModel, cabType: state.cabType,
    excludeZeroMiles: state.excludeZeroMiles ? '1' : '0',
    excludeZeroFuel: state.excludeZeroFuel ? '1' : '0',
    excludeZeroIdleFuel: state.excludeZeroIdleFuel ? '1' : '0',
    excludeZeroPtoFuel: state.excludeZeroPtoFuel ? '1' : '0',
  });
  fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(!data.ok){ wrapEl.innerHTML = `<div class="group-detail-note">Couldn't load: ${esc(data.error)}</div>`; return; }
      groupDetailCache[cacheKey] = data;
      renderDetailInto(wrapEl, data, path, cacheKey);
    })
    .catch(err => { wrapEl.innerHTML = `<div class="group-detail-note">Couldn't load.</div>`; console.error(err); });
}
function toggleGroupRow(row){
  const pk = row.dataset.pathkey;
  const detailRow = document.querySelector(`.group-detail-row[data-detail-for="${CSS.escape(pk)}"]`);
  if(!detailRow) return;
  const opening = detailRow.style.display === 'none';
  detailRow.style.display = opening ? 'table-row' : 'none';
  row.classList.toggle('expanded', opening);
  if(!opening) return;
  const wrapEl = detailRow.querySelector('.group-detail-wrap');
  const path = JSON.parse(decodeURIComponent(row.dataset.path));
  if(groupDetailCache[pk]) renderDetailInto(wrapEl, groupDetailCache[pk], path, pk);
  else loadGroupDetail(path, wrapEl, pk);
}
document.getElementById('expandCollapseSeg').addEventListener('click', e => {
  const btn = e.target.closest('button');
  if(!btn) return;
  const expand = btn.dataset.action === 'all';
  // Only the top-level rows -- expanding every nested level automatically
  // would mean an unbounded number of requests for a deep chain like Year.
  document.querySelectorAll('#tripTableBody > tr.group-row').forEach(row => {
    const pk = row.dataset.pathkey;
    const detailRow = document.querySelector(`.group-detail-row[data-detail-for="${CSS.escape(pk)}"]`);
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
  // Only top-level open rows are restored -- a filter/unit-toggle change
  // invalidates the underlying data anyway, so deeper drill-downs the user
  // had open just re-collapse; they're one click away to reopen.
  const openKeys = [...document.querySelectorAll('#tripTableBody > tr.group-detail-row')]
    .filter(tr => tr.style.display !== 'none')
    .map(tr => tr.dataset.detailFor);
  renderGroupTable(lastGroups);
  openKeys.forEach(pk => {
    const row = document.querySelector(`#tripTableBody > tr.group-row[data-pathkey="${CSS.escape(pk)}"]`);
    const detailRow = document.querySelector(`#tripTableBody > tr.group-detail-row[data-detail-for="${CSS.escape(pk)}"]`);
    if(!row || !detailRow) return;
    detailRow.style.display = 'table-row';
    row.classList.add('expanded');
    const wrapEl = detailRow.querySelector('.group-detail-wrap');
    const path = JSON.parse(decodeURIComponent(row.dataset.path));
    if(groupDetailCache[pk]) renderDetailInto(wrapEl, groupDetailCache[pk], path, pk);
  });
}

document.getElementById('tripTableBody').addEventListener('click', e => {
  const leafTh = e.target.closest('.group-detail-wrap th[data-sort]');
  if(leafTh){
    const wrapEl = leafTh.closest('.group-detail-wrap');
    const detailRow = wrapEl.closest('tr.group-detail-row');
    const cacheKey = detailRow.dataset.detailFor;
    const data = groupDetailCache[cacheKey];
    if(!data || data.kind !== 'trips') return;
    const st = leafSortState[cacheKey] || (leafSortState[cacheKey] = { sort: 'start', dir: 'asc' });
    if(st.sort === leafTh.dataset.sort){
      st.dir = st.dir === 'asc' ? 'desc' : 'asc';
    } else {
      st.sort = leafTh.dataset.sort;
      st.dir = 'asc';
    }
    const row = detailRow.previousElementSibling;
    const path = row ? JSON.parse(decodeURIComponent(row.dataset.path)) : [];
    renderDetailInto(wrapEl, data, path, cacheKey);
    return;
  }
  const groupRow = e.target.closest('tr.group-row');
  if(groupRow) toggleGroupRow(groupRow);
});

document.getElementById('tripTableHead').addEventListener('click', e => {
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
  state.sort = state.group === 'none' ? 'start' : 'label';
  state.dir = state.group === 'none' ? 'desc' : 'asc';
  state.page = 1;
  clearDetailCaches();
  fetchData();
});

// ---- Stat bar ----
function renderStats(stats){
  lastStats = stats;
  const dist = state.distanceUnit === 'km' ? stats.totalKm : stats.totalMiles;
  const fuel = state.fuelUnit === 'l' ? stats.totalFuelL : stats.totalFuelG;
  const economy = state.economyUnit === 'l100km' ? stats.avgL100km : stats.avgMpg;
  const rows = [
    ['Trips', stats.tripCount.toLocaleString()],
    ['Active Units', stats.activeUnits.toLocaleString()],
    [distLabel(), Math.round(dist).toLocaleString()],
    ['Fuel (' + fuelLabel() + ')', Math.round(fuel).toLocaleString()],
    ['Avg Economy', economy + ' ' + economyLabel()],
    ['Avg Moving %', stats.avgMovingPct + '%'],
    ['Avg Idle %', stats.avgIdlePct + '%'],
    ['Avg Over Spd %', stats.avgOverSpeedPct + '%'],
  ];
  document.getElementById('statBar').innerHTML = rows.map(([k, v]) => `
    <div class="stat"><div class="k">${k}</div><div class="v">${v}</div></div>
  `).join('');
}

// ---- Trend Chart pop-out (same format as the Day/Week/Month Customer
// Summary report: a modal with a metric-filter seg and a Chart.js canvas) ----
function trendMetricLabel(m){
  if(m.unitGroup === 'distance') return `${m.title} (${distLabel()})`;
  if(m.unitGroup === 'fuel') return `${m.title} (${fuelLabel()})`;
  if(m.unitGroup === 'economy') return `${m.title} (${economyLabel()})`;
  return m.title;
}
function formatTrendValue(m, v){
  if(v === null || v === undefined || isNaN(v)) return '';
  const decimals = m.unitGroup === 'economy' ? 2 : 1;
  return fmtNum(v, decimals) + (m.suffix || '');
}
function shortDayLabel(dayStr){
  if(!dayStr) return '';
  const d = new Date(dayStr.slice(0, 10) + 'T00:00:00Z');
  if(isNaN(d.getTime())) return dayStr;
  return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', timeZone: 'UTC' });
}

let trendChartInstance = null;
let trendChartVisible = false;
let trendMetricMode = 'all'; // 'all' or one of TREND_METRICS' keys

function renderTrendChart(){
  const canvas = document.getElementById('trendChartCanvas');
  if(!canvas || typeof Chart === 'undefined') return;
  // Only bother rendering while the pop-out modal is actually open - avoids
  // wasted work and Chart.js sizing glitches on a zero-size canvas.
  if(!trendChartVisible) return;

  if(trendChartInstance){ trendChartInstance.destroy(); trendChartInstance = null; }
  const days = lastTrendDays;
  if(!days || !days.length) return;

  const labels = days.map(d => shortDayLabel(d.day));
  const activeMetrics = trendMetricMode === 'all' ? TREND_METRICS : TREND_METRICS.filter(m => m.key === trendMetricMode);

  // In "All" mode the metrics share very different scales (miles, gallons,
  // mpg, percents) - per the one-axis rule, that means one shared chart only
  // works if every series is indexed to a common base, so each line is
  // normalized to 0-100% of its own max rather than plotted in raw units.
  // A single metric plots in its own real units on its own axis.
  const datasets = activeMetrics.map(m => {
    const raw = days.map(d => Number(m.getVal(d)) || 0);
    const maxVal = Math.max(...raw, 0);
    const values = (trendMetricMode === 'all' && maxVal > 0) ? raw.map(v => (v / maxVal) * 100) : raw;
    return {
      label: trendMetricLabel(m),
      data: values,
      rawData: raw,
      borderColor: m.color,
      backgroundColor: m.color,
      borderWidth: 2,
      pointRadius: 0,
      pointHoverRadius: 4,
      tension: 0.15,
      metricRef: m,
    };
  });

  const scales = {
    x: { grid: { color: '#efece2' }, ticks: { color: '#6b7686', font: { size: 10 } } },
    y: trendMetricMode === 'all'
      ? { grid: { color: '#efece2' }, ticks: { color: '#6b7686', font: { size: 10 }, callback: v => v + '%' }, title: { display: true, text: 'Percent of each metric\'s peak day', color: '#6b7686', font: { size: 10 } } }
      : { grid: { color: '#efece2' }, ticks: { color: '#6b7686', font: { size: 10 } } },
  };

  trendChartInstance = new Chart(canvas, {
    type: 'line',
    data: { labels, datasets },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      interaction: { mode: 'index', intersect: false },
      plugins: {
        legend: { display: trendMetricMode === 'all', position: 'top', labels: { color: '#1b2430', font: { size: 11 } } },
        tooltip: {
          callbacks: {
            label: ctx => {
              const m = ctx.dataset.metricRef;
              const raw = ctx.dataset.rawData ? ctx.dataset.rawData[ctx.dataIndex] : ctx.parsed.y;
              return `${trendMetricLabel(m)}: ${formatTrendValue(m, raw)}`;
            },
          },
        },
      },
      scales,
    },
  });
}

document.getElementById('trendMetricSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON' || !e.target.dataset.trendMetric) return;
  trendMetricMode = e.target.dataset.trendMetric;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  renderTrendChart();
});
document.getElementById('trendChartOpenSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON' || !e.target.dataset.openTrendChart) return;
  trendChartVisible = true;
  document.getElementById('trendChartOverlay').style.display = 'flex';
  renderTrendChart();
});
document.getElementById('trendChartClose').addEventListener('click', () => {
  trendChartVisible = false;
  document.getElementById('trendChartOverlay').style.display = 'none';
});
document.getElementById('trendChartOverlay').addEventListener('click', e => {
  if(e.target.id === 'trendChartOverlay'){
    trendChartVisible = false;
    document.getElementById('trendChartOverlay').style.display = 'none';
  }
});

let trendFetchSeq = 0;
function fetchTrend(){
  const seq = ++trendFetchSeq;
  const params = new URLSearchParams({
    mode: 'trend', start: state.start, end: state.end, unit: state.unit, vehicleType: state.vehicleType,
    assetMake: state.assetMake, assetModel: state.assetModel, assetYear: state.assetYear,
    engineMake: state.engineMake, engineModel: state.engineModel, cabType: state.cabType,
    excludeZeroMiles: state.excludeZeroMiles ? '1' : '0',
    excludeZeroFuel: state.excludeZeroFuel ? '1' : '0',
    excludeZeroIdleFuel: state.excludeZeroIdleFuel ? '1' : '0',
    excludeZeroPtoFuel: state.excludeZeroPtoFuel ? '1' : '0',
  });
  fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(seq !== trendFetchSeq) return;
      if(!data.ok){ console.error(data.error); return; }
      lastTrendDays = data.days;
      renderTrendChart();
    })
    .catch(err => console.error(err));
}

// ---- Anomalies pop-out: trips where an activity figure and its matching
// fuel figure don't add up (distance, PTO, or idle) ----
const ANOMALY_LABELS = {
  zeroMilesWithFuel: '0 miles, fuel consumed',
  zeroFuelWithMiles: 'Miles driven, 0 fuel',
  ptoTimeNoFuel: 'PTO time, 0 PTO fuel',
  idleTimeNoFuel: 'Idle time, 0 idle fuel',
};
const ANOMALY_COLORS = {
  zeroMilesWithFuel: '#c9762c',
  zeroFuelWithMiles: '#b0433d',
  ptoTimeNoFuel: '#7a5fa0',
  idleTimeNoFuel: '#2c6e46',
};
let anomaliesVisible = false;
let lastAnomalies = null; // { rows, total, truncated }
let anomaliesFetchSeq = 0;

function renderAnomalies(){
  const body = document.getElementById('anomaliesTableBody');
  const summary = document.getElementById('anomaliesSummary');
  if(!anomaliesVisible || !body || !summary) return;

  if(!lastAnomalies){
    summary.textContent = 'Loading…';
    body.innerHTML = '';
    return;
  }
  const { rows, total, truncated } = lastAnomalies;
  if(!rows.length){
    summary.textContent = 'No mismatches found for the current date range and Asset Selection.';
    body.innerHTML = '';
    return;
  }
  summary.textContent = `${total.toLocaleString()} trip${total === 1 ? '' : 's'} with an activity/fuel mismatch`
    + (truncated ? ` (showing the first ${rows.length.toLocaleString()})` : '')
    + '. Checks distance, PTO, and idle time against their matching fuel figures, and ignores the 0-Mile Trips filter above, since that would hide some of what this is looking for.';

  body.innerHTML = rows.map(r => {
    const miles = distToDisplay(r.miles, r.km);
    const fuel = fuelToDisplay(r.fuelG, r.fuelL);
    const ptoFuel = fuelToDisplay(r.ptoFuelG, r.ptoFuelL);
    const idleFuel = fuelToDisplay((r.shortIdleFuelG ?? 0) + (r.longIdleFuelG ?? 0), (r.shortIdleFuelL ?? 0) + (r.longIdleFuelL ?? 0));
    const badges = (r.anomalyTypes || []).map(t => `<span style="display:inline-block; margin:1px 3px 1px 0; padding:2px 8px; border-radius:999px; font-size:10.5px; font-weight:600; color:#fff; background:${ANOMALY_COLORS[t] || '#666'};">${esc(ANOMALY_LABELS[t] || t)}</span>`).join('');
    return `
      <tr>
        <td style="text-align:left; white-space:nowrap;">${fmtDateTime(r.start)}</td>
        <td style="text-align:left;">${esc(r.unit || '')}</td>
        <td style="text-align:right;">${fmtNum(miles, 1)} ${distLabel()}</td>
        <td style="text-align:right;">${fmtNum(fuel, 1)} ${fuelLabel()}</td>
        <td style="text-align:right; white-space:nowrap;">${fmtNum(r.ptoMin, 0)} min / ${fmtNum(ptoFuel, 1)} ${fuelLabel()}</td>
        <td style="text-align:right; white-space:nowrap;">${fmtNum(r.totalIdleMin, 0)} min / ${fmtNum(idleFuel, 1)} ${fuelLabel()}</td>
        <td style="text-align:left;">${badges}</td>
      </tr>
    `;
  }).join('');
}

function fetchAnomalies(){
  const seq = ++anomaliesFetchSeq;
  lastAnomalies = null;
  renderAnomalies();
  const params = new URLSearchParams({
    mode: 'anomalies', start: state.start, end: state.end, unit: state.unit, vehicleType: state.vehicleType,
    assetMake: state.assetMake, assetModel: state.assetModel, assetYear: state.assetYear,
    engineMake: state.engineMake, engineModel: state.engineModel, cabType: state.cabType,
  });
  fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(seq !== anomaliesFetchSeq) return;
      if(!data.ok){ console.error(data.error); return; }
      lastAnomalies = { rows: data.rows, total: data.total, truncated: data.truncated };
      renderAnomalies();
    })
    .catch(err => console.error(err));
}

document.getElementById('anomaliesOpenSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON' || !e.target.dataset.openAnomalies) return;
  anomaliesVisible = true;
  document.getElementById('anomaliesOverlay').style.display = 'flex';
  fetchAnomalies();
});
document.getElementById('anomaliesClose').addEventListener('click', () => {
  anomaliesVisible = false;
  document.getElementById('anomaliesOverlay').style.display = 'none';
});
document.getElementById('anomaliesOverlay').addEventListener('click', e => {
  if(e.target.id === 'anomaliesOverlay'){
    anomaliesVisible = false;
    document.getElementById('anomaliesOverlay').style.display = 'none';
  }
});

// ---- Missing Vehicles (units with trips but no VehicleAssetInfo row) ----
let missingVehiclesFetchSeq = 0;
function renderMissingVehicles(data){
  const body = document.getElementById('missingVehiclesTableBody');
  const summary = document.getElementById('missingVehiclesSummary');
  if(!body || !summary) return;
  if(!data){
    summary.textContent = 'Loading…';
    body.innerHTML = '';
    return;
  }
  if(!data.rows.length){
    summary.textContent = 'Every unit with a trip in the current date range and Asset Selection has a matching VehicleAssetInfo row.';
    body.innerHTML = '';
    return;
  }
  summary.textContent = `${data.total.toLocaleString()} unit${data.total === 1 ? '' : 's'} with trips in this date range but no row yet in dbo.VehicleAssetInfo. Ignores the Asset Details filters above (a truck with no asset row can never match those) and the Zero-Value Trips toggles.`;
  body.innerHTML = data.rows.map(r => `
    <tr>
      <td style="text-align:left;">${esc(r.unit || '')}</td>
      <td style="text-align:left;">${esc(r.vehicleType || '')}</td>
      <td style="text-align:right;">${r.tripCount.toLocaleString()}</td>
      <td style="text-align:left; white-space:nowrap;">${fmtDateTime(r.lastTrip)}</td>
    </tr>
  `).join('');
}
function fetchMissingVehicles(){
  const seq = ++missingVehiclesFetchSeq;
  renderMissingVehicles(null);
  const params = new URLSearchParams({
    mode: 'missing_assets', start: state.start, end: state.end, unit: state.unit, vehicleType: state.vehicleType,
  });
  fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(seq !== missingVehiclesFetchSeq) return;
      if(!data.ok){ console.error(data.error); return; }
      renderMissingVehicles(data);
    })
    .catch(err => console.error(err));
}
document.getElementById('missingVehiclesOpenSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON' || !e.target.dataset.openMissingVehicles) return;
  document.getElementById('missingVehiclesOverlay').style.display = 'flex';
  fetchMissingVehicles();
});
document.getElementById('missingVehiclesClose').addEventListener('click', () => {
  document.getElementById('missingVehiclesOverlay').style.display = 'none';
});
document.getElementById('missingVehiclesOverlay').addEventListener('click', e => {
  if(e.target.id === 'missingVehiclesOverlay'){
    document.getElementById('missingVehiclesOverlay').style.display = 'none';
  }
});

// ---- GPS Pings popout (raw dbo.vGPSPosition pings for one specific trip,
// same source the Driver(s) column is derived from, just at ping
// granularity instead of collapsed to a driver list) ----
// Map created lazily on first open (Leaflet needs a real, visible container
// to size against - creating it while the modal is still display:none would
// give it zero height) and reused/invalidateSize()'d on every later open,
// same pattern as the GPS report's own map (telematics/gps/index.php).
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
        ${isFirst ? '<b>Trip Start</b><br>' : isLast ? '<b>Trip End</b><br>' : ''}
        <b>Time:</b> ${fmtDateTime(p.time)}<br>
        <b>Driver:</b> ${esc(p.driver || p.driverId || '') || '&mdash;'}<br>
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
    summary.textContent = 'No GPS pings found for this unit in the trip’s time window.';
    body.innerHTML = '';
    if(pingsMapLayer) pingsMapLayer.clearLayers();
    return;
  }
  summary.textContent = `${data.total.toLocaleString()} ping${data.total === 1 ? '' : 's'} for Unit ${data.unit} between ${fmtDateTime(data.tripStart)} and ${fmtDateTime(data.tripEnd)}.` +
    (data.truncated ? ` Showing the first ${data.rows.length.toLocaleString()} only.` : '');
  try { renderPingsMap(data.rows); } catch(err){ console.error('renderPingsMap failed:', err); }
  body.innerHTML = data.rows.map(r => `
    <tr>
      <td style="text-align:left; white-space:nowrap;">${fmtDateTime(r.time)}</td>
      <td style="text-align:left;">${esc(r.driver || r.driverId || '')}</td>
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
function fetchGpsPings(tripId, unit, st, en){
  const seq = ++gpsPingsFetchSeq;
  renderGpsPings(null);
  const params = new URLSearchParams({ mode: 'trip_pings' });
  if(tripId && tripId !== 'null' && tripId !== '0') params.set('tripId', tripId); else { params.set('unit', unit); params.set('s', st); params.set('e', en); }   // PerformX rows have no id
  fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(seq !== gpsPingsFetchSeq) return;
      if(!data.ok){ console.error(data.error); return; }
      renderGpsPings(data);
    })
    .catch(err => console.error(err));
}
document.getElementById('tripTableBody').addEventListener('click', e => {
  const btn = e.target.closest('.ping-btn');
  if(!btn) return;
  document.getElementById('gpsPingsTitle').textContent = `Unit ${btn.dataset.unit} — ${fmtDateTime(btn.dataset.start)} to ${fmtDateTime(btn.dataset.end)}`;
  document.getElementById('gpsPingsOverlay').style.display = 'flex';
  // Data fetch always runs, whatever happens with the map -- a Leaflet
  // failure (CDN blocked, container sizing) must never leave the table
  // stuck on "Loading..." just because the map above it couldn't init.
  fetchGpsPings(btn.dataset.tripId, btn.dataset.unit, btn.dataset.start, btn.dataset.end);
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
  fetchTrend();
  fetchAnomalies();
}

function populateUnitSelect(units, keepValue){
  TMS.setOptions('unitSelect', TMS.plainOpts(units), TMS.arr(keepValue));
  return TMS.val('unitSelect');
}
function populateVehicleTypeSelect(types, keepValue){
  TMS.setOptions('vehicleTypeSelect', TMS.plainOpts(types), TMS.arr(keepValue));
  return TMS.val('vehicleTypeSelect');
}
// Tick lists; the page refreshes when a list is closed after a change
function assetChanged(){
  state.unit = TMS.val('unitSelect'); state.vehicleType = TMS.val('vehicleTypeSelect');
  state.page = 1;
  clearDetailCaches();
  refreshLookups().then(() => fetchData()); // Unit narrows Type, Type narrows Unit
  fetchTrend();
  fetchAnomalies();
}
TMS.init('unitSelect', 'Unit', assetChanged);
TMS.init('vehicleTypeSelect', 'Vehicle Type', assetChanged);
populateUnitSelect(ALL_UNITS, 'ALL');
populateVehicleTypeSelect(ALL_VEHICLE_TYPES, 'ALL');
function populateGenericSelect(selId, allLabel, values, keepValue){
  const sel = document.getElementById(selId);
  // Compare as strings -- a numeric column (Year is smallint) round-trips through
  // JSON as a number, while keepValue (from a <select>'s .value) is always a
  // string, so a strict values.includes(keepValue) would never match and would
  // silently snap the picker back to "All" right after a selection.
  const valid = values.some(v => String(v) === String(keepValue));
  sel.innerHTML = `<option value="ALL">${esc(allLabel)}: All</option>` +
    values.map(v => `<option value="${esc(v)}">${esc(v)}</option>`).join('');
  sel.value = valid ? String(keepValue) : 'ALL';
  return sel.value;
}
let lookupsSeq = 0;
function refreshLookups(){
  const seq = ++lookupsSeq;
  const params = new URLSearchParams({
    mode: 'lookups', start: state.start, end: state.end,
    unit: state.unit, vehicleType: state.vehicleType,
    assetMake: state.assetMake, assetModel: state.assetModel, assetYear: state.assetYear,
    engineMake: state.engineMake, engineModel: state.engineModel, cabType: state.cabType,
  });
  return fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(seq !== lookupsSeq || !data.ok) return;
      ALL_UNITS = data.units;
      ALL_VEHICLE_TYPES = data.vehicleTypes;
      state.unit = populateUnitSelect(data.units, state.unit);
      state.vehicleType = populateVehicleTypeSelect(data.vehicleTypes, state.vehicleType);
      state.assetMake = populateGenericSelect('assetMakeSelect', 'Make', data.assetMakes, state.assetMake);
      state.assetModel = populateGenericSelect('assetModelSelect', 'Model', data.assetModels, state.assetModel);
      state.assetYear = populateGenericSelect('assetYearSelect', 'Year', data.assetYears, state.assetYear);
      state.engineMake = populateGenericSelect('engineMakeSelect', 'Engine Make', data.engineMakes, state.engineMake);
      state.engineModel = populateGenericSelect('engineModelSelect', 'Engine Model', data.engineModels, state.engineModel);
      state.cabType = populateGenericSelect('cabTypeSelect', 'Cab', data.cabTypes, state.cabType);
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
    fetchTrend();
    fetchAnomalies();
  });
});

[
  ['assetMakeSelect', 'assetMake'],
  ['assetModelSelect', 'assetModel'],
  ['assetYearSelect', 'assetYear'],
  ['engineMakeSelect', 'engineMake'],
  ['engineModelSelect', 'engineModel'],
  ['cabTypeSelect', 'cabType'],
].forEach(([elId, stateKey]) => {
  document.getElementById(elId).addEventListener('change', e => {
    state[stateKey] = e.target.value; state.page = 1;
    clearDetailCaches();
    refreshLookups().then(() => fetchData()); // narrows the other Asset Detail pickers
    fetchTrend();
    fetchAnomalies();
  });
});
document.getElementById('resetSelectionsBtn').addEventListener('click', () => {
  state.unit = 'ALL'; state.vehicleType = 'ALL';
  TMS.set('unitSelect', []); TMS.set('vehicleTypeSelect', []);
  state.page = 1;
  clearDetailCaches();
  refreshLookups().then(() => fetchData());
  fetchTrend();
  fetchAnomalies();
});
document.getElementById('resetAssetDetailsBtn').addEventListener('click', () => {
  state.assetMake = 'ALL'; state.assetModel = 'ALL'; state.assetYear = 'ALL';
  state.engineMake = 'ALL'; state.engineModel = 'ALL'; state.cabType = 'ALL';
  state.page = 1;
  clearDetailCaches();
  refreshLookups().then(() => fetchData());
  fetchTrend();
  fetchAnomalies();
});

document.getElementById('distanceUnitSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.distanceUnit = e.target.dataset.unit;
  if(lastStats) renderStats(lastStats);
  renderColumnsPanel();
  rerenderTableInPlace();
  renderTrendChart();
  renderAnomalies();
});
document.getElementById('fuelUnitSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.fuelUnit = e.target.dataset.unit;
  if(lastStats) renderStats(lastStats);
  renderColumnsPanel();
  rerenderTableInPlace();
  renderTrendChart();
  renderAnomalies();
});
document.getElementById('economyUnitSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.economyUnit = e.target.dataset.unit;
  if(lastStats) renderStats(lastStats);
  renderColumnsPanel();
  rerenderTableInPlace();
  renderTrendChart();
});

[
  ['zeroMilesSelect', 'excludeZeroMiles'],
  ['zeroFuelSelect', 'excludeZeroFuel'],
  ['zeroIdleFuelSelect', 'excludeZeroIdleFuel'],
  ['zeroPtoFuelSelect', 'excludeZeroPtoFuel'],
].forEach(([selId, stateKey]) => {
  document.getElementById(selId).addEventListener('change', e => {
    state[stateKey] = e.target.value === 'hide';
    state.page = 1;
    // Changes what the server returns and every aggregate downstream of it
    // (stats, group summaries, trends) - needs a real refetch, not a client re-render.
    clearDetailCaches();
    fetchData();
    fetchTrend();
    fetchAnomalies();
  });
});

// ---- Search (unit only) ----
const searchInput = document.getElementById('assetSearchInput');
const searchResults = document.getElementById('assetSearchResults');
function renderSearchResults(query){
  const q = query.trim().toLowerCase();
  if(!q){ searchResults.classList.remove('open'); return; }
  const hits = ALL_UNITS.filter(u => u.toLowerCase().includes(q)).slice(0, 10)
    .map(u => ({ value: u, label: 'Unit ' + u, meta: 'Vehicle' }));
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
  state.unit = item.dataset.value;
  TMS.set('unitSelect', [state.unit]);
  state.page = 1;
  searchResults.classList.remove('open');
  searchInput.value = '';
  clearDetailCaches();
  fetchData();
  fetchTrend();
  fetchAnomalies();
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
    start: state.start, end: state.end, unit: state.unit, vehicleType: state.vehicleType,
    assetMake: state.assetMake, assetModel: state.assetModel, assetYear: state.assetYear,
    engineMake: state.engineMake, engineModel: state.engineModel, cabType: state.cabType,
    excludeZeroMiles: state.excludeZeroMiles ? '1' : '0',
    excludeZeroFuel: state.excludeZeroFuel ? '1' : '0',
    excludeZeroIdleFuel: state.excludeZeroIdleFuel ? '1' : '0',
    excludeZeroPtoFuel: state.excludeZeroPtoFuel ? '1' : '0',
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
        document.getElementById('rowCountLabel').textContent = 'Trips';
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
