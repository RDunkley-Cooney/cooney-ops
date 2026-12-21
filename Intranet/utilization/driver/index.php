<?php
/**
 * Driver / Truck Utilization > On-Time Delivery.
 *
 * Same page layout and styling as Telematics > Driver Reports (collapsible filter header, stat bar, sortable /
 * groupable table, Columns picker, expand / collapse, paging), but the rows are customer orders: each order is
 * credited to the driver on its delivery (customer-summary/api/rows.php -- order count, billed miles), and the delivery
 * stops come from api/stops.php (appointment window, arrival, departure). Dollar figures are deliberately left out; the
 * fuel cost endpoint (api/fuelcost.php) is kept for a later cost-based report. Everything is computed in the browser.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('utilization-driver');
// This user's saved column names (dbo.UserColumnNames, sql/55). If the table can't be read the page still works and keeps names in this browser only.
$colNamesServer = false; $savedColNames = [];
try {
    $cu = current_user();
    $stN = get_pdo()->prepare('SELECT ColumnKey, DisplayName FROM dbo.UserColumnNames WHERE UserID = :u AND PageKey = :p');
    $stN->execute([':u' => (int)$cu['UserID'], ':p' => 'utilization-driver']);
    foreach ($stN->fetchAll() as $nr) $savedColNames[$nr['ColumnKey']] = $nr['DisplayName'];
    $colNamesServer = true;
} catch (Throwable $e) { $colNamesServer = false; }
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>On-Time Delivery</title>
<style>

  :root{
    --navy:#12233d; --navy2:#1c3457; --paper:#f6f4ee; --ink:#1b2430; --muted:#6b7686;
    --amber:#e8964a; --amber2:#c9762c; --line:#dedad0; --green:#3f8f5f; --green2:#2c6e46; --red:#c1443f;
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

  .controls{display:flex; flex-wrap:wrap; align-items:stretch; gap:10px; font-family:'Helvetica Neue',Arial,sans-serif;}
  .control-stack{display:flex; flex-direction:row; flex-wrap:wrap; align-items:flex-start; gap:8px;}
  /* every box in the row is as tall as the tallest, and the stacked Distance / Compare boxes share that height so their top and bottom edges line up with their neighbours */
  .control-stack > .control-group{flex:0 0 auto;}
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
    cursor:pointer; letter-spacing:.02em; font-family:'Helvetica Neue',Arial,sans-serif; border-right:1px solid #33507a;
  }
  .seg button:last-child{border-right:none;}
  .seg button.active{background:var(--amber); color:#241300; font-weight:700;}
  .seg button:hover:not(.active){background:#243f66;}
  .seg.small button{padding:5px 10px; font-size:10.5px;}
  .month-select{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px;
    padding:6px 10px; font-size:11.5px; font-family:'Helvetica Neue',Arial,sans-serif; cursor:pointer; max-width:170px;
  }
  .control-group-row.sel-grid{display:grid; grid-template-columns:repeat(3,172px); gap:3px 6px; align-items:center; width:auto;}
  #assetSelectionsGroup{flex:0 0 auto !important; width:auto !important;}
  /* two equal-height columns: the right column's two boxes stretch so the top and bottom edges line up with the left column's */
  #assetSelectionsGroup .control-group-row.sel-grid{flex:0 0 auto;}
  .sel-col{display:contents;}
  .sel-col > *{min-height:0; width:100% !important; min-width:0 !important; max-width:none !important; box-sizing:border-box;}
  .sel-col .rs-wrap .rs-btn{width:100% !important; max-width:none !important; text-align:left;}
  .sel-col .asset-search{grid-column:1 / -1;}
  .sel-col .rs-wrap, .sel-col .asset-search{display:flex;}
  .sel-col .rs-btn, .sel-col .asset-search-input{height:100%; box-sizing:border-box;}
  .sel-col .asset-search-input{width:100%;}
  .control-group-row.stacked .month-select{max-width:none; width:100%; min-width:150px;}
  .month-select:focus{outline:2px solid var(--amber);}
  .date-range-box{
    display:flex; align-items:center; gap:6px; background:var(--navy2); border:1px solid #33507a;
    border-radius:6px; padding:5px 8px;
  }
  .date-input{
    background:#0e1a2e; color:#f2ede1; border:1px solid #33507a; border-radius:5px;
    padding:4px 6px; font-size:11px; font-family:'Helvetica Neue',Arial,sans-serif; color-scheme:dark;
  }
  .date-range-sep{color:#9aa5bb; font-size:10.5px;}
  .asset-search{position:relative; font-family:'Helvetica Neue',Arial,sans-serif; width:100%;}
  .asset-search-input{
    background:var(--navy2); color:#f2ede1; border:1px solid #33507a; border-radius:6px;
    padding:6px 10px; font-size:11.5px; width:100%; font-family:'Helvetica Neue',Arial,sans-serif;
  }
  .asset-search-input::placeholder{color:#9aa5bb;}
  .asset-search-input:focus{outline:2px solid var(--amber);}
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
  .asset-result-empty{padding:10px 12px; font-size:11px; color:var(--muted); font-style:italic;}

  .stat-bar{display:flex; gap:0; background:#efece2; border-bottom:1px solid var(--line); font-family:'Helvetica Neue',Arial,sans-serif; overflow-x:auto;}
  .stat{padding:6.75px 18px; border-right:1px solid var(--line); flex-shrink:0; min-width:100px;}
  .stat .k{font-size:9.5px; text-transform:uppercase; letter-spacing:.07em; color:var(--muted);}
  .cmpv{font-size:10.5px; color:var(--muted); font-weight:400; white-space:nowrap; margin-top:1px;}
  .stat .cmpv{font-family:'Helvetica Neue',Arial,sans-serif;}
  .cmpv .up{color:#2f7d4f;} .cmpv .dn{color:#b3402a;} .cmpv .nt{color:#6b7385;}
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
  .rank-ctl{display:flex; align-items:center; gap:6px; margin-left:14px; font-size:11px; color:var(--muted); font-family:'Helvetica Neue',Arial,sans-serif;}
  .rank-ctl .month-select{padding:5px 8px; max-width:260px;}
  .rank-ctl input{width:54px; background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px; padding:5px 6px; font-size:11.5px; font-family:inherit;}
  td.rk, th.rk{text-align:center; white-space:nowrap;}
  td.rk b{font-size:13px;} td.rk small{display:block; font-size:9.5px; color:var(--muted);}
  td.rk.top b{color:#b9701a;}
  .columns-filter + .columns-filter{margin-left:8px;}
  .rs-wrap{position:relative; width:100%;}
  .rs-btn{width:100%; text-align:left; max-width:none; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;}
  .rs-panel{display:none; position:absolute; top:calc(100% + 4px); left:0; z-index:2000; background:#fff; color:#1d2b45; border:1px solid var(--line); border-radius:8px; box-shadow:0 6px 18px rgba(18,35,61,.2); padding:8px 10px; min-width:100%; font-size:12px; font-family:'Helvetica Neue',Arial,sans-serif;}
  .rs-panel.open{display:block;}
  .rs-panel label{display:flex; align-items:center; gap:7px; padding:4px 0; cursor:pointer; white-space:nowrap;}
  .rs-clear{margin-top:4px; background:none; border:none; color:#b9701a; text-decoration:underline; font-size:11px; cursor:pointer; padding:0;}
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
    border-bottom:1px solid var(--line); cursor:pointer; user-select:none; white-space:normal; vertical-align:bottom; line-height:1.25;
    min-width:64px; max-width:132px; padding:8px 7px;
  }
  th.l{max-width:132px;}   /* titles wrap to two rows */
  th:first-child{max-width:none; white-space:nowrap;}
  th:first-child{text-align:left; position:sticky; left:0; z-index:15; background:#f6f4ee; border-right:1px solid var(--line);}
  th:hover{background:#efece2;}
  th.sorted::after{content:' \25be'; color:var(--amber2);}
  th.sorted.asc::after{content:' \25b4';}
  td{padding:6px 8px; border-top:1px solid var(--line); text-align:right; white-space:nowrap;}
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
  .group-detail-wrap th{position:static; background:#efece2; font-size:10px; cursor:pointer;}
  .group-detail-note{font-size:10.5px; color:var(--muted); padding:4px 2px 0; font-style:italic;}
  .group-detail-loading{font-size:11px; color:var(--muted); padding:6px 2px; font-style:italic;}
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

  .ping-btn{background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:5px; cursor:pointer; font-family:inherit;}
  .ping-btn:hover{border-color:var(--amber); color:#fff;}
  .nd-back{display:none; position:fixed; inset:0; z-index:60; background:rgba(10,20,38,.55); align-items:center; justify-content:center; padding:20px;}
  .nd-back.open{display:flex;}
  .nd-box{background:#fff; color:#1d2b45; border-radius:8px; border-top:4px solid var(--amber); width:min(1000px,100%); max-height:85vh; display:flex; flex-direction:column; box-shadow:0 12px 40px rgba(0,0,0,.35); font-family:'Helvetica Neue',Arial,sans-serif;}
  .nd-head{display:flex; align-items:center; gap:12px; padding:12px 16px; border-bottom:1px solid var(--line);}
  .nd-head h2{margin:0; font-size:15px; flex:1;}
  .nd-head button{padding:5px 10px; font-size:12px;}
  .nd-body{overflow:auto; padding:0 16px 12px;}
  .nd-body table{width:100%; font-size:12px;}
  .swapb{display:inline-block; font-size:10px; font-weight:700; background:#ffe3b3; color:#8a4b00; border-radius:8px; padding:0 6px; margin-left:4px;}
  .th-edit{display:inline-block; margin-left:3px; font-size:9px; opacity:0; cursor:text; color:var(--muted);} th:hover .th-edit,.stat:hover .th-edit{opacity:.75;} .th-edit:hover{opacity:1; color:var(--amber2);}
  .th-edit-input{width:96%; min-width:60px; font:inherit; text-transform:inherit; letter-spacing:inherit; color:var(--navy);}
  .gpsbad{background:#fde0de; color:#a3231d; font-weight:700; border-radius:4px; padding:1px 6px;} .gpsok{color:#2c6e46;} .gpsno{color:var(--muted);}
  tr.ordrow{cursor:pointer;} tr.ordrow:hover td{background:#eef3fb;}
  .gp-box{width:min(1100px,100%);} .gp-body tr.ev td{background:#fff4d6; font-weight:700;} .gp-body tr.ev.ord td{background:#fde0de; color:#a3231d;} .gp-body tr.ev.gpsm td{background:#e3f1e8; color:#1f5c3a;} .gp-body tr.onsite td{background:#e8f4ec;} .gp-body td.num,.gp-body th.num{text-align:right;}
  .nd-sum{padding:8px 16px; font-size:12px; color:var(--muted); border-bottom:1px solid var(--line);}
  .l{text-align:left;}
  td.l, th.l{text-align:left;}
  .notes-btn{margin-left:12px; padding:3px 12px; font:inherit; font-size:12.5px; font-weight:600; cursor:pointer; border:1px solid #e8923a; border-radius:4px; background:transparent; color:inherit; vertical-align:middle;}
  .notes-btn:hover{background:rgba(232,146,58,.18);}
  .notes-panel{display:none; padding:12px 18px; font-size:12px; line-height:1.5; color:#33415c; font-family:'Helvetica Neue',Arial,sans-serif; background:#fdf8ec; border-bottom:2px solid var(--amber2);}
  .notes-panel.open{display:block;}
  .note-bar{padding:8px 18px; font-size:11px; color:var(--muted); font-family:'Helvetica Neue',Arial,sans-serif; border-top:1px solid var(--line); background:#faf9f5;}
  .msg-bar{padding:8px 18px; font-size:12px; color:#5a3b12; background:#fdf3e3; border-bottom:2px solid var(--amber2); font-family:'Helvetica Neue',Arial,sans-serif;}
  .group-detail-wrap td{padding:5px 10px; border-top:1px solid var(--line);}
  .group-detail-wrap td:first-child{position:static; background:transparent; border-right:none;}
  .group-detail-wrap th:first-child{position:static; background:#efece2; border-right:none;}
</style>
</head>
<body data-base="<?= h(rtrim(BASE_URL, '/')) ?>">
<div id="app">
<div id="colNamesData" hidden data-server="<?= $colNamesServer ? '1' : '0' ?>" data-names="<?= h(json_encode((object) $savedColNames)) ?>"></div>
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><a href="../">Driver / Truck Utilization</a> &rsaquo; On-Time Delivery</nav>
    <button type="button" class="notes-btn" id="notesBtn" title="How this report is calculated">Notes</button>
  </div>
  <header id="reportHeader">
    <button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
    </button>
    <div class="controls">
      <div class="control-group" id="assetSelectionsGroup">
        <div style="display:flex; align-items:center; justify-content:space-between; width:100%; gap:8px;">
          <span class="control-group-label">Selection</span>
          <button id="resetSelectionsBtn" title="Reset Driver, Customer, Delivery Customer, Driver Type, Home Terminal, Delivery Result and search" style="background:none; border:none; color:var(--amber); font-size:9px; text-transform:uppercase; letter-spacing:.05em; text-decoration:underline; cursor:pointer; font-family:inherit; padding:0;">Reset</button>
        </div>
        <div class="control-group-row stacked sel-grid">
          <div class="sel-col">
          <select id="driverSelect" class="month-select"><option value="ALL">Driver: All</option></select>
          <select id="typeSelect" class="month-select"><option value="ALL">Driver Type: All</option></select>
          <select id="termSelect" class="month-select" title="The driver's home terminal"><option value="ALL">Home Terminal: All</option></select>
          </div>
          <div class="sel-col">
          <div class="rs-wrap" id="resultFilter"><button type="button" class="month-select rs-btn" id="resultBtn" title="Show only deliveries with these results">Delivery Result: All</button>
            <div class="rs-panel" id="resultPanel"><label><input type="checkbox" value="early"> Early</label><label><input type="checkbox" value="win"> Within window</label><label><input type="checkbox" value="l15"> Late 1-15 min</label><label><input type="checkbox" value="l30"> Late 16-30 min</label><label><input type="checkbox" value="l60"> Late 31-60 min</label><label><input type="checkbox" value="lmore"> Late over 60 min</label><label><input type="checkbox" value="none"> No appointment</label><button type="button" class="rs-clear" id="resultClear">Clear</button></div></div>
          <select id="custSelect" class="month-select" title="Show one customer (Bill To) only"><option value="ALL">Customer: All</option></select>
          <select id="siteSelect" class="month-select" title="Show one delivery customer (the consignee / receiving site) only"><option value="ALL">Delivery Customer: All</option></select>
          <div class="asset-search"><input type="text" id="searchInput" class="asset-search-input" placeholder="Search driver, customer or site&hellip;" autocomplete="off" title="Matches the driver, the customer (Bill To) or the delivery site"></div>
          </div>
        </div>
      </div>
      <div class="control-group" id="dateSelectionsGroup">
        <span class="control-group-label">Date Selections</span>
        <div class="control-group-row">
          <select id="dsPreset" class="month-select" style="width:100%; max-width:none;"><option value="today">Today</option><option value="yesterday">Yesterday</option><option value="last7">Last 7 Days</option><option value="last30">Last 30 Days</option><option value="thisweek">This Week</option><option value="thismonth">This Month</option><option value="thisyear">This Year</option><option value="lastyear">Last Year</option><option value="custom">Custom Range</option></select>
        </div>
        <div class="control-group-row">
          <div class="date-range-box">
            <input type="date" id="startDateInput" class="date-input">
            <span class="date-range-sep">to</span>
            <input type="date" id="endDateInput" class="date-input">
          </div>
        </div>
        <div class="control-group-row">
          <select id="dsMonth" class="month-select"><option value="all">All Months</option></select>
          <select id="dsQuarter" class="month-select"><option value="all">All Quarters</option><option value="1">Q1 (Jan&ndash;Mar)</option><option value="2">Q2 (Apr&ndash;Jun)</option><option value="3">Q3 (Jul&ndash;Sep)</option><option value="4">Q4 (Oct&ndash;Dec)</option></select>
        </div>
        <div hidden>
        <div class="control-group-row">
          <div class="seg" id="ptypeSeg"><button data-pt="month" class="active">Month</button><button data-pt="quarter">Quarter</button><button data-pt="ytd">Year to Date</button><button data-pt="custom">Custom</button></div>
        </div>
        <div class="control-group-row" id="periodRow">
          <button type="button" class="ping-btn" id="periodPrev" title="Earlier" style="padding:5px 9px;">&#9664;</button>
          <select id="yearSelect" class="month-select" style="min-width:72px;"></select>
          <select id="periodSelect" class="month-select" style="min-width:104px;"></select>
          <button type="button" class="ping-btn" id="periodNext" title="Later" style="padding:5px 9px;">&#9654;</button>
        </div>
        </div>
      </div>
      <div class="control-stack">
        <div class="control-group" id="distanceUnitGroup">
          <span class="control-group-label">Distance</span>
          <div class="control-group-row">
            <div class="seg" id="distanceUnitSeg"><button data-unit="mi" class="active">Miles</button><button data-unit="km">Km</button></div>
          </div>
        </div>
        <div class="control-group" id="compareGroup" title="Compare the selected dates with an earlier period">
          <span class="control-group-label">Compare</span>
          <div class="control-group-row" style="flex-wrap:nowrap">
            <select id="cmpSelect" class="month-select"><option value="none">None</option><option value="prev">Previous period</option><option value="yoy">Same period last year</option></select>
            <span id="cmpLbl" style="font-size:10.5px; color:#9fb0c8; white-space:nowrap;"></span>
          </div>
        </div>
        <div class="control-group" id="noDriverGroup" style="display:none" title="Orders with no delivery driver recorded.">
          <span class="control-group-label">No Driver Recorded</span>
          <div class="control-group-row">
                        <button type="button" class="ping-btn" id="noDrvView" title="List the orders with no delivery driver" style="padding:5px 9px; font-size:11px;">View <span id="noDrvCount">0</span> orders</button>
          </div>
        </div>
      </div>
    </div>
  </header>

  <div id="msgBar" class="msg-bar" style="display:none;"></div>
  <div class="stat-bar" id="statBar"></div>
  <div class="body" id="driverBody">
    <div class="table-search">
      <div class="seg small" id="expandCollapseSeg"><button data-action="all">+ All</button><button data-action="none">- All</button></div>
      <div class="seg small" id="groupBySeg">
        <button data-group="driver" class="active">By Driver</button>
        <button data-group="cust" title="On-time delivery by the paying customer (Bill To)">By Customer</button>
        <button data-group="site" title="On-time delivery by the receiving site (Consignee)">By Delivery Site</button>
        <button data-group="dc" title="How many deliveries each driver has made to each receiving site (Delivery Customer)">By Driver &amp; Site</button>
        <button data-group="month">By Month</button>
        <button data-group="orders">All Orders</button>
      </div>
      <label class="rank-ctl" id="gpsCtl" title="Show GPS columns (on-site time, yard time, wait before the window, why late) in the order lists"><input type="checkbox" id="gpsOn" checked> <span>GPS detail</span></label>
      <label class="rank-ctl" id="gpsMmCtl" title="A delivery is flagged when the GPS arrival or departure differs from the entered arrival or departure by more than this many minutes"><span>GPS mismatch over</span> <input type="number" id="gpsTol" min="1" max="600" value="5"> <span>min</span> <input type="checkbox" id="gpsMm" style="width:auto"> <span>mismatches only</span></label>
      <div class="rank-ctl" id="rankCtl" title="Rank the groups in the By Driver, By Customer and By Delivery Site views"><span>Rank by</span>
        <select id="rankBy" class="month-select"><option value="off">Off</option><option value="ontime" selected>On Time or Early % (high is best)</option><option value="late">Late % (low is best)</option><option value="avglate">Avg Min Late (low is best)</option></select>
        <span>min deliveries</span><input type="number" id="rankMin" min="1" value="10" title="Groups (drivers, customers, sites) with fewer deliveries (with an appointment) are not ranked"></div>
      <div class="columns-filter" id="lateFilter" style="margin-left:auto;" title="Choose which late buckets count toward the Late % column">
        <button class="columns-btn" id="lateBtn">Late % &#9662;</button>
        <div class="columns-panel" id="latePanel"><div class="columns-category">Late % includes</div>
          <label class="columns-option"><input type="checkbox" data-late="l15" checked> Late 1-15 min</label>
          <label class="columns-option"><input type="checkbox" data-late="l30" checked> Late 16-30 min</label>
          <label class="columns-option"><input type="checkbox" data-late="l60" checked> Late 31-60 min</label>
          <label class="columns-option"><input type="checkbox" data-late="lmore" checked> Late over 60 min</label></div>
      </div>
      <div class="columns-filter" id="columnsFilter" style="margin-left:8px;">
        <button class="columns-btn" id="columnsBtn">Columns &#9662;</button>
        <div class="columns-panel" id="columnsPanel"></div>
      </div>
      <button type="button" class="ping-btn" id="exportXls" title="Download what the table shows (all pages, current filters, sort and columns) as a file Excel opens" style="margin-left:8px;padding:5px 9px;font-size:12px;">Export to Excel</button>
    </div>
    <div class="table-wrap-outer">
      <div class="loading-veil" id="tableVeil"></div>
      <div class="table-wrap">
        <table id="driverTable"><thead id="driverTableHead"></thead><tbody id="driverTableBody"><tr><td class="empty-state">Loading&hellip;</td></tr></tbody></table>
      </div>
    </div>
    <div class="pager">
      <span id="pagerLabel">Page 1 of 1</span>
      <div><button id="pagerPrev">&larr; Prev</button> <button id="pagerNext">Next &rarr;</button></div>
    </div>
  </div>
  <div class="nd-back" id="ndBack"><div class="nd-box" role="dialog" aria-modal="true" aria-label="Orders with no driver">
    <div class="nd-head"><h2>Orders with no delivery driver</h2><button type="button" class="ping-btn" id="ndCsv">Download CSV</button><button type="button" class="ping-btn" id="ndClose">Close</button></div>
    <div class="nd-sum" id="ndSum"></div><div class="nd-body" id="ndBody"></div></div></div>
  <div class="nd-back" id="gpBack"><div class="nd-box gp-box" role="dialog" aria-modal="true" aria-label="GPS detail for an order">
    <div class="nd-head"><h2 id="gpTitle">GPS detail</h2><label style="font-size:12px;" id="gpSepLbl"><input type="checkbox" id="gpSep"> Separate by tractor</label><label style="font-size:12px;"><input type="checkbox" id="gpAll"> Show every ping</label><button type="button" class="ping-btn" id="gpClose">Close</button></div>
    <div class="nd-sum" id="gpSum"></div><div class="nd-body gp-body" id="gpBody"></div></div></div>
  <div class="loading-toast" id="loadingToast"><span class="loading-toast-spinner"></span>Loading data&hellip;</div>
</div>
<script>
(function () {
"use strict";
var BASE = document.body.dataset.base;
var KM = 1.609344, PAGE_GROUPS = 50, PAGE_ORDERS = 100;

// ---- columns (every one works on an aggregate of orders, so group rows, driver rows and single orders share them) ----
var COLS = [
  { key: 'orders',   label: function () { return 'Orders'; }, cat: 'Volume',  hide: false, val: function (g) { return g.orders; }, fmt: 'int' },
  { key: 'miles',    label: function () { return st.unit === 'km' ? 'Km' : 'Miles'; }, cat: 'Volume', hide: false, val: function (g) { return st.unit === 'km' ? g.miles * KM : g.miles; }, fmt: 'int' },
  { key: 'wt',       label: function () { return 'Weight (MT)'; }, cat: 'Volume', hide: true, val: function (g) { return g.wt; }, fmt: 'dec1' },
  { key: 'ontime',   label: function () { return 'On Time or Early %'; }, good: 1, cat: 'Deliveries', hide: false, val: function (g) { return g.s.appt ? g.s.ont / g.s.appt * 100 : null; }, fmt: 'pct' },
  { key: 'c_early', label: function () { return 'Early %'; }, cat: 'Deliveries', hide: false, val: function (g) { return g.s.appt ? g.s.c.early / g.s.appt * 100 : null; }, fmt: 'pct' },
  { key: 'c_win', label: function () { return 'Within Window %'; }, good: 1, cat: 'Deliveries', hide: false, val: function (g) { return g.s.appt ? g.s.c.win / g.s.appt * 100 : null; }, fmt: 'pct' },
  { key: 'late_sel', label: function () { return lateLabel(); }, good: -1, cat: 'Deliveries', hide: false, val: function (g) { return g.s.appt ? lateCount(g.s) / g.s.appt * 100 : null; }, fmt: 'pct' },
  { key: 'c_l15', label: function () { return 'Late 1-15 Min %'; }, good: -1, cat: 'Deliveries', hide: false, val: function (g) { return g.s.appt ? g.s.c.l15 / g.s.appt * 100 : null; }, fmt: 'pct' },
  { key: 'c_l30', label: function () { return 'Late 16-30 Min %'; }, good: -1, cat: 'Deliveries', hide: false, val: function (g) { return g.s.appt ? g.s.c.l30 / g.s.appt * 100 : null; }, fmt: 'pct' },
  { key: 'c_l60', label: function () { return 'Late 31-60 Min %'; }, good: -1, cat: 'Deliveries', hide: false, val: function (g) { return g.s.appt ? g.s.c.l60 / g.s.appt * 100 : null; }, fmt: 'pct' },
  { key: 'c_lmore', label: function () { return 'Late Over 60 Min %'; }, good: -1, cat: 'Deliveries', hide: false, val: function (g) { return g.s.appt ? g.s.c.lmore / g.s.appt * 100 : null; }, fmt: 'pct' },
  { key: 'onsite',   label: function () { return 'Avg Min On Site'; }, cat: 'Deliveries', hide: false, val: function (g) { return g.s.siteN ? g.s.site / g.s.siteN : null; }, fmt: 'int' },
  { key: 'stops',    label: function () { return 'Deliveries'; }, cat: 'Deliveries', hide: true, val: function (g) { return g.s.n; }, fmt: 'int' },
  { key: 'appts',    label: function () { return 'Deliveries With Appt'; }, cat: 'Deliveries', hide: true, val: function (g) { return g.s.appt; }, fmt: 'int' },
  { key: 'latestops', label: function () { return 'Late Deliveries'; }, cat: 'Deliveries', hide: true, val: function (g) { return g.s.appt - g.s.ont; }, fmt: 'int' },
  { key: 'avgearly', label: function () { return 'Avg Min Early'; }, cat: 'Deliveries', hide: false, val: function (g) { return g.s.earlyN ? g.s.earlyMin / g.s.earlyN : null; }, fmt: 'int' },
  { key: 'gpssite', label: function () { return 'Avg GPS Min On Site'; }, cat: 'GPS', hide: false, val: function (g) { return g.s.gsN ? g.s.gs / g.s.gsN : null; }, fmt: 'int' },
  { key: 'avgyard', label: function () { return 'Avg Yard Min Before Arrival'; }, cat: 'GPS', hide: false, val: function (g) { return g.s.ybN ? g.s.yb / g.s.ybN : null; }, fmt: 'int' },
  { key: 'avgwait', label: function () { return 'Avg Wait Min Before Window'; }, cat: 'GPS', hide: false, val: function (g) { return g.s.wbN ? g.s.wb / g.s.wbN : null; }, fmt: 'int' },
  { key: 'lc_pick', label: function () { return 'Late: Left Pickup Late %'; }, cat: 'GPS', hide: false, good: -1, val: function (g) { return g.s.lcN ? g.s.lcPick / g.s.lcN * 100 : null; }, fmt: 'pct' },
  { key: 'lc_stops', label: function () { return 'Late: Stops En Route %'; }, cat: 'GPS', hide: false, good: -1, val: function (g) { return g.s.lcN ? g.s.lcStops / g.s.lcN * 100 : null; }, fmt: 'pct' },
  { key: 'gpsmmn', label: function () { return 'GPS Mismatches'; }, cat: 'GPS', hide: false, good: -1, val: function (g) { return g.s.gpsN ? g.s.gpsBad : null; }, fmt: 'int' },
  { key: 'gpsmm', label: function () { return 'GPS Mismatch %'; }, cat: 'GPS', hide: false, good: -1, val: function (g) { return g.s.gpsN ? g.s.gpsBad / g.s.gpsN * 100 : null; }, fmt: 'pct' },
  { key: 'avglate',  label: function () { return 'Avg Min Late'; }, cat: 'Deliveries', hide: false, val: function (g) { var l = g.s.appt - g.s.ont; return l > 0 ? g.s.lateMin / l : null; }, fmt: 'int' }
];
var LATE_KEYS = ['l15', 'l30', 'l60', 'lmore'], LATE_NAME = { l15: '1-15', l30: '16-30', l60: '31-60', lmore: 'over 60' }, lateSel = { l15: true, l30: true, l60: true, lmore: true };
function lateCount(s){ return LATE_KEYS.reduce(function (n, k) { return n + (lateSel[k] ? s.c[k] : 0); }, 0); }
function lateLabel(){ var ks = LATE_KEYS.filter(function (k) { return lateSel[k]; }); return ks.length === LATE_KEYS.length ? 'Late %' : 'Late % (' + (ks.length ? ks.map(function (k) { return LATE_NAME[k]; }).join(', ') : 'none') + ')'; }
var hidden = {}; COLS.forEach(function (c) { if (c.hide) hidden[c.key] = true; });

var st = { term: 'ALL', start: null, end: null, preset: '', ptype: 'month', driver: 'ALL', cust: 'ALL', site: 'ALL', dtype: 'ALL', result: {}, cmp: 'none', rankBy: 'ontime', rankMin: 10, search: '', unit: 'mi', noDriver: 'show', group: 'driver', sort: 'rank', dir: 'asc', page: 1 };
var TERM = {}, TERMN = {}, ORDERS = null, BYNUM = {}, TM = {}, FUEL = {}, fuelStatus = 'idle', fuelRange = '', ordersErr = null, STOPS = [], stopsStatus = 'idle', stopsRange = '', GPSM = {}, gpsStatus = 'idle', gpsOn = true, gpsTol = 5, gpsMm = false;
var view = { groups: [], flat: [], all: [], stops: [], nodrv: [] }, expanded = {};

function $(id){ return document.getElementById(id); }
function esc(v){ return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
function num(v){ var n = Number(v); return isFinite(n) ? n : 0; }
function fmt(v, f){
  if (v == null) return '—';
  if (f === 'int') return Math.round(v).toLocaleString();
  if (f === 'pct') return v.toFixed(1) + '%';
  if (f === 'dec1') return v.toLocaleString(undefined, { minimumFractionDigits: 1, maximumFractionDigits: 1 });
  if (f === 'money2') return (v < 0 ? '-' : '') + '$' + Math.abs(v).toFixed(2);
  return (v < 0 ? '-' : '') + '$' + Math.round(Math.abs(v)).toLocaleString();
}
function pad(n){ return String(n).padStart(2, '0'); }
function iso(d){ return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
function monthLabel(m){ var n = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec']; return n[Number(m.slice(5, 7)) - 1] + ' ' + m.slice(0, 4); }
// Period choices, same idea as Executive Summary: year to date, quarters, months, plus a custom range (the date boxes).
function lastMonthKey(){ var t = new Date(); return iso(new Date(t.getFullYear(), t.getMonth() - 1, 1)).slice(0, 7); }
function presetRange(p){
  var t = new Date(), today = iso(t), r;
  if (p === 'ytd') { var lm = lastMonthKey(), y = Number(lm.slice(0, 4)); return [y + '-01-01', iso(new Date(y, Number(lm.slice(5, 7)), 0))]; }
  if (p.slice(0, 2) === 'Q:') { var qy = Number(p.slice(2, 6)), qn = Number(p.slice(8)); r = [iso(new Date(qy, (qn - 1) * 3, 1)), iso(new Date(qy, qn * 3, 0))]; }
  else if (p.slice(0, 2) === 'Y:') { var yy = Number(p.slice(2, 6)); r = [yy + '-01-01', yy + '-12-31']; }
  else if (p.slice(0, 2) === 'M:') { var my = Number(p.slice(2, 6)), mm = Number(p.slice(7, 9)); r = [iso(new Date(my, mm - 1, 1)), iso(new Date(my, mm, 0))]; }
  else return [st.start, st.end];
  if (r[1] > today) r[1] = today;
  return r;
}
function lastDay(y, m){ return new Date(y, m + 1, 0).getDate(); }
function shiftMonths(d, n, isEnd){
  var y = Number(d.slice(0, 4)), m = Number(d.slice(5, 7)) - 1, day = Number(d.slice(8, 10)), wasLast = day === lastDay(y, m);
  var t = new Date(y, m + n, 1), ny = t.getFullYear(), nm = t.getMonth(), ld = lastDay(ny, nm);
  return iso(new Date(ny, nm, (isEnd && wasLast) ? ld : Math.min(day, ld)));
}
function cmpRange(){
  if (st.cmp === 'none' || !st.start || !st.end) return null;
  var n = st.cmp === 'yoy' ? -12 : (st.preset.slice(0, 2) === 'M:' ? -1 : st.preset.slice(0, 2) === 'Q:' ? -3 : 0);
  if (n) return [shiftMonths(st.start, n, false), shiftMonths(st.end, n, true)];
  var a = new Date(st.start + 'T00:00:00'), b = new Date(st.end + 'T00:00:00'), days = Math.round((b - a) / 86400000) + 1;
  var e2 = new Date(a.getTime() - 86400000), s2 = new Date(e2.getTime() - (days - 1) * 86400000);
  return [iso(s2), iso(e2)];
}
var MONTH_ABBR = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
function yearList(){
  var cy = new Date().getFullYear(), min = cy - 1;
  if (ORDERS && ORDERS.length) { var m = ORDERS.reduce(function (a, o) { return o.date < a ? o.date : a; }, ORDERS[0].date); min = Math.min(Number(m.slice(0, 4)) || cy, cy); }
  var out = []; for (var y = cy; y >= min; y--) out.push(y); return out;
}
// Picks inside one year: a full year entry, then the months or quarters that have started.
function periodOptions(pt, year){
  var t = new Date(), cy = t.getFullYear(), cm = t.getMonth(), out = [];
  if (pt === 'month') { out.push(['Y:' + year, 'Full year']); for (var m = 0; m < 12; m++) { if (year === cy && m > cm) break; out.push(['M:' + year + '-' + pad(m + 1), MONTH_ABBR[m] + (year === cy && m === cm ? ' (to date)' : '')]); } }
  else if (pt === 'quarter') { for (var q = 1; q <= 4; q++) { if (year === cy && (q - 1) * 3 > cm) break; out.push(['Q:' + year + '-Q' + q, 'Q' + q + (year === cy && Math.floor(cm / 3) + 1 === q ? ' (to date)' : '')]); } }
  return out;
}
function yearOf(p){ return Number(p.slice(2, 6)); }
// Show the pickers that match the period type (Month / Quarter / Year to Date / Custom).
function syncPeriodUI(pt, value){
  st.ptype = pt;
  Array.prototype.forEach.call($('ptypeSeg').children, function (b) { b.classList.toggle('active', b.dataset.pt === pt); });
  var row = $('periodRow'), on = (pt === 'month' || pt === 'quarter');
  row.style.display = on ? 'flex' : 'none';
  if (!on) return;
  var yrs = yearList(), y = value ? yearOf(value) : yrs[0];
  $('yearSelect').innerHTML = yrs.map(function (v) { return '<option value="' + v + '">' + v + '</option>'; }).join(''); $('yearSelect').value = String(y);
  var list = periodOptions(pt, y);
  $('periodSelect').innerHTML = list.map(function (o) { return '<option value="' + o[0] + '">' + esc(o[1]) + '</option>'; }).join('');
  $('periodSelect').value = value || list[list.length - 1][0];
  var all = allPeriods(pt), i = all.indexOf($('periodSelect').value);
  $('periodPrev').disabled = i <= 0; $('periodNext').disabled = i < 0 || i >= all.length - 1;
}
// Every month (or quarter) in order, oldest first, for the arrows.
function allPeriods(pt){
  var out = []; yearList().slice().reverse().forEach(function (y) { periodOptions(pt, y).forEach(function (o) { if (o[0].charAt(0) !== 'Y') out.push(o[0]); }); }); return out;
}
function defaultFor(pt){
  if (pt === 'month') return 'M:' + lastMonthKey();
  if (pt === 'quarter') { var lm = lastMonthKey(); return 'Q:' + lm.slice(0, 4) + '-Q' + (Math.floor((Number(lm.slice(5, 7)) - 1) / 3) + 1); }
  return pt === 'ytd' ? 'ytd' : '';
}

// ---- data ----
function normTractor(t){ return String(t == null ? '' : t).trim().replace(/(\d)T$/i, '$1'); }
function loadTerms(){
  return fetch('api/terminals.php', { credentials: 'same-origin' }).then(function (res) { return res.ok ? res.json() : { ok: false }; })
    .then(function (j) { TERM = (j && j.ok && j.t) ? j.t : {}; TERMN = (j && j.ok && j.n) ? j.n : {}; }).catch(function () { TERM = {}; TERMN = {}; })
    .then(function () {
      var nn = function (v) { return String(v || '').toLowerCase().replace(/[^a-z0-9 ]/g, '').replace(/\s+/g, ' ').trim(); };
      (ORDERS || []).forEach(function (o) { o.term = TERM[o.drvKey] || TERM[o.ddrvId] || TERMN[nn(o.drv)] || ''; });
    });
}
function loadOrders(){
  return fetch(BASE + '/customer-summary/api/rows.php', { credentials: 'same-origin' }).then(function (res) {
    if (!res.ok) { var e = new Error('x'); e.status = res.status; throw e; }
    return res.json();
  }).then(function (rows) {
    ORDERS = (rows || []).map(function (r) {
      var date = String(r['Delivery Date Only'] || '').slice(0, 10);
      var id = String(r['Delivery DriverID'] || '').trim(), nm = String(r['Delivery DriverName'] || '').trim();
      var o = { date: date, month: date.slice(0, 7), order: String(r['Order Number'] || '').trim(), cust: String(r['Bill To'] || '').trim(), custId: String(r['Consignee ID'] || '').trim(), city: String(r['Consignee City'] || '').trim(), site: String(r['Consignee'] || '').trim(),
        dtype: String(r['Delivery Drv_Type'] || '').trim() || '(Not set)', drvKey: id || nm, drv: nm || id || '(No driver)', tractor: normTractor(r['Delivery Tractor']), ptractor: normTractor(r['Pickup Tractor']), pdrv: String(r['Pickup DriverID'] || '').trim(), ddrvId: String(r['Delivery DriverID'] || '').trim(),
        miles: num(r['Billed Miles']), wt: num(r['Total Weight']), rev: num(r['Line Haul Revenue']), acc: num(r['Accessorials']), fsc: num(r['Fuel Surcharge']), fuel: null };
      return o;
    }).filter(function (o) { return o.date; });
    TM = {}; BYNUM = {};
    ORDERS.forEach(function (o) { if (o.order) BYNUM[o.order] = o; });
    ORDERS.forEach(function (o) { if (!o.tractor) return; var k = o.tractor + '|' + o.month, t = TM[k] || (TM[k] = { miles: 0, n: 0 }); t.miles += o.miles; t.n++; });
  });
}
function loadFuel(){
  var s = st.start, e = st.end; if (!s || !e) return Promise.resolve();
  var a = s.slice(0, 7) + '-01', ed = new Date(Number(e.slice(0, 4)), Number(e.slice(5, 7)), 0), b = iso(ed), key = a + '|' + b;
  if (key === fuelRange && fuelStatus === 'ok') return Promise.resolve();
  return fetch('api/fuelcost.php?start=' + a + '&end=' + b, { credentials: 'same-origin' }).then(function (res) {
    if (!res.ok) { var er = new Error('x'); er.status = res.status; throw er; }
    return res.json();
  }).then(function (j) {
    if (!j.ok) throw new Error(j.error || 'x');
    FUEL = {}; (j.rows || []).forEach(function (r) { if (r.cost != null) FUEL[normTractor(r.unit) + '|' + r.month] = (FUEL[normTractor(r.unit) + '|' + r.month] || 0) + r.cost; });
    fuelStatus = 'ok'; fuelRange = key;
  }).catch(function (e) { fuelStatus = (e && (e.status === 401 || e.status === 403)) ? 'noaccess' : 'error'; FUEL = {}; fuelRange = ''; });
}
function loadStops(){
  var cr = cmpRange(), s0 = cr && cr[0] < st.start ? cr[0] : st.start, e0 = cr && cr[1] > st.end ? cr[1] : st.end;
  var key = s0 + '|' + e0; if (key === stopsRange && stopsStatus === 'ok') return Promise.resolve();
  return fetch('api/stops.php?start=' + s0 + '&end=' + e0, { credentials: 'same-origin' }).then(function (res) {
    if (!res.ok) { var er = new Error('x'); er.status = res.status; throw er; }
    return res.json();
  }).then(function (j) {
    if (!j.ok) throw new Error(j.error || 'x');
    STOPS = []; (j.stops || []).forEach(function (x) {
      var o = BYNUM[x.o]; if (!o) return;
      STOPS.push({ o: o, l: x.l, n: x.n, s: x.s, a: x.a, ae: x.ae, al: x.al, ar: x.ar, dp: x.dp, key: o.drvKey, drv: o.drv, dtype: o.dtype });
    });
    stopsStatus = 'ok'; stopsRange = key;
    return fetch('api/gps.php?start=' + s0 + '&end=' + e0, { credentials: 'same-origin' }).then(function (res) { return res.ok ? res.json() : { ok: false }; }).then(function (g) {
      GPSM = {}; gpsStatus = g && g.ok ? 'ok' : 'error';
      if (g && g.ok) (g.gps || []).forEach(function (r) { GPSM[r.o + '|' + r.ar] = r; });
      STOPS.forEach(function (x) { x.g = GPSM[x.o.order + '|' + x.ar] || null; });
    }).catch(function () { gpsStatus = 'error'; GPSM = {}; });
  }).catch(function (e) { stopsStatus = (e && (e.status === 401 || e.status === 403)) ? 'noaccess' : 'error'; STOPS = []; stopsRange = ''; });
}
function allocateFuel(list){
  list.forEach(function (o) {
    o.fuel = null; if (!o.tractor) return;
    var k = o.tractor + '|' + o.month, c = FUEL[k], t = TM[k]; if (c == null || !t) return;
    o.fuel = c * (t.miles > 0 ? o.miles / t.miles : 1 / t.n);
  });
}

// ---- aggregation ----
// Delivery result by minutes late (arrival minus the latest appointment time): early = arrived more than EARLY_MIN minutes before the window opened.
var EARLY_MIN = 15;
function minsBetween(a, b){ var f = function (v) { return Date.UTC(+v.slice(0, 4), +v.slice(5, 7) - 1, +v.slice(8, 10), +v.slice(11, 13), +v.slice(14, 16)); }; return (f(b) - f(a)) / 60000; }
var CAT_LABEL = { early: 'Early', win: 'Within window', l15: 'Late 1-15', l30: 'Late 16-30', l60: 'Late 31-60', lmore: 'Late over 60' };
function resultOk(x){
  var r = st.result; if (!Object.keys(r).length) return true;
  return !!r[catOf(x) || 'none'];
}
function catOf(x){
  if (!x.a || x.l == null) return null;
  if (x.l <= 0) return (x.ae && x.ar && minsBetween(x.ar, x.ae) > EARLY_MIN) ? 'early' : 'win';
  return x.l <= 15 ? 'l15' : x.l <= 30 ? 'l30' : x.l <= 60 ? 'l60' : 'lmore';
}
// Compare the GPS arrival / departure with the entered ones. d = GPS minus entered (negative = the GPS says earlier).
function gpsCheck(x){
  var g = x.g;
  if (!g || g.mt === 'none' || !g.ga || !x.ar) return { st: 'nogps' };
  var da = Math.round(minsBetween(x.ar, g.ga)), dd = (g.gd && x.dp) ? Math.round(minsBetween(x.dp, g.gd)) : null;
  var bad = Math.abs(da) > gpsTol || (dd != null && Math.abs(dd) > gpsTol);
  return { st: bad ? 'bad' : 'ok', da: da, dd: dd };
}
function stopAgg(stops){
  var a = { n: 0, appt: 0, ont: 0, lateMin: 0, earlyMin: 0, earlyN: 0, site: 0, siteN: 0, gs: 0, gsN: 0, wb: 0, wbN: 0, yb: 0, ybN: 0, gpsN: 0, gpsBad: 0, lcN: 0, lcPick: 0, lcStops: 0, lcGps: 0, c: { early: 0, win: 0, l15: 0, l30: 0, l60: 0, lmore: 0 } };
  (stops || []).forEach(function (x) {
    a.n++;
    if (x.s != null) { a.site += x.s; a.siteN++; }
    var gc = gpsCheck(x); if (gc.st !== 'nogps') { a.gpsN++; if (gc.st === 'bad') a.gpsBad++; }
    if (x.g) {
      if (x.g.gs != null) { a.gs += x.g.gs; a.gsN++; }
      if (x.g.wb != null) { a.wb += x.g.wb; a.wbN++; }
      if (x.g.yb != null) { a.yb += x.g.yb; a.ybN++; }
      if (x.g.lc && x.g.lc !== 'No GPS / pickup data') { a.lcN++; if (x.g.lc === 'Left pickup too late') a.lcPick++; else if (x.g.lc === 'Stops en route') a.lcStops++; else if (x.g.lc === 'GPS on time (entered late)') a.lcGps++; }
    }
    var k = catOf(x);
    if (k) {
      var em = (x.ae && x.ar) ? minsBetween(x.ar, x.ae) : 0; if (em > 0) { a.earlyMin += em; a.earlyN++; }
      a.appt++; a.c[k]++;
      if (k === 'early' || k === 'win') a.ont++; else a.lateMin += x.l;
    }
  });
  return a;
}
function bucket(list, keyFn){ var m = {}; list.forEach(function (x) { var k = keyFn(x); (m[k] || (m[k] = [])).push(x); }); return m; }
function agg(list, stops){
  var g = { orders: list.length, miles: 0, wt: 0, rev: 0, acc: 0, fsc: 0, fuel: 0, fuelN: 0, s: stopAgg(stops) };
  list.forEach(function (o) { g.miles += o.miles; g.wt += o.wt; g.rev += o.rev; g.acc += o.acc; g.fsc += o.fsc; if (o.fuel != null) { g.fuel += o.fuel; g.fuelN++; } });
  return g;
}
function groupBy(list, keyFn, labelFn, stopsByKey){
  var m = {}, order = [];
  list.forEach(function (o) { var k = keyFn(o); if (!m[k]) { m[k] = { key: k, label: labelFn(o), items: [] }; order.push(k); } m[k].items.push(o); });
  return order.map(function (k) { var g = m[k]; g.stops = (stopsByKey && stopsByKey[k]) || []; g.a = agg(g.items, g.stops); return g; });
}
var RES_RANK = { early: 0, win: 1, l15: 2, l30: 3, l60: 4, lmore: 5 };
function stopSortVal(row, key){
  var L = (row.st || []).slice().sort(function (a, b) { return (a.ar || '') < (b.ar || '') ? -1 : 1; }), x = L[0];
  if (!x) return key === 'appt' || key === 'arr' || key === 'dep' || key === 'gparr' || key === 'gpdep' || key === 'gnear' || key === 'pick' || key === 'cause' || key === 'pre' ? '' : -Infinity;
  if (key === 'appt') return x.ae || '';
  if (key === 'gparr') return (x.g && x.g.ga) || '';
  if (key === 'gpdep') return (x.g && x.g.gd) || '';
  if (key === 'gnear') return (x.g && x.g.gn2) || '';
  if (key === 'arr') return x.ar || '';
  if (key === 'dep') return x.dp || '';
  if (key === 'early') { var e = (x.ae && x.ar) ? minsBetween(x.ar, x.ae) : 0; return e > 0 ? e : -Infinity; }
  if (key === 'late') return x.l != null && x.l > 0 ? x.l : -Infinity;
  if (key === 'gearly') { var ge = gpsEarly(x); return ge != null && ge > 0 ? ge : -Infinity; }
  if (key === 'glate') { var gl = gpsLate(x); return gl != null && gl > 0 ? gl : -Infinity; }
  if (key === 'site') return x.s == null ? -Infinity : x.s;
  if (key === 'gcheck') { var c0 = gpsCheck(x); return c0.st === 'bad' ? 0 : c0.st === 'ok' ? 1 : 2; }
  if (key === 'garr' || key === 'gdep') { var c1 = gpsCheck(x), v1 = key === 'garr' ? c1.da : c1.dd; return v1 == null ? -Infinity : Math.abs(v1); }
  var g = x.g || {};
  if (key === 'pick') return g.pd || '';
  if (key === 'cause') return g.lc || '';
  if (key === 'pre') return g.pp || '';
  if (key === 'transit' || key === 'gsite' || key === 'yard' || key === 'wait' || key === 'drive' || key === 'estop') { var m = { transit: 'tm', gsite: 'gs', yard: 'yb', wait: 'wb', drive: 'dm', estop: 'em' }[key]; return g[m] == null ? -Infinity : g[m]; }
  if (key === 'result') { var k = catOf(x); return k ? RES_RANK[k] : 99; }
  return '';
}
var STOP_KEYS = { gcheck: 1, gparr: 1, gpdep: 1, gnear: 1, glate: 1, gearly: 1, garr: 1, gdep: 1, pick: 1, transit: 1, gsite: 1, yard: 1, wait: 1, pre: 1, drive: 1, estop: 1, cause: 1, appt: 1, arr: 1, dep: 1, early: 1, late: 1, result: 1, site: 1 };
function sortLeaf(rows, mode){
  var s = leafSort[mode], d = s.dir === 'asc' ? 1 : -1, key = s.key;
  var vals = rows.map(function (r) {
    var v;
    if (key === 'label') v = String(r.label).toLowerCase();
    else if (STOP_KEYS[key]) v = stopSortVal(r, key);
    else if (key === 'date' || key === 'order' || key === 'tractor' || key === 'drv' || key === 'custId' || key === 'city') v = String(r.o[key] || '').toLowerCase();
    else { var c = COLS.filter(function (x) { return x.key === key; })[0]; v = c ? c.val(r.a) : null; if (v == null) v = -Infinity; }
    return { r: r, v: v };
  });
  vals.sort(function (a, b) { return a.v < b.v ? -d : a.v > b.v ? d : 0; });
  return vals.map(function (x) { return x.r; });
}
function rankMetric(a){
  var s = a.s; if (!s.appt) return null;
  if (st.rankBy === 'ontime') return s.ont / s.appt * 100;
  if (st.rankBy === 'late') return lateCount(s) / s.appt * 100;
  var l = s.appt - s.ont; return l > 0 ? s.lateMin / l : 0;
}
function assignRanks(groups){
  groups.forEach(function (g) { g.rank = null; g.rankOf = 0; });
  if (st.rankBy === 'off') return;
  var hi = st.rankBy === 'ontime', min = Math.max(1, Number(st.rankMin) || 1);
  var el = groups.filter(function (g) { return g.key !== '(none)' && g.a.s.appt >= min && rankMetric(g.a) != null; });
  el.sort(function (a, b) { var x = rankMetric(a.a), y = rankMetric(b.a); return hi ? y - x : x - y; });
  el.forEach(function (g, i) { g.rank = (i && Math.abs(rankMetric(g.a) - rankMetric(el[i - 1].a)) < 1e-9) ? el[i - 1].rank : i + 1; g.rankOf = el.length; });
}
function rankName(){ return st.rankBy === 'ontime' ? 'On Time or Early %' : st.rankBy === 'late' ? 'Late %' : 'Avg Min Late'; }
function isRankGroup(){ return st.group === 'driver' || st.group === 'cust' || st.group === 'site' || st.group === 'dc'; }   // groups that can be ranked
function rankOn(){ return isRankGroup() && st.rankBy !== 'off'; }
// By Customer = Bill To; By Delivery Site = the consignee (its ID, else its name)
function siteKey(o){ return o.custId || o.site || '(none)'; }
function siteLabel(o){ return (o.site || o.custId || '(No site)') + (o.city ? ', ' + o.city : ''); }
function siteKey(o){ return o.custId || o.site || '(none)'; }
function dcKey(o){ return (o.drvKey || '(none)') + '|' + siteKey(o); }   // one group per driver and receiving site
function dcLabel(o){ return (o.drv || '(No driver)') + '  \u203A  ' + (o.site || o.custId || '(No site)') + (o.city ? ', ' + o.city : ''); }
function custKey(o){ return st.group === 'site' ? (o.custId || o.site || '(none)') : (o.cust || '(none)'); }
function custLabel(o){ return st.group === 'site' ? ((o.site || o.custId || '(No site)') + (o.city ? ', ' + o.city : '')) : (o.cust || '(No customer)'); }
function sortVal(row, key){
  if (key === 'rank') return row.rank == null ? Infinity : row.rank;
  if (STOP_KEYS[key]) return stopSortVal(row, key);
  if (key === 'label') return String(row.label).toLowerCase();
  if (key === 'sortkey') return row.sortkey;
  if (key === 'date' || key === 'order' || key === 'cust' || key === 'drv' || key === 'tractor' || key === 'custId' || key === 'city') return String(row.o[key]).toLowerCase();
  var c = COLS.filter(function (x) { return x.key === key; })[0];
  var v = c ? c.val(row.a) : null; return v == null ? -Infinity : v;
}
function sortRows(rows){
  var d = st.dir === 'asc' ? 1 : -1;
  return rows.slice().sort(function (a, b) { var x = sortVal(a, st.sort), y = sortVal(b, st.sort); return x < y ? -d : x > y ? d : 0; });
}

// ---- compute the view for the current filters ----
function recompute(){
  var inRange = ORDERS.filter(function (o) { return o.date >= st.start && o.date <= st.end; });
  view.nodrv = inRange.filter(function (o) { return !o.drvKey; }); $('noDrvCount').textContent = view.nodrv.length.toLocaleString(); $('noDriverGroup').style.display = view.nodrv.length ? '' : 'none';
  // dropdowns list what is in the date range
  fillSelect($('driverSelect'), 'Driver: All', uniq(inRange, function (o) { return o.drvKey || '(none)'; }, function (o) { return o.drv; }), st.driver);
  fillSelect($('custSelect'), 'Customer: All', uniq(inRange, function (o) { return o.cust || '(none)'; }, function (o) { return o.cust || '(No customer)'; }), st.cust);
  fillSelect($('siteSelect'), 'Delivery Customer: All', uniq(inRange, siteKey, siteLabel), st.site);
  fillSelect($('termSelect'), 'Home Terminal: All', uniq(inRange, function (o) { return o.term; }, function (o) { return o.term; }), st.term);
  fillSelect($('typeSelect'), 'Driver Type: All', uniq(inRange, function (o) { return o.dtype; }, function (o) { return o.dtype; }), st.dtype);
  var q = st.search.trim().toLowerCase();
  function pick(from, to){
    var l = ORDERS.filter(function (o) {
      if (o.date < from || o.date > to) return false;
      if (st.driver !== 'ALL' && (o.drvKey || '(none)') !== st.driver) return false;
      if (st.dtype !== 'ALL' && o.dtype !== st.dtype) return false;
      if (st.term !== 'ALL' && o.term !== st.term) return false;
      if (st.cust !== 'ALL' && (o.cust || '(none)') !== st.cust) return false;
      if (st.site !== 'ALL' && siteKey(o) !== st.site) return false;
      if (q && (o.drv + ' ' + o.cust + ' ' + o.site + ' ' + o.city).toLowerCase().indexOf(q) < 0) return false;
      return true;
    });
    var sl = STOPS.filter(function (x) {
      var o = x.o; if (o.date < from || o.date > to) return false;
      if (st.driver !== 'ALL' && (x.key || '(none)') !== st.driver) return false;
      if (st.dtype !== 'ALL' && x.dtype !== st.dtype) return false;
      if (st.term !== 'ALL' && x.o.term !== st.term) return false;
      if (st.cust !== 'ALL' && (x.o.cust || '(none)') !== st.cust) return false;
      if (st.site !== 'ALL' && siteKey(x.o) !== st.site) return false;
      if (q && (x.drv + ' ' + x.o.cust + ' ' + x.o.site + ' ' + x.o.city).toLowerCase().indexOf(q) < 0) return false;
      if (!resultOk(x)) return false;
      if (gpsMm && gpsCheck(x).st !== 'bad') return false;
      return true;
    });
    if (Object.keys(st.result).length || gpsMm) { var keep = {}; sl.forEach(function (x) { keep[x.o.order] = 1; }); l = l.filter(function (o) { return keep[o.order]; }); }
    return { list: l, stops: sl };
  }
  var cur = pick(st.start, st.end), list = cur.list, stopList = cur.stops;
  var cr = cmpRange(); view.cmpTotal = null; view.cmpMap = null;
  if (cr) {
    var cp = pick(cr[0], cr[1]);
    view.cmpTotal = agg(cp.list, cp.stops);
    if (st.group === 'driver') { view.cmpMap = {}; groupBy(cp.list, function (o) { return o.drvKey || '(none)'; }, function (o) { return o.drv; }, bucket(cp.stops, function (x) { return x.key || '(none)'; })).forEach(function (g) { view.cmpMap[g.key] = g.a; }); }
    else if (st.group === 'dc') { view.cmpMap = {}; groupBy(cp.list, dcKey, dcLabel, bucket(cp.stops, function (x) { return (x.key || '(none)') + '|' + siteKey(x.o); })).forEach(function (g) { view.cmpMap[g.key] = g.a; }); }
    else if (st.group === 'cust' || st.group === 'site') { view.cmpMap = {}; groupBy(cp.list, custKey, custLabel, bucket(cp.stops, function (x) { return custKey(x.o); })).forEach(function (g) { view.cmpMap[g.key] = g.a; }); }
  }
  $('cmpLbl').textContent = cr ? 'vs ' + cr[0] + ' to ' + cr[1] : '';
  view.stops = stopList; view.stopsByOrder = bucket(stopList, function (x) { return x.o.order; });
  view.stopsByDriver = bucket(stopList, function (x) { return x.key || '(none)'; });
  view.stopsByMonth = bucket(stopList, function (x) { return x.o.month; });
  view.all = list;
  view.total = agg(list, stopList);
  view.drivers = new Set(list.filter(function (o) { return o.drvKey; }).map(function (o) { return o.drvKey; })).size;
  if (st.group === 'driver') {
    view.groups = groupBy(list, function (o) { return o.drvKey || '(none)'; }, function (o) { return o.drv; }, view.stopsByDriver);
    assignRanks(view.groups);
  } else if (st.group === 'dc') {
    view.groups = groupBy(list, dcKey, dcLabel, bucket(stopList, function (x) { return (x.key || '(none)') + '|' + siteKey(x.o); }));
    assignRanks(view.groups);
  } else if (st.group === 'cust' || st.group === 'site') {
    view.groups = groupBy(list, custKey, custLabel, bucket(stopList, function (x) { return custKey(x.o); }));
    assignRanks(view.groups);
  } else if (st.group === 'month') {
    view.groups = groupBy(list, function (o) { return o.month; }, function (o) { return monthLabel(o.month); }, view.stopsByMonth);
    view.groups.forEach(function (g) { g.sortkey = g.key; });
  } else {
    view.flat = list.map(function (o) { return { o: o, a: agg([o], view.stopsByOrder[o.order]), st: view.stopsByOrder[o.order], label: o.order }; });
  }
}
function uniq(list, keyFn, labelFn){
  var m = {}; list.forEach(function (o) { var k = keyFn(o); if (k && !m[k]) m[k] = labelFn(o); });
  return Object.keys(m).map(function (k) { return [k, m[k]]; }).sort(function (a, b) { return a[1].toLowerCase() < b[1].toLowerCase() ? -1 : 1; });
}
function fillSelect(sel, allLabel, items, cur){
  var html = '<option value="ALL">' + esc(allLabel) + '</option>' + items.map(function (p) { return '<option value="' + esc(p[0]) + '">' + esc(p[1]) + '</option>'; }).join('');
  sel.innerHTML = html;
  if (cur !== 'ALL' && !items.some(function (p) { return p[0] === cur; })) { if (sel.id === 'driverSelect') st.driver = 'ALL'; else if (sel.id === 'custSelect') st.cust = 'ALL'; else if (sel.id === 'siteSelect') st.site = 'ALL'; else if (sel.id === 'termSelect') st.term = 'ALL'; else st.dtype = 'ALL'; cur = 'ALL'; }
  sel.value = cur;
}

// ---- rendering ----
function visibleCols(){ return COLS.filter(function (c) { return !hidden[c.key]; }); }
// a single order has one delivery, so the percentage and average columns would only ever read 0 or 100; the stop columns say it directly
function orderCols(){ return visibleCols().filter(function (c) { return c.cat === 'Volume' && c.key !== 'orders'; }); }
function deltaHTML(v, w, f, good){
  if (v == null || w == null) return 'vs \u2014';
  if (!w && f !== 'pct') return 'vs ' + fmt(w, f);
  var txt, d = v - w, cls = 'nt';
  if (f === 'pct') { txt = Math.abs(d) < 0.05 ? 'no change' : (d > 0 ? '+' : '') + d.toFixed(1) + ' pts'; if (Math.abs(d) < 0.05) d = 0; }
  else if (w) { var p = d / Math.abs(w) * 100; if (Math.abs(p) < 0.5) { txt = 'no change'; d = 0; } else txt = (p > 0 ? '+' : '') + p.toFixed(0) + '%'; }
  else txt = '';
  if (good && Math.abs(d) > 1e-9) cls = (d * good > 0) ? 'up' : 'dn';
  return 'vs ' + fmt(w, f) + ' <span class="' + cls + '">' + (d > 0 ? '\u25B2' : d < 0 ? '\u25BC' : '') + ' ' + txt + '</span>';
}
function cell(c, a, b){
  var v = c.val(a), h = fmt(v, c.fmt);
  if (b) h += '<div class="cmpv">' + deltaHTML(v, c.val(b), c.fmt, c.good) + '</div>';
  return '<td>' + h + '</td>';
}
// ---- Editable column names (same idea as Broker Chargeback): hover a header and click the pencil; Enter saves, Esc cancels, empty restores the default.
var customNames = {}, namesServer = false, NAMES_KEY = 'utilization-driver-column-names', NAMES_URL = (document.body.getAttribute('data-base') || '') + '/utilization/driver/column-names-save.php';
(function () {
  var el = document.getElementById('colNamesData'), local = {};
  function clean(o){ var out = {}; if (o && typeof o === 'object') Object.keys(o).forEach(function (k) { if (typeof o[k] === 'string' && o[k].trim()) out[k] = o[k].trim().slice(0, 60); }); return out; }
  try { local = clean(JSON.parse(localStorage.getItem(NAMES_KEY) || '{}')); } catch (e) { local = {}; }
  var srv = {}; try { srv = clean(JSON.parse(el.getAttribute('data-names') || '{}')); } catch (e) { srv = {}; }
  namesServer = el && el.getAttribute('data-server') === '1';
  customNames = namesServer ? srv : local;
  if (namesServer && !Object.keys(srv).length && Object.keys(local).length) { customNames = local; setTimeout(saveNames, 0); }
})();
function colName(key, def){ return customNames[key] || def; }
function penHTML(key){ return '<span class="th-edit" data-ck="' + key + '" title="Rename this column">\u270E</span>'; }
function saveNames(){
  try { localStorage.setItem(NAMES_KEY, JSON.stringify(customNames)); } catch (e) { /* ignore */ }
  if (!namesServer) return;
  fetch(NAMES_URL, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ names: JSON.stringify(customNames) }).toString() })
    .then(function (r) { return r.text().then(function (t) { var d = null; try { d = JSON.parse(t); } catch (e) { /* not JSON */ } return { st: r.status, d: d, t: t }; }); })
    .then(function (x) { if (!x.d || !x.d.ok) alert('Could not save column names to your account (' + x.st + (x.d && x.d.error ? ': ' + x.d.error : ': ' + String(x.t).replace(/<[^>]*>/g, ' ').trim().slice(0, 150)) + ') - kept in this browser only.'); })
    .catch(function (e) { alert('Could not save column names to your account (' + e.message + ') - kept in this browser only.'); });
}
function startRename(th, key){
  var lab = th.querySelector('.th-label'); if (!lab || lab.querySelector('input')) return;
  var def = lab.textContent, input = document.createElement('input'), done = false;
  input.type = 'text'; input.className = 'th-edit-input'; input.value = lab.textContent; input.maxLength = 60;
  input.title = 'Enter to save, Esc to cancel, empty to restore the default name';
  function finish(save){
    if (done) return; done = true;
    if (save) { var v = input.value.trim(); if (!v || v === (th.getAttribute('data-def') || '')) delete customNames[key]; else customNames[key] = v; saveNames(); }
    render(); renderColumnsPanel();
  }
  input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); finish(true); } else if (e.key === 'Escape') { e.preventDefault(); finish(false); } });
  input.addEventListener('blur', function () { finish(true); });
  input.addEventListener('click', function (e) { e.stopPropagation(); });
  lab.textContent = ''; lab.appendChild(input); input.focus(); input.select();
}
document.addEventListener('click', function (e) {
  var pen = e.target.closest && e.target.closest('.th-edit');
  if (pen) { e.stopPropagation(); e.preventDefault(); startRename(pen.closest('th,.stat'), pen.getAttribute('data-ck')); return; }
  if (e.target.id === 'resetColNames') { customNames = {}; saveNames(); render(); renderColumnsPanel(); }
}, true);
function th(key, label, left){ var s = st.sort === key; return '<th data-sort="' + key + '" class="' + (left ? 'l ' : '') + (s ? 'sorted' + (st.dir === 'asc' ? ' asc' : '') : '') + '" data-def="' + esc(label) + '"><span class="th-label">' + esc(colName(key, label)) + '</span>' + penHTML(key) + '</th>'; }
function statVals(t){
  var m = st.unit === 'km' ? t.miles * KM : t.miles;
  return [[fmt(view.drivers, 'int'), null], [fmt(t.orders, 'int'), t.orders, 'int', 0], [fmt(m, 'int'), m, 'int', 0],
    [t.s.appt ? fmt(t.s.ont / t.s.appt * 100, 'pct') : '\u2014', t.s.appt ? t.s.ont / t.s.appt * 100 : null, 'pct', 1], [t.s.appt ? fmt(lateCount(t.s) / t.s.appt * 100, 'pct') : '\u2014', t.s.appt ? lateCount(t.s) / t.s.appt * 100 : null, 'pct', -1], [t.s.siteN ? fmt(t.s.site / t.s.siteN, 'int') : '\u2014', t.s.siteN ? t.s.site / t.s.siteN : null, 'int', 0]];
}
function renderStats(){
  var t = view.total, labels = ['Drivers', 'Orders', st.unit === 'km' ? 'Km' : 'Miles', 'On Time or Early %', lateLabel(), 'Avg Min On Site'];
  var cur = statVals(t), cmp = view.cmpTotal ? statVals(view.cmpTotal) : null;
  var stats = cur.map(function (x, i) { var h = x[0]; if (cmp && x[2]) h += '<div class="cmpv">' + deltaHTML(x[1], cmp[i][1], x[2], x[3]) + '</div>'; return [labels[i], h]; });
  var skeys = ['stat_drivers', 'stat_orders', 'stat_miles', 'stat_ontime', 'stat_late', 'stat_site'];
  $('statBar').innerHTML = stats.map(function (s, i) { return '<div class="stat" data-def="' + esc(s[0]) + '"><div class="k"><span class="th-label">' + esc(colName(skeys[i], s[0])) + '</span>' + penHTML(skeys[i]) + '</div><div class="v">' + s[1] + '</div></div>'; }).join('');
}
function renderHead(){
  var cols = st.group === 'orders' ? orderCols() : visibleCols(), h = '<tr>';
  if (st.group === 'orders') h += th('order', 'Order', true) + th('date', 'Date', true) + th('drv', 'Driver', true) + th('tractor', 'Tractor', true) + th('custId', 'Customer ID', true) + th('city', 'City', true) + stopHead(th);
  else h += th('label', st.group === 'month' ? 'Month' : st.group === 'cust' ? 'Customer (Bill To)' : st.group === 'site' ? 'Delivery Site' : st.group === 'dc' ? 'Driver \u203A Delivery Site' : 'Driver', true) + (rankOn() ? th('rank', 'Rank', false).replace('<th ', '<th title="Ranked by ' + esc(rankName()) + '; groups under the minimum deliveries are not ranked" ').replace('class="', 'class="rk ') : '');
  cols.forEach(function (c) { h += th(c.key, c.label(), false); });
  $('driverTableHead').innerHTML = h + '</tr>';
}
function tractorHTML(o){
  var sw = o.ptractor && o.tractor && o.ptractor !== o.tractor, dc = o.pdrv && o.ddrvId && o.pdrv !== o.ddrvId;
  if (!sw && !dc) return esc(o.tractor);
  var tip = 'Picked up with tractor ' + (o.ptractor || '?') + (o.pdrv ? ' / driver ' + o.pdrv : '') + ', delivered with ' + (o.tractor || '?') + (o.ddrvId ? ' / driver ' + o.ddrvId : '') + '. Click the order to compare the GPS.';
  return esc(o.tractor) + ' <span class="swapb" title="' + esc(tip) + '">' + (sw ? '\u21c4 swap' : '\u21c4 driver') + '</span>';
}
function dtShort(v){ return v ? v.slice(5, 16) : ''; }
function apptText(x){
  if (!x.a || !x.al) return 'No appt';
  if (!x.ae || x.ae === x.al) return dtShort(x.al);
  return x.ae.slice(0, 10) === x.al.slice(0, 10) ? dtShort(x.ae) + ' \u2013 ' + x.al.slice(11, 16) : dtShort(x.ae) + ' \u2013 ' + dtShort(x.al);
}
// Delivery time cells for an order: one line per completed delivery stop (a redelivery adds a line).
function stopCells(stops){
  var L = (stops || []).slice().sort(function (a, b) { return (a.ar || '') < (b.ar || '') ? -1 : 1; });
  if (!L.length) return stopCols().map(function (c) { return '<td' + (c[2] ? ' class="l"' : '') + '>\u2014</td>'; }).join('');
  var j = function (f) { return L.map(f).join('<br>'); };
  var cellStr = '<td class="l">' + j(function (x) { return esc(apptText(x)); }) + '</td><td class="l">' + j(function (x) { return esc(dtShort(x.ar) || '\u2014'); }) + '</td><td class="l">' + j(function (x) { return esc(dtShort(x.dp) || '\u2014'); }) + '</td>' +
    '<td>' + j(function (x) { var e = (x.ae && x.ar) ? minsBetween(x.ar, x.ae) : 0; return e > 0 ? e : '\u2014'; }) + '</td><td>' + j(function (x) { return x.l != null && x.l > 0 ? x.l : '\u2014'; }) + '</td><td>' + j(function (x) { var k = catOf(x); return k ? CAT_LABEL[k] : '\u2014'; }) + '</td><td>' + j(function (x) { return x.s == null ? '\u2014' : x.s; }) + '</td>' + (gpsOn ? gpsCells(L, j) : '');
  // put the cells in the column order of stopCols() (GPS Arrival / Departure sit beside the TMW ones)
  var parts = cellStr.split('</td>'); parts.pop(); parts = parts.map(function (t) { return t + '</td>'; });
  var byKey = {}, keys = STOP_COLS.map(function (c) { return c[0]; }).concat(gpsOn ? GPS_COLS.map(function (c) { return c[0]; }) : []);
  keys.forEach(function (k, i) { byKey[k] = parts[i]; });
  return stopCols().map(function (c) { return byKey[c[0]] || '<td>\u2014</td>'; }).join('');
}
var STOP_COLS = [['appt', 'Appt Window', true], ['arr', 'TMW Arrival', true], ['dep', 'TMW Departure', true], ['early', 'Min Early (TMW)'], ['late', 'Min Late (TMW)'], ['result', 'Result'], ['site', 'Min On Site']];
var GPS_COLS = [['gcheck', 'GPS Check', true], ['gparr', 'GPS Arrival', true], ['gpdep', 'GPS Departure', true], ['gnear', 'GPS First Near Site', true], ['glate', 'Min Late (GPS)'], ['gearly', 'Min Early (GPS)'], ['garr', 'GPS Arrival vs Entered (min)'], ['gdep', 'GPS Departure vs Entered (min)'], ['pick', 'Left Pickup', true], ['transit', 'Transit Min'], ['drive', 'Drive Min'], ['estop', 'En-Route Stop Min'], ['cause', 'Late Cause', true], ['gsite', 'GPS Min On Site'], ['yard', 'Yard Min Before'], ['wait', 'Wait Min Before Window'], ['pre', 'Stop Before Arrival', true]];
function stopCols(){
  var all = gpsOn ? STOP_COLS.concat(GPS_COLS) : STOP_COLS, m = {}; all.forEach(function (c) { m[c[0]] = c; });
  var order = ['appt', 'arr', 'gparr', 'gnear', 'dep', 'gpdep', 'early', 'gearly', 'late', 'glate', 'result', 'site', 'gcheck', 'garr', 'gdep', 'pick', 'transit', 'drive', 'estop', 'cause', 'gsite', 'yard', 'wait', 'pre'];
  return order.filter(function (k) { return m[k]; }).map(function (k) { return m[k]; });
}
function gpsLate(x){ return (x.g && x.g.ga && x.al && x.g.mt !== 'none') ? Math.round(minsBetween(x.al, x.g.ga)) : null; }
function gpsEarly(x){ return (x.g && x.g.ga && x.ae && x.g.mt !== 'none') ? Math.round(minsBetween(x.g.ga, x.ae)) : null; }
function gpsCells(L, j){
  var d = function (v) { return v == null ? '\u2014' : v; };
  var sgn = function (v) { return v > 0 ? '+' + v : String(v); };
  var chk = function (x) { var c = gpsCheck(x); return c.st === 'bad' ? '<span class="gpsbad">Mismatch</span>' : c.st === 'ok' ? '<span class="gpsok">OK</span>' : '<span class="gpsno">No GPS match</span>'; };
  var dif = function (k) { return function (x) { var c = gpsCheck(x), v = c[k]; if (c.st === 'nogps' || v == null) return '\u2014'; return Math.abs(v) > gpsTol ? '<span class="gpsbad">' + sgn(v) + '</span>' : sgn(v); }; };
  return '<td class="l">' + j(chk) + '</td>' +
    '<td class="l" title="When GPS first shows the truck at the delivery site">' + j(function (x) { return esc(x.g && x.g.ga ? dtShort(x.g.ga) : '\u2014'); }) + '</td><td class="l" title="When GPS shows the truck leaving the delivery site">' + j(function (x) { return esc(x.g && x.g.gd ? dtShort(x.g.gd) : '\u2014'); }) + '</td>' +
    '<td class="l" title="First GPS ping inside the match radius (position matches only). GPS Arrival is the first stopped ping, so a truck that only drove past or through the gate does not count as arrived">' + j(function (x) { return esc(x.g && x.g.gn2 ? dtShort(x.g.gn2) : '\u2014'); }) + '</td>' +
    '<td title="GPS arrival minus the latest appointment time (blank when on time or no GPS match)">' + j(function (x) { var v = gpsLate(x); return v != null && v > 0 ? v : '\u2014'; }) + '</td>' +
    '<td title="Appointment window opening minus GPS arrival (blank when GPS arrived inside or after the window, or no GPS match)">' + j(function (x) { var v = gpsEarly(x); return v != null && v > 0 ? v : '\u2014'; }) + '</td>' +
    '<td title="GPS arrival minus entered arrival; negative = GPS says the truck got there earlier">' + j(dif('da')) + '</td><td title="GPS departure minus entered departure">' + j(dif('dd')) + '</td>' +
    '<td class="l">' + j(function (x) { return esc(x.g && x.g.pd ? dtShort(x.g.pd) : '\u2014'); }) + '</td>' +
    '<td>' + j(function (x) { return d(x.g && x.g.tm); }) + '</td><td>' + j(function (x) { return d(x.g && x.g.dm); }) + '</td>' +
    '<td title="Minutes stopped between pickup and delivery (excluding the delivery site)">' + j(function (x) { return x.g && x.g.em != null ? x.g.em + (x.g.ec > 1 ? ' (' + x.g.ec + ')' : '') : '\u2014'; }) + '</td>' +
    '<td class="l">' + j(function (x) { return esc(x.g && x.g.lc ? x.g.lc : '\u2014'); }) + '</td>' +
    '<td title="Minutes inside the customer geofence / stop per GPS">' + j(function (x) { return d(x.g && x.g.gs); }) + '</td>' +
    '<td title="GPS arrival earlier than the entered arrival">' + j(function (x) { return d(x.g && x.g.yb); }) + '</td>' +
    '<td title="Minutes waited before the appointment window opened">' + j(function (x) { return d(x.g && x.g.wb); }) + '</td>' +
    '<td class="l">' + j(function (x) { return esc(x.g && x.g.pp ? x.g.pp + ' (' + x.g.pm + ' min)' : '\u2014'); }) + '</td>';
}
function stopHead(mk){ return stopCols().map(function (c) { return mk(c[0], c[1], !!c[2]); }).join(''); }
var leafSort = { orders: { key: 'date', dir: 'desc' }, drivers: { key: 'orders', dir: 'desc' } };
function lth(mode, key, label, left){ var s = leafSort[mode], on = s.key === key; return '<th data-lsort="' + key + '" data-lmode="' + mode + '" class="' + (left ? 'l ' : '') + (on ? 'sorted' + (s.dir === 'asc' ? ' asc' : '') : '') + '" data-def="' + esc(label) + '"><span class="th-label">' + esc(colName(key, label)) + '</span>' + penHTML(key) + '</th>'; }
function leafTable(first, rows, mode){
  // mode 'orders': single orders; mode 'drivers': one row per driver
  var cols = mode === 'orders' ? orderCols() : visibleCols();
  var h = '<table><thead><tr>';
  rows = sortLeaf(rows, mode);
  var mk = function (k, l, left) { return lth(mode, k, l, left); };
  if (mode === 'orders') h += lth(mode, 'date', 'Date', true) + lth(mode, 'order', 'Order', true) + lth(mode, 'tractor', 'Tractor', true) + (st.group === 'cust' || st.group === 'site' ? lth(mode, 'drv', 'Driver', true) : '') + (st.group === 'site' ? '' : lth(mode, 'custId', 'Customer ID', true) + lth(mode, 'city', 'City', true)) + stopHead(mk); else h += lth(mode, 'label', 'Driver', true);
  cols.forEach(function (c) { h += lth(mode, c.key, c.label(), false); });
  h += '</tr></thead><tbody>';
  rows.forEach(function (r) {
    h += mode === 'orders' ? '<tr class="ordrow" data-ord="' + esc(r.o.order) + '" data-ar="' + esc(((r.st && r.st[0] && r.st[0].ar) || '')) + '" title="Click for the GPS detail of this delivery">' : '<tr>';
    if (mode === 'orders') h += '<td class="l">' + esc(r.o.date) + '</td><td class="l">' + esc(r.o.order) + '</td><td class="l">' + tractorHTML(r.o) + '</td>' + (st.group === 'cust' || st.group === 'site' ? '<td class="l">' + esc(r.o.drv) + '</td>' : '') + (st.group === 'site' ? '' : '<td class="l">' + esc(r.o.custId) + '</td><td class="l">' + esc(r.o.city) + '</td>') + stopCells(r.st); else h += '<td class="l">' + esc(r.label) + '</td>';
    cols.forEach(function (c) { h += cell(c, r.a); });
    h += '</tr>';
  });
  return h + '</tbody></table>';
}
function detailHTML(g){
  if (st.group === 'cust' || st.group === 'site') {
    var crows = g.items.slice().sort(function (a, b) { return a.date < b.date ? 1 : a.date > b.date ? -1 : 0; }).map(function (o) { var sx = view.stopsByOrder[o.order] || []; return { o: o, a: agg([o], sx), st: sx }; });
    return leafTable('Order', crows, 'orders');
  }
  if (st.group === 'driver' || st.group === 'dc') {
    var dk = st.group === 'dc' ? ((g.items[0] && g.items[0].drvKey) || '(none)') : g.key;
    var rows = g.items.slice().sort(function (a, b) { return a.date < b.date ? 1 : a.date > b.date ? -1 : 0; }).map(function (o) { var sx = (view.stopsByOrder[o.order] || []).filter(function (x) { return (x.key || '(none)') === dk; }); return { o: o, a: agg([o], sx), st: sx }; });
    return leafTable('Order', rows, 'orders');
  }
  var mStops = bucket(g.stops, function (x) { return x.key || '(none)'; });
  var drivers = groupBy(g.items, function (o) { return o.drvKey || '(none)'; }, function (o) { return o.drv; }, mStops);
  drivers = drivers.map(function (d) { return { label: d.label, a: d.a }; }).sort(function (a, b) { return b.a.orders - a.a.orders; });
  return leafTable('Driver', drivers, 'drivers');
}
var expAll = false;
function render(){
  renderStats(); renderHead();
  var cols = st.group === 'orders' ? orderCols() : visibleCols(), body = '', rows, total, per;
  if (st.group === 'orders') { rows = sortRows(view.flat); per = PAGE_ORDERS; }
  else { rows = sortRows(view.groups); per = PAGE_GROUPS; }
  total = rows.length;
  if (expAll) per = Math.max(1, total);
  var pages = Math.max(1, Math.ceil(total / per)); if (st.page > pages) st.page = pages;
  var slice = rows.slice((st.page - 1) * per, st.page * per);
  if (!total) body = '<tr><td class="empty-state" colspan="' + (cols.length + 1 + (rankOn() ? 1 : 0)) + '">No orders match these filters.</td></tr>';
  else if (st.group === 'orders') {
    slice.forEach(function (r) {
      body += '<tr class="ordrow" data-ord="' + esc(r.o.order) + '" data-ar="' + esc(((r.st && r.st[0] && r.st[0].ar) || '')) + '" title="Click for the GPS detail of this delivery"><td class="l">' + esc(r.o.order) + '</td><td class="l">' + esc(r.o.date) + '</td><td class="l">' + esc(r.o.drv) + '</td><td class="l">' + tractorHTML(r.o) + '</td><td class="l">' + esc(r.o.custId) + '</td><td class="l">' + esc(r.o.city) + '</td>' + stopCells(r.st);
      cols.forEach(function (c) { body += cell(c, r.a); });
      body += '</tr>';
    });
  } else {
    slice.forEach(function (g) {
      var open = !!expanded[st.group + '|' + g.key];
      body += '<tr class="group-row' + (open ? ' expanded' : '') + '" data-key="' + esc(g.key) + '"><td><span class="chevron">&#9656;</span>' + esc(g.label) + '</td>' + (rankOn() ? '<td class="rk' + (g.rank != null && g.rank <= 3 ? ' top' : '') + '">' + (g.rank != null ? '<b>' + g.rank + '</b><small>of ' + g.rankOf + '</small>' : '\u2014') + '</td>' : '');
      var cb = view.cmpMap ? (view.cmpMap[g.key] || agg([], [])) : null;
      cols.forEach(function (c) { body += cell(c, g.a, cb); });
      body += '</tr>';
      if (open) body += '<tr class="group-detail-row"><td colspan="' + (cols.length + 1 + (rankOn() ? 1 : 0)) + '"><div class="group-detail-wrap">' + detailHTML(g) + '</div></td></tr>';
    });
  }
  $('driverTableBody').innerHTML = body;
  $('pagerLabel').textContent = 'Page ' + st.page + ' of ' + pages;
  $('pagerPrev').disabled = st.page <= 1; $('pagerNext').disabled = st.page >= pages;
  var msg = $('msgBar');
  if (ordersErr) { msg.style.display = 'block'; msg.textContent = ordersErr; }
  else if (stopsStatus === 'noaccess' || stopsStatus === 'error') { msg.style.display = 'block'; msg.textContent = 'Stop times could not be loaded' + (stopsStatus === 'noaccess' ? ' (no access)' : '') + ', so the delivery on-time columns are blank.'; }
  else msg.style.display = 'none';
}
function exportXls(){
  var keep = { page: st.page, group: st.group, sort: st.sort, dir: st.dir };
  var q = function (t) { return '"' + String(t).replace(/ /g, ' ').replace(/\s+/g, ' ').trim().replace(/"/g, '""') + '"'; };
  var capture = function () {
    expAll = true; st.page = 1; render();
    var tbl = $('driverTableBody').closest('table'), out = [], hr = tbl.querySelectorAll('thead tr'), last = hr[hr.length - 1];
    if (last) out.push([].map.call(last.children, function (c) { var l = c.querySelector('.th-label'); return q(l ? l.textContent : c.textContent); }).join(','));
    [].forEach.call($('driverTableBody').children, function (tr) {
      if (tr.classList.contains('group-detail-row')) return;
      out.push([].map.call(tr.children, function (td) { var d = document.createElement('textarea'); d.innerHTML = td.innerHTML.replace(/<br\s*\/?>/gi, ' | ').replace(/<[^>]*>/g, ''); return q(d.value.replace(/[▸▾]/g, '')); }).join(','));
    });
    expAll = false; return out;
  };
  var lines = [];
  try {
    lines = capture();
    if (st.group !== 'orders') {   // grouped view: add every order-level detail record (same filters, all columns)
      st.group = 'orders'; st.sort = 'date'; st.dir = 'desc'; recompute();
      lines.push('', q('Detail records (one row per order)'));
      lines = lines.concat(capture());
    }
  } finally {
    expAll = false; st.page = keep.page; st.group = keep.group; st.sort = keep.sort; st.dir = keep.dir; recompute(); render();
  }
  var a = document.createElement('a'); a.href = URL.createObjectURL(new Blob(['﻿' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' }));
  a.download = 'on-time-delivery-' + new Date().toISOString().slice(0, 10) + '.csv'; document.body.appendChild(a); a.click(); document.body.removeChild(a);
}
$('exportXls').addEventListener('click', exportXls);
function renderColumnsPanel(){
  var cats = [], html = '';
  COLS.forEach(function (c) { if (cats.indexOf(c.cat) < 0) cats.push(c.cat); });
  cats.forEach(function (cat) {
    html += '<div class="columns-category">' + esc(cat) + '</div>';
    COLS.filter(function (c) { return c.cat === cat; }).forEach(function (c) { html += '<label class="columns-option"><input type="checkbox" data-col="' + c.key + '"' + (hidden[c.key] ? '' : ' checked') + '> ' + esc(colName(c.key, c.label())) + '</label>'; });
  });
  if (Object.keys(customNames).length) html += '<div class="columns-category"><a id="resetColNames" style="cursor:pointer;text-decoration:underline;">Reset column names</a></div>';
  $('columnsPanel').innerHTML = html;
}

// ---- refresh ----
function refresh(reloadFuel){
  if (!ORDERS) return;
  $('loadingToast').classList.add('visible');
  var p = reloadFuel ? loadStops() : Promise.resolve();
  p.then(function () { recompute(); render(); renderColumnsPanel(); }).then(function () { $('loadingToast').classList.remove('visible'); });
}
function setRange(s, e, preset){
  st.start = s; st.end = e; st.preset = preset; st.page = 1; expanded = {};
  $('startDateInput').value = s; $('endDateInput').value = e;
  if (preset === '') syncPeriodUI('custom', ''); else if (preset === 'ytd') syncPeriodUI('ytd', ''); else syncPeriodUI(preset.charAt(0) === 'Q' ? 'quarter' : 'month', preset);
  refresh(true);
}

// ---- events ----
$('periodSelect').addEventListener('change', function () { var p = this.value; if (!p) return; var r = presetRange(p); setRange(r[0], r[1], p); });
function applyPeriod(p){ var r = presetRange(p); setRange(r[0], r[1], p); }
$('yearSelect').addEventListener('change', function () {
  var y = Number(this.value), cur = $('periodSelect').value, list = periodOptions(st.ptype, y), keep = null;
  if (cur.charAt(0) === 'Y') keep = 'Y:' + y;
  else keep = cur.charAt(0) + ':' + y + '-' + cur.slice(7);
  var vals = list.map(function (o) { return o[0]; });
  applyPeriod(vals.indexOf(keep) >= 0 ? keep : vals[vals.length - 1]);
});
function stepPeriod(d){
  var all = allPeriods(st.ptype), i = all.indexOf($('periodSelect').value);
  if (i < 0) { i = all.length - 1; } else i += d;
  if (i < 0 || i >= all.length) return; applyPeriod(all[i]);
}
$('periodPrev').addEventListener('click', function () { stepPeriod(-1); });
$('periodNext').addEventListener('click', function () { stepPeriod(1); });
$('ptypeSeg').addEventListener('click', function (ev) {
  var pt = ev.target.dataset && ev.target.dataset.pt; if (!pt) return;
  if (pt === 'custom') { syncPeriodUI('custom', ''); st.preset = ''; return; }
  var p = defaultFor(pt), r = presetRange(p); setRange(r[0], r[1], p);
});
function dateChanged(){ var s = $('startDateInput').value, e = $('endDateInput').value; if (!s || !e || e < s) return; setRange(s, e, ''); }
$('startDateInput').addEventListener('change', dateChanged); $('endDateInput').addEventListener('change', dateChanged);
$('driverSelect').addEventListener('change', function () { st.driver = this.value; st.page = 1; expanded = {}; refresh(false); });
$('custSelect').addEventListener('change', function () { st.cust = this.value; st.page = 1; expanded = {}; refresh(false); });
$('siteSelect').addEventListener('change', function () { st.site = this.value; st.page = 1; expanded = {}; refresh(false); });
$('termSelect').addEventListener('change', function () { st.term = this.value; st.page = 1; expanded = {}; refresh(false); });
$('typeSelect').addEventListener('change', function () { st.dtype = this.value; st.page = 1; expanded = {}; refresh(false); });
var RES_LABEL = { early: 'Early', win: 'Within window', l15: 'Late 1-15', l30: 'Late 16-30', l60: 'Late 31-60', lmore: 'Late over 60', none: 'No appointment' };
function syncResultUI(){
  var ks = Object.keys(st.result), b = $('resultBtn');
  b.textContent = 'Delivery Result: ' + (!ks.length ? 'All' : ks.length === 1 ? RES_LABEL[ks[0]] : ks.length + ' selected') + ' \u25BE';
  Array.prototype.forEach.call($('resultPanel').querySelectorAll('input'), function (c) { c.checked = !!st.result[c.value]; });
}
$('cmpSelect').addEventListener('change', function () { st.cmp = this.value; st.page = 1; refresh(true); });
$('resultBtn').addEventListener('click', function (ev) { ev.stopPropagation(); $('resultPanel').classList.toggle('open'); });
$('resultPanel').addEventListener('click', function (ev) { ev.stopPropagation(); });
$('resultPanel').addEventListener('change', function (ev) { var c = ev.target; if (!c.value) return; if (c.checked) st.result[c.value] = true; else delete st.result[c.value]; syncResultUI(); st.page = 1; expanded = {}; refresh(false); });
$('resultClear').addEventListener('click', function () { st.result = {}; syncResultUI(); st.page = 1; expanded = {}; refresh(false); });
document.addEventListener('click', function () { $('resultPanel').classList.remove('open'); });
syncResultUI();
$('searchInput').addEventListener('input', function () { st.search = this.value; st.page = 1; refresh(false); });
$('resetSelectionsBtn').addEventListener('click', function () { st.driver = 'ALL'; st.cust = 'ALL'; st.site = 'ALL'; st.dtype = 'ALL'; st.term = 'ALL'; st.search = ''; st.result = {}; syncResultUI(); $('searchInput').value = ''; st.page = 1; expanded = {}; refresh(false); });
$('distanceUnitSeg').addEventListener('click', function (ev) { var u = ev.target.dataset && ev.target.dataset.unit; if (!u) return; st.unit = u; Array.prototype.forEach.call(this.children, function (b) { b.classList.toggle('active', b.dataset.unit === u); }); render(); renderColumnsPanel(); });
$('groupBySeg').addEventListener('click', function (ev) {
  var g = ev.target.dataset && ev.target.dataset.group; if (!g) return;
  st.group = g; st.page = 1; st.sort = g === 'orders' ? 'date' : g === 'month' ? 'sortkey' : (st.rankBy !== 'off' ? 'rank' : 'orders'); st.dir = ((g === 'driver' || g === 'cust' || g === 'site' || g === 'dc') && st.rankBy !== 'off') ? 'asc' : 'desc';
  Array.prototype.forEach.call(this.children, function (b) { b.classList.toggle('active', b.dataset.group === g); });
  refresh(false);
});
$('expandCollapseSeg').addEventListener('click', function (ev) {
  var a = ev.target.dataset && ev.target.dataset.action; if (!a || st.group === 'orders') return;
  expanded = {}; if (a === 'all') view.groups.forEach(function (g) { expanded[st.group + '|' + g.key] = true; });
  render();
});
$('driverTableHead').addEventListener('click', function (ev) {
  var t = ev.target.closest('th'); if (!t || !t.dataset.sort) return; var k = t.dataset.sort;
  if (st.sort === k) st.dir = st.dir === 'asc' ? 'desc' : 'asc'; else { st.sort = k; st.dir = (k === 'label' || k === 'rank' || k === 'order' || k === 'drv' || k === 'tractor' || k === 'custId' || k === 'city' || k === 'appt' || k === 'arr' || k === 'dep') ? 'asc' : 'desc'; }
  st.page = 1; render();
});
$('driverTableBody').addEventListener('click', function (ev) {
  var lt = ev.target.closest('th[data-lsort]');
  if (lt) { var m = lt.dataset.lmode, k0 = lt.dataset.lsort, ls = leafSort[m];
    if (ls.key === k0) ls.dir = ls.dir === 'asc' ? 'desc' : 'asc'; else { ls.key = k0; ls.dir = (k0 === 'label' || k0 === 'order' || k0 === 'tractor' || k0 === 'custId' || k0 === 'city' || k0 === 'appt' || k0 === 'arr' || k0 === 'dep') ? 'asc' : 'desc'; }
    render(); return; }
  var r = ev.target.closest('tr.group-row'); if (!r) return;
  var k = st.group + '|' + r.dataset.key; expanded[k] = !expanded[k]; render();
});
$('pagerPrev').addEventListener('click', function () { st.page--; render(); });
$('pagerNext').addEventListener('click', function () { st.page++; render(); });
$('columnsBtn').addEventListener('click', function (ev) { ev.stopPropagation(); $('columnsPanel').classList.toggle('open'); $('latePanel').classList.remove('open'); });
$('gpsTol').addEventListener('change', function () { var v = parseInt(this.value, 10); gpsTol = v > 0 ? v : 5; this.value = gpsTol; st.page = 1; recompute(); render(); });
$('gpsMm').addEventListener('change', function () { gpsMm = this.checked; st.page = 1; recompute(); render(); });
$('gpsOn').addEventListener('change', function () { gpsOn = this.checked; render(); });
$('rankBy').addEventListener('change', function () { st.rankBy = this.value; st.page = 1; if (isRankGroup()) { if (st.rankBy !== 'off') { st.sort = 'rank'; st.dir = 'asc'; } else if (st.sort === 'rank') { st.sort = 'orders'; st.dir = 'desc'; } } recompute(); render(); });
$('rankMin').addEventListener('input', function () { st.rankMin = this.value; recompute(); render(); });
$('lateBtn').addEventListener('click', function (ev) { ev.stopPropagation(); $('latePanel').classList.toggle('open'); $('columnsPanel').classList.remove('open'); });
$('latePanel').addEventListener('change', function (ev) { var k = ev.target.dataset.late; if (!k) return; lateSel[k] = ev.target.checked; render(); renderColumnsPanel(); });
document.addEventListener('click', function (ev) { if (!ev.target.closest('#lateFilter')) $('latePanel').classList.remove('open'); });
document.addEventListener('click', function (ev) { if (!ev.target.closest('#columnsFilter')) $('columnsPanel').classList.remove('open'); });
$('columnsPanel').addEventListener('change', function (ev) { var k = ev.target.dataset.col; if (!k) return; if (ev.target.checked) delete hidden[k]; else hidden[k] = true; render(); });
(function () {

function ndRows(){ var k = st.unit === 'km' ? 1.609344 : 1; return (view.nodrv || []).slice().sort(function (a, b) { return a.date < b.date ? -1 : a.date > b.date ? 1 : (a.order < b.order ? -1 : 1); }).map(function (o) { return { o: o, miles: o.miles * k }; }); }
var gpData = null;
function gpFmtT(v){ return v ? v.slice(5, 16) : ''; }
function gpState(p){ var on = ['on', 'y', 'yes', '1'].indexOf(String(p.ig || '').toLowerCase()) >= 0; return !on ? 'Ignition off' : (p.sp > 0 ? 'Driving' : 'Stopped'); }
function renderGps(){
  var d = gpData; if (!d) return;
  var all = $('gpAll').checked, ps = d.pings || [], vehs = [];
  vehs.push(d.veh);   // delivery tractor only (the pickup tractor's pings are hidden for now)
  var two = vehs.length > 1, sep = two && $('gpSep').checked;
  $('gpSepLbl').style.display = two ? '' : 'none';
  var cols = 8 + (two && !sep ? 1 : 0) + (all ? 1 : 0), h = '<table><thead><tr><th class="l">Start</th><th class="l">End</th><th class="num">Min</th><th class="l">State</th><th class="l">Location</th>' + (two && !sep ? '<th class="l">Tractor</th>' : '') + '<th class="l">Driver</th><th class="num">Max mph</th><th class="num">Pings</th>' + (all ? '<th class="l">Lat, Lon</th>' : '') + '</tr></thead><tbody>';
  var evRow = function (e) { return '<tr class="ev' + (e[1].indexOf('Order') === 0 ? ' ord' : e[1].indexOf('GPS') === 0 ? ' gpsm' : '') + '"><td class="l" colspan="' + cols + '">' + esc(gpFmtT(e[0])) + ' \u2014 ' + esc(e[1]) + '</td></tr>'; };
  var segsOf = function (veh) {
    var segs = [];
    ps.filter(function (p) { return p.v === veh; }).forEach(function (p) {
      var stt = gpState(p), c = segs[segs.length - 1];
      if (!all && c && c.st === stt && c.dr === p.d && (stt === 'Driving' || c.l2 === p.loc)) { c.e = p.t; c.l2 = p.loc; c.n++; if ((p.sp || 0) > c.mx) c.mx = p.sp || 0; }
      else segs.push({ v: veh, s: p.t, e: p.t, st: stt, dr: p.d, l1: p.loc, l2: p.loc, mx: p.sp || 0, n: 1, la: p.la, lo: p.lo });
    });
    return segs;
  };
  var evAll = [];
  if (d.pd) evAll.push([d.pd, 'Left pickup']);
  if (d.ae) evAll.push([d.ae, 'Appointment window opens']);
  if (d.al && d.al !== d.ae) evAll.push([d.al, 'Latest appointment time']);
  if (d.arr) evAll.push([d.arr, 'Order arrive (entered)']);
  if (d.dep) evAll.push([d.dep, 'Order depart (entered)']);
  if (gpData.m && gpData.m.gn2 && gpData.m.gn2 !== gpData.m.ga) evAll.push([gpData.m.gn2, 'GPS first near site (first ping in radius)']);
  if (gpData.m && gpData.m.ga) evAll.push([gpData.m.ga, 'GPS arrive (' + gpData.m.mt + (gpData.m.mt === 'position' ? ', first stopped' : '') + ' match)']);
  if (gpData.m && gpData.m.gd) evAll.push([gpData.m.gd, 'GPS depart']);
  var segRow = function (g, last) {
    var inSite = last && d.arr && g.e >= d.arr && g.s <= (d.dep || d.arr);
    var mins = Math.round(minsBetween(g.s.slice(0, 16), g.e.slice(0, 16)));
    var tint = two && !sep && g.v === d.pveh ? ' style="background:#eef2fb"' : '';
    return '<tr' + (inSite ? ' class="onsite"' : '') + tint + '><td class="l">' + esc(gpFmtT(g.s)) + '</td><td class="l">' + esc(gpFmtT(g.e)) + '</td><td class="num">' + mins + '</td><td class="l">' + esc(g.st) + '</td><td class="l">' + esc(g.l1 === g.l2 || !g.l2 ? g.l1 : g.l1 + ' \u2192 ' + g.l2) + '</td>' + (two && !sep ? '<td class="l">' + esc(g.v) + '</td>' : '') + '<td class="l">' + esc(g.dr || '') + '</td><td class="num">' + Math.round(g.mx) + '</td><td class="num">' + g.n + '</td>' + (all ? '<td class="l">' + (g.la == null ? '' : g.la + ', ' + g.lo) + '</td>' : '') + '</tr>';
  };
  var run = function (segs, ev, last) {
    var evi = 0;
    segs.forEach(function (g) { while (evi < ev.length && ev[evi][0] <= g.s) h += evRow(ev[evi++]); h += segRow(g, last); });
    while (evi < ev.length) h += evRow(ev[evi++]);
    if (!segs.length) h += '<tr><td class="l" colspan="' + cols + '">No GPS pings found in the window.</td></tr>';
  };
  evAll.sort(function (a, b) { return a[0] < b[0] ? -1 : 1; });
  if (sep) {
    vehs.forEach(function (veh, vi) {
      var last = vi === vehs.length - 1, segs = segsOf(veh);
      h += '<tr class="ev"><td class="l" colspan="' + cols + '" style="background:#dfe8f5;">' + (last ? 'Delivery tractor ' : 'Pickup tractor ') + esc(veh) + ' \u2014 ' + esc((last ? d.ddrv : d.pdrv) || '') + '</td></tr>';
      run(segs, evAll.filter(function (e) { return last ? e[1].indexOf('Left pickup') !== 0 : e[1].indexOf('Left pickup') === 0; }), last);
    });
  } else {
    var segs = [];
    vehs.forEach(function (veh) { segs = segs.concat(segsOf(veh)); });
    segs.sort(function (a, b) { return a.s < b.s ? -1 : a.s > b.s ? 1 : 0; });
    run(segs, evAll, true);
  }
  $('gpBody').innerHTML = h + '</tbody></table>';
}
function openGps(order){
  gpData = null; $('gpTitle').textContent = 'GPS detail \u2014 order ' + order; $('gpSum').textContent = 'Loading\u2026'; $('gpBody').innerHTML = ''; $('gpAll').checked = false; $('gpSep').checked = false; $('gpBack').classList.add('open');
  fetch('api/pings.php?order=' + encodeURIComponent(order), { credentials: 'same-origin' }).then(function (res) { if (!res.ok) throw new Error('x'); return res.json(); }).then(function (j) {
    if (!j.ok) throw new Error('x');
    gpData = j;
    // only this order's trip: pickup departure to just after the delivery departure (GPS or entered, whichever is later)
    var sx0 = STOPS.filter(function (x) { return x.o.order === order && x.g && x.g.ga; })[0], endT = [j.dep, j.arr, sx0 && sx0.g.gd].filter(Boolean).sort().pop();
    if (endT) { var ce = new Date(new Date(endT.replace(' ', 'T') + 'Z').getTime() + 15 * 60000).toISOString().slice(0, 16).replace('T', ' '); j.pings = (j.pings || []).filter(function (p) { return p.t.slice(0, 16) <= ce; }); }
    j.pings = j.pings.filter(function (p) { return p.v === j.veh; });
    var t0 = j.pd || (j.arr && new Date(new Date(j.arr.replace(' ', 'T') + 'Z').getTime() - 60 * 60000).toISOString().slice(0, 16).replace('T', ' '));
    if (t0) j.pings = j.pings.filter(function (p) { return p.t.slice(0, 16) >= t0.slice(0, 16); });
    if (!j.veh) { $('gpSum').textContent = 'This order has no delivery tractor or completed delivery stop, so there is no GPS to show.'; return; }
    var n = (j.pings || []).length;
    $('gpSum').textContent = 'Delivery tractor ' + j.veh + ' \u00b7 entered arrival ' + gpFmtT(j.arr) + ', departure ' + gpFmtT(j.dep || '') + ' \u00b7 ' + n.toLocaleString() + ' pings from the pickup departure to the delivery departure' + (n >= 8000 ? ' (capped at 8,000)' : '') + '. Green rows overlap the entered arrival to departure; the red rows are the order\u2019s entered arrive and depart times.' + (j.pveh && j.pveh !== j.veh ? ' NOTE: the order was picked up with tractor ' + j.pveh + ' and delivered with ' + j.veh + ' (a tractor swap), so both are shown. The report\u2019s GPS trip columns (drive time, stops en route, late cause) use the delivery tractor only.' : '') + ' GPS has no trailer data.';
    var sx = STOPS.filter(function (x) { return x.o.order === order && x.g && x.g.ga; }).sort(function (a, b) { return (a.ar || '') < (b.ar || '') ? 1 : -1; })[0];
    gpData.m = sx ? sx.g : null; $('gpSum').style.color = '';
    // "Show as": pings at the customer's site (the matched place name, or within the match radius of the matched position) show the name set on the cross-reference page
    var mg = gpData.m;
    if (mg && mg.dn) {
      var rr = (mg.rm || 250) * 2, kx = 111320, cs = mg.la != null ? Math.cos(mg.la * Math.PI / 180) : 1;
      (j.pings || []).forEach(function (p) {
        var near = mg.la != null && p.la != null && p.lo != null && Math.pow((p.la - mg.la) * kx, 2) + Math.pow((p.lo - mg.lo) * kx * cs, 2) <= rr * rr;
        if ((mg.gn && p.loc === mg.gn) || near) { p.raw = p.loc; p.loc = mg.dn; }
      });
    }
    renderGps();
  }).catch(function () { $('gpSum').textContent = 'GPS pings could not be loaded.'; });
}
function closeGps(){ $('gpBack').classList.remove('open'); }
$('gpClose').addEventListener('click', closeGps);
$('gpBack').addEventListener('click', function (ev) { if (ev.target === this) closeGps(); });
$('gpAll').addEventListener('change', renderGps); $('gpSep').addEventListener('change', renderGps);
$('driverTableBody').addEventListener('click', function (ev) { var tr = ev.target.closest && ev.target.closest('tr.ordrow'); if (tr && !ev.target.closest('a,input,button')) openGps(tr.getAttribute('data-ord')); });
function openNoDrv(){
  var rows = ndRows(), u = st.unit === 'km' ? 'Km' : 'Miles', t = { m: 0, w: 0 };
  var h = '<table><thead><tr><th class="l">Delivery Date</th><th class="l">Order</th><th class="l">Bill To</th><th class="l">Tractor</th><th>' + u + '</th><th>Weight (MT)</th></tr></thead><tbody>';
  rows.forEach(function (x) { var o = x.o; t.m += x.miles; t.w += o.wt;
    h += '<tr><td class="l">' + esc(o.date) + '</td><td class="l">' + esc(o.order) + '</td><td class="l">' + esc(o.cust) + '</td><td class="l">' + esc(o.tractor || '') + '</td><td>' + fmt(x.miles, 'int') + '</td><td>' + fmt(o.wt, 'dec1') + '</td></tr>'; });
  h += rows.length ? '<tr style="font-weight:700"><td class="l" colspan="4">Total</td><td>' + fmt(t.m, 'int') + '</td><td>' + fmt(t.w, 'dec1') + '</td></tr>' : '<tr><td class="l" colspan="6">No orders without a driver in this date range.</td></tr>';
  $('ndBody').innerHTML = h + '</tbody></table>';
  $('ndSum').textContent = rows.length.toLocaleString() + ' orders delivered ' + st.start + ' to ' + st.end + ' with no delivery driver recorded (all other filters ignored).';
  $('ndBack').classList.add('open');
}
function closeNoDrv(){ $('ndBack').classList.remove('open'); }
$('noDrvView').addEventListener('click', openNoDrv);
$('ndClose').addEventListener('click', closeNoDrv);
$('ndBack').addEventListener('click', function (ev) { if (ev.target === this) closeNoDrv(); });
document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') { closeNoDrv(); closeGps(); } });
$('ndCsv').addEventListener('click', function () {
  var q = function (v) { v = String(v == null ? '' : v); return /[",\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v; };
  var lines = [['Delivery Date', 'Order', 'Bill To', 'Tractor', st.unit === 'km' ? 'Km' : 'Miles', 'Weight (MT)'].join(',')];
  ndRows().forEach(function (x) { var o = x.o; lines.push([o.date, o.order, o.cust, o.tractor, x.miles.toFixed(1), o.wt].map(q).join(',')); });
  var a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([lines.join('\r\n')], { type: 'text/csv' })); a.download = 'orders-no-driver.csv'; document.body.appendChild(a); a.click(); a.remove();
});
  (function(){ var nb = $('notesBtn'); nb.removeAttribute('aria-controls'); nb.removeAttribute('aria-expanded'); nb.title = 'How this report is calculated (opens in a new window)'; nb.addEventListener('click', function(){ var w = window.open('../../notes.php?page=utilization-driver', 'otdNotes', 'width=980,height=860,resizable=yes,scrollbars=yes'); if (w) w.focus(); else window.open('../../notes.php?page=utilization-driver', '_blank'); }); })();
  var header = $('reportHeader'), btn = $('filtersToggle'), KEY = 'utilization-driver-filters-collapsed';
  function setCollapsed(c){ header.classList.toggle('collapsed', c); btn.title = c ? 'Show filters' : 'Hide filters'; btn.setAttribute('aria-label', btn.title); try { localStorage.setItem(KEY, c ? '1' : '0'); } catch (e) {} }
  btn.addEventListener('click', function () { setCollapsed(!header.classList.contains('collapsed')); });
  try { if (localStorage.getItem(KEY) === '1') setCollapsed(true); } catch (e) {}
})();

// ---- start ----
$('loadingToast').classList.add('visible');
loadOrders().then(loadTerms).then(function () {
  var p0 = 'M:' + lastMonthKey(), r = presetRange(p0); setRange(r[0], r[1], p0);
}).catch(function (e) {
  $('loadingToast').classList.remove('visible');
  ordersErr = (e && (e.status === 401 || e.status === 403)) ? 'You do not have access to the Customer Summary orders this report reads.' : 'The orders could not be loaded.';
  $('msgBar').style.display = 'block'; $('msgBar').textContent = ordersErr;
  $('driverTableBody').innerHTML = '<tr><td class="empty-state">No data.</td></tr>';
});

// ---- standard Date Selections (preset list, from / to, month, quarter) driving the page's own range ----
(function () {
  var sel = $('dsPreset'), mo = $('dsMonth'), qt = $('dsQuarter'), mn = ['January','February','March','April','May','June','July','August','September','October','November','December'];
  mo.innerHTML = '<option value="all">All Months</option>' + mn.map(function (m, i) { return '<option value="' + (i + 1) + '">' + m + '</option>'; }).join('');
  function d(y, m, day) { return iso(new Date(y, m, day)); }
  function ranges() {
    var n = new Date(), y = n.getFullYear(), today = iso(n), mon = new Date(y, n.getMonth(), n.getDate() - ((n.getDay() + 6) % 7));
    return { today: [today, today], yesterday: [d(y, n.getMonth(), n.getDate() - 1), d(y, n.getMonth(), n.getDate() - 1)], last7: [d(y, n.getMonth(), n.getDate() - 6), today],
      last30: [d(y, n.getMonth(), n.getDate() - 29), today], thisweek: [iso(mon), today], thismonth: [d(y, n.getMonth(), 1), today], thisyear: [d(y, 0, 1), today], lastyear: [d(y - 1, 0, 1), d(y - 1, 11, 31)] };
  }
  function yr() { var y = Number(String(st.start || '').slice(0, 4)); return y || new Date().getFullYear(); }
  function go(a, b) { var t = iso(new Date()); if (b > t) b = t; setRange(a, b, ''); }
  function sync() {
    var r = ranges(), hit = 'custom'; for (var k in r) { if (r[k][0] === st.start && r[k][1] === st.end) { hit = k; break; } }
    sel.value = hit;
    var s = String(st.start || ''), e = String(st.end || ''), y = Number(s.slice(0, 4)), m = Number(s.slice(5, 7)), mo2 = 'all', q2 = 'all';
    if (s && e && s.slice(0, 7) === e.slice(0, 7) && s.slice(8) === '01') mo2 = String(m);
    if (s && e && s.slice(8) === '01' && m % 3 === 1 && Number(e.slice(5, 7)) === m + 2) q2 = String((m + 2) / 3);
    if (hit !== 'custom') { mo2 = 'all'; q2 = 'all'; }
    mo.value = mo2; qt.value = q2;
  }
  sel.addEventListener('change', function () { var v = sel.value, r = ranges(); if (v === 'custom') return; go(r[v][0], r[v][1]); });
  mo.addEventListener('change', function () { if (mo.value === 'all') return; var y = yr(), m = Number(mo.value) - 1; go(d(y, m, 1), d(y, m + 1, 0)); });
  qt.addEventListener('change', function () { if (qt.value === 'all') return; var y = yr(), q = Number(qt.value); go(d(y, (q - 1) * 3, 1), d(y, q * 3, 0)); });
  var sr = setRange; setRange = function () { sr.apply(this, arguments); sync(); };
  sync();
})();
})();
</script>
</body>
</html>
