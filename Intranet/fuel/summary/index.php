<?php
/**
 * Fuel Summary Report.
 *
 * dbo.FuelTaxData (one row per Unit/Fuel Type/Month, the "Unit Tax Grid"
 * import) is the top-level, flat, sortable/paginated table -- no separate
 * flat/grouped toggle needed, since every row is already the exact grain
 * this report cares about. Clicking a row expands it inline to show the
 * dbo.FuelDetail purchases (the "Fuel Detail Report" import) that fall
 * inside that row's Unit + period window -- same expand-a-row-in-place
 * pattern Truck/Driver Reports use for their group rows, just keyed by
 * FuelTaxData.id since there's no GROUP BY here to key off instead.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('fuel-summary');
$pageTitle = 'Fuel Summary Report';
$breadcrumb = '<a href="' . BASE_URL . '/fuel/">Fuel Reporting</a> / Fuel Summary Report';
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/fuel-shell.php';
?>
<style>
  :root{
    --navy:#12233d; --navy2:#1c3457; --paper:#f5f8fc; --ink:#1b2430; --muted:#6b7686;
    --amber:#e8964a; --amber2:#c9762c; --line:#e1e6ef; --green:#3f8f5f; --green2:#2c6e46; --red:#c1443f;
  }
  *{box-sizing:border-box;}
  .controls{display:flex; flex-wrap:wrap; align-items:flex-start; gap:10px; font-family:'Helvetica Neue',Arial,sans-serif;}
  .control-stack{display:flex; flex-direction:column; gap:8px;}
  .control-group{
    display:flex; flex-direction:column; align-items:center; gap:5px; padding:6px 10px;
    border:1px solid #33507a; border-radius:8px; background:rgba(28,52,87,.35);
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
  .control-group-row.stacked{flex-direction:column; align-items:stretch; width:100%;}
  .control-group-row.stacked .month-select{max-width:none; width:100%; min-width:150px;}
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
  .month-select:focus{outline:2px solid var(--amber);}
  .cb-group-label{
    font-size:9px; text-transform:uppercase; letter-spacing:.05em; color:#9aa5bb;
    font-family:'Helvetica Neue',Arial,sans-serif; margin-bottom:1px;
  }
  /* Every multi-select filter (Unit/Owned/Make/Model/Year/Cab/Engine
     Make/Engine Model) is a scrollable checkbox list rather than a native
     <select multiple> -- same fixed height on every field. Capped to 2
     visible rows (including "All") so a long list doesn't dominate the
     panel; scroll for the rest. */
  .cb-list{
    background:var(--navy2); border:1px solid #33507a; border-radius:6px; max-height:50px; overflow-y:auto;
    padding:2px; width:100%;
  }
  /* Smaller type + tighter padding than a typical list row -- fits 3 rows
     in the same box height that used to hold 2 (the box itself, .cb-list
     above, keeps its height; only the rows inside got denser). */
  .cb-option{
    display:flex; align-items:center; gap:6px; padding:2px 8px; border-radius:4px; cursor:pointer;
    font-size:9px; line-height:1.2; font-family:'Helvetica Neue',Arial,sans-serif; color:#d8dee8;
  }
  .cb-option:hover{background:#243f66;}
  .cb-option input{margin:0; flex-shrink:0; cursor:pointer; width:11px; height:11px;}
  .cb-option-all{font-weight:700; color:#fff; border-bottom:1px solid #33507a; border-radius:0; margin-bottom:2px;}
  /* Same label+control pairing and 3-column Asset Details grid the Compare
     report uses, so both pages' filter boxes line up and read the same way. */
  .cb-field{display:block;}
  .slot-grid-3{display:grid; grid-template-columns:repeat(3, minmax(110px, 1fr)); gap:6px 10px;}
  .control-group-hint{font-size:9.5px; color:#9aa5bb; font-style:italic; margin-top:2px; text-align:center;}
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
  /* Column selector -- a small checklist popover anchored under its button, same idea as
     the Asset Selection search results dropdown. Lets the person show/hide any of the
     data columns (Distance/Fuel/Economy/the three cost modes) on the main table -- there
     are enough of them now (3 cost calculations instead of 1) that not everyone wants all
     of them visible at once. Unit/Period stay fixed (not offered here) since they're the
     row's identity, not data to toggle off. */
  .columns-popover{
    position:absolute; top:calc(100% + 6px); left:0; z-index:900;
    background:#fff; border:1px solid var(--line); border-radius:8px; box-shadow:0 6px 20px rgba(18,35,61,0.28);
    width:190px; padding:6px; font-family:'Helvetica Neue',Arial,sans-serif;
  }
  /* Lives in the table toolbar now (table-search), pinned to the right edge of that
     row -- right-aligned so the popover opens under the button instead of running off
     the right side of the page. */
  .columns-popover.right-align{ left:auto; right:0; }
  #columnsGroup.in-table-toolbar{
    margin-left:auto; flex-direction:row; align-items:center; gap:8px;
    padding:0; border:none; background:none;
  }
  #columnsGroup.in-table-toolbar .control-group-label{ display:none; }
  .columns-popover label{
    display:flex; align-items:center; gap:7px; padding:5px 8px; border-radius:5px; cursor:pointer;
    font-size:12px; color:var(--ink);
  }
  .columns-popover label:hover{background:#eef4fc;}
  .columns-popover input{margin:0; cursor:pointer;}
  .columns-popover-divider{height:1px; background:var(--line); margin:4px 2px;}

  /* Trend Chart pop-out modal -- same format as Truck Report's (and the
     Day/Week/Month Customer Summary report's) trend chart: a centered
     overlay with a navy header (eyebrow + title + metric filter + close),
     and a Chart.js canvas in the body. */
  .modal-overlay{
    position:fixed; inset:0; z-index:3000; background:rgba(18,35,61,0.55);
    display:flex; align-items:center; justify-content:center; padding:24px;
  }
  .modal-box{
    background:var(--paper); border-radius:12px; width:100%; max-width:920px; max-height:85vh;
    display:flex; flex-direction:column; box-shadow:0 12px 40px rgba(0,0,0,.35); overflow:hidden;
    /* Draggable (by its header, see the JS below) and stretchable (the browser's own
       resize handle, bottom-right corner) -- flex-shrink:0 keeps a flex-centered overlay
       from fighting a resize back down to its "natural" size, and the min/max bounds
       keep it from disappearing off-screen or growing past the viewport. */
    flex-shrink:0; resize:both; min-width:420px; min-height:320px; max-width:96vw; max-height:92vh;
  }
  .modal-header{
    display:flex; align-items:flex-start; justify-content:space-between; gap:12px;
    padding:16px 20px; background:var(--navy); color:#f2ede1; border-bottom:3px solid var(--amber);
    cursor:move; user-select:none;
  }
  .modal-eyebrow{font-size:9.5px; text-transform:uppercase; letter-spacing:.06em; color:#c8cfdb; margin-bottom:3px; font-family:'Helvetica Neue',Arial,sans-serif;}
  .modal-header h3{margin:0; font-family:'Iowan Old Style',Georgia,serif; font-size:16px; line-height:1.35; max-width:480px;}
  .modal-header-actions{display:flex; align-items:center; gap:8px; flex-wrap:wrap; justify-content:flex-end;}
  .modal-close{
    background:none; border:none; color:#f2ede1; font-size:16px; cursor:pointer; line-height:1;
    padding:4px 6px; border-radius:5px;
  }
  .modal-close:hover{background:rgba(255,255,255,.12);}
  .modal-body{padding:16px 20px; overflow-y:auto; font-family:'Helvetica Neue',Arial,sans-serif; flex:1; min-height:0; display:flex; flex-direction:column;}

  /* All 14 tiles (Distance/Fuel/Economy/3 costs/avg price/avg $-per-mile/3 cost-diffs)
     share one row -- each tile shrinks (flex:1 1 0, no fixed basis) rather than wrapping
     to a second row or scrolling sideways, with its value truncating as a last resort on
     a very narrow window rather than breaking the row onto two lines. */
  .stat-bar{display:flex; flex-wrap:nowrap; gap:0; background:#eef2f8; border-bottom:1px solid var(--line); font-family:'Helvetica Neue',Arial,sans-serif;}
  .stat{padding:5px 8px; border-right:1px solid var(--line); flex:1 1 0; min-width:78px; overflow:hidden;}
  .stat-click{cursor:pointer;}
  .stat-click:hover{background:#e4ebf5;}
  .stat .k{font-size:7.8px; text-transform:uppercase; letter-spacing:.04em; color:var(--muted);}
  .stat .v{font-size:12.5px; font-weight:700; color:var(--navy); font-family:'Iowan Old Style',Georgia,serif; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;}

  /* A rate/cost recorded on the purchase itself (FuelDetail.TotalCost/CostPerLitre) rather
     than calculated off the Fuel Pricing table -- bold with an amber tint and a left bar. */
  .actual-val{font-weight:700; background:#fdf1d8; box-shadow:inset 3px 0 0 var(--amber2, #c98a14);}
  .body{flex:1; display:flex; flex-direction:column; min-height:0; background:#fff;}
  /* Column selector visibility -- a hidden column's cells (header or body, main table or
     a nested group/leaf drill-down table, since they all share these same data-col
     markers) collapse to nothing rather than just being blanked, so the remaining
     visible columns reclaim the space. A nested detail row's own <td colspan="N"> still
     lines up correctly: hidden columns contribute zero width, so the colspan simply ends
     up spanning exactly the visible columns' combined width. */
  .hide-col-distance [data-col="distance"],
  .hide-col-fuel [data-col="fuel"],
  .hide-col-economy [data-col="economy"],
  .hide-col-costInternal [data-col="costInternal"],
  .hide-col-costPerDistInternal [data-col="costPerDistInternal"],
  .hide-col-costExternal [data-col="costExternal"],
  .hide-col-costPerDistExternal [data-col="costPerDistExternal"],
  .hide-col-costCombined [data-col="costCombined"],
  .hide-col-costPerDistCombined [data-col="costPerDistCombined"],
  .hide-col-diffExtInt [data-col="diffExtInt"],
  .hide-col-diffCombInt [data-col="diffCombInt"],
  .hide-col-diffCombExt [data-col="diffCombExt"],
  .hide-col-orderFuel [data-col="orderFuel"],
  .hide-col-ptoRebate [data-col="ptoRebate"]{
    display:none;
  }
  /* Group count (only shown when grouped -- the ungrouped row count is already the Unit / Months stat above). */
  .group-count{font-size:11.5px; color:var(--muted); font-family:'Helvetica Neue',Arial,sans-serif;}
  .table-search{
    flex-shrink:0;
    padding:8px 14px; border-bottom:1px solid var(--line); display:flex; gap:8px; flex-wrap:wrap;
    align-items:center; font-family:'Helvetica Neue',Arial,sans-serif;
  }
  .table-wrap-outer{position:relative; flex:1; min-height:0; display:flex;}
  .table-wrap{flex:1; overflow:auto;}
  table{width:auto; min-width:100%; border-collapse:collapse; font-size:12px; font-family:'Helvetica Neue',Arial,sans-serif;}
  th{
    text-align:right; padding:8px 10px; background:#f5f8fc; color:var(--navy); font-size:10px;
    text-transform:uppercase; letter-spacing:.03em; font-weight:700; position:sticky; top:0; z-index:10;
    border-bottom:1px solid var(--line); cursor:pointer; user-select:none; white-space:nowrap;
  }
  th:first-child{text-align:left; position:sticky; left:0; z-index:15; background:#f5f8fc; border-right:1px solid var(--line);}
  th:hover{background:#eef2f8;}
  th.sorted::after{content:' \25be'; color:var(--amber2);}
  th.sorted.asc::after{content:' \25b4';}
  td{padding:6px 10px; border-top:1px solid var(--line); text-align:right; white-space:nowrap;}
  td:first-child{text-align:left; white-space:normal; position:sticky; left:0; z-index:2; background:#fff; border-right:1px solid var(--line);}
  tr:hover td{background:#f1f5fb;}
  .empty-state{text-align:center; padding:60px 20px; color:var(--muted); font-size:13px;}
  .tax-row{cursor:pointer;}
  .tax-row td:first-child{display:flex; align-items:center; gap:6px; font-weight:600; color:var(--navy);}
  .tax-row .chevron{display:inline-block; width:10px; color:var(--amber2); transition:transform .12s; flex-shrink:0;}
  .tax-row.expanded .chevron{transform:rotate(90deg);}
  .tax-detail-row td{padding:0; border-top:none; background:#f8fafd; cursor:default;}
  .tax-detail-row:hover td{background:#f8fafd;}
  .tax-detail-wrap{padding:2px 10px 10px 30px;}
  .tax-detail-wrap table{width:auto; min-width:100%; table-layout:auto; font-size:11.5px; margin-top:4px; border-collapse:collapse;}
  .tax-detail-wrap th{position:static; background:#eef2f8; font-size:10px; cursor:default; padding:6px 10px; white-space:nowrap;}
  .tax-detail-wrap td{padding:5px 10px; white-space:nowrap;}
  .tax-detail-wrap td:first-child{position:static; background:none; border-right:none;}
  /* Collapsible sections inside a unit-month drill-down (Fuel purchases / Orders) -- same look as
     the Broker Chargeback report's drill-down. */
  .dsec{margin:6px 0 8px 0;}
  .dsec-head{display:flex; align-items:center; gap:6px; padding:6px 10px; background:#eef2f8; border:1px solid var(--line); border-radius:6px; cursor:pointer; user-select:none; font-weight:600; font-size:12px; color:var(--ink); font-family:'Helvetica Neue',Arial,sans-serif;}
  .dsec-head:hover{background:#e4ebf5;}
  .dsec-head .chevron{display:inline-block; font-size:10px; color:var(--amber2); transition:transform .15s ease;}
  .dsec-count{color:var(--muted); font-weight:400;}
  .dsec:not(.collapsed) > .dsec-head .chevron{transform:rotate(90deg);}
  .dsec.collapsed > .dsec-body{display:none;}
  .orders-table tr.pickup-only td{opacity:.5; font-style:italic;}
  .orders-table tfoot td{font-weight:700; border-top:2px solid var(--line);}
  .tax-detail-note{font-size:10.5px; color:var(--muted); padding:4px 2px 0; font-style:italic;}
  .tax-detail-loading{font-size:11px; color:var(--muted); padding:6px 2px; font-style:italic;}
  .tax-detail-empty{padding:8px 2px; color:var(--muted); font-size:11.5px; font-style:italic;}
  .cost-none{color:var(--muted); font-style:italic; font-size:.92em;}
  .cost-partial{color:var(--amber2); font-weight:700; cursor:help; margin-left:1px;}
  /* Cost-difference columns (External-Internal, Combined-Internal, Combined-External) --
     red when the first mode costs MORE than the second, green when it costs less, so a
     column of these reads at a glance. */
  .cost-diff-pos{color:#a33a2e;}
  .cost-diff-neg{color:#2e7d4f;}
  .group-row{cursor:pointer;}
  .group-row td:first-child{display:flex; align-items:center; gap:6px; font-weight:600; color:var(--navy);}
  .group-row .chevron{display:inline-block; width:10px; color:var(--amber2); transition:transform .12s; flex-shrink:0;}
  .group-row.expanded .chevron{transform:rotate(90deg);}
  .group-detail-row td{padding:0; border-top:none; background:#f8fafd; cursor:default;}
  .group-detail-row:hover td{background:#f8fafd;}
  .group-detail-wrap{padding:2px 10px 10px 30px;}
  .group-detail-wrap table{width:auto; min-width:100%; table-layout:auto; font-size:11.5px; margin-top:4px; border-collapse:collapse;}
  .group-detail-wrap th{position:static; background:#eef2f8; font-size:10px; cursor:default; padding:6px 10px; white-space:nowrap;}
  .group-detail-wrap td{padding:5px 10px; white-space:nowrap;}
  .group-detail-wrap td:first-child{position:static; background:none; border-right:none;}
  .pager{
    display:flex; align-items:center; justify-content:space-between; gap:10px; padding:8px 14px;
    border-top:1px solid var(--line); font-size:11px; color:var(--muted); font-family:'Helvetica Neue',Arial,sans-serif;
  }
  .pager button{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:5px;
    padding:5px 10px; font-size:11px; cursor:pointer; font-family:inherit;
  }
  .pager button:disabled{opacity:.4; cursor:default;}
  .loading-veil{position:absolute; inset:0; background:rgba(255,255,255,.6); z-index:50; display:none;}
  .loading-veil.active{display:block;}
  .loading-toast{
    position:fixed; left:50%; bottom:22px; transform:translateX(-50%) translateY(12px);
    background:var(--navy); color:#f2ede1; padding:9px 16px; border-radius:999px;
    border:1px solid var(--amber); box-shadow:0 6px 18px rgba(18,35,61,.35);
    font-family:'Helvetica Neue',Arial,sans-serif; font-size:12px; display:flex; align-items:center; gap:9px;
    z-index:3000; opacity:0; pointer-events:none; transition:opacity .15s ease, transform .15s ease;
  }
  .asset-search{position:relative; font-family:'Helvetica Neue',Arial,sans-serif; width:100%;}
  .asset-search-input{
    background:#0e1a2e; color:#f2ede1; border:1px solid #33507a; border-radius:6px;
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
  .asset-result-item:hover{background:#eef4fc;}
  .asset-result-name{font-weight:700; font-size:12px; color:var(--navy); font-family:'Iowan Old Style',Georgia,serif;}
  .asset-result-empty{padding:10px 12px; font-size:11px; color:var(--muted); font-style:italic;}
  .loading-toast.visible{opacity:1; transform:translateX(-50%) translateY(0);}
  .loading-toast-spinner{
    width:12px; height:12px; border-radius:50%; border:2px solid rgba(242,237,225,.35);
    border-top-color:var(--amber); animation:loading-toast-spin .7s linear infinite; flex-shrink:0;
  }
  @keyframes loading-toast-spin{ to{ transform:rotate(360deg); } }
  /* ---- fuel shell: light filter panel, pills and a table card like the other Fuel pages ---- */
  #fsFilters{background:var(--panel,#fff); border:1px solid var(--line,#e1e6ef); border-radius:10px; padding:8px 12px; flex:none; position:relative;}
  #fsFilters.collapsed{display:none;}
  #fsFilters .control-group{border:1px solid var(--line); background:#f8fafd;}
  .control-group-label, .cb-group-label, .control-group-hint, .date-range-sep{color:var(--muted);}
  .seg{border-color:var(--line);} .seg button{background:#fff; color:var(--ink); border-right-color:var(--line);} .seg button.active{background:var(--navy); color:#fff;} .seg button:hover:not(.active){background:#eef4fc;}
  .month-select, .small-btn, .pager button, .date-range-box, .cb-list{background:#fff; color:var(--ink); border-color:var(--line);}
  .cb-option{color:var(--ink);} .cb-option:hover{background:#eef4fc;} .cb-option-all{color:var(--navy); border-bottom-color:var(--line);}
  .date-input, .asset-search-input{background:#fff; color:var(--ink); border-color:var(--line); color-scheme:light;} .asset-search-input::placeholder{color:var(--muted);}
  #fsStats{display:grid !important; grid-template-columns:repeat(auto-fit,minmax(110px,1fr)); gap:6px !important; background:none !important; border:0 !important; margin:0 !important; padding:0 !important; height:auto !important; min-height:0 !important; align-content:start;}
  #fsStats .stat{padding:3px 8px 4px !important; min-width:0 !important; height:auto !important; min-height:0 !important; flex:none !important; overflow:visible !important;}
  #fsStats .stat{display:block !important; box-sizing:border-box !important; background:#fff !important; border:1px solid var(--line,#e1e6ef) !important; border-top:3px solid #cfd7e4 !important; border-radius:8px !important; box-shadow:0 1px 3px rgba(20,40,70,.08) !important;} #fsStats .stat.stat-click:hover{box-shadow:0 3px 10px rgba(20,40,70,.16) !important; background:#fff !important;}
  #fsStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; overflow:hidden; text-overflow:ellipsis;}
  #fsStats .stat .v{font-size:17px !important; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;}
  @media (max-width:1500px){ #fsStats .stat .v{font-size:20px !important;} }
  .loading-toast{background:#fff !important; color:var(--accent,#2b5d8a) !important; border:1px solid var(--accent,#2b5d8a) !important; padding:4px 14px 4px 10px !important; font:600 12.5px/1.2 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif !important; box-shadow:0 3px 12px rgba(20,40,70,.22) !important;}
  .loading-toast-spinner{border:2px solid rgba(43,93,138,.25) !important; border-top-color:var(--accent,#2b5d8a) !important;}
  #fuelBody.fx-card{padding:6px 12px 8px !important; overflow:hidden !important; display:flex; flex-direction:column; min-height:260px; background:var(--panel,#fff);}
  #fuelBody .table-search{padding:0 0 6px; border-bottom:0;}
  #fuelBody .pager{padding:6px 0 0; border-top:1px solid #eceff4;}
  #fuelBody th{padding:4px 8px; background:#f5f8fc; color:#5b6472; font-size:10.5px; letter-spacing:.04em; border-bottom:1px solid #eceff4;}
  #fuelBody th:first-child{background:#f5f8fc; border-right:0;} #fuelBody th:hover{background:#eef1f6;}
  #fuelBody td{padding:4px 8px; border-top:0; border-bottom:1px solid #eceff4; font-size:12.5px;}
  #fuelBody td:first-child{border-right:0;}
  #fuelBody table{font-size:12.5px;}
  .fx-stack{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  .fs-xb{margin-left:0; font:inherit; font-size:11px; font-weight:600; padding:3px 10px; border:1px solid var(--line,#e1e6ef); border-radius:6px; background:var(--panel,#fff); color:var(--accent,#2b5d8a); cursor:pointer;} .fs-xb:hover{background:#eef4fc;}
</style>

<div id="unmatchedOverlay" class="modal-overlay" style="display:none;">
  <div class="modal-box" style="max-width:980px;">
    <div class="modal-header">
      <div>
        <div class="modal-eyebrow">Fuel Reporting</div>
        <h3>Order Fuel Surcharge not matched to a unit</h3>
      </div>
      <div class="modal-header-actions">
        <button class="modal-close" id="unmatchedClose">&#10005;</button>
      </div>
    </div>
    <div class="modal-body" id="unmatchedBody"></div>
  </div>
</div>
<div id="trendChartOverlay" class="modal-overlay" style="display:none;">
  <div class="modal-box" style="max-width:760px;">
    <div class="modal-header">
      <div>
        <div class="modal-eyebrow">Fuel Reporting</div>
        <h3>Trend by Month</h3>
      </div>
      <div class="modal-header-actions">
        <div id="trendMetricGroup" style="position:relative;">
          <button type="button" id="trendMetricBtn" class="small-btn">Metrics&hellip;</button>
          <div class="columns-popover right-align" id="trendMetricPopover" style="display:none;"></div>
        </div>
        <button class="modal-close" id="trendChartClose">&#10005;</button>
      </div>
    </div>
    <div class="modal-body">
      <div id="trendChartMessage" style="display:none; padding:40px 10px; text-align:center; color:var(--muted); font-size:12.5px;"></div>
      <div style="flex:1; min-height:280px; position:relative;"><canvas id="trendChartCanvas"></canvas></div>
    </div>
  </div>
</div>
<?php
fuel_shell_start('fuel-summary');
fuel_shell_head('Fuel Summary Report', '<div class="dbx-ctl"><button type="button" class="fs-xb" id="filtersToggle" title="Show filters" aria-label="Show filters">Filters</button></div>');
?>
  <div id="fsFilters" class="collapsed">
    <script>
    (function () {
      "use strict";
      var header = document.getElementById('fsFilters');
      var btn = document.getElementById('filtersToggle');
      var KEY = 'fuel-summary-filters-collapsed';
      function setCollapsed(collapsed) {
        header.classList.toggle('collapsed', collapsed);
        btn.title = collapsed ? 'Show filters' : 'Hide filters';
        btn.setAttribute('aria-label', btn.title);
        try { localStorage.setItem(KEY, collapsed ? '1' : '0'); } catch (e) { /* private mode, etc -- fine to skip */ }
      }
      btn.addEventListener('click', function () { setCollapsed(!header.classList.contains('collapsed')); });
      var stored = null; try { stored = localStorage.getItem(KEY); } catch (e) { /* ignore */ }
      setCollapsed(stored !== '0');   // collapsed unless the person last left it open, so the table gets the room
    })();
    </script>
    <div class="controls">
      <div class="control-group" id="assetSelectionsGroup">
        <div style="display:flex; align-items:center; justify-content:space-between; width:100%; gap:8px;">
          <span class="control-group-label">Asset Selection</span>
          <button id="resetSelectionsBtn" title="Reset Unit/Owned back to All" style="background:none; border:none; color:var(--amber); font-size:9px; text-transform:uppercase; letter-spacing:.05em; text-decoration:underline; cursor:pointer; font-family:inherit; padding:0;">Reset</button>
        </div>
        <div class="control-group-row stacked sel-grid">
          <div class="cb-field">
            <div class="cb-group-label">Unit</div>
            <div class="cb-list" id="unitSelect"></div>
          </div>
          <div class="cb-field">
            <div class="cb-group-label">Owned</div>
            <div class="cb-list" id="vehicleTypeSelect"></div>
          </div>
          <div class="cb-field">
            <div class="cb-group-label">Unit Status</div>
            <div class="seg" id="activeSeg">
              <button data-active="active">Active</button>
              <button data-active="inactive">Inactive</button>
              <button data-active="both" class="active">Both</button>
            </div>
          </div>
          <div class="asset-search" id="assetSearch">
            <input type="text" id="assetSearchInput" class="asset-search-input" placeholder="Search unit&hellip;" autocomplete="off">
            <div class="asset-search-results" id="assetSearchResults"></div>
          </div>
        </div>
      </div>
      <div class="control-group" id="assetDetailsGroup">
        <div style="display:flex; align-items:center; justify-content:space-between; width:100%; gap:8px;">
          <span class="control-group-label">Asset Details</span>
          <button id="resetAssetDetailsBtn" title="Reset Make/Model/Year/Cab/Engine filters back to All" style="background:none; border:none; color:var(--amber); font-size:9px; text-transform:uppercase; letter-spacing:.05em; text-decoration:underline; cursor:pointer; font-family:inherit; padding:0;">Reset</button>
        </div>
        <div class="control-group-row slot-grid-3" style="width:100%;">
          <div class="cb-field"><div class="cb-group-label">Make</div><div class="cb-list" id="assetMakeSelect"></div></div>
          <div class="cb-field"><div class="cb-group-label">Model</div><div class="cb-list" id="assetModelSelect"></div></div>
          <div class="cb-field"><div class="cb-group-label">Year</div><div class="cb-list" id="assetYearSelect"></div></div>
          <div class="cb-field"><div class="cb-group-label">Cab</div><div class="cb-list" id="cabTypeSelect"></div></div>
          <div class="cb-field"><div class="cb-group-label">Eng. Make</div><div class="cb-list" id="engineMakeSelect"></div></div>
          <div class="cb-field"><div class="cb-group-label">Eng. Model</div><div class="cb-list" id="engineModelSelect"></div></div>
        </div>
      </div>
      <div class="control-stack">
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
      </div>
      <div class="control-stack">
        <div class="control-group mbox" id="unitsGroup">
          <span class="control-group-label">Units</span>
          <div class="mrow"><span class="control-group-label">Distance</span>
            <div class="seg" id="distanceUnitSeg">
              <button data-unit="mi" class="active">Miles</button>
              <button data-unit="km">Km</button>
            </div>
          </div>
          <div class="mrow"><span class="control-group-label">Fuel</span>
            <div class="seg" id="fuelUnitSeg">
              <button data-unit="gal" class="active">Gallons</button>
              <button data-unit="l">Litres</button>
            </div>
          </div>
          <div class="mrow"><span class="control-group-label">Fuel Economy</span>
            <div class="seg" id="economyUnitSeg">
              <button data-unit="mpg" class="active">Mpg</button>
              <button data-unit="l100km">L/100km</button>
            </div>
          </div>
        </div>
      </div>
      <div class="control-stack">
        <div class="control-group" id="purchaseLocationGroup">
          <span class="control-group-label">Purchase Location</span>
          <div class="control-group-row">
            <div class="cb-field" style="width:100%;">
              <div class="cb-list" id="purchaseLocationSelect"></div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
  <div class="stat-bar" id="fsStats"></div>
  <div class="body fx-card" id="fuelBody">
    <div class="table-search">
      <div class="seg small" id="expandCollapseSeg">
        <button data-action="all">+ All</button>
        <button data-action="none">&minus; All</button>
      </div>
      <div class="seg small" id="groupBySeg">
        <button data-group="none" class="active">All Rows</button>
        <button data-group="unit">By Unit</button>
        <button data-group="month">By Month</button>
        <button data-group="make">By Make</button>
        <button data-group="model">By Model</button>
        <button data-group="year">By Year</button>
        <button data-group="engine">By Engine</button>
        <button data-group="cabtype">By Cab Type</button>
      </div>
      <div class="seg small" id="trendChartOpenSeg">
        <button data-open-trend-chart="1">Trend Chart</button>
      </div>
      <span class="group-count" id="groupCount"></span>
      <div class="control-group in-table-toolbar" id="columnsGroup" style="position:relative;">
        <div class="control-group-row">
          <button type="button" id="columnsBtn" class="small-btn">Choose Columns&hellip;</button>
        </div>
        <div class="columns-popover right-align" id="columnsPopover" style="display:none;"></div>
      </div>
    </div>
    <div class="table-wrap-outer">
      <div class="loading-veil" id="tableVeil"></div>
      <div class="table-wrap">
        <table id="fuelTable">
          <thead id="fuelTableHead">
            <tr>
              <th data-sort="unit">Unit</th>
              <th data-sort="period">Period</th>
              <th data-sort="distance">Distance</th>
              <th data-sort="fuel">Fuel</th>
              <th data-sort="economy">Economy</th>
            </tr>
          </thead>
          <tbody id="fuelTableBody">
            <tr><td colspan="5" class="empty-state">Loading&hellip;</td></tr>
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
<?php fuel_shell_end(); ?>
<script>(function () { var b = document.getElementById('fsStats'); if (b && window.ResizeObserver) new ResizeObserver(function () { window.dispatchEvent(new Event('resize')); }).observe(b); })();</script>
<script src="<?= BASE_URL ?>/assets/vendor/chart.umd.min.js"></script>
<script>
const API_URL = 'api/data.php';

// Every Asset Selection/Asset Details field is multi-select: [] means "All"
// (no filter on that dimension), same meaning the old single-select 'ALL'
// sentinel carried. Passed straight into `new URLSearchParams({...})` calls
// below without an explicit join(',') -- Array's own toString() already
// comma-joins, which is exactly the format api/data.php's fuelrpt_multi()
// expects, and [] stringifies to '' (its "no filter" case too).
const state = {
  start: null, end: null,
  unit: [], vehicleType: [], active: 'both',
  assetMake: [], assetModel: [], assetYear: [], engineMake: [], engineModel: [], cabType: [], purchaseLocation: [],
  distanceUnit: 'mi', fuelUnit: 'gal', economyUnit: 'mpg',
  group: 'none', sort: 'period', dir: 'DESC', page: 1,
};

// ---- Column selector -- the table always computes/shows all 3 cost calculations
// (Internal/External/Combined) plus Distance/Fuel/Economy/$-per-distance, which is a lot
// of columns to have visible at once, so the person picks which ones they want with the
// "Choose Columns..." popover. Persisted in localStorage (same pattern as the filters-
// collapsed toggle above) so a chosen set of columns survives a reload.
const COLUMN_DEFS = [
  { key: 'distance', label: () => distLabel() },
  { key: 'fuel', label: () => fuelLabel() },
  { key: 'economy', label: () => economyLabel() },
  { key: 'costInternal', label: 'Int Cost' },
  { key: 'costPerDistInternal', label: () => costPerDistLabelFor('Internal') },
  { key: 'costExternal', label: 'Ext Cost' },
  { key: 'costPerDistExternal', label: () => costPerDistLabelFor('External') },
  { key: 'costCombined', label: 'Comb Cost' },
  { key: 'costPerDistCombined', label: () => costPerDistLabelFor('Combined') },
  // (The Broker Cost / Broker $/distance columns were removed from this report -- the
  // Broker Chargeback report is where Broker-rate figures live.)
  { key: 'diffExtInt', label: 'Ext − Int' },
  { key: 'diffCombInt', label: 'Comb − Int' },
  { key: 'diffCombExt', label: 'Comb − Ext' },
  { key: 'orderFuel', label: 'Order Fuel Surcharge' },
  { key: 'ptoRebate', label: 'PTO Rebate' },
];
const HIDDEN_COLUMNS_KEY = 'fuel-summary-hidden-columns';
let hiddenColumns = new Set();
try {
  const saved = JSON.parse(localStorage.getItem(HIDDEN_COLUMNS_KEY) || '[]');
  if(Array.isArray(saved)) hiddenColumns = new Set(saved.filter(k => COLUMN_DEFS.some(c => c.key === k)));
} catch(e) { /* private mode, corrupt value, etc -- fine to start with everything shown */ }
function saveHiddenColumns(){
  try { localStorage.setItem(HIDDEN_COLUMNS_KEY, JSON.stringify([...hiddenColumns])); } catch(e) { /* ignore */ }
}
function applyColumnVisibility(){
  const body = document.getElementById('fuelBody');
  COLUMN_DEFS.forEach(c => body.classList.toggle('hide-col-' + c.key, hiddenColumns.has(c.key)));
}
function renderColumnsPopover(){
  document.getElementById('columnsPopover').innerHTML = COLUMN_DEFS.map(c => {
    const label = typeof c.label === 'function' ? c.label() : c.label;
    const checked = hiddenColumns.has(c.key) ? '' : 'checked';
    return `<label><input type="checkbox" data-col-key="${c.key}" ${checked}>${esc(label)}</label>`;
  }).join('');
}
document.getElementById('columnsBtn').addEventListener('click', e => {
  e.stopPropagation();
  const pop = document.getElementById('columnsPopover');
  const opening = pop.style.display === 'none';
  if(opening) renderColumnsPopover();
  pop.style.display = opening ? 'block' : 'none';
});
document.getElementById('columnsPopover').addEventListener('click', e => e.stopPropagation());
document.getElementById('columnsPopover').addEventListener('change', e => {
  const key = e.target.dataset.colKey;
  if(!key) return;
  if(e.target.checked) hiddenColumns.delete(key); else hiddenColumns.add(key);
  saveHiddenColumns();
  applyColumnVisibility();
});
document.addEventListener('click', () => { document.getElementById('columnsPopover').style.display = 'none'; });
// Date Selections picker state -- see computeSelectedRange() below for how
// these combine into the state.start/end the API actually uses.
let currentYear = String(new Date().getUTCFullYear()); // current-year YTD, now that "All Data" is gone
let currentMonth = 'all';
let currentQuarter = 'all';
let dateRangeActive = false;

const GROUP_LABELS = { unit: 'Unit', month: 'Month', make: 'Make', model: 'Model', year: 'Year', engine: 'Engine', cabtype: 'Cab Type' };

let lastTrendMonths = [];

// ---- Trend Chart pop-out (Chart.js, same format as Truck Report's
// trend-chart modal). A person checks off any combination of these via the
// "Metrics..." popover (see trendSelectedMetrics below) -- colors are the
// validated categorical order from the data-viz palette (fixed order, never
// cycled; passes the adjacent-pair CVD/contrast checks for a multi-line
// chart) -- same colors this project's other multi-series charts (e.g. the
// Compare report's slot colors) use in this same fixed order.
// ALL_TREND_KEYS is just the starting selection (same 5 the old "All" button
// used to plot) so the chart isn't empty the first time the modal opens --
// nothing stops a person from checking every metric at once if they want to.
function costFuelGetVal(mode){
  return d => {
    const pricedLitres = (d.totalLitres || 0) - (d['unpricedLitres' + mode] || 0);
    const totalCost = d['totalCost' + mode];
    if(totalCost == null || !(pricedLitres > 0)) return null;
    const perLitre = totalCost / pricedLitres;
    return state.fuelUnit === 'l' ? perLitre : perLitre * LITRES_PER_GALLON;
  };
}
function costDistGetVal(mode){
  return d => {
    const dist = state.distanceUnit === 'km' ? d.totalKm : d.totalMiles;
    const totalCost = d['totalCost' + mode];
    if(totalCost == null || !(dist > 0)) return null;
    return totalCost / dist;
  };
}
// Raw dollar difference between two cost modes, month by month -- same pairs as the
// table's diffExtInt/diffCombInt/diffCombExt columns and the stat bar's 3 diff tiles,
// just charted over time instead of totaled for the period. Null (not 0) whenever
// EITHER side has no pricing data that month, same "gap, not a misleading dip" rule
// every other cost metric here follows.
function costDiffGetVal(modeA, modeB){
  return d => {
    const a = d['totalCost' + modeA], b = d['totalCost' + modeB];
    if(a == null || b == null) return null;
    return a - b;
  };
}
const TREND_METRICS = [
  { key: 'distance', title: 'Distance', unitGroup: 'distance', color: '#2a78d6', getVal: d => state.distanceUnit === 'km' ? d.totalKm : d.totalMiles },
  { key: 'fuel', title: 'Fuel', unitGroup: 'fuel', color: '#eb6834', getVal: d => state.fuelUnit === 'l' ? d.totalLitres : d.totalGallons },
  { key: 'economy', title: 'Fuel Economy', unitGroup: 'economy', color: '#1baf7a', getVal: d => state.economyUnit === 'l100km' ? d.avgL100km : d.avgMpg },
  // Cost/Fuel and Cost/Distance both come back null for a month where NONE of
  // that month's litres were priced (same "don't show unpriced fuel as a free
  // $0 dip" rule as the Total Fuel Cost stat) -- getVal returning null (not 0)
  // for those months, plus spanGaps on the dataset below, is what turns that
  // into a gap in the line rather than a misleading drop to zero.
  { key: 'costfuel', title: 'Cost / Fuel (Internal)', unitGroup: 'costfuel', color: '#eda100', getVal: costFuelGetVal('Internal') },
  { key: 'costdist', title: 'Cost / Distance (Internal)', unitGroup: 'costdist', color: '#8256d0', getVal: costDistGetVal('Internal') },
  { key: 'costfuelExternal', title: 'Cost / Fuel (External)', unitGroup: 'costfuel', color: '#e87ba4', getVal: costFuelGetVal('External') },
  { key: 'costfuelCombined', title: 'Cost / Fuel (Combined)', unitGroup: 'costfuel', color: '#008300', getVal: costFuelGetVal('Combined') },
  { key: 'costdistExternal', title: 'Cost / Distance (External)', unitGroup: 'costdist', color: '#4a3aa7', getVal: costDistGetVal('External') },
  { key: 'costdistCombined', title: 'Cost / Distance (Combined)', unitGroup: 'costdist', color: '#e34948', getVal: costDistGetVal('Combined') },
  // Raw $ difference per month (see costDiffGetVal above), not a per-fuel/per-distance
  // rate -- its own unitGroup ('costdiff') so trendMetricLabel/formatTrendValue below
  // format it as a plain dollar amount instead of a $/Litre or $/Mile ratio.
  { key: 'diffExtInt', title: 'Cost: External − Internal', unitGroup: 'costdiff', color: '#c77d2e', getVal: costDiffGetVal('External', 'Internal') },
  { key: 'diffCombInt', title: 'Cost: Combined − Internal', unitGroup: 'costdiff', color: '#4f8fa6', getVal: costDiffGetVal('Combined', 'Internal') },
  { key: 'diffCombExt', title: 'Cost: Combined − External', unitGroup: 'costdiff', color: '#7a7a7a', getVal: costDiffGetVal('Combined', 'External') },
];
// The "All" overlay only ever plots this fixed subset -- see the comment above
// TREND_METRICS for why the rest stay one-at-a-time-only.
const ALL_TREND_KEYS = ['distance', 'fuel', 'economy', 'costfuel', 'costdist'];

function esc(v){
  return String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}
function fmtNum(v, decimals){
  if(v === null || v === undefined || v === '' || isNaN(v)) return '&mdash;';
  return Number(v).toLocaleString(undefined, { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
}
// True dollar cost, from the Fuel Pricing table's actual per-litre rates applied to each
// purchase's own date (see api/data.php's fuel_cost_expr() for how the backend computes
// this) -- NOT an estimate off one blended rate. Older purchases from before Fuel Pricing
// had any rate on file don't contribute a guess: totalCost comes back null when NONE of a
// row's litres were priced, and unpricedLitres is > 0 whenever SOME were skipped, so a
// dollar figure that looks complete but silently excludes real fuel never gets shown as
// if it were the whole story.
function fmtCost(totalCost, unpricedLitres){
  const unpriced = Number(unpricedLitres) || 0;
  if(totalCost === null || totalCost === undefined){
    return unpriced > 0
      ? '<span class="cost-none" title="No purchases in this period fall inside a Fuel Pricing date range yet">no pricing</span>'
      : '&mdash;';
  }
  const txt = '$' + Number(totalCost).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  if(unpriced > 0){
    return `${txt}<span class="cost-partial" title="${fmtNum(unpriced, 1)} L in this period aren't covered by a Fuel Pricing rate yet and are excluded from this total">*</span>`;
  }
  return txt;
}
// Order Fuel Surcharge (billed on customer orders delivered by the unit in the period) --
// null when the orders view isn't readable by this login, so show a dash rather than $0.00.
function fmtRebate(v){
  if(v === null || v === undefined || Number(v) === 0) return '&mdash;';
  return '$' + Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}
function fmtOrderFuel(v){
  if(v === null || v === undefined) return '&mdash;';
  return '$' + Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}
// Signed dollar difference between two of the three cost modes (e.g. External minus
// Internal) -- null whenever EITHER side has no pricing data to compare (not 0, which
// would read as "no difference" rather than "can't tell"). Styled red/green by sign so a
// column of these reads at a glance without parsing every "+"/"-" character.
function fmtCostDiff(costA, costB){
  if(costA === null || costA === undefined || costB === null || costB === undefined) return '&mdash;';
  const diff = costA - costB;
  const amount = '$' + Math.abs(diff).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  if(diff > 0) return `<span class="cost-diff-pos">+${amount}</span>`;
  if(diff < 0) return `<span class="cost-diff-neg">&minus;${amount}</span>`;
  return amount;
}
function formatPeriodLabel(startStr, endStr){
  if(!startStr) return '';
  const d = new Date(startStr + 'T00:00:00');
  if(isNaN(d.getTime())) return startStr;
  return d.toLocaleDateString(undefined, { year: 'numeric', month: 'short' });
}
function formatDayLabel(dayStr){
  if(!dayStr) return '';
  const d = new Date(dayStr + 'T00:00:00');
  if(isNaN(d.getTime())) return dayStr;
  return d.toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' });
}
function dateStrOffset(daysAgo){
  const d = new Date();
  d.setUTCDate(d.getUTCDate() - daysAgo);
  return d.toISOString().slice(0, 10);
}
// =====================================================================
// Date Selections -- Year/Month/Quarter picker, same layout and presets as
// customer-summary/lanes.html's own Date Selections group. Unlike that page
// (a client-side dataset filtered in JS by calendar year/month regardless of
// each other), this report always sends a concrete start/end range to the
// API, so Year/Month/Quarter here just compute that range client-side rather
// than filtering rows directly -- picking a month only makes sense once a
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

function distLabel(){ return state.distanceUnit === 'km' ? 'Km' : 'Miles'; }
function distToDisplay(miles, km){
  if(state.distanceUnit === 'km') return km;
  return miles;
}
function fuelLabel(){ return state.fuelUnit === 'l' ? 'Litres' : 'Gallons'; }
function fuelToDisplay(gal, litres){
  return state.fuelUnit === 'l' ? litres : gal;
}
// 1 US gallon = 3.785411784 litres -- avgPricePerLitre comes from the API as
// $/litre always (that's the unit dbo.FuelPrice itself is priced in), so
// Gallons view multiplies up to $/gallon rather than the API computing two
// separate rates server-side for what's purely a display-unit choice.
const LITRES_PER_GALLON = 3.785411784;
function avgPriceLabel(){ return state.fuelUnit === 'l' ? 'Avg $/Litre' : 'Avg $/Gallon'; }
function avgPriceToDisplay(perLitre){
  if(perLitre == null) return null;
  return state.fuelUnit === 'l' ? perLitre : perLitre * LITRES_PER_GALLON;
}
function economyLabel(){ return state.economyUnit === 'l100km' ? 'L/100km' : 'Mpg'; }
function economyToDisplay(mpg, l100km){
  return state.economyUnit === 'l100km' ? l100km : mpg;
}
// Cost per unit of distance -- total cost over the FULL period's miles/km,
// same "whatever was actually priced" totalCost the stat bar already shows
// (not re-scoped to only the priced litres' own distance, since a purchase's
// litres and the truck's overall mileage aren't tied together 1:1 the way
// litres and $/litre are) -- null whenever there's no cost or no distance to
// divide by, same as every other ratio stat here.
function avgCostPerDistLabel(){ return (state.distanceUnit === 'km' ? 'Avg $/Km' : 'Avg $/Mile') + ' (Internal)'; }
function avgCostPerDistToDisplay(stats){
  const dist = state.distanceUnit === 'km' ? stats.totalKm : stats.totalMiles;
  if(stats.totalCostInternal == null || !(dist > 0)) return null;
  return stats.totalCostInternal / dist;
}
// Same $/Mile-or-Km ratio as the stat bar's Avg $/Mile, but as its own table
// column -- every row/group in the breakdown (flat rows, By Unit, By Month,
// every other grouping, and their leaf/sub-group drill-downs) gets one,
// using that row's OWN already-unit-converted distance total rather than the
// page-wide one. Short column label (no "Avg") to match Cost/Distance/Fuel's
// own header style.
function costPerDistLabel(){ return state.distanceUnit === 'km' ? '$/Km' : '$/Mile'; }
// One $/Mile-or-Km header per cost mode (Internal/External/Combined), named the same
// way as that mode's own cost column ("Internal Cost" -> "Internal $/Mile") rather than
// a single shared $/Mile column -- each mode's ratio sits right next to that mode's cost.
function costPerDistLabelFor(mode){ return ({Internal: 'Int', External: 'Ext', Combined: 'Comb'}[mode] || mode) + ' ' + costPerDistLabel(); }
function fmtCostPerDist(totalCost, distVal){
  if(totalCost == null || !(distVal > 0)) return '&mdash;';
  return '$' + (totalCost / distVal).toFixed(4);
}

// ---- Stat bar ----
let lastStats = null;
function renderStats(stats){
  lastStats = stats;
  const dist = state.distanceUnit === 'km' ? stats.totalKm : stats.totalMiles;
  const fuel = state.fuelUnit === 'l' ? stats.totalLitres : stats.totalGallons;
  const economy = state.economyUnit === 'l100km' ? stats.avgL100km : stats.avgMpg;
  const rows = [
    ['Units', stats.unitCount.toLocaleString()],
    [`Total ${distLabel()}`, fmtNum(dist, 0)],
    [`Total ${fuelLabel()}`, fmtNum(fuel, 0)],
    [`Avg Economy (${economyLabel()})`, fmtNum(economy, 2)],
    // All three cost calculations, same as every row/group in the table below --
    // nothing picks a single "the" cost any more now that the Pricing filter is gone.
    ['Total Fuel Cost (Internal)', fmtCost(stats.totalCostInternal, stats.unpricedLitresInternal)],
    ['Total Fuel Cost (Combined)', fmtCost(stats.totalCostCombined, stats.unpricedLitresCombined)],
    [avgPriceLabel() + ' (Internal)', (() => { const v = avgPriceToDisplay(stats.avgPricePerLitreInternal); return v != null ? '$' + v.toFixed(4) : '&mdash;'; })()],
    [avgCostPerDistLabel(), (() => { const v = avgCostPerDistToDisplay(stats); return v != null ? '$' + v.toFixed(4) : '&mdash;'; })()],
    // How much the period's total cost would differ under one mode vs another --
    // same three cost totals above, just subtracted from each other.
    ['Order Fuel Surcharge', fmtOrderFuel(stats.orderFuel)],
    ['PTO Rebate (in costs)', fmtRebate(stats.ptoRebate)],
    ['__unmatched__', ''],
  ];
  document.getElementById('fsStats').innerHTML = rows.map(([k, v]) => {
    if(k === '__unmatched__'){
      // Clickable: lists the orders in the date range whose Fuel Surcharge is NOT in any unit's Order Fuel Surcharge.
      const n = stats.orderFuelUnmatchedCount;
      const tip = 'Fuel Surcharge on orders delivered in the selected dates that could not be matched to a unit on this report (no delivery tractor, or no fuel tax row for that tractor and month). Click to see them. Ignores the Asset Selection filters.';
      return `<div class="stat stat-click" id="unmatchedTile" title="${esc(tip)}"><div class="k">Order FSC not matched${n != null ? ' (' + Number(n).toLocaleString() + ')' : ''}</div><div class="v">${fmtOrderFuel(stats.orderFuelUnmatched)}</div></div>`;
    }
    return `<div class="stat"><div class="k">${k}</div><div class="v">${v}</div></div>`;
  }).join('');
}

// ---- Table: flat FuelTaxData rows, each expandable to its FuelDetail purchases ----
let lastRows = [];
const taxDetailCache = {}; // taxId -> detail response, kept across re-renders (sort/unit toggles) until filters change
function taxRowHTML(r, opts){
  // opts lets a leaf row nested under a group omit whichever column is
  // already fixed for every row at that level -- Unit under a By Unit (or
  // ...->Unit) group, or Period under a By Month group -- since restating
  // it on every row is redundant there. The flat (ungrouped) table always
  // shows both.
  const hideUnit = !!(opts && opts.hideUnit);
  const hidePeriod = !!(opts && opts.hidePeriod);
  const distVal = distToDisplay(r.totalMiles, r.totalKm);
  const fuelVal = fuelToDisplay(r.totalGallons, r.totalLitres);
  const economyVal = economyToDisplay(r.fuelEconomyMpg, r.fuelEconomyL100km);
  const periodText = esc(formatPeriodLabel(r.periodStart, r.periodEnd));
  const unitText = esc(r.unit);
  let leadCells;
  if(hideUnit){
    leadCells = `<td><span class="chevron">&#9656;</span>${periodText}</td>`;
  } else if(hidePeriod){
    leadCells = `<td><span class="chevron">&#9656;</span>${unitText}</td>`;
  } else {
    leadCells = `<td><span class="chevron">&#9656;</span>${unitText}</td><td>${periodText}</td>`;
  }
  // 16 total columns now (Distance/Fuel/Economy/4 costs each paired with its own
  // $-per-distance, plus the 3 cost-difference columns and the 2 lead cells) -- the
  // colspan still has to cover every column regardless of which are currently hidden by
  // the column selector (see the .hide-col-* CSS comment above).
  const colspan = 16 - (hideUnit ? 1 : 0) - (hidePeriod ? 1 : 0);
  return `
    <tr class="tax-row" data-id="${r.id}">
      ${leadCells}
      <td data-col="distance">${fmtNum(distVal, 0)}</td>
      <td data-col="fuel">${fmtNum(fuelVal, 0)}</td>
      <td data-col="economy">${fmtNum(economyVal, 2)}</td>
      <td data-col="costInternal">${fmtCost(r.totalCostInternal, r.unpricedLitresInternal)}</td>
      <td data-col="costPerDistInternal">${fmtCostPerDist(r.totalCostInternal, distVal)}</td>
      <td data-col="costExternal">${fmtCost(r.totalCostExternal, r.unpricedLitresExternal)}</td>
      <td data-col="costPerDistExternal">${fmtCostPerDist(r.totalCostExternal, distVal)}</td>
      <td data-col="costCombined">${fmtCost(r.totalCostCombined, r.unpricedLitresCombined)}</td>
      <td data-col="costPerDistCombined">${fmtCostPerDist(r.totalCostCombined, distVal)}</td>
      <td data-col="diffExtInt">${fmtCostDiff(r.totalCostExternal, r.totalCostInternal)}</td>
      <td data-col="diffCombInt">${fmtCostDiff(r.totalCostCombined, r.totalCostInternal)}</td>
      <td data-col="diffCombExt">${fmtCostDiff(r.totalCostCombined, r.totalCostExternal)}</td>
      <td data-col="orderFuel">${fmtOrderFuel(r.orderFuel)}</td>
      <td data-col="ptoRebate">${fmtRebate(r.ptoRebate)}</td>
    </tr>
    <tr class="tax-detail-row" data-detail-for="${r.id}" style="display:none;">
      <td colspan="${colspan}"><div class="tax-detail-wrap"></div></td>
    </tr>
  `;
}
function renderTable(rows){
  lastRows = rows;
  const tbody = document.getElementById('fuelTableBody');
  if(!rows.length){
    tbody.innerHTML = `<tr><td colspan="16" class="empty-state">No fuel tax rows match these filters.</td></tr>`;
    return;
  }
  tbody.innerHTML = rows.map(r => taxRowHTML(r)).join('');
}
function markSortedHeader(){
  const thead = document.getElementById('fuelTableHead');
  [...thead.querySelectorAll('th')].forEach(th => {
    th.classList.remove('sorted', 'asc');
    if(th.dataset.sort === state.sort){
      th.classList.add('sorted');
      if(state.dir === 'ASC') th.classList.add('asc');
    }
  });
}
function renderTableHead(group){
  const g = group ?? state.group;
  const thead = document.getElementById('fuelTableHead');
  if(g === 'none'){
    thead.innerHTML = `<tr>
      <th data-sort="unit">Unit</th>
      <th data-sort="period">Period</th>
      <th data-sort="distance" data-col="distance">Distance</th>
      <th data-sort="fuel" data-col="fuel">Fuel</th>
      <th data-sort="economy" data-col="economy">Economy</th>
      <th data-sort="costInternal" data-col="costInternal">Int Cost</th>
      <th data-sort="costPerDistInternal" data-col="costPerDistInternal">${esc(costPerDistLabelFor('Internal'))}</th>
      <th data-sort="costExternal" data-col="costExternal">Ext Cost</th>
      <th data-sort="costPerDistExternal" data-col="costPerDistExternal">${esc(costPerDistLabelFor('External'))}</th>
      <th data-sort="costCombined" data-col="costCombined">Comb Cost</th>
      <th data-sort="costPerDistCombined" data-col="costPerDistCombined">${esc(costPerDistLabelFor('Combined'))}</th>
      <th data-sort="diffExtInt" data-col="diffExtInt">Ext &minus; Int</th>
      <th data-sort="diffCombInt" data-col="diffCombInt">Comb &minus; Int</th>
      <th data-sort="diffCombExt" data-col="diffCombExt">Comb &minus; Ext</th>
      <th data-sort="orderFuel" data-col="orderFuel" title="Fuel Surcharge billed on customer orders delivered by this unit in the period (Delivery Tractor and Delivery Date on the orders)">Order Fuel Surcharge</th>
      <th data-sort="ptoRebate" data-col="ptoRebate" title="PTO fuel rebate for this unit in the period (Holly Transportation Services claims), net of the processor's share (40%). Already netted off the Internal, External and Combined costs. None for broker trucks.">PTO Rebate</th>
    </tr>`;
  } else {
    const label = GROUP_LABELS[g] || 'Group';
    thead.innerHTML = `<tr>
      <th data-sort="label" style="text-align:left;">${esc(label)}</th>
      <th data-sort="rows">Rows</th>
      <th data-sort="units">Units</th>
      <th data-sort="distance" data-col="distance">${esc(distLabel())}</th>
      <th data-sort="fuel" data-col="fuel">${esc(fuelLabel())}</th>
      <th data-sort="economy" data-col="economy">${esc(economyLabel())}</th>
      <th data-sort="costInternal" data-col="costInternal">Int Cost</th>
      <th data-sort="costPerDistInternal" data-col="costPerDistInternal">${esc(costPerDistLabelFor('Internal'))}</th>
      <th data-sort="costExternal" data-col="costExternal">Ext Cost</th>
      <th data-sort="costPerDistExternal" data-col="costPerDistExternal">${esc(costPerDistLabelFor('External'))}</th>
      <th data-sort="costCombined" data-col="costCombined">Comb Cost</th>
      <th data-sort="costPerDistCombined" data-col="costPerDistCombined">${esc(costPerDistLabelFor('Combined'))}</th>
      <th data-sort="diffExtInt" data-col="diffExtInt">Ext &minus; Int</th>
      <th data-sort="diffCombInt" data-col="diffCombInt">Comb &minus; Int</th>
      <th data-sort="diffCombExt" data-col="diffCombExt">Comb &minus; Ext</th>
      <th data-sort="orderFuel" data-col="orderFuel" title="Fuel Surcharge billed on customer orders delivered by this unit in the period (Delivery Tractor and Delivery Date on the orders)">Order Fuel Surcharge</th>
      <th data-sort="ptoRebate" data-col="ptoRebate" title="PTO fuel rebate for this unit in the period (Holly Transportation Services claims), net of the processor's share (40%). Already netted off the Internal, External and Combined costs. None for broker trucks.">PTO Rebate</th>
      <th data-sort="first">First Period</th>
      <th data-sort="last">Last Period</th>
    </tr>`;
  }
  markSortedHeader();
}

// ---- Table: grouped breakdown rows, each expandable to its leaf FuelTaxData rows ----
// Some top-level groupings drill through intermediate levels before reaching
// leaf FuelTaxData rows, same idea as Truck Report's multi-level chains --
// e.g. By Year expands to Model groups, then Cab Type groups, then Unit
// groups, then finally leaf rows (always sorted by month). The server (see
// FUEL_DRILL_CHAINS in api/data.php) decides what the next level is on each
// expand; this client just renders whatever kind ('groups' or 'trips') comes
// back, so it doesn't need its own copy of the chain definitions.
let lastGroups = [];
const groupDetailCache = {}; // pathKey -> group_detail response, kept across re-renders until filters/group change
function clearGroupDetailCache(){
  for(const k in groupDetailCache) delete groupDetailCache[k];
}
function pathKey(path){
  return path.map(p => `${p.type}=${encodeURIComponent(JSON.stringify(p.value === undefined ? null : p.value))}`).join('&');
}
function groupRowsHTML(groups, path, levelType){
  return groups.map(g => {
    const thisPath = [...path, { type: levelType, value: g.key }];
    const pk = pathKey(thisPath);
    const distVal = distToDisplay(g.totalMiles, g.totalKm);
    const fuelVal = fuelToDisplay(g.totalGallons, g.totalLitres);
    const economyVal = economyToDisplay(g.avgMpg, g.avgL100km);
    const labelDisp = levelType === 'month' ? formatPeriodLabel(g.label + '-01') : g.label;
    return `
      <tr class="group-row" data-pathkey="${esc(pk)}" data-path="${esc(encodeURIComponent(JSON.stringify(thisPath)))}">
        <td><span class="chevron">&#9656;</span>${esc(labelDisp)}</td>
        <td>${g.rowCount.toLocaleString()}</td>
        <td>${g.unitCount.toLocaleString()}</td>
        <td data-col="distance">${fmtNum(distVal, 0)}</td>
        <td data-col="fuel">${fmtNum(fuelVal, 0)}</td>
        <td data-col="economy">${fmtNum(economyVal, 2)}</td>
        <td data-col="costInternal">${fmtCost(g.totalCostInternal, g.unpricedLitresInternal)}</td>
        <td data-col="costPerDistInternal">${fmtCostPerDist(g.totalCostInternal, distVal)}</td>
        <td data-col="costExternal">${fmtCost(g.totalCostExternal, g.unpricedLitresExternal)}</td>
        <td data-col="costPerDistExternal">${fmtCostPerDist(g.totalCostExternal, distVal)}</td>
        <td data-col="costCombined">${fmtCost(g.totalCostCombined, g.unpricedLitresCombined)}</td>
        <td data-col="costPerDistCombined">${fmtCostPerDist(g.totalCostCombined, distVal)}</td>
        <td data-col="diffExtInt">${fmtCostDiff(g.totalCostExternal, g.totalCostInternal)}</td>
        <td data-col="diffCombInt">${fmtCostDiff(g.totalCostCombined, g.totalCostInternal)}</td>
        <td data-col="diffCombExt">${fmtCostDiff(g.totalCostCombined, g.totalCostExternal)}</td>
        <td data-col="orderFuel">${fmtOrderFuel(g.orderFuel)}</td>
        <td data-col="ptoRebate">${fmtRebate(g.ptoRebate)}</td>
        <td>${esc(formatPeriodLabel(g.firstPeriod))}</td>
        <td>${esc(formatPeriodLabel(g.lastPeriod))}</td>
      </tr>
      <tr class="group-detail-row" data-detail-for="${esc(pk)}" style="display:none;">
        <td colspan="19"><div class="group-detail-wrap"></div></td>
      </tr>
    `;
  }).join('');
}
function renderGroupTable(groups){
  lastGroups = groups;
  const tbody = document.getElementById('fuelTableBody');
  if(!groups.length){
    tbody.innerHTML = `<tr><td colspan="18" class="empty-state">No fuel tax rows match these filters.</td></tr>`;
    return;
  }
  tbody.innerHTML = groupRowsHTML(groups, [], state.group);
}
function groupTableHTML(groups, path, levelType){
  if(!groups.length){
    return '<div class="tax-detail-empty">No fuel tax rows found for this group.</div>';
  }
  const label = GROUP_LABELS[levelType] || 'Group';
  return `
    <table>
      <thead>
        <tr>
          <th style="text-align:left;">${esc(label)}</th>
          <th>Rows</th>
          <th>Units</th>
          <th data-col="distance">${esc(distLabel())}</th>
          <th data-col="fuel">${esc(fuelLabel())}</th>
          <th data-col="economy">${esc(economyLabel())}</th>
          <th data-col="costInternal">Int Cost</th>
          <th data-col="costPerDistInternal">${esc(costPerDistLabelFor('Internal'))}</th>
          <th data-col="costExternal">Ext Cost</th>
          <th data-col="costPerDistExternal">${esc(costPerDistLabelFor('External'))}</th>
          <th data-col="costCombined">Comb Cost</th>
          <th data-col="costPerDistCombined">${esc(costPerDistLabelFor('Combined'))}</th>
          <th data-col="diffExtInt">Ext &minus; Int</th>
          <th data-col="diffCombInt">Comb &minus; Int</th>
          <th data-col="diffCombExt">Comb &minus; Ext</th>
          <th data-col="orderFuel" title="Fuel Surcharge billed on customer orders delivered by this unit in the period">Order Fuel Surcharge</th>
          <th data-col="ptoRebate" title="PTO fuel rebate for this unit in the period (Holly Transportation Services claims), net of the processor's share (40%). Already netted off the Internal, External and Combined costs. None for broker trucks.">PTO Rebate</th>
          <th>First Period</th>
          <th>Last Period</th>
        </tr>
      </thead>
      <tbody>${groupRowsHTML(groups, path, levelType)}</tbody>
    </table>
  `;
}
function leafDetailTableHTML(data, parentType){
  if(!data.rows.length){
    return '<div class="tax-detail-empty">No fuel tax rows found for this group.</div>';
  }
  // Whatever level was just expanded to reach these leaf rows is the same
  // for every one of them, so its column is redundant here: Unit under a
  // By Unit (or ...->Unit) group, Period under a By Month group.
  const hideUnit = parentType === 'unit';
  const hidePeriod = parentType === 'month';
  // Reuse taxRowHTML/tax-detail-row exactly as the flat (ungrouped) table
  // does, so each leaf row here is clickable too, and expands in place to
  // its own FuelDetail purchases via the same toggleTaxRow()/loadTaxDetail()
  // machinery (they key off r.id, which is unique regardless of grouping).
  const rowsHTML = data.rows.map(r => taxRowHTML(r, { hideUnit, hidePeriod })).join('');
  return `
    <table>
      <thead>
        <tr>
          ${hideUnit ? '' : '<th style="text-align:left;">Unit</th>'}
          ${hidePeriod ? '' : '<th style="text-align:left;">Period</th>'}
          <th data-col="distance">${esc(distLabel())}</th>
          <th data-col="fuel">${esc(fuelLabel())}</th>
          <th data-col="economy">${esc(economyLabel())}</th>
          <th data-col="costInternal">Int Cost</th>
          <th data-col="costPerDistInternal">${esc(costPerDistLabelFor('Internal'))}</th>
          <th data-col="costExternal">Ext Cost</th>
          <th data-col="costPerDistExternal">${esc(costPerDistLabelFor('External'))}</th>
          <th data-col="costCombined">Comb Cost</th>
          <th data-col="costPerDistCombined">${esc(costPerDistLabelFor('Combined'))}</th>
          <th data-col="diffExtInt">Ext &minus; Int</th>
          <th data-col="diffCombInt">Comb &minus; Int</th>
          <th data-col="diffCombExt">Comb &minus; Ext</th>
          <th data-col="orderFuel" title="Fuel Surcharge billed on customer orders delivered by this unit in the period">Order Fuel Surcharge</th>
          <th data-col="ptoRebate" title="PTO fuel rebate for this unit in the period (Holly Transportation Services claims), net of the processor's share (40%). Already netted off the Internal, External and Combined costs. None for broker trucks.">PTO Rebate</th>
        </tr>
      </thead>
      <tbody>${rowsHTML}</tbody>
    </table>
  `;
}
function renderDetailInto(wrapEl, data, path){
  if(data.kind === 'groups'){
    let html = groupTableHTML(data.groups, path, data.nextType);
    if(data.truncated){
      html += `<div class="tax-detail-note">Showing the first ${data.groups.length.toLocaleString()} groups &mdash; narrow the date range or filters to see the rest.</div>`;
    }
    wrapEl.innerHTML = html;
    return;
  }
  const parentType = path.length ? path[path.length - 1].type : null;
  let html = leafDetailTableHTML(data, parentType);
  if(data.truncated){
    html += `<div class="tax-detail-note">Showing the first ${data.rows.length.toLocaleString()} of ${data.totalInGroup.toLocaleString()} rows.</div>`;
  }
  wrapEl.innerHTML = html;
}
function loadGroupDetail(path, wrapEl, cacheKey){
  wrapEl.innerHTML = '<div class="tax-detail-loading">Loading&hellip;</div>';
  const params = new URLSearchParams({
    mode: 'group_detail', group: state.group, groupPath: JSON.stringify(path),
    start: state.start, end: state.end, unit: state.unit, vehicleType: state.vehicleType, active: state.active,
    assetMake: state.assetMake, assetModel: state.assetModel, assetYear: state.assetYear,
    engineMake: state.engineMake, engineModel: state.engineModel, cabType: state.cabType,
    purchaseLocation: state.purchaseLocation,
  });
  fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(!data.ok){ wrapEl.innerHTML = `<div class="tax-detail-note">Couldn't load: ${esc(data.error)}</div>`; return; }
      groupDetailCache[cacheKey] = data;
      renderDetailInto(wrapEl, data, path);
    })
    .catch(err => { wrapEl.innerHTML = `<div class="tax-detail-note">Couldn't load.</div>`; console.error(err); });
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
  if(groupDetailCache[pk]) renderDetailInto(wrapEl, groupDetailCache[pk], path);
  else loadGroupDetail(path, wrapEl, pk);
}
document.getElementById('groupBySeg').addEventListener('click', e => {
  const btn = e.target.closest('button');
  if(!btn) return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  btn.classList.add('active');
  state.group = btn.dataset.group;
  state.sort = state.group === 'none' ? 'period' : 'label';
  state.dir = state.group === 'none' ? 'DESC' : 'ASC';
  state.page = 1;
  clearDetailCache();
  clearGroupDetailCache();
  fetchData();
});
document.getElementById('expandCollapseSeg').addEventListener('click', e => {
  const btn = e.target.closest('button');
  if(!btn || state.group === 'none') return;
  const expand = btn.dataset.action === 'all';
  // Only the top-level rows -- expanding every nested level automatically
  // would mean an unbounded number of requests for a deep chain like Year.
  document.querySelectorAll('#fuelTableBody > tr.group-row').forEach(row => {
    const pk = row.dataset.pathkey;
    const detailRow = document.querySelector(`.group-detail-row[data-detail-for="${CSS.escape(pk)}"]`);
    if(!detailRow) return;
    const alreadyOpen = detailRow.style.display !== 'none';
    if(expand && !alreadyOpen) toggleGroupRow(row);
    if(!expand && alreadyOpen) toggleGroupRow(row);
  });
});

// ---- Expand: FuelDetail purchases for one FuelTaxData row ----
function taxDetailTableHTML(data){
  if(!data.rows.length){
    return '<div class="tax-detail-empty">No individual purchases found for this unit in this period.</div>';
  }
  // p.litres is the only fuel-quantity field the backend sends (FuelDetail's
  // stored, already-converted-to-litres column) -- p.quantity/p.measure are
  // the as-imported raw reading (whatever unit that purchase's receipt used)
  // and aren't unit-toggle-aware, so they're dropped here in favor of one
  // column that actually respects the page's Gallons/Litres toggle, same as
  // the main table's Fuel column.
  // One $/Litre-or-Gallon + Cost pair per mode (Internal/External/Combined), same three
  // modes as every other level of this report -- p.unitPrice{Mode}/p.cost{Mode} come from
  // the actual Fuel Pricing rate(s) in effect on THIS purchase's own date (see
  // api/data.php's mode=detail query) -- null for a mode whenever that mode's rate isn't
  // on file for this purchase's date, shown as "no pricing" rather than a blank cell that
  // could read as a data-loading gap. unitPrice{Mode} is always $/litre from the API
  // (that's the unit Fuel Pricing itself is priced in) -- same avgPriceToDisplay()
  // conversion the stat bar uses so these columns respect the page's Gallons/Litres
  // toggle instead of always showing $/Litre even when Gallons is selected.
  function priceCostCells(p, mode){
    const displayPrice = avgPriceToDisplay(p['unitPrice' + mode]);
    const priceText = displayPrice != null ? '$' + Number(displayPrice).toFixed(4) : '&mdash;';
    const cost = p['cost' + mode];
    const costText = cost != null
      ? '$' + Number(cost).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })
      : '<span class="cost-none" title="This purchase\'s date falls outside every Fuel Pricing date range on file">no pricing</span>';
    const actAttrs = p['isActual' + mode]
      ? ' class="actual-val" title="Recorded on the purchase (Fuel Detail), not calculated from the pricing table"' : '';
    return `<td${actAttrs} style="text-align:right;">${priceText}</td><td${actAttrs} style="text-align:right;">${costText}</td>`;
  }
  const rowsHTML = data.rows.map(p => {
    const litres = p.litres != null ? Number(p.litres) : null;
    const gallons = litres != null ? litres / 3.78541 : null;
    return `
    <tr>
      <td style="text-align:left;">${esc(formatDayLabel(p.purchaseDate))}</td>
      <td style="text-align:right;">${fmtNum(fuelToDisplay(gallons, litres), 2)}</td>
      <td style="text-align:left;">${esc(p.stateProvince || '')}</td>
      <td style="text-align:left; white-space:normal; word-break:break-word; min-width:200px;">${esc(p.location || '')}</td>
      <td style="text-align:left;">${esc(p.invoice || '')}</td>
      ${priceCostCells(p, 'Internal')}
      ${priceCostCells(p, 'External')}
      ${priceCostCells(p, 'Combined')}
      <td style="text-align:right;">${fmtCostDiff(p.costExternal, p.costInternal)}</td>
      <td style="text-align:right;">${fmtCostDiff(p.costCombined, p.costInternal)}</td>
      <td style="text-align:right;">${fmtCostDiff(p.costCombined, p.costExternal)}</td>
    </tr>
  `;
  }).join('');
  const priceLabelBase = esc(avgPriceLabel().replace('Avg ', ''));
  let html = `
    <table>
      <thead>
        <tr>
          <th style="text-align:left;">Date</th>
          <th>${esc(fuelLabel())}</th>
          <th style="text-align:left;">St/Prov</th>
          <th style="text-align:left;">Location</th>
          <th style="text-align:left;">Invoice</th>
          <th>Internal ${priceLabelBase}</th>
          <th>Int Cost</th>
          <th>External ${priceLabelBase}</th>
          <th>Ext Cost</th>
          <th>Combined ${priceLabelBase}</th>
          <th>Comb Cost</th>
          <th>Ext &minus; Int</th>
          <th>Comb &minus; Int</th>
          <th>Comb &minus; Ext</th>
        </tr>
      </thead>
      <tbody>${rowsHTML}</tbody>
    </table>
  `;
  if(data.truncated){
    html += `<div class="tax-detail-note">Showing the first ${data.rows.length.toLocaleString()} of ${data.total.toLocaleString()} purchases.</div>`;
  }
  return html;
}
function fmtMoneyPlain(v){
  if(v === null || v === undefined || isNaN(v)) return '&mdash;';
  return '$' + Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}
// ---- Orders section: orders delivered OR picked up by this unit in this row's period
// (api/orders.php). Only orders whose DELIVERY unit matches are in the Order Fuel Surcharge
// column, so pickup-only orders are dimmed and left out of the totals line.
const taxOrderCache = {}; // taxId -> orders response
function ordersTableHTML(data){
  if(!data.rows.length){
    return '<div class="tax-detail-empty">No orders found for this unit in this period.</div>';
  }
  let tw = 0, tm = 0, trv = 0, tf = 0, pickupOnly = 0;
  const rowsHTML = data.rows.map(o => {
    if(o.counted){ tw += o.weight || 0; tm += o.miles || 0; trv += o.revenue || 0; tf += o.fuel || 0; }
    else pickupOnly++;
    return `<tr${o.counted ? '' : ' class="pickup-only" title="Picked up by this unit but delivered by another -- not in Order Fuel Surcharge"'}>
      <td style="text-align:left;">${esc(o.date || '')}</td>
      <td style="text-align:left;">${esc(o.order || '')}</td>
      <td style="text-align:right;">${fmtNum(o.weight, 0)}</td>
      <td style="text-align:right;">${fmtNum(o.miles, 0)}</td>
      <td style="text-align:right;">${fmtMoneyPlain(o.revenue)}</td>
      <td style="text-align:right;">${fmtMoneyPlain(o.fuel)}</td>
      <td style="text-align:left;">${esc(o.pickupUnit || '')}</td>
      <td style="text-align:left;">${esc(o.deliveryUnit || '')}</td>
      <td style="text-align:left;">${esc(o.trailer || '')}</td>
    </tr>`;
  }).join('');
  let html = `<table class="orders-table"><thead><tr>
      <th style="text-align:left;">Delivered</th><th style="text-align:left;">Order #</th><th>Weight</th><th>Miles</th><th>Revenue</th><th>Fuel Surcharge</th>
      <th style="text-align:left;">Pickup Unit #</th><th style="text-align:left;">Delivery Unit #</th><th style="text-align:left;">Trailer #</th>
    </tr></thead><tbody>${rowsHTML}</tbody><tfoot><tr>
      <td style="text-align:left;" colspan="2">Total (delivered by this unit)</td><td style="text-align:right;">${fmtNum(tw, 0)}</td><td style="text-align:right;">${fmtNum(tm, 0)}</td><td style="text-align:right;">${fmtMoneyPlain(trv)}</td><td style="text-align:right;">${fmtMoneyPlain(tf)}</td><td colspan="3"></td>
    </tr></tfoot></table>`;
  if(pickupOnly) html += `<div class="tax-detail-note">Dimmed rows (${pickupOnly}) were picked up by this unit but delivered by another, so they are not in the totals or the Order Fuel Surcharge column.</div>`;
  if(data.truncated) html += `<div class="tax-detail-note">Showing the first ${data.rows.length.toLocaleString()} of ${data.total.toLocaleString()} orders.</div>`;
  return html;
}
// ---- Collapsible sections. The collapsed/expanded choice is remembered per browser for each
// section type (not per row).
const SEC_STORE_KEY = 'fuel-summary-detail-collapsed';
let collapsedSecs = {};
try { const v = JSON.parse(localStorage.getItem(SEC_STORE_KEY) || '{}'); if(v && typeof v === 'object') collapsedSecs = v; } catch(e) { /* fine */ }
function saveCollapsedSecs(){ try { localStorage.setItem(SEC_STORE_KEY, JSON.stringify(collapsedSecs)); } catch(e) { /* ignore */ } }
function setSecCount(bodyEl, n){
  const sec = bodyEl.closest('.dsec');
  const c = sec && sec.querySelector('.dsec-count');
  if(c) c.textContent = '(' + Number(n).toLocaleString() + ')';
}
function secHTML(key, title){
  const collapsed = !!collapsedSecs[key];
  return `<div class="dsec${collapsed ? ' collapsed' : ''}" data-sec="${key}">
    <div class="dsec-head" role="button" tabindex="0" aria-expanded="${collapsed ? 'false' : 'true'}">
      <span class="chevron">&#9656;</span><span class="dsec-title">${title}</span><span class="dsec-count"></span></div>
    <div class="dsec-body"></div></div>`;
}
function toggleSec(head){
  const sec = head.closest('.dsec');
  const collapsed = sec.classList.toggle('collapsed');
  head.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
  collapsedSecs[sec.dataset.sec] = collapsed;
  saveCollapsedSecs();
}
document.addEventListener('click', e => {
  const head = e.target.closest('.dsec-head');
  if(head) toggleSec(head);
});
document.addEventListener('keydown', e => {
  if(e.key !== 'Enter' && e.key !== ' ') return;
  const head = e.target.closest && e.target.closest('.dsec-head');
  if(head){ e.preventDefault(); toggleSec(head); }
});
function loadTaxPurchases(taxId, bodyEl){
  bodyEl.innerHTML = '<div class="tax-detail-loading">Loading purchases&hellip;</div>';
  const params = new URLSearchParams({ mode: 'detail', id: taxId });
  fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(!data.ok){ bodyEl.innerHTML = `<div class="tax-detail-note">Couldn't load: ${esc(data.error)}</div>`; return; }
      taxDetailCache[taxId] = data;
      bodyEl.innerHTML = taxDetailTableHTML(data);
      setSecCount(bodyEl, data.total != null ? data.total : data.rows.length);
    })
    .catch(err => { bodyEl.innerHTML = `<div class="tax-detail-note">Couldn't load purchases.</div>`; console.error(err); });
}
function loadTaxOrders(taxId, bodyEl){
  bodyEl.innerHTML = '<div class="tax-detail-loading">Loading orders&hellip;</div>';
  fetch('api/orders.php?id=' + encodeURIComponent(taxId))
    .then(r => r.json())
    .then(data => {
      if(!data.ok){ bodyEl.innerHTML = `<div class="tax-detail-note">Couldn't load: ${esc(data.error)}</div>`; return; }
      taxOrderCache[taxId] = data;
      bodyEl.innerHTML = ordersTableHTML(data);
      setSecCount(bodyEl, data.total);
    })
    .catch(err => { bodyEl.innerHTML = `<div class="tax-detail-note">Couldn't load orders.</div>`; console.error(err); });
}
function fillTaxDetail(id, wrapEl){
  if(!wrapEl.querySelector('.dsec')){
    wrapEl.innerHTML = secHTML('purchases', 'Fuel purchases') + secHTML('orders', 'Orders');
  }
  const pBody = wrapEl.querySelector('.dsec[data-sec="purchases"] .dsec-body');
  const oBody = wrapEl.querySelector('.dsec[data-sec="orders"] .dsec-body');
  if(taxDetailCache[id]){
    pBody.innerHTML = taxDetailTableHTML(taxDetailCache[id]);
    setSecCount(pBody, taxDetailCache[id].total != null ? taxDetailCache[id].total : taxDetailCache[id].rows.length);
  } else loadTaxPurchases(id, pBody);
  if(taxOrderCache[id]){
    oBody.innerHTML = ordersTableHTML(taxOrderCache[id]);
    setSecCount(oBody, taxOrderCache[id].total);
  } else loadTaxOrders(id, oBody);
}
function toggleTaxRow(row){
  const id = row.dataset.id;
  const detailRow = document.querySelector(`.tax-detail-row[data-detail-for="${CSS.escape(id)}"]`);
  if(!detailRow) return;
  const opening = detailRow.style.display === 'none';
  detailRow.style.display = opening ? 'table-row' : 'none';
  row.classList.toggle('expanded', opening);
  if(!opening) return;
  fillTaxDetail(id, detailRow.querySelector('.tax-detail-wrap'));
}
document.getElementById('fuelTableBody').addEventListener('click', e => {
  const taxRow = e.target.closest('tr.tax-row');
  if(taxRow){ toggleTaxRow(taxRow); return; }
  const groupRow = e.target.closest('tr.group-row');
  if(groupRow){ toggleGroupRow(groupRow); return; }
});
function clearDetailCache(){
  for(const k in taxDetailCache) delete taxDetailCache[k];
  for(const k in taxOrderCache) delete taxOrderCache[k];
}

document.getElementById('fuelTableHead').addEventListener('click', e => {
  const th = e.target.closest('th[data-sort]');
  if(!th) return;
  const key = th.dataset.sort;
  if(state.sort === key){
    state.dir = state.dir === 'ASC' ? 'DESC' : 'ASC';
  } else {
    state.sort = key;
    state.dir = 'ASC';
  }
  state.page = 1;
  fetchData();
});

document.getElementById('pagerPrev').addEventListener('click', () => { if(state.page > 1){ state.page--; fetchData(); } });
document.getElementById('pagerNext').addEventListener('click', () => { state.page++; fetchData(); });

// ---- Filters ----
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
  state.start = start; state.end = end;
  document.getElementById('startDateInput').value = start;
  document.getElementById('endDateInput').value = end;
  state.page = 1;
  clearDetailCache();
  clearGroupDetailCache();
  refreshLookups().then(() => fetchData());
  fetchTrend();
}

// keepValues/the return value are always arrays now (see state's comment) --
// [] means "All" is in effect for that dimension. String() comparison
// because a numeric dropdown (Year) round-trips through JSON as a number
// while a checkbox's value is always a string.
// Fills a .cb-list container (by id) with one checkbox per option plus a
// leading "All" checkbox; the field's group label ("Unit", "Make", ...) is
// its own static element in the markup, not baked into the list.
function populateCheckboxList(id, options, keepValues){
  const container = document.getElementById(id);
  const kept = (keepValues || []).filter(v => options.some(o => String(o) === String(v))).map(String);
  const allChecked = kept.length === 0;
  container.innerHTML = `
    <label class="cb-option cb-option-all"><input type="checkbox" class="cb-input" data-cb-all ${allChecked ? 'checked' : ''}><span>All</span></label>
    ${options.map(o => `<label class="cb-option"><input type="checkbox" class="cb-input" value="${esc(o)}" ${kept.includes(String(o)) ? 'checked' : ''}><span>${esc(o)}</span></label>`).join('')}
  `;
  return kept;
}
// Reads a checkbox list's current selection back out after a change, once
// enforceCheckboxExclusivity() below has already reconciled "All" against
// the real values for this event; this just forces "All" back on if nothing
// real ended up checked, rather than leaving an ambiguous empty state.
function resolveCheckboxValues(container){
  const boxes = [...container.querySelectorAll('.cb-input')];
  const allBox = boxes.find(b => b.hasAttribute('data-cb-all'));
  const real = boxes.filter(b => !b.hasAttribute('data-cb-all') && b.checked).map(b => b.value);
  if(allBox) allBox.checked = real.length === 0;
  return real;
}
// Independent checkboxes (unlike a native <select multiple>) can end up with
// "All" and a real value both checked at once: clicking "All" clears every
// real checkbox in the list, and checking any real value clears "All".
function enforceCheckboxExclusivity(container, input){
  if(input.hasAttribute('data-cb-all')){
    if(input.checked){
      container.querySelectorAll('.cb-input:not([data-cb-all])').forEach(b => b.checked = false);
    }
  } else if(input.checked){
    const allBox = container.querySelector('.cb-input[data-cb-all]');
    if(allBox) allBox.checked = false;
  }
}
let ALL_UNITS = [];
let lookupsSeq = 0;
function refreshLookups(){
  const seq = ++lookupsSeq;
  const params = new URLSearchParams({
    mode: 'lookups', start: state.start, end: state.end,
    unit: state.unit, vehicleType: state.vehicleType, active: state.active,
    assetMake: state.assetMake, assetModel: state.assetModel, assetYear: state.assetYear,
    engineMake: state.engineMake, engineModel: state.engineModel, cabType: state.cabType,
    purchaseLocation: state.purchaseLocation,
  });
  return fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(seq !== lookupsSeq || !data.ok) return;
      ALL_UNITS = data.units;
      state.unit = populateCheckboxList('unitSelect', data.units, state.unit);
      state.vehicleType = populateCheckboxList('vehicleTypeSelect', data.vehicleTypes, state.vehicleType);
      state.assetMake = populateCheckboxList('assetMakeSelect', data.assetMakes, state.assetMake);
      state.assetModel = populateCheckboxList('assetModelSelect', data.assetModels, state.assetModel);
      state.assetYear = populateCheckboxList('assetYearSelect', data.assetYears, state.assetYear);
      state.cabType = populateCheckboxList('cabTypeSelect', data.cabTypes, state.cabType);
      state.engineMake = populateCheckboxList('engineMakeSelect', data.engineMakes, state.engineMake);
      state.engineModel = populateCheckboxList('engineModelSelect', data.engineModels, state.engineModel);
      state.purchaseLocation = populateCheckboxList('purchaseLocationSelect', data.purchaseLocations, state.purchaseLocation);
    })
    .catch(err => console.error(err));
}
document.getElementById('unitSelect').addEventListener('change', e => {
  if(!e.target.classList.contains('cb-input')) return;
  const container = document.getElementById('unitSelect');
  enforceCheckboxExclusivity(container, e.target);
  state.unit = resolveCheckboxValues(container); state.page = 1;
  clearDetailCache();
  clearGroupDetailCache();
  refreshLookups().then(() => fetchData());
  fetchTrend();
});
document.getElementById('activeSeg').addEventListener('click', e => {
  const b = e.target.closest('button'); if(!b) return;
  [...document.getElementById('activeSeg').children].forEach(x => x.classList.toggle('active', x === b));
  state.active = b.dataset.active; state.page = 1;
  clearDetailCache();
  clearGroupDetailCache();
  refreshLookups().then(() => fetchData());
  fetchTrend();
});
document.getElementById('vehicleTypeSelect').addEventListener('change', e => {
  if(!e.target.classList.contains('cb-input')) return;
  const container = document.getElementById('vehicleTypeSelect');
  enforceCheckboxExclusivity(container, e.target);
  state.vehicleType = resolveCheckboxValues(container); state.page = 1;
  clearDetailCache();
  clearGroupDetailCache();
  refreshLookups().then(() => fetchData());
  fetchTrend();
});
[
  ['assetMakeSelect', 'assetMake'],
  ['assetModelSelect', 'assetModel'],
  ['assetYearSelect', 'assetYear'],
  ['cabTypeSelect', 'cabType'],
  ['engineMakeSelect', 'engineMake'],
  ['engineModelSelect', 'engineModel'],
  ['purchaseLocationSelect', 'purchaseLocation'],
].forEach(([elId, stateKey]) => {
  document.getElementById(elId).addEventListener('change', e => {
    if(!e.target.classList.contains('cb-input')) return;
    const container = document.getElementById(elId);
    enforceCheckboxExclusivity(container, e.target);
    state[stateKey] = resolveCheckboxValues(container); state.page = 1;
    clearDetailCache();
    clearGroupDetailCache();
    refreshLookups().then(() => fetchData());
  fetchTrend();
  });
});
// ---- Search (unit only) ----
const searchInput = document.getElementById('assetSearchInput');
const searchResults = document.getElementById('assetSearchResults');
function renderSearchResults(query){
  const q = query.trim().toLowerCase();
  if(!q){ searchResults.classList.remove('open'); return; }
  const hits = ALL_UNITS.filter(u => String(u).toLowerCase().includes(q)).slice(0, 10)
    .map(u => ({ value: u, label: 'Unit ' + u }));
  searchResults.innerHTML = hits.length
    ? hits.map(h => `<div class="asset-result-item" data-value="${esc(h.value)}"><div class="asset-result-name">${esc(h.label)}</div></div>`).join('')
    : '<div class="asset-result-empty">No matches</div>';
  searchResults.classList.add('open');
}
searchInput.addEventListener('input', e => renderSearchResults(e.target.value));
searchInput.addEventListener('focus', e => { if(e.target.value.trim()) renderSearchResults(e.target.value); });
searchResults.addEventListener('click', e => {
  const item = e.target.closest('.asset-result-item');
  if(!item || !item.dataset.value) return;
  // Adds to the current Unit selection rather than replacing it, so the
  // search box is a fast way to build up a multi-unit selection.
  const val = item.dataset.value;
  if(!state.unit.includes(val)) state.unit = [...state.unit, val];
  const unitList = document.getElementById('unitSelect');
  const cb = [...unitList.querySelectorAll('.cb-input')].find(b => b.value === val);
  if(cb) cb.checked = true;
  const allBox = unitList.querySelector('.cb-input[data-cb-all]');
  if(allBox) allBox.checked = false;
  state.page = 1;
  searchResults.classList.remove('open');
  searchInput.value = '';
  clearDetailCache();
  clearGroupDetailCache();
  refreshLookups().then(() => fetchData());
  fetchTrend();
});
document.addEventListener('click', e => {
  if(!document.getElementById('assetSearch').contains(e.target)) searchResults.classList.remove('open');
});

document.getElementById('resetSelectionsBtn').addEventListener('click', () => {
  state.unit = []; state.vehicleType = []; state.active = 'both'; state.page = 1;
  [...document.getElementById('activeSeg').children].forEach(x => x.classList.toggle('active', x.dataset.active === 'both'));
  clearDetailCache();
  clearGroupDetailCache();
  refreshLookups().then(() => fetchData());
  fetchTrend();
});
document.getElementById('resetAssetDetailsBtn').addEventListener('click', () => {
  state.assetMake = []; state.assetModel = []; state.assetYear = [];
  state.cabType = []; state.engineMake = []; state.engineModel = [];
  state.page = 1;
  clearDetailCache();
  clearGroupDetailCache();
  refreshLookups().then(() => fetchData());
  fetchTrend();
});

function rerenderTableInPlace(){
  renderTableHead();
  if(state.group === 'none') renderTable(lastRows);
  else renderGroupTable(lastGroups);
}
document.getElementById('distanceUnitSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.distanceUnit = e.target.dataset.unit;
  if(lastStats) renderStats(lastStats);
  rerenderTableInPlace();
  renderTrendChart();
});
document.getElementById('fuelUnitSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.fuelUnit = e.target.dataset.unit;
  if(lastStats) renderStats(lastStats);
  rerenderTableInPlace();
  renderTrendChart();
});
document.getElementById('economyUnitSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  state.economyUnit = e.target.dataset.unit;
  if(lastStats) renderStats(lastStats);
  rerenderTableInPlace();
  renderTrendChart();
});

// ---- Trend Chart pop-out (same format as Truck Report: a modal with a
// metric-filter seg and a Chart.js canvas). FuelTaxData is already monthly
// (one row per Unit/Fuel Type/Month), so this trends by month rather than
// by day -- there's no finer grain to show.
function trendMetricLabel(m){
  if(m.unitGroup === 'distance') return `${m.title} (${distLabel()})`;
  if(m.unitGroup === 'fuel') return `${m.title} (${fuelLabel()})`;
  if(m.unitGroup === 'economy') return `${m.title} (${economyLabel()})`;
  if(m.unitGroup === 'costfuel') return `${m.title} (${avgPriceLabel().replace('Avg ', '')})`;
  if(m.unitGroup === 'costdist') return `${m.title} (${costPerDistLabel()})`;
  return m.title;
}
// Just the unit portion of trendMetricLabel() above, for a shared y-axis title
// when every selected metric happens to share a unitGroup.
function trendUnitLabel(m){
  if(m.unitGroup === 'distance') return distLabel();
  if(m.unitGroup === 'fuel') return fuelLabel();
  if(m.unitGroup === 'economy') return economyLabel();
  if(m.unitGroup === 'costfuel') return avgPriceLabel().replace('Avg ', '');
  if(m.unitGroup === 'costdist') return costPerDistLabel();
  if(m.unitGroup === 'costdiff') return '$';
  return '';
}
function formatTrendValue(m, v){
  if(v === null || v === undefined || isNaN(v)) return '';
  if(m.unitGroup === 'costfuel' || m.unitGroup === 'costdist') return '$' + Number(v).toFixed(4);
  // Raw $ difference, not a per-fuel/per-distance rate -- 2 decimals like any other
  // dollar total on this page, with a sign so a negative month (cheaper, not pricier)
  // reads as such rather than just a smaller number.
  if(m.unitGroup === 'costdiff') return (v < 0 ? '−$' : '$') + Math.abs(Number(v)).toFixed(2);
  const decimals = m.unitGroup === 'economy' ? 2 : 0;
  return fmtNum(v, decimals);
}
function shortMonthLabel(monthStr){
  if(!monthStr) return '';
  const d = new Date(monthStr + '-01T00:00:00Z');
  if(isNaN(d.getTime())) return monthStr;
  return d.toLocaleDateString('en-US', { month: 'short', year: '2-digit', timeZone: 'UTC' });
}

let trendChartInstance = null;
let trendChartVisible = false;
// Multi-select metric picker -- a person checks off any combination of
// TREND_METRICS to plot together (same "Choose Columns..." popover pattern the main
// table's column selector uses), rather than the old one-at-a-time seg plus a fixed
// "All" bundle. Starts with the same 5 metrics the old "All" button plotted, so the
// chart isn't empty the first time someone opens it.
let trendSelectedMetrics = new Set(ALL_TREND_KEYS);
function renderTrendMetricPopover(){
  document.getElementById('trendMetricPopover').innerHTML = TREND_METRICS.map(m => {
    const checked = trendSelectedMetrics.has(m.key) ? 'checked' : '';
    return `<label><input type="checkbox" data-trend-metric-key="${m.key}" ${checked}>${esc(m.title)}</label>`;
  }).join('');
}
document.getElementById('trendMetricBtn').addEventListener('click', e => {
  e.stopPropagation();
  const pop = document.getElementById('trendMetricPopover');
  const opening = pop.style.display === 'none';
  if(opening) renderTrendMetricPopover();
  pop.style.display = opening ? 'block' : 'none';
});
document.getElementById('trendMetricPopover').addEventListener('click', e => e.stopPropagation());
document.getElementById('trendMetricPopover').addEventListener('change', e => {
  const key = e.target.dataset.trendMetricKey;
  if(!key) return;
  if(e.target.checked) trendSelectedMetrics.add(key); else trendSelectedMetrics.delete(key);
  renderTrendChart();
});
document.addEventListener('click', () => {
  const pop = document.getElementById('trendMetricPopover');
  if(pop) pop.style.display = 'none';
});

// Shows (or hides) a plain-text reason in place of the canvas -- so a chart
// that can't render for some reason (library didn't load, no data for the
// current filters, fetch failed) says why instead of just sitting blank.
function setTrendChartMessage(msg){
  const msgEl = document.getElementById('trendChartMessage');
  const canvas = document.getElementById('trendChartCanvas');
  if(!msgEl || !canvas) return;
  if(msg){
    msgEl.textContent = msg;
    msgEl.style.display = 'block';
    canvas.style.display = 'none';
  } else {
    msgEl.style.display = 'none';
    canvas.style.display = '';
  }
}

function renderTrendChart(){
  const canvas = document.getElementById('trendChartCanvas');
  if(!canvas) return;
  // Only bother rendering while the pop-out modal is actually open -- avoids
  // wasted work and Chart.js sizing glitches on a zero-size canvas.
  if(!trendChartVisible) return;

  if(typeof Chart === 'undefined'){
    setTrendChartMessage('Chart library failed to load (the local copy at assets/vendor/chart.umd.min.js) -- check that the file is on the server, then reload the page.');
    return;
  }

  if(trendChartInstance){ trendChartInstance.destroy(); trendChartInstance = null; }
  const months = lastTrendMonths;
  if(!months || !months.length){
    setTrendChartMessage('No fuel tax rows for the current date range and filters -- try widening the date range.');
    return;
  }
  setTrendChartMessage(null);

  const labels = months.map(m => shortMonthLabel(m.month));
  const activeMetrics = TREND_METRICS.filter(m => trendSelectedMetrics.has(m.key));
  if(!activeMetrics.length){
    setTrendChartMessage('Select at least one metric (top right) to see a trend.');
    return;
  }
  // More than one metric at once can mean very different scales (miles, gallons, mpg,
  // $) -- per the one-axis rule, that means one shared chart only works if every series
  // is indexed to a common base, so each line is normalized to 0-100% of its own max
  // rather than plotted in raw units. But when every selected metric shares the same
  // unitGroup (e.g. Cost/Fuel Internal + External + Combined, all $/gal), they're
  // already on one real scale, so there's no need to flatten them to percent -- a
  // single selected metric plots in its own real units on its own axis the same way.
  const multi = activeMetrics.length > 1;
  const sameUnits = multi && new Set(activeMetrics.map(m => m.unitGroup)).size === 1;
  const normalize = multi && !sameUnits;
  const datasets = activeMetrics.map(m => {
    // null (not 0) means "no data this month" -- for the cost metrics that's a real,
    // common case (a month with no priced litres at all), and coercing it to 0 would
    // draw a misleading drop to $0 instead of a gap.
    const raw = months.map(mo => { const v = m.getVal(mo); return (v === null || v === undefined || isNaN(v)) ? null : Number(v); });
    const nums = raw.filter(v => v !== null);
    const maxVal = nums.length ? Math.max(...nums, 0) : 0;
    const values = (normalize && maxVal > 0) ? raw.map(v => v === null ? null : (v / maxVal) * 100) : raw;
    return {
      label: trendMetricLabel(m),
      data: values,
      rawData: raw,
      spanGaps: true,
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
    x: { grid: { color: '#eef2f8' }, ticks: { color: '#6b7686', font: { size: 10 } } },
    y: normalize
      ? { grid: { color: '#eef2f8' }, ticks: { color: '#6b7686', font: { size: 10 }, callback: v => v + '%' }, title: { display: true, text: 'Percent of each metric\'s peak month', color: '#6b7686', font: { size: 10 } } }
      : { grid: { color: '#eef2f8' }, ticks: { color: '#6b7686', font: { size: 10 } }, title: sameUnits ? { display: true, text: trendUnitLabel(activeMetrics[0]), color: '#6b7686', font: { size: 10 } } : undefined },
  };

  try {
    trendChartInstance = new Chart(canvas, {
      type: 'line',
      data: { labels, datasets },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: { display: multi, position: 'top', labels: { color: '#1b2430', font: { size: 11 } } },
          tooltip: {
            callbacks: {
              label: ctx => {
                const m = ctx.dataset.metricRef;
                const raw = ctx.dataset.rawData ? ctx.dataset.rawData[ctx.dataIndex] : ctx.parsed.y;
                if(raw === null && (m.unitGroup === 'costfuel' || m.unitGroup === 'costdist' || m.unitGroup === 'costdiff')){
                  return `${trendMetricLabel(m)}: no pricing data`;
                }
                return `${trendMetricLabel(m)}: ${formatTrendValue(m, raw)}`;
              },
            },
          },
        },
        scales,
      },
    });
  } catch(err) {
    console.error(err);
    setTrendChartMessage(`Chart failed to render: ${err.message}`);
  }
}

document.getElementById('trendChartOpenSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON' || !e.target.dataset.openTrendChart) return;
  trendChartVisible = true;
  document.getElementById('trendChartOverlay').style.display = 'flex';
  // Pin the box to a fixed position/size right away, before the user can touch the
  // resize handle -- see the note below on why pinning has to happen before any native
  // resize drag starts, not during one.
  pinTrendChartInPlace();
  renderTrendChart();
});
document.getElementById('trendChartClose').addEventListener('click', () => {
  trendChartVisible = false;
  document.getElementById('trendChartOverlay').style.display = 'none';
});
// Close only when the click's mousedown ALSO started on the bare backdrop, not just
// its mouseup/click target -- otherwise dragging the modal by its header (or
// stretching it via the resize handle) and letting go past the box's edge lands the
// mouseup on the backdrop behind it, which a target-only check would mistake for a
// click-to-close and silently dismiss the whole chart back to the table.
let trendOverlayMousedownOnBackdrop = false;
document.getElementById('trendChartOverlay').addEventListener('mousedown', e => {
  trendOverlayMousedownOnBackdrop = (e.target.id === 'trendChartOverlay');
});
document.getElementById('trendChartOverlay').addEventListener('click', e => {
  if(e.target.id === 'trendChartOverlay' && trendOverlayMousedownOnBackdrop){
    trendChartVisible = false;
    document.getElementById('trendChartOverlay').style.display = 'none';
  }
});

// ---- Drag the Trend Chart modal by its header, and stretch it with the browser's own
// resize handle (.modal-box's CSS resize:both, bottom-right corner) -- a fixed
// centered/sized popup gets cramped once several trend lines and a legend are showing
// at once. Dragging switches the modal from the overlay's flex-centered layout to an
// explicit fixed position/size so it then stays wherever it's moved to -- including
// across a resize, since resize alone doesn't touch left/top. Both the position and
// size persist for the rest of the page session (the overlay is only ever
// hidden/shown, never removed), the same way the "Choose Columns..." selection
// persists while the page is open.
//
// pinTrendChartInPlace() is called from the open handler above, BEFORE the user can
// touch anything -- not lazily on the first drag/resize. Pinning mid-resize (e.g. from
// a ResizeObserver callback reacting to the box's own size changing) swaps the box
// from a flex-centered layout item to position:fixed while the browser's native resize
// drag is still tracking it, which cancels/confuses that drag for the width axis (the
// browser was measuring the drag against the flex-centered box's shifting horizontal
// position; height happened to keep working because centering never moved its top).
// Pinning up front means the box is already a plain fixed-position box, with nothing
// about its layout mode changing mid-drag, before either handle is ever touched.
function pinTrendChartInPlace(){
  const box = document.querySelector('#trendChartOverlay .modal-box');
  if(!box || box.style.position === 'fixed') return;
  const rect = box.getBoundingClientRect();
  box.style.position = 'fixed';
  box.style.margin = '0';
  box.style.left = rect.left + 'px';
  box.style.top = rect.top + 'px';
  box.style.width = rect.width + 'px';
  box.style.height = rect.height + 'px';
}
(function(){
  const overlay = document.getElementById('trendChartOverlay');
  const box = overlay.querySelector('.modal-box');
  const header = overlay.querySelector('.modal-header');
  let dragging = false, startX = 0, startY = 0, startLeft = 0, startTop = 0;
  header.addEventListener('mousedown', e => {
    // Don't start a drag from the Metrics button/popover or the close button --
    // those need their own clicks to land normally.
    if(e.target.closest('button') || e.target.closest('#trendMetricGroup')) return;
    pinTrendChartInPlace();
    const rect = box.getBoundingClientRect();
    startX = e.clientX; startY = e.clientY;
    startLeft = rect.left; startTop = rect.top;
    dragging = true;
    document.body.style.userSelect = 'none';
    e.preventDefault();
  });
  document.addEventListener('mousemove', e => {
    if(!dragging) return;
    const margin = 40; // keeps at least a grabbable sliver of the header on-screen
    const newLeft = Math.max(margin - box.offsetWidth, Math.min(startLeft + (e.clientX - startX), window.innerWidth - margin));
    const newTop = Math.max(0, Math.min(startTop + (e.clientY - startY), window.innerHeight - margin));
    box.style.left = newLeft + 'px';
    box.style.top = newTop + 'px';
  });
  document.addEventListener('mouseup', () => {
    if(!dragging) return;
    dragging = false;
    document.body.style.userSelect = '';
  });
  // Defensive fallback only -- the box should already be pinned by the time anyone can
  // reach the resize handle (see pinTrendChartInPlace() above); pinTrendChartInPlace()
  // itself no-ops once already pinned, so this never runs mid-resize in the normal case.
  new ResizeObserver(() => { if(trendChartVisible) pinTrendChartInPlace(); }).observe(box);
})();

let trendFetchSeq = 0;
function fetchTrend(){
  const seq = ++trendFetchSeq;
  const params = new URLSearchParams({
    mode: 'trend', start: state.start, end: state.end, unit: state.unit, vehicleType: state.vehicleType, active: state.active,
    assetMake: state.assetMake, assetModel: state.assetModel, assetYear: state.assetYear,
    engineMake: state.engineMake, engineModel: state.engineModel, cabType: state.cabType,
    purchaseLocation: state.purchaseLocation,
  });
  fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(seq !== trendFetchSeq) return;
      if(!data.ok){
        console.error(data.error);
        lastTrendMonths = [];
        setTrendChartMessage(`Couldn't load trend data: ${data.error}`);
        return;
      }
      lastTrendMonths = data.months;
      renderTrendChart();
    })
    .catch(err => {
      console.error(err);
      lastTrendMonths = [];
      setTrendChartMessage("Couldn't load trend data (network error) -- see the browser console for details.");
    });
}

// ---- Unmatched order fuel surcharge pop-out (api/data.php?mode=unmatched) ----
function openUnmatched(){
  const overlay = document.getElementById('unmatchedOverlay');
  const body = document.getElementById('unmatchedBody');
  overlay.style.display = 'flex';
  body.innerHTML = '<div class="tax-detail-loading">Loading&hellip;</div>';
  const params = new URLSearchParams({ mode: 'unmatched', start: state.start, end: state.end });
  fetch(API_URL + '?' + params.toString())
    .then(r => r.json())
    .then(data => {
      if(!data.ok){ body.innerHTML = `<div class="tax-detail-note">Couldn't load: ${esc(data.error)}</div>`; return; }
      if(!data.rows.length){ body.innerHTML = '<div class="tax-detail-empty">Every order delivered in these dates is matched to a unit.</div>'; return; }
      const rowsHTML = data.rows.map(o => `<tr>
        <td style="text-align:left;">${esc(o.date)}</td><td style="text-align:left;">${esc(o.order)}</td>
        <td style="text-align:left;">${esc(o.unit || '—')}</td><td style="text-align:left;">${esc(o.pickupUnit || '')}</td>
        <td style="text-align:left;">${esc(o.billTo || '')}</td><td>${esc(o.currency || '')}</td>
        <td style="text-align:right;">${fmtOrderFuel(o.fuel)}</td><td style="text-align:left;">${esc(o.reason)}</td></tr>`).join('');
      body.innerHTML = `
        <div class="tax-detail-note" style="font-style:normal;padding-bottom:8px;">${data.total.toLocaleString()} order(s), ${fmtOrderFuel(data.fuelTotal)} Fuel Surcharge, delivered ${esc(data.start)} to ${esc(data.end)}. Sorted by largest surcharge first.</div>
        <div class="tax-detail-wrap" style="padding:0;"><table class="orders-table"><thead><tr>
          <th style="text-align:left;">Delivered</th><th style="text-align:left;">Order #</th><th style="text-align:left;">Delivery Unit #</th><th style="text-align:left;">Pickup Unit #</th>
          <th style="text-align:left;">Bill To</th><th>Currency</th><th>Fuel Surcharge</th><th style="text-align:left;">Why not matched</th>
        </tr></thead><tbody>${rowsHTML}</tbody></table></div>
        ${data.truncated ? `<div class="tax-detail-note">Showing the first ${data.rows.length.toLocaleString()} of ${data.total.toLocaleString()} orders.</div>` : ''}`;
    })
    .catch(err => { body.innerHTML = '<div class="tax-detail-note">Couldn\'t load.</div>'; console.error(err); });
}
document.getElementById('fsStats').addEventListener('click', e => { if(e.target.closest('#unmatchedTile')) openUnmatched(); });
document.getElementById('unmatchedClose').addEventListener('click', () => { document.getElementById('unmatchedOverlay').style.display = 'none'; });
document.getElementById('unmatchedOverlay').addEventListener('click', e => { if(e.target.id === 'unmatchedOverlay') e.target.style.display = 'none'; });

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
    start: state.start, end: state.end, unit: state.unit, vehicleType: state.vehicleType, active: state.active,
    assetMake: state.assetMake, assetModel: state.assetModel, assetYear: state.assetYear,
    engineMake: state.engineMake, engineModel: state.engineModel, cabType: state.cabType,
    purchaseLocation: state.purchaseLocation,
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
        renderTable(data.rows);
        document.getElementById('groupCount').textContent = '';
      } else {
        renderGroupTable(data.groups);
        document.getElementById('groupCount').textContent = data.totalGroups.toLocaleString() + ' ' + (GROUP_LABELS[data.group] || 'Group') + ' groups';
      }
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

markSortedHeader();
applyColumnVisibility();
setupYearButtons();
updateMonthQuarterEnabled();
const initialRange = computeSelectedRange();
applyDateRange(initialRange.start, initialRange.end);
</script>
<?php require __DIR__ . '/../../includes/footer.php';
