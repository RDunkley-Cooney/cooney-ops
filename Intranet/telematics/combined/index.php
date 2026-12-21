<?php
/**
 * Combined Report - Truck + Driver + GPS Pings, all in one.
 *
 * Per the request: "I was looking for it to show the gps pings, but also
 * the truck records and the driver records. All combined into one report."
 * Grain is an aggregate rollup (not raw pings), with a Driver-Day / Unit-Day
 * anchor toggle. Layout is a persistent map | table split, same pattern as
 * telematics/gps/index.php: click a row on the right to plot that one row's
 * whole day of GPS pings on the map at left -- Trip
 * Points/Trail/Breadcrumbs/Basemap/View controls in the header behave the
 * same as that report's, just scoped to whichever single row is selected
 * (a driver-day/unit-day rollup isn't one continuous route the way a raw
 * multi-day ping stream is, so only one row is ever plotted at a time).
 *
 * Driver-Day mode: one row per (Driver, Day), based on dbo.PNetDriverData
 * (same scorecard columns as Driver Reports) with that driver's truck trips
 * for the day rolled up via dbo.TelematicsTripDriverXref + dbo.PNetTruckData.
 *
 * Unit-Day mode: one row per (Unit, Day), based on dbo.PNetTruckData grouped
 * by VehicleNumber+StartDate (same trip totals as Truck Reports) with the
 * driver(s) for that unit-day looked up via the xref table. Scorecard
 * columns only populate when exactly one driver touched the unit that day
 * -- see telematics/CHANGELOG.md for why multi-driver unit-days leave those
 * columns blank rather than guessing.
 *
 * Reuses the exact header/control-group/seg-button conventions, Date
 * Selections, stat bar, sortable/paginated table, and GPS Pings popout
 * modal from telematics/driver/index.php and telematics/truck/index.php,
 * and the map/tile-provider pattern from telematics/pings/index.php.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('telematics-combined');

$drivers = [];
$terminals = [];
$units = [];
$vehicleTypes = [];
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
<title>Combined Report - Telematics Reports</title>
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
  #assetSelectionsGroup .asset-search{width:100%;}
  #assetSelectionsGroup .asset-search-input, #assetSelectionsGroup .asset-search-input:focus{width:100%; box-sizing:border-box;}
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
  .seg button:disabled{opacity:.4; cursor:not-allowed;}
  .seg button:disabled:hover{background:var(--navy2);}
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

  .stat-bar{display:flex; gap:0; background:#efece2; border-bottom:1px solid var(--line); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; overflow-x:auto;}
  .stat{padding:6.75px 18px; border-right:1px solid var(--line); flex-shrink:0; min-width:100px;}
  .stat .k{font-size:9.5px; text-transform:uppercase; letter-spacing:.07em; color:var(--muted);}
  .stat .v{font-size:16px; font-weight:700; color:var(--navy); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}

  /* Map | Table split -- same .body/.side/view-* pattern as
     telematics/gps/index.php (this report's own table rows replace that
     report's ping-level rows on the right; the map on the left now shows
     one selected row's day at a time instead of "every ping in range"). */
  .body{flex:1; display:flex; min-height:0; background:#fff;}
  .body.view-map .side{display:none;}
  .body.view-map > div:first-child{flex:1 1 100%;}
  .body.view-table > div:first-child{display:none;}
  .body.view-table .side{flex:1 1 100%; max-width:none;}
  .side{
    flex:0 1 auto; min-width:420px; max-width:900px; display:flex; flex-direction:column;
    border-left:1px solid var(--line);
  }
  #map{background:#eae6d9;}
  .map-selection-bar{
    position:absolute; top:10px; left:10px; right:10px; z-index:900;
    background:rgba(18,35,61,.92); color:#f2ede1; border-radius:8px; padding:8px 12px;
    font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; font-size:12px; display:none;
    align-items:center; justify-content:space-between; gap:10px; box-shadow:0 4px 14px rgba(0,0,0,.25);
  }
  .map-selection-bar.visible{display:flex;}
  .map-selection-bar .label{font-weight:700;}
  .map-selection-bar .meta{color:#c8cfdb; font-size:11px; margin-left:8px;}
  .map-selection-clear{
    background:none; border:1px solid #33507a; color:#f2ede1; border-radius:5px;
    padding:3px 9px; font-size:10.5px; cursor:pointer; font-family:inherit; white-space:nowrap;
  }
  .map-selection-clear:hover{border-color:var(--amber);}
  .map-empty-note{
    position:absolute; inset:0; display:flex; align-items:center; justify-content:center;
    text-align:center; padding:20px; color:var(--muted); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
    font-size:13px; pointer-events:none;
  }
  tr.selectable{cursor:pointer;}
  tr.selected-row td{background:#fdeed9;}
  tr.selected-row:hover td{background:#fdeed9;}
  tr.selectable td:first-child{display:flex; align-items:center; gap:6px;}
  .row-chevron{display:inline-block; width:10px; color:var(--amber2); transition:transform .12s; flex-shrink:0;}
  tr.selected-row .row-chevron{transform:rotate(90deg);}
  /* Expanded ping-record detail, shown inline under the selected row --
     same idea as telematics/gps/index.php's group-detail-row, just one
     level (this report has no group nesting) and reusing the old GPS Pings
     modal's own table columns. */
  /* Found the actual squish bug: this was a DESCENDANT selector ("tr.ping-
     detail-row td"), which matches every <td> nested inside this row at any
     depth -- including the inner ping-records table's own <td> cells, several
     levels down inside .ping-detail-wrap. Its padding:0 has higher CSS
     specificity than ".ping-detail-wrap td{padding:...}" below (one more
     element in the selector), so it was overriding that padding and zeroing
     it out on every inner cell -- which is what actually caused adjacent
     columns like Heading/Ignition to run together with no gap at all, not
     the width:100% table-layout issue fixed alongside it (that was real too,
     just not the main culprit). Changed to a CHILD combinator (">") so this
     padding:0 only ever touches the row's own direct <td> (the one holding
     the whole .ping-detail-wrap div), leaving the inner table's cells free to
     use their own padding. */
  tr.ping-detail-row > td{padding:0; border-top:none; background:#faf9f5; cursor:default;}
  tr.ping-detail-row:hover > td{background:#faf9f5;}
  .ping-detail-wrap{padding:2px 10px 12px 30px; max-height:340px; overflow:auto;}
  /* width:auto (not 100%) + table-layout:auto lets every column keep its own
     natural width and forces the wrap's overflow:auto into a horizontal
     scrollbar on a narrow side panel, instead of the old width:100% cramming
     every column into whatever space was available -- with nowrap content
     that had nowhere to shrink, so adjacent right/left-aligned columns (e.g.
     Heading/Ignition) lost their padding gap and ran together ("NorthwestOff"). */
  .ping-detail-wrap table{width:auto; min-width:100%; table-layout:auto; font-size:11.5px; margin-top:4px; border-collapse:collapse;}
  .ping-detail-wrap th{position:static; background:#efece2; font-size:10px; cursor:default; padding:6px 10px; white-space:nowrap;}
  .ping-detail-wrap td{padding:5px 10px; white-space:nowrap;}
  .ping-detail-wrap td:first-child{position:static; background:none; border-right:none;}
  /* Rows here are clickable (in View: Both) to jump the map to that ping --
     box-shadow instead of background so it layers on top of the Start/Stop
     row highlighting rather than replacing it. */
  .ping-detail-wrap tbody tr{cursor:pointer;}
  .ping-detail-wrap tbody tr:hover{box-shadow:inset 0 0 0 999px rgba(44,95,138,.08);}
  .ping-detail-empty{padding:12px 10px 14px 30px; color:var(--muted); font-size:12px; font-style:italic;}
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
  .asset-search{position:relative; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  .asset-search-input{
    background:var(--navy2); color:#f2ede1; border:1px solid #33507a; border-radius:6px;
    padding:6px 10px; font-size:11.5px; width:170px; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
  }
  .asset-search-input::placeholder{color:#9aa5bb;}
  .asset-search-input:focus{outline:2px solid var(--amber); width:210px;}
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
  /* Same class of bug as tr.ping-detail-row's padding/background above, just
     from a different rule: this generic "tr:hover td" (meant for the main
     summary table's own rows) is unscoped, so it ALSO fires when hovering
     any row inside the nested .ping-detail-wrap ping table -- and since a
     <td>'s own background always paints over its parent <tr>'s, that hover
     background was covering the inline green/red Start/Stop highlight the
     instant the mouse moved over it.
     First attempt scoped this to .table-wrap, which didn't actually fix
     anything -- .table-wrap is the scrolling container around the WHOLE
     outer table, and the ping-detail-row (and its nested .ping-detail-wrap
     table) is one of that outer table's own rows, so .table-wrap is still
     an ancestor of the inner table too; the selector still matched straight
     through it. Scoped to "#combinedTableBody > tr" instead (child
     combinator, not descendant) so it only ever matches the outer table's
     OWN direct rows, never anything nested inside one of their cells. */
  #combinedTableBody > tr:hover > td{background:#faf8f2;}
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

  .multi-driver-note{color:var(--muted); font-style:italic;}
  /* Direction arrows for the Trail line and Breadcrumb dots -- a plain CSS
     triangle (border trick) that points north (up) at rotate(0deg) and
     rotates clockwise with the bearing/heading passed in inline, same
     sense as a compass. border-bottom-color is overridden per-marker via
     inline style since color varies (trail blue vs. breadcrumb blue). */
  .map-arrow-icon{background:none; border:none; display:flex; align-items:center; justify-content:center;}
  .map-arrow{
    width:0; height:0;
    border-left:5px solid transparent; border-right:5px solid transparent;
    border-bottom:9px solid #2c5f8a;
  }
</style>
</head>
<body>

<?php if ($dbError): ?>
<div style="background:#fdf3e3; border-bottom:2px solid #c9762c; color:#5a3b12; padding:10px 20px; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; font-size:12.5px;">
  Dropdowns couldn't load (database error): <?= h($dbError) ?>
  &mdash; the table below will still try to load independently.
</div>
<?php endif; ?>

<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><a href="../">Telematics Reports</a> &rsaquo; Combined Report</nav>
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
      var KEY = 'telematics-combined-filters-collapsed';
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
      <div class="control-stack">
        <div class="control-group" id="anchorGroup" title="Switch the report's grain between one row per Driver+Day and one row per Unit+Day.">
          <span class="control-group-label">Report Anchor</span>
          <div class="control-group-row">
            <div class="seg" id="anchorSeg">
              <button data-anchor="driver" class="active">Driver-Day</button>
              <button data-anchor="unit">Unit-Day</button>
            </div>
          </div>
        </div>
      </div>
      <div class="control-group" id="assetSelectionsGroup">
        <div style="display:flex; align-items:center; justify-content:space-between; width:100%; gap:8px;">
          <span class="control-group-label">Asset Selection</span>
          <button id="resetSelectionsBtn" title="Reset filters back to All" style="background:none; border:none; color:var(--amber); font-size:9px; text-transform:uppercase; letter-spacing:.05em; text-decoration:underline; cursor:pointer; font-family:inherit; padding:0;">Reset</button>
        </div>
        <div class="control-group-row stacked" id="driverAssetRow">
          <div id="terminalSelect" class="msel-host"></div>
          <div id="driverSelect" class="msel-host"></div>
        </div>
        <div class="control-group-row stacked" id="unitAssetRow" style="display:none;">
          <div id="unitSelect" class="msel-host"></div>
          <div id="vehicleTypeSelect" class="msel-host"></div>
        </div>
        <div class="asset-search" id="assetSearch">
          <input type="text" id="assetSearchInput" class="asset-search-input" placeholder="Search driver&hellip;" autocomplete="off">
          <div class="asset-search-results" id="assetSearchResults"></div>
        </div>
      </div>
      <div class="control-group" id="assetDetailsGroup" style="display:none;">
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
            <button data-unit="g" class="active">Gallons</button>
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
      <div class="control-group mbox" id="showGroup">
        <span class="control-group-label">Show</span>
        <div class="mrow" id="tripPointsGroup" title="Affects the map only, for whichever row is currently selected. All shows every GPS ping that day; Start/Stop Only shows ignition-transition points plus the day's first/last point.">
          <span class="control-group-label">Trip Points</span>
          <div class="seg" id="tripPointsSeg">
            <button data-points="all" class="active">All</button>
            <button data-points="startstop">Start/Stop Only</button>
          </div>
        </div>
        <div class="mrow" id="trailGroup" title="Draws the selected row's route as a connecting line, in the order it was actually driven.">
          <span class="control-group-label">Trail</span>
          <div class="seg" id="trailSeg">
            <button data-trail="off" class="active">Off</button>
            <button data-trail="on">On</button>
          </div>
        </div>
        <div class="mrow" id="breadcrumbsGroup" title="Shows each sampled point along the selected row's route as a clickable dot - click one to see its time, speed, and location.">
          <span class="control-group-label">Breadcrumbs</span>
          <div class="seg" id="breadcrumbsSeg">
            <button data-breadcrumbs="off" class="active">Off</button>
            <button data-breadcrumbs="on">On</button>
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
          <select id="viewSelect" class="month-select" style="width:auto; max-width:none;">
            <option value="both" selected>Both</option>
            <option value="map">Map Only</option>
            <option value="table">Table Only</option>
          </select>
        </div>
      </div>
    </div>
  </header>
  <div class="stat-bar" id="statBar"></div>
  <div class="body view-both" id="combinedBody">
    <div style="position:relative; flex:1.4; min-height:0; min-width:0;">
      <div class="loading-veil" id="mapVeil"></div>
      <div id="map" style="position:absolute; inset:0;"></div>
      <div class="map-selection-bar" id="mapSelectionBar">
        <div><span class="label" id="mapSelectionLabel"></span><span class="meta" id="mapSelectionMeta"></span></div>
        <button class="map-selection-clear" id="mapSelectionClear">Clear</button>
      </div>
      <div class="map-empty-note" id="mapEmptyNote">Click a row to plot that day's GPS pings here and expand its records in the table.</div>
    </div>
    <div class="side">
    <div class="side-header">
      <div class="n" id="rowCount">0</div>
      <div class="l" id="rowCountLabel">Driver Days</div>
    </div>
    <div class="table-search">
      <span style="font-size:11px; color:var(--muted);">Click a column to sort, or a row to plot its pings on the map and expand its GPS records below.</span>
      <div class="columns-filter" id="columnsFilter">
        <button class="columns-btn" id="columnsBtn">Columns &#9662;</button>
        <div class="columns-panel" id="columnsPanel"></div>
      </div>
    </div>
    <div class="table-wrap-outer">
      <div class="loading-veil" id="tableVeil"></div>
      <div class="table-wrap">
        <table id="combinedTable">
          <thead id="combinedTableHead"></thead>
          <tbody id="combinedTableBody">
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
let ALL_DRIVERS = <?= json_encode($drivers) ?>;
let ALL_TERMINALS = <?= json_encode($terminals) ?>;
let ALL_UNITS = <?= json_encode($units) ?>;
let ALL_VEHICLE_TYPES = <?= json_encode($vehicleTypes) ?>;

// Column sets per anchor. 'day'/'driver'/'unit' core columns are rendered
// separately (always shown, not in this list) -- these are the rest, in
// display order. sortKey matches what api/data.php's $sortMap accepts;
// columns with no sortKey (derived client-side, e.g. Vehicle(s)/Driver(s))
// aren't sortable.
// category groups the columns for the Columns picker (same grouping pattern
// as telematics/truck/index.php's COLUMN_DEFS) -- Columns picker only ever
// shows activeColumns() for the current anchor, so a Driver-Day-only column
// never appears as a togglable option while in Unit-Day mode and vice versa.
// Category order matches Driver Reports' own COLUMN_DEFS taxonomy exactly
// (Summary / Idle / Speed-RPM / Scores / Alarms), reusing the same category
// names so a user who knows that picker recognizes this one immediately.
// Entries of the same category are kept CONTIGUOUS (not just same-named) --
// renderColumnsPanel() below only opens a new category heading when the
// category changes from the previous entry, same as Truck/Driver Reports'
// panels, so a non-contiguous array would print a duplicate heading further
// down the list. This does mean table column left-to-right order now
// follows category grouping rather than the previous "Trip Totals" /
// "Driver Scorecard" split -- a deliberate side effect of matching the
// other reports' organization, not an oversight.
const DRIVER_DAY_COLUMNS = [
  { key: 'vehicles', label: 'Vehicle(s)', rawText: true, left: true, category: 'Summary' },
  { key: 'tripCount', label: 'Trip Count', sortKey: 'tripCount', decimals: 0, category: 'Summary' },
  { key: 'totalMiles', altKey: 'totalKm', unitGroup: 'distance', sortKey: 'totalMiles', altSortKey: 'totalKm', label: 'Total Distance', category: 'Summary' },
  { key: 'totalFuelG', altKey: 'totalFuelL', unitGroup: 'fuel', sortKey: 'totalFuelG', altSortKey: 'totalFuelL', label: 'Total Fuel', decimals: 3, category: 'Summary' },
  { key: 'fuelEconomyMpg', altKey: 'fuelEconomyL100km', unitGroup: 'economy', sortKey: 'fuelEconomy', label: 'Fuel Economy', category: 'Summary' },
  { key: 'avgMovingPct', label: 'Avg Moving %', sortKey: 'avgMovingPct', decimals: 2, suffix: '%', category: 'Summary' },
  { key: 'totalScore', label: 'Total Score', sortKey: 'totalScore', decimals: 2, category: 'Summary' },
  { key: 'avgIdlePct', label: 'Avg Idle %', sortKey: 'avgIdlePct', decimals: 2, suffix: '%', category: 'Idle', hiddenByDefault: true },
  { key: 'longIdlePercent', label: 'Long Idle %', sortKey: 'longIdlePercent', decimals: 2, suffix: '%', category: 'Idle', hiddenByDefault: true },
  { key: 'avgOverSpeedPct', label: 'Avg Over Speed % (Trips)', sortKey: 'avgOverSpeedPct', decimals: 2, suffix: '%', category: 'Speed / RPM', hiddenByDefault: true },
  { key: 'overRpmPercent', label: 'Over RPM %', sortKey: 'overRpmPercent', decimals: 2, suffix: '%', category: 'Speed / RPM', hiddenByDefault: true },
  { key: 'overSpeedPercent', label: 'Over Speed %', sortKey: 'overSpeedPercent', decimals: 2, suffix: '%', category: 'Speed / RPM', hiddenByDefault: true },
  { key: 'excessSpeedPercent', label: 'Excess Speed %', sortKey: 'excessSpeedPercent', decimals: 2, suffix: '%', category: 'Speed / RPM', hiddenByDefault: true },
  { key: 'fuelEconomyScore', label: 'Fuel Economy Score', sortKey: 'fuelEconomyScore', decimals: 2, category: 'Scores', hiddenByDefault: true },
  { key: 'suddenStartAlarms', label: 'Sudden Start Alarms', sortKey: 'suddenStartAlarms', decimals: 0, category: 'Alarms', hiddenByDefault: true },
  { key: 'suddenStopAlarms', label: 'Sudden Stop Alarms', sortKey: 'suddenStopAlarms', decimals: 0, category: 'Alarms', hiddenByDefault: true },
  { key: 'hosViolations', label: 'HOS Violations', sortKey: 'hosViolations', decimals: 0, category: 'Alarms', hiddenByDefault: true },
];
const UNIT_DAY_COLUMNS = [
  { key: 'drivers', label: 'Driver(s)', rawText: true, left: true, multiDriverNote: true, category: 'Summary' },
  { key: 'tripCount', label: 'Trip Count', sortKey: 'tripCount', decimals: 0, category: 'Summary' },
  { key: 'totalMiles', altKey: 'totalKm', unitGroup: 'distance', sortKey: 'totalMiles', altSortKey: 'totalKm', label: 'Total Distance', category: 'Summary' },
  { key: 'totalFuelG', altKey: 'totalFuelL', unitGroup: 'fuel', sortKey: 'totalFuelG', altSortKey: 'totalFuelL', label: 'Total Fuel', decimals: 3, category: 'Summary' },
  { key: 'fuelEconomyMpg', altKey: 'fuelEconomyL100km', unitGroup: 'economy', sortKey: 'fuelEconomy', label: 'Fuel Economy', category: 'Summary' },
  { key: 'avgMovingPct', label: 'Avg Moving %', sortKey: 'avgMovingPct', decimals: 2, suffix: '%', category: 'Summary' },
  { key: 'totalScore', label: 'Total Score', decimals: 2, category: 'Summary' },
  { key: 'avgIdlePct', label: 'Avg Idle %', sortKey: 'avgIdlePct', decimals: 2, suffix: '%', category: 'Idle', hiddenByDefault: true },
  // Single-driver-only scorecard columns -- null (rendered blank, or
  // "(multiple drivers)" via multiDriverNote on the Driver(s) column above)
  // whenever driverCount !== 1. Deliberate scope cut, see CHANGELOG.
  { key: 'longIdlePercent', label: 'Long Idle %', decimals: 2, suffix: '%', category: 'Idle', hiddenByDefault: true },
  { key: 'avgOverSpeedPct', label: 'Avg Over Speed %', sortKey: 'avgOverSpeedPct', decimals: 2, suffix: '%', category: 'Speed / RPM', hiddenByDefault: true },
  { key: 'overRpmPercent', label: 'Over RPM %', decimals: 2, suffix: '%', category: 'Speed / RPM', hiddenByDefault: true },
  { key: 'overSpeedPercent', label: 'Over Speed %', decimals: 2, suffix: '%', category: 'Speed / RPM', hiddenByDefault: true },
  { key: 'excessSpeedPercent', label: 'Excess Speed %', decimals: 2, suffix: '%', category: 'Speed / RPM', hiddenByDefault: true },
  { key: 'fuelEconomyScore', label: 'Fuel Economy Score', decimals: 2, category: 'Scores', hiddenByDefault: true },
  { key: 'suddenStartAlarms', label: 'Sudden Start Alarms', decimals: 0, category: 'Alarms', hiddenByDefault: true },
  { key: 'suddenStopAlarms', label: 'Sudden Stop Alarms', decimals: 0, category: 'Alarms', hiddenByDefault: true },
  { key: 'hosViolations', label: 'HOS Violations', decimals: 0, category: 'Alarms', hiddenByDefault: true },
];
// Shared across both anchors: columns that appear in both lists share the
// same key (e.g. tripCount, totalScore), so hiding one in either mode hides
// it in both -- correct, since it's the same conceptual column. The two
// anchor-only columns (vehicles vs drivers) have distinct keys, so hiding
// one never touches the other. No stale state across an anchor switch: the
// panel itself is always rebuilt from activeColumns() for the current mode.
// Seeded from BOTH anchors' hiddenByDefault flags (union) so a column
// hidden by default in either mode starts hidden regardless of which
// anchor loads first -- Summary-category columns start visible, everything
// else (Idle/Speed-RPM/Scores/Alarms) starts hidden, same default-visible
// shape as Truck/Driver Reports' own Columns pickers.
const hiddenColumns = new Set([
  ...DRIVER_DAY_COLUMNS.filter(c => c.hiddenByDefault).map(c => c.key),
  ...UNIT_DAY_COLUMNS.filter(c => c.hiddenByDefault).map(c => c.key),
]);

const state = {
  anchor: 'driver',
  start: null, end: null,
  driver: 'ALL', terminal: 'ALL', unit: 'ALL', vehicleType: 'ALL',
  // Asset Details (dbo.VehicleAssetInfo) -- Unit-Day mode only; a vehicle
  // attribute has no meaning against a driver-day row, same reasoning as
  // why Driver Reports doesn't have these at all.
  assetMake: 'ALL', assetModel: 'ALL', assetYear: 'ALL',
  engineMake: 'ALL', engineModel: 'ALL', cabType: 'ALL',
  distanceUnit: 'mi', fuelUnit: 'g', economyUnit: 'mpg',
  // Each hides matching trips from both anchors' rollups entirely (server-
  // side, in api/data.php's combined_apply_zero_value_filters()) -- not
  // just a display filter, same as Truck Reports.
  excludeZeroMiles: false, excludeZeroFuel: false,
  excludeZeroIdleFuel: false, excludeZeroPtoFuel: false,
  sort: 'day', dir: 'desc', page: 1,
  // Map (left panel) -- see the map-related functions/handlers further down.
  tripPoints: 'all', trail: false, breadcrumbs: false, basemap: 'street', view: 'both',
};
let lastStats = null;
let lastRows = [];
let selectedRow = null; // { kind: 'driver'|'unit', id, day, label } -- the row currently plotted on the map + expanded in the table
let selectedPings = []; // raw rows from the last driver_day_pings/unit_day_pings fetch, for re-rendering on toggle changes
let selectedPingsLoading = false;

function esc(v){
  if(v === null || v === undefined) return '';
  return String(v).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
}
function formatDayLabel(dayStr){
  if(!dayStr) return '';
  const d = new Date(String(dayStr).slice(0, 10) + 'T00:00:00Z');
  if(isNaN(d.getTime())) return dayStr;
  const o = { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' };
  if(d.getUTCFullYear() !== new Date().getFullYear()) o.year = 'numeric';   // year only when it isn't the current year
  return d.toLocaleDateString('en-US', o);
}
// "Mon, Nov 2 12:19" -- the year only when it isn't the current one
function fmtDateTime(t){
  if(!t) return '';
  const p = String(t).replace('T', ' ');
  return formatDayLabel(p.slice(0, 10)) + ' ' + p.slice(11, 16);
}
// Ping-detail table rows are always under a single selected day (shown once
// in the drill-down header), so repeating the date on every row is just
// noise -- this pulls the HH:MM(:SS) back out, same string either way
// (whether fmtDateTime's "YYYY-MM-DD HH:MM" shape or the raw ISO/"T"
// timestamp), without re-parsing it as a Date (avoids any timezone shift).
function fmtTimeOnly(t){
  if(!t) return '';
  const s = String(t).replace('T', ' ');
  const spaceIdx = s.indexOf(' ');
  return spaceIdx === -1 ? s : s.slice(spaceIdx + 1, spaceIdx + 9);
}
// Formats a gap-to-previous-point duration (seconds) as e.g. "45s", "3m 12s",
// "1h 07m" -- used by the ping-detail table's Time Gap column below.
function fmtGap(seconds){
  if(seconds === null || seconds === undefined || isNaN(seconds)) return '';
  const s = Math.max(0, Math.round(seconds));
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  const sec = s % 60;
  if(h > 0) return `${h}h ${String(m).padStart(2, '0')}m`;
  if(m > 0) return `${m}m ${String(sec).padStart(2, '0')}s`;
  return `${sec}s`;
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
function fuelLabel(){ return state.fuelUnit === 'l' ? 'Litres' : 'Gallons'; }
function fuelToDisplay(g, l){
  if(state.fuelUnit === 'l') return l != null ? Number(l) : (g != null ? Number(g) * 3.78541 : null);
  return g != null ? Number(g) : (l != null ? Number(l) / 3.78541 : null);
}
function economyLabel(){ return state.economyUnit === 'l100km' ? 'L/100km' : 'Mpg'; }
// Unlike distance/fuel, Mpg and L/100km aren't simple unit conversions of
// each other (Mpg is distance-per-fuel, L/100km is fuel-per-distance -- an
// inverse relationship), and the server already computes and returns both
// straight from PNetTruckData's own FuelEconomyMPG/FuelEconomyL100km
// columns (averaged per trip-day group), so this just picks whichever the
// toggle wants rather than converting.
function economyToDisplay(mpg, l100km){
  return state.economyUnit === 'l100km' ? l100km : mpg;
}
function fmtNum(v, decimals){
  if(v === null || v === undefined || isNaN(v)) return '';
  return Number(v).toLocaleString(undefined, { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
}

function activeColumns(){ return state.anchor === 'driver' ? DRIVER_DAY_COLUMNS : UNIT_DAY_COLUMNS; }
// Fuel columns show 3 decimals (matches decimal(8,3) on PNetTruckData),
// percent columns 2 decimals + a % sign, everything else defaults to 0 --
// same convention documented in telematics/CHANGELOG.md's "consistent
// decimal places" entry and telematics/truck/index.php's columnCellValue.
function columnCellValue(r, c){
  if(c.rawText){
    const txt = esc(r[c.key]);
    if(c.multiDriverNote && r.driverCount > 1){
      return `<span class="multi-driver-note">${txt || ''} (multiple drivers)</span>`;
    }
    return txt;
  }
  let v;
  if(c.unitGroup === 'distance') v = distToDisplay(r[c.key], r[c.altKey]);
  else if(c.unitGroup === 'fuel') v = fuelToDisplay(r[c.key], r[c.altKey]);
  else if(c.unitGroup === 'economy') v = economyToDisplay(r[c.key], r[c.altKey]);
  else v = r[c.key];
  if(v === null || v === undefined || v === '') return '';
  const num = Number(v);
  if(isNaN(num)) return esc(v);
  const decimals = c.decimals != null ? c.decimals
    : c.unitGroup === 'distance' ? 1
    : c.unitGroup === 'fuel' ? 3
    : c.unitGroup === 'economy' ? 2
    : 0;
  return fmtNum(num, decimals) + (c.suffix || '');
}
function columnHeaderLabel(c){
  if(c.unitGroup === 'distance') return `${c.label} (${distLabel()})`;
  if(c.unitGroup === 'fuel') return `${c.label} (${fuelLabel()})`;
  if(c.unitGroup === 'economy') return `${c.label} (${economyLabel()})`;
  return c.label;
}

// ---- Columns picker -- same .columns-filter/.columns-btn/.columns-panel
// pattern as telematics/truck/index.php. The panel is always rebuilt from
// activeColumns() for the CURRENT anchor, so it only ever offers columns
// relevant to the mode currently on screen. ----
function visibleColumns(){
  return activeColumns().filter(c => !hiddenColumns.has(c.key));
}
function renderColumnsPanel(){
  let html = '';
  let lastCategory = null;
  activeColumns().forEach(c => {
    if(c.category !== lastCategory){
      html += `<div class="columns-category">${esc(c.category)}</div>`;
      lastCategory = c.category;
    }
    html += `
      <label class="columns-option">
        <input type="checkbox" data-col="${c.key}" ${hiddenColumns.has(c.key) ? '' : 'checked'}>
        ${esc(columnHeaderLabel(c))}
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
  renderTableHead();
  renderTable(lastRows);
});
document.addEventListener('click', e => {
  if(!document.getElementById('columnsFilter').contains(e.target)){
    document.getElementById('columnsPanel').classList.remove('open');
  }
});

// ---- Anchor toggle ----
document.getElementById('anchorSeg').addEventListener('click', e => {
  const btn = e.target.closest('button');
  if(!btn) return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  btn.classList.add('active');
  state.anchor = btn.dataset.anchor;
  state.sort = 'day'; state.dir = 'desc'; state.page = 1;
  document.getElementById('driverAssetRow').style.display = state.anchor === 'driver' ? '' : 'none';
  document.getElementById('unitAssetRow').style.display = state.anchor === 'unit' ? '' : 'none';
  document.getElementById('assetDetailsGroup').style.display = state.anchor === 'unit' ? '' : 'none';
  document.getElementById('rowCountLabel').textContent = state.anchor === 'driver' ? 'Driver Days' : 'Unit Days';
  renderColumnsPanel();
  const searchInputEl = document.getElementById('assetSearchInput');
  searchInputEl.placeholder = state.anchor === 'driver' ? 'Search driver…' : 'Search unit…';
  searchInputEl.value = '';
  document.getElementById('assetSearchResults').classList.remove('open');
  refreshLookups().then(() => fetchData());
});

// ---- Table head/rows ----
function renderTableHead(){
  const thead = document.getElementById('combinedTableHead');
  const cols = visibleColumns();
  if(state.anchor === 'driver'){
    thead.innerHTML = `<tr>
      <th data-sort="day" class="sorted">Day</th>
      <th data-sort="driver" style="text-align:left;">Driver</th>
      ${cols.map(c => `<th ${c.sortKey ? `data-sort="${c.sortKey}"` : ''} ${c.left ? 'style="text-align:left;"' : ''}>${columnHeaderLabel(c)}</th>`).join('')}
    </tr>`;
  } else {
    thead.innerHTML = `<tr>
      <th data-sort="day" class="sorted">Day</th>
      <th data-sort="unit" style="text-align:left;">Unit</th>
      ${cols.map(c => `<th ${c.sortKey ? `data-sort="${c.sortKey}"` : ''} ${c.left ? 'style="text-align:left;"' : ''}>${columnHeaderLabel(c)}</th>`).join('')}
    </tr>`;
  }
  markSortedHeader();
}
function markSortedHeader(){
  const thead = document.getElementById('combinedTableHead');
  [...thead.querySelectorAll('th')].forEach(th => {
    th.classList.remove('sorted', 'asc');
    if(th.dataset.sort === state.sort){
      th.classList.add('sorted');
      if(state.dir === 'asc') th.classList.add('asc');
    }
  });
}
function rowHTML(r){
  const cols = visibleColumns();
  // data-kind/-driver-id/-unit/-day/-label on the <tr> itself so clicking
  // anywhere in the row plots that day on the map -- the separate "View"
  // button/GPS column used to duplicate this (same click target, just
  // smaller), so it's gone; the row-chevron is the only affordance now.
  // isSelected re-applies the highlight after a re-render (e.g. a
  // column-visibility toggle) without needing a re-fetch.
  const isDriver = state.anchor === 'driver';
  const isSelected = selectedRow && selectedRow.kind === (isDriver ? 'driver' : 'unit')
    && selectedRow.id === (isDriver ? r.driverId : r.unit) && selectedRow.day === r.day;
  if(isDriver){
    return `<tr class="selectable${isSelected ? ' selected-row' : ''}" data-kind="driver" data-driver-id="${esc(r.driverId)}" data-day="${esc(r.day)}" data-label="${esc(r.driver)}">
      <td><span class="row-chevron">&#9656;</span>${formatDayLabel(r.day)}</td>
      <td>${esc(r.driver)}</td>
      ${cols.map(c => `<td>${columnCellValue(r, c)}</td>`).join('')}
    </tr>`;
  }
  return `<tr class="selectable${isSelected ? ' selected-row' : ''}" data-kind="unit" data-unit="${esc(r.unit)}" data-day="${esc(r.day)}" data-label="Unit ${esc(r.unit)}">
    <td><span class="row-chevron">&#9656;</span>${formatDayLabel(r.day)}</td>
    <td>${esc(r.unit)}</td>
    ${cols.map(c => `<td>${columnCellValue(r, c)}</td>`).join('')}
  </tr>`;
}
// Detail row inserted right after the selected <tr>, showing the raw ping
// records for that row's day -- same columns the old GPS Pings modal's
// table used. Rebuilt from the already-fetched selectedPings array (no
// re-fetch), so it can be called from any renderTable() re-render, not
// just the fetch that first selected the row.
function eventTypeBadge(eventType){
  if(!eventType) return '';
  const style = eventType === 'Start' ? 'color:#2c6e46; font-weight:700;' : 'color:#a8362f; font-weight:700;';
  return `<span style="${style}">${esc(eventType)}</span>`;
}
// Raw pings only ever come back in mph/miles -- these follow the same
// Distance Unit toggle (Miles/Km) as the rest of the report rather than a
// separate speed unit, so switching that one toggle keeps GPS/ECM Speed
// and Odometer in the ping table consistent with everything else on the
// page.
function speedToDisplay(mph){
  if(mph === null || mph === undefined || mph === '') return null;
  return state.distanceUnit === 'km' ? Number(mph) * 1.60934 : Number(mph);
}
function speedUnitLabel(){ return state.distanceUnit === 'km' ? 'km/h' : 'mph'; }
function pingDetailRowHTML(colCount){
  if(!selectedRow) return '';
  if(selectedPingsLoading){
    return `<tr class="ping-detail-row"><td colspan="${colCount}"><div class="ping-detail-empty">Loading&hellip;</div></td></tr>`;
  }
  if(!selectedPings.length){
    return `<tr class="ping-detail-row"><td colspan="${colCount}"><div class="ping-detail-empty">No GPS pings for this day.</div></td></tr>`;
  }
  // Same Trip Points filter (All / Start/Stop Only) as the map, via the
  // shared visiblePings() -- previously this table always showed every raw
  // ping regardless of the toggle, out of step with what the map plotted.
  const points = visiblePings();
  const showEventCol = state.tripPoints === 'startstop';
  if(!points.length){
    return `<tr class="ping-detail-row"><td colspan="${colCount}"><div class="ping-detail-empty">No matching GPS pings for this day.</div></td></tr>`;
  }
  // Row highlighting is exclusive to Trip Points: All -- Start/Stop Only
  // already surfaces the same Start/Stop info via its own colored Event
  // badge column (showEventCol above), so highlighting rows there too would
  // just be redundant.
  // Gap-to-previous-point: previous ping IN THE SAME UNIT GROUP (a driver's
  // day can span more than one vehicle -- see groupPingsByUnit above -- so a
  // gap is only meaningful against that same vehicle's prior ping, never
  // across a vehicle switch). points is groups-then-flattened, so pings for
  // one unit are always contiguous; tracking the previous unit alongside the
  // previous timestamp is enough to detect a group boundary without redoing
  // the grouping here.
  let prevUnit = null, prevMs = null;
  // data-ping-idx lets a row-click (see focusPingRow()) map straight back to
  // the same index into visiblePings() -- recomputed identically at click
  // time rather than stashed globally, since it's deterministic from state.
  const rowsHTML = points.map((ev, idx) => { const p = ev.p;
    const rowBg = showEventCol ? '' : ev.eventType === 'Start' ? ' style="background:#e2f3e7;"'
      : ev.eventType === 'Stop' ? ' style="background:#fbe4e2;"' : '';
    const curMs = pingTimeMs(p);
    const gapSec = (p.unit === prevUnit && prevMs !== null) ? (curMs - prevMs) / 1000 : null;
    prevUnit = p.unit; prevMs = curMs;
    return `
    <tr${rowBg} data-ping-idx="${idx}">
      <td style="text-align:left;">${esc(fmtTimeOnly(p.time))}</td>
      <td style="text-align:right;">${gapSec === null ? '&mdash;' : esc(fmtGap(gapSec))}</td>
      <td style="text-align:left;">${esc(p.unit || '')}</td>
      <td style="text-align:left;">${esc(p.driver || '')}</td>
      ${showEventCol ? `<td style="text-align:left;">${eventTypeBadge(ev.eventType)}</td>` : ''}
      <td style="text-align:right;">${fmtNum(speedToDisplay(p.gpsSpeed), 0)}</td>
      <td style="text-align:right;">${p.heading ?? ''}</td>
      <td style="text-align:left;">${esc(p.ignition || '')}</td>
      <td style="text-align:left; white-space:normal; word-break:break-word; min-width:160px;">${esc(p.location || '')}</td>
      <td style="text-align:right;">${fmtNum(distToDisplay(p.odometer, null), 1)}</td>
    </tr>
  `; }).join('');
  return `<tr class="ping-detail-row"><td colspan="${colCount}">
    <div class="ping-detail-wrap">
      <table>
        <thead>
          <tr>
            <th style="text-align:left;">Time</th>
            <th>Time Gap</th>
            <th style="text-align:left;">Vehicle</th>
            <th style="text-align:left;">Driver</th>
            ${showEventCol ? '<th style="text-align:left;">Event</th>' : ''}
            <th>Speed (${speedUnitLabel()})</th>
            <th>Heading</th>
            <th style="text-align:left;">Ignition</th>
            <th style="text-align:left;">Location</th>
            <th>Odometer (${distLabel()})</th>
          </tr>
        </thead>
        <tbody>${rowsHTML}</tbody>
      </table>
    </div>
  </td></tr>`;
}
// Finds the just-rendered <tr> for the selected row and splices the detail
// row in right after it. Safe to call whether or not selectedPings has
// loaded yet (shows nothing until selectRow()'s fetch resolves and calls
// this again via renderSelectedMap()'s caller).
function renderPingDetailRow(){
  if(!selectedRow) return;
  const tbody = document.getElementById('combinedTableBody');
  const sel = selectedRow.kind === 'driver'
    ? `tr[data-driver-id="${CSS.escape(selectedRow.id)}"][data-day="${CSS.escape(selectedRow.day)}"]`
    : `tr[data-unit="${CSS.escape(selectedRow.id)}"][data-day="${CSS.escape(selectedRow.day)}"]`;
  const tr = tbody.querySelector(sel + ':not(.ping-detail-row)');
  if(!tr) return; // row not on the currently-rendered page (e.g. after a sort/page change)
  const existing = tr.nextElementSibling;
  if(existing && existing.classList.contains('ping-detail-row')) existing.remove();
  tr.insertAdjacentHTML('afterend', pingDetailRowHTML(tr.children.length));
}
function renderTable(rows){
  lastRows = rows;
  const tbody = document.getElementById('combinedTableBody');
  const colCount = 2 + visibleColumns().length;
  if(!rows.length){
    tbody.innerHTML = `<tr><td colspan="${colCount}" class="empty-state">No rows match these filters.</td></tr>`;
    return;
  }
  tbody.innerHTML = rows.map(rowHTML).join('');
  // rowHTML() already re-applies the .selected-row highlight from
  // selectedRow, but the detail row itself is plain DOM (not part of
  // `rows`), so it has to be spliced back in after every rebuild -- column
  // visibility toggles and unit toggles call renderTable(lastRows) directly,
  // not just fetchData().
  renderPingDetailRow();
}

// ---- Stat bar ----
function renderStats(stats){
  lastStats = stats;
  const dist = state.distanceUnit === 'km' ? stats.totalKm : stats.totalMiles;
  const fuel = state.fuelUnit === 'l' ? stats.totalFuelL : stats.totalFuelG;
  const economy = economyToDisplay(stats.avgFuelEconomyMpg, stats.avgFuelEconomyL100km);
  const rows = [
    [state.anchor === 'driver' ? 'Driver Days' : 'Unit Days', stats.rowCount.toLocaleString()],
    [state.anchor === 'driver' ? 'Active Drivers' : 'Active Units', (state.anchor === 'driver' ? stats.activeDrivers : stats.activeUnits).toLocaleString()],
    ['Trips', stats.tripCount.toLocaleString()],
    [distLabel(), Math.round(dist).toLocaleString()],
    [fuelLabel(), fmtNum(fuel, 1)],
    ['Avg Economy (' + economyLabel() + ')', fmtNum(economy, 2)],
    ['Avg Moving %', fmtNum(stats.avgMovingPct, 2) + '%'],
    ['Avg Idle %', fmtNum(stats.avgIdlePct, 2) + '%'],
    ['Avg Over Speed %', fmtNum(stats.avgOverSpeedPct, 2) + '%'],
  ];
  if(state.anchor === 'driver'){
    rows.push(['Avg Score', fmtNum(stats.avgScore, 2)]);
  }
  document.getElementById('statBar').innerHTML = rows.map(([k, v]) => `
    <div class="stat"><div class="k">${k}</div><div class="v">${v}</div></div>
  `).join('');
}

// ---- Filters ----
document.getElementById('dateSelect').addEventListener('change', e => {
  const preset = e.target.value;
  if(preset === 'custom') return; // user picked this only via the date inputs below; nothing to apply here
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
  refreshLookups().then(() => fetchData());
}
['startDateInput', 'endDateInput'].forEach(id => {
  document.getElementById(id).addEventListener('change', () => {
    const s = document.getElementById('startDateInput').value;
    const en = document.getElementById('endDateInput').value;
    if(!s || !en) return;
    document.getElementById('dateSelect').value = 'custom';
    state.start = s; state.end = en; state.page = 1;
    refreshLookups().then(() => fetchData());
  });
});

// Tick lists (shared with the other Telematics reports): Terminal first, then Driver; Unit, then Vehicle Type
function populateMsel(id, opts, keepValue){
  TMS.setOptions(id, opts, TMS.arr(keepValue));
  return TMS.val(id);
}
// Same shape as populateSelect, but compares values as strings -- copied
// from telematics/truck/index.php's populateGenericSelect. Needed because
// Year (smallint) round-trips through JSON as a number while keepValue
// (from a <select>'s .value) is always a string; a strict-equality
// options.includes(keepValue) would never match and would silently snap
// the picker back to "All" right after every selection.
function populateGenericSelect(selId, allLabel, values, keepValue){
  const sel = document.getElementById(selId);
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
    unit: state.unit, vehicleType: state.vehicleType, terminal: state.terminal,
    assetMake: state.assetMake, assetModel: state.assetModel, assetYear: state.assetYear,
    engineMake: state.engineMake, engineModel: state.engineModel, cabType: state.cabType,
  });
  return fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(seq !== lookupsSeq || !data.ok) return;
      ALL_DRIVERS = data.drivers; ALL_TERMINALS = data.terminals;
      ALL_UNITS = data.units; ALL_VEHICLE_TYPES = data.vehicleTypes;
      state.driver = populateMsel('driverSelect', TMS.driverOpts(ALL_DRIVERS), state.driver);
      state.terminal = populateMsel('terminalSelect', TMS.plainOpts(ALL_TERMINALS), state.terminal);
      state.unit = populateMsel('unitSelect', TMS.plainOpts(ALL_UNITS), state.unit);
      state.vehicleType = populateMsel('vehicleTypeSelect', TMS.plainOpts(ALL_VEHICLE_TYPES), state.vehicleType);
      // Asset Details dropdowns only matter (and are only fetched with real
      // options) in Unit-Day mode -- see COMBINED_ASSET_JOIN in api/data.php.
      state.assetMake = populateGenericSelect('assetMakeSelect', 'Make', data.assetMakes || [], state.assetMake);
      state.assetModel = populateGenericSelect('assetModelSelect', 'Model', data.assetModels || [], state.assetModel);
      state.assetYear = populateGenericSelect('assetYearSelect', 'Year', data.assetYears || [], state.assetYear);
      state.engineMake = populateGenericSelect('engineMakeSelect', 'Engine Make', data.engineMakes || [], state.engineMake);
      state.engineModel = populateGenericSelect('engineModelSelect', 'Engine Model', data.engineModels || [], state.engineModel);
      state.cabType = populateGenericSelect('cabTypeSelect', 'Cab', data.cabTypes || [], state.cabType);
    })
    .catch(err => console.error(err));
}

TMS.init('terminalSelect', 'Terminal', () => { state.terminal = TMS.val('terminalSelect'); state.page = 1; refreshLookups().then(() => fetchData()); }); // narrows Driver to that terminal
TMS.init('driverSelect', 'Driver', () => { state.driver = TMS.val('driverSelect'); state.page = 1; fetchData(); });
TMS.init('unitSelect', 'Unit', () => { state.unit = TMS.val('unitSelect'); state.page = 1; refreshLookups().then(() => fetchData()); });
TMS.init('vehicleTypeSelect', 'Vehicle Type', () => { state.vehicleType = TMS.val('vehicleTypeSelect'); state.page = 1; refreshLookups().then(() => fetchData()); });
TMS.setOptions('terminalSelect', TMS.plainOpts(ALL_TERMINALS));
TMS.setOptions('driverSelect', TMS.driverOpts(ALL_DRIVERS));
TMS.setOptions('unitSelect', TMS.plainOpts(ALL_UNITS));
TMS.setOptions('vehicleTypeSelect', TMS.plainOpts(ALL_VEHICLE_TYPES));
document.getElementById('resetSelectionsBtn').addEventListener('click', () => {
  state.driver = 'ALL'; state.terminal = 'ALL'; state.unit = 'ALL'; state.vehicleType = 'ALL';
  ['terminalSelect', 'driverSelect', 'unitSelect', 'vehicleTypeSelect'].forEach(id => TMS.set(id, []));
  state.page = 1;
  refreshLookups().then(() => fetchData());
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
    refreshLookups().then(() => fetchData()); // narrows the other Asset Detail pickers
  });
});
document.getElementById('resetAssetDetailsBtn').addEventListener('click', () => {
  state.assetMake = 'ALL'; state.assetModel = 'ALL'; state.assetYear = 'ALL';
  state.engineMake = 'ALL'; state.engineModel = 'ALL'; state.cabType = 'ALL';
  state.page = 1;
  refreshLookups().then(() => fetchData());
});

document.getElementById('distanceUnitSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.distanceUnit = e.target.dataset.unit;
  renderTableHead();
  renderTable(lastRows);
  if(lastStats) renderStats(lastStats);
});
document.getElementById('fuelUnitSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.fuelUnit = e.target.dataset.unit;
  renderTableHead();
  renderTable(lastRows);
  if(lastStats) renderStats(lastStats);
});
document.getElementById('economyUnitSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.economyUnit = e.target.dataset.unit;
  renderTableHead();
  renderTable(lastRows);
  if(lastStats) renderStats(lastStats);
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
    // (stats, sums, averages) -- needs a real refetch, not a client re-render.
    fetchData();
  });
});

document.getElementById('combinedTableHead').addEventListener('click', e => {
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
document.getElementById('pagerPrev').addEventListener('click', () => { if(state.page > 1){ state.page--; fetchData(); } });
document.getElementById('pagerNext').addEventListener('click', () => { state.page++; fetchData(); });

// ---- Persistent map (left panel) -- shows one selected row's whole day of
// GPS pings at a time: that driver's day (Driver-Day mode) or that unit's
// day (Unit-Day mode), fetched via the same driver_day_pings/unit_day_pings
// modes the old GPS Pings popout used. Click a row to select it; only one
// row is plotted at a time. Same tile-provider fallback
// + Satellite pattern as telematics/pings/index.php and the old popout this
// replaces.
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

// Three independent layers, same idea as telematics/gps/index.php:
// routeLayer = the main point markers (Trip Points: All/Start-Stop Only
// decides which pings get one), trailLayer = a connecting polyline (Trail
// toggle), breadcrumbLayer = a dot per ping regardless of Trip Points
// (Breadcrumbs toggle). All three re-render from the same selectedPings
// array, no re-fetch needed when a toggle changes.
let routeLayer = L.layerGroup().addTo(map);
let trailLayer = L.layerGroup().addTo(map);
let breadcrumbLayer = L.layerGroup().addTo(map);
// A fourth layer just for "jump to this ping" clicks from the expanded
// ping-detail table (focusPingRow() below) -- kept separate from
// routeLayer/breadcrumbLayer so the highlight shows up and pops its popup
// open regardless of whether Trip Points/Trail/Breadcrumbs happen to be
// toggled on for that ping.
let highlightLayer = L.layerGroup().addTo(map);

// Initial great-circle bearing from point 1 to point 2, in compass degrees
// (0=N, 90=E, 180=S, 270=W) -- used to orient the Trail/Breadcrumbs
// direction arrows below. Good enough over these short point-to-point hops;
// no need for anything more precise than a simple flat-earth approximation
// would already give at this scale.
function bearingDeg(lat1, lng1, lat2, lng2){
  const toRad = d => d * Math.PI / 180, toDeg = r => r * 180 / Math.PI;
  const y = Math.sin(toRad(lng2 - lng1)) * Math.cos(toRad(lat2));
  const x = Math.cos(toRad(lat1)) * Math.sin(toRad(lat2))
    - Math.sin(toRad(lat1)) * Math.cos(toRad(lat2)) * Math.cos(toRad(lng2 - lng1));
  return (toDeg(Math.atan2(y, x)) + 360) % 360;
}
// A small rotated CSS triangle marker, points "up" (north) at deg=0 and
// rotates clockwise with deg -- same sense as a compass heading, so a raw
// GPS heading value can be passed straight in with no conversion.
function arrowIcon(deg, size, color){
  return L.divIcon({
    className: 'map-arrow-icon',
    html: `<div class="map-arrow" style="transform:rotate(${deg}deg); border-bottom-color:${color};"></div>`,
    iconSize: [size, size],
    iconAnchor: [size / 2, size / 2],
  });
}
// Places a handful of evenly-spaced direction arrows along a trail's
// segments -- one per segment would be unreadable clutter on a dense GPS
// trail (pings can be seconds apart), so this samples up to
// MAX_TRAIL_ARROWS segments spread across the whole group instead.
const MAX_TRAIL_ARROWS = 14;
function renderDirectionArrows(points, layer, color, size){
  const segCount = points.length - 1;
  if(segCount < 1) return;
  const arrowCount = Math.min(segCount, MAX_TRAIL_ARROWS);
  const step = segCount / arrowCount;
  for(let i = 0; i < arrowCount; i++){
    const segIdx = Math.min(segCount - 1, Math.floor(i * step));
    const a = points[segIdx], b = points[segIdx + 1];
    const deg = bearingDeg(a.lat, a.lng, b.lat, b.lng);
    const midLat = (a.lat + b.lat) / 2, midLng = (a.lng + b.lng) / 2;
    L.marker([midLat, midLng], { icon: arrowIcon(deg, size, color), interactive: false }).addTo(layer);
  }
}

function ignitionIsOn(val){
  const v = (val || '').toString().trim().toLowerCase();
  return v === 'on' || v === 'y' || v === 'yes' || v === '1';
}
// A Driver-Day can span more than one vehicle if the driver switched trucks
// mid-day, and Trail/breadcrumb lines should never jump between two
// different vehicles' routes -- group first, draw/derive events per group.
function groupPingsByUnit(pings){
  const groups = {};
  pings.forEach(p => {
    const key = p.unit || '';
    if(!groups[key]) groups[key] = [];
    groups[key].push(p);
  });
  return Object.values(groups);
}
// Start/Stop detection -- mirrors telematics_trip_events_cte() in
// telematics/gps/api/data.php EXACTLY (that's the definition GPS Reports
// uses, and originally the intended definition for the Truck/Driver Pings
// popouts' Event column too), instead of the naive "did Ignition flip"
// check this used to do. That naive version is why row highlighting worked
// for some drivers and not others: most fleets leave the ignition ON while
// idling in traffic or at a dock, so Ignition rarely ever flips even though
// the truck plainly stopped and started repeatedly -- only drivers whose
// data happened to have a literal ignition off/on cycle got any events at
// all under the old logic.
//
// A ping is "moving" when Ignition is On AND GPSSpeed > 0. Consecutive
// pings of the same moving/stopped state form an "island". A stopped
// island only counts as a genuine Stop if it contains an ignition-off ping
// (always -- turning the engine off is unambiguous) OR it lasted at least
// STOP_THRESHOLD_SECONDS before movement resumed (a brief red-light idle
// with ignition still on doesn't count). A Start is the first ping of a
// moving island that immediately follows a qualifying Stop island (or is
// the very first island seen for that unit).
//
// How long a stopped island "lasted" is measured up to when the NEXT
// island (movement resuming) actually starts, not just the span between
// its own first/last ping -- the unit polls far less often while
// stationary than while moving, so a real multi-minute stop very often
// shows up as exactly one ping, which would always measure a span of zero
// against itself no matter how long the stop actually was.
const STOP_THRESHOLD_SECONDS = 180; // same default GPS Reports uses
function pingTimeMs(p){
  const t = new Date(String(p.time).replace(' ', 'T'));
  return isNaN(t.getTime()) ? 0 : t.getTime();
}
function pingIslands(group){
  const islands = [];
  group.forEach((p, i) => {
    // A silent gap (3+ min with no pings) and no movement means the unit sat still,
    // whatever the last ping's speed said. Same rule as telematics/gps.
    const nx = group[i + 1];
    let sat = false;
    if(nx && (pingTimeMs(nx) - pingTimeMs(p)) / 1000 >= STOP_THRESHOLD_SECONDS){
      const oa = p.odometer, ob = nx.odometer;
      sat = (oa != null && oa !== '' && ob != null && ob !== '') ? Number(oa) === Number(ob)
          : (p.lat != null && nx.lat != null && Math.abs(p.lat - nx.lat) < 0.0005 && Math.abs(p.lng - nx.lng) < 0.0005);
    }
    const moving = ignitionIsOn(p.ignition) && Number(p.gpsSpeed) > 0 && !sat;
    const last = islands[islands.length - 1];
    if(last && last.moving === moving){ last.pings.push(p); }
    else { islands.push({ moving, pings: [p] }); }
  });
  islands.forEach(isl => {
    isl.startMs = pingTimeMs(isl.pings[0]);
    isl.endMs = pingTimeMs(isl.pings[isl.pings.length - 1]);
    isl.hasIgnOff = isl.pings.some(p => !ignitionIsOn(p.ignition));
  });
  islands.forEach((isl, i) => {
    if(isl.moving){ isl.qualifies = null; return; }
    const next = islands[i + 1];
    const measureEndMs = next ? next.startMs : isl.endMs;
    const durationSec = (measureEndMs - isl.startMs) / 1000;
    isl.qualifies = isl.hasIgnOff || durationSec >= STOP_THRESHOLD_SECONDS;
  });
  return islands;
}
// Shared by both consumers below: the island algorithm's own qualifying
// events, PLUS bookending the group's very first ping as a Start and very
// last ping as a Stop whenever the algorithm didn't already tag them with
// something. The islands test above only looks at whether a STOP lasted
// long enough (measured against the island that follows it) -- there's no
// "island before" the very first ping and no "island after" the very last
// one to measure against, so a day that simply begins already stopped (a
// few minutes idling at the yard before rolling out) or ends already
// stopped would otherwise show no Start for how the day began or no Stop
// for how it ended, even though those unambiguously ARE this vehicle's
// start and end of day. Only a fallback ("||"), not an overwrite: if the
// algorithm already qualified the first/last ping as a real event (e.g.
// ignition was off right from the first ping), that stands as-is.
function pingEventMap(group){
  const islands = pingIslands(group);
  const eventByFirstPing = new Map();
  islands.forEach((isl, i) => {
    const prev = islands[i - 1];
    if(!isl.moving && isl.qualifies){ eventByFirstPing.set(isl.pings[0], 'Stop'); }
    else if(isl.moving && (!prev || prev.qualifies)){ eventByFirstPing.set(isl.pings[0], 'Start'); }
  });
  if(group.length){
    const first = group[0], last = group[group.length - 1];
    if(!eventByFirstPing.has(first)){ eventByFirstPing.set(first, 'Start'); }
    if(!eventByFirstPing.has(last)){ eventByFirstPing.set(last, 'Stop'); }
  }
  return eventByFirstPing;
}
// Every ping's eventType (Start/Stop/null), for the "Trip Points: All"
// table -- nothing filtered out, just tagged so qualifying rows can be
// highlighted.
function allPointEvents(group){
  const eventByFirstPing = pingEventMap(group);
  return group.map(p => ({ p, eventType: eventByFirstPing.get(p) || null }));
}
// Trip Points: Start/Stop Only -- same events, but returns just the
// qualifying (now always including the day's first/last) pings, matching
// what the map plots.
function tripPointEvents(group){
  if(!group.length) return [];
  const eventByFirstPing = pingEventMap(group);
  return group
    .filter(p => eventByFirstPing.has(p))
    .map(p => ({ p, eventType: eventByFirstPing.get(p) }));
}
function pingPopupHTML(p, eventType){
  const isStart = eventType === 'Start', isStop = eventType === 'Stop';
  const eventLine = eventType
    ? `<div style="font-size:11.5px; margin:2px 0;"><b>Event:</b> <span style="color:${isStart ? '#2c6e46' : '#a8362f'}; font-weight:700;">${esc(eventType)}</span></div>`
    : '';
  return `
    <div style="font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; font-size:11.5px;">
      ${eventLine}
      <b>Time:</b> ${fmtDateTime(p.time)}<br>
      <b>Vehicle:</b> ${esc(p.unit || '') || '&mdash;'}<br>
      <b>Driver:</b> ${esc(p.driver || '') || '&mdash;'}<br>
      <b>Speed:</b> ${p.gpsSpeed != null && p.gpsSpeed !== '' ? Math.round(speedToDisplay(p.gpsSpeed)) + ' ' + speedUnitLabel() : '&mdash;'}<br>
      <b>Ignition:</b> ${esc(p.ignition || '') || '&mdash;'}<br>
      <b>Location:</b> ${esc(p.location || '') || '&mdash;'}
    </div>
  `;
}
// Trip Points filter (All / Start/Stop Only), applied consistently to
// BOTH the map markers and the expanded ping-records table -- previously
// this only thinned out the map, leaving the table showing every raw ping
// regardless of the toggle. "Start/Stop Only" needs lat/lng to detect
// events in the right order, so it's computed against ALL selectedPings
// (not just the ones with coordinates) and only filtered to mappable
// points afterward -- a ping missing lat/lng can still be a real event
// worth keeping in the table. (allPointEvents/tripPointEvents above.)
function visiblePings(){
  if(state.tripPoints !== 'startstop'){
    return groupPingsByUnit(selectedPings).flatMap(allPointEvents);
  }
  return groupPingsByUnit(selectedPings).flatMap(tripPointEvents);
}
function renderRouteMarkers(){
  routeLayer.clearLayers();
  const points = visiblePings().filter(ev => ev.p.lat != null && ev.p.lng != null);
  if(!points.length) return;
  points.forEach((ev, i) => {
    const p = ev.p;
    const isEvent = ev.eventType === 'Start' || ev.eventType === 'Stop';
    const isEnd = i === 0 || i === points.length - 1;
    const color = ev.eventType === 'Start' || (i === 0 && !ev.eventType) ? '#2c6e46'
      : ev.eventType === 'Stop' || (i === points.length - 1 && !ev.eventType) ? '#a8362f' : '#c9762c';
    const fillColor = color === '#2c6e46' ? '#3f8f5f' : color === '#a8362f' ? '#c1443f' : '#e8964a';
    const marker = L.circleMarker([p.lat, p.lng], { radius: (isEvent || isEnd) ? 7 : 4, weight: 2, color, fillColor, fillOpacity: 0.85 });
    marker.bindPopup(pingPopupHTML(p, ev.eventType));
    marker.addTo(routeLayer);
  });
}
function renderTrail(){
  trailLayer.clearLayers();
  if(!state.trail) return;
  groupPingsByUnit(selectedPings.filter(p => p.lat != null && p.lng != null)).forEach(group => {
    if(group.length < 2) return;
    const latlngs = group.map(p => [p.lat, p.lng]);
    L.polyline(latlngs, { color: '#2c5f8a', weight: 3, opacity: 0.65, lineJoin: 'round' }).addTo(trailLayer);
    renderDirectionArrows(group, trailLayer, '#2c5f8a', 16);
  });
}
function renderBreadcrumbDots(){
  breadcrumbLayer.clearLayers();
  if(!state.breadcrumbs) return;
  groupPingsByUnit(selectedPings.filter(p => p.lat != null && p.lng != null)).forEach(group => {
    group.forEach((p, i) => {
      // Prefer the ping's own reported heading (real sensor data) for which
      // way the dot points; only fall back to the bearing toward the next
      // point (or from the previous one, for a group's last ping) when
      // heading is missing -- and if neither is available (an isolated
      // single-ping group), fall back further to a plain undirected dot.
      let deg = (p.heading !== null && p.heading !== undefined && p.heading !== '') ? Number(p.heading) : NaN;
      if(isNaN(deg)){
        const next = group[i + 1], prev = group[i - 1];
        if(next) deg = bearingDeg(p.lat, p.lng, next.lat, next.lng);
        else if(prev) deg = bearingDeg(prev.lat, prev.lng, p.lat, p.lng);
      }
      const marker = isNaN(deg)
        ? L.circleMarker([p.lat, p.lng], { radius: 3, weight: 1, color: '#1c3457', fillColor: '#6fa8d8', fillOpacity: 0.85 })
        : L.marker([p.lat, p.lng], { icon: arrowIcon(deg, 14, '#6fa8d8') });
      marker.bindPopup(pingPopupHTML(p, null));
      marker.addTo(breadcrumbLayer);
    });
  });
}
// Jumps the map to one ping from the expanded ping-detail table and pops
// its popup open -- "click a row, pop to the breadcrumb" -- only wired up
// in View: Both, since Map Only hides the table (nothing to click) and
// Table Only hides the map (nothing to jump to). Recomputes visiblePings()
// itself so it always matches whatever's currently rendered in that table.
function focusPingRow(idx){
  const points = visiblePings();
  const ev = points[idx];
  if(!ev || ev.p.lat == null || ev.p.lng == null) return; // no coordinates for this ping
  const p = ev.p;
  highlightLayer.clearLayers();
  const marker = L.circleMarker([p.lat, p.lng], { radius: 9, weight: 3, color: '#c9762c', fillColor: '#ffb057', fillOpacity: 0.9 }).addTo(highlightLayer);
  marker.bindPopup(pingPopupHTML(p, ev.eventType));
  map.panTo([p.lat, p.lng]);
  marker.openPopup();
}
function renderSelectedMap(fitBounds){
  renderRouteMarkers();
  renderTrail();
  renderBreadcrumbDots();
  if(fitBounds){
    const pts = selectedPings.filter(p => p.lat != null && p.lng != null).map(p => [p.lat, p.lng]);
    if(pts.length){
      try { map.fitBounds(pts, { padding: [24, 24] }); } catch(err){ console.error('fitBounds failed:', err); }
    }
  }
}

function clearSelection(){
  selectionFetchSeq++; // invalidate any in-flight selectRow() fetch
  selectedRow = null;
  selectedPings = [];
  selectedPingsLoading = false;
  routeLayer.clearLayers();
  trailLayer.clearLayers();
  breadcrumbLayer.clearLayers();
  highlightLayer.clearLayers();
  document.getElementById('mapSelectionBar').classList.remove('visible');
  document.getElementById('mapEmptyNote').style.display = '';
  document.getElementById('mapVeil').classList.remove('active');
  [...document.querySelectorAll('#combinedTableBody tr.selected-row')].forEach(tr => tr.classList.remove('selected-row'));
  [...document.querySelectorAll('#combinedTableBody tr.ping-detail-row')].forEach(tr => tr.remove());
}

let selectionFetchSeq = 0;
function selectRow(kind, id, day, label){
  selectedRow = { kind, id, day, label };
  highlightLayer.clearLayers(); // clear any prior row's "jump to this ping" highlight
  [...document.querySelectorAll('#combinedTableBody tr.selected-row')].forEach(tr => tr.classList.remove('selected-row'));
  const sel = kind === 'driver' ? `tr[data-driver-id="${CSS.escape(id)}"][data-day="${CSS.escape(day)}"]` : `tr[data-unit="${CSS.escape(id)}"][data-day="${CSS.escape(day)}"]`;
  const tr = document.querySelector('#combinedTableBody ' + sel);
  if(tr){
    tr.classList.add('selected-row');
  }

  document.getElementById('mapEmptyNote').style.display = 'none';
  document.getElementById('mapSelectionBar').classList.add('visible');
  document.getElementById('mapSelectionLabel').textContent = `${label} — ${formatDayLabel(day)}`;
  document.getElementById('mapSelectionMeta').textContent = 'Loading…';
  document.getElementById('mapVeil').classList.add('active');
  selectedPings = [];
  selectedPingsLoading = true;
  renderPingDetailRow(); // shows the "Loading…" detail row immediately, before the fetch resolves

  const seq = ++selectionFetchSeq;
  const params = kind === 'driver'
    ? new URLSearchParams({ mode: 'driver_day_pings', driverId: id, day })
    : new URLSearchParams({ mode: 'unit_day_pings', unit: id, day });
  fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(seq !== selectionFetchSeq) return;
      document.getElementById('mapVeil').classList.remove('active');
      selectedPingsLoading = false;
      if(!data.ok){
        console.error(data.error);
        document.getElementById('mapSelectionMeta').textContent = 'Failed to load.';
        renderPingDetailRow();
        return;
      }
      selectedPings = data.rows;
      document.getElementById('mapSelectionMeta').textContent = data.rows.length
        ? `${data.total.toLocaleString()} ping${data.total === 1 ? '' : 's'}${data.truncated ? ' (first ' + data.rows.length.toLocaleString() + ' shown)' : ''}`
        : 'No GPS pings for this day.';
      renderSelectedMap(true);
      renderPingDetailRow();
    })
    .catch(err => {
      if(seq !== selectionFetchSeq) return;
      document.getElementById('mapVeil').classList.remove('active');
      selectedPingsLoading = false;
      console.error(err);
      document.getElementById('mapSelectionMeta').textContent = 'Failed to load.';
      renderPingDetailRow();
    });
}
document.getElementById('combinedTableBody').addEventListener('click', e => {
  // A row inside the expanded ping-detail table (Time/Time Gap/Vehicle/…)
  // jumps the map to that ping instead of toggling the outer row's
  // selection -- only when both map and table are on screen together.
  const pingTr = e.target.closest('.ping-detail-wrap tbody tr[data-ping-idx]');
  if(pingTr){
    if(state.view === 'both') focusPingRow(Number(pingTr.dataset.pingIdx));
    return;
  }
  const tr = e.target.closest('tr[data-kind]');
  if(!tr || tr.classList.contains('ping-detail-row')) return;
  const kind = tr.dataset.kind;
  const id = kind === 'driver' ? tr.dataset.driverId : tr.dataset.unit;
  const day = tr.dataset.day;
  // Clicking the already-selected/expanded row again collapses it, same as
  // the chevron/expand convention on telematics/gps's group rows.
  if(selectedRow && selectedRow.kind === kind && selectedRow.id === id && selectedRow.day === day){
    clearSelection();
    return;
  }
  selectRow(kind, id, day, tr.dataset.label);
});
document.getElementById('mapSelectionClear').addEventListener('click', () => { clearSelection(); });
// Breadcrumbs plots every single ping, same as Trip Points: All already
// does (just a different marker shape/color) -- turning Breadcrumbs on at
// the same time as Trip Points: All draws the exact same points twice, on
// top of each other. Only Trip Points: Start/Stop Only actually leaves
// something for Breadcrumbs to add (the full path, under just the Start/
// Stop markers). So the Breadcrumbs "On" button is disabled whenever Trip
// Points is "All" -- and if it was already on when switching back to
// "All", it's turned off automatically rather than left in a state the
// button no longer lets you re-select.
function updateBreadcrumbsAvailability(){
  const redundant = state.tripPoints !== 'startstop';
  const seg = document.getElementById('breadcrumbsSeg');
  const onBtn = seg.querySelector('button[data-breadcrumbs="on"]');
  onBtn.disabled = redundant;
  document.getElementById('breadcrumbsGroup').title = redundant
    ? 'Redundant with Trip Points: All, which already plots every point -- switch Trip Points to Start/Stop Only to enable.'
    : 'Shows each sampled point along the selected row\'s route as a clickable dot - click one to see its time, speed, and location.';
  if(redundant && state.breadcrumbs){
    state.breadcrumbs = false;
    [...seg.children].forEach(b => b.classList.remove('active'));
    seg.querySelector('button[data-breadcrumbs="off"]').classList.add('active');
    renderBreadcrumbDots();
  }
}
document.getElementById('tripPointsSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.tripPoints = e.target.dataset.points;
  renderRouteMarkers();
  renderPingDetailRow(); // keep the expanded records table in sync with the map
  updateBreadcrumbsAvailability();
});
document.getElementById('trailSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.trail = e.target.dataset.trail === 'on';
  renderTrail();
});
document.getElementById('breadcrumbsSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON' || e.target.disabled) return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.breadcrumbs = e.target.dataset.breadcrumbs === 'on';
  renderBreadcrumbDots();
});
updateBreadcrumbsAvailability(); // set initial disabled state to match Trip Points: All (the default)
document.getElementById('basemapSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  try { setBasemap(e.target.dataset.basemap); } catch(err){ console.error('setBasemap failed:', err); }
});
document.getElementById('viewSelect').addEventListener('change', e => {
  state.view = e.target.value;
  const body = document.getElementById('combinedBody');
  body.classList.remove('view-both', 'view-map', 'view-table');
  body.classList.add('view-' + state.view);
  setTimeout(() => {
    map.invalidateSize();
    // The map's container is display:none while View: Table Only, so a
    // selection made during that window (a row clicked while the map was
    // hidden) ran its fitBounds() against a zero-size container -- Leaflet
    // can't compute a real zoom/center for that, so the map was left
    // showing nothing useful once switched back. Once it's visible again
    // with a real size, re-fit to whatever's currently selected so it
    // actually shows the pings instead of wherever that botched fit left it.
    if(state.view !== 'table' && selectedRow && selectedPings.length){
      const pts = selectedPings.filter(p => p.lat != null && p.lng != null).map(p => [p.lat, p.lng]);
      if(pts.length){
        try { map.fitBounds(pts, { padding: [24, 24] }); } catch(err){ console.error('fitBounds failed:', err); }
      }
    }
  }, 50);
});

// ---- Search -- Drivers in Driver-Day mode, Units in Unit-Day mode, against
// the lookup lists already loaded for the corresponding dropdown. Same
// pattern as telematics/truck/index.php's unit-only search. ----
const searchInput = document.getElementById('assetSearchInput');
const searchResults = document.getElementById('assetSearchResults');
function renderSearchResults(query){
  const q = query.trim().toLowerCase();
  if(!q){ searchResults.classList.remove('open'); return; }
  let hits;
  if(state.anchor === 'driver'){
    hits = ALL_DRIVERS.filter(d => (d.DriverName || '').toLowerCase().includes(q) || (d.DriverIDAlpha || '').toLowerCase().includes(q))
      .slice(0, 10)
      .map(d => ({ value: d.DriverIDAlpha, label: TMS.driverLabel(d.DriverName, d.DriverIDAlpha), meta: 'Driver' }));
  } else {
    hits = ALL_UNITS.filter(u => u.toLowerCase().includes(q)).slice(0, 10)
      .map(u => ({ value: u, label: 'Unit ' + u, meta: 'Vehicle' }));
  }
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
  if(state.anchor === 'driver'){
    state.driver = item.dataset.value;
    TMS.set('driverSelect', [state.driver]);
  } else {
    state.unit = item.dataset.value;
    TMS.set('unitSelect', [state.unit]);
  }
  state.page = 1;
  searchResults.classList.remove('open');
  searchInput.value = '';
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
  // A new fetch means a new set of rows -- whatever was selected on the map
  // may not even be on the page anymore, so don't try to carry it forward.
  clearSelection();
  const params = new URLSearchParams({
    anchor: state.anchor, start: state.start, end: state.end,
    driver: state.driver, terminal: state.terminal, unit: state.unit, vehicleType: state.vehicleType,
    assetMake: state.assetMake, assetModel: state.assetModel, assetYear: state.assetYear,
    engineMake: state.engineMake, engineModel: state.engineModel, cabType: state.cabType,
    excludeZeroMiles: state.excludeZeroMiles ? '1' : '0',
    excludeZeroFuel: state.excludeZeroFuel ? '1' : '0',
    excludeZeroIdleFuel: state.excludeZeroIdleFuel ? '1' : '0',
    excludeZeroPtoFuel: state.excludeZeroPtoFuel ? '1' : '0',
    sort: state.sort, dir: state.dir, page: state.page,
  });
  fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      showLoadingFinished();
      if(seq !== fetchSeq) return;
      if(!data.ok){ console.error(data.error); return; }
      renderTableHead();
      renderStats(data.stats);
      renderTable(data.rows);
      document.getElementById('rowCount').textContent = data.totalRows.toLocaleString();
      document.getElementById('pagerLabel').textContent = `Page ${data.page} of ${data.totalPages}`;
      document.getElementById('pagerPrev').disabled = data.page <= 1;
      document.getElementById('pagerNext').disabled = data.page >= data.totalPages;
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
