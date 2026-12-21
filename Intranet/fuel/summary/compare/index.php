<?php
/**
 * Fuel Summary Report -- Compare view.
 *
 * Lets you line up 2-4 independent filter sets ("slots" -- each just the
 * same Unit/Owned/Make/Model/Year/Cab/Engine picker the main report has)
 * side by side over one shared date range, and see their totals and a
 * monthly trend line together.
 *
 * Deliberately NOT a copy of the main report: it doesn't duplicate the
 * multi-level drill-down machinery (comparing several full grouped tables
 * side by side isn't useful), and it makes NO backend changes at all -- each
 * slot just calls the existing ../api/data.php with its own querystring
 * (mode=summary&group=none for its stat line, mode=trend for its chart line,
 * mode=summary&group=unit for the Truck-by-Truck Breakdown below, and
 * mode=group_detail&group=unit for that breakdown's expand-by-month rows --
 * the same call the main report's own "By Unit" group-row expand makes,
 * since Unit has no further FUEL_DRILL_CHAINS level beneath it), exactly as
 * the main report already does for itself. The endpoint has no idea it's
 * being compared against anything.
 *
 * The Truck-by-Truck Breakdown answers a narrower question than the main
 * report's drill-down: once a comparison narrows things to, say, one Make,
 * "are all the trucks of that Make performing about the same, or is one
 * dragging the average down -- and in which months?" It's scoped to ONE
 * selected comparison at a time (picked from a dropdown) rather than every
 * comparison at once, since that's the level this actually gets used at.
 */
require __DIR__ . '/../../../includes/functions.php';
require_page_access('fuel-compare');
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Fuel Comparison</title>
<style>
  :root{
    --navy:#12233d; --navy2:#1c3457; --paper:#f6f4ee; --ink:#1b2430; --muted:#6b7686;
    --amber:#e8964a; --amber2:#c9762c; --line:#dedad0; --green:#3f8f5f; --green2:#2c6e46; --red:#c1443f;
  }
  *{box-sizing:border-box;}
  html,body{margin:0;padding:0;height:100%;background:var(--paper);font-family:'Iowan Old Style','Georgia',serif;color:var(--ink);}
  #app{display:flex;flex-direction:column;min-height:100vh;}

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
  .control-stack{display:flex; flex-direction:column; gap:8px;}
  .control-group{
    display:flex; flex-direction:column; align-items:center; gap:5px; padding:6px 10px;
    border:1px solid #33507a; border-radius:8px; background:rgba(28,52,87,.35);
    justify-content:space-between;
  }
  .control-group.mbox{align-items:stretch; gap:5px;}
  .mbox > .control-group-label{text-align:left; font-weight:700;}
  .mbox .mrow{display:flex; align-items:center; justify-content:space-between; gap:12px;}
  .mbox .mrow .control-group-label{min-width:62px; text-align:left;}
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
  .seg.small button{padding:5px 10px; font-size:10.5px;}
  .seg.light{border-color:var(--line);}
  .seg.light button{background:#fff; color:var(--ink); border-right:1px solid var(--line);}
  .seg.light button.active{background:var(--amber); color:#241300;}
  .seg.light button:hover:not(.active){background:#f2f0e8;}
  .month-select{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px;
    padding:6px 10px; font-size:11.5px; font-family:'Helvetica Neue',Arial,sans-serif; cursor:pointer; max-width:170px;
  }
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
  .pick-btn{
    background:var(--amber); color:#241300; border:none; border-radius:5px; padding:5px 10px;
    font-size:11px; font-weight:700; cursor:pointer; font-family:'Helvetica Neue',Arial,sans-serif;
  }
  .pick-btn:hover{background:var(--amber2);}
  .small-btn{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:5px;
    padding:5px 9px; font-size:11px; cursor:pointer; font-family:'Helvetica Neue',Arial,sans-serif;
  }
  /* Dark-header equivalents of .breakdown-filter-label/.breakdown-number-input
     below (those stay for anything still on the cream background) -- the
     Truck-by-Truck Breakdown's own filters, moved up here so they're global
     to the page and visible even while that section is collapsed. */
  .breakdown-filter-label-dark{
    font-size:10.5px; color:#d8dee8; display:flex; align-items:center; gap:6px; cursor:help; white-space:nowrap;
  }
  .breakdown-number-input-dark{
    width:38px; background:#0e1a2e; color:#f2ede1; border:1px solid #33507a; border-radius:5px;
    padding:4px 6px; font-size:11px; text-align:center; color-scheme:dark;
  }
  .breakdown-number-input-dark:focus{outline:2px solid var(--amber);}

  .compare-body{flex:1; padding:12px 18px 40px; font-family:'Helvetica Neue',Arial,sans-serif;}
  .compare-section-header{
    display:flex; align-items:center; justify-content:space-between; gap:10px; margin-bottom:4px;
  }
  .compare-section-title{
    font-size:11px; text-transform:uppercase; letter-spacing:.06em; color:var(--muted);
    margin:0; font-family:'Helvetica Neue',Arial,sans-serif;
  }

  .compare-slots{display:flex; flex-direction:column; gap:8px; margin-bottom:8px;}
  .slot-card{
    width:100%; background:#fff; border:1px solid var(--line);
    border-radius:10px; overflow:hidden; box-shadow:0 2px 8px rgba(18,35,61,.06); display:flex; flex-direction:column;
  }
  .slot-card-accent{height:5px; flex-shrink:0;}
  /* Cards now run the full width of the browser and stack vertically, so
     each card lays its controls out in horizontal sections (label, unit
     pickers, asset-detail grid, reset/preview) instead of one long column --
     wraps back to a stacked layout on narrow viewports via flex-wrap. */
  .slot-card-body{padding:12px 18px 8px; display:flex; align-items:flex-start; gap:22px; flex-wrap:wrap;}
  .slot-section{display:flex; flex-direction:column; gap:7px;}
  /* A label+control pair (e.g. "Unit" + its checkbox list, or "Comparison" +
     the title input) is wrapped in its own plain block so the section's
     gap:7px only ever falls BETWEEN pairs, never between a label and its own
     control -- that gap landing inside a pair is what threw the box tops out
     of alignment with the Make/Model/Year grid cells (plain divs, no flex
     gap at all, just the label's own margin-bottom). */
  .cb-field{display:block;}
  .slot-section-label{width:200px; flex-shrink:0;}
  .slot-section-unit{width:190px; flex-shrink:0;}
  .slot-section-details{flex:1 1 340px; min-width:300px;}
  .slot-label-row{display:flex; align-items:center; gap:6px;}
  .slot-label-input{
    flex:1; border:1px solid var(--line); border-radius:6px; padding:5px 8px; font-size:12.5px;
    font-family:'Helvetica Neue',Arial,sans-serif; font-weight:700; color:var(--navy); min-width:0;
  }
  .slot-label-input:focus{outline:2px solid var(--amber);}
  .slot-remove-btn{
    background:none; border:none; color:var(--muted); cursor:pointer; font-size:15px; padding:2px 5px;
    line-height:1; border-radius:5px; flex-shrink:0;
  }
  .slot-remove-btn:hover{color:#fff; background:var(--red);}
  .slot-toggle-btn{
    background:none; border:none; color:var(--muted); cursor:pointer; font-size:11px; padding:2px 6px;
    line-height:1; border-radius:5px; flex-shrink:0;
  }
  .slot-toggle-btn:hover{color:#fff; background:var(--navy);}
  /* Collapsed hides the filter-picking parts of the card (unit search, the
     checkbox lists) but keeps the title, stats preview and reset link, so a
     comparison you're done tuning can be shrunk down to one line's worth of
     info instead of taking up the same room as the ones you're still editing. */
  .slot-card.collapsed .slot-search,
  .slot-card.collapsed .slot-section-unit,
  .slot-card.collapsed .slot-section-details{display:none;}
  .cb-group-label{
    font-size:9.5px; text-transform:uppercase; letter-spacing:.04em; color:var(--muted);
    font-family:'Helvetica Neue',Arial,sans-serif; margin-bottom:1px;
  }
  /* Every filter is a scrollable checkbox list instead of a native
     <select multiple> -- same fixed height on every field (this is what
     keeps Unit's box the same size as Make/Model/etc rather than being
     taller than the rest). Capped to 2 visible rows (including "All") so a
     long list of units doesn't dominate the card; scroll for the rest. */
  .cb-list{
    border:1px solid var(--line); border-radius:6px; background:#fff; max-height:46px; overflow-y:auto;
    padding:2px; margin-bottom:3px;
  }
  /* Smaller type + tighter padding than a typical list row -- fits 3 rows
     in the same box height that used to hold 2 (the box itself, .cb-list
     above, keeps its height; only the rows inside got denser). */
  .cb-option{
    display:flex; align-items:center; gap:6px; padding:2px 6px; border-radius:4px; cursor:pointer;
    font-size:9px; line-height:1.2; font-family:'Helvetica Neue',Arial,sans-serif; color:var(--ink);
  }
  .cb-option:hover{background:#f2f0e8;}
  .cb-option input{margin:0; flex-shrink:0; cursor:pointer; width:11px; height:11px;}
  .cb-option-all{
    font-weight:700; color:var(--navy); border-bottom:1px solid var(--line); border-radius:0; margin-bottom:2px;
  }
  .slot-grid-3{display:grid; grid-template-columns:repeat(3, minmax(110px, 1fr)); gap:6px 10px;}
  .slot-search{position:relative;}
  .slot-search-input{
    width:100%; border:1px solid var(--line); border-radius:6px; padding:6px 8px; font-size:11.5px;
    font-family:'Helvetica Neue',Arial,sans-serif;
  }
  .slot-search-input:focus{outline:2px solid var(--amber);}
  .slot-search-results{
    display:none; position:absolute; top:calc(100% + 4px); left:0; right:0; z-index:900;
    background:#fff; border:1px solid var(--line); border-radius:8px; box-shadow:0 6px 20px rgba(18,35,61,.2);
    max-height:220px; overflow-y:auto;
  }
  .slot-search-results.open{display:block;}
  .slot-result-item{padding:6px 10px; font-size:11.5px; cursor:pointer; border-bottom:1px solid var(--line);}
  .slot-result-item:last-child{border-bottom:none;}
  .slot-result-item:hover{background:#f2f0e8;}
  .slot-result-empty{padding:6px 10px; font-size:11px; color:var(--muted); font-style:italic;}
  .slot-reset-btn{
    background:none; border:none; color:var(--amber2); font-size:9px; text-transform:uppercase;
    letter-spacing:.05em; text-decoration:underline; cursor:pointer; font-family:inherit; padding:0;
  }
  .slot-divider{border:none; border-top:1px solid var(--line); margin:2px 0;}
  .slot-preview{font-size:10.5px; color:var(--muted);}
  .slot-preview b{color:var(--navy);}

  .compare-add-row{display:flex; align-items:center; gap:10px;}
  .compare-add-btn{
    background:var(--navy); color:#f2ede1; border:1px solid var(--navy); border-radius:6px;
    padding:7px 12px; font-size:9px; cursor:pointer; font-family:inherit; font-weight:600;
  }
  .compare-add-btn:hover{background:var(--navy2);}
  .compare-add-btn:disabled{opacity:.4; cursor:default;}
  .compare-limit-note{font-size:11px; color:var(--muted); font-style:italic;}

  .compare-card{
    background:#fff; border:1px solid var(--line); border-radius:10px; margin-bottom:18px;
    box-shadow:0 2px 8px rgba(18,35,61,.06); overflow:hidden;
  }
  .compare-card-header{
    display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap;
    padding:12px 16px; border-bottom:1px solid var(--line);
  }
  .compare-card-title{font-size:13px; font-weight:700; color:var(--navy); font-family:'Iowan Old Style',Georgia,serif;}
  .compare-card-header-right{display:flex; align-items:center; gap:14px; flex-wrap:wrap;}
  .compare-card-toggle-btn{
    background:none; border:none; color:var(--muted); cursor:pointer; font-size:11px; padding:2px 6px;
    line-height:1; border-radius:5px; flex-shrink:0;
  }
  .compare-card-toggle-btn:hover{color:#fff; background:var(--navy);}
  /* Same idea as a collapsed comparison card above: hides the section's body
     and, in a header that also carries its own controls (the Trend metric
     toggle, the breakdown's outlier filters), those too -- leaving just the
     title and the toggle button so collapsing it doesn't leave inert
     controls sitting above a hidden section. */
  .compare-card.collapsed .compare-card-body{display:none;}
  .compare-card.collapsed .compare-card-header-right > *:not(.compare-card-toggle-btn){display:none;}
  .compare-card-body{padding:14px 16px;}
  table{width:auto; min-width:100%; border-collapse:collapse; font-size:12px; font-family:'Helvetica Neue',Arial,sans-serif;}
  th{
    text-align:right; padding:7px 12px; background:#f6f4ee; color:var(--navy); font-size:10px;
    text-transform:uppercase; letter-spacing:.03em; font-weight:700; border-bottom:1px solid var(--line); white-space:nowrap;
  }
  th:first-child{text-align:left;}
  td{padding:7px 12px; border-top:1px solid var(--line); text-align:right; white-space:nowrap;}
  td:first-child{text-align:left; color:var(--muted); font-weight:600;}
  .slot-dot{display:inline-block; width:8px; height:8px; border-radius:50%; margin-right:6px;}
  .empty-state{text-align:center; padding:40px 20px; color:var(--muted); font-size:13px;}
  .cost-none{color:var(--muted); font-style:italic; font-size:.92em;}
  .cost-partial{color:var(--amber2); font-weight:700; cursor:help; margin-left:1px;}
  /* Cost-difference figures (External-Internal, Combined-Internal, Combined-External) --
     red when the first mode costs MORE than the second, green when it costs less. */
  .cost-diff-pos{color:#a33a2e;}
  .cost-diff-neg{color:#2e7d4f;}
  .chart-message{padding:60px 10px; text-align:center; color:var(--muted); font-size:12.5px;}

  .breakdown-table-wrap{overflow-x:auto;}
  /* [id^=...] instead of a single #id -- there are two of these tables now
     (unitBreakdownTableA/B), one per side-by-side panel. */
  [id^="unitBreakdownTable"] th[data-sort]{cursor:pointer; user-select:none;}
  [id^="unitBreakdownTable"] th[data-sort]:hover{background:#efece2;}
  [id^="unitBreakdownTable"] th.sorted::after{content:' \25be'; color:var(--amber2);}
  [id^="unitBreakdownTable"] th.sorted.asc::after{content:' \25b4';}
  .breakdown-panels{display:flex; gap:24px; align-items:flex-start; flex-wrap:wrap;}
  .breakdown-panel{flex:1 1 420px; min-width:340px;}
  .breakdown-panel-title{
    font-size:12px; font-weight:700; color:var(--navy); margin-bottom:8px;
    font-family:'Iowan Old Style',Georgia,serif;
  }
  /* Light-theme select for the Truck-by-Truck Breakdown's own header (a
     white card), as opposed to .month-select's dark styling for the page's
     navy header where the outlier filters live. */
  .breakdown-panel-select{
    border:1px solid var(--line); border-radius:6px; padding:5px 10px; font-size:11px;
    font-family:'Helvetica Neue',Arial,sans-serif; background:#fff; color:var(--ink); cursor:pointer; max-width:130px;
  }
  .breakdown-panel-select:focus{outline:2px solid var(--amber);}
  .economy-bar-wrap{display:flex; align-items:center; justify-content:flex-end; gap:8px;}
  .economy-bar-track{width:70px; height:6px; border-radius:3px; background:#efece2; overflow:hidden; flex-shrink:0;}
  .economy-bar-fill{height:100%; border-radius:3px;}
  .breakdown-note{margin-top:10px; font-size:11px; color:var(--muted); font-style:italic;}

  .ub-row{cursor:pointer;}
  .ub-row td:first-child{display:flex; align-items:center; gap:6px; font-weight:600; color:var(--navy);}
  .ub-row .chevron{display:inline-block; width:10px; color:var(--amber2); transition:transform .12s; flex-shrink:0;}
  .ub-row.expanded .chevron{transform:rotate(90deg);}
  .ub-row:hover td{background:#faf8f2;}
  .ub-detail-row td{padding:0; border-top:none; background:#faf9f5; cursor:default;}
  .ub-detail-row:hover td{background:#faf9f5;}
  .ub-detail-wrap{padding:2px 10px 10px 30px;}
  .ub-detail-wrap table{width:auto; min-width:100%; table-layout:auto; font-size:11.5px; margin-top:4px; border-collapse:collapse;}
  .ub-detail-wrap th{background:#efece2; font-size:10px; cursor:default; padding:6px 10px; white-space:nowrap;}
  .ub-detail-wrap td{padding:5px 10px; white-space:nowrap;}
  .ub-detail-note{font-size:10.5px; color:var(--muted); padding:4px 2px 0; font-style:italic;}
  .ub-detail-loading{font-size:11px; color:var(--muted); padding:6px 2px; font-style:italic;}
  .ub-detail-empty{padding:8px 2px; color:var(--muted); font-size:11.5px; font-style:italic;}
  .ub-outlier-month td{opacity:.5; font-style:italic;}
  .ub-outlier-tag{
    font-size:9px; color:var(--red); text-transform:uppercase; letter-spacing:.03em;
    font-style:normal; margin-left:5px;
  }
</style>
</head>
<body>
<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><a href="../../">Fuel Reporting</a> &rsaquo; Fuel Comparison</nav>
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
      var KEY = 'fuel-summary-compare-filters-collapsed';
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
      <div class="control-group" id="dateSelectionsGroup">
        <span class="control-group-label">Date Selections</span>
        <div class="control-group-row">
          <div class="seg" id="yearSeg">
            <!-- Prior-year/current-year(YTD) buttons are inserted here by
                 setupYearButtons() below, computed from today's date so this
                 never needs hand-editing at year-end. Current-year YTD starts
                 active -- "All Data" was removed; a custom range covers older
                 data on request instead. -->
            <button id="customRangeBtn">Custom Range</button>
          </div>
          <div class="date-range-box" id="dateRangeBox" style="display:none;">
            <input type="date" id="startDateInput" class="date-input">
            <span class="date-range-sep">to</span>
            <input type="date" id="endDateInput" class="date-input">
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
      <div class="control-group" id="activeGroup">
        <span class="control-group-label">Unit Status</span>
        <div class="control-group-row">
          <div class="seg" id="activeSeg">
              <button data-active="active">Active</button>
              <button data-active="inactive">Inactive</button>
              <button data-active="both" class="active">Both</button>
            </div>
        </div>
      </div>
      <div class="control-group" id="breakdownFilterGroup">
        <span class="control-group-label">Data Filters</span>
        <div class="control-group-row">
          <label class="breakdown-filter-label-dark" title="A month with 0 miles or 0 gallons is usually a partial/incomplete month (a truck's first or last month on the fleet, a missed fuel-tax filing, etc.) rather than a real 0 mpg -- excluding it re-totals Distance/Fuel/Fuel Economy everywhere on this page (Totals, Trend chart, and Truck-by-Truck Breakdown) from only complete months.">
            <input type="checkbox" id="unitBreakdownExcludeZeroMonths">
            Exclude 0-value months (all results)
          </label>
          <label class="breakdown-filter-label-dark" title="Truck-by-Truck Breakdown only: hides trucks with fewer months of fuel-tax data than this. A truck with only one partial month (or none) can show a Fuel Economy that isn't representative -- raise this to exclude those outliers, or set it to 0 to see every truck.">
            Min months
            <input type="number" id="unitBreakdownMinMonths" class="breakdown-number-input-dark" min="0" max="48" step="1" value="0">
          </label>
        </div>
      </div>
    </div>
  </header>

  <div class="compare-body">
    <div class="compare-section-header">
      <div class="compare-section-title">Comparisons</div>
      <div class="compare-add-row">
        <button class="compare-add-btn" id="addSlotBtn">+ Add Comparison</button>
        <span class="compare-limit-note" id="slotLimitNote" style="display:none;">Up to 4 comparisons at once.</span>
      </div>
    </div>
    <div class="compare-slots" id="compareSlots"></div>

    <div class="compare-card">
      <div class="compare-card-header">
        <div class="compare-card-title">Totals for the selected period</div>
        <button class="compare-card-toggle-btn" data-action="toggle-card" title="Hide this section">&#9662;</button>
      </div>
      <div class="compare-card-body" id="compareStatsWrap">
        <div class="empty-state">Loading&hellip;</div>
      </div>
    </div>

    <div class="compare-card">
      <div class="compare-card-header">
        <div class="compare-card-title">Trend by Month</div>
        <div class="compare-card-header-right">
          <div class="seg small light" id="compareMetricSeg">
            <button data-metric="distance" class="active">Distance</button>
            <button data-metric="fuel">Fuel</button>
            <button data-metric="economy">Fuel Economy</button>
            <button data-metric="cost">Cost</button>
            <button data-metric="costBroker">Cost (Broker)</button>
            <button data-metric="diffExtInt">Ext &minus; Int</button>
            <button data-metric="diffCombInt">Comb &minus; Int</button>
            <button data-metric="diffCombExt">Comb &minus; Ext</button>
          </div>
          <button class="compare-card-toggle-btn" data-action="toggle-card" title="Hide this section">&#9662;</button>
        </div>
      </div>
      <div class="compare-card-body">
        <div id="compareChartMessage" class="chart-message" style="display:none;"></div>
        <div style="height:380px;"><canvas id="compareChartCanvas"></canvas></div>
      </div>
    </div>

    <div class="compare-card">
      <div class="compare-card-header">
        <div class="compare-card-title">Truck-by-Truck Breakdown</div>
        <div class="compare-card-header-right">
          <!-- Which two comparisons the panels below show -- the outlier
               filters (Exclude 0-value months, Min months) stay global, up
               in the page header (breakdownFilterGroup). -->
          <select id="unitBreakdownSelectA" class="breakdown-panel-select"></select>
          <select id="unitBreakdownSelectB" class="breakdown-panel-select"></select>
          <button class="compare-card-toggle-btn" data-action="toggle-card" title="Hide this section">&#9662;</button>
        </div>
      </div>
      <div class="compare-card-body">
        <div class="breakdown-panels">
          <div class="breakdown-panel">
            <div class="breakdown-panel-title" id="unitBreakdownTitleA">&nbsp;</div>
            <div id="unitBreakdownMessageA" class="empty-state" style="display:none;"></div>
            <div class="breakdown-table-wrap">
              <table id="unitBreakdownTableA" style="display:none;">
                <thead id="unitBreakdownHeadA"></thead>
                <tbody id="unitBreakdownBodyA"></tbody>
              </table>
            </div>
            <div id="unitBreakdownNoteA" class="breakdown-note" style="display:none;"></div>
          </div>
          <div class="breakdown-panel">
            <div class="breakdown-panel-title" id="unitBreakdownTitleB">&nbsp;</div>
            <div id="unitBreakdownMessageB" class="empty-state" style="display:none;"></div>
            <div class="breakdown-table-wrap">
              <table id="unitBreakdownTableB" style="display:none;">
                <thead id="unitBreakdownHeadB"></thead>
                <tbody id="unitBreakdownBodyB"></tbody>
              </table>
            </div>
            <div id="unitBreakdownNoteB" class="breakdown-note" style="display:none;"></div>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>
<script src="<?= BASE_URL ?>/assets/vendor/chart.umd.min.js"></script>
<script>
const API_URL = '../api/data.php';

// Fixed categorical order, never cycled/reassigned by rank -- same palette
// already used for the main report's Trend Chart metrics, reused here as
// per-slot identity instead of per-metric identity. Up to 4 slots.
const SLOT_COLORS = ['#2a78d6', '#eb6834', '#1baf7a', '#eda100'];

// Colors are assigned once per slot at creation time (takeColor) and handed
// back to the pool, in original SLOT_COLORS priority order, when a slot is
// removed (releaseColor). This keeps a slot's accent/chart-line color stable
// across add/remove instead of recomputed from its live array position.
let colorPool = [...SLOT_COLORS];
function takeColor(){
  return colorPool.length ? colorPool.shift() : SLOT_COLORS[0];
}
function releaseColor(color){
  if(!color || colorPool.includes(color)) return;
  colorPool.push(color);
  colorPool.sort((a, b) => SLOT_COLORS.indexOf(a) - SLOT_COLORS.indexOf(b));
}

const shared = {
  start: null, end: null,
  distanceUnit: 'mi', fuelUnit: 'gal', economyUnit: 'mpg', active: 'both',
  metric: 'distance', // which single metric the trend chart plots
};
// Date Selections picker state -- see computeSelectedRange() below for how
// these combine into the shared.start/end every slot's own API calls use.
let currentYear = String(new Date().getUTCFullYear()); // current-year YTD, now that "All Data" is gone
let currentMonth = 'all';
let currentQuarter = 'all';
let dateRangeActive = false;

let nextSlotId = 1;
function makeSlot(label){
  return {
    id: nextSlotId++,
    label,
    color: takeColor(),
    // Every filter field is multi-select: [] means "All" (no filter on that
    // dimension) -- see slotParams()'s comment for how these reach the API.
    unit: [], vehicleType: [],
    assetMake: [], assetModel: [], assetYear: [], engineMake: [], engineModel: [], cabType: [],
    allUnits: [],
    lookups: null, // full cached lookups response, so a slot's own dropdown
                    // options survive add/remove of OTHER slots without a refetch
    stats: null,
    trendMonths: null, // null = not loaded yet, [] = loaded but empty
    unitBreakdown: null, // null = not loaded yet, [] = loaded but empty (mode=summary&group=unit rows)
    unitBreakdownTotalGroups: 0,
    breakdownDetailCache: {}, // unit value -> mode=group_detail response, for the expand-by-month rows
    zeroExcludedAgg: null, // { stats, months } re-totaled from every truck's own non-outlier months -- see ensureSlotZeroExcludedAgg()
    zeroExcludedAggPromise: null,
    zeroExcludedAggSeq: 0,
    lookupsSeq: 0, statsSeq: 0, trendSeq: 0, breakdownSeq: 0,
    collapsed: false, // true hides the filter lists, leaving just the title/preview row
  };
}
let slots = [makeSlot('Comparison A'), makeSlot('Comparison B')];

// Which two comparisons the Truck-by-Truck Breakdown's two side-by-side
// panels show, and how each is sorted (independently -- sorting one panel's
// table doesn't touch the other's). With only 2 comparisons running these
// just default to both of them; with 3 or 4, the two pickers in the header
// are how you choose which two to view.
let unitBreakdownSlotIdA = slots[0].id;
let unitBreakdownSlotIdB = slots.length > 1 ? slots[1].id : slots[0].id;
let unitBreakdownSortA = { key: 'economy', dir: 'DESC' };
let unitBreakdownSortB = { key: 'economy', dir: 'DESC' };
function unitBreakdownSlotIdFor(panel){ return panel === 'A' ? unitBreakdownSlotIdA : unitBreakdownSlotIdB; }
function unitBreakdownSortFor(panel){ return panel === 'A' ? unitBreakdownSortA : unitBreakdownSortB; }
function setUnitBreakdownSort(panel, sort){
  if(panel === 'A') unitBreakdownSortA = sort; else unitBreakdownSortB = sort;
}
// Outlier control: hides trucks with fewer months of data than this. A truck
// with only one (often partial) month can show a Fuel Economy that isn't
// representative of how it actually runs -- 0 (the default) shows everyone.
let unitBreakdownMinMonths = 0;
// Outlier control: re-totals Distance/Fuel/Fuel Economy from only "complete"
// months (both Miles and Gallons > 0), dropping months that are 0 in either
// -- typically a partial first/last month on the fleet or a missed filing,
// not a real 0 mpg. Applies page-wide (Totals table, Trend chart, and the
// Truck-by-Truck Breakdown). Off by default (server's own totals).
let unitBreakdownExcludeZeroMonths = false;
function isOutlierMonth(r){
  return !(r.totalMiles > 0) || !(r.totalGallons > 0);
}
function round1(n){ return Math.round(n * 10) / 10; }
function round2(n){ return Math.round(n * 100) / 100; }
// Every cost figure this page recomputes client-side (both here and in
// buildSlotZeroExcludedAgg below) is summed once per mode in this same loop, so the three
// modes can never drift out of sync with each other -- same reasoning as the main
// report's FUEL_PRICE_MODES/fuel_cost_apply_sql() in api/data.php, just done client-side
// since this page is re-totaling already-fetched rows rather than querying SQL.
const COMPARE_COST_MODES = ['Internal', 'External', 'Combined', 'Broker'];
// Re-totals a truck's group row from its own monthly leaf rows, keeping only
// non-outlier months. monthRows is already sorted by period ASC (server-side).
function recomputeTruckFromMonths(g, monthRows){
  const kept = monthRows.filter(r => !isOutlierMonth(r));
  const totalMiles = kept.reduce((s, r) => s + (r.totalMiles || 0), 0);
  const totalKm = kept.reduce((s, r) => s + (r.totalKm || 0), 0);
  const totalGallons = kept.reduce((s, r) => s + (r.totalGallons || 0), 0);
  const totalLitres = kept.reduce((s, r) => s + (r.totalLitres || 0), 0);
  const costFields = {};
  COMPARE_COST_MODES.forEach(mode => {
    // Cost/unpriced-litres sum like any other total here -- but SUM-of-nulls has to stay
    // null (no kept month had ANY priced litres for this mode), not silently become 0,
    // same distinction fmtCost()/the backend draw everywhere else.
    const pricedMonths = kept.filter(r => r['totalCost' + mode] !== null && r['totalCost' + mode] !== undefined);
    const totalCost = pricedMonths.length ? pricedMonths.reduce((s, r) => s + r['totalCost' + mode], 0) : null;
    const unpricedLitres = kept.reduce((s, r) => s + (r['unpricedLitres' + mode] || 0), 0);
    // Mode-suffixed to match the real API's field names (fuel_cost_map_fields() in
    // api/data.php) -- same three modes as the main report now shows everywhere.
    costFields['totalCost' + mode] = totalCost !== null ? round2(totalCost) : null;
    costFields['unpricedLitres' + mode] = round1(unpricedLitres);
  });
  return Object.assign({}, g, {
    rowCount: kept.length,
    totalMiles: round1(totalMiles),
    totalKm: round1(totalKm),
    totalGallons: round1(totalGallons),
    totalLitres: round1(totalLitres),
    avgMpg: totalGallons > 0 ? round2(totalMiles / totalGallons) : 0,
    avgL100km: totalKm > 0 ? round2(totalLitres / totalKm * 100) : 0,
    ...costFields,
    firstPeriod: kept.length ? kept[0].periodStart : g.firstPeriod,
    lastPeriod: kept.length ? kept[kept.length - 1].periodEnd : g.lastPeriod,
    excludedMonths: monthRows.length - kept.length,
  });
}
// "Exclude 0-value months" for the Totals table and Trend chart, matching
// the Truck-by-Truck Breakdown's own semantics. IMPORTANT: slot.trendMonths
// is a FLEET-WIDE monthly total (every matching truck summed together for
// that month), so a single truck's 0-mile/0-gallon month is almost always
// masked by every other truck's normal month -- isOutlierMonth() on the
// aggregate itself is nearly a no-op. Getting the same effect as the
// Breakdown requires dropping each TRUCK's own outlier months before
// summing across trucks, which needs that per-truck monthly detail (the
// same mode=group_detail rows the Breakdown's row-expand/recompute use) --
// hence the async fetch-and-cache below rather than a synchronous filter.
function buildSlotZeroExcludedAgg(slot, details){
  const monthMap = {};
  const unitsWithData = new Set();
  let totalMiles = 0, totalKm = 0, totalGallons = 0, totalLitres = 0, rowCount = 0;
  // One running total/unpriced-litres pair per cost mode, same COMPARE_COST_MODES loop
  // recomputeTruckFromMonths() uses above, so all three modes stay in lockstep here too.
  const totals = {};
  COMPARE_COST_MODES.forEach(mode => { totals[mode] = { cost: 0, hasAny: false, unpricedLitres: 0 }; });
  details.forEach((detail, i) => {
    const rows = (detail && detail.ok) ? detail.rows : [];
    rows.filter(r => !isOutlierMonth(r)).forEach(r => {
      const key = (r.periodStart || '').slice(0, 7); // 'YYYY-MM'
      if(!monthMap[key]){
        monthMap[key] = { month: key, totalMiles: 0, totalKm: 0, totalGallons: 0, totalLitres: 0, modes: {} };
        COMPARE_COST_MODES.forEach(mode => { monthMap[key].modes[mode] = { cost: 0, hasAny: false, unpricedLitres: 0 }; });
      }
      const m = monthMap[key];
      m.totalMiles += r.totalMiles || 0;
      m.totalKm += r.totalKm || 0;
      m.totalGallons += r.totalGallons || 0;
      m.totalLitres += r.totalLitres || 0;
      totalMiles += r.totalMiles || 0;
      totalKm += r.totalKm || 0;
      totalGallons += r.totalGallons || 0;
      totalLitres += r.totalLitres || 0;
      COMPARE_COST_MODES.forEach(mode => {
        const unpriced = r['unpricedLitres' + mode] || 0;
        m.modes[mode].unpricedLitres += unpriced;
        totals[mode].unpricedLitres += unpriced;
        const cost = r['totalCost' + mode];
        if(cost !== null && cost !== undefined){
          m.modes[mode].cost += cost; m.modes[mode].hasAny = true;
          totals[mode].cost += cost; totals[mode].hasAny = true;
        }
      });
      rowCount++;
      unitsWithData.add(i);
    });
  });
  const months = Object.keys(monthMap).sort().map(key => {
    const m = monthMap[key];
    const monthCostFields = {};
    COMPARE_COST_MODES.forEach(mode => {
      monthCostFields['totalCost' + mode] = m.modes[mode].hasAny ? round2(m.modes[mode].cost) : null;
      monthCostFields['unpricedLitres' + mode] = round1(m.modes[mode].unpricedLitres);
    });
    return {
      month: key,
      totalMiles: round1(m.totalMiles), totalKm: round1(m.totalKm),
      totalGallons: round1(m.totalGallons), totalLitres: round1(m.totalLitres),
      avgMpg: m.totalGallons > 0 ? round2(m.totalMiles / m.totalGallons) : 0,
      avgL100km: m.totalKm > 0 ? round2(m.totalLitres / m.totalKm * 100) : 0,
      ...monthCostFields,
    };
  });
  // Unit / Months and Months Covered are re-derived from the kept rows too,
  // so the counts on screen match what actually went into the totals below
  // them -- only Units stays close to the server's own count (a truck that
  // loses every one of its months to the exclusion drops out of it, but a
  // truck keeping even one month still counts, same as the Breakdown panel).
  const statsCostFields = {};
  COMPARE_COST_MODES.forEach(mode => {
    const t = totals[mode];
    const pricedLitres = totalLitres - t.unpricedLitres;
    statsCostFields['totalCost' + mode] = t.hasAny ? round2(t.cost) : null;
    statsCostFields['unpricedLitres' + mode] = round1(t.unpricedLitres);
    statsCostFields['avgPricePerLitre' + mode] = t.hasAny && pricedLitres > 0 ? Math.round((t.cost / pricedLitres) * 10000) / 10000 : null;
  });
  const stats = Object.assign({}, slot.stats, {
    rowCount,
    unitCount: unitsWithData.size,
    periodCount: Object.keys(monthMap).length,
    totalMiles: round1(totalMiles), totalKm: round1(totalKm),
    totalGallons: round1(totalGallons), totalLitres: round1(totalLitres),
    avgMpg: totalGallons > 0 ? round2(totalMiles / totalGallons) : 0,
    avgL100km: totalKm > 0 ? round2(totalLitres / totalKm * 100) : 0,
    ...statsCostFields,
  });
  return { stats, months };
}
// Fetches (or reuses the cache for) every truck in this slot's own monthly
// detail, then re-totals across trucks with each truck's outlier months
// dropped first. Reuses fetchUnitBreakdown/fetchUnitDetailRaw's own caches
// (slot.unitBreakdown, slot.breakdownDetailCache) so this never re-fetches
// data the Truck-by-Truck Breakdown already loaded, and vice versa.
function ensureSlotZeroExcludedAgg(slot){
  if(slot.zeroExcludedAgg) return Promise.resolve(slot.zeroExcludedAgg);
  if(slot.zeroExcludedAggPromise) return slot.zeroExcludedAggPromise;
  const seq = slot.zeroExcludedAggSeq;
  const groupsReady = slot.unitBreakdown !== null ? Promise.resolve() : fetchUnitBreakdown(slot);
  const promise = groupsReady
    .then(() => {
      if(seq !== slot.zeroExcludedAggSeq) return null; // stale -- slot changed underneath us
      const groups = slot.unitBreakdown || [];
      return Promise.all(groups.map(g => fetchUnitDetailRaw(slot, g.label))).then(details => {
        if(seq !== slot.zeroExcludedAggSeq) return null;
        const agg = buildSlotZeroExcludedAgg(slot, details);
        slot.zeroExcludedAgg = agg;
        return agg;
      });
    })
    .catch(err => { console.error(err); return null; })
    .then(result => { slot.zeroExcludedAggPromise = null; return result; });
  slot.zeroExcludedAggPromise = promise;
  return promise;
}
function effectiveTrendMonths(slot){
  const months = slot.trendMonths || [];
  if(!unitBreakdownExcludeZeroMonths) return months;
  if(slot.zeroExcludedAgg) return slot.zeroExcludedAgg.months;
  ensureSlotZeroExcludedAgg(slot).then(agg => { if(agg) renderChart(); });
  return months; // show the un-excluded trend until the per-truck recompute finishes
}
function effectiveStats(slot){
  if(!slot.stats) return null;
  if(!unitBreakdownExcludeZeroMonths) return slot.stats;
  if(slot.zeroExcludedAgg) return slot.zeroExcludedAgg.stats;
  ensureSlotZeroExcludedAgg(slot).then(agg => { if(agg) renderStatsTable(); });
  return slot.stats; // show the un-excluded totals until the per-truck recompute finishes
}

function esc(v){
  return String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}
function fmtNum(v, decimals){
  if(v === null || v === undefined || v === '' || isNaN(v)) return '&mdash;';
  return Number(v).toLocaleString(undefined, { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
}
// True dollar cost, from the Fuel Pricing table's actual per-litre rates applied to each
// purchase's own date (same figures, same reasoning, as the main report's fmtCost() in
// ../index.php) -- totalCost comes back null when NONE of a slot's litres fall inside a
// Fuel Pricing date range, and unpricedLitres > 0 whenever SOME were skipped, so this
// never shows a dollar figure that looks complete but silently excludes real fuel.
function fmtCost(totalCost, unpricedLitres){
  const unpriced = Number(unpricedLitres) || 0;
  if(totalCost === null || totalCost === undefined){
    return unpriced > 0
      ? '<span class="cost-none" title="No purchases here fall inside a Fuel Pricing date range yet">no pricing</span>'
      : '&mdash;';
  }
  const txt = '$' + Number(totalCost).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  if(unpriced > 0){
    return `${txt}<span class="cost-partial" title="${fmtNum(unpriced, 1)} L here aren't covered by a Fuel Pricing rate yet and are excluded from this total">*</span>`;
  }
  return txt;
}
// Signed dollar difference between two of the three cost modes (e.g. External minus
// Internal), same helper/reasoning as the main report's fmtCostDiff() in ../index.php --
// null whenever EITHER side has no pricing data to compare (not 0, which would read as
// "no difference" rather than "can't tell").
function fmtCostDiff(costA, costB){
  if(costA === null || costA === undefined || costB === null || costB === undefined) return '&mdash;';
  const diff = costA - costB;
  const amount = '$' + Math.abs(diff).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  if(diff > 0) return `<span class="cost-diff-pos">+${amount}</span>`;
  if(diff < 0) return `<span class="cost-diff-neg">&minus;${amount}</span>`;
  return amount;
}
// =====================================================================
// Date Selections -- Year/Month/Quarter picker, same layout and presets as
// customer-summary/lanes.html's own Date Selections group. Unlike that page
// (a client-side dataset filtered in JS by calendar year/month regardless of
// each other), every slot here sends a concrete start/end range to the API,
// so Year/Month/Quarter here just compute that range client-side rather than
// filtering rows directly -- picking a month only makes sense once a
// specific year is picked too (see updateMonthQuarterEnabled below).
// =====================================================================
const QUARTER_MONTHS = { Q1: [1, 3], Q2: [4, 6], Q3: [7, 9], Q4: [10, 12] };
function todayStr(){ return new Date().toISOString().slice(0, 10); }
function lastDayOfMonth(year, month){
  return new Date(Date.UTC(year, month, 0)).getUTCDate();
}
function yearRangeFor(year){
  if(year === 'all') return { start: '2000-01-01', end: todayStr() };
  const y = Number(year);
  const isYTD = y === new Date().getUTCFullYear();
  return { start: `${y}-01-01`, end: isYTD ? todayStr() : `${y}-12-31` };
}
function monthRangeFor(year, month){
  const y = Number(year), m = Number(month);
  const last = String(lastDayOfMonth(y, m)).padStart(2, '0');
  return { start: `${y}-${String(m).padStart(2, '0')}-01`, end: `${y}-${String(m).padStart(2, '0')}-${last}` };
}
function quarterRangeFor(year, quarter){
  const y = Number(year);
  const [m1, m2] = QUARTER_MONTHS[quarter];
  const last = String(lastDayOfMonth(y, m2)).padStart(2, '0');
  return { start: `${y}-${String(m1).padStart(2, '0')}-01`, end: `${y}-${String(m2).padStart(2, '0')}-${last}` };
}
function computeSelectedRange(){
  if(currentYear === 'all') return yearRangeFor('all');
  if(currentQuarter !== 'all') return quarterRangeFor(currentYear, currentQuarter);
  if(currentMonth !== 'all') return monthRangeFor(currentYear, currentMonth);
  return yearRangeFor(currentYear);
}
// Month/Quarter narrow within a single selected year, so they're only
// meaningful once a specific year (not "All Data") is chosen.
function updateMonthQuarterEnabled(){
  const disabled = currentYear === 'all';
  const monthSel = document.getElementById('monthSelect');
  const quarterSel = document.getElementById('quarterSelect');
  monthSel.disabled = disabled;
  quarterSel.disabled = disabled;
  monthSel.title = disabled ? 'Select a specific year (not "All Data") to filter by month.' : '';
  quarterSel.title = disabled ? 'Select a specific year (not "All Data") to filter by quarter.' : '';
}
// Builds the "last year" / "this year YTD" buttons from today's date rather
// than hand-coding specific years, so the Date Selections row rolls forward
// on its own every January instead of needing a code change.
function setupYearButtons(){
  const seg = document.getElementById('yearSeg');
  const customBtn = document.getElementById('customRangeBtn');
  const thisYear = new Date().getUTCFullYear();
  const prevBtn = document.createElement('button');
  prevBtn.dataset.year = String(thisYear - 1);
  prevBtn.textContent = String(thisYear - 1);
  const curBtn = document.createElement('button');
  curBtn.dataset.year = String(thisYear);
  curBtn.textContent = `${thisYear} YTD`;
  curBtn.classList.add('active'); // default now that "All Data" is gone
  seg.insertBefore(prevBtn, customBtn);
  seg.insertBefore(curBtn, customBtn);
}
function shortMonthLabel(monthStr){
  if(!monthStr) return '';
  const d = new Date(monthStr + '-01T00:00:00Z');
  if(isNaN(d.getTime())) return monthStr;
  return d.toLocaleDateString('en-US', { month: 'short', year: '2-digit', timeZone: 'UTC' });
}
function formatPeriodLabel(dateStr){
  if(!dateStr) return '';
  const d = new Date(dateStr + 'T00:00:00');
  if(isNaN(d.getTime())) return dateStr;
  return d.toLocaleDateString(undefined, { year: 'numeric', month: 'short' });
}

function distLabel(){ return shared.distanceUnit === 'km' ? 'Km' : 'Miles'; }
function distVal(stats){ return shared.distanceUnit === 'km' ? stats.totalKm : stats.totalMiles; }
function fuelLabel(){ return shared.fuelUnit === 'l' ? 'Litres' : 'Gallons'; }
function fuelVal(stats){ return shared.fuelUnit === 'l' ? stats.totalLitres : stats.totalGallons; }
// 1 US gallon = 3.785411784 litres -- avgPricePerLitre comes from the API as
// $/litre always (that's the unit dbo.FuelPrice itself is priced in), so
// Gallons view multiplies up to $/gallon rather than the API computing two
// separate rates server-side for what's purely a display-unit choice.
const LITRES_PER_GALLON = 3.785411784;
function avgPriceLabel(){ return shared.fuelUnit === 'l' ? 'Avg $/Litre' : 'Avg $/Gallon'; }
function avgPriceToDisplay(perLitre){
  if(perLitre == null) return null;
  return shared.fuelUnit === 'l' ? perLitre : perLitre * LITRES_PER_GALLON;
}
function economyLabel(){ return shared.economyUnit === 'l100km' ? 'L/100km' : 'Mpg'; }
function economyVal(stats){ return shared.economyUnit === 'l100km' ? stats.avgL100km : stats.avgMpg; }
// Cost per unit of distance -- total cost over the FULL period's miles/km,
// same "whatever was actually priced" totalCost the stats table already
// shows (not re-scoped to only the priced litres' own distance, since a
// purchase's litres and the truck's overall mileage aren't tied together
// 1:1 the way litres and $/litre are) -- null whenever there's no cost or
// no distance to divide by, same as every other ratio stat here.
function avgCostPerDistLabel(){ return shared.distanceUnit === 'km' ? 'Avg $/Km' : 'Avg $/Mile'; }
function avgCostPerDistToDisplay(stats){
  const dist = distVal(stats);
  if(stats.totalCostInternal == null || !(dist > 0)) return null;
  return stats.totalCostInternal / dist;
}

const METRIC_DEFS = {
  distance: { title: 'Distance', getLabel: distLabel, getVal: m => shared.distanceUnit === 'km' ? m.totalKm : m.totalMiles, decimals: 0 },
  fuel:     { title: 'Fuel',     getLabel: fuelLabel,  getVal: m => shared.fuelUnit === 'l' ? m.totalLitres : m.totalGallons, decimals: 0 },
  economy:  { title: 'Fuel Economy', getLabel: economyLabel, getVal: m => shared.economyUnit === 'l100km' ? m.avgL100km : m.avgMpg, decimals: 2 },
  // True dollar cost (see fmtCost() above), Internal calculation only -- a month with no
  // priced litres at all charts as a gap (null), same as any other month a slot has no
  // data for, rather than a misleading $0 dip.
  cost:     { title: 'Fuel Cost (Internal)', getLabel: () => '$', getVal: m => m.totalCostInternal, decimals: 2, prefix: '$' },
  // What this slot's fuel would cost charged back at the Broker rate table instead of the
  // Company one -- same per-purchase SupplierType split as Combined, just reading
  // BrokerYard/BrokerCardlock (see fuel_price_mode_expr('Broker') in ../api/data.php).
  costBroker: { title: 'Fuel Cost (Broker)', getLabel: () => '$', getVal: m => m.totalCostBroker, decimals: 2, prefix: '$' },
  // Cost-difference metrics -- how much more/less a month cost under one mode vs another.
  // A gap (null) whenever EITHER side of that month has no pricing data, same reasoning
  // as the cost metric above, not a misleading $0.
  diffExtInt:  { title: 'Cost: External − Internal', getLabel: () => '$', getVal: m => (m.totalCostExternal != null && m.totalCostInternal != null) ? round2(m.totalCostExternal - m.totalCostInternal) : null, decimals: 2, prefix: '$' },
  diffCombInt: { title: 'Cost: Combined − Internal', getLabel: () => '$', getVal: m => (m.totalCostCombined != null && m.totalCostInternal != null) ? round2(m.totalCostCombined - m.totalCostInternal) : null, decimals: 2, prefix: '$' },
  diffCombExt: { title: 'Cost: Combined − External', getLabel: () => '$', getVal: m => (m.totalCostCombined != null && m.totalCostExternal != null) ? round2(m.totalCostCombined - m.totalCostExternal) : null, decimals: 2, prefix: '$' },
};

// =====================================================================
// Slot filter cards
// =====================================================================
function slotColor(slot){
  return slot.color;
}
// keepValues/the return value are arrays -- [] means "All" is in effect.
// Fills a .cb-list container with one checkbox per option plus a leading
// "All" checkbox; a field's group label ("Unit", "Make", ...) is its own
// static element in the markup now, so it isn't baked into the list here.
function populateCheckboxList(container, options, keepValues){
  const kept = (keepValues || []).filter(v => options.some(o => String(o) === String(v))).map(String);
  const allChecked = kept.length === 0;
  container.innerHTML = `
    <label class="cb-option cb-option-all"><input type="checkbox" class="cb-input" data-cb-all ${allChecked ? 'checked' : ''}><span>All</span></label>
    ${options.map(o => `<label class="cb-option"><input type="checkbox" class="cb-input" value="${esc(o)}" ${kept.includes(String(o)) ? 'checked' : ''}><span>${esc(o)}</span></label>`).join('')}
  `;
  return kept;
}
// Reads a checkbox list's current selection back out after a change.
// Independent checkboxes (unlike a native <select multiple>) can end up with
// "All" and a real value both checked, or nothing checked at all, so the
// change listener enforces "All" XOR real values by hand before calling
// this; this just forces "All" back on in the nothing-checked case so a
// slot never silently ends up with zero possible filter state.
function resolveCheckboxValues(container){
  const boxes = [...container.querySelectorAll('.cb-input')];
  const allBox = boxes.find(b => b.hasAttribute('data-cb-all'));
  const real = boxes.filter(b => !b.hasAttribute('data-cb-all') && b.checked).map(b => b.value);
  if(allBox) allBox.checked = real.length === 0;
  return real;
}
function slotCardHTML(slot){
  const color = slotColor(slot);
  const removable = slots.length > 2;
  return `
    <div class="slot-card${slot.collapsed ? ' collapsed' : ''}" data-slot-id="${slot.id}">
      <div class="slot-card-accent" style="background:${color};"></div>
      <div class="slot-card-body">
        <div class="slot-section slot-section-label">
          <div class="cb-field">
            <div class="cb-group-label">Comparison</div>
            <div class="slot-label-row">
              <input type="text" class="slot-label-input" data-field="label" value="${esc(slot.label)}" maxlength="40">
              <button class="slot-toggle-btn" data-action="toggle" title="${slot.collapsed ? 'Show filters' : 'Hide filters'}">${slot.collapsed ? '&#9656;' : '&#9662;'}</button>
              ${removable ? `<button class="slot-remove-btn" data-action="remove" title="Remove this comparison">&#10005;</button>` : ''}
            </div>
          </div>
          <div class="slot-search">
            <input type="text" class="slot-search-input" data-role="search-input" placeholder="Search unit&hellip;" autocomplete="off">
            <div class="slot-search-results" data-role="search-results"></div>
          </div>
          <div class="slot-preview" data-role="preview">&nbsp;</div>
          <button class="slot-reset-btn" data-action="reset">Reset filters</button>
        </div>
        <div class="slot-section slot-section-unit">
          <div class="cb-field">
            <div class="cb-group-label">Unit</div>
            <div class="cb-list" data-field="unit"></div>
          </div>
          <div class="cb-field">
            <div class="cb-group-label">Owned</div>
            <div class="cb-list" data-field="vehicleType"></div>
          </div>
        </div>
        <div class="slot-section slot-section-details">
          <div class="slot-grid-3">
            <div><div class="cb-group-label">Make</div><div class="cb-list" data-field="assetMake"></div></div>
            <div><div class="cb-group-label">Model</div><div class="cb-list" data-field="assetModel"></div></div>
            <div><div class="cb-group-label">Year</div><div class="cb-list" data-field="assetYear"></div></div>
            <div><div class="cb-group-label">Cab</div><div class="cb-list" data-field="cabType"></div></div>
            <div><div class="cb-group-label">Eng. Make</div><div class="cb-list" data-field="engineMake"></div></div>
            <div><div class="cb-group-label">Eng. Model</div><div class="cb-list" data-field="engineModel"></div></div>
          </div>
        </div>
      </div>
    </div>
  `;
}
function renderSlotPreview(slot){
  const el = document.querySelector(`.slot-card[data-slot-id="${slot.id}"] [data-role="preview"]`);
  if(!el) return;
  if(!slot.stats){ el.innerHTML = '&nbsp;'; return; }
  el.innerHTML = `<b>${slot.stats.unitCount.toLocaleString()}</b> unit${slot.stats.unitCount === 1 ? '' : 's'} &middot; <b>${slot.stats.rowCount.toLocaleString()}</b> unit/months`;
}
// Applies a slot's cached full lookups response (all 8 dropdowns) to its
// card's DOM. Used both right after a lookups fetch completes AND after
// every renderSlots() rebuild (add/remove another slot rebuilds every card's
// HTML from scratch, so this has to be able to restore state with no
// network round-trip -- a slot's own options aren't affected by other slots
// changing).
function applySlotLookupsToDOM(slot){
  const card = document.querySelector(`.slot-card[data-slot-id="${slot.id}"]`);
  if(!card) return;
  if(slot.lookups){
    const data = slot.lookups;
    slot.unit = populateCheckboxList(card.querySelector('[data-field="unit"]'), data.units, slot.unit);
    slot.vehicleType = populateCheckboxList(card.querySelector('[data-field="vehicleType"]'), data.vehicleTypes, slot.vehicleType);
    slot.assetMake = populateCheckboxList(card.querySelector('[data-field="assetMake"]'), data.assetMakes, slot.assetMake);
    slot.assetModel = populateCheckboxList(card.querySelector('[data-field="assetModel"]'), data.assetModels, slot.assetModel);
    slot.assetYear = populateCheckboxList(card.querySelector('[data-field="assetYear"]'), data.assetYears, slot.assetYear);
    slot.cabType = populateCheckboxList(card.querySelector('[data-field="cabType"]'), data.cabTypes, slot.cabType);
    slot.engineMake = populateCheckboxList(card.querySelector('[data-field="engineMake"]'), data.engineMakes, slot.engineMake);
    slot.engineModel = populateCheckboxList(card.querySelector('[data-field="engineModel"]'), data.engineModels, slot.engineModel);
  } else {
    // Not fetched yet (e.g. brand-new slot mid-flight) -- at least restore Unit.
    populateCheckboxList(card.querySelector('[data-field="unit"]'), slot.allUnits, slot.unit);
  }
}
function renderSlots(){
  const wrap = document.getElementById('compareSlots');
  wrap.innerHTML = slots.map(slotCardHTML).join('');
  slots.forEach(slot => {
    applySlotLookupsToDOM(slot);
    renderSlotPreview(slot);
  });
  document.getElementById('addSlotBtn').disabled = slots.length >= 4;
  document.getElementById('slotLimitNote').style.display = slots.length >= 4 ? '' : 'none';
  syncUnitBreakdownSelect();
}

function findSlot(id){ return slots.find(s => s.id === Number(id)); }

document.getElementById('compareSlots').addEventListener('input', e => {
  const card = e.target.closest('.slot-card');
  if(!card) return;
  const slot = findSlot(card.dataset.slotId);
  if(!slot) return;
  if(e.target.dataset.field === 'label'){
    slot.label = e.target.value;
    renderChart(); // legend/labels reference slot.label
    renderStatsTable();
    document.querySelectorAll(`#unitBreakdownSelectA option[value="${slot.id}"], #unitBreakdownSelectB option[value="${slot.id}"]`)
      .forEach(opt => { opt.textContent = slot.label; });
    if(slot.id === unitBreakdownSlotIdA) document.getElementById('unitBreakdownTitleA').textContent = slot.label;
    if(slot.id === unitBreakdownSlotIdB) document.getElementById('unitBreakdownTitleB').textContent = slot.label;
    return;
  }
  if(e.target.dataset.role === 'search-input'){
    renderSlotSearchResults(slot, e.target.value);
  }
});
document.getElementById('compareSlots').addEventListener('focus', e => {
  if(e.target.dataset && e.target.dataset.role === 'search-input' && e.target.value.trim()){
    const card = e.target.closest('.slot-card');
    const slot = findSlot(card.dataset.slotId);
    if(slot) renderSlotSearchResults(slot, e.target.value);
  }
}, true);
document.getElementById('compareSlots').addEventListener('change', e => {
  const input = e.target;
  if(!input.classList || !input.classList.contains('cb-input')) return;
  const container = input.closest('.cb-list');
  const card = input.closest('.slot-card');
  if(!container || !card) return;
  const slot = findSlot(card.dataset.slotId);
  if(!slot) return;
  // Clicking "All" clears every real checkbox in this list; checking any
  // real value clears "All" -- a native <select multiple> couldn't
  // represent both being on at once, but independent checkboxes can, so
  // this enforces the same "All" XOR "some real values" invariant by hand.
  if(input.hasAttribute('data-cb-all')){
    if(input.checked){
      container.querySelectorAll('.cb-input:not([data-cb-all])').forEach(b => b.checked = false);
    }
  } else if(input.checked){
    const allBox = container.querySelector('.cb-input[data-cb-all]');
    if(allBox) allBox.checked = false;
  }
  slot[container.dataset.field] = resolveCheckboxValues(container);
  refreshSlotLookups(slot).then(() => fetchSlotStats(slot));
  fetchSlotTrend(slot);
  invalidateSlotBreakdown(slot);
});
document.getElementById('compareSlots').addEventListener('click', e => {
  const card = e.target.closest('.slot-card');
  if(!card) return;
  const slot = findSlot(card.dataset.slotId);
  if(!slot) return;
  if(e.target.dataset.action === 'remove'){
    releaseColor(slot.color);
    slots = slots.filter(s => s.id !== slot.id);
    renderSlots();
    renderStatsTable();
    renderChart();
    return;
  }
  if(e.target.dataset.action === 'toggle'){
    // Just a display toggle -- no data changes, so re-render is all that's
    // needed (the card's already-fetched lookups/stats/etc are untouched).
    slot.collapsed = !slot.collapsed;
    renderSlots();
    return;
  }
  if(e.target.dataset.action === 'reset'){
    slot.unit = []; slot.vehicleType = [];
    slot.assetMake = []; slot.assetModel = []; slot.assetYear = [];
    slot.cabType = []; slot.engineMake = []; slot.engineModel = [];
    renderSlots();
    refreshSlotLookups(slot).then(() => fetchSlotStats(slot));
    fetchSlotTrend(slot);
    invalidateSlotBreakdown(slot);
    return;
  }
  const resultItem = e.target.closest('.slot-result-item');
  if(resultItem && resultItem.dataset.value){
    // Adds to the current Unit selection rather than replacing it, so the
    // search box is a fast way to build up a multi-unit selection.
    const val = resultItem.dataset.value;
    if(!slot.unit.includes(val)) slot.unit = [...slot.unit, val];
    const list = card.querySelector('[data-field="unit"]');
    if(list){
      const cb = [...list.querySelectorAll('.cb-input')].find(b => b.value === val);
      if(cb) cb.checked = true;
      const allBox = list.querySelector('.cb-input[data-cb-all]');
      if(allBox) allBox.checked = false;
    }
    card.querySelector('[data-role="search-results"]').classList.remove('open');
    card.querySelector('[data-role="search-input"]').value = '';
    refreshSlotLookups(slot).then(() => fetchSlotStats(slot));
    fetchSlotTrend(slot);
    invalidateSlotBreakdown(slot);
  }
});
document.addEventListener('click', e => {
  document.querySelectorAll('.slot-search-results.open').forEach(el => {
    if(!el.closest('.slot-search')?.contains(e.target)) el.classList.remove('open');
  });
});
function renderSlotSearchResults(slot, query){
  const card = document.querySelector(`.slot-card[data-slot-id="${slot.id}"]`);
  if(!card) return;
  const resultsEl = card.querySelector('[data-role="search-results"]');
  const q = query.trim().toLowerCase();
  if(!q){ resultsEl.classList.remove('open'); return; }
  const hits = slot.allUnits.filter(u => String(u).toLowerCase().includes(q)).slice(0, 10);
  resultsEl.innerHTML = hits.length
    ? hits.map(u => `<div class="slot-result-item" data-value="${esc(u)}">Unit ${esc(u)}</div>`).join('')
    : '<div class="slot-result-empty">No matches</div>';
  resultsEl.classList.add('open');
}

document.getElementById('addSlotBtn').addEventListener('click', () => {
  if(slots.length >= 4) return;
  const letter = String.fromCharCode(65 + slots.length); // A, B, C, D
  const slot = makeSlot(`Comparison ${letter}`);
  slots.push(slot);
  renderSlots();
  refreshSlotLookups(slot).then(() => fetchSlotStats(slot));
  fetchSlotTrend(slot);
});

// The 3 result cards (Totals/Trend/Breakdown) are static markup, never
// rebuilt wholesale the way a slot card is, so their collapse toggle just
// flips a class in place -- no state object to keep in sync with a re-render.
document.querySelectorAll('.compare-card-toggle-btn').forEach(btn => {
  btn.addEventListener('click', () => {
    const card = btn.closest('.compare-card');
    if(!card) return;
    const collapsed = card.classList.toggle('collapsed');
    btn.innerHTML = collapsed ? '&#9656;' : '&#9662;';
    btn.title = collapsed ? 'Show this section' : 'Hide this section';
  });
});

// =====================================================================
// Data fetching -- each slot independently calls the SAME api/data.php
// the main report uses, with its own filter querystring. No backend
// changes; the endpoint doesn't know it's being compared.
// =====================================================================
function refreshSlotLookups(slot){
  const seq = ++slot.lookupsSeq;
  const params = new URLSearchParams({
    mode: 'lookups', start: shared.start, end: shared.end,
    unit: slot.unit, vehicleType: slot.vehicleType, active: shared.active,
    assetMake: slot.assetMake, assetModel: slot.assetModel, assetYear: slot.assetYear,
    engineMake: slot.engineMake, engineModel: slot.engineModel, cabType: slot.cabType,
  });
  return fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(seq !== slot.lookupsSeq || !data.ok) return;
      slot.allUnits = data.units;
      slot.lookups = data; // cache full response so add/remove elsewhere can restore without a refetch
      applySlotLookupsToDOM(slot);
    })
    .catch(err => console.error(err));
}
// Every filter field on a slot is an array now ([] = "All"); passed straight
// through to URLSearchParams without an explicit join(',') -- Array's own
// toString() already comma-joins, which is exactly the format
// api/data.php's fuelrpt_multi() expects, and [] stringifies to '' (its own
// "no filter" case too).
function slotParams(slot, extra){
  return new URLSearchParams(Object.assign({
    start: shared.start, end: shared.end, unit: slot.unit, vehicleType: slot.vehicleType, active: shared.active,
    assetMake: slot.assetMake, assetModel: slot.assetModel, assetYear: slot.assetYear,
    engineMake: slot.engineMake, engineModel: slot.engineModel, cabType: slot.cabType,
  }, extra || {}));
}
function fetchSlotStats(slot){
  const seq = ++slot.statsSeq;
  const params = slotParams(slot, { group: 'none', page: 1 });
  return fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(seq !== slot.statsSeq) return;
      slot.stats = data.ok ? data.stats : null;
      renderSlotPreview(slot);
      renderStatsTable();
    })
    .catch(err => { console.error(err); slot.stats = null; renderStatsTable(); });
}
function fetchSlotTrend(slot){
  const seq = ++slot.trendSeq;
  const params = slotParams(slot, { mode: 'trend' });
  return fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(seq !== slot.trendSeq) return;
      slot.trendMonths = data.ok ? data.months : [];
      renderChart();
    })
    .catch(err => { console.error(err); slot.trendMonths = []; renderChart(); });
}
function fetchAllSlots(){
  slots.forEach(slot => {
    refreshSlotLookups(slot).then(() => fetchSlotStats(slot));
    fetchSlotTrend(slot);
    invalidateSlotBreakdown(slot);
  });
}

// =====================================================================
// Truck-by-Truck Breakdown -- one level deeper than the rest of this page:
// once a comparison narrows things to (say) one Make, "are all the trucks
// of that Make performing about the same, or is one dragging the average
// down?" This calls the SAME group=unit breakdown the main report's "By
// Unit" grouping uses, but for ONE selected comparison at a time (a
// dropdown, not all comparisons at once -- see file-header comment).
// Sorting is done client-side against the cached rows so re-sorting (or
// switching between Distance/Fuel/Fuel Economy) never needs a re-fetch;
// only an actual filter/date-range change invalidates the cache.
// =====================================================================
const UNIT_BREAKDOWN_COLS = [
  { key: 'label',    label: 'Unit',   align: 'left' },
  { key: 'rows',     label: 'Months' },
  { key: 'distance', label: () => distLabel() },
  { key: 'fuel',     label: () => fuelLabel() },
  { key: 'economy',  label: () => economyLabel() },
  { key: 'cost',     label: 'Cost (Internal)' },
  { key: 'costBroker', label: 'Cost (Broker)' },
  { key: 'diffExtInt',  label: 'Ext − Int' },
  { key: 'diffCombInt', label: 'Comb − Int' },
  { key: 'diffCombExt', label: 'Comb − Ext' },
  { key: 'first',    label: 'First Period' },
  { key: 'last',     label: 'Last Period' },
];
function invalidateSlotBreakdown(slot){
  slot.unitBreakdown = null;
  slot.unitBreakdownTotalGroups = 0;
  slot.breakdownDetailCache = {}; // stale once filters/date range change -- keyed by unit value only
  // The Totals table / Trend chart's own "exclude 0-value months" recompute
  // (ensureSlotZeroExcludedAgg) is built from this same per-truck monthly
  // data, so it goes stale right along with it.
  slot.zeroExcludedAgg = null;
  slot.zeroExcludedAggPromise = null;
  slot.zeroExcludedAggSeq++;
  // Re-renders both panels; the one(s) NOT showing this slot just repaint
  // their already-loaded data unchanged -- cheap, and simpler than tracking
  // which of the two panels (if either) currently shows it.
  renderUnitBreakdown();
  renderStatsTable();
  renderChart();
}
function leafDistVal(r){ return shared.distanceUnit === 'km' ? r.totalKm : r.totalMiles; }
function leafFuelVal(r){ return shared.fuelUnit === 'l' ? r.totalLitres : r.totalGallons; }
function leafEconomyVal(r){ return shared.economyUnit === 'l100km' ? r.fuelEconomyL100km : r.fuelEconomyMpg; }
function syncUnitBreakdownSelect(){
  if(!slots.some(s => s.id === unitBreakdownSlotIdA)){
    unitBreakdownSlotIdA = slots.length ? slots[0].id : null;
  }
  if(!slots.some(s => s.id === unitBreakdownSlotIdB)){
    unitBreakdownSlotIdB = slots.length > 1 ? slots[1].id : (slots.length ? slots[0].id : null);
  }
  const optionsHTML = slots.map(s => `<option value="${s.id}">${esc(s.label)}</option>`).join('');
  const selA = document.getElementById('unitBreakdownSelectA');
  const selB = document.getElementById('unitBreakdownSelectB');
  selA.innerHTML = optionsHTML;
  selB.innerHTML = optionsHTML;
  selA.disabled = !slots.length;
  selB.disabled = !slots.length;
  if(unitBreakdownSlotIdA !== null) selA.value = unitBreakdownSlotIdA;
  if(unitBreakdownSlotIdB !== null) selB.value = unitBreakdownSlotIdB;
  renderUnitBreakdown();
}
document.getElementById('unitBreakdownSelectA').addEventListener('change', e => {
  unitBreakdownSlotIdA = e.target.value ? Number(e.target.value) : null;
  renderUnitBreakdownPanel('A');
});
document.getElementById('unitBreakdownSelectB').addEventListener('change', e => {
  unitBreakdownSlotIdB = e.target.value ? Number(e.target.value) : null;
  renderUnitBreakdownPanel('B');
});
function bindUnitBreakdownHeadSort(panel){
  document.getElementById('unitBreakdownHead' + panel).addEventListener('click', e => {
    const th = e.target.closest('th[data-sort]');
    if(!th) return;
    const key = th.dataset.sort;
    const sort = unitBreakdownSortFor(panel);
    if(sort.key === key){
      setUnitBreakdownSort(panel, { key, dir: sort.dir === 'ASC' ? 'DESC' : 'ASC' });
    } else {
      setUnitBreakdownSort(panel, { key, dir: key === 'economy' ? 'DESC' : 'ASC' }); // best-performing truck first by default
    }
    renderUnitBreakdownPanel(panel);
  });
}
bindUnitBreakdownHeadSort('A');
bindUnitBreakdownHeadSort('B');
document.getElementById('unitBreakdownMinMonths').addEventListener('input', e => {
  const v = parseInt(e.target.value, 10);
  unitBreakdownMinMonths = (isNaN(v) || v < 0) ? 0 : v;
  renderUnitBreakdown();
});
document.getElementById('unitBreakdownExcludeZeroMonths').addEventListener('change', e => {
  unitBreakdownExcludeZeroMonths = e.target.checked;
  renderUnitBreakdown();
  renderStatsTable();
  renderChart();
});
function fetchUnitBreakdown(slot){
  const seq = ++slot.breakdownSeq;
  const params = slotParams(slot, { group: 'unit', page: 1 });
  return fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(seq !== slot.breakdownSeq) return;
      slot.unitBreakdown = data.ok ? data.groups : [];
      slot.unitBreakdownTotalGroups = data.ok ? data.totalGroups : 0;
      renderUnitBreakdown(); // whichever panel(s) show this slot pick it up
    })
    .catch(err => {
      console.error(err);
      slot.unitBreakdown = [];
      slot.unitBreakdownTotalGroups = 0;
      renderUnitBreakdown();
    });
}
function unitBreakdownCompareValue(g, key){
  switch(key){
    case 'label': {
      const n = parseFloat(g.label);
      return isNaN(n) ? String(g.label) : n;
    }
    case 'rows': return g.rowCount;
    case 'distance': return distVal(g);
    case 'fuel': return fuelVal(g);
    case 'economy': return economyVal(g);
    // Unpriced (null) costs sort below every priced one, in both directions --
    // "no pricing data" isn't the same as "$0", so it shouldn't win a DESC sort. Same
    // treatment for a diff that can't be computed (either side unpriced).
    case 'cost': return g.totalCostInternal != null ? g.totalCostInternal : -Infinity;
    case 'costBroker': return g.totalCostBroker != null ? g.totalCostBroker : -Infinity;
    case 'diffExtInt': return (g.totalCostExternal != null && g.totalCostInternal != null) ? g.totalCostExternal - g.totalCostInternal : -Infinity;
    case 'diffCombInt': return (g.totalCostCombined != null && g.totalCostInternal != null) ? g.totalCostCombined - g.totalCostInternal : -Infinity;
    case 'diffCombExt': return (g.totalCostCombined != null && g.totalCostExternal != null) ? g.totalCostCombined - g.totalCostExternal : -Infinity;
    case 'first': return g.firstPeriod || '';
    case 'last': return g.lastPeriod || '';
    default: return 0;
  }
}
function sortedUnitBreakdown(rows, sort){
  const key = sort.key;
  const list = rows.slice();
  list.sort((a, b) => {
    const av = unitBreakdownCompareValue(a, key);
    const bv = unitBreakdownCompareValue(b, key);
    if(av < bv) return -1;
    if(av > bv) return 1;
    return 0;
  });
  if(sort.dir === 'DESC') list.reverse();
  return list;
}
function renderUnitBreakdownHead(panel){
  const thead = document.getElementById('unitBreakdownHead' + panel);
  const sort = unitBreakdownSortFor(panel);
  thead.innerHTML = '<tr>' + UNIT_BREAKDOWN_COLS.map(c => {
    const label = typeof c.label === 'function' ? c.label() : c.label;
    const alignStyle = c.align === 'left' ? ' style="text-align:left;"' : '';
    return `<th data-sort="${esc(c.key)}"${alignStyle}>${esc(label)}</th>`;
  }).join('') + '</tr>';
  [...thead.querySelectorAll('th')].forEach(th => {
    th.classList.remove('sorted', 'asc');
    if(th.dataset.sort === sort.key){
      th.classList.add('sorted');
      if(sort.dir === 'ASC') th.classList.add('asc');
    }
  });
}
function unitBreakdownRowHTML(slot, g, minEcon, maxEcon){
  const econRaw = economyVal(g);
  const span = maxEcon - minEcon;
  const hasEcon = econRaw !== null && econRaw !== undefined && !isNaN(econRaw);
  const pct = hasEcon && span > 0 ? Math.max(4, Math.round(((econRaw - minEcon) / span) * 100)) : (hasEcon ? 100 : 0);
  const key = esc(String(g.label));
  return `
    <tr class="ub-row" data-unit="${key}">
      <td><span class="chevron">&#9656;</span>Unit ${esc(g.label)}</td>
      <td>${g.rowCount.toLocaleString()}</td>
      <td>${fmtNum(distVal(g), 0)}</td>
      <td>${fmtNum(fuelVal(g), 0)}</td>
      <td>
        <div class="economy-bar-wrap">
          <div class="economy-bar-track"><div class="economy-bar-fill" style="width:${pct}%; background:${slotColor(slot)};"></div></div>
          <span>${fmtNum(econRaw, 2)}</span>
        </div>
      </td>
      <td>${fmtCost(g.totalCostInternal, g.unpricedLitresInternal)}</td>
      <td>${fmtCost(g.totalCostBroker, g.unpricedLitresBroker)}</td>
      <td>${fmtCostDiff(g.totalCostExternal, g.totalCostInternal)}</td>
      <td>${fmtCostDiff(g.totalCostCombined, g.totalCostInternal)}</td>
      <td>${fmtCostDiff(g.totalCostCombined, g.totalCostExternal)}</td>
      <td>${esc(formatPeriodLabel(g.firstPeriod))}</td>
      <td>${esc(formatPeriodLabel(g.lastPeriod))}</td>
    </tr>
    <tr class="ub-detail-row" data-detail-for="${key}" style="display:none;">
      <td colspan="12"><div class="ub-detail-wrap"></div></td>
    </tr>
  `;
}
// ---- Expand a unit row to its individual monthly FuelTaxData rows, via the
// SAME mode=group_detail endpoint the main report's group-row expand uses
// (group=unit has no further FUEL_DRILL_CHAINS level, so it goes straight to
// leaf/month rows). Cached per-slot per-unit so re-toggling never re-fetches;
// invalidateSlotBreakdown() clears the cache when filters/date range change.
function renderUnitDetailInto(wrapEl, data){
  if(!data.rows.length){
    wrapEl.innerHTML = '<div class="ub-detail-empty">No fuel tax rows found for this truck.</div>';
    return;
  }
  // When "Exclude 0-value months" is on, tag the same months here that got
  // dropped from this truck's re-totaled row above, so it's clear WHICH
  // months were excluded, not just that some were.
  const rowsHTML = data.rows.map(r => {
    const outlier = unitBreakdownExcludeZeroMonths && isOutlierMonth(r);
    return `
    <tr${outlier ? ' class="ub-outlier-month"' : ''}>
      <td style="text-align:left;">${esc(formatPeriodLabel(r.periodStart))}${outlier ? ' <span class="ub-outlier-tag">excluded</span>' : ''}</td>
      <td>${fmtNum(leafDistVal(r), 0)}</td>
      <td>${fmtNum(leafFuelVal(r), 0)}</td>
      <td>${fmtNum(leafEconomyVal(r), 2)}</td>
      <td>${fmtCost(r.totalCostInternal, r.unpricedLitresInternal)}</td>
      <td>${fmtCost(r.totalCostBroker, r.unpricedLitresBroker)}</td>
      <td>${fmtCostDiff(r.totalCostExternal, r.totalCostInternal)}</td>
      <td>${fmtCostDiff(r.totalCostCombined, r.totalCostInternal)}</td>
      <td>${fmtCostDiff(r.totalCostCombined, r.totalCostExternal)}</td>
    </tr>
  `;
  }).join('');
  let html = `
    <table>
      <thead><tr>
        <th style="text-align:left;">Period</th>
        <th>${esc(distLabel())}</th>
        <th>${esc(fuelLabel())}</th>
        <th>${esc(economyLabel())}</th>
        <th>Cost</th>
        <th>Cost (Broker)</th>
        <th>Ext &minus; Int</th>
        <th>Comb &minus; Int</th>
        <th>Comb &minus; Ext</th>
      </tr></thead>
      <tbody>${rowsHTML}</tbody>
    </table>
  `;
  if(data.truncated){
    html += `<div class="ub-detail-note">Showing the first ${data.rows.length.toLocaleString()} of ${data.totalInGroup.toLocaleString()} rows.</div>`;
  }
  wrapEl.innerHTML = html;
}
// Fetches (or reuses the cache for) one truck's monthly leaf rows. Used both
// by the row-expand toggle below (DOM-facing) and by the "Exclude 0-value
// months" recompute in renderUnitBreakdown (headless -- no wrapEl, just data).
function fetchUnitDetailRaw(slot, unitValue){
  const key = String(unitValue);
  if(slot.breakdownDetailCache[key]) return Promise.resolve(slot.breakdownDetailCache[key]);
  const params = slotParams(slot, {
    mode: 'group_detail', group: 'unit', groupPath: JSON.stringify([{ type: 'unit', value: unitValue }]),
  });
  return fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(data.ok) slot.breakdownDetailCache[key] = data;
      return data;
    });
}
function toggleUnitBreakdownRow(slot, unitValue, row, panel){
  const key = String(unitValue);
  // Scoped to this panel's own tbody -- the two panels can show overlapping
  // trucks (the same unit number can appear in both comparisons' breakdowns),
  // so a page-wide selector would risk toggling the wrong panel's row.
  const tbody = document.getElementById('unitBreakdownBody' + panel);
  const detailRow = tbody.querySelector(`.ub-detail-row[data-detail-for="${CSS.escape(key)}"]`);
  if(!detailRow) return;
  const opening = detailRow.style.display === 'none';
  detailRow.style.display = opening ? 'table-row' : 'none';
  row.classList.toggle('expanded', opening);
  if(!opening) return;
  const wrapEl = detailRow.querySelector('.ub-detail-wrap');
  if(slot.breakdownDetailCache[key]){
    renderUnitDetailInto(wrapEl, slot.breakdownDetailCache[key]);
    return;
  }
  wrapEl.innerHTML = '<div class="ub-detail-loading">Loading…</div>';
  fetchUnitDetailRaw(slot, unitValue)
    .then(data => {
      if(!data.ok){
        wrapEl.innerHTML = `<div class="ub-detail-note">Couldn't load: ${esc(data.error || 'unknown error')}</div>`;
        return;
      }
      renderUnitDetailInto(wrapEl, data);
    })
    .catch(err => {
      console.error(err);
      wrapEl.innerHTML = '<div class="ub-detail-note">Couldn’t load.</div>';
    });
}
function bindUnitBreakdownBodyClicks(panel){
  document.getElementById('unitBreakdownBody' + panel).addEventListener('click', e => {
    const row = e.target.closest('tr.ub-row');
    if(!row) return;
    const slot = findSlot(unitBreakdownSlotIdFor(panel));
    if(!slot) return;
    toggleUnitBreakdownRow(slot, row.dataset.unit, row, panel);
  });
}
bindUnitBreakdownBodyClicks('A');
bindUnitBreakdownBodyClicks('B');
// Renders BOTH side-by-side panels. Called after anything that could affect
// either one (a slot's data changing, the outlier filters, sort, etc.) --
// simpler and cheap enough than tracking which panel(s) a given change
// actually touches.
function renderUnitBreakdown(){
  renderUnitBreakdownPanel('A');
  renderUnitBreakdownPanel('B');
}
function renderUnitBreakdownPanel(panel){
  const slot = findSlot(unitBreakdownSlotIdFor(panel));
  const titleEl = document.getElementById('unitBreakdownTitle' + panel);
  const msgEl = document.getElementById('unitBreakdownMessage' + panel);
  const table = document.getElementById('unitBreakdownTable' + panel);
  const noteEl = document.getElementById('unitBreakdownNote' + panel);
  titleEl.textContent = slot ? slot.label : ' ';
  if(!slot){
    msgEl.textContent = 'Add a comparison above to see its trucks broken out.';
    msgEl.style.display = ''; table.style.display = 'none'; noteEl.style.display = 'none';
    return;
  }
  if(slot.unitBreakdown === null){
    msgEl.textContent = 'Loading…';
    msgEl.style.display = ''; table.style.display = 'none'; noteEl.style.display = 'none';
    fetchUnitBreakdown(slot);
    return;
  }
  if(!slot.unitBreakdown.length){
    msgEl.textContent = 'No fuel tax rows for the current filters -- try widening the date range or adjusting this comparison.';
    msgEl.style.display = ''; table.style.display = 'none'; noteEl.style.display = 'none';
    return;
  }
  // Outlier filter #1: hide trucks with fewer months of data than the Min
  // months control -- a truck with only one (often partial) month can show
  // a Fuel Economy that isn't representative. Applied client-side against
  // the already-cached rows, same as sorting, so adjusting it never re-fetches.
  const allRows = slot.unitBreakdown;
  const monthCountFiltered = unitBreakdownMinMonths > 0
    ? allRows.filter(g => g.rowCount >= unitBreakdownMinMonths)
    : allRows;
  if(!monthCountFiltered.length){
    msgEl.textContent = `All ${allRows.length} truck${allRows.length === 1 ? '' : 's'} in this comparison have fewer than ${unitBreakdownMinMonths} months of data -- lower Min months to see them.`;
    msgEl.style.display = ''; table.style.display = 'none'; noteEl.style.display = 'none';
    return;
  }

  if(!unitBreakdownExcludeZeroMonths){
    finishRenderUnitBreakdown(panel, slot, allRows, monthCountFiltered, monthCountFiltered);
    return;
  }

  // Outlier filter #2: re-total each visible truck from only its "complete"
  // months (both Miles and Gallons > 0), which needs that truck's monthly
  // leaf rows -- the same ones the row-expand feature fetches, reused here
  // (and cached there) so toggling this on doesn't re-fetch trucks the user
  // already expanded. Waits on every visible truck's detail before
  // re-rendering, since the Economy bar's min/max scale depends on all of
  // them being recomputed together, not one at a time.
  msgEl.textContent = 'Loading…';
  msgEl.style.display = ''; table.style.display = 'none'; noteEl.style.display = 'none';
  const requestToken = slot.unitBreakdown; // identity check: bail if invalidated mid-flight
  Promise.all(monthCountFiltered.map(g => fetchUnitDetailRaw(slot, g.label)))
    .then(details => {
      if(slot.unitBreakdown !== requestToken) return; // stale -- this slot's data changed underneath us
      if(!unitBreakdownExcludeZeroMonths) return; // toggled off while this was in flight
      const recomputed = monthCountFiltered.map((g, i) => {
        const detail = details[i];
        const monthRows = (detail && detail.ok) ? detail.rows : [];
        return recomputeTruckFromMonths(g, monthRows);
      });
      // A truck can drop below Min months once its 0-value months no longer
      // count, so the threshold is re-applied against the recomputed counts.
      const finalRows = unitBreakdownMinMonths > 0
        ? recomputed.filter(g => g.rowCount >= unitBreakdownMinMonths)
        : recomputed;
      if(!finalRows.length){
        msgEl.textContent = `Every truck in this comparison has fewer than ${unitBreakdownMinMonths} months of data once 0-value months are excluded -- lower Min months or turn that off to see them.`;
        msgEl.style.display = ''; table.style.display = 'none'; noteEl.style.display = 'none';
        return;
      }
      finishRenderUnitBreakdown(panel, slot, allRows, monthCountFiltered, finalRows);
    })
    .catch(err => {
      console.error(err);
      if(slot.unitBreakdown !== requestToken) return;
      msgEl.textContent = 'Could not load monthly detail to exclude 0-value months.';
      msgEl.style.display = ''; table.style.display = 'none'; noteEl.style.display = 'none';
    });
}
// Shared tail of renderUnitBreakdownPanel: actually paints the table once the
// display rows are settled -- either monthCountFiltered directly (outlier
// filter #2 off) or the recomputed-and-re-filtered set (outlier filter #2 on).
function finishRenderUnitBreakdown(panel, slot, allRows, monthCountFiltered, displayRows){
  const msgEl = document.getElementById('unitBreakdownMessage' + panel);
  const table = document.getElementById('unitBreakdownTable' + panel);
  const noteEl = document.getElementById('unitBreakdownNote' + panel);
  msgEl.style.display = 'none';
  table.style.display = '';
  renderUnitBreakdownHead(panel);
  const rows = sortedUnitBreakdown(displayRows, unitBreakdownSortFor(panel));
  const econVals = rows.map(g => economyVal(g)).filter(v => v !== null && v !== undefined && !isNaN(v));
  const minEcon = econVals.length ? Math.min(...econVals) : 0;
  const maxEcon = econVals.length ? Math.max(...econVals) : 0;
  document.getElementById('unitBreakdownBody' + panel).innerHTML = rows.map(g => unitBreakdownRowHTML(slot, g, minEcon, maxEcon)).join('');

  const notes = [];
  const hiddenByMinMonths = allRows.length - monthCountFiltered.length;
  if(hiddenByMinMonths > 0){
    notes.push(`${hiddenByMinMonths} truck${hiddenByMinMonths === 1 ? '' : 's'} hidden (fewer than ${unitBreakdownMinMonths} months of data)`);
  }
  if(unitBreakdownExcludeZeroMonths){
    const droppedAfterExclusion = monthCountFiltered.length - displayRows.length;
    if(droppedAfterExclusion > 0){
      notes.push(`${droppedAfterExclusion} more truck${droppedAfterExclusion === 1 ? '' : 's'} hidden once 0-value months were excluded`);
    }
    const totalExcludedMonths = displayRows.reduce((s, g) => s + (g.excludedMonths || 0), 0);
    if(totalExcludedMonths > 0){
      notes.push(`${totalExcludedMonths} 0-value month${totalExcludedMonths === 1 ? '' : 's'} excluded from the totals below`);
    }
  }
  if(slot.unitBreakdownTotalGroups > allRows.length){
    notes.push(`showing ${allRows.length} of ${slot.unitBreakdownTotalGroups} trucks matching this comparison — narrow its filters to bring the rest into view`);
  }
  if(notes.length){
    noteEl.textContent = notes.join('; ') + '.';
    noteEl.style.display = '';
  } else {
    noteEl.style.display = 'none';
  }
}

// =====================================================================
// Comparison stats table
// =====================================================================
function renderStatsTable(){
  const wrap = document.getElementById('compareStatsWrap');
  if(!slots.length){ wrap.innerHTML = '<div class="empty-state">Add a comparison to see totals.</div>'; return; }
  const rows = [
    ['Units', s => s ? s.unitCount.toLocaleString() : '&mdash;'],
    ['Unit / Months', s => s ? s.rowCount.toLocaleString() : '&mdash;'],
    ['Months Covered', s => s ? s.periodCount.toLocaleString() : '&mdash;'],
    [`Total ${distLabel()}`, s => s ? fmtNum(distVal(s), 0) : '&mdash;'],
    [`Total ${fuelLabel()}`, s => s ? fmtNum(fuelVal(s), 0) : '&mdash;'],
    [`Avg Economy (${economyLabel()})`, s => s ? fmtNum(economyVal(s), 2) : '&mdash;'],
    ['Total Fuel Cost (Internal)', s => s ? fmtCost(s.totalCostInternal, s.unpricedLitresInternal) : '&mdash;'],
    ['Total Fuel Cost (Broker)', s => s ? fmtCost(s.totalCostBroker, s.unpricedLitresBroker) : '&mdash;'],
    [avgPriceLabel(), s => { const v = s ? avgPriceToDisplay(s.avgPricePerLitre) : null; return v != null ? '$' + v.toFixed(4) : '&mdash;'; }],
    [avgCostPerDistLabel(), s => { const v = s ? avgCostPerDistToDisplay(s) : null; return v != null ? '$' + v.toFixed(4) : '&mdash;'; }],
    // How much the period's total cost would differ under one mode vs another.
    ['External − Internal', s => s ? fmtCostDiff(s.totalCostExternal, s.totalCostInternal) : '&mdash;'],
    ['Combined − Internal', s => s ? fmtCostDiff(s.totalCostCombined, s.totalCostInternal) : '&mdash;'],
    ['Combined − External', s => s ? fmtCostDiff(s.totalCostCombined, s.totalCostExternal) : '&mdash;'],
  ];
  const head = `<tr><th style="text-align:left;">Metric</th>${slots.map(s => `<th><span class="slot-dot" style="background:${slotColor(s)};"></span>${esc(s.label)}</th>`).join('')}</tr>`;
  const body = rows.map(([label, fn]) => `<tr><td>${esc(label)}</td>${slots.map(s => `<td>${fn(effectiveStats(s))}</td>`).join('')}</tr>`).join('');
  wrap.innerHTML = `<table><thead>${head}</thead><tbody>${body}</tbody></table>`;
}

// =====================================================================
// Comparison trend chart -- one line per slot (not per metric, since
// identity here is "which comparison", not "which measurement").
// =====================================================================
let compareChartInstance = null;
function setChartMessage(msg){
  const msgEl = document.getElementById('compareChartMessage');
  const canvas = document.getElementById('compareChartCanvas');
  if(msg){ msgEl.textContent = msg; msgEl.style.display = ''; canvas.style.display = 'none'; }
  else { msgEl.style.display = 'none'; canvas.style.display = ''; }
}
function renderChart(){
  const canvas = document.getElementById('compareChartCanvas');
  if(!canvas) return;
  if(typeof Chart === 'undefined'){
    setChartMessage('Chart library failed to load (the local copy at assets/vendor/chart.umd.min.js) -- check that the file is on the server, then reload the page.');
    return;
  }
  if(compareChartInstance){ compareChartInstance.destroy(); compareChartInstance = null; }

  const loadedSlots = slots.filter(s => Array.isArray(s.trendMonths));
  if(!loadedSlots.length || loadedSlots.every(s => !effectiveTrendMonths(s).length)){
    setChartMessage(slots.length ? 'No fuel tax rows for the current filters -- try widening the date range or adjusting a comparison.' : 'Add a comparison to see a trend.');
    return;
  }
  setChartMessage(null);

  // Slots can cover different sets of months (different units/date coverage),
  // so the x-axis is the union of every slot's months, sorted -- each slot's
  // line just has a gap wherever it has no data for that month.
  const monthSet = new Set();
  slots.forEach(s => effectiveTrendMonths(s).forEach(m => monthSet.add(m.month)));
  const months = [...monthSet].sort();
  const labels = months.map(shortMonthLabel);

  const metricDef = METRIC_DEFS[shared.metric];
  const datasets = slots.map(slot => {
    const byMonth = {};
    effectiveTrendMonths(slot).forEach(m => { byMonth[m.month] = m; });
    const data = months.map(mo => byMonth[mo] ? metricDef.getVal(byMonth[mo]) : null);
    const color = slotColor(slot);
    return {
      label: slot.label,
      data,
      spanGaps: true,
      borderColor: color,
      backgroundColor: color,
      borderWidth: 2,
      pointRadius: 3,
      pointHoverRadius: 5,
      tension: 0.15,
    };
  });

  try {
    compareChartInstance = new Chart(canvas, {
      type: 'line',
      data: { labels, datasets },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: { display: true, position: 'top', labels: { color: '#1b2430', font: { size: 11 } } },
          tooltip: {
            callbacks: {
              label: ctx => `${ctx.dataset.label}: ${ctx.parsed.y === null ? 'no data' : (metricDef.prefix || '') + fmtNum(ctx.parsed.y, metricDef.decimals).replace(/&mdash;/, '—')}`,
            },
          },
        },
        scales: {
          x: { grid: { color: '#efece2' }, ticks: { color: '#6b7686', font: { size: 10 } } },
          y: {
            grid: { color: '#efece2' },
            ticks: { color: '#6b7686', font: { size: 10 } },
            title: { display: true, text: `${metricDef.title} (${metricDef.getLabel()})`, color: '#6b7686', font: { size: 10 } },
          },
        },
      },
    });
  } catch(err) {
    console.error(err);
    setChartMessage(`Chart failed to render: ${err.message}`);
  }
}
document.getElementById('compareMetricSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON' || !e.target.dataset.metric) return;
  shared.metric = e.target.dataset.metric;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  renderChart();
});

// =====================================================================
// Shared controls (date range, display units)
// =====================================================================
// ---- Date Selections (Year/Custom Range/Month/Quarter) ----
document.getElementById('yearSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON' || !e.target.dataset.year) return;
  dateRangeActive = false;
  document.getElementById('dateRangeBox').style.display = 'none';
  document.getElementById('customRangeBtn').classList.remove('active');
  currentYear = e.target.dataset.year;
  [...document.getElementById('yearSeg').children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  updateMonthQuarterEnabled();
  const r = computeSelectedRange();
  applyDateRange(r.start, r.end);
});
document.getElementById('customRangeBtn').addEventListener('click', () => {
  const box = document.getElementById('dateRangeBox');
  box.style.display = box.style.display === 'none' ? 'flex' : 'none';
});
document.getElementById('applyRangeBtn').addEventListener('click', () => {
  const s = document.getElementById('startDateInput').value;
  const en = document.getElementById('endDateInput').value;
  if(!s || !en) return;
  dateRangeActive = true;
  currentMonth = 'all'; currentQuarter = 'all';
  document.getElementById('monthSelect').value = 'all';
  document.getElementById('quarterSelect').value = 'all';
  updateMonthQuarterEnabled();
  [...document.getElementById('yearSeg').children].forEach(b => b.classList.remove('active'));
  document.getElementById('customRangeBtn').classList.add('active');
  applyDateRange(s, en);
});
document.getElementById('cancelRangeBtn').addEventListener('click', () => {
  document.getElementById('dateRangeBox').style.display = 'none';
  if(dateRangeActive){
    dateRangeActive = false;
    document.getElementById('customRangeBtn').classList.remove('active');
    const thisYear = String(new Date().getUTCFullYear());
    document.querySelector(`#yearSeg button[data-year="${thisYear}"]`).classList.add('active');
    currentYear = thisYear;
    updateMonthQuarterEnabled();
    const r = computeSelectedRange();
    applyDateRange(r.start, r.end);
  }
});
document.getElementById('monthSelect').addEventListener('change', e => {
  currentMonth = e.target.value;
  if(currentMonth !== 'all'){
    currentQuarter = 'all';
    document.getElementById('quarterSelect').value = 'all';
  }
  const r = computeSelectedRange();
  applyDateRange(r.start, r.end);
});
document.getElementById('quarterSelect').addEventListener('change', e => {
  currentQuarter = e.target.value;
  if(currentQuarter !== 'all'){
    currentMonth = 'all';
    document.getElementById('monthSelect').value = 'all';
  }
  const r = computeSelectedRange();
  applyDateRange(r.start, r.end);
});
function applyDateRange(start, end){
  shared.start = start; shared.end = end;
  document.getElementById('startDateInput').value = start;
  document.getElementById('endDateInput').value = end;
  fetchAllSlots();
}
document.getElementById('activeSeg').addEventListener('click', e => {
  const b = e.target.closest('button'); if(!b) return;
  [...document.getElementById('activeSeg').children].forEach(x => x.classList.toggle('active', x === b));
  shared.active = b.dataset.active;
  fetchAllSlots();   // every comparison is re-queried with the new Unit Status
});
document.getElementById('distanceUnitSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  shared.distanceUnit = e.target.dataset.unit;
  renderStatsTable();
  renderChart();
  renderUnitBreakdown();
});
document.getElementById('fuelUnitSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  shared.fuelUnit = e.target.dataset.unit;
  renderStatsTable();
  renderChart();
  renderUnitBreakdown();
});
document.getElementById('economyUnitSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  shared.economyUnit = e.target.dataset.unit;
  renderStatsTable();
  renderChart();
  renderUnitBreakdown();
});

// ---- Init ----
// Set the shared date range before the first renderSlots() call -- it
// triggers syncUnitBreakdownSelect() -> renderUnitBreakdown(), which fetches
// immediately for a freshly-loaded slot, and that fetch should carry a real
// date range rather than firing once with none and once (via fetchAllSlots
// below) with the real one.
setupYearButtons();
updateMonthQuarterEnabled();
const initialRange = computeSelectedRange();
shared.start = initialRange.start;
shared.end = initialRange.end;
document.getElementById('startDateInput').value = initialRange.start;
document.getElementById('endDateInput').value = initialRange.end;
renderSlots();
renderStatsTable();
fetchAllSlots();
</script>
</body>
</html>
