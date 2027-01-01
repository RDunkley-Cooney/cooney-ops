<?php
require __DIR__ . '/../includes/functions.php';
require_page_access('customer-summary');
require_page_access('cs-daily');
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Day / Week / Month Summary</title>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.css" />
<script src="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js"></script>
<script src="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet-heat.js"></script>
<script src="<?= BASE_URL ?>/assets/vendor/xlsx.full.min.js"></script>
<script src="<?= BASE_URL ?>/assets/vendor/chart.umd.min.js"></script>
<style>
  :root{
    --navy:#12233d; --navy2:#1c3457; --paper:#f6f4ee; --ink:#1b2430; --muted:#6b7686;
    --amber:#e8964a; --amber2:#c9762c; --line:#dedad0; --green:#3f8f5f; --green2:#2c6e46; --red:#c1443f;
  }
  *{box-sizing:border-box;}
  html,body{margin:0;padding:0;height:100%;background:var(--paper);font-family:'Iowan Old Style','Georgia',serif;color:var(--ink);}
  #app{display:flex;flex-direction:column;height:100vh;}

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
    display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px;
    border-bottom:3px solid var(--amber);
  }
  header .title-block{display:flex; flex-direction:column; gap:2px;}
  header h1{ margin:0; font-size:18px; letter-spacing:.03em; font-weight:600; font-family:'Iowan Old Style','Georgia',serif;}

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

  .controls{display:flex; gap:8px; flex-wrap:wrap; align-items:center; font-family:'Helvetica Neue',Arial,sans-serif;}
  .control-group{
    display:flex; flex-direction:column; align-items:center; gap:5px; padding:6px 10px;
    border:1px solid #33507a; border-radius:8px; background:rgba(28,52,87,.35);
  }
  .control-group-label{
    font-size:9px; text-transform:uppercase; letter-spacing:.07em; color:#9aa5bb;
    white-space:nowrap; text-align:center;
  }
  .control-group-row{display:flex; align-items:center; gap:8px; flex-wrap:wrap; justify-content:center;}
  .file-updated-label{font-size:10.5px; color:#a7b0c2; white-space:nowrap;}
  .seg{display:flex; border:1px solid #33507a; border-radius:6px; overflow:hidden;}
  .seg button{
    background:var(--navy2); color:#d8dee8; border:none; padding:6px 12px; font-size:11.5px;
    cursor:pointer; letter-spacing:.02em; font-family:'Helvetica Neue',Arial,sans-serif; border-right:1px solid #33507a;
  }
  .seg button:last-child{border-right:none;}
  .seg button.active{background:var(--amber); color:#241300; font-weight:700;}
  .seg button:hover:not(.active){background:#243f66;}
  .month-select{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px;
    padding:6px 10px; font-size:11.5px; font-family:'Helvetica Neue',Arial,sans-serif; cursor:pointer;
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
  .pick-btn.small{padding:5px 10px; font-size:11px; border-radius:5px;}
  .reload-btn.small{padding:5px 9px; font-size:11px;}
  .toggle-chip{
    display:flex; align-items:center; gap:6px; background:var(--navy2); border:1px solid #33507a; border-radius:6px;
    padding:6px 10px; font-size:11.5px; color:#d8dee8; cursor:pointer; user-select:none;
  }
  .toggle-chip.active{background:var(--green); border-color:var(--green2); color:#eafff0; font-weight:700;}
  .toggle-chip .dot{width:8px;height:8px;border-radius:50%;background:var(--green2);}

  #map{flex:1; min-height:0; background:#eae6d9;}

  .tile-warning{
    position:absolute; z-index:600; top:12px; left:50%; transform:translateX(-50%);
    background:#fdf3e3; border:1px solid var(--amber2); color:#5a3b12; border-radius:7px;
    padding:8px 14px; font-family:'Helvetica Neue',Arial,sans-serif; font-size:11.5px;
    box-shadow:0 3px 10px rgba(0,0,0,.15); display:none; max-width:88%; text-align:center;
  }



  /* No position/right/bottom here -- this is a real Leaflet control
     (position:'bottomright'), so it participates in Leaflet's own corner
     stacking (.leaflet-bottom.leaflet-right) alongside the zoom control
     instead of overlapping it at a fixed spot. */
  .legend-box{
    background:rgba(246,244,238,0.96); border:1px solid var(--line); border-radius:8px;
    padding:10px 14px; font-family:'Helvetica Neue',Arial,sans-serif; font-size:11px; color:var(--ink);
    box-shadow:0 3px 10px rgba(18,35,61,0.18); max-width:220px;
  }
  .legend-box h4{margin:0 0 6px; font-size:11px; letter-spacing:.05em; text-transform:uppercase; color:var(--navy); font-weight:700;}
  .legend-row{display:flex; align-items:center; gap:7px; margin:3px 0;}
  .swatch{width:11px; height:11px; border-radius:50%; flex-shrink:0; border:1px solid rgba(0,0,0,.25);}

  .stat-bar{display:flex; flex-wrap:wrap; gap:0; background:#efece2; border-bottom:1px solid var(--line); font-family:'Helvetica Neue',Arial,sans-serif;}
  .stat{padding:6.75px 18px; border-right:1px solid var(--line); flex-shrink:0; min-width:120px;}
  .stat .k{font-size:9.5px; text-transform:uppercase; letter-spacing:.07em; color:var(--muted);}
  .stat .v{font-size:16px; font-weight:700; color:var(--navy); font-family:'Iowan Old Style',Georgia,serif;}
  .body{flex:1; display:flex; min-height:0;}
  .body.view-map .side{display:none;}
  .body.view-map > div:first-child{flex:1 1 100%;}
  .body.view-table > div:first-child{display:none;}
  .body.view-table .side{flex:1 1 100%; max-width:none;}
  #dailyColumnsFilter{display:none;}
  .body.view-table #dailyColumnsFilter{display:inline-block;}
  .side{
    flex:0 1 auto; min-width:300px; max-width:480px; display:flex; flex-direction:column;
    border-left:1px solid var(--line); background:#fff; font-family:'Helvetica Neue',Arial,sans-serif;
  }
  .side .side-header{padding:14px 18px 10px; border-bottom:1px solid var(--line);}
  .side .side-header .n{font-size:22px; font-weight:700; color:var(--navy); font-family:'Iowan Old Style','Georgia',serif;}
  .side .side-header .l{font-size:11.5px; color:var(--muted);}
  .side .table-search{padding:10px 18px; border-bottom:1px solid var(--line); display:flex; gap:8px; position:relative;}
  .side .table-search input{flex:1; background:#fff; border:1px solid var(--line); border-radius:6px; padding:6px 10px; font-size:11.5px; font-family:inherit;}
  .side .table-wrap{flex:1; overflow:auto;}
  .side table{width:auto; min-width:100%; border-collapse:collapse; font-size:12.5px;}
  .side th{
    text-align:right; padding:8px 12px; background:#f6f4ee; color:var(--navy); font-size:10.5px;
    text-transform:uppercase; letter-spacing:.03em; font-weight:700; position:sticky; top:0;
    border-bottom:1px solid var(--line); cursor:pointer; user-select:none;
  }
  .side th:first-child{text-align:left; position:sticky; left:0; z-index:15; background:#f6f4ee; border-right:1px solid var(--line);}
  .side th:hover{background:#efece2;}
  .side th.sorted::after{content:' \25be'; color:var(--amber2);}
  .side td{padding:7px 12px; border-top:1px solid var(--line); text-align:right; white-space:nowrap;}
  .side td:first-child{text-align:left; white-space:normal; position:sticky; left:0; z-index:2; background:#fff; border-right:1px solid var(--line);}
  .side tr:hover td{background:#faf8f2;}
  .side .dest-name{font-weight:600; color:var(--navy);}
  .side .dest-city{color:var(--muted); font-size:11.5px;}
  .side .empty-state{text-align:center; padding:60px 20px; color:var(--muted); font-size:13px;}
  .columns-btn{
    background:var(--navy2); border:1px solid #33507a; border-radius:6px; padding:6px 12px;
    font-size:11.5px; font-family:inherit; cursor:pointer; color:#d8dee8; white-space:nowrap;
  }
  .columns-btn:hover{border-color:var(--amber);}
  .columns-filter{position:relative;}
  .columns-panel{
    display:none; position:absolute; top:calc(100% + 4px); right:0; z-index:2000;
    background:#fff; border:1px solid var(--line); border-radius:8px; box-shadow:0 6px 18px rgba(18,35,61,.15);
    padding:8px; min-width:190px; max-width:420px; width:max-content; text-align:left; box-sizing:border-box; max-height:320px; overflow-y:auto; overflow-x:hidden;
  }
  .columns-panel.open{display:block;}
  .columns-panel-actions{display:flex; gap:8px; margin-bottom:6px; padding-bottom:6px; border-bottom:1px solid var(--line);}
  .columns-panel-actions button{
    background:none; border:none; color:var(--navy); font-size:10.5px; font-weight:700; cursor:pointer;
    text-decoration:underline; padding:2px 4px; font-family:inherit;
  }
  .columns-option{display:flex; align-items:center; gap:7px; padding:4px 2px; font-size:11.5px; border-radius:5px; cursor:pointer; color:var(--ink);}
  .columns-option:hover{background:#faf8f2;}
  .columns-option input{margin:0;}

  .leaflet-popup-content-wrapper{border-radius:8px; font-family:'Helvetica Neue',Arial,sans-serif;}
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
  .popup-id{font-size:10px; color:var(--muted); font-family:'Helvetica Neue',Arial,sans-serif; font-weight:600;}
  .popup-precision{font-size:9.5px; color:#8a93a3; margin-top:4px; font-style:italic;}
  .popup-billto-header{
    font-size:9.5px; text-transform:uppercase; letter-spacing:.05em; color:var(--muted);
    margin-top:6px; padding-top:5px; border-top:1px solid var(--line); font-weight:700;
  }
  .popup-billto-row{font-size:10.5px; margin:2px 0;}
  .popup-billto-clickable{cursor:pointer; border-radius:3px; padding:2px 3px; margin:1px -3px;}
  .popup-billto-combined{
    font-weight:700; border-bottom:1px dashed var(--line); padding-bottom:4px; margin-bottom:3px;
  }
  .popup-billto-clickable:hover{background:#eef2f8;}
  .popup-billto-clickable span{text-decoration:underline; text-decoration-style:dotted; text-underline-offset:2px;}
  .popup-total-row{font-weight:700; border-top:1px solid var(--line); padding-top:4px; margin-top:4px; color:var(--navy);}
  .billto-filter{position:relative; font-family:'Helvetica Neue',Arial,sans-serif;}
  .billto-btn{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px;
    padding:6px 12px; font-size:11.5px; cursor:pointer; font-family:'Helvetica Neue',Arial,sans-serif;
    display:flex; align-items:center; gap:6px;
  }
  .billto-btn.filtered{background:var(--amber); color:#241300; font-weight:700; border-color:var(--amber2);}
  .billto-btn .caret{font-size:9px;}
  .billto-panel{
    display:none; position:absolute; top:calc(100% + 6px); right:0; z-index:900;
    background:#fff; border:1px solid var(--line); border-radius:8px; box-shadow:0 6px 20px rgba(18,35,61,0.28);
    padding:8px; width:280px; max-height:340px; overflow-y:auto;
  }
  .billto-panel.align-left{ right:auto; left:0; }
  #commodityPanel{width:320px;}
  .customer-search{position:relative; font-family:'Helvetica Neue',Arial,sans-serif;}
  .customer-search-input{
    background:var(--navy2); color:#f2ede1; border:1px solid #33507a; border-radius:6px;
    padding:6px 10px; font-size:11.5px; width:170px; font-family:'Helvetica Neue',Arial,sans-serif;
  }
  .customer-search-input::placeholder{color:#9aa5bb;}
  .customer-search-input:focus{outline:2px solid var(--amber); width:210px;}
  .customer-search-results{
    display:none; position:absolute; top:calc(100% + 6px); left:0; z-index:900;
    background:#fff; border:1px solid var(--line); border-radius:8px; box-shadow:0 6px 20px rgba(18,35,61,0.28);
    width:290px; max-height:320px; overflow-y:auto;
  }
  .customer-search-results.open{display:block;}
  .customer-result-item{
    padding:8px 12px; border-bottom:1px solid var(--line); cursor:pointer; font-family:'Helvetica Neue',Arial,sans-serif;
  }
  .customer-result-item:last-child{border-bottom:none;}
  .customer-result-item:hover{background:#f2f0e8;}
  .customer-result-name{font-weight:700; font-size:12px; color:var(--navy); font-family:'Iowan Old Style',Georgia,serif;}
  .customer-result-meta{font-size:10.5px; color:var(--muted); margin-top:1px;}
  .customer-result-empty{padding:10px 12px; font-size:11px; color:var(--muted); font-style:italic;}
  .reload-btn{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px;
    padding:6px 12px; font-size:11.5px; cursor:pointer; font-family:'Helvetica Neue',Arial,sans-serif;
    font-weight:600;
  }
  .reload-btn:hover{background:#243f66;}
  .reload-btn.active{background:var(--amber); color:#241300; border-color:var(--amber2);}
  .loading-overlay{
    position:fixed; inset:0; z-index:2000; background:var(--paper);
    display:flex; align-items:center; justify-content:center; padding:20px;
  }
  .picker-box{
    text-align:center; font-family:'Helvetica Neue',Arial,sans-serif; color:var(--navy);
    max-width:440px; width:100%;
  }
  .picker-box h2{
    font-family:'Iowan Old Style','Georgia',serif; font-size:24px; margin:0 0 8px; color:var(--navy);
  }
  .picker-sub{font-size:12.5px; color:var(--muted); margin:0 0 22px; line-height:1.5;}
  .drop-zone{
    border:2px dashed #c6c0ae; border-radius:12px; padding:32px 20px; background:#fff;
    transition:border-color .15s, background .15s;
  }
  .drop-zone.dragover{border-color:var(--amber); background:#fdf3e3;}
  .drop-icon{font-size:26px; color:#9aa5bb; margin-bottom:8px;}
  .drop-or{font-size:11px; color:var(--muted); margin:10px 0;}
  .pick-btn{
    background:var(--navy); color:#fff; border:none; border-radius:7px; padding:9px 20px;
    font-size:13px; font-weight:700; cursor:pointer; font-family:'Helvetica Neue',Arial,sans-serif;
  }
  .pick-btn:hover{background:var(--navy2);}
  .pick-btn.secondary{background:var(--amber); color:#241300;}
  .pick-btn.secondary:hover{background:var(--amber2);}
  .last-file-box{
    margin-top:16px; padding:14px; background:#eef2f8; border:1px solid #c6d2e3; border-radius:10px;
    text-align:left;
  }
  .last-file-label{font-size:9.5px; text-transform:uppercase; letter-spacing:.05em; color:var(--muted); font-weight:700; margin-bottom:4px;}
  .last-file-info{font-size:12px; color:var(--ink); margin-bottom:10px;}
  .picker-status{margin-top:16px; font-size:12px; color:var(--ink); line-height:1.6;}
  .picker-status .spinner{
    width:24px; height:24px; border:3px solid #dedad0; border-top-color:var(--amber);
    border-radius:50%; margin:0 auto 10px; animation:spin 0.9s linear infinite;
  }
  @keyframes spin{ to{ transform:rotate(360deg); } }
  .picker-status .err{color:#c1443f; font-weight:600;}


  /* Print / save as PDF of the open Breakout: only the Breakout window prints, landscape, controls hidden, scroll limits off */
  @media print {
    @page { size: landscape; margin: 10mm; }
    body.printing-breakout { background:#fff !important; }
    body.printing-breakout > *:not(#billtoModalOverlay) { display:none !important; }
    body.printing-breakout #billtoModalOverlay { position:static !important; display:block !important; background:none !important; padding:0 !important; }
    body.printing-breakout #billtoModalOverlay .modal-box { position:static !important; width:auto !important; height:auto !important; max-width:none !important; max-height:none !important; box-shadow:none !important; border-radius:0 !important; overflow:visible !important; transform:none !important; }
    body.printing-breakout #billtoModalOverlay .modal-body { overflow:visible !important; max-height:none !important; height:auto !important; }
    body.printing-breakout #billtoModalOverlay .modal-header-actions, body.printing-breakout #billtoModalOverlay .modal-resize-handle, body.printing-breakout #billtoModalOverlay .yoy-chart-toolbar select { display:none !important; }
    body.printing-breakout #billtoModalOverlay .yoy-table-wrap, body.printing-breakout #billtoModalOverlay .yoy-commodity-detail { overflow:visible !important; }
    body.printing-breakout #billtoModalOverlay .yoy-table { font-size:9px; }
    body.printing-breakout #billtoModalOverlay .yoy-table th, body.printing-breakout #billtoModalOverlay .yoy-table td { padding:3px 6px; position:static !important; }
    body.printing-breakout #billtoModalOverlay tr { page-break-inside:avoid; }
    body.printing-breakout * { -webkit-print-color-adjust:exact; print-color-adjust:exact; }
  }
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
  .modal-eyebrow{font-size:9.5px; text-transform:uppercase; letter-spacing:.06em; color:#c8cfdb; margin-bottom:3px; font-family:'Helvetica Neue',Arial,sans-serif;}
  .modal-header h3{margin:0; font-family:'Iowan Old Style',Georgia,serif; font-size:16px; line-height:1.35; max-width:480px;}
  .modal-header-actions{display:flex; align-items:center; gap:8px; flex-wrap:wrap; justify-content:flex-end;}
  .yoy-view-seg{display:flex; border:1px solid #33507a; border-radius:6px; overflow:hidden;}
  .yoy-view-seg button{
    background:var(--navy2); color:#d8dee8; border:none; padding:6px 10px; font-size:11px;
    cursor:pointer; font-family:'Helvetica Neue',Arial,sans-serif; border-right:1px solid #33507a;
  }
  .yoy-view-seg button:last-child{border-right:none;}
  .yoy-view-seg button.active{background:var(--amber); color:#241300; font-weight:700;}
  .modal-close{
    background:none; border:none; color:#f2ede1; font-size:16px; cursor:pointer; line-height:1;
    padding:4px 6px; border-radius:5px;
  }
  .modal-close:hover{background:rgba(255,255,255,.12);}
  .modal-body{padding:16px 20px; overflow-y:auto; font-family:'Helvetica Neue',Arial,sans-serif;}
  .yoy-date-range-label{
    padding:8px 20px; background:#efece2; border-bottom:1px solid var(--line);
    font-family:'Helvetica Neue',Arial,sans-serif; font-size:11px; color:var(--navy); font-weight:600;
  }
  .yoy-chart-toolbar{
    display:flex; align-items:center; gap:8px; flex-wrap:wrap; padding:10px 20px; background:#fff;
    border-bottom:1px solid var(--line); font-family:'Helvetica Neue',Arial,sans-serif; font-size:11.5px; color:var(--navy);
  }
  .yoy-chart-toolbar select{
    background:#fff; border:1px solid var(--line); border-radius:5px; padding:4px 8px; font-size:11.5px;
    font-family:'Helvetica Neue',Arial,sans-serif; color:var(--ink);
  }
  .yoy-chart-container{padding:16px 20px; background:#fff; border-bottom:1px solid var(--line); height:280px;}
  .month-card{border:1px solid var(--line); border-radius:9px; margin-bottom:10px; overflow:hidden;}
  .month-card-header{
    display:flex; justify-content:space-between; align-items:center; padding:9px 14px;
    background:#efece2; font-weight:700; font-size:13px; color:var(--navy);
    font-family:'Iowan Old Style',Georgia,serif;
  }
  .month-card-stats{display:flex; gap:14px; font-size:10.5px; color:var(--muted); font-family:'Helvetica Neue',Arial,sans-serif; font-weight:600;}
  .month-card-stats b{color:var(--ink);}
  .commodity-table{width:100%; border-collapse:collapse; font-size:11px;}
  .commodity-table th{
    text-align:left; padding:5px 14px; font-size:9.5px; text-transform:uppercase; letter-spacing:.04em;
    color:var(--muted); border-bottom:1px solid var(--line); font-weight:700;
  }
  .commodity-table td{padding:5px 14px; border-bottom:1px solid #f0ede4; color:var(--ink);}
  .commodity-table td.num, .commodity-table th.num{text-align:right;}
  .commodity-table tr:last-child td{border-bottom:none;}
  .yoy-table thead th{cursor:pointer; user-select:none; white-space:nowrap;}
  .yoy-table thead th:hover{color:var(--navy); background:#efece2;}
  .yoy-table thead th.yoy-sorted-asc::after{content:" \25b2"; font-size:8px; color:var(--amber2);}
  .yoy-table thead th.yoy-sorted-desc::after{content:" \25bc"; font-size:8px; color:var(--amber2);}
  .modal-empty{color:var(--muted); font-size:12px; text-align:center; padding:30px 10px;}
  td.anomaly-cell{cursor:pointer; position:relative;}
  td.anomaly-cell:hover{outline:2px solid var(--amber2); outline-offset:-2px;}
  .commodity-table tr.current-order td{background:#fff59d; font-weight:700;}
  .anomaly-modal-summary{font-size:12px; color:var(--muted); margin-bottom:12px; line-height:1.5; font-family:'Helvetica Neue',Arial,sans-serif;}
  .anomaly-modal-summary b{color:var(--ink);}
  .yoy-table-wrap{overflow-x:auto;}
  .yoy-table{white-space:nowrap;}
  .yoy-table th, .yoy-table td{padding:5px 10px;}
  .yoy-total-row{font-weight:700; background:#efece2;}
  .yoy-total-row td{border-top:2px solid var(--line); border-bottom:none;}
  .yoy-empty{color:#c6c0ae;}
  .yoy-pos{color:var(--green);}
  .yoy-table td.yoy-pos{color:var(--green);}
  .yoy-neg{color:var(--red);}
  .yoy-table td.yoy-neg{color:var(--red);}
  .yoy-note{font-size:10px; color:var(--muted); margin-top:8px; font-style:italic;}
  .yoy-month-toggle{cursor:pointer;}
  .yoy-month-toggle:hover{background:#f2f0e8;}
  .yoy-caret{display:inline-block; color:var(--amber2); font-size:10px; width:10px;}
  .yoy-detail-row td{padding:0; background:#faf9f5; border-bottom:2px solid var(--line); width:0; min-width:100%;}
  .yoy-commodity-detail{padding:10px 14px 14px 30px; width:0; min-width:100%; box-sizing:border-box; overflow-x:auto;}
  .yoy-subtable-label{
    font-size:9.5px; text-transform:uppercase; letter-spacing:.05em; color:var(--muted);
    font-weight:700; margin:10px 0 4px;
  }
  .yoy-subtable-label:first-child{margin-top:0;}
  .yoy-commodity-yoy-table{font-size:10.5px;}
  .yoy-billto-subheader-row td{
    background:#eef2f8; color:var(--navy); font-weight:700; font-size:10px;
    text-transform:uppercase; letter-spacing:.04em; padding:4px 10px;
  }
  .yoy-commodity-yoy-table th, .yoy-commodity-yoy-table td{padding:4px 10px;}
  .yoy-table th:first-child, .yoy-table td:first-child{
    position:sticky; left:0; z-index:2; background:#fff; box-shadow:2px 0 4px rgba(0,0,0,.06);
  }
  .yoy-table thead th:first-child{background:#efece2; z-index:3;}
  .yoy-table tr.yoy-total-row td:first-child{background:#efece2;}
  .billto-panel.open{display:block;}
  .billto-panel-actions{display:flex; gap:8px; margin-bottom:6px; padding-bottom:6px; border-bottom:1px solid var(--line);}
  .billto-panel-actions button{
    background:none; border:none; color:var(--navy); font-size:10.5px; font-weight:700; cursor:pointer;
    text-decoration:underline; padding:2px 4px;
  }
  .billto-option{display:flex; align-items:center; gap:7px; padding:4px 2px; font-size:11.5px; color:var(--ink); cursor:pointer;}
  .billto-option:hover{background:#f2f0e8; border-radius:4px;}
  .billto-option input{cursor:pointer;}
  .billto-combos{
    display:flex; flex-wrap:wrap; gap:5px; padding:6px 2px 8px;
    border-bottom:1px solid var(--line); margin-bottom:6px;
  }
  .billto-combos-label{
    width:100%; font-size:9.5px; text-transform:uppercase; letter-spacing:.05em; color:var(--muted);
    font-weight:700; margin-bottom:3px;
  }
  .billto-combo-chip{
    background:#eef2f8; border:1px solid #c6d2e3; color:var(--navy); border-radius:12px;
    padding:3px 10px; font-size:10.5px; cursor:pointer; font-family:'Helvetica Neue',Arial,sans-serif;
    white-space:nowrap;
  }
  .billto-combo-chip:hover{background:var(--amber); border-color:var(--amber2); color:#241300;}
  .billto-combo-chip.active{background:var(--navy); border-color:var(--navy); color:#fff;}
  .billto-view-toggle{
    display:flex; gap:0; margin-bottom:8px; border:1px solid var(--line); border-radius:6px; overflow:hidden;
  }
  .billto-view-toggle button{
    flex:1; background:#f2f0e8; border:none; color:var(--navy); padding:6px 8px; font-size:11px;
    cursor:pointer; font-family:'Helvetica Neue',Arial,sans-serif; font-weight:600; border-right:1px solid var(--line);
  }
  .billto-view-toggle button:last-child{border-right:none;}
  .billto-view-toggle button.active{background:var(--navy); color:#fff;}
  .refcity-label{
    font-family:'Helvetica Neue',Arial,sans-serif; font-size:10.5px; font-weight:600; color:#5a6478;
    background:rgba(246,244,238,.85); padding:1px 5px; border-radius:3px; white-space:nowrap;
    border:1px solid #d7d2c4;
  }
</style>
</head>
<body>
<div id="loadingOverlay" class="loading-overlay">
  <div class="picker-box" id="pickerBox">
    <h2>Day / Week / Month Summary</h2>
    <p class="picker-sub" id="loadingSubtext">Loading orders from the database&hellip;</p>
    <div id="pickerStatus" class="picker-status"><div class="spinner"></div></div>
  </div>
</div>
<div id="dailyTrendChartOverlay" class="modal-overlay" style="display:none;">
  <div class="modal-box" style="max-width:760px;">
    <div class="modal-header">
      <div>
        <div class="modal-eyebrow">Daily Report</div>
        <h3>Trend by Day</h3>
      </div>
      <div class="modal-header-actions">
        <div class="seg" id="dailyTrendMetricSeg">
          <button data-trend-metric="all" class="active">All</button>
          <button data-trend-metric="Orders">Orders</button>
          <button data-trend-metric="Weight">Weight</button>
          <button data-trend-metric="BilledMiles">Miles</button>
          <button data-trend-metric="Revenue">Revenue</button>
        </div>
        <select class="month-select" id="dailyTrendBillToSelect" style="margin-left:8px;">
          <option value="all">All Bill To</option>
        </select>
        <button class="modal-close" id="dailyTrendChartClose">&#10005;</button>
      </div>
    </div>
    <div class="modal-body">
      <div style="height:360px;"><canvas id="dailyTrendChartCanvas"></canvas></div>
    </div>
  </div>
</div>
<div id="billtoModalOverlay" class="modal-overlay" style="display:none;">
  <div class="modal-box">
    <div class="modal-header">
      <div>
        <div class="modal-eyebrow">Month-over-month &middot; entire dataset</div>
        <h3 id="billtoModalTitle">Bill To</h3>
      </div>
      <div class="modal-header-actions">
        <div class="seg yoy-view-seg" id="yoyViewSeg">
          <button data-view="full" class="active">Full Year</button>
          <button data-view="ytd">Year to Date</button>
        </div>
        <div class="seg yoy-view-seg" id="yoyGroupBySeg">
          <button data-group="month" class="active">Month</button>
          <button data-group="quarter">Quarter</button>
        </div>
        <button class="reload-btn" id="yoyResetOrderBtn" title="Reset back to original month order">&#8634; Reset Order</button>
        <button class="reload-btn" id="yoyPrintBtn" title="Print, or choose Save as PDF as the printer">&#128424; Print / PDF</button>
        <button class="reload-btn" id="yoyChartToggleBtn" title="View as a line chart">&#128200; Chart</button>
        <div class="billto-filter" id="yoyOriginFilter">
          <button class="billto-btn" id="yoyOriginBtn">Origin: All <span class="caret">▾</span></button>
          <div class="billto-panel" id="yoyOriginPanel">
            <div class="billto-panel-actions">
              <button id="yoyOriginAllBtn">Select all</button>
              <button id="yoyOriginNoneBtn">Clear</button>
            </div>
            <div class="billto-options" id="yoyOriginOptions"></div>
          </div>
        </div>
        <div class="billto-filter" id="yoyColumnFilter">
          <button class="billto-btn" id="yoyColumnBtn">Columns: All <span class="caret">▾</span></button>
          <div class="billto-panel" id="yoyColumnPanel">
            <div class="billto-panel-actions">
              <button id="yoyColumnAllBtn">Select all</button>
              <button id="yoyColumnNoneBtn">Clear</button>
            </div>
            <div class="billto-options" id="yoyColumnOptions"></div>
          </div>
        </div>
        <button class="modal-close" id="billtoModalClose">✕</button>
      </div>
    </div>
    <div class="yoy-date-range-label" id="yoyDateRangeLabel"></div>
    <div class="yoy-chart-toolbar" id="yoyChartToolbar" style="display:none;">
      <span>Chart metric:</span>
      <select id="yoyChartMetricSelect"></select>
      <div class="billto-filter" id="yoyChartBillToFilter">
        <button class="billto-btn" id="yoyChartBillToBtn">Bill To: All <span class="caret">▾</span></button>
        <div class="billto-panel" id="yoyChartBillToPanel">
          <div class="billto-panel-actions">
            <button id="yoyChartBillToAllBtn">Select all</button>
            <button id="yoyChartBillToNoneBtn">Clear</button>
          </div>
          <div class="billto-options" id="yoyChartBillToOptions"></div>
        </div>
      </div>
      <div class="billto-filter" id="yoyChartCommodityFilter">
        <button class="billto-btn" id="yoyChartCommodityBtn">Commodity: All <span class="caret">▾</span></button>
        <div class="billto-panel" id="yoyChartCommodityPanel">
          <div class="billto-panel-actions">
            <button id="yoyChartCommodityAllBtn">Select all</button>
            <button id="yoyChartCommodityNoneBtn">Clear</button>
          </div>
          <div class="billto-options" id="yoyChartCommodityOptions"></div>
        </div>
      </div>
      <div class="billto-filter" id="yoyChartOriginFilter">
        <button class="billto-btn" id="yoyChartOriginBtn">Origin: All <span class="caret">▾</span></button>
        <div class="billto-panel" id="yoyChartOriginPanel">
          <div class="billto-panel-actions">
            <button id="yoyChartOriginAllBtn">Select all</button>
            <button id="yoyChartOriginNoneBtn">Clear</button>
          </div>
          <div class="billto-options" id="yoyChartOriginOptions"></div>
        </div>
      </div>
    </div>
    <div class="yoy-chart-container" id="yoyChartContainer" style="display:none;">
      <canvas id="yoyChartCanvas"></canvas>
    </div>
    <div class="modal-body" id="billtoModalBody"></div>
  </div>
</div>
<div id="anomalyModalOverlay" class="modal-overlay" style="display:none;">
  <div class="modal-box" style="max-width:640px;">
    <div class="modal-header">
      <div>
        <div class="modal-eyebrow">Customer/origin baseline &middot; trailing 60 days</div>
        <h3 id="anomalyModalTitle">Anomaly detail</h3>
      </div>
      <button class="modal-close" id="anomalyModalClose">&#10005;</button>
    </div>
    <div class="modal-body" id="anomalyModalBody"></div>
  </div>
</div>
<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="../">Intranet</a>
    <nav class="breadcrumb"><a href="./">Customer Summary</a> &rsaquo; Day / Week / Month Summary</nav>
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
      var KEY = 'customer-summary-daily-filters-collapsed';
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
      <div class="control-group" id="customerSelectionsGroup">
        <div style="display:flex; align-items:center; justify-content:space-between; width:100%; gap:8px;">
          <span class="control-group-label">Customer Selections</span>
          <button id="resetSelectionsBtn" title="Reset Bill To, Origin, and Commodity back to their original state" style="background:none; border:none; color:var(--amber); font-size:9px; text-transform:uppercase; letter-spacing:.05em; text-decoration:underline; cursor:pointer; font-family:inherit; padding:0;">Reset</button>
        </div>
        <div class="control-group-row">
          <div class="billto-filter" id="billtoFilter">
            <button class="billto-btn" id="billtoBtn">Bill To: All <span class="caret">▾</span></button>
            <div class="billto-panel align-left" id="billtoPanel">
              <div class="billto-view-toggle" id="billtoViewToggle">
                <button class="active" data-view="billto">Bill To</button>
                <button data-view="combo">Combo</button>
              </div>
              <div class="billto-panel-actions">
                <button id="billtoAllBtn">Select all</button>
                <button id="billtoNoneBtn">Clear</button>
              </div>
              <div class="billto-combos" id="billtoCombos"></div>
              <div class="billto-options" id="billtoOptions"></div>
            </div>
          </div>
        </div>
        <div class="control-group-row">
          <div class="billto-filter" id="originFilter">
            <button class="billto-btn" id="originBtn">Origin: All <span class="caret">▾</span></button>
            <div class="billto-panel align-left" id="originPanel">
              <div class="billto-panel-actions">
                <button id="originAllBtn">Select all</button>
                <button id="originNoneBtn">Clear</button>
              </div>
              <div class="billto-options" id="originOptions"></div>
            </div>
          </div>
        </div>
        <div class="control-group-row">
          <div class="billto-filter" id="commodityFilter">
            <button class="billto-btn" id="commodityBtn">Commodity: All <span class="caret">▾</span></button>
            <div class="billto-panel align-left" id="commodityPanel">
              <div class="billto-panel-actions">
                <button id="commodityAllBtn">Select all</button>
                <button id="commodityNoneBtn">Clear</button>
              </div>
              <div class="billto-options" id="commodityOptions"></div>
            </div>
          </div>
        </div>
      </div>
      <div class="control-group" id="dateSelectionsGroup">
        <span class="control-group-label">Date Selections</span>
        <div class="control-group-row">
          <div class="seg" id="yearSeg">
            <button data-year="yesterday" class="active">Yesterday</button>
            <button data-year="thisweek">This Week</button>
            <button data-year="thismonth">This Month</button>
            <button data-year="lastmonth">Last Month</button>
          </div>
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
          <div class="seg" id="distanceUnitSeg" title="Units used for all distance figures throughout the app">
            <button data-unit="mi" class="active">Miles</button>
            <button data-unit="km">Km</button>
          </div>
        </div>
      </div>
      <div class="control-group" id="heatZonesGroup">
        <span class="control-group-label">Weight By</span>
        <div class="control-group-row">
          <div class="seg" id="metricSeg">
            <button data-metric="Orders" class="active">Orders</button>
            <button data-metric="Weight">Weight</button>
            <button data-metric="BilledMiles">Miles</button>
            <button data-metric="Revenue">Revenue</button>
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
      <div class="customer-search" id="customerSearch">
        <input type="text" id="customerSearchInput" class="customer-search-input" placeholder="Search customer&hellip;" autocomplete="off">
        <div class="customer-search-results" id="customerSearchResults"></div>
      </div>
    </div>
  </header>
  <div class="stat-bar" id="statBar"></div>
  <div class="body" id="dailyBody">
    <div style="position:relative; flex:1.4; min-height:0; min-width:0;">
      <div class="tile-warning" id="tileWarning">
        Base map imagery couldn't load in this preview (likely a sandboxed network). Reference city labels and grid lines below still show orientation.
        For full street-level tiles, open the downloaded HTML file directly in your browser.
      </div>
      <div id="map" style="position:absolute; inset:0;"></div>
    </div>
    <div class="side" id="dailySide">
      <div class="table-search">
        <div class="seg" id="dailyExpandCollapseSeg" style="flex-shrink:0;">
          <button data-expand-action="all">+ All</button>
          <button data-expand-action="none">- All</button>
        </div>
        <div class="seg" id="dailyGroupBySeg" style="flex-shrink:0;">
          <button data-group="customer" class="active">Customer</button>
          <button data-group="day">Day</button>
          <button data-group="commodity">Commodity</button>
        </div>
        <div class="seg" id="dailyOrdersGroupSeg" style="flex-shrink:0;">
          <button data-orders-group="commodity" class="active">By Commodity</button>
          <button data-orders-group="flat">List Orders</button>
        </div>
        <div class="seg" id="dailyUngroupDaySeg" style="flex-shrink:0;">
          <button data-ungroup-day="false" class="active">By Day</button>
          <button data-ungroup-day="true">Whole Week</button>
        </div>
        <div class="columns-filter" id="dailyColumnsFilter">
          <button class="columns-btn" id="dailyColumnsBtn">Columns &#9662;</button>
          <div class="columns-panel" id="dailyColumnsPanel">
            <div class="columns-panel-actions">
              <button id="dailyColumnsAllBtn">Select all</button>
              <button id="dailyColumnsNoneBtn">Clear</button>
            </div>
            <div id="dailyColumnsOptions"></div>
          </div>
        </div>
        <div class="seg" id="dailyAnomaliesOnlySeg" style="flex-shrink:0;">
          <button data-anomalies-only="toggle">Anomalies Only</button>
        </div>
        <div class="seg" id="dailyTrendChartOpenSeg" style="flex-shrink:0;">
          <button data-open-trend-chart="1">Trend Chart</button>
        </div>
        <div class="seg" id="dailyExportSeg" style="flex-shrink:0;">
          <button data-export="1">Export to Excel</button>
        </div>
      </div>
      <div class="table-wrap" id="dailyTableWrap"></div>
    </div>
  </div>
</div>

<script>
let DATA_BY_CURRENCY = null;
let currentCurrency = 'all';
let DATA = null; // populated once a file is loaded
const REF_CITIES = [{"name": "Toronto", "lat": 43.6532, "lon": -79.3832}, {"name": "Ottawa", "lat": 45.4215, "lon": -75.6972}, {"name": "Montreal", "lat": 45.5017, "lon": -73.5673}, {"name": "Kingston", "lat": 44.2312, "lon": -76.486}, {"name": "London", "lat": 42.9849, "lon": -81.2453}, {"name": "Windsor", "lat": 42.3149, "lon": -83.0364}, {"name": "Sudbury", "lat": 46.4917, "lon": -80.993}, {"name": "Syracuse, NY", "lat": 43.0481, "lon": -76.1474}, {"name": "Hamilton", "lat": 43.2557, "lon": -79.8711}, {"name": "Barrie", "lat": 44.3894, "lon": -79.6903}];
let CUSTOMERS = null;
let SHIPPERS = null;
let CUST_BILLTO_CODES = {};
let SHIP_BILLTO_CODES = {};
let ORIGINAL_DATA_BY_CURRENCY = null; // full-data snapshot, restored when exiting a custom date range
let ALL_ROWS = null; // normalized row-level data, kept in memory to support arbitrary date-range filtering
let dateRangeActive = false;
let dateRangeStart = null;
let dateRangeEnd = null;

const map = L.map('map', {zoomControl:false}).setView([44.4, -78.5], 6);
L.control.zoom({ position: 'bottomright' }).addTo(map);

const gratLayer = L.layerGroup();
for(let lat = 40; lat <= 50; lat += 1){
  L.polyline([[lat,-90],[lat,-68]], {color:'#c9c3b0', weight:0.6, interactive:false}).addTo(gratLayer);
}
for(let lon = -90; lon <= -68; lon += 2){
  L.polyline([[38,lon],[52,lon]], {color:'#c9c3b0', weight:0.6, interactive:false}).addTo(gratLayer);
}
gratLayer.addTo(map);

const tileProviders = [
  { url: 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', opts:{subdomains:'abc', attribution:'&copy; OpenStreetMap contributors', maxZoom:19} },
  { url: 'https://{s}.basemaps.cartocdn.com/light_all/{z}/{x}/{y}{r}.png', opts:{subdomains:'abcd', attribution:'&copy; OpenStreetMap contributors &copy; CARTO', maxZoom:19} }
];
let providerIdx = 0;
let tileLayer = null;
let tileLoadedOK = false;
let warningShown = false;
function showTileWarning(){ if(warningShown) return; warningShown = true; document.getElementById('tileWarning').style.display = 'block'; }
function tryTileProvider(idx){
  if(tileLayer){ map.removeLayer(tileLayer); }
  const p = tileProviders[idx];
  tileLayer = L.tileLayer(p.url, p.opts);
  tileLayer.on('load', () => { tileLoadedOK = true; });
  tileLayer.on('tileerror', () => {
    if(tileLoadedOK) return;
    if(idx < tileProviders.length - 1){ providerIdx = idx + 1; tryTileProvider(providerIdx); }
    else { showTileWarning(); }
  });
  tileLayer.addTo(map);
}
tryTileProvider(0);
setTimeout(() => { if(!tileLoadedOK) showTileWarning(); }, 4000);

let satelliteLayer = null;
let satelliteRoadsLayer = null;
let satelliteLabelsLayer = null;
function setBasemap(mode){
  if (mode === 'satellite') {
    if (tileLayer) map.removeLayer(tileLayer);
    if (!satelliteLayer) {
      satelliteLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
        attribution: 'Tiles &copy; Esri &mdash; Source: Esri, Maxar, Earthstar Geographics, and the GIS User Community',
        maxZoom: 19,
      });
    }
    if (!satelliteRoadsLayer) {
      // Esri's transportation reference layer - roads and street names - the piece the
      // boundaries/places layer below doesn't cover on its own.
      satelliteRoadsLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Transportation/MapServer/tile/{z}/{y}/{x}', {
        maxZoom: 19,
      });
    }
    if (!satelliteLabelsLayer) {
      // Place labels and administrative boundaries, layered above the roads for a full hybrid
      // look on top of World_Imagery rather than bare aerial photography.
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
    if (tileLayer) tileLayer.addTo(map); else tryTileProvider(providerIdx);
  }
}
document.getElementById('basemapSeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.basemap) return;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  setBasemap(e.target.dataset.basemap);
});

let heatLayer = null;
let customerLayer = L.layerGroup();
let originLayer = L.layerGroup();
let currentMetric = 'Orders';
// Computed from today's date rather than hardcoded (see updateSubtitle()'s
// unreachable-but-still-dynamic "All data (... YTD)" branch below), so
// nothing here needs a year-end code change even if this page's own Date
// Selections row never actually selects a specific year.
const CUR_YEAR = new Date().getUTCFullYear();
const PREV_YEAR = CUR_YEAR - 1;
let currentYear = 'all';
let currentMonth = 'all';
let currentQuarter = 'all'; // 'all' | 'Q1' | 'Q2' | 'Q3' | 'Q4' — mutually exclusive with currentMonth
const QUARTER_MONTHS = {Q1:[1,2,3], Q2:[4,5,6], Q3:[7,8,9], Q4:[10,11,12]};
// Single source of truth for "which months are in scope" — returns null for no month-level
// filter (all months), or an array of 1 (specific month) or 3 (a quarter) month numbers.
// Having exactly one function decide this means every place that reads month/quarter state
// automatically handles both cases the same way, rather than needing separate quarter logic
// duplicated at each call site.
function activeMonthsList(){
  if(currentQuarter !== 'all') return QUARTER_MONTHS[currentQuarter];
  if(currentMonth !== 'all') return [Number(currentMonth)];
  return null;
}
let showCustomers = true;
let showOrigins = true;
// ---- City coordinate / region lookup (derived from the existing analysis) ----
// CITY_LOOKUP: known destination cities with confirmed lat/lon + region assignment
// FALLBACK_COORDS: broader city coordinate table (used if a city isn't a known destination yet)
// ---- City coordinate / region lookup (derived from the existing analysis) ----
// CITY_LOOKUP: known destination cities with confirmed lat/lon + region assignment
// FALLBACK_COORDS: broader city coordinate table (used if a city isn't a known destination yet)
// ---- City coordinate / region lookup (derived from the existing analysis) ----
// CITY_LOOKUP: known destination cities with confirmed lat/lon + region assignment
// FALLBACK_COORDS: broader city coordinate table (used if a city isn't a known destination yet)
// ---- City coordinate / region lookup (derived from the existing analysis) ----
// CITY_LOOKUP: known destination cities with confirmed lat/lon + region assignment
// FALLBACK_COORDS: broader city coordinate table (used if a city isn't a known destination yet)
// ---- City coordinate / region lookup (derived from the existing analysis) ----
// CITY_LOOKUP: known destination cities with confirmed lat/lon + region assignment
// FALLBACK_COORDS: broader city coordinate table (used if a city isn't a known destination yet)
// ---- City coordinate / region lookup (derived from the existing analysis) ----
// CITY_LOOKUP: known destination cities with confirmed lat/lon + region assignment
// FALLBACK_COORDS: broader city coordinate table (used if a city isn't a known destination yet)
// ---- City coordinate / region lookup (derived from the existing analysis) ----
// CITY_LOOKUP: known destination cities with confirmed lat/lon + region assignment
// FALLBACK_COORDS: broader city coordinate table (used if a city isn't a known destination yet)
const CITY_LOOKUP = {"Acton": {"lat": 43.6334, "lon": -80.0326, "region": "Brampton"}, "Ajax": {"lat": 43.8509, "lon": -79.0204, "region": "Markham"}, "Alfred": {"lat": 45.5624, "lon": -74.8783, "region": "Ottawa"}, "Arden": {"lat": 44.8975, "lon": -76.8397, "region": "Kingston"}, "Arthur": {"lat": 43.8339, "lon": -80.5326, "region": "Listowel"}, "Ashton": {"lat": 45.2892, "lon": -76.0919, "region": "Ottawa"}, "Aylmer": {"lat": 42.7742, "lon": -80.9773, "region": "Tillsonburg"}, "Ayr": {"lat": 43.2851, "lon": -80.4293, "region": "Tillsonburg"}, "BRANT": {"lat": 43.1394, "lon": -80.2644, "region": "Brampton"}, "Bancroft": {"lat": 45.0518, "lon": -77.8511, "region": "Petawawa"}, "Barrie": {"lat": 44.3894, "lon": -79.6903, "region": "Hillsdale"}, "Batavia": {"lat": 42.9981, "lon": -78.1875, "region": "Rochester"}, "Bath": {"lat": 44.1834, "lon": -76.7864, "region": "Kingston"}, "Beachburg": {"lat": 45.7325, "lon": -76.8552, "region": "Petawawa"}, "Belleville": {"lat": 44.1628, "lon": -77.3832, "region": "Trenton"}, "Birch Island": {"lat": 45.9866, "lon": -81.6825, "region": "Sudbury"}, "Blainville": {"lat": 45.6697, "lon": -73.8825, "region": "Blainville"}, "Blind River": {"lat": 46.1852, "lon": -82.9586, "region": "Spragge"}, "Bolton": {"lat": 43.8749, "lon": -79.7335, "region": "Brampton"}, "Bowmanville": {"lat": 43.9119, "lon": -78.6892, "region": "Markham"}, "Bracebridge": {"lat": 45.0369, "lon": -79.3086, "region": "Hillsdale"}, "Bradford": {"lat": 44.1173, "lon": -79.5663, "region": "Markham"}, "Brampton": {"lat": 43.7315, "lon": -79.7624, "region": "Brampton"}, "Brantford": {"lat": 43.1394, "lon": -80.2644, "region": "Brampton"}, "Brighton": {"lat": 44.0479, "lon": -77.7622, "region": "Trenton"}, "Brockville": {"lat": 44.5891, "lon": -75.6832, "region": "Kingston"}, "Brussels": {"lat": 43.7233, "lon": -81.2447, "region": "Listowel"}, "Burlington": {"lat": 43.3255, "lon": -79.799, "region": "Brampton"}, "Caledon East": {"lat": 43.8756, "lon": -79.8595, "region": "Brampton"}, "Cambridge": {"lat": 43.3616, "lon": -80.3144, "region": "Tillsonburg"}, "Cannington": {"lat": 44.3437, "lon": -79.0224, "region": "Markham"}, "Carp": {"lat": 45.3505, "lon": -76.0505, "region": "Ottawa"}, "Centralia": {"lat": 43.2814, "lon": -81.5079, "region": "Tillsonburg"}, "Chalk River": {"lat": 46.0176, "lon": -77.4531, "region": "Petawawa"}, "Chatham": {"lat": 42.4048, "lon": -82.191, "region": "Chatham"}, "Chepstow": {"lat": 44.0092, "lon": -81.2231, "region": "Listowel"}, "Clay": {"lat": 43.2001, "lon": -76.2163, "region": "Syracuse"}, "Clinton": {"lat": 43.6167, "lon": -81.5406, "region": "Tillsonburg"}, "Cobourg": {"lat": 43.9598, "lon": -78.1656, "region": "Trenton"}, "Cochrane": {"lat": 49.0648, "lon": -81.0192, "region": "Cochrane"}, "Collingwood": {"lat": 44.4989, "lon": -80.2166, "region": "Hillsdale"}, "Concord": {"lat": 43.8, "lon": -79.5, "region": "Brampton"}, "Contrecoeur": {"lat": 45.8548, "lon": -73.2333, "region": "Blainville"}, "Cooksville": {"lat": 43.5793, "lon": -79.6265, "region": "Brampton"}, "Cornwall": {"lat": 45.0217, "lon": -74.7305, "region": "Ottawa"}, "Crysler": {"lat": 45.1245, "lon": -75.1173, "region": "Ottawa"}, "DESBARATS": {"lat": 46.247, "lon": -83.9376, "region": "Spragge"}, "Downsview": {"lat": 43.735, "lon": -79.4839, "region": "Brampton"}, "Dresden": {"lat": 42.5866, "lon": -82.1793, "region": "Chatham"}, "Dundas": {"lat": 43.2668, "lon": -79.9598, "region": "Brampton"}, "Dunnville": {"lat": 42.9037, "lon": -79.6076, "region": "Brampton"}, "Elizabethtown": {"lat": 44.6167, "lon": -75.75, "region": "Kingston"}, "Embro": {"lat": 43.1667, "lon": -80.9333, "region": "Tillsonburg"}, "Espanola": {"lat": 46.2515, "lon": -81.7601, "region": "Sudbury"}, "Essex": {"lat": 42.1706, "lon": -82.8228, "region": "Chatham"}, "Etobicoke": {"lat": 43.6205, "lon": -79.5132, "region": "Brampton"}, "Forest": {"lat": 43.0997, "lon": -82.0004, "region": "London"}, "Garson": {"lat": 46.5673, "lon": -80.8891, "region": "Sudbury"}, "Gatineau": {"lat": 45.4765, "lon": -75.7013, "region": "Ottawa"}, "Georgetown": {"lat": 43.6497, "lon": -79.917, "region": "Brampton"}, "Gloucester": {"lat": 45.4029, "lon": -75.6202, "region": "Ottawa"}, "Gormley": {"lat": 43.9396, "lon": -79.3899, "region": "Markham"}, "Guelph": {"lat": 43.5448, "lon": -80.2482, "region": "Tillsonburg"}, "HEMLO": {"lat": 48.6667, "lon": -85.9833, "region": "HEMLO"}, "Hagersville": {"lat": 42.9736, "lon": -80.0518, "region": "Brampton"}, "Hamilton": {"lat": 43.2557, "lon": -79.8711, "region": "Brampton"}, "Hammond": {"lat": 45.3167, "lon": -75.15, "region": "Ottawa"}, "Harley": {"lat": 43.05, "lon": -80.35, "region": "Brampton"}, "Hickson": {"lat": 43.2333, "lon": -80.85, "region": "Tillsonburg"}, "Hillsdale": {"lat": 44.5667, "lon": -79.6167, "region": "Hillsdale"}, "Ilderton": {"lat": 43.05, "lon": -81.4167, "region": "London"}, "Kanata": {"lat": 45.3088, "lon": -75.9165, "region": "Ottawa"}, "Kemptville": {"lat": 45.0167, "lon": -75.6333, "region": "Ottawa"}, "Kingston": {"lat": 44.2312, "lon": -76.486, "region": "Kingston"}, "Kitchener": {"lat": 43.4516, "lon": -80.4925, "region": "Tillsonburg"}, "Laval": {"lat": 45.6066, "lon": -73.7124, "region": "Blainville"}, "Leaside": {"lat": 43.7057, "lon": -79.3644, "region": "Brampton"}, "Lindsay": {"lat": 44.3501, "lon": -78.7369, "region": "Markham"}, "Listowel": {"lat": 43.7364, "lon": -80.9497, "region": "Listowel"}, "London": {"lat": 42.9849, "lon": -81.2453, "region": "London"}, "Lucknow": {"lat": 43.9581, "lon": -81.5165, "region": "Listowel"}, "Marcellus": {"lat": 42.9834, "lon": -76.3405, "region": "Syracuse"}, "Markham": {"lat": 43.8561, "lon": -79.337, "region": "Markham"}, "Milton": {"lat": 43.5183, "lon": -79.8774, "region": "Brampton"}, "Mississauga": {"lat": 43.589, "lon": -79.6441, "region": "Brampton"}, "Montreal": {"lat": 45.5017, "lon": -73.5673, "region": "Blainville"}, "Mount Forest": {"lat": 43.9866, "lon": -80.7434, "region": "Listowel"}, "Napanee": {"lat": 44.2504, "lon": -76.9497, "region": "Kingston"}, "Nepean": {"lat": 45.3467, "lon": -75.7484, "region": "Ottawa"}, "Newmarket": {"lat": 44.0592, "lon": -79.4613, "region": "Markham"}, "Niagara Falls": {"lat": 43.0896, "lon": -79.0849, "region": "Brampton"}, "North Bay": {"lat": 46.3091, "lon": -79.4608, "region": "North Bay"}, "North York": {"lat": 43.7615, "lon": -79.4111, "region": "Brampton"}, "Oakville": {"lat": 43.4675, "lon": -79.6877, "region": "Brampton"}, "Ohsweken": {"lat": 43.0656, "lon": -80.1116, "region": "Brampton"}, "Orangeville": {"lat": 43.9192, "lon": -80.0943, "region": "Brampton"}, "Orillia": {"lat": 44.6082, "lon": -79.4197, "region": "Hillsdale"}, "Osgoode": {"lat": 45.1424, "lon": -75.5989, "region": "Ottawa"}, "Oshawa": {"lat": 43.8971, "lon": -78.8658, "region": "Markham"}, "Ottawa": {"lat": 45.4215, "lon": -75.6972, "region": "Ottawa"}, "Ottawa Lake": {"lat": 41.7581, "lon": -83.8794, "region": "Ottawa Lake"}, "PARRY SOUND": {"lat": 45.3407, "lon": -80.0334, "region": "Hillsdale"}, "Paris": {"lat": 43.1974, "lon": -80.3829, "region": "Tillsonburg"}, "Petawawa": {"lat": 45.9016, "lon": -77.2851, "region": "Petawawa"}, "Peterborough": {"lat": 44.3091, "lon": -78.3197, "region": "Trenton"}, "Petrolia": {"lat": 42.8823, "lon": -82.156, "region": "London"}, "Pickering": {"lat": 43.8384, "lon": -79.0868, "region": "Markham"}, "Picton": {"lat": 44.0012, "lon": -77.1358, "region": "Trenton"}, "Port Hope": {"lat": 43.9511, "lon": -78.2936, "region": "Trenton"}, "Port Sydney": {"lat": 45.1667, "lon": -79.2833, "region": "Hillsdale"}, "Prescott": {"lat": 44.7167, "lon": -75.5333, "region": "Kingston"}, "Renfrew": {"lat": 45.4732, "lon": -76.6824, "region": "Petawawa"}, "Richmond Hill": {"lat": 43.8828, "lon": -79.4403, "region": "Markham"}, "Rochester": {"lat": 43.1566, "lon": -77.6088, "region": "Rochester"}, "ST. THOMAS": {"lat": 42.7789, "lon": -81.1815, "region": "Tillsonburg"}, "Saint Constant": {"lat": 45.3667, "lon": -73.5667, "region": "Blainville"}, "Saint Jerome": {"lat": 45.7808, "lon": -74.0037, "region": "Blainville"}, "Saint Marys": {"lat": 43.2589, "lon": -81.144, "region": "Tillsonburg"}, "Sarnia": {"lat": 42.9994, "lon": -82.3089, "region": "London"}, "Scarborough": {"lat": 43.7764, "lon": -79.2318, "region": "Markham"}, "Selkirk": {"lat": 42.8137, "lon": -79.9337, "region": "Brampton"}, "Sherbrooke": {"lat": 45.4042, "lon": -71.8929, "region": "Sherbrooke"}, "Smithville": {"lat": 43.0865, "lon": -79.561, "region": "Brampton"}, "Spragge": {"lat": 46.2334, "lon": -82.6802, "region": "Spragge"}, "St Jacobs": {"lat": 43.5461, "lon": -80.5482, "region": "Tillsonburg"}, "Stittsville": {"lat": 45.2547, "lon": -75.9169, "region": "Ottawa"}, "Stoney Creek": {"lat": 43.2185, "lon": -79.7633, "region": "Brampton"}, "Stouffville": {"lat": 43.9704, "lon": -79.2469, "region": "Markham"}, "Stratford": {"lat": 43.3701, "lon": -80.9821, "region": "Tillsonburg"}, "Strathroy": {"lat": 42.9578, "lon": -81.6231, "region": "London"}, "Sudbury": {"lat": 46.4917, "lon": -80.993, "region": "Sudbury"}, "Syracuse": {"lat": 43.0481, "lon": -76.1474, "region": "Syracuse"}, "TINY": {"lat": 44.7333, "lon": -79.9667, "region": "Hillsdale"}, "Thorold": {"lat": 43.1234, "lon": -79.1994, "region": "Brampton"}, "Tillsonburg": {"lat": 42.8624, "lon": -80.7288, "region": "Tillsonburg"}, "Toronto": {"lat": 43.6532, "lon": -79.3832, "region": "Brampton"}, "Trenton": {"lat": 44.1001, "lon": -77.5762, "region": "Trenton"}, "Uxbridge": {"lat": 44.1121, "lon": -79.1197, "region": "Markham"}, "Vars": {"lat": 45.3167, "lon": -75.2667, "region": "Ottawa"}, "Vaughan": {"lat": 43.8361, "lon": -79.4983, "region": "Brampton"}, "WEST ELGIN": {"lat": 42.6167, "lon": -81.5833, "region": "London"}, "Wallaceburg": {"lat": 42.6042, "lon": -82.3945, "region": "Chatham"}, "Wallenstein": {"lat": 43.6167, "lon": -80.6167, "region": "Tillsonburg"}, "Watertown": {"lat": 43.9748, "lon": -75.9108, "region": "Kingston"}, "Wellesley": {"lat": 43.4834, "lon": -80.7629, "region": "Tillsonburg"}, "West Lorne": {"lat": 42.6083, "lon": -81.5989, "region": "London"}, "Weston": {"lat": 43.7001, "lon": -79.5169, "region": "Brampton"}, "Whitby": {"lat": 43.8975, "lon": -78.9428, "region": "Markham"}, "Windsor": {"lat": 42.3149, "lon": -83.0364, "region": "Chatham"}, "Woodbridge": {"lat": 43.7788, "lon": -79.5986, "region": "Brampton"}, "Woodstock": {"lat": 43.131, "lon": -80.7466, "region": "Tillsonburg"}};
const FALLBACK_COORDS = {"Acton": [43.6334, -80.0326], "Ajax": [43.8509, -79.0204], "Alfred": [45.5624, -74.8783], "Arden": [44.8975, -76.8397], "Arthur": [43.8339, -80.5326], "Ashton": [45.2892, -76.0919], "Aylmer": [42.7742, -80.9773], "Ayr": [43.2851, -80.4293], "BRANT": [43.1394, -80.2644], "Bancroft": [45.0518, -77.8511], "Barrie": [44.3894, -79.6903], "Batavia": [42.9981, -78.1875], "Bath": [44.1834, -76.7864], "Beachburg": [45.7325, -76.8552], "Belleville": [44.1628, -77.3832], "Birch Island": [45.9866, -81.6825], "Blainville": [45.6697, -73.8825], "Blind River": [46.1852, -82.9586], "Bolton": [43.8749, -79.7335], "Bowmanville": [43.9119, -78.6892], "Bracebridge": [45.0369, -79.3086], "Bradford": [44.1173, -79.5663], "Brampton": [43.7315, -79.7624], "Brantford": [43.1394, -80.2644], "Brighton": [44.0479, -77.7622], "Brockville": [44.5891, -75.6832], "Brussels": [43.7233, -81.2447], "Burlington": [43.3255, -79.799], "Caledon East": [43.8756, -79.8595], "Cambridge": [43.3616, -80.3144], "Cannington": [44.3437, -79.0224], "Carp": [45.3505, -76.0505], "Centralia": [43.2814, -81.5079], "Chalk River": [46.0176, -77.4531], "Chatham": [42.4048, -82.191], "Chepstow": [44.0092, -81.2231], "Clay": [43.2001, -76.2163], "Clinton": [43.6167, -81.5406], "Cobourg": [43.9598, -78.1656], "Cochrane": [49.0648, -81.0192], "Collingwood": [44.4989, -80.2166], "Concord": [43.8, -79.5], "Contrecoeur": [45.8548, -73.2333], "Cooksville": [43.5793, -79.6265], "Cornwall": [45.0217, -74.7305], "Crysler": [45.1245, -75.1173], "DESBARATS": [46.247, -83.9376], "Downsview": [43.735, -79.4839], "Dresden": [42.5866, -82.1793], "Dundas": [43.2668, -79.9598], "Dunnville": [42.9037, -79.6076], "Elizabethtown": [44.6167, -75.75], "Embro": [43.1667, -80.9333], "Espanola": [46.2515, -81.7601], "Essex": [42.1706, -82.8228], "Etobicoke": [43.6205, -79.5132], "Forest": [43.0997, -82.0004], "Garson": [46.5673, -80.8891], "Gatineau": [45.4765, -75.7013], "Georgetown": [43.6497, -79.917], "Gloucester": [45.4029, -75.6202], "Gormley": [43.9396, -79.3899], "Guelph": [43.5448, -80.2482], "HEMLO": [48.6667, -85.9833], "Hagersville": [42.9736, -80.0518], "Hamilton": [43.2557, -79.8711], "Hammond": [45.3167, -75.15], "Harley": [43.05, -80.35], "Hickson": [43.2333, -80.85], "Hillsdale": [44.5667, -79.6167], "Ilderton": [43.05, -81.4167], "Kanata": [45.3088, -75.9165], "Kemptville": [45.0167, -75.6333], "Kingston": [44.2312, -76.486], "Kitchener": [43.4516, -80.4925], "Laval": [45.6066, -73.7124], "Leaside": [43.7057, -79.3644], "Lindsay": [44.3501, -78.7369], "Listowel": [43.7364, -80.9497], "London": [42.9849, -81.2453], "Lucknow": [43.9581, -81.5165], "Marcellus": [42.9834, -76.3405], "Markham": [43.8561, -79.337], "Milton": [43.5183, -79.8774], "Mississauga": [43.589, -79.6441], "Montreal": [45.5017, -73.5673], "Mount Forest": [43.9866, -80.7434], "Napanee": [44.2504, -76.9497], "Nepean": [45.3467, -75.7484], "Newmarket": [44.0592, -79.4613], "Niagara Falls": [43.0896, -79.0849], "North Bay": [46.3091, -79.4608], "North York": [43.7615, -79.4111], "Oakville": [43.4675, -79.6877], "Ohsweken": [43.0656, -80.1116], "Orangeville": [43.9192, -80.0943], "Orillia": [44.6082, -79.4197], "Osgoode": [45.1424, -75.5989], "Oshawa": [43.8971, -78.8658], "Ottawa": [45.4215, -75.6972], "Ottawa Lake": [41.7581, -83.8794], "PARRY SOUND": [45.3407, -80.0334], "Paris": [43.1974, -80.3829], "Petawawa": [45.9016, -77.2851], "Peterborough": [44.3091, -78.3197], "Petrolia": [42.8823, -82.156], "Pickering": [43.8384, -79.0868], "Picton": [44.0012, -77.1358], "Port Hope": [43.9511, -78.2936], "Port Sydney": [45.1667, -79.2833], "Prescott": [44.7167, -75.5333], "Renfrew": [45.4732, -76.6824], "Richmond Hill": [43.8828, -79.4403], "Rochester": [43.1566, -77.6088], "ST. THOMAS": [42.7789, -81.1815], "Saint Constant": [45.3667, -73.5667], "Saint Jerome": [45.7808, -74.0037], "Saint Marys": [43.2589, -81.144], "Sarnia": [42.9994, -82.3089], "Scarborough": [43.7764, -79.2318], "Selkirk": [42.8137, -79.9337], "Sherbrooke": [45.4042, -71.8929], "Smithville": [43.0865, -79.561], "Spragge": [46.2334, -82.6802], "St Jacobs": [43.5461, -80.5482], "Stittsville": [45.2547, -75.9169], "Stoney Creek": [43.2185, -79.7633], "Stouffville": [43.9704, -79.2469], "Stratford": [43.3701, -80.9821], "Strathroy": [42.9578, -81.6231], "Sudbury": [46.4917, -80.993], "Syracuse": [43.0481, -76.1474], "TINY": [44.7333, -79.9667], "Thorold": [43.1234, -79.1994], "Tillsonburg": [42.8624, -80.7288], "Toronto": [43.6532, -79.3832], "Trenton": [44.1001, -77.5762], "Uxbridge": [44.1121, -79.1197], "Vars": [45.3167, -75.2667], "Vaughan": [43.8361, -79.4983], "WEST ELGIN": [42.6167, -81.5833], "Wallaceburg": [42.6042, -82.3945], "Wallenstein": [43.6167, -80.6167], "Watertown": [43.9748, -75.9108], "Wellesley": [43.4834, -80.7629], "West Lorne": [42.6083, -81.5989], "Weston": [43.7001, -79.5169], "Whitby": [43.8975, -78.9428], "Windsor": [42.3149, -83.0364], "Woodbridge": [43.7788, -79.5986], "Woodstock": [43.131, -80.7466], "Perth": [44.9008, -76.2497], "SAINT-PIE": [45.5167, -72.8333], "Saint-Pie": [45.5167, -72.8333], "Waterdown": [43.3334, -79.8987], "Huntsville": [45.3237, -79.2144], "Innisfil": [44.3001, -79.5474], "Nanticoke": [42.7975, -80.0637], "Owen Sound": [44.5645, -80.9407], "Marmora": [44.4835, -77.658], "Sainte Catherine": [45.4058, -73.5817]};

function getCityInfo(city) {
  if (CITY_LOOKUP[city]) return CITY_LOOKUP[city];
  if (FALLBACK_COORDS[city]) return { lat: FALLBACK_COORDS[city][0], lon: FALLBACK_COORDS[city][1], region: city };
  return { lat: 44.4, lon: -78.5, region: city };
}

const SHORT_NAMES = {
  'AMRIZE': 'Amrize', 'CRH CANADA GROUP INC': 'CRH', 'LEHIGH CEMENT COMPANY': 'Lehigh',
  "STUBBE'S LOGISTICS": "Stubbe's", 'HUTTON TRANSPORT LIMITED': 'Hutton',
  'IMPERIAL OIL NANTICOKE REFINERY': 'Imperial Oil', 'PIONEER HI-BRED PRODUCTION COMPANY': 'Pioneer Hi-Bred',
  'MILLER CEMENT (A DIVISION OF MILLER PAVING LIMITED)': 'Miller Cement', 'ST MARYS CEMENT': 'St Marys',
  'TOMLINSON READY MIX': 'Tomlinson',
};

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

function excelSerialToDate(serial) {
  // Excel epoch: Dec 30, 1899
  const utcDays = Math.floor(serial - 25569);
  return new Date(utcDays * 86400 * 1000);
}

function normalizeRows(rawRows) {
  return rawRows.map(r => {
    const destCity = String(r['Consignee City'] !== undefined ? r['Consignee City'] : r['Destination City'] || '').trim();
    const originCityRaw = r['Shipper City'] !== undefined ? r['Shipper City'] : r['Origin City'];
    const originCity = originCityRaw ? String(originCityRaw).trim().replace(/[A-Za-z]+/g, w => w[0].toUpperCase() + w.slice(1).toLowerCase()) : '';

    let dateVal = r['Delivery Date Only'];
    let dateObj;
    if (dateVal instanceof Date) dateObj = dateVal;
    else if (typeof dateVal === 'number') dateObj = excelSerialToDate(dateVal);
    else dateObj = new Date(dateVal);

    const month = dateObj.getUTCMonth() + 1;
    // Always derive the year from the parsed Delivery Date rather than trusting the sheet's "Year"
    // column directly — see browser_v19.html for the full explanation of why.
    const year = dateObj.getUTCFullYear();
    const dateStr = dateObj.toISOString().slice(0, 10); // YYYY-MM-DD, for custom date-range filtering

    return {
      BillTo: r['Bill To'],
      BillToID: r['Bill To ID'],
      OrderNumber: r['Order Number'],
      Year: year, Month: month, DateStr: dateStr,
      ConsigneeID: r['Consignee ID'],
      Consignee: r['Consignee'],
      DestCity: destCity,
      OriginCity: originCity,
      ShipperID: r['Shipper ID'],
      Shipper: r['Shipper'],
      ShipperStreet: r['Shipper Street Address'] || '',
      ShipperPostal: r['Shipper Postal'] || '',
      ShipperProvince: r['Shipper Province'] || '',
      Street: r['Consignee Street Address'] || '',
      Postal: r['Consignee Postal'] || '',
      Province: r['Consignee Province'] || '',
      Revenue: Number(r['Line Haul Revenue']) || 0,
      BilledMiles: Number(r['Billed Miles']) || 0,
      Weight: Number(r['Total Weight']) || 0,
      BillWeight: Math.max(Number(r['Total Weight']) || 0, 35), // 35 MT minimum is per order
      Fuel: Number(r['Fuel Surcharge']) || 0, Acc: Number(r['Accessorials']) || 0, TaxOut: Number(r['Total Revenue Tax Out']) || 0, STax: Number(r['Sales Tax']) || 0,
      Currency: r['Currency'] || 'CA$',
      CommodityCode: r['CommodityCode'] || 'UNKNOWN',
      CommodityDescription: r['CommodityDescription'] || 'Unknown',
    };
  });
}

function round2(n) { return Math.round(n * 100) / 100; }

// Generic multi-key aggregator: keyFields = [{name, fn}], sums Orders/Revenue/Weight/Fuel
function aggregateBy(rows, keyFields) {
  const map = new Map();
  rows.forEach(r => {
    const keyParts = keyFields.map(kf => kf.fn(r));
    const key = keyParts.join('|~|');
    if (!map.has(key)) map.set(key, { keyParts, Orders: 0, Revenue: 0, Weight: 0, BillWeight: 0, Fuel: 0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles: 0 });
    const v = map.get(key);
    v.Orders += 1;
    v.Revenue += r.Revenue;
    v.Weight += r.Weight; v.BillWeight += (r.BillWeight||0);
    v.Fuel += r.Fuel; v.Acc += r.Acc; v.TaxOut += r.TaxOut; v.STax += r.STax;
    v.BilledMiles += (r.BilledMiles || 0);
  });
  const out = [];
  map.forEach(v => {
    const rec = { Orders: v.Orders, Revenue: round2(v.Revenue), Weight: round2(v.Weight), BillWeight: round2(v.BillWeight), Fuel: round2(v.Fuel), Acc: round2(v.Acc), TaxOut: round2(v.TaxOut), STax: round2(v.STax), BilledMiles: round2(v.BilledMiles) };
    keyFields.forEach((kf, i) => { rec[kf.name] = v.keyParts[i]; });
    out.push(rec);
  });
  return out;
}

function buildCurrencyBundle(rows) {
  const cityAgg = aggregateBy(rows, [{ name: 'Destination City', fn: r => r.DestCity }]);
  cityAgg.forEach(c => {
    const info = getCityInfo(c['Destination City']);
    c.lat = info.lat; c.lon = info.lon; c.Region = info.region;
  });

  const cityAggYr = aggregateBy(rows, [
    { name: 'Destination City', fn: r => r.DestCity }, { name: 'Year', fn: r => r.Year }
  ]);
  cityAggYr.forEach(c => { const info = getCityInfo(c['Destination City']); c.lat = info.lat; c.lon = info.lon; });

  const cityAggMonth = aggregateBy(rows, [
    { name: 'Destination City', fn: r => r.DestCity }, { name: 'Year', fn: r => r.Year }, { name: 'Month', fn: r => r.Month }
  ]);
  cityAggMonth.forEach(c => { const info = getCityInfo(c['Destination City']); c.lat = info.lat; c.lon = info.lon; });

  // region rollups (derive region per row on the fly)
  const rowsWithRegion = rows.map(r => Object.assign({}, r, { Region: getCityInfo(r.DestCity).region }));
  const regionAgg = aggregateBy(rowsWithRegion, [{ name: 'Region', fn: r => r.Region }]);
  const numCitiesByRegion = new Map();
  rowsWithRegion.forEach(r => {
    if (!numCitiesByRegion.has(r.Region)) numCitiesByRegion.set(r.Region, new Set());
    numCitiesByRegion.get(r.Region).add(r.DestCity);
  });
  regionAgg.forEach(rg => {
    const info = getCityInfo(rg.Region);
    rg.lat = info.lat; rg.lon = info.lon;
    rg.NumCities = numCitiesByRegion.get(rg.Region).size;
  });

  const regionAggYr = aggregateBy(rowsWithRegion, [{ name: 'Region', fn: r => r.Region }, { name: 'Year', fn: r => r.Year }]);
  const regionAggMonth = aggregateBy(rowsWithRegion, [
    { name: 'Region', fn: r => r.Region }, { name: 'Year', fn: r => r.Year }, { name: 'Month', fn: r => r.Month }
  ]);

  const cbtAll = aggregateBy(rows, [
    { name: 'Consignee ID', fn: r => r.ConsigneeID }, { name: 'Bill To', fn: r => r.BillTo }, { name: 'CommodityCode', fn: r => r.CommodityCode },
    { name: 'Shipper ID', fn: r => r.ShipperID }
  ]);
  const cbtYear = aggregateBy(rows, [
    { name: 'Consignee ID', fn: r => r.ConsigneeID }, { name: 'Bill To', fn: r => r.BillTo }, { name: 'CommodityCode', fn: r => r.CommodityCode },
    { name: 'Shipper ID', fn: r => r.ShipperID }, { name: 'Year', fn: r => r.Year }
  ]);
  const cbtMonth = aggregateBy(rows, [
    { name: 'Consignee ID', fn: r => r.ConsigneeID }, { name: 'Bill To', fn: r => r.BillTo }, { name: 'CommodityCode', fn: r => r.CommodityCode },
    { name: 'Shipper ID', fn: r => r.ShipperID }, { name: 'Year', fn: r => r.Year }, { name: 'Month', fn: r => r.Month }
  ]);

  const cityBt = aggregateBy(rows, [
    { name: 'Destination City', fn: r => r.DestCity }, { name: 'Bill To', fn: r => r.BillTo }, { name: 'CommodityCode', fn: r => r.CommodityCode },
    { name: 'Shipper ID', fn: r => r.ShipperID }, { name: 'Year', fn: r => r.Year }, { name: 'Month', fn: r => r.Month }
  ]);

  const sbtAll = aggregateBy(rows, [
    { name: 'Shipper ID', fn: r => r.ShipperID }, { name: 'Bill To', fn: r => r.BillTo }, { name: 'CommodityCode', fn: r => r.CommodityCode }
  ]);
  const sbtYear = aggregateBy(rows, [
    { name: 'Shipper ID', fn: r => r.ShipperID }, { name: 'Bill To', fn: r => r.BillTo }, { name: 'CommodityCode', fn: r => r.CommodityCode }, { name: 'Year', fn: r => r.Year }
  ]);
  const sbtMonth = aggregateBy(rows, [
    { name: 'Shipper ID', fn: r => r.ShipperID }, { name: 'Bill To', fn: r => r.BillTo }, { name: 'CommodityCode', fn: r => r.CommodityCode },
    { name: 'Year', fn: r => r.Year }, { name: 'Month', fn: r => r.Month }
  ]);

  const customersByYear = aggregateBy(rows, [{ name: 'Consignee ID', fn: r => r.ConsigneeID }, { name: 'Year', fn: r => r.Year }]);
  const customersByMonth = aggregateBy(rows, [
    { name: 'Consignee ID', fn: r => r.ConsigneeID }, { name: 'Year', fn: r => r.Year }, { name: 'Month', fn: r => r.Month }
  ]);

  const originAgg = aggregateBy(rows, [{ name: 'Origin City', fn: r => r.OriginCity }]);
  originAgg.forEach(o => {
    const info = getCityInfo(o['Origin City']);
    o.lat = info.lat; o.lon = info.lon;
  });

  const billToSet = new Set(rows.map(r => r.BillTo).filter(Boolean));
  const billToList = Array.from(billToSet).sort();

  // commodity list: most frequent description per code
  const commCount = new Map();
  rows.forEach(r => {
    const key = r.CommodityCode + '|~|' + r.CommodityDescription;
    commCount.set(key, (commCount.get(key) || 0) + 1);
  });
  const bestDescByCode = new Map();
  commCount.forEach((n, key) => {
    const [code, desc] = key.split('|~|');
    if (!bestDescByCode.has(code) || bestDescByCode.get(code).n < n) bestDescByCode.set(code, { desc, n });
  });
  const commodityList = Array.from(bestDescByCode.entries())
    .map(([code, v]) => ({ CommodityCode: code, CommodityDescription: v.desc }))
    .sort((a, b) => a.CommodityCode < b.CommodityCode ? -1 : 1);

  // Bill To combinations (customers ordering under 2+ accounts), superset-counted
  const custBillToSets = new Map();
  rows.forEach(r => {
    if (!custBillToSets.has(r.ConsigneeID)) custBillToSets.set(r.ConsigneeID, new Set());
    custBillToSets.get(r.ConsigneeID).add(r.BillTo);
  });
  const comboCounts = new Map(); // sorted-tuple-key -> count of EXACT match (for discovery of which combos exist)
  custBillToSets.forEach(set => {
    if (set.size > 1) {
      const key = Array.from(set).sort().join('|~|');
      comboCounts.set(key, (comboCounts.get(key) || 0) + 1);
    }
  });
  const billtoCombos = [];
  comboCounts.forEach((_, key) => {
    const combo = key.split('|~|');
    const needed = new Set(combo);
    let sharedCount = 0;
    custBillToSets.forEach(set => {
      let hasAll = true;
      needed.forEach(bt => { if (!set.has(bt)) hasAll = false; });
      if (hasAll) sharedCount++;
    });
    const label = combo.map(bt => SHORT_NAMES[bt] || bt).join(' - ');
    billtoCombos.push({ billtos: combo, label, customer_count: sharedCount });
  });
  billtoCombos.sort((a, b) => b.customer_count - a.customer_count);

  return {
    cities: cityAgg, cities_by_year: cityAggYr, cities_by_month: cityAggMonth,
    regions: regionAgg, regions_by_year: regionAggYr, regions_by_month: regionAggMonth,
    cbt_all: cbtAll, cbt_year: cbtYear, cbt_month: cbtMonth,
    cities_by_billto: cityBt, bill_to_list: billToList, billto_combos: billtoCombos,
    commodity_list: commodityList,
    customers_by_year: customersByYear, customers_by_month: customersByMonth,
    origins: originAgg,
    sbt_all: sbtAll, sbt_year: sbtYear, sbt_month: sbtMonth,
  };
}

function buildCustomers(rows) {
  // One entry per Consignee ID. The stats lookups below (custBillToLookup etc.) are keyed by ID alone, so
  // splitting an ID into several entries for slightly different spellings of its name/address made every
  // one of them report the ID's full order count -- inflating the stat-bar totals. The most common
  // name/address variant becomes the canonical one (same majority vote buildShippers() uses).
  const custMap = new Map();
  rows.forEach(r => {
    const id = (r.ConsigneeID === undefined || r.ConsigneeID === null || r.ConsigneeID === '')
      ? [r.Consignee, r.DestCity, r.Street, r.Postal, r.Province].join('|~|') : String(r.ConsigneeID);
    if (!custMap.has(id)) custMap.set(id, { ConsigneeID: r.ConsigneeID, variants: new Map(), Orders: 0, Revenue: 0, Weight: 0, BillWeight: 0, BilledMiles: 0 });
    const v = custMap.get(id);
    v.Orders += 1; v.Revenue += r.Revenue; v.Weight += r.Weight; v.BillWeight += (r.BillWeight||0); v.BilledMiles += (r.BilledMiles || 0);
    const vk = [r.Consignee, r.DestCity, r.Street, r.Postal, r.Province].join('|~|');
    const e = v.variants.get(vk);
    if (e) e.n += 1; else v.variants.set(vk, { n: 1, Consignee: r.Consignee, City: r.DestCity, Street: r.Street, Postal: r.Postal, Province: r.Province });
  });
  const out = [];
  custMap.forEach(v => {
    let a = null;
    v.variants.forEach(x => { if (!a || x.n > a.n) a = x; });
    const info = getCityInfo(a.City);
    out.push({
      'Consignee ID': v.ConsigneeID, Consignee: a.Consignee, City: a.City, Street: a.Street, Postal: a.Postal, Province: a.Province,
      Orders: v.Orders, Revenue: round2(v.Revenue), Weight: round2(v.Weight), BillWeight: round2(v.BillWeight), BilledMiles: round2(v.BilledMiles),
      GeocodeQuery: buildGeocodeQuery(a.Street, a.City, a.Province, a.Postal),
      fallback_lat: info.lat, fallback_lon: info.lon,
    });
  });
  return out;
}

function buildShippers(rows) {
  const shipMap = new Map(); // ShipperID -> { ShipperID, Shipper, addressCounts, Orders, Revenue, Weight, Fuel, BilledMiles }
  rows.forEach(r => {
    if (!r.ShipperID) return;
    if (!shipMap.has(r.ShipperID)) {
      shipMap.set(r.ShipperID, { ShipperID: r.ShipperID, Shipper: r.Shipper, addressCounts: new Map(), Orders: 0, Revenue: 0, Weight: 0, BillWeight: 0, Fuel: 0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles: 0 });
    }
    const v = shipMap.get(r.ShipperID);
    v.Orders += 1; v.Revenue += r.Revenue; v.Weight += r.Weight; v.BillWeight += (r.BillWeight||0); v.Fuel += r.Fuel; v.Acc += r.Acc; v.TaxOut += r.TaxOut; v.STax += r.STax; v.BilledMiles += (r.BilledMiles || 0);
    // A Shipper ID occasionally has inconsistent address data across its own orders (e.g. a
    // corrected postal code on a handful of later orders). Dedupe by ShipperID alone - not by
    // address too - and track which specific address variant each order used, so the most
    // common ("majority vote") variant can be picked as the shipper's canonical location below.
    // This avoids splitting one real physical origin into two separate map entries just because
    // its address was recorded slightly differently on some orders.
    const addrKey = [r.OriginCity, r.ShipperStreet, r.ShipperPostal, r.ShipperProvince].join('|~|');
    const existing = v.addressCounts.get(addrKey);
    if (existing) existing.count += 1;
    else v.addressCounts.set(addrKey, { count: 1, City: r.OriginCity, Street: r.ShipperStreet, Postal: r.ShipperPostal, Province: r.ShipperProvince });
  });
  const out = [];
  shipMap.forEach(v => {
    let canonical = null;
    v.addressCounts.forEach(a => { if (!canonical || a.count > canonical.count) canonical = a; });
    const info = getCityInfo(canonical.City);
    out.push({
      'Shipper ID': v.ShipperID, Shipper: v.Shipper, City: canonical.City, Street: canonical.Street, Postal: canonical.Postal, Province: canonical.Province,
      Orders: v.Orders, Revenue: round2(v.Revenue), Weight: round2(v.Weight), BillWeight: round2(v.BillWeight), Fuel: round2(v.Fuel), Acc: round2(v.Acc), TaxOut: round2(v.TaxOut), STax: round2(v.STax), BilledMiles: round2(v.BilledMiles),
      GeocodeQuery: buildGeocodeQuery(canonical.Street, canonical.City, canonical.Province, canonical.Postal),
      fallback_lat: info.lat, fallback_lon: info.lon,
    });
  });
  return out;
}

function buildFullBundle(rawRows) {
  const rows = normalizeRows(rawRows);
  const cad = rows.filter(r => r.Currency === 'CA$');
  const usd = rows.filter(r => r.Currency === 'US$');
  const bundle = {
    all: buildCurrencyBundle(rows),
    CAD: buildCurrencyBundle(cad.length ? cad : []),
    USD: buildCurrencyBundle(usd.length ? usd : []),
  };
  const customers = buildCustomers(rows);
  const shippers = buildShippers(rows);

  // Bill To code(s) per (entity, Bill To name) — the same display name can map to more than one code.
  const custBillToCodes = {};
  const shipBillToCodes = {};
  rows.forEach(r => {
    if(r.ConsigneeID && r.BillTo){
      const key = r.ConsigneeID + '|~|' + r.BillTo;
      if(!custBillToCodes[key]) custBillToCodes[key] = new Set();
      if(r.BillToID) custBillToCodes[key].add(r.BillToID);
    }
    if(r.ShipperID && r.BillTo){
      const key = r.ShipperID + '|~|' + r.BillTo;
      if(!shipBillToCodes[key]) shipBillToCodes[key] = new Set();
      if(r.BillToID) shipBillToCodes[key].add(r.BillToID);
    }
  });
  const custBillToCodesOut = {};
  Object.entries(custBillToCodes).forEach(([k,v]) => { custBillToCodesOut[k] = Array.from(v); });
  const shipBillToCodesOut = {};
  Object.entries(shipBillToCodes).forEach(([k,v]) => { shipBillToCodesOut[k] = Array.from(v); });
  const missingCities = Array.from(new Set(rows.map(r => r.DestCity).concat(rows.map(r => r.OriginCity))))
    .filter(c => c && !CITY_LOOKUP[c] && !FALLBACK_COORDS[c]);
  const meta = {
    row_count: rows.length,
    customer_count: customers.length,
    total_revenue: round2(rows.reduce((s, r) => s + r.Revenue, 0)),
    total_weight: round2(rows.reduce((s, r) => s + r.Weight, 0)),
    missing_cities: missingCities,
  };
  return { bundle, customers, shippers, meta, rows, custBillToCodes: custBillToCodesOut, shipBillToCodes: shipBillToCodesOut };
}

// ---------- Data loading: fetch raw rows from the local server, then run the SAME
// buildFullBundle() pipeline used by the browser file-picker version ----------
const loadingOverlay = document.getElementById('loadingOverlay');
const pickerStatus = document.getElementById('pickerStatus');
const loadingSubtext = document.getElementById('loadingSubtext');

function setPickerStatus(html){ pickerStatus.innerHTML = html; }

function launchApp(bundle, customers, shippers, meta, rows, custBillToCodes, shipBillToCodes){
  DATA_BY_CURRENCY = bundle;
  ORIGINAL_DATA_BY_CURRENCY = bundle;
  ALL_ROWS = rows || null;
  CUST_BILLTO_CODES = custBillToCodes || {};
  SHIP_BILLTO_CODES = shipBillToCodes || {};
  dateRangeActive = false; dateRangeStart = null; dateRangeEnd = null;
  CUSTOMERS = customers;
  SHIPPERS = shippers || [];
  DATA = DATA_BY_CURRENCY[currentCurrency];
  loadingOverlay.style.display = 'none';
  startApp();
  console.log('Loaded', meta.row_count, 'orders.');
  if(meta.missing_cities && meta.missing_cities.length){
    console.warn('Cities without a known coordinate (using a rough fallback position):', meta.missing_cities);
  }
}

function updateFileUpdatedLabel(isoString){
  const el = document.getElementById('fileUpdatedLabel');
  if(!el) return;
  if(!isoString){ el.textContent = ''; return; }
  const d = new Date(isoString);
  if(isNaN(d.getTime())){ el.textContent = ''; return; }
  el.textContent = 'File updated: ' + d.toLocaleString(undefined, {
    year:'numeric', month:'short', day:'numeric', hour:'numeric', minute:'2-digit'
  });
}

async function loadFromServer(){
  setPickerStatus('<div class="spinner"></div>Loading orders from the database&hellip;');
  try {
    const res = await fetch('api/rows.php');
    if(!res.ok){
      const metaRes = await fetch('api/meta.php').catch(()=>null);
      const errBody = metaRes ? await metaRes.json().catch(()=>({})) : {};
      throw new Error(errBody.error || 'Could not load data from the server.');
    }
    const rawRows = await res.json();
    if(!Array.isArray(rawRows) || !rawRows.length){ throw new Error('The server returned no data rows.'); }

    setPickerStatus('<div class="spinner"></div>Processing ' + rawRows.length.toLocaleString() + ' rows&hellip;');
    await new Promise(r => setTimeout(r, 30)); // let the status message paint before the heavy work

    const result = buildFullBundle(rawRows);
    launchApp(result.bundle, result.customers, result.shippers, result.meta, result.rows, result.custBillToCodes, result.shipBillToCodes);

    fetch('api/meta.php').then(r => r.json()).then(meta => {
      updateFileUpdatedLabel(meta.file_modified);
    }).catch(() => {});
  } catch(err){
    console.error(err);
    setPickerStatus('<span class="err">Couldn\'t load data.</span><br>' + err.message +
      '<br><br>Check the SQL connection settings (ORDERS_DB_*) and that the OrdersReporting table is reachable, then click Retry.' +
      '<br><br><button class="pick-btn" id="retryLoadBtn">Retry</button>');
    const retryBtn = document.getElementById('retryLoadBtn');
    if(retryBtn) retryBtn.addEventListener('click', loadFromServer);
  }
}

loadFromServer();
// The side panel added alongside the map changes its available width versus the original
// full-width layout - Leaflet caches its container size at init time and won't notice a layout
// change on its own, so without this the overlay pane (customer/origin dots) can silently
// misalign even though the base tiles still look fine.
window.addEventListener('load', () => setTimeout(() => map.invalidateSize(), 50));
window.addEventListener('resize', () => map.invalidateSize());


function startApp(){
let ALL_BILLTOS = DATA.bill_to_list || [];
let selectedBillTos = new Set(ALL_BILLTOS); // default: all selected = no filter
let comboModeActive = false; // true only when the selection came from clicking a combo chip

function isBillToFiltered(){ return selectedBillTos.size < ALL_BILLTOS.length; }

let ALL_COMMODITIES = (DATA.commodity_list || []).map(c => c.CommodityCode);
let selectedCommodities = new Set(ALL_COMMODITIES); // default: all selected = no filter
function isCommodityFiltered(){ return selectedCommodities.size < ALL_COMMODITIES.length; }

// Origin (shipper) filter — narrows both customer stats and which origin dots are shown,
// same as Bill To/Commodity narrow customer stats. Populated from SHIPPERS once available.
let ALL_ORIGINS = [];
let selectedOrigins = new Set();
const ORIGIN_LABELS = {}; // shipperId -> "ID - Name"
function isOriginFiltered(){ return selectedOrigins.size < ALL_ORIGINS.length; }

let cityRegionLookup = {}; // Destination City -> {lat, lon, Region}
function rebuildCityRegionLookup(){
  cityRegionLookup = {};
  DATA.cities.forEach(c => { cityRegionLookup[c['Destination City']] = {lat:c.lat, lon:c.lon, Region:c.Region}; });
}
rebuildCityRegionLookup();

function getFilteredBillToRows(){
  const months = activeMonthsList();
  return (DATA.cities_by_billto || []).filter(r =>
    selectedBillTos.has(r['Bill To']) &&
    (!isCommodityFiltered() || selectedCommodities.has(r.CommodityCode)) &&
    (!isOriginFiltered() || selectedOrigins.has(r['Shipper ID'])) &&
    (currentYear === 'all' || String(r.Year) === currentYear) &&
    (!months || months.includes(Number(r.Month)))
  );
}

const MONTH_NAMES = ['','January','February','March','April','May','June','July','August','September','October','November','December'];

function fmtNum(n){ return Math.round(n).toLocaleString('en-US'); }
function fmtMoney(n){ return '$' + Math.round(n).toLocaleString('en-US'); }
function fmtWeight(n){ return Math.round(n).toLocaleString('en-US'); }
function fmtAvgWeight(n){ return (isFinite(n) ? n : 0).toLocaleString('en-US', {minimumFractionDigits:1, maximumFractionDigits:1}); }

function aggregateByKey(rows, keyField){
  const map = {};
  rows.forEach(r => {
    const k = r[keyField];
    if(!map[k]) map[k] = {Orders:0, Revenue:0, Weight:0, BillWeight:0};
    map[k].Orders += r.Orders;
    map[k].Revenue += r.Revenue;
    map[k].Weight += r.Weight; map[k].BillWeight += (r.BillWeight||0);
  });
  return map;
}

function getCities(){
  let rows;
  if(isBillToFiltered() || isCommodityFiltered() || isOriginFiltered()){
    rows = getFilteredBillToRows();
    const agg = aggregateByKey(rows, 'Destination City');
    return Object.keys(agg).map(city => Object.assign(
      {'Destination City': city, lat: cityRegionLookup[city].lat, lon: cityRegionLookup[city].lon},
      agg[city]
    ));
  }
  if(currentYear === 'all' && !activeMonthsList()) return DATA.cities;
  if(!activeMonthsList()){
    rows = DATA.cities_by_year.filter(d => String(d.Year) === currentYear);
    return rows;
  }
  // month or quarter filter active - use cities_by_month, optionally also filtering by year
  const months = activeMonthsList();
  rows = DATA.cities_by_month.filter(d => months.includes(Number(d.Month)) && (currentYear === 'all' || String(d.Year) === currentYear));
  const agg = aggregateByKey(rows, 'Destination City');
  const lookup = {};
  DATA.cities.forEach(c => lookup[c['Destination City']] = c);
  return Object.keys(agg).map(city => Object.assign({'Destination City': city, lat: lookup[city].lat, lon: lookup[city].lon}, agg[city]));
}
function getRegions(){
  let rows;
  const lookup = {};
  DATA.regions.forEach(r => lookup[r.Region] = r);
  if(isBillToFiltered() || isCommodityFiltered() || isOriginFiltered()){
    rows = getFilteredBillToRows();
    // map each row to its region via cityRegionLookup, then aggregate
    const regionRows = rows.map(r => Object.assign({}, r, {Region: cityRegionLookup[r['Destination City']].Region}));
    const agg = aggregateByKey(regionRows, 'Region');
    return Object.keys(agg).map(region => Object.assign(
      {Region: region, lat: lookup[region].lat, lon: lookup[region].lon, NumCities: lookup[region].NumCities},
      agg[region]
    ));
  }
  if(currentYear === 'all' && !activeMonthsList()) return DATA.regions;
  if(!activeMonthsList()){
    rows = DATA.regions_by_year.filter(d => String(d.Year) === currentYear);
    return rows.map(r => Object.assign({}, r, {lat: lookup[r.Region].lat, lon: lookup[r.Region].lon, NumCities: lookup[r.Region].NumCities}));
  }
  const months = activeMonthsList();
  rows = DATA.regions_by_month.filter(d => months.includes(Number(d.Month)) && (currentYear === 'all' || String(d.Year) === currentYear));
  const agg = aggregateByKey(rows, 'Region');
  return Object.keys(agg).map(region => Object.assign({Region: region, lat: lookup[region].lat, lon: lookup[region].lon, NumCities: lookup[region].NumCities}, agg[region]));
}
// Distance unit toggle — the underlying data is always stored/aggregated in miles (matching the
// source spreadsheet); conversion only happens at display time, so no pipeline changes needed.
let distanceUnit = 'mi'; // 'mi' | 'km'
const MILES_TO_KM = 1.60934;
function convertDistance(miles){ return distanceUnit === 'km' ? (miles || 0) * MILES_TO_KM : (miles || 0); }
function distanceUnitLabel(){ return distanceUnit === 'km' ? 'Kilometers' : 'Miles'; }
function distanceUnitShort(){ return distanceUnit === 'km' ? 'Km' : 'Miles'; }
function distanceUnitShortSingular(){ return distanceUnit === 'km' ? 'Km' : 'Mile'; } // used only in "Rev / Mile" style ratio labels
function fmtDistance(miles){ return fmtNum(convertDistance(miles)); }

function metricLabel(m){ if(m === 'Orders') return 'Orders'; if(m === 'Revenue') return 'Revenue'; if(m === 'BilledMiles') return distanceUnitLabel(); return 'Weight'; }
function fmtMetric(m, v){ if(m === 'Orders') return fmtNum(v); if(m === 'Revenue') return fmtMoney(v); if(m === 'BilledMiles') return fmtDistance(v); return fmtWeight(v); }

function buildHeat(){
  // Heat-zone shading intentionally disabled on the daily map - dot size (driven by currentMetric,
  // see refreshCustomerMarkers/refreshShipperMarkers) still conveys relative volume without it.
  if(heatLayer){ map.removeLayer(heatLayer); heatLayer = null; }
}
function radiusFor(val, maxVal){ const minR = 6, maxR = 34; const t = Math.sqrt(val / maxVal); return minR + t * (maxR - minR); }

// ---------- Customer markers with progressive true-address geocoding ----------
const custMarkers = {}; // keyed by ConsigneeID -> {marker, lat, lon, precise}

// Build lookup: id -> {byYear: {year: stats}, byMonth: {"year-month": stats}}
let custTimeLookup = {};
const ZERO_STATS = {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};

// ---- Bill To breakdown per customer, filtered by the same Metric/Year/Month controls ----
let custBillToLookup = {};
let custAllBillTos = {};

// ---------- Origin (shipper) markers, mirroring the customer filtering system exactly ----------
const shipMarkers = {}; // keyed by Shipper ID -> {marker, lat, lon, precise}
let shipBillToLookup = {};
let shipAllBillTos = {};

function rebuildShipperLookups(){
  shipBillToLookup = {};
  function ensureShip(id){ if(!shipBillToLookup[id]) shipBillToLookup[id] = {all:{}, byYear:{}, byMonth:{}}; return shipBillToLookup[id]; }
  function ensureBtCommodity(scopeObj, bt){ if(!scopeObj[bt]) scopeObj[bt] = {}; return scopeObj[bt]; }
  (DATA.sbt_all || []).forEach(r => {
    const lut = ensureShip(r['Shipper ID']);
    const btMap = ensureBtCommodity(lut.all, r['Bill To']);
    btMap[r.CommodityCode || 'UNKNOWN'] = {Orders:r.Orders, Revenue:r.Revenue, Weight:r.Weight, BillWeight:(r.BillWeight||0), Fuel:r.Fuel, Acc: r.Acc, TaxOut: r.TaxOut, STax: r.STax, BilledMiles:(r.BilledMiles||0)};
  });
  (DATA.sbt_year || []).forEach(r => {
    const lut = ensureShip(r['Shipper ID']);
    if(!lut.byYear[r.Year]) lut.byYear[r.Year] = {};
    const btMap = ensureBtCommodity(lut.byYear[r.Year], r['Bill To']);
    btMap[r.CommodityCode || 'UNKNOWN'] = {Orders:r.Orders, Revenue:r.Revenue, Weight:r.Weight, BillWeight:(r.BillWeight||0), Fuel:r.Fuel, Acc: r.Acc, TaxOut: r.TaxOut, STax: r.STax, BilledMiles:(r.BilledMiles||0)};
  });
  (DATA.sbt_month || []).forEach(r => {
    const lut = ensureShip(r['Shipper ID']);
    const key = r.Year+'-'+r.Month;
    if(!lut.byMonth[key]) lut.byMonth[key] = {};
    const btMap = ensureBtCommodity(lut.byMonth[key], r['Bill To']);
    btMap[r.CommodityCode || 'UNKNOWN'] = {Orders:r.Orders, Revenue:r.Revenue, Weight:r.Weight, BillWeight:(r.BillWeight||0), Fuel:r.Fuel, Acc: r.Acc, TaxOut: r.TaxOut, STax: r.STax, BilledMiles:(r.BilledMiles||0)};
  });

  shipAllBillTos = {};
  (DATA.sbt_all || []).forEach(r => {
    if(!shipAllBillTos[r['Shipper ID']]) shipAllBillTos[r['Shipper ID']] = new Set();
    shipAllBillTos[r['Shipper ID']].add(r['Bill To']);
  });
}

function shipperSharesSelectedBillTos(s){
  if(!comboModeActive || selectedBillTos.size <= 1) return true;
  const shipSet = shipAllBillTos[s['Shipper ID']];
  if(!shipSet) return false;
  for(const bt of selectedBillTos){ if(!shipSet.has(bt)) return false; }
  return true;
}

// 2-level (bt -> commodity -> stats) version of mergeBillToNestedInto, for the shipper's own
// breakdown which doesn't need an origin dimension (it's already scoped to one shipper).
function mergeBillToCommodityInto(agg, source){
  Object.entries(source).forEach(([bt, commMap]) => {
    if(!agg[bt]) agg[bt] = {};
    Object.entries(commMap).forEach(([code, v]) => {
      if(!agg[bt][code]) agg[bt][code] = {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
      agg[bt][code].Orders += v.Orders;
      agg[bt][code].Revenue += v.Revenue;
      agg[bt][code].Weight += v.Weight; agg[bt][code].BillWeight += (v.BillWeight||0);
      agg[bt][code].Fuel += (v.Fuel || 0); agg[bt][code].Acc += (v.Acc || 0); agg[bt][code].TaxOut += (v.TaxOut || 0); agg[bt][code].STax += (v.STax || 0);
      agg[bt][code].BilledMiles += (v.BilledMiles || 0);
    });
  });
}

function getShipperBillToBreakdown(s, ignoreSelectionFilter){
  let raw;
  if (dateRangeActive) {
    // Same fix as getCustomerBillToBreakdown(): custom date ranges (including the quick-pick
    // Yesterday/This Week/This Month buttons) aren't represented in the year/month lookup bundle
    // below, so compute directly from raw rows instead of silently falling back to lut.all.
    const rows = ALL_ROWS.filter(r =>
      r.ShipperID === s['Shipper ID'] &&
      r.DateStr >= dateRangeStart && r.DateStr <= dateRangeEnd &&
      (currentCurrency === 'all' || r.Currency === (currentCurrency === 'CAD' ? 'CA$' : 'US$')) &&
      (!isCommodityFiltered() || selectedCommodities.has(r.CommodityCode))
    );
    raw = {};
    rows.forEach(r => {
      if (!raw[r.BillTo]) raw[r.BillTo] = {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
      raw[r.BillTo].Orders += 1;
      raw[r.BillTo].Revenue += r.Revenue;
      raw[r.BillTo].Weight += r.Weight; raw[r.BillTo].BillWeight += (r.BillWeight||0);
      raw[r.BillTo].Fuel += (r.Fuel || 0); raw[r.BillTo].Acc += (r.Acc || 0); raw[r.BillTo].TaxOut += (r.TaxOut || 0); raw[r.BillTo].STax += (r.STax || 0);
      raw[r.BillTo].BilledMiles += (r.BilledMiles || 0);
    });
  } else {
    const lut = shipBillToLookup[s['Shipper ID']];
    if(!lut) return {};
    let rawNested;
    const months = activeMonthsList();
    if(currentYear === 'all' && !months){
      rawNested = lut.all;
    } else if(!months){
      rawNested = lut.byYear[currentYear] || {};
    } else if(currentYear !== 'all'){
      const agg = {};
      months.forEach(m => {
        const key = currentYear + '-' + m;
        if(lut.byMonth[key]) mergeBillToCommodityInto(agg, lut.byMonth[key]);
      });
      rawNested = agg;
    } else {
      const agg = {};
      Object.keys(lut.byMonth).forEach(k => {
        const m = Number(k.split('-')[1]);
        if(months.includes(m)) mergeBillToCommodityInto(agg, lut.byMonth[k]);
      });
      rawNested = agg;
    }
    raw = {};
    Object.entries(rawNested).forEach(([bt, commMap]) => {
      const flat = {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
      Object.entries(commMap).forEach(([code, v]) => {
        if(isCommodityFiltered() && !selectedCommodities.has(code)) return;
        flat.Orders += v.Orders; flat.Revenue += v.Revenue; flat.Weight += v.Weight; flat.BillWeight += (v.BillWeight||0); flat.Fuel += (v.Fuel||0); flat.Acc += (v.Acc||0); flat.TaxOut += (v.TaxOut||0); flat.STax += (v.STax||0); flat.BilledMiles += (v.BilledMiles||0);
      });
      if(flat.Orders > 0 || flat.Revenue > 0 || flat.Weight > 0) raw[bt] = flat;
    });
  }
  if(ignoreSelectionFilter || !isBillToFiltered()) return raw;
  const filtered = {};
  Object.entries(raw).forEach(([bt, v]) => { if(selectedBillTos.has(bt)) filtered[bt] = v; });
  return filtered;
}

function getShipperStats(s){
  const breakdown = getShipperBillToBreakdown(s);
  const entries = Object.values(breakdown);
  if(!entries.length) return {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
  return entries.reduce((acc, v) => ({
    Orders: acc.Orders + v.Orders, Revenue: acc.Revenue + v.Revenue, Weight: acc.Weight + v.Weight, BillWeight: acc.BillWeight + (v.BillWeight||0), Fuel: acc.Fuel + (v.Fuel||0), Acc: acc.Acc + (v.Acc||0), TaxOut: acc.TaxOut + (v.TaxOut||0), STax: acc.STax + (v.STax||0), BilledMiles: acc.BilledMiles + (v.BilledMiles||0)
  }), {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0});
}

function rebuildCustomerLookups(){
  custTimeLookup = {};
  CUSTOMERS.forEach(c => { custTimeLookup[c['Consignee ID']] = {byYear:{}, byMonth:{}}; });
  (DATA.customers_by_year || []).forEach(r => {
    if(!custTimeLookup[r['Consignee ID']]) return;
    custTimeLookup[r['Consignee ID']].byYear[r.Year] = {Orders:r.Orders, Revenue:r.Revenue, Weight:r.Weight, BillWeight:(r.BillWeight||0), Fuel:r.Fuel, Acc: r.Acc, TaxOut: r.TaxOut, STax: r.STax, BilledMiles:(r.BilledMiles||0)};
  });
  (DATA.customers_by_month || []).forEach(r => {
    if(!custTimeLookup[r['Consignee ID']]) return;
    custTimeLookup[r['Consignee ID']].byMonth[r.Year+'-'+r.Month] = {Orders:r.Orders, Revenue:r.Revenue, Weight:r.Weight, BillWeight:(r.BillWeight||0), Fuel:r.Fuel, Acc: r.Acc, TaxOut: r.TaxOut, STax: r.STax, BilledMiles:(r.BilledMiles||0)};
  });

  // custBillToLookup is nested: bt -> commodity -> shipper -> stats, so we can filter by
  // Commodity and Origin in addition to Bill To before flattening for display.
  custBillToLookup = {};
  function ensureCust(id){ if(!custBillToLookup[id]) custBillToLookup[id] = {all:{}, byYear:{}, byMonth:{}}; return custBillToLookup[id]; }
  function ensureBt(scopeObj, bt){ if(!scopeObj[bt]) scopeObj[bt] = {}; return scopeObj[bt]; }
  function ensureComm(btMap, code){ if(!btMap[code]) btMap[code] = {}; return btMap[code]; }
  (DATA.cbt_all || []).forEach(r => {
    const lut = ensureCust(r['Consignee ID']);
    const btMap = ensureBt(lut.all, r['Bill To']);
    const commMap = ensureComm(btMap, r.CommodityCode || 'UNKNOWN');
    commMap[r['Shipper ID'] || 'UNKNOWN'] = {Orders:r.Orders, Revenue:r.Revenue, Weight:r.Weight, BillWeight:(r.BillWeight||0), Fuel:r.Fuel, Acc: r.Acc, TaxOut: r.TaxOut, STax: r.STax, BilledMiles:(r.BilledMiles||0)};
  });
  (DATA.cbt_year || []).forEach(r => {
    const lut = ensureCust(r['Consignee ID']);
    if(!lut.byYear[r.Year]) lut.byYear[r.Year] = {};
    const btMap = ensureBt(lut.byYear[r.Year], r['Bill To']);
    const commMap = ensureComm(btMap, r.CommodityCode || 'UNKNOWN');
    commMap[r['Shipper ID'] || 'UNKNOWN'] = {Orders:r.Orders, Revenue:r.Revenue, Weight:r.Weight, BillWeight:(r.BillWeight||0), Fuel:r.Fuel, Acc: r.Acc, TaxOut: r.TaxOut, STax: r.STax, BilledMiles:(r.BilledMiles||0)};
  });
  (DATA.cbt_month || []).forEach(r => {
    const lut = ensureCust(r['Consignee ID']);
    const key = r.Year+'-'+r.Month;
    if(!lut.byMonth[key]) lut.byMonth[key] = {};
    const btMap = ensureBt(lut.byMonth[key], r['Bill To']);
    const commMap = ensureComm(btMap, r.CommodityCode || 'UNKNOWN');
    commMap[r['Shipper ID'] || 'UNKNOWN'] = {Orders:r.Orders, Revenue:r.Revenue, Weight:r.Weight, BillWeight:(r.BillWeight||0), Fuel:r.Fuel, Acc: r.Acc, TaxOut: r.TaxOut, STax: r.STax, BilledMiles:(r.BilledMiles||0)};
  });

  custAllBillTos = {};
  (DATA.cbt_all || []).forEach(r => {
    if(!custAllBillTos[r['Consignee ID']]) custAllBillTos[r['Consignee ID']] = new Set();
    custAllBillTos[r['Consignee ID']].add(r['Bill To']);
  });
}
rebuildCustomerLookups();
rebuildShipperLookups();

// Sums a bt -> commodity -> shipper -> stats nested structure into an accumulator of the same
// shape. Shared by getCustomerBillToBreakdown/getShipperBillToBreakdown so quarter (3 months)
// and cross-year month summing use the exact same merge logic, not two copies of it.
function mergeBillToNestedInto(agg, source){
  Object.entries(source).forEach(([bt, commMap]) => {
    if(!agg[bt]) agg[bt] = {};
    Object.entries(commMap).forEach(([code, shipMap]) => {
      if(!agg[bt][code]) agg[bt][code] = {};
      Object.entries(shipMap).forEach(([shipperId, v]) => {
        if(!agg[bt][code][shipperId]) agg[bt][code][shipperId] = {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
        agg[bt][code][shipperId].Orders += v.Orders;
        agg[bt][code][shipperId].Revenue += v.Revenue;
        agg[bt][code][shipperId].Weight += v.Weight; agg[bt][code][shipperId].BillWeight += (v.BillWeight||0);
        agg[bt][code][shipperId].Fuel += (v.Fuel || 0); agg[bt][code][shipperId].Acc += (v.Acc || 0); agg[bt][code][shipperId].TaxOut += (v.TaxOut || 0); agg[bt][code][shipperId].STax += (v.STax || 0);
        agg[bt][code][shipperId].BilledMiles += (v.BilledMiles || 0);
      });
    });
  });
}

function getCustomerBillToBreakdown(c, ignoreSelectionFilter){
  let raw;
  if (dateRangeActive) {
    // Custom date ranges (including the Yesterday/This Week/This Month quick-picks, which all
    // route through applyCustomDateRange too, setting currentYear='all' with no month) aren't
    // represented in the pre-aggregated year/month lookup bundle below - that bundle would
    // otherwise silently fall through to lut.all (the full all-time total for this customer),
    // showing map markers and stats for customers with zero orders in the actual selected range.
    const rows = ALL_ROWS.filter(r =>
      r.ConsigneeID === c['Consignee ID'] &&
      r.DateStr >= dateRangeStart && r.DateStr <= dateRangeEnd &&
      (currentCurrency === 'all' || r.Currency === (currentCurrency === 'CAD' ? 'CA$' : 'US$')) &&
      (!isCommodityFiltered() || selectedCommodities.has(r.CommodityCode)) &&
      (!isOriginFiltered() || selectedOrigins.has(r.ShipperID))
    );
    raw = {};
    rows.forEach(r => {
      if (!raw[r.BillTo]) raw[r.BillTo] = {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
      raw[r.BillTo].Orders += 1;
      raw[r.BillTo].Revenue += r.Revenue;
      raw[r.BillTo].Weight += r.Weight; raw[r.BillTo].BillWeight += (r.BillWeight||0);
      raw[r.BillTo].Fuel += (r.Fuel || 0); raw[r.BillTo].Acc += (r.Acc || 0); raw[r.BillTo].TaxOut += (r.TaxOut || 0); raw[r.BillTo].STax += (r.STax || 0);
      raw[r.BillTo].BilledMiles += (r.BilledMiles || 0);
    });
  } else {
    const lut = custBillToLookup[c['Consignee ID']];
    if(!lut) return {};
    // rawNested: bt -> commodity -> shipper -> stats (year/month/quarter scope resolved first, commodity/shipper kept separate)
    let rawNested;
    const months = activeMonthsList();
    if(currentYear === 'all' && !months){
      rawNested = lut.all;
    } else if(!months){
      rawNested = lut.byYear[currentYear] || {};
    } else if(currentYear !== 'all'){
      // specific year + a specific month or quarter: sum across the active months for that year
      const agg = {};
      months.forEach(m => {
        const key = currentYear + '-' + m;
        if(lut.byMonth[key]) mergeBillToNestedInto(agg, lut.byMonth[key]);
      });
      rawNested = agg;
    } else {
      // month/quarter selected, year = all: sum across years for those months, per Bill To, per commodity, per origin
      const agg = {};
      Object.keys(lut.byMonth).forEach(k => {
        const m = Number(k.split('-')[1]);
        if(months.includes(m)) mergeBillToNestedInto(agg, lut.byMonth[k]);
      });
      rawNested = agg;
    }
    // flatten commodity + origin dimensions: sum only selected commodities/origins (or all, if not filtered) per Bill To
    raw = {};
    Object.entries(rawNested).forEach(([bt, commMap]) => {
      const flat = {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
      Object.entries(commMap).forEach(([code, shipMap]) => {
        if(isCommodityFiltered() && !selectedCommodities.has(code)) return;
        Object.entries(shipMap).forEach(([shipperId, v]) => {
          if(isOriginFiltered() && !selectedOrigins.has(shipperId)) return;
          flat.Orders += v.Orders; flat.Revenue += v.Revenue; flat.Weight += v.Weight; flat.BillWeight += (v.BillWeight||0); flat.Fuel += (v.Fuel||0); flat.Acc += (v.Acc||0); flat.TaxOut += (v.TaxOut||0); flat.STax += (v.STax||0); flat.BilledMiles += (v.BilledMiles||0);
        });
      });
      if(flat.Orders > 0 || flat.Revenue > 0 || flat.Weight > 0) raw[bt] = flat;
    });
  }
  if(ignoreSelectionFilter || !isBillToFiltered()) return raw;
  // apply Bill To selection filter
  const filtered = {};
  Object.entries(raw).forEach(([bt, v]) => { if(selectedBillTos.has(bt)) filtered[bt] = v; });
  return filtered;
}

function getCustomerStats(c){
  const breakdown = getCustomerBillToBreakdown(c);
  const entries = Object.values(breakdown);
  if(!entries.length) return {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
  return entries.reduce((acc, v) => ({
    Orders: acc.Orders + v.Orders, Revenue: acc.Revenue + v.Revenue, Weight: acc.Weight + v.Weight, BillWeight: acc.BillWeight + (v.BillWeight||0), Fuel: acc.Fuel + (v.Fuel || 0), Acc: acc.Acc + (v.Acc || 0), TaxOut: acc.TaxOut + (v.TaxOut || 0), STax: acc.STax + (v.STax || 0), BilledMiles: acc.BilledMiles + (v.BilledMiles || 0)
  }), {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0});
}

function customerPopup(c, precise, stats){
  // isSharedInCombo still drives the "(selected accounts)" suffix on the stats below, even
  // without the clickable By Bill To breakdown that used to sit under them.
  const isSharedInCombo = comboModeActive && selectedBillTos.size > 1 && customerSharesSelectedBillTos(c);
  const suffix = isSharedInCombo ? ' (selected accounts)' : '';
  const addressLine = (c.Street ? c.Street + ', ' : '') + c.City;
  const revPlusFuel = stats.Revenue + (stats.Fuel || 0);
  return `<div class="popup-tag-row"><span class="popup-tag customer">Customer</span><span class="popup-id">${escDaily(c['Consignee ID'])}</span></div>
      <div class="popup-title">${escDaily(c.Consignee)}</div>
      <div class="popup-row"><span>Address</span><b>${escDaily(addressLine)}</b></div>
      <div class="popup-row"><span>Orders${suffix}</span><b>${fmtNum(stats.Orders)}</b></div>
      <div class="popup-row"><span>Weight${suffix}</span><b>${fmtWeight(stats.Weight)}</b></div>
      <div class="popup-row"><span>${distanceUnitLabel()}${suffix}</span><b>${fmtDistance(stats.BilledMiles || 0)}</b></div>
      <div class="popup-row"><span>Revenue${suffix}</span><b>${fmtMoney(stats.Revenue)}</b></div>
      <div class="popup-row"><span>Fuel${suffix}</span><b>${fmtMoney(stats.Fuel || 0)}</b></div>
      <div class="popup-row popup-total-row"><span>Revenue + Fuel</span><b>${fmtMoney(revPlusFuel)}</b></div>
      <div class="popup-row"><span>Accessorials${suffix}</span><b>${fmtMoney(stats.Acc || 0)}</b></div>
      <div class="popup-row"><span>Revenue (tax out)${suffix}</span><b>${fmtMoney(stats.TaxOut || 0)}</b></div>
      <div class="popup-row"><span>Sales tax${suffix}</span><b>${fmtMoney(stats.STax || 0)}</b></div>
      <div class="popup-precision">${precise ? 'Geocoded to true street address' : 'Approximate (city-level) position — geocoding pending or unavailable'}</div>`;
}

// Multiple customers/origins in the same city all start at the exact same city-level fallback
// coordinate (looked up by city name only) until each is individually geocoded to its precise
// street address. Left as-is, they'd render as perfectly stacked, indistinguishable markers —
// this spreads them apart in a small spiral so every location is visible immediately, and each
// one snaps to its true position as soon as geocoding for it succeeds (see updateCustomerPosition
// / updateShipperPosition), which simply overrides this fallback offset entirely.
function jitterFallbackPositions(items, idField, latField, lonField){
  const groups = {};
  items.forEach(item => {
    const key = item[latField] + ',' + item[lonField];
    if(!groups[key]) groups[key] = [];
    groups[key].push(item);
  });
  const positions = {};
  const GOLDEN_ANGLE = 2.399963; // radians (~137.5°) — spaces points evenly as the group grows
  Object.values(groups).forEach(group => {
    group.forEach((item, i) => {
      if(group.length === 1){
        positions[item[idField]] = { lat: item[latField], lon: item[lonField] };
        return;
      }
      const angle = i * GOLDEN_ANGLE;
      const radius = 0.0022 * Math.sqrt(i + 1); // small spiral, stays within the city
      positions[item[idField]] = {
        lat: item[latField] + radius * Math.cos(angle),
        lon: item[lonField] + radius * Math.sin(angle),
      };
    });
  });
  return positions;
}

function updateGeoStatusLabel(){
  const el = document.getElementById('geoStatusLabel');
  if(!el) return;
  const entries = [...Object.values(custMarkers), ...Object.values(shipMarkers)];
  const total = entries.length;
  const precise = entries.filter(e => e.precise).length;
  const approx = total - precise;
  el.textContent = total ? `${precise.toLocaleString()} geocoded, ${approx.toLocaleString()} approximate` : '';
}

function buildCustomersFallback(){
  customerLayer.clearLayers();
  const positions = jitterFallbackPositions(CUSTOMERS, 'Consignee ID', 'fallback_lat', 'fallback_lon');
  CUSTOMERS.forEach(c => {
    const pos = positions[c['Consignee ID']];
    const marker = L.circleMarker([pos.lat, pos.lon], {
      radius: 3, color:'#8a4a1d', weight:1, fillColor:'#e8964a', fillOpacity:0.65
    });
    marker.bindPopup('');
    custMarkers[c['Consignee ID']] = {marker, lat:pos.lat, lon:pos.lon, precise:false};
    customerLayer.addLayer(marker);
  });
  refreshCustomerMarkers();
  updateGeoStatusLabel();
}

// Build each customer's full (all-time) set of Bill To accounts, to determine "shared" customers
// when 2+ Bill To accounts are selected (i.e. customers who order under ALL selected accounts).
// (populated inside rebuildCustomerLookups(), which runs whenever DATA / currency changes)

function customerSharesSelectedBillTos(c){
  // Shared-customer (AND) logic only applies when a combo chip was explicitly clicked.
  // Manual multi-select or "All" always shows the union (any order under any selected account).
  if(!comboModeActive || selectedBillTos.size <= 1) return true;
  const custSet = custAllBillTos[c['Consignee ID']];
  if(!custSet) return false;
  for(const bt of selectedBillTos){ if(!custSet.has(bt)) return false; }
  return true;
}

function refreshCustomerMarkers(){
  const statsById = {};
  let maxVal = 1;
  CUSTOMERS.forEach(c => {
    const stats = getCustomerStats(c);
    statsById[c['Consignee ID']] = stats;
    if(customerSharesSelectedBillTos(c) && stats[currentMetric] > maxVal) maxVal = stats[currentMetric];
  });
  let hiddenCount = 0, shownCount = 0, noEntryCount = 0;
  CUSTOMERS.forEach(c => {
    const entry = custMarkers[c['Consignee ID']];
    if(!entry) { noEntryCount++; return; }
    const stats = statsById[c['Consignee ID']];
    const shared = customerSharesSelectedBillTos(c);
    const hasActivity = shared && stats.Orders > 0;
    if (hasActivity) shownCount++; else hiddenCount++;
    const rad = hasActivity ? (3 + Math.sqrt(stats[currentMetric] / maxVal) * 7) : 2;
    // Uniform destination-dot style, matching the Lane Analysis map exactly - no more color
    // breakout by Bill To count (was green/yellow for single/multi Bill To).
    entry.marker.setRadius(rad);
    entry.marker.setStyle({
      fillColor: '#e8964a',
      color: '#8a4a1d',
      fillOpacity: hasActivity ? (entry.precise ? 0.9 : 0.65) : 0,
      opacity: hasActivity ? 1 : 0,
    });
    entry.marker.setPopupContent(customerPopup(c, entry.precise, stats));
    // Actually add/remove from the layer rather than just toggling opacity to 0 - otherwise a
    // zero-opacity marker still sits in the DOM and can intercept clicks meant for a different,
    // genuinely visible marker at the same city-level fallback position (multiple customers in
    // the same city start out stacked at identical coordinates until each is geocoded).
    if (hasActivity) { if (!customerLayer.hasLayer(entry.marker)) customerLayer.addLayer(entry.marker); }
    else { if (customerLayer.hasLayer(entry.marker)) customerLayer.removeLayer(entry.marker); }
  });
  // Defensive sweep: remove any marker present in the layer that isn't one of the markers we
  // just decided should be visible - covers orphaned/duplicate marker objects from any other
  // code path that might add directly to customerLayer, which the per-customer loop above can
  // never reach since it only walks CUSTOMERS -> custMarkers.
  const shouldBeVisible = new Set();
  CUSTOMERS.forEach(c => {
    const entry = custMarkers[c['Consignee ID']];
    if (entry && statsById[c['Consignee ID']].Orders > 0 && customerSharesSelectedBillTos(c)) shouldBeVisible.add(entry.marker);
  });
  customerLayer.getLayers().forEach(layer => {
    if (!shouldBeVisible.has(layer)) {
      console.log('[refreshCustomerMarkers] removing orphaned marker at', layer.getLatLng ? layer.getLatLng() : '?', '- popup:', layer.getPopup && layer.getPopup() ? layer.getPopup().getContent() : '(none)');
      customerLayer.removeLayer(layer);
    }
  });
  console.log('[refreshCustomerMarkers] total customers:', CUSTOMERS.length, '- shown:', shownCount, '- hidden:', hiddenCount, '- no marker entry:', noEntryCount, '- layer marker count:', customerLayer.getLayers().length);
}

function updateCustomerPosition(id, lat, lon){
  const entry = custMarkers[id];
  if(!entry) return;
  entry.marker.setLatLng([lat, lon]);
  entry.lat = lat; entry.lon = lon; entry.precise = true;
  const c = CUSTOMERS.find(x => x['Consignee ID'] === id);
  if(c){
    const stats = getCustomerStats(c);
    const hasActivity = stats.Orders > 0;
    entry.marker.setPopupContent(customerPopup(c, true, stats));
    entry.marker.setStyle({fillOpacity: hasActivity ? 0.9 : 0, opacity: hasActivity ? 1 : 0});
    if (hasActivity) { if (!customerLayer.hasLayer(entry.marker)) customerLayer.addLayer(entry.marker); }
    else { if (customerLayer.hasLayer(entry.marker)) customerLayer.removeLayer(entry.marker); }
  }
  updateGeoStatusLabel();
}

// ---- Geocoding, backed by the server-side shared cache (/api/geocode-cache, read-only) ----
// The server does all actual geocoding in a single background thread (see server.py); the
// browser only ever reads the shared cache here, applying whatever's already resolved and
// periodically re-checking (see pollForNewGeocodeResults) for anything new.
let geoCache = {}; // query -> {lat, lon}, mirrors the server's cache once fetched

async function fetchGeoCache(){
  try {
    const res = await fetch('api/geocode-cache.php');
    if(res.ok) geoCache = await res.json();
  } catch(e){ console.warn('Could not fetch shared geocode cache:', e); }
}

async function runGeocoding(){
  // This ONLY reads the shared cache and applies whatever's already there — it never
  // triggers a live geocoding lookup itself. All actual geocoding happens server-side in
  // the background warmup thread; the browser just periodically re-checks (see
  // pollForNewGeocodeResults below) to pick up anything new. Progress is shown via
  // #geoStatusLabel in the header only — there used to also be an on-map progress box here,
  // but it could get stuck showing a frozen "X / Y" if even one address never resolved (or
  // once polling gave up after its time limit), which looked like a stalled/broken UI even
  // though everything was actually working fine. The header label doesn't have that failure
  // mode: it's just a live count with no "done" state to get stuck before reaching.
  await fetchGeoCache();

  const queue = [
    ...CUSTOMERS.map(c => ({ query: c.GeocodeQuery, id: c['Consignee ID'], update: updateCustomerPosition })),
    ...(SHIPPERS || []).map(s => ({ query: s.GeocodeQuery, id: s['Shipper ID'], update: updateShipperPosition })),
  ];

  queue.forEach(item => {
    const coords = geoCache[item.query];
    if(coords) item.update(item.id, coords.lat, coords.lon);
  });
}

// The server geocodes everything in the background (see server.py), independently of
// whether any browser tab is even open. This periodically re-checks the shared cache and
// applies anything new, so this tab's view stays live without ever triggering a lookup
// itself — purely a passive, fast, read-only consumer of the cache.
function pollForNewGeocodeResults(){
  const POLL_INTERVAL_MS = 15000;
  const MAX_POLLS = 80; // ~20 minutes total, generous for a large dataset
  let polls = 0;

  async function poll(){
    polls++;
    const allEntries = [...Object.values(custMarkers), ...Object.values(shipMarkers)];
    const stillApprox = allEntries.some(e => !e.precise);
    if(!stillApprox || polls > MAX_POLLS) return; // nothing left to catch up on, or give up quietly

    try {
      const res = await fetch('api/geocode-cache.php');
      if(res.ok){
        const serverCache = await res.json();
        geoCache = serverCache; // keep local mirror in sync
        CUSTOMERS.forEach(c => {
          const entry = custMarkers[c['Consignee ID']];
          const coords = serverCache[c.GeocodeQuery];
          if(entry && !entry.precise && coords) updateCustomerPosition(c['Consignee ID'], coords.lat, coords.lon);
        });
        (SHIPPERS || []).forEach(s => {
          const entry = shipMarkers[s['Shipper ID']];
          const coords = serverCache[s.GeocodeQuery];
          if(entry && !entry.precise && coords) updateShipperPosition(s['Shipper ID'], coords.lat, coords.lon);
        });
      }
    } catch(e){ /* transient error - just try again next interval */ }

    setTimeout(poll, POLL_INTERVAL_MS);
  }

  setTimeout(poll, POLL_INTERVAL_MS);
}

async function refreshGeocodeCache(){
  // No longer wired to a button in the UI (removed to prevent accidental clicks — this
  // clears the cache for the whole team). Still callable from the browser console by an
  // admin who explicitly wants to force a full re-geocode, e.g. window.refreshGeocodeCache().
  const btn = document.getElementById('geoRefreshBtn');
  if(btn){ btn.disabled = true; btn.textContent = '⟳ Refreshing…'; }
  try {
    await fetch('api/geocode-refresh.php', {method:'POST'});
    geoCache = {};
    // Snap every dot back to its city-level fallback position, then re-geocode everything fresh.
    buildCustomersFallback();
    buildOriginsFallback();
    await runGeocoding();
    pollForNewGeocodeResults();
  } finally {
    if(btn){ btn.disabled = false; btn.textContent = '⟳ Refresh Geocode Cache'; }
  }
}
window.refreshGeocodeCache = refreshGeocodeCache; // console-only escape hatch, see comment above

function applyLayerVisibility(){
  if(heatLayer && !map.hasLayer(heatLayer)) map.addLayer(heatLayer);
  if(showCustomers){ if(!map.hasLayer(customerLayer)) map.addLayer(customerLayer); }
  else { if(map.hasLayer(customerLayer)) map.removeLayer(customerLayer); }
  if(showOrigins){ if(!map.hasLayer(originLayer)) map.addLayer(originLayer); }
  else { if(map.hasLayer(originLayer)) map.removeLayer(originLayer); }
}

function shipperPopup(s, precise, stats){
  // isSharedInCombo still drives the "(selected accounts)" suffix on the stats below, even
  // without the clickable By Bill To breakdown that used to sit under them.
  const isSharedInCombo = comboModeActive && selectedBillTos.size > 1 && shipperSharesSelectedBillTos(s);
  const suffix = isSharedInCombo ? ' (selected accounts)' : '';
  const addressLine = (s.Street ? s.Street + ', ' : '') + s.City;
  const revPlusFuel = stats.Revenue + (stats.Fuel || 0);
  return `<div class="popup-tag-row"><span class="popup-tag" style="background:#3f8f5f;color:#eafff0;">Origin</span><span class="popup-id">${escDaily(s['Shipper ID'])}</span></div>
      <div class="popup-title">${escDaily(s.Shipper)}</div>
      <div class="popup-row"><span>Address</span><b>${escDaily(addressLine)}</b></div>
      <div class="popup-row"><span>Orders${suffix}</span><b>${fmtNum(stats.Orders)}</b></div>
      <div class="popup-row"><span>Weight${suffix}</span><b>${fmtWeight(stats.Weight)}</b></div>
      <div class="popup-row"><span>${distanceUnitLabel()}${suffix}</span><b>${fmtDistance(stats.BilledMiles || 0)}</b></div>
      <div class="popup-row"><span>Revenue${suffix}</span><b>${fmtMoney(stats.Revenue)}</b></div>
      <div class="popup-row"><span>Fuel${suffix}</span><b>${fmtMoney(stats.Fuel || 0)}</b></div>
      <div class="popup-row popup-total-row"><span>Revenue + Fuel</span><b>${fmtMoney(revPlusFuel)}</b></div>
      <div class="popup-row"><span>Accessorials${suffix}</span><b>${fmtMoney(stats.Acc || 0)}</b></div>
      <div class="popup-row"><span>Revenue (tax out)${suffix}</span><b>${fmtMoney(stats.TaxOut || 0)}</b></div>
      <div class="popup-row"><span>Sales tax${suffix}</span><b>${fmtMoney(stats.STax || 0)}</b></div>
      <div class="popup-precision">${precise ? 'Geocoded to true street address' : 'Approximate (city-level) position — geocoding pending or unavailable'}</div>`;
}

function buildOriginsFallback(){
  originLayer.clearLayers();
  const shippers = SHIPPERS || [];
  const positions = jitterFallbackPositions(shippers, 'Shipper ID', 'fallback_lat', 'fallback_lon');
  shippers.forEach(s => {
    const pos = positions[s['Shipper ID']];
    const marker = L.circleMarker([pos.lat, pos.lon], {
      radius: 4, color:'#1d4a2c', weight:1.2, fillColor:'#3f8f5f', fillOpacity:0.75
    });
    marker.bindPopup('');
    shipMarkers[s['Shipper ID']] = {marker, lat:pos.lat, lon:pos.lon, precise:false};
    originLayer.addLayer(marker);
  });
  refreshShipperMarkers();
  updateGeoStatusLabel();
}

function refreshShipperMarkers(){
  const shippers = SHIPPERS || [];
  const statsById = {};
  let maxVal = 1;
  shippers.forEach(s => {
    const stats = getShipperStats(s);
    statsById[s['Shipper ID']] = stats;
    if(shipperSharesSelectedBillTos(s) && stats[currentMetric] > maxVal) maxVal = stats[currentMetric];
  });
  let hiddenCount = 0, shownCount = 0;
  shippers.forEach(s => {
    const entry = shipMarkers[s['Shipper ID']];
    if(!entry) return;
    const stats = statsById[s['Shipper ID']];
    const shared = shipperSharesSelectedBillTos(s);
    const originSelected = !isOriginFiltered() || selectedOrigins.has(s['Shipper ID']);
    const hasActivity = shared && originSelected && stats.Orders > 0;
    if (hasActivity) shownCount++; else hiddenCount++;
    const rad = hasActivity ? (4 + Math.sqrt(stats[currentMetric] / maxVal) * 10) : 3;
    // Uniform origin-dot style, matching the Lane Analysis map exactly.
    entry.marker.setRadius(rad);
    entry.marker.setStyle({
      fillColor: '#3f8f5f',
      color: '#1d4a2c',
      fillOpacity: hasActivity ? (entry.precise ? 0.85 : 0.6) : 0,
      opacity: hasActivity ? 1 : 0,
    });
    entry.marker.setPopupContent(shipperPopup(s, entry.precise, stats));
    // See refreshCustomerMarkers() for why this actually adds/removes from the layer instead of
    // just zeroing opacity - a zero-opacity marker can otherwise still intercept clicks meant
    // for a different, genuinely visible marker at the same city-level fallback position.
    if (hasActivity) { if (!originLayer.hasLayer(entry.marker)) originLayer.addLayer(entry.marker); }
    else { if (originLayer.hasLayer(entry.marker)) originLayer.removeLayer(entry.marker); }
  });
  // Defensive sweep: see refreshCustomerMarkers() for why.
  const shouldBeVisibleOrigins = new Set();
  shippers.forEach(s => {
    const entry = shipMarkers[s['Shipper ID']];
    const originSelected = !isOriginFiltered() || selectedOrigins.has(s['Shipper ID']);
    if (entry && statsById[s['Shipper ID']].Orders > 0 && shipperSharesSelectedBillTos(s) && originSelected) shouldBeVisibleOrigins.add(entry.marker);
  });
  originLayer.getLayers().forEach(layer => {
    if (!shouldBeVisibleOrigins.has(layer)) originLayer.removeLayer(layer);
  });
  console.log('[refreshShipperMarkers] total shippers:', shippers.length, '- shown:', shownCount, '- hidden:', hiddenCount, '- layer marker count:', originLayer.getLayers().length);
}

function updateShipperPosition(id, lat, lon){
  const entry = shipMarkers[id];
  if(!entry) return;
  entry.marker.setLatLng([lat, lon]);
  entry.lat = lat; entry.lon = lon; entry.precise = true;
  const s = (SHIPPERS || []).find(x => x['Shipper ID'] === id);
  if(s){
    const stats = getShipperStats(s);
    entry.marker.setPopupContent(shipperPopup(s, true, stats));
    const originSelected = !isOriginFiltered() || selectedOrigins.has(id);
    const hasActivity = originSelected && stats.Orders > 0;
    entry.marker.setStyle({fillOpacity: hasActivity ? 0.85 : 0, opacity: hasActivity ? 1 : 0});
    if (hasActivity) { if (!originLayer.hasLayer(entry.marker)) originLayer.addLayer(entry.marker); }
    else { if (originLayer.hasLayer(entry.marker)) originLayer.removeLayer(entry.marker); }
  }
  updateGeoStatusLabel();
}

function getVisibleCustomersWithStats(){
  const visibleCustomers = CUSTOMERS.filter(c => customerSharesSelectedBillTos(c));
  return visibleCustomers.map(c => ({c, stats: getCustomerStats(c)})).filter(x => x.stats.Orders > 0);
}

function escDaily(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch])); }

function getDailyColumnDefs(){
  const milesLabel = distanceUnitShort();
  const milesSingular = distanceUnitShortSingular();
  return [
    {key:'Orders', label:'Orders', value:s => s.Orders, cell:s => fmtNum(s.Orders)},
    {key:'Weight', label:'Weight', value:s => s.Weight, cell:s => fmtWeight(s.Weight)},
    {key:'AvgWeight', label:'Avg Weight', value:s => (s.Orders > 0 ? s.Weight / s.Orders : 0), cell:s => fmtAvgWeight(s.Orders > 0 ? s.Weight / s.Orders : 0)}, // true weights, no 35 MT floor
    {key:'BilledMiles', label: milesLabel, value:s => s.BilledMiles, cell:s => fmtDistance(s.BilledMiles)},
    {key:'Revenue', label:'Revenue', value:s => s.Revenue, cell:s => fmtMoney(s.Revenue)},
    {key:'Fuel', label:'Fuel', value:s => (s.Fuel || 0), cell:s => fmtMoney(s.Fuel || 0)},
    {key:'Acc', label:'Accessorials', value:s => (s.Acc || 0), cell:s => fmtMoney(s.Acc || 0)},
    {key:'TaxOut', label:'Revenue (Tax Out)', value:s => (s.TaxOut || 0), cell:s => fmtMoney(s.TaxOut || 0)},
    {key:'STax', label:'Sales Tax', value:s => (s.STax || 0), cell:s => fmtMoney(s.STax || 0)},
    {key:'TotalRevenue', label:'Total Revenue', value:s => s.Revenue + (s.Fuel || 0), cell:s => fmtMoney(s.Revenue + (s.Fuel || 0))},
    {key:'RevenuePerDistance', label:'Revenue / ' + milesSingular,
      value:s => { const den = convertDistance(s.BilledMiles); return den > 0 ? s.Revenue / den : 0; },
      cell:s => { const den = convertDistance(s.BilledMiles); return fmtRate(den > 0 ? s.Revenue / den : 0); }},
    {key:'RevenuePerTonne', label:'Revenue / MT',
      value:s => s.Revenue / revWeightDen(s),
      cell:s => fmtRate(s.Revenue / revWeightDen(s))},
    {key:'TotalRevenuePerDistance', label:'Total Revenue / ' + milesSingular,
      value:s => { const den = convertDistance(s.BilledMiles); const num = s.Revenue + (s.Fuel || 0); return den > 0 ? num / den : 0; },
      cell:s => { const den = convertDistance(s.BilledMiles); const num = s.Revenue + (s.Fuel || 0); return fmtRate(den > 0 ? num / den : 0); }},
    {key:'TotalRevenuePerTonne', label:'Total Revenue / MT',
      value:s => { const num = s.Revenue + (s.Fuel || 0); return num / revWeightDen(s); },
      cell:s => { const num = s.Revenue + (s.Fuel || 0); return fmtRate(num / revWeightDen(s)); }},
  ];
}
const DAILY_COMPACT_COLUMN_KEYS = ['Orders', 'Weight', 'BilledMiles', 'Revenue'];
let selectedDailyColumns = new Set(getDailyColumnDefs().map(c => c.key)); // all selected by default; only matters in Table Only mode

let dailySortKey = 'name';
let dailySortDir = 1;
let dailyGroupBy = 'customer';
let currentDailyGroupCount = 0; // top-level group count from the table, folded into the stat bar
let currentDailyGroupLabel = 'Active customers'; // its label changes with dailyGroupBy — see renderDailyTable()

function formatDayLabel(dateStr){
  const d = new Date(dateStr + 'T00:00:00Z');
  if (isNaN(d.getTime())) return dateStr;
  return d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' });
}
function formatShortDateLabel(dateStr){
  // No weekday, just "Sep 1" - used for the compact order-list label.
  const d = new Date(dateStr + 'T00:00:00Z');
  if (isNaN(d.getTime())) return dateStr;
  return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', timeZone: 'UTC' });
}
function formatTrendChartDayLabel(dateStr){
  // Two-line label for Chart.js x-axis ticks: weekday on top, date below - Chart.js renders an
  // array of strings as separate stacked lines rather than one string per tick.
  const d = new Date(dateStr + 'T00:00:00Z');
  if (isNaN(d.getTime())) return [dateStr];
  const weekday = d.toLocaleDateString('en-US', { weekday: 'short', timeZone: 'UTC' });
  const dateOnly = d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', timeZone: 'UTC' });
  return [weekday, dateOnly];
}

// Raw rows matching every currently active filter (Date range, Bill To, Commodity, Origin,
// Currency) - shared base for every table grouping.
function getFilteredRawRows(){
  if (!ALL_ROWS) return [];
  return ALL_ROWS.filter(r =>
    (!dateRangeActive || (r.DateStr >= dateRangeStart && r.DateStr <= dateRangeEnd)) &&
    selectedBillTos.has(r.BillTo) &&
    (!isCommodityFiltered() || selectedCommodities.has(r.CommodityCode)) &&
    (!isOriginFiltered() || selectedOrigins.has(r.ShipperID)) &&
    (currentCurrency === 'all' || r.Currency === (currentCurrency === 'CAD' ? 'CA$' : 'US$'))
  );
}

// Baseline population for order anomaly detection: always the trailing 60 days from today,
// regardless of the currently selected date range (Yesterday/This Week/This Month) - a single
// day or week rarely gives a customer enough orders to compute a meaningful median against.
// Still respects the non-date filters (Bill To, Commodity, Origin, Currency) so the comparison
// population matches what's actually being looked at.
function getRowsForAnomalyBaseline(){
  if (!ALL_ROWS) return [];
  // 60 days, or back to the 1st of last month when that is a day further (e.g. on Jan 31), so Last Month is always complete
  const cutoff = [getDateStrOffset(60), getLastMonthRange().start].sort()[0];
  return ALL_ROWS.filter(r =>
    r.DateStr >= cutoff &&
    selectedBillTos.has(r.BillTo) &&
    (!isCommodityFiltered() || selectedCommodities.has(r.CommodityCode)) &&
    (!isOriginFiltered() || selectedOrigins.has(r.ShipperID)) &&
    (currentCurrency === 'all' || r.Currency === (currentCurrency === 'CAD' ? 'CA$' : 'US$'))
  );
}

// Each named dimension a table row can be grouped by - how to derive its group key and display
// label/sublabel from a raw row, and the column header to use when it's the outermost level.
const DAILY_DIMENSIONS = {
  billto: { key: r => r.BillTo, label: r => r.BillTo + (r.BillToID ? ' (' + r.BillToID + ')' : ''), colLabel: 'Bill To' },
  customer: { key: r => r.ConsigneeID, label: r => r.Consignee + ', ' + (r.DestCity || '') + ' (' + r.ConsigneeID + ')', colLabel: 'Customer' },
  day: { key: r => r.DateStr, label: r => formatDayLabel(r.DateStr), colLabel: 'Day' },
  commodity: { key: r => r.CommodityCode, label: r => (r.CommodityDescription || r.CommodityCode) + ' (' + r.CommodityCode + ')', colLabel: 'Commodity' },
  orders: { key: r => r.OrderNumber, label: r => (r.OrderNumber || '\u2014') + ' (' + (r.OriginCity || '') + ') - ' + formatShortDateLabel(r.DateStr), colLabel: 'Order #' },
};

// The nested grouping order for each Table Grouping mode - selecting Customer groups by Bill To
// first, then Customer, then Day; Day groups by Day, then Bill To, then Customer, then
// Commodity; Commodity groups by Commodity, then Day, then Bill To, then Customer.
const DAILY_GROUP_HIERARCHIES = {
  customer: ['billto', 'day', 'customer', 'commodity'],
  day: ['day', 'billto', 'customer', 'commodity'],
  commodity: ['commodity', 'day', 'billto', 'customer'],
};

// Customer mode only: one extra "orders" leaf beneath the existing hierarchy, listing individual
// orders rather than aggregated commodity totals. The toggle controls whether Commodity still
// sits between Customer and the order list, or is skipped entirely for a flat order list.
let dailyOrdersGroupByCommodity = true;
let dailyUngroupByDay = false; // when true and "This Week" is selected, collapses the Day dimension out of whichever hierarchy is active
function getDailyHierarchy(mode){
  let dims;
  if (mode === 'customer') {
    dims = dailyOrdersGroupByCommodity
      ? ['billto', 'day', 'customer', 'commodity', 'orders']
      : ['billto', 'day', 'customer', 'orders'];
  } else if (mode === 'day') {
    dims = dailyOrdersGroupByCommodity
      ? ['day', 'billto', 'customer', 'commodity', 'orders']
      : ['day', 'billto', 'customer', 'orders'];
  } else if (mode === 'commodity') {
    // Commodity is already the top-level grouping here, so there's no separate commodity level
    // left below Customer to toggle - the order list always follows directly after Customer.
    dims = ['commodity', 'day', 'billto', 'customer', 'orders'];
  } else {
    dims = DAILY_GROUP_HIERARCHIES[mode];
  }
  if (dailyUngroupByDay && ['thisweek', 'thismonth', 'lastmonth'].includes(currentDatePreset)) {
    dims = dims.filter(d => d !== 'day');
  }
  return dims;
}

function aggregateRowsStats(rows){
  const s = {Orders: 0, Revenue: 0, Weight: 0, BillWeight: 0, BilledMiles: 0, Fuel: 0, Acc: 0, TaxOut: 0, STax: 0};
  rows.forEach(r => {
    s.Orders += 1;
    s.Revenue += (r.Revenue || 0);
    s.Weight += (r.Weight || 0);
    s.BillWeight += (r.BillWeight || 0);
    s.BilledMiles += (r.BilledMiles || 0);
    s.Fuel += (r.Fuel || 0); s.Acc += (r.Acc || 0); s.TaxOut += (r.TaxOut || 0); s.STax += (r.STax || 0);
  });
  return s;
}

function groupRowsByDimension(rows, dimName){
  const dim = DAILY_DIMENSIONS[dimName];
  const groups = new Map();
  rows.forEach(r => {
    const k = dim.key(r);
    if (!groups.has(k)) groups.set(k, { key: k, label: dim.label(r), sublabel: dim.sublabel ? dim.sublabel(r) : '', rows: [] });
    groups.get(k).rows.push(r);
  });
  return [...groups.values()];
}

let expandedPaths = new Set(); // e.g. "billto:AMRIZE" or "billto:AMRIZE|customer:C123" - which nested groups are currently open

function median(values){
  const sorted = [...values].sort((a, b) => a - b);
  const n = sorted.length;
  const mid = Math.floor(n / 2);
  return n % 2 !== 0 ? sorted[mid] : (sorted[mid - 1] + sorted[mid]) / 2;
}

// For each (Customer, Origin) pair with 2+ orders in the trailing 60-day baseline window, flags
// orders whose Miles or Revenue/MT deviates by more than 2% from that pair's median for the
// metric. Grouping by origin as well as customer matters because miles naturally vary a lot
// depending on which origin is shipping to a given customer - comparing across origins would flag
// perfectly normal long-haul orders just because they differ from that customer's typical
// short-haul lane. Returns a Map of OrderNumber -> {miles: bool, revPerMt: bool}. Comparison is
// customer+origin-wide (across the whole baseline window), not scoped to whatever Day/Commodity
// branch the order happens to render under.
function computeDailyOrderAnomalies(rows){
  const byOrder = new Map();
  rows.forEach(r => {
    if (!byOrder.has(r.OrderNumber)) byOrder.set(r.OrderNumber, []);
    byOrder.get(r.OrderNumber).push(r);
  });
  const byCustomerOrigin = new Map(); // "ConsigneeID|ShipperID" -> [{orderNumber, miles, revPerMt}]
  byOrder.forEach((orderRows, orderNumber) => {
    const stats = aggregateRowsStats(orderRows);
    const custId = orderRows[0].ConsigneeID;
    const shipperId = orderRows[0].ShipperID;
    const key = custId + '|' + shipperId;
    if (!byCustomerOrigin.has(key)) byCustomerOrigin.set(key, []);
    byCustomerOrigin.get(key).push({
      orderNumber,
      miles: stats.BilledMiles,
      revPerMt: stats.Revenue / Math.max(stats.Weight, 35),
    });
  });
  const flagged = new Map();
  byCustomerOrigin.forEach(orders => {
    if (orders.length < 2) return; // no baseline to compare against
    const milesMedian = median(orders.map(o => o.miles));
    const revMedian = median(orders.map(o => o.revPerMt));
    orders.forEach(o => {
      const milesFlag = milesMedian > 0 && Math.abs(o.miles - milesMedian) / milesMedian > 0.02;
      const revFlag = revMedian > 0 && Math.abs(o.revPerMt - revMedian) / revMedian > 0.02;
      if (milesFlag || revFlag) {
        flagged.set(o.orderNumber, {
          miles: milesFlag, revPerMt: revFlag,
          milesValue: o.miles, milesMedian,
          revPerMtValue: o.revPerMt, revPerMtMedian: revMedian,
          // The full customer/origin baseline population (every order that went into computing
          // the medians above, this one included), so the popout can show exactly what was
          // compared against rather than just the two numbers.
          baseline: orders,
        });
      }
    });
  });
  return flagged;
}
let dailyOrderAnomalies = new Map(); // set fresh each render by renderDailyTable()
let dailyAnomaliesOnly = false; // when true, prunes the table down to only branches containing a flagged order

function collectAllDailyPaths(rows, dimensions, levelIdx, pathPrefix, pathsOut){
  const isLeafLevel = levelIdx === dimensions.length - 1;
  if (isLeafLevel) return;
  const dimName = dimensions[levelIdx];
  const groups = groupRowsByDimension(rows, dimName);
  groups.forEach(g => {
    const path = (pathPrefix ? pathPrefix + '|' : '') + dimName + ':' + g.key;
    pathsOut.add(path);
    collectAllDailyPaths(g.rows, dimensions, levelIdx + 1, path, pathsOut);
  });
}

// Recursively builds the <tr> HTML for one level of the current grouping hierarchy. Only
// descends into a group's children when that group's path is in expandedPaths, so the table
// never computes more than what's actually visible on screen.
let dailyExportState = null; // {dimensions, rows, cols} snapshot from the most recent renderDailyTable(), used by the Export to Excel button

// Data-only counterpart to renderGroupLevel() - same grouping/sort logic, but collects plain row
// objects instead of HTML, and only recurses into branches that are currently expanded (so the
// export matches exactly what's visible on screen, not the full underlying dataset).
function collectVisibleRowsForExport(rows, dimensions, levelIdx, pathPrefix, cols, indentLevel, outRows){
  const dimName = dimensions[levelIdx];
  const isLeafLevel = levelIdx === dimensions.length - 1;
  const groups = groupRowsByDimension(rows, dimName);
  groups.forEach(g => { g.stats = aggregateRowsStats(g.rows); });
  groups.sort((a, b) => {
    if (dimName === 'day' && dailySortKey === 'name') {
      return (a.key < b.key ? -1 : a.key > b.key ? 1 : 0) * dailySortDir;
    }
    if (dimName === 'orders' && dailySortKey === 'name') {
      const aCity = (a.rows[0] && a.rows[0].OriginCity) || '';
      const bCity = (b.rows[0] && b.rows[0].OriginCity) || '';
      const cityCmp = aCity.localeCompare(bCity);
      if (cityCmp !== 0) return cityCmp * dailySortDir;
      return ((Number(a.key) || 0) - (Number(b.key) || 0)) * dailySortDir;
    }
    const colDef = dailySortKey === 'name' ? null : getDailyColumnDefs().find(c => c.key === dailySortKey);
    const av = dailySortKey === 'name' ? a.label : (colDef ? colDef.value(a.stats) : 0);
    const bv = dailySortKey === 'name' ? b.label : (colDef ? colDef.value(b.stats) : 0);
    if (typeof av === 'string' || typeof bv === 'string') return String(av || '').localeCompare(String(bv || '')) * dailySortDir;
    return ((av || 0) - (bv || 0)) * dailySortDir;
  });
  groups.forEach(g => {
    const path = (pathPrefix ? pathPrefix + '|' : '') + dimName + ':' + g.key;
    const isExpanded = expandedPaths.has(path);
    const rowObj = { Level: indentLevel, Type: DAILY_DIMENSIONS[dimName].colLabel, Group: g.label };
    // Raw numeric values rather than formatted strings ($, commas, etc.) so Excel treats these as
    // real numbers - sortable/summable/chartable there, rather than plain text.
    cols.forEach(col => { rowObj[col.label] = col.value(g.stats); });
    outRows.push(rowObj);
    if (!isLeafLevel && isExpanded) {
      collectVisibleRowsForExport(g.rows, dimensions, levelIdx + 1, path, cols, indentLevel + 1, outRows);
    }
  });
}

function exportDailyTableToExcel(){
  if (!dailyExportState || !dailyExportState.rows.length) { alert('Nothing to export - the table is empty.'); return; }
  const { dimensions, rows, cols } = dailyExportState;
  const outRows = [];
  collectVisibleRowsForExport(rows, dimensions, 0, '', cols, 0, outRows);
  const ws = XLSX.utils.json_to_sheet(outRows);
  const wb = XLSX.utils.book_new();
  XLSX.utils.book_append_sheet(wb, ws, 'Breakdown');
  const today = new Date().toISOString().slice(0, 10);
  XLSX.writeFile(wb, `daily-breakdown-${today}.xlsx`);
}
document.getElementById('dailyExportSeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.export) return;
  exportDailyTableToExcel();
});

function renderGroupLevel(rows, dimensions, levelIdx, pathPrefix, cols, indentPx){
  const dimName = dimensions[levelIdx];
  const isLeafLevel = levelIdx === dimensions.length - 1;
  const groups = groupRowsByDimension(rows, dimName);
  groups.forEach(g => { g.stats = aggregateRowsStats(g.rows); });
  // Every level sorts by whatever column the user last clicked (dailySortKey), Name included -
  // Bill To/Customer just default to Name (set when the grouping mode is chosen below), rather
  // than always forcing alphabetical regardless of what's clicked.
  groups.sort((a, b) => {
    if (dimName === 'day' && dailySortKey === 'name') {
      // Day groups default-sort chronologically by the underlying date, not alphabetically by
      // the formatted "Wed, Aug 19" label (which would scramble the order: Fri/Mon/Sat/Sun/...).
      return (a.key < b.key ? -1 : a.key > b.key ? 1 : 0) * dailySortDir;
    }
    if (dimName === 'orders' && dailySortKey === 'name') {
      // Orders default-sort by source location (origin city) first, then numerically by order
      // number within each location - not alphabetically by the combined label.
      const aCity = (a.rows[0] && a.rows[0].OriginCity) || '';
      const bCity = (b.rows[0] && b.rows[0].OriginCity) || '';
      const cityCmp = aCity.localeCompare(bCity);
      if (cityCmp !== 0) return cityCmp * dailySortDir;
      return ((Number(a.key) || 0) - (Number(b.key) || 0)) * dailySortDir;
    }
    const colDef = dailySortKey === 'name' ? null : getDailyColumnDefs().find(c => c.key === dailySortKey);
    const av = dailySortKey === 'name' ? a.label : (colDef ? colDef.value(a.stats) : 0);
    const bv = dailySortKey === 'name' ? b.label : (colDef ? colDef.value(b.stats) : 0);
    if (typeof av === 'string' || typeof bv === 'string') return String(av || '').localeCompare(String(bv || '')) * dailySortDir;
    return ((av || 0) - (bv || 0)) * dailySortDir;
  });

  let html = '';
  groups.forEach(g => {
    const path = (pathPrefix ? pathPrefix + '|' : '') + dimName + ':' + g.key;
    const isExpanded = expandedPaths.has(path);
    const shaded = indentPx > 0 ? ' style="background:#faf8f2;"' : '';
    const isCustomerRow = dimName === 'customer';
    html += `<tr class="daily-group-row"${shaded}${isCustomerRow ? ` data-consignee-id="${escDaily(g.key)}"` : ''}><td style="padding-left:${indentPx}px;">`;
    if (!isLeafLevel) {
      html += `<span class="daily-caret" data-path="${escDaily(path)}" style="display:inline-block;width:14px;cursor:pointer;color:var(--muted);user-select:none;">${isExpanded ? '\u25be' : '\u25b8'}</span>`;
    } else {
      html += `<span style="display:inline-block;width:14px;"></span>`;
    }
    const anomalyMarker = (dailyAnomaliesOnly && dimName !== 'orders')
      ? ' <span title="This branch contains at least one flagged order" style="color:#c9a800;">&#9888;</span>'
      : '';
    html += `<div class="dest-name" style="display:inline-block;">${escDaily(g.label)}${anomalyMarker}</div>`;
    if (g.sublabel) html += `<div class="dest-city" style="margin-left:14px;">${escDaily(g.sublabel)}</div>`;
    html += `</td>`;
    cols.forEach(col => {
      let cellAttrs = '';
      if (dimName === 'orders' && (col.key === 'BilledMiles' || col.key === 'RevenuePerTonne')) {
        const anomaly = dailyOrderAnomalies.get(g.key);
        const isFlagged = anomaly && ((col.key === 'BilledMiles' && anomaly.miles) || (col.key === 'RevenuePerTonne' && anomaly.revPerMt));
        if (isFlagged) {
          const metric = col.key === 'BilledMiles' ? 'miles' : 'revPerMt';
          cellAttrs = ` class="anomaly-cell" style="background:#fff59d;" data-order="${escDaily(g.key)}" data-metric="${metric}"`;
        }
      }
      html += `<td${cellAttrs}>${col.cell(g.stats)}</td>`;
    });
    html += `</tr>`;
    if (!isLeafLevel && isExpanded) {
      html += renderGroupLevel(g.rows, dimensions, levelIdx + 1, path, cols, indentPx + 18);
    }
  });
  return html;
}

let dailyTrendChartInstance = null;

let dailyTrendChartVisible = false;
let dailyTrendMetricMode = 'all'; // 'all' or one of the DAILY_TREND_METRICS keys
let dailyTrendBillTo = 'all'; // 'all' or a specific Bill To name, independent of the page's global Bill To filter
const DAILY_TREND_METRICS = [
  { key: 'Orders', label: 'Orders', color: '#e8964a', fmt: v => fmtNum(v) },
  { key: 'Weight', label: 'Weight', color: '#3f6fa8', fmt: v => fmtWeight(v) },
  { key: 'BilledMiles', label: 'Miles', color: '#3f8f5f', fmt: v => fmtDistance(v) },
  { key: 'Revenue', label: 'Revenue', color: '#c1443f', fmt: v => fmtMoney(v) },
];
function renderDailyTrendChart(){
  const canvas = document.getElementById('dailyTrendChartCanvas');
  if (!canvas || typeof Chart === 'undefined') return;
  // Only bother rendering while the pop-out modal is actually open - avoids wasted work and
  // Chart.js sizing glitches when the canvas has zero width/height.
  if (!dailyTrendChartVisible) return;

  const rows = getFilteredRawRows().filter(r => dailyTrendBillTo === 'all' || r.BillTo === dailyTrendBillTo);
  const byDay = new Map();
  rows.forEach(r => {
    if (!byDay.has(r.DateStr)) byDay.set(r.DateStr, []);
    byDay.get(r.DateStr).push(r);
  });
  const days = [...byDay.keys()].sort();
  const labels = days.map(d => formatTrendChartDayLabel(d));
  const dayStats = days.map(d => aggregateRowsStats(byDay.get(d)));

  if (dailyTrendChartInstance) { dailyTrendChartInstance.destroy(); dailyTrendChartInstance = null; }
  if (!days.length) return;

  const activeMetrics = dailyTrendMetricMode === 'all'
    ? DAILY_TREND_METRICS
    : DAILY_TREND_METRICS.filter(m => m.key === dailyTrendMetricMode);

  // In "All" mode, normalize each metric to a 0-100% share of its own max rather than using
  // separate named y-axes per metric - multiple simultaneous hidden axes turned out to be
  // unreliable in practice (Revenue's line silently failed to render despite a correctly
  // configured scale and dataset). A single shared axis is simpler and more robust; the
  // tooltip below reads back the real, un-normalized value via each dataset's stashed rawData.
  const datasets = activeMetrics.map(m => {
    const rawData = dayStats.map(s => s[m.key]);
    const maxVal = Math.max(...rawData, 0);
    const data = dailyTrendMetricMode === 'all'
      ? rawData.map(v => (maxVal > 0 ? (v / maxVal) * 100 : 0))
      : rawData;
    return {
      label: m.label,
      data,
      rawData,
      borderColor: m.color,
      backgroundColor: m.color,
      tension: 0.25,
      pointRadius: days.length > 1 ? 3 : 5,
      pointHoverRadius: 5,
      fill: false,
    };
  });
  const scales = { x: { grid: { display: false } } };
  if (dailyTrendMetricMode === 'all') {
    scales.y = { display: false, min: 0, max: 100 };
  } else {
    const m = activeMetrics[0];
    scales.y = { beginAtZero: true, ticks: { callback: v => m.fmt(v) } };
  }

  dailyTrendChartInstance = new Chart(canvas, {
    type: 'line',
    data: { labels, datasets },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      plugins: {
        legend: { display: dailyTrendMetricMode === 'all', position: 'top' },
        tooltip: { callbacks: { label: ctx => {
          const m = activeMetrics[ctx.datasetIndex];
          const raw = ctx.dataset.rawData ? ctx.dataset.rawData[ctx.dataIndex] : ctx.parsed.y;
          return m.label + ': ' + m.fmt(raw);
        } } },
      },
      scales,
    },
  });
}
document.getElementById('dailyTrendMetricSeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.trendMetric) return;
  dailyTrendMetricMode = e.target.dataset.trendMetric;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  renderDailyTrendChart();
});
function populateDailyTrendBillToOptions(){
  const sel = document.getElementById('dailyTrendBillToSelect');
  const current = dailyTrendBillTo;
  sel.innerHTML = '<option value="all">All Bill To</option>' +
    ALL_BILLTOS.map(bt => `<option value="${escDaily(bt)}">${escDaily(bt)}</option>`).join('');
  // Preserve the current selection if it's still a valid option (e.g. still within scope after
  // the page's own filters narrowed ALL_BILLTOS); otherwise fall back to "All".
  if (current !== 'all' && !ALL_BILLTOS.includes(current)) dailyTrendBillTo = 'all';
  sel.value = dailyTrendBillTo;
}
document.getElementById('dailyTrendBillToSelect').addEventListener('change', e => {
  dailyTrendBillTo = e.target.value;
  renderDailyTrendChart();
});
document.getElementById('dailyTrendChartOpenSeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.openTrendChart) return;
  dailyTrendChartVisible = true;
  populateDailyTrendBillToOptions();
  document.getElementById('dailyTrendChartOverlay').style.display = 'flex';
  renderDailyTrendChart();
});
document.getElementById('dailyTrendChartClose').addEventListener('click', () => {
  dailyTrendChartVisible = false;
  document.getElementById('dailyTrendChartOverlay').style.display = 'none';
});
document.getElementById('dailyTrendChartOverlay').addEventListener('click', e => {
  if (e.target.id === 'dailyTrendChartOverlay') {
    dailyTrendChartVisible = false;
    document.getElementById('dailyTrendChartOverlay').style.display = 'none';
  }
});

function renderDailyTable(){
  updateDailyOrdersToggleVisibility();
  updateDailyUngroupDayVisibility();
  renderDailyTrendChart();
  const dimensions = getDailyHierarchy(dailyGroupBy);
  let rows = getFilteredRawRows();
  dailyOrderAnomalies = dimensions.includes('orders') ? computeDailyOrderAnomalies(getRowsForAnomalyBaseline()) : new Map();
  if (dailyAnomaliesOnly && dimensions.includes('orders')) {
    // Pre-filtering the source rows (rather than pruning after the fact) means any parent branch
    // with no remaining flagged orders simply never gets created by groupRowsByDimension - no
    // separate recursive pruning step needed.
    rows = rows.filter(r => dailyOrderAnomalies.has(r.OrderNumber));
  }

  currentDailyGroupCount = groupRowsByDimension(rows, dimensions[0]).length;
  currentDailyGroupLabel = {
    billto: 'Bill To accounts', day: 'Days', commodity: 'Commodities', customer: 'Active customers',
  }[dimensions[0]] || 'Groups';

  const isTableOnly = document.getElementById('dailyBody').classList.contains('view-table');
  const cols = isTableOnly
    ? getDailyColumnDefs().filter(c => selectedDailyColumns.has(c.key))
    : getDailyColumnDefs().filter(c => DAILY_COMPACT_COLUMN_KEYS.includes(c.key));

  const wrap = document.getElementById('dailyTableWrap');
  if (!rows.length) {
    wrap.innerHTML = '<div class="empty-state">No rows match the current filters.</div>';
    dailyExportState = null;
    return;
  }
  const firstColLabel = DAILY_DIMENSIONS[dimensions[0]].colLabel;
  dailyExportState = { dimensions, rows, cols }; // snapshot for the Export button - same rows/cols/order the table itself just rendered
  let html = '<table><thead><tr><th data-key="name" class="' + (dailySortKey === 'name' ? 'sorted' : '') + '">' + firstColLabel + '</th>';
  cols.forEach(c => { html += `<th data-key="${c.key}" class="${dailySortKey === c.key ? 'sorted' : ''}">${c.label}</th>`; });
  html += '</tr></thead><tbody>';
  html += renderGroupLevel(rows, dimensions, 0, '', cols, 0);
  html += '</tbody></table>';
  wrap.innerHTML = html;

  wrap.querySelectorAll('th[data-key]').forEach(th => {
    th.addEventListener('click', () => {
      const key = th.dataset.key;
      if (dailySortKey === key) dailySortDir *= -1; else { dailySortKey = key; dailySortDir = -1; }
      renderDailyTable();
    });
  });
  wrap.querySelectorAll('.daily-caret').forEach(caret => {
    caret.addEventListener('click', e => {
      e.stopPropagation(); // don't also trigger the row's map-pan click handler below
      const path = caret.dataset.path;
      if (expandedPaths.has(path)) expandedPaths.delete(path); else expandedPaths.add(path);
      renderDailyTable();
    });
  });
  wrap.querySelectorAll('tr[data-consignee-id]').forEach(tr => {
    tr.addEventListener('click', e => {
      if (e.target.closest('.daily-caret')) return; // caret has its own handler above
      const entry = custMarkers[tr.dataset.consigneeId];
      if (entry && entry.marker) {
        entry.marker.openPopup();
        map.panTo(entry.marker.getLatLng());
      }
    });
  });
}
function updateDailyOrdersToggleVisibility(){
  // Commodity mode has no separate commodity level left below Customer to toggle (it's already
  // the top grouping), so the By Commodity/List Orders choice only makes sense for Customer/Day.
  const relevant = dailyGroupBy === 'customer' || dailyGroupBy === 'day';
  document.getElementById('dailyOrdersGroupSeg').style.display = relevant ? 'flex' : 'none';
}
function updateDailyUngroupDayVisibility(){
  // Only relevant for "This Week"/"This Month"/"Last Month" - "Yesterday" is a single day already, so there's
  // nothing to ungroup.
  const relevant = ['thisweek', 'thismonth', 'lastmonth'].includes(currentDatePreset);
  document.getElementById('dailyUngroupDaySeg').style.display = relevant ? 'flex' : 'none';
  if (relevant) {
    document.querySelector('#dailyUngroupDaySeg button[data-ungroup-day="true"]').textContent =
      currentDatePreset === 'thisweek' ? 'Whole Week' : 'Whole Month';
  }
}
document.getElementById('dailyExpandCollapseSeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.expandAction) return;
  if (e.target.dataset.expandAction === 'all') {
    const dimensions = getDailyHierarchy(dailyGroupBy);
    const rows = getFilteredRawRows();
    const allPaths = new Set();
    collectAllDailyPaths(rows, dimensions, 0, '', allPaths);
    expandedPaths = allPaths;
  } else {
    expandedPaths.clear();
  }
  renderDailyTable();
});
document.getElementById('dailyAnomaliesOnlySeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.anomaliesOnly) return;
  dailyAnomaliesOnly = !dailyAnomaliesOnly;
  e.target.classList.toggle('active', dailyAnomaliesOnly);
  renderDailyTable();
  updateStatBar(); // the group count in the stat bar is computed from the same (now anomaly-filtered) rows
});

// ---------- Anomaly detail popout (click a flagged Miles/Rev-per-tonne cell in the Orders
// grouping to see the customer/origin baseline population it was compared against) ----------
// dailyOrderAnomalies keys and OrderNumber values come from parsed JSON, so they may be numbers,
// while data-order (an HTML attribute) is always a string - compare with String() everywhere here
// to avoid a strict-equality mismatch.
function findDailyAnomaly(orderNumber){
  for (const [k, v] of dailyOrderAnomalies) if (String(k) === String(orderNumber)) return v;
  return null;
}
function getDailyOrderSummary(orderNumber){
  const rows = (ALL_ROWS || []).filter(r => String(r.OrderNumber) === String(orderNumber));
  if (!rows.length) return null;
  const r0 = rows[0];
  return { orderNumber, dateStr: r0.DateStr, destCity: r0.DestCity, destProvince: r0.Province };
}
function openDailyAnomalyModal(orderNumber, metric){
  const anomaly = findDailyAnomaly(orderNumber);
  if (!anomaly || !anomaly.baseline) return;
  const isMiles = metric === 'miles';
  const value = isMiles ? anomaly.milesValue : anomaly.revPerMtValue;
  const medianVal = isMiles ? anomaly.milesMedian : anomaly.revPerMtMedian;
  const pct = medianVal > 0 ? Math.round((value - medianVal) / medianVal * 100) : 0;
  const fmt = isMiles ? fmtDistance : fmtRate;
  const metricLabel = isMiles ? 'Miles' : 'Revenue / Tonne';

  const orderSummary = getDailyOrderSummary(orderNumber);
  const orderRow = (ALL_ROWS || []).find(r => String(r.OrderNumber) === String(orderNumber));
  document.getElementById('anomalyModalTitle').textContent = `Order ${orderNumber} — ${metricLabel} anomaly`;
  document.querySelector('#anomalyModalOverlay .modal-eyebrow').textContent =
    orderRow ? `${orderRow.Consignee || orderRow.ConsigneeID || 'Unknown customer'} from ${orderRow.OriginCity || 'unknown origin'} · trailing 60 days` : 'Customer/origin baseline · trailing 60 days';

  const baseline = [...anomaly.baseline].sort((a, b) => (Number(a.orderNumber) || 0) - (Number(b.orderNumber) || 0));

  let rowsHtml = '';
  baseline.forEach(b => {
    const summary = getDailyOrderSummary(b.orderNumber);
    const isCurrent = String(b.orderNumber) === String(orderNumber);
    const metricVal = isMiles ? b.miles : b.revPerMt;
    rowsHtml += `<tr${isCurrent ? ' class="current-order"' : ''}>
      <td>${escDaily(b.orderNumber)}${isCurrent ? ' (this order)' : ''}</td>
      <td>${summary ? formatShortDateLabel(summary.dateStr) : ''}</td>
      <td>${summary ? escDaily(summary.destCity) + (summary.destProvince ? ', ' + escDaily(summary.destProvince) : '') : ''}</td>
      <td class="num">${fmt(metricVal)}</td>
    </tr>`;
  });

  document.getElementById('anomalyModalBody').innerHTML = `
    <div class="anomaly-modal-summary">
      This order's <b>${escDaily(metricLabel)}</b> is <b>${fmt(value)}</b>, vs. a median of <b>${fmt(medianVal)}</b>
      across ${baseline.length} order${baseline.length === 1 ? '' : 's'} for this customer/origin over the
      trailing 60 days &mdash; a deviation of <b>${pct > 0 ? '+' : ''}${pct}%</b> (orders are flagged past &plusmn;2%).
    </div>
    <table class="commodity-table"><thead><tr>
      <th>Order</th><th>Date</th><th>Destination</th><th class="num">${escDaily(metricLabel)}</th>
    </tr></thead><tbody>${rowsHtml}</tbody></table>`;

  document.getElementById('anomalyModalOverlay').style.display = 'flex';
}
function closeDailyAnomalyModal(){
  document.getElementById('anomalyModalOverlay').style.display = 'none';
}
document.getElementById('anomalyModalClose').addEventListener('click', closeDailyAnomalyModal);
document.getElementById('anomalyModalOverlay').addEventListener('click', e => {
  if (e.target.id === 'anomalyModalOverlay') closeDailyAnomalyModal();
});
document.getElementById('dailyTableWrap').addEventListener('click', e => {
  const cell = e.target.closest('.anomaly-cell');
  if (!cell) return;
  e.stopPropagation(); // don't also trigger the row's map-pan click handler
  openDailyAnomalyModal(cell.dataset.order, cell.dataset.metric);
});
document.getElementById('dailyGroupBySeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.group) return;
  dailyGroupBy = e.target.dataset.group;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  expandedPaths.clear(); // switching grouping mode starts fresh, fully collapsed
  // Default to sorting alphabetically by name - the user can still click any column header
  // (Orders, Weight, etc.) afterward to sort by that instead, at any level.
  dailySortKey = 'name';
  dailySortDir = 1;
  renderDailyTable();
  updateStatBar(); // the group label/count now shown in the stat bar depends on dailyGroupBy
});
document.getElementById('dailyOrdersGroupSeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.ordersGroup) return;
  dailyOrdersGroupByCommodity = e.target.dataset.ordersGroup === 'commodity';
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  expandedPaths.clear(); // the hierarchy shape itself changed, so any open paths are no longer valid
  renderDailyTable();
  updateStatBar();
});
document.getElementById('dailyUngroupDaySeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.ungroupDay) return;
  dailyUngroupByDay = e.target.dataset.ungroupDay === 'true';
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  expandedPaths.clear(); // the hierarchy shape itself changed, so any open paths are no longer valid
  renderDailyTable();
  updateStatBar(); // "day" can drop out of dimensions[0] when ungrouped, changing the stat bar's group label/count
});

function renderDailyColumnsPanel(){
  const container = document.getElementById('dailyColumnsOptions');
  container.innerHTML = getDailyColumnDefs().map(c => `
    <label class="columns-option" style="display:block !important;text-align:left !important;padding:4px 2px;cursor:pointer;box-sizing:border-box;">
      <input type="checkbox" data-col="${c.key}" ${selectedDailyColumns.has(c.key) ? 'checked' : ''} style="vertical-align:middle;margin:0 7px 0 0;">
      <span style="vertical-align:middle;color:#1b2430;font-size:11.5px;">${c.label}</span>
    </label>
  `).join('');
  container.querySelectorAll('input[type=checkbox]').forEach(cb => {
    cb.addEventListener('change', e => {
      const key = e.target.dataset.col;
      if (e.target.checked) selectedDailyColumns.add(key); else selectedDailyColumns.delete(key);
      renderDailyTable();
    });
  });
}
renderDailyColumnsPanel();
document.getElementById('dailyColumnsBtn').addEventListener('click', () => {
  document.getElementById('dailyColumnsPanel').classList.toggle('open');
});
document.getElementById('dailyColumnsAllBtn').addEventListener('click', () => {
  selectedDailyColumns.clear();
  getDailyColumnDefs().forEach(c => selectedDailyColumns.add(c.key));
  document.querySelectorAll('#dailyColumnsOptions input[type=checkbox]').forEach(cb => cb.checked = true);
  renderDailyTable();
});
document.getElementById('dailyColumnsNoneBtn').addEventListener('click', () => {
  selectedDailyColumns.clear();
  document.querySelectorAll('#dailyColumnsOptions input[type=checkbox]').forEach(cb => cb.checked = false);
  renderDailyTable();
});
document.addEventListener('click', e => {
  const wrap = document.getElementById('dailyColumnsPanel').closest('.columns-filter');
  if (wrap && !wrap.contains(e.target)) document.getElementById('dailyColumnsPanel').classList.remove('open');
});

function rebuildAll(){
  // Each call wrapped independently rather than one unguarded chain - if any single piece
  // throws (e.g. buildHeat() or updateStatBar() hitting a bad state), the rest still run. This
  // matters most for updateSubtitle()/renderDailyTable(), which are what the user actually
  // looks at to confirm a filter change took effect - previously a failure anywhere earlier in
  // this chain would silently leave the subtitle, stat bar, and table all stuck on stale data
  // with no visible error.
  // updateStatBar() now folds in the table's top-level group count/label (set by renderDailyTable()),
  // so it must run after renderDailyTable() rather than before, as it used to.
  const steps = [buildHeat, refreshShipperMarkers, applyLayerVisibility, updateSubtitle, refreshCustomerMarkers, renderDailyTable, updateStatBar];
  steps.forEach(fn => {
    try { fn(); } catch (err) { console.error('rebuildAll(): ' + fn.name + ' failed', err); }
  });
}

function updateStatBar(){
  // Total Orders/Revenue/Weight/Fuel, Destination Cities, and Regions are all derived from the customers
  // currently shown (green dots) so the header always matches exactly which customers are visible
  // under the active Bill To selection (including the shared-customer restriction in combo mode).
  const custWithStats = getVisibleCustomersWithStats();

  const totalOrders = custWithStats.reduce((s,x)=>s+x.stats.Orders,0);
  const totalRevenue = custWithStats.reduce((s,x)=>s+x.stats.Revenue,0);
  const totalWeight = custWithStats.reduce((s,x)=>s+x.stats.Weight,0);
  const totalFuel = custWithStats.reduce((s,x)=>s+(x.stats.Fuel||0),0);
  const totalAcc = custWithStats.reduce((s,x)=>s+(x.stats.Acc||0),0);
  const totalTaxOut = custWithStats.reduce((s,x)=>s+(x.stats.TaxOut||0),0);
  const totalSTax = custWithStats.reduce((s,x)=>s+(x.stats.STax||0),0);
  const totalMiles = custWithStats.reduce((s,x)=>s+(x.stats.BilledMiles||0),0);

  const citySet = new Set();
  const regionAgg = {};
  custWithStats.forEach(({c, stats}) => {
    citySet.add(c.City);
    const region = (cityRegionLookup[c.City] || {}).Region;
    if(region){
      if(!regionAgg[region]) regionAgg[region] = {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0};
      regionAgg[region].Orders += stats.Orders;
      regionAgg[region].Revenue += stats.Revenue;
      regionAgg[region].Weight += stats.Weight; regionAgg[region].BillWeight += (stats.BillWeight||0);
      regionAgg[region].Fuel += (stats.Fuel||0); regionAgg[region].Acc += (stats.Acc||0); regionAgg[region].TaxOut += (stats.TaxOut||0); regionAgg[region].STax += (stats.STax||0);
    }
  });
  const regionEntries = Object.entries(regionAgg);

  const activeCustomers = custWithStats.length;
  const stats = [
    {k: currentDailyGroupLabel, v: fmtNum(currentDailyGroupCount)},
    {k:'Orders', v: fmtNum(totalOrders)},
    {k:'Weight', v: fmtWeight(totalWeight)},
    {k: distanceUnitLabel(), v: fmtDistance(totalMiles)},
    {k:'Revenue', v: fmtMoney(totalRevenue)},
    {k:'Fuel', v: fmtMoney(totalFuel)},
    {k:'Total Revenue', v: fmtMoney(totalRevenue + totalFuel)},
    {k:'Accessorials', v: fmtMoney(totalAcc)},
    {k:'Revenue (Tax Out)', v: fmtMoney(totalTaxOut)},
    {k:'Sales Tax', v: fmtMoney(totalSTax)},
    {k:'Destination Cities', v: citySet.size},
    {k:'Regions', v: regionEntries.length},
    {k:'Active Customers', v: fmtNum(activeCustomers) + ' / ' + CUSTOMERS.length},
    {k:'Active Origins', v: fmtNum((SHIPPERS||[]).filter(s => shipperSharesSelectedBillTos(s) && (!isOriginFiltered() || selectedOrigins.has(s['Shipper ID'])) && getShipperStats(s).Orders > 0).length) + ' / ' + (SHIPPERS||[]).length},
  ];
  document.getElementById('statBar').innerHTML = stats.map(s => `<div class="stat"><div class="k">${s.k}</div><div class="v">${s.v}</div></div>`).join('');
}

function updateSubtitle(){
  const ytdCutoffLabel = 'Jan&ndash;' + MONTH_NAMES[new Date().getUTCMonth() + 1].slice(0, 3);
  const yearTxt = dateRangeActive ? ('Custom range: ' + dateRangeStart + ' to ' + dateRangeEnd) :
    (currentYear === 'all' ? `All data (${PREV_YEAR} &ndash; ${CUR_YEAR} YTD)` : (currentYear === String(CUR_YEAR) ? `${CUR_YEAR} (${ytdCutoffLabel})` : `${PREV_YEAR} (full year)`));
  const monthTxt = dateRangeActive ? '' : (currentQuarter !== 'all' ? ' &middot; ' + currentQuarter + ' only' : (currentMonth === 'all' ? '' : ' &middot; ' + MONTH_NAMES[parseInt(currentMonth)] + ' only'));
  const currTxt = currentCurrency === 'all' ? '' : (currentCurrency === 'CAD' ? ' &middot; CA$ orders only' : ' &middot; US$ orders only');
  let btTxt = '';
  if(isBillToFiltered()){
    if(selectedBillTos.size === 0){
      btTxt = ' &middot; no Bill To selected';
    } else if(selectedBillTos.size === 1){
      btTxt = ' &middot; Bill To: ' + [...selectedBillTos][0];
    } else if(comboModeActive){
      const sharedCount = CUSTOMERS.filter(c => customerSharesSelectedBillTos(c)).length;
      btTxt = ' &middot; ' + selectedBillTos.size + ' Bill To accounts selected (' + sharedCount + ' shared customers)';
    } else {
      btTxt = ' &middot; ' + selectedBillTos.size + ' Bill To accounts selected';
    }
  }
  const commTxt = isCommodityFiltered() ? ' &middot; ' + selectedCommodities.size + ' commodity code' + (selectedCommodities.size===1?'':'s') + ' selected' : '';
  const subEl = document.getElementById('subtitle');
  if (subEl) subEl.innerHTML = `Weighted by <b>${metricLabel(currentMetric)}</b> &middot; ${yearTxt}${monthTxt}${currTxt}${btTxt}${commTxt} &middot; destination-only, with true customer street addresses`;
}

document.getElementById('metricSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  currentMetric = e.target.dataset.metric;
  [...e.currentTarget.children].forEach(b=>b.classList.remove('active'));
  e.target.classList.add('active');
  rebuildAll();
});

let currentViewMode = 'both';
document.getElementById('viewSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON' || !e.target.dataset.view) return;
  const view = e.target.dataset.view;
  const wasTableOnly = currentViewMode === 'table';
  currentViewMode = view;
  [...e.currentTarget.children].forEach(b=>b.classList.remove('active'));
  e.target.classList.add('active');
  const body = document.getElementById('dailyBody');
  body.classList.remove('view-map', 'view-table');
  if(view === 'map') body.classList.add('view-map');
  else if(view === 'table') body.classList.add('view-table');
  if (wasTableOnly && view !== 'table') {
    // Leaving Table Only resets any column customization back to the default compact set,
    // rather than silently carrying it over - Table Only should always start fresh next time.
    selectedDailyColumns = new Set(DAILY_COMPACT_COLUMN_KEYS);
    renderDailyColumnsPanel();
  }
  // A short delay lets the layout settle before touching the map - Leaflet caches its container
  // size at init and won't notice the layout change on its own. When the map becomes visible
  // again after being hidden (Table Only), a plain invalidateSize() fixes rendering but not the
  // viewport itself, since map.setView()/fitBounds() calls made while hidden used the map's old
  // dimensions - rebuildAll() re-renders everything against the map's current, correct size.
  setTimeout(() => { map.invalidateSize(); rebuildAll(); }, 50);
});

function setDistanceUnit(unit){
  distanceUnit = unit;
  // Update every place a "Miles"/"Kilometers" label or distance value is displayed.
  document.querySelector('#metricSeg button[data-metric="BilledMiles"]').textContent = distanceUnitShort();
  const milesMetric = YOY_METRICS.find(m => m.key === 'BilledMiles');
  if(milesMetric){ milesMetric.label = distanceUnitLabel(); milesMetric.shortLabel = distanceUnitLabel(); }
  const revPerDist = YOY_METRICS.find(m => m.key === 'RevenuePerDistance');
  if(revPerDist){ revPerDist.label = 'Revenue / ' + distanceUnitShortSingular(); revPerDist.shortLabel = 'Rev / ' + distanceUnitShortSingular(); }
  const totRevPerDist = YOY_METRICS.find(m => m.key === 'TotalRevenuePerDistance');
  if(totRevPerDist){ totRevPerDist.label = 'Total Revenue / ' + distanceUnitShortSingular(); totRevPerDist.shortLabel = 'Total Rev / ' + distanceUnitShortSingular(); }
  populateYoyChartMetricSelect();
  renderYoyColumnOptions();     // re-renders checkbox labels + calls updateYoyColumnButtonLabel()
  renderDailyColumnsPanel();    // re-renders the daily table's Columns picklist labels (Revenue/Mile etc. depend on unit)
  if(yoyState) renderYoyTable();  // updates modal column header + any open chart
  rebuildAll();                 // updates stat bar, all customer/origin popups, subtitle
}
document.getElementById('distanceUnitSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON' || !e.target.dataset.unit) return;
  [...e.currentTarget.children].forEach(b=>b.classList.remove('active'));
  e.target.classList.add('active');
  setDistanceUnit(e.target.dataset.unit);
});
function getDateStrOffset(daysAgo){
  const d = new Date();
  d.setUTCDate(d.getUTCDate() - daysAgo);
  return d.toISOString().slice(0, 10); // 'YYYY-MM-DD', matching r.DateStr
}
function getThisWeekRange(){
  // Week starts Monday, runs through today (not the full calendar week ahead).
  const today = new Date();
  const dayOfWeek = today.getUTCDay(); // 0=Sunday .. 6=Saturday
  const daysSinceMonday = (dayOfWeek + 6) % 7;
  const monday = new Date(today);
  monday.setUTCDate(today.getUTCDate() - daysSinceMonday);
  return { start: monday.toISOString().slice(0, 10), end: today.toISOString().slice(0, 10) };
}
function getThisMonthRange(){
  // Month starts on the 1st, runs through today (not the full calendar month ahead).
  const today = new Date();
  const firstOfMonth = new Date(Date.UTC(today.getUTCFullYear(), today.getUTCMonth(), 1));
  return { start: firstOfMonth.toISOString().slice(0, 10), end: today.toISOString().slice(0, 10) };
}
function getLastMonthRange(){
  const today = new Date();
  const first = new Date(Date.UTC(today.getUTCFullYear(), today.getUTCMonth() - 1, 1));
  const last = new Date(Date.UTC(today.getUTCFullYear(), today.getUTCMonth(), 0));
  return { start: first.toISOString().slice(0, 10), end: last.toISOString().slice(0, 10) };
}
let currentDatePreset = 'yesterday'; // 'yesterday', 'thisweek', 'thismonth' or 'lastmonth' - drives the "ungroup by day" toggle's visibility
document.getElementById('yearSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON' || !e.target.dataset.year) return;
  const val = e.target.dataset.year;
  if (val === 'yesterday' || val === 'thisweek' || val === 'thismonth' || val === 'lastmonth') {
    currentDatePreset = val;
    const range = val === 'yesterday' ? { start: getDateStrOffset(1), end: getDateStrOffset(1) }
      : val === 'thisweek' ? getThisWeekRange()
      : val === 'lastmonth' ? getLastMonthRange()
      : getThisMonthRange();
    applyCustomDateRange(range.start, range.end, val);
    return;
  }
});

function applyCustomDateRange(start, end, activeYearValue){
  // try/finally guarantees the correct yearSeg button ends up marked active even if something
  // else inside this function throws partway through (it does a lot: rebuilds DATA_BY_CURRENCY,
  // several lookup rebuilds, a full rebuildAll()) - previously the "mark this button active"
  // code lived in the two callers, AFTER this function returned, so any exception in here would
  // silently leave every yearSeg button unmarked with no visible error.
  try {
    const filtered = ALL_ROWS.filter(r => r.DateStr >= start && r.DateStr <= end);
    const cad = filtered.filter(r => r.Currency === 'CA$');
    const usd = filtered.filter(r => r.Currency === 'US$');
    DATA_BY_CURRENCY = {
      all: buildCurrencyBundle(filtered),
      CAD: buildCurrencyBundle(cad),
      USD: buildCurrencyBundle(usd),
    };
    DATA = DATA_BY_CURRENCY[currentCurrency];
    dateRangeActive = true;
    dateRangeStart = start;
    dateRangeEnd = end;
    currentYear = 'all';
    currentMonth = 'all';
    currentQuarter = 'all';
    const monthSelectEl = document.getElementById('monthSelect');
    if (monthSelectEl) { monthSelectEl.value = 'all'; monthSelectEl.disabled = true; }
    const quarterSelectEl = document.getElementById('quarterSelect');
    if (quarterSelectEl) { quarterSelectEl.value = 'all'; quarterSelectEl.disabled = true; }
    const customRangeBtnEl = document.getElementById('customRangeBtn');
    if (customRangeBtnEl) customRangeBtnEl.classList.add('active');

    rebuildCityRegionLookup();
    rebuildCustomerLookups();
    rebuildShipperLookups();
    // Reset Bill To to "all accounts available within this date range" - without this, Bill To
    // stayed at whatever list was built for the previous (or initial, unfiltered) date range,
    // so it never actually narrowed to Yesterday/This Week the way Origin and Commodity did.
    ALL_BILLTOS = DATA.bill_to_list || [];
    selectedBillTos = new Set(ALL_BILLTOS);
    comboModeActive = false;
    refreshAvailableCommodities();
    renderCommodityOptions();
    updateCommodityButtonLabel();
    refreshAvailableOrigins();
    renderOriginOptions();
    updateOriginButtonLabel();
    renderBilltoOptions();
    renderBilltoCombos();
    updateBilltoButtonLabel();
    rebuildAll();
  } finally {
    const seg = document.getElementById('yearSeg');
    if (seg) {
      [...seg.children].forEach(b => b.classList.remove('active'));
      if (activeYearValue) {
        const btn = seg.querySelector(`button[data-year="${activeYearValue}"]`);
        if (btn) btn.classList.add('active');
      }
    }
  }
}

function exitCustomDateRange(){
  if(!dateRangeActive) return;
  DATA_BY_CURRENCY = ORIGINAL_DATA_BY_CURRENCY;
  DATA = DATA_BY_CURRENCY[currentCurrency];
  dateRangeActive = false;
  const customRangeBtnEl = document.getElementById('customRangeBtn');
  if (customRangeBtnEl) customRangeBtnEl.classList.remove('active');
  rebuildCityRegionLookup();
  rebuildCustomerLookups();
  rebuildShipperLookups();
  refreshAvailableCommodities();
  renderCommodityOptions();
  updateCommodityButtonLabel();
  refreshAvailableOrigins();
  renderOriginOptions();
  updateOriginButtonLabel();
  renderBilltoOptions();
  renderBilltoCombos();
  updateBilltoButtonLabel();
  rebuildAll();
}

document.getElementById('currencySeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  switchCurrency(e.target.dataset.currency);
  [...e.currentTarget.children].forEach(b=>b.classList.remove('active'));
  e.target.classList.add('active');
});

// ---------- Bill To multi-select filter ----------
function updateBilltoButtonLabel(){
  const btn = document.getElementById('billtoBtn');
  const n = selectedBillTos.size;
  let label;
  if(n === ALL_BILLTOS.length) label = 'Bill To: All';
  else if(n === 0) label = 'Bill To: None';
  else if(n === 1) label = 'Bill To: ' + [...selectedBillTos][0];
  else label = 'Bill To: ' + n + ' selected';
  btn.innerHTML = label + ' <span class="caret">▾</span>';
  btn.classList.toggle('filtered', n !== ALL_BILLTOS.length);
}

function renderBilltoOptions(){
  const container = document.getElementById('billtoOptions');
  container.innerHTML = ALL_BILLTOS.map((bt, i) => `
    <label class="billto-option">
      <input type="checkbox" data-bt="${i}" ${selectedBillTos.has(bt) ? 'checked' : ''}>
      <span>${escDaily(bt)}</span>
    </label>
  `).join('');
  container.querySelectorAll('input[type=checkbox]').forEach(cb => {
    cb.addEventListener('change', e => {
      const bt = ALL_BILLTOS[parseInt(e.target.dataset.bt)];
      if(e.target.checked) selectedBillTos.add(bt); else selectedBillTos.delete(bt);
      comboModeActive = false; // manual toggle -> union behavior, not shared-customer intersection
      updateBilltoButtonLabel();
      renderBilltoCombos();
      refreshAvailableCommodities();
      renderCommodityOptions();
      updateCommodityButtonLabel();
      refreshAvailableOrigins();
      renderOriginOptions();
      updateOriginButtonLabel();
      rebuildAll();
    });
  });
}

function setsEqual(a, b){
  if(a.size !== b.size) return false;
  for(const x of a){ if(!b.has(x)) return false; }
  return true;
}

function renderBilltoCombos(){
  const combos = DATA.billto_combos || [];
  const container = document.getElementById('billtoCombos');
  if(!combos.length){ container.innerHTML = ''; return; }
  const label = '<div class="billto-combos-label">Customers order under multiple accounts — quick-select a combination</div>';
  const chips = combos.map((c, i) => {
    const comboSet = new Set(c.billtos);
    const isActive = setsEqual(selectedBillTos, comboSet);
    return `<button class="billto-combo-chip${isActive ? ' active' : ''}" data-combo="${i}">${c.label} (${c.customer_count})</button>`;
  }).join('');
  container.innerHTML = label + chips;
  container.querySelectorAll('.billto-combo-chip').forEach(chip => {
    chip.addEventListener('click', e => {
      const combo = combos[parseInt(e.target.dataset.combo)];
      selectedBillTos = new Set(combo.billtos);
      comboModeActive = true; // explicit combo click -> shared-customer (AND) logic
      renderBilltoOptions();
      renderBilltoCombos();
      updateBilltoButtonLabel();
      refreshAvailableCommodities();
      renderCommodityOptions();
      updateCommodityButtonLabel();
      refreshAvailableOrigins();
      renderOriginOptions();
      updateOriginButtonLabel();
      rebuildAll();
    });
  });
}
renderBilltoOptions();
renderBilltoCombos();
updateBilltoButtonLabel();

const COMMODITY_LABELS = {}; // code -> "code - Description"

function refreshAvailableCommodities(){
  const fullList = DATA.commodity_list || [];
  Object.keys(COMMODITY_LABELS).forEach(k => delete COMMODITY_LABELS[k]);
  fullList.forEach(c => { COMMODITY_LABELS[c.CommodityCode] = c.CommodityCode + ' - ' + c.CommodityDescription; });

  let codesPresent;
  if(!isBillToFiltered()){
    codesPresent = new Set(fullList.map(c => c.CommodityCode));
  } else {
    codesPresent = new Set();
    (DATA.cbt_all || []).forEach(r => { if(selectedBillTos.has(r['Bill To'])) codesPresent.add(r.CommodityCode); });
  }
  const newAll = fullList.filter(c => codesPresent.has(c.CommodityCode)).map(c => c.CommodityCode);
  // keep whatever's still valid from the current selection; if none carry over, default to selecting everything available
  const preserved = new Set([...selectedCommodities].filter(code => newAll.includes(code)));
  ALL_COMMODITIES = newAll;
  selectedCommodities = preserved.size > 0 ? preserved : new Set(newAll);
}
refreshAvailableCommodities();

// ---- Origin (shipper) picklist — mirrors the Bill To / Commodity picklists exactly ----
function refreshAvailableOrigins(){
  const fullList = SHIPPERS || [];
  Object.keys(ORIGIN_LABELS).forEach(k => delete ORIGIN_LABELS[k]);
  fullList.forEach(s => { ORIGIN_LABELS[s['Shipper ID']] = s['Shipper ID'] + ' - ' + s.Shipper; });

  // Always derive from DATA.cbt_all - the date/currency-scoped rows - rather than falling back
  // to the global SHIPPERS list when Bill To isn't filtered. Origins need to narrow to the
  // active date selection (Yesterday/This Week) on their own, not only when a Bill To is also
  // selected - unlike the old two-branch version, which left origins unfiltered by date
  // whenever no Bill To was picked.
  const idsPresent = new Set();
  (DATA.cbt_all || []).forEach(r => {
    if (!isBillToFiltered() || selectedBillTos.has(r['Bill To'])) idsPresent.add(r['Shipper ID']);
  });
  const newAll = fullList.filter(s => idsPresent.has(s['Shipper ID'])).map(s => s['Shipper ID']);
  // keep whatever's still valid from the current selection; if none carry over, default to selecting everything available
  const preserved = new Set([...selectedOrigins].filter(id => newAll.includes(id)));
  ALL_ORIGINS = newAll;
  selectedOrigins = preserved.size > 0 ? preserved : new Set(newAll);
}
refreshAvailableOrigins();

function updateOriginButtonLabel(){
  const btn = document.getElementById('originBtn');
  const n = selectedOrigins.size;
  let label;
  if(n === ALL_ORIGINS.length) label = 'Origin: All';
  else if(n === 0) label = 'Origin: None';
  else if(n === 1) label = 'Origin: ' + (ORIGIN_LABELS[[...selectedOrigins][0]] || [...selectedOrigins][0]);
  else label = 'Origin: ' + n + ' selected';
  btn.innerHTML = label + ' <span class="caret">▾</span>';
  btn.classList.toggle('filtered', n !== ALL_ORIGINS.length);
}

function renderOriginOptions(){
  const container = document.getElementById('originOptions');
  container.innerHTML = ALL_ORIGINS.map((id, i) => `
    <label class="billto-option">
      <input type="checkbox" data-orig="${i}" ${selectedOrigins.has(id) ? 'checked' : ''}>
      <span>${ORIGIN_LABELS[id] || id}</span>
    </label>
  `).join('');
  container.querySelectorAll('input[type=checkbox]').forEach(cb => {
    cb.addEventListener('change', e => {
      const id = ALL_ORIGINS[parseInt(e.target.dataset.orig)];
      if(e.target.checked) selectedOrigins.add(id); else selectedOrigins.delete(id);
      updateOriginButtonLabel();
      rebuildAll();
    });
  });
}
renderOriginOptions();
updateOriginButtonLabel();

document.getElementById('originBtn').addEventListener('click', () => {
  document.getElementById('originPanel').classList.toggle('open');
});
document.getElementById('originAllBtn').addEventListener('click', () => {
  selectedOrigins = new Set(ALL_ORIGINS);
  renderOriginOptions();
  updateOriginButtonLabel();
  rebuildAll();
});
document.getElementById('originNoneBtn').addEventListener('click', () => {
  selectedOrigins = new Set();
  renderOriginOptions();
  updateOriginButtonLabel();
  rebuildAll();
});

function updateCommodityButtonLabel(){
  const btn = document.getElementById('commodityBtn');
  const n = selectedCommodities.size;
  let label;
  if(n === ALL_COMMODITIES.length) label = 'Commodity: All';
  else if(n === 0) label = 'Commodity: None';
  else if(n === 1) label = 'Commodity: ' + (COMMODITY_LABELS[[...selectedCommodities][0]] || [...selectedCommodities][0]);
  else label = 'Commodity: ' + n + ' selected';
  btn.innerHTML = label + ' <span class="caret">▾</span>';
  btn.classList.toggle('filtered', n !== ALL_COMMODITIES.length);
}

function renderCommodityOptions(){
  const container = document.getElementById('commodityOptions');
  container.innerHTML = ALL_COMMODITIES.map((code, i) => `
    <label class="billto-option">
      <input type="checkbox" data-comm="${i}" ${selectedCommodities.has(code) ? 'checked' : ''}>
      <span>${COMMODITY_LABELS[code] || code}</span>
    </label>
  `).join('');
  container.querySelectorAll('input[type=checkbox]').forEach(cb => {
    cb.addEventListener('change', e => {
      const code = ALL_COMMODITIES[parseInt(e.target.dataset.comm)];
      if(e.target.checked) selectedCommodities.add(code); else selectedCommodities.delete(code);
      updateCommodityButtonLabel();
      rebuildAll();
    });
  });
}
renderCommodityOptions();
updateCommodityButtonLabel();

document.getElementById('commodityBtn').addEventListener('click', () => {
  document.getElementById('commodityPanel').classList.toggle('open');
});
document.getElementById('commodityAllBtn').addEventListener('click', () => {
  selectedCommodities = new Set(ALL_COMMODITIES);
  renderCommodityOptions();
  updateCommodityButtonLabel();
  rebuildAll();
});
document.getElementById('commodityNoneBtn').addEventListener('click', () => {
  selectedCommodities = new Set();
  renderCommodityOptions();
  updateCommodityButtonLabel();
  rebuildAll();
});

let billtoPanelView = 'billto'; // 'billto' shows individual accounts, 'combo' shows combination chips
function applyBilltoPanelView(){
  document.getElementById('billtoOptions').style.display = billtoPanelView === 'billto' ? '' : 'none';
  document.getElementById('billtoCombos').style.display = billtoPanelView === 'combo' ? '' : 'none';
}
applyBilltoPanelView();
document.getElementById('billtoViewToggle').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  billtoPanelView = e.target.dataset.view;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  applyBilltoPanelView();
});

document.getElementById('billtoBtn').addEventListener('click', e => {
  document.getElementById('billtoPanel').classList.toggle('open');
});
document.getElementById('billtoAllBtn').addEventListener('click', () => {
  selectedBillTos = new Set(ALL_BILLTOS);
  comboModeActive = false; // "All" always shows every order, never combo/shared logic
  renderBilltoOptions();
  renderBilltoCombos();
  updateBilltoButtonLabel();
  refreshAvailableCommodities();
  renderCommodityOptions();
  updateCommodityButtonLabel();
  refreshAvailableOrigins();
  renderOriginOptions();
  updateOriginButtonLabel();
  rebuildAll();
});
document.getElementById('billtoNoneBtn').addEventListener('click', () => {
  selectedBillTos = new Set();
  comboModeActive = false;
  renderBilltoOptions();
  renderBilltoCombos();
  updateBilltoButtonLabel();
  refreshAvailableCommodities();
  renderCommodityOptions();
  updateCommodityButtonLabel();
  refreshAvailableOrigins();
  renderOriginOptions();
  updateOriginButtonLabel();
  rebuildAll();
});
document.getElementById('resetSelectionsBtn').addEventListener('click', () => {
  selectedBillTos = new Set(ALL_BILLTOS);
  comboModeActive = false;
  refreshAvailableCommodities();
  refreshAvailableOrigins();
  // refreshAvailableCommodities/Origins already narrow ALL_COMMODITIES/ALL_ORIGINS to the current
  // Bill To selection (now "all", so effectively unnarrowed) and preserve-or-default the
  // selection - explicitly select everything newly available here for a clean, predictable full
  // reset rather than relying on partial carry-over from whatever was selected before.
  selectedCommodities = new Set(ALL_COMMODITIES);
  selectedOrigins = new Set(ALL_ORIGINS);
  renderBilltoOptions();
  renderBilltoCombos();
  updateBilltoButtonLabel();
  renderCommodityOptions();
  updateCommodityButtonLabel();
  renderOriginOptions();
  updateOriginButtonLabel();
  rebuildAll();
});
document.addEventListener('click', e => {
  const filterEl = document.getElementById('billtoFilter');
  if(!filterEl.contains(e.target)){
    document.getElementById('billtoPanel').classList.remove('open');
  }
  const originEl = document.getElementById('originFilter');
  if(!originEl.contains(e.target)){
    document.getElementById('originPanel').classList.remove('open');
  }
  const commodityEl = document.getElementById('commodityFilter');
  if(!commodityEl.contains(e.target)){
    document.getElementById('commodityPanel').classList.remove('open');
  }
});

const legend = L.control({position:'bottomright'});
legend.onAdd = function(){
  const div = L.DomUtil.create('div','legend-box');
  div.innerHTML = `
    <h4>Legend</h4>
    <div class="legend-row" style="color:#6b7686; font-size:10px;">Dot size = relative volume (by selected Weight By metric)</div>
    <div class="legend-row"><span class="swatch" style="background:#e8964a;"></span> Amber dot = customer (true street address)</div>
    <div class="legend-row"><span class="swatch" style="background:#3f8f5f;"></span> Green dot = origin (pickup) city</div>
    <div class="legend-row" style="color:#6b7686; font-size:10px; margin-top:4px;">Faded = still geocoding / city-level fallback</div>
    <div class="legend-row" style="color:#6b7686; font-size:10px;">Hidden = no orders in selected period/currency/filters</div>
    <div class="legend-row" style="color:#6b7686; font-size:10px;">2+ Bill To selected: only customers shared across ALL selected accounts are shown</div>
  `;
  return div;
};
legend.addTo(map);

// ---------- Customer search: type to narrow down matching customers ----------
const searchInput = document.getElementById('customerSearchInput');
const searchResults = document.getElementById('customerSearchResults');

function renderCustomerSearchResults(query){
  const q = query.trim().toLowerCase();
  if(!q){ searchResults.classList.remove('open'); searchResults.innerHTML = ''; return; }
  const matches = CUSTOMERS.filter(c =>
    (c.Consignee && c.Consignee.toLowerCase().includes(q)) ||
    (c['Consignee ID'] && c['Consignee ID'].toLowerCase().includes(q)) ||
    (c.City && c.City.toLowerCase().includes(q))
  ).sort((a, b) => (a.Consignee || '').localeCompare(b.Consignee || '')).slice(0, 12);

  if(!matches.length){
    searchResults.innerHTML = '<div class="customer-result-empty">No customers match &ldquo;' + query.trim() + '&rdquo;</div>';
    searchResults.classList.add('open');
    return;
  }
  searchResults.innerHTML = matches.map((c, i) =>
    `<div class="customer-result-item" data-cid="${escDaily(c['Consignee ID'])}">
      <div class="customer-result-name">${escDaily(c.Consignee)}</div>
      <div class="customer-result-meta">${escDaily(c['Consignee ID'])} &middot; ${escDaily(c.City)}</div>
    </div>`
  ).join('');
  searchResults.classList.add('open');
  searchResults.querySelectorAll('.customer-result-item').forEach(item => {
    item.addEventListener('click', () => {
      goToCustomer(item.dataset.cid);
    });
  });
}

// ---------- Bill To month-over-month × commodity breakdown modal (always uses the FULL, unfiltered dataset) ----------
const MONTH_NAMES_FULL = ['','January','February','March','April','May','June','July','August','September','October','November','December'];

// Weight used for Revenue/MT: each order counts at least 35 MT, so a group's divisor is the sum of its orders'
// floored weights (BillWeight) - matching the single-order rows. Falls back to the total if absent.
function revWeightDen(l){ return (l && l.BillWeight != null) ? l.BillWeight : Math.max((l && l.Weight) || 0, 35); }
function fmtRate(n){
  if(!isFinite(n)) return '$0.00';
  return '$' + n.toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2});
}

// Ratio metrics (Revenue/Distance, Revenue/Tonne, etc.) can't be summed across cells the way the
// other metrics are — a quarter's revenue-per-mile is (quarter's total revenue) / (quarter's total
// miles), not the sum of three monthly per-mile rates. getMetricValue() computes these fresh from
// whichever cell's already-correct raw Revenue/Fuel/Weight/BilledMiles sums are passed in, so it's
// always correct regardless of what time period or grouping that cell represents.
function getMetricValue(cell, met){
  if(!met.ratio) return cell[met.key];
  const num = cell[met.ratio.num] || 0;
  let den = cell[met.ratio.den] || 0;
  if(met.ratio.den === 'BilledMiles') den = convertDistance(den);
  if(met.ratio.den === 'Weight') den = revWeightDen(cell); // Revenue/MT: 35 MT floor applies per order (BillWeight), not to the total
  return den > 0 ? num / den : 0;
}

const YOY_METRICS = [
  {key:'Orders', label:'Orders', shortLabel:'Orders', fmt:(v)=>fmtNum(v)},
  {key:'Weight', label:'Weight', shortLabel:'Weight', fmt:(v)=>fmtWeight(v)},
  {key:'AvgWeight', label:'Avg Weight', shortLabel:'Avg Wt', ratio:{num:'Weight', den:'Orders'}, fmt:(v)=>fmtAvgWeight(v)}, // true weights, no 35 MT floor
  {key:'BilledMiles', label: distanceUnitLabel(), shortLabel: distanceUnitLabel(), fmt:(v)=>fmtDistance(v)},
  {key:'Revenue', label:'Revenue', shortLabel:'Rev', fmt:(v)=>fmtMoney(v)},
  {key:'Fuel', label:'Fuel', shortLabel:'Fuel', fmt:(v)=>fmtMoney(v)},
  {key:'Acc', label:'Accessorials', shortLabel:'Access.', fmt:(v)=>fmtMoney(v)},
  {key:'TaxOut', label:'Revenue (Tax Out)', shortLabel:'Rev Tax Out', fmt:(v)=>fmtMoney(v)},
  {key:'STax', label:'Sales Tax', shortLabel:'Sales Tax', fmt:(v)=>fmtMoney(v)},
  {key:'TotalRevenue', label:'Total Revenue', shortLabel:'Total Rev', fmt:(v)=>fmtMoney(v)},
  {key:'RevenuePerDistance', label:'Revenue / ' + distanceUnitShortSingular(), shortLabel:'Rev / ' + distanceUnitShortSingular(), ratio:{num:'Revenue', den:'BilledMiles'}, fmt:(v)=>fmtRate(v)},
  {key:'RevenuePerTonne', label:'Revenue / MT', shortLabel:'Rev / MT', ratio:{num:'Revenue', den:'Weight'}, fmt:(v)=>fmtRate(v)},
  {key:'TotalRevenuePerDistance', label:'Total Revenue / ' + distanceUnitShortSingular(), shortLabel:'Total Rev / ' + distanceUnitShortSingular(), ratio:{num:'TotalRevenue', den:'BilledMiles'}, fmt:(v)=>fmtRate(v)},
  {key:'TotalRevenuePerTonne', label:'Total Revenue / MT', shortLabel:'Total Rev / MT', ratio:{num:'TotalRevenue', den:'Weight'}, fmt:(v)=>fmtRate(v)},
];
let yoySelectedMetrics = new Set(YOY_METRICS.map(m => m.key));
let yoyState = null; // {billTo, entityType, entityId, entityLabel, years, byMonthYear}
let yoyViewMode = 'full'; // 'full' = all 12 months, 'ytd' = like-for-like through the latest actual month of data
let yoyGroupBy = 'month'; // 'month' or 'quarter' — calendar quarters, Q1 = Jan-Mar (year starts in January)
const QUARTER_MONTHS = {1:[1,2,3], 2:[4,5,6], 3:[7,8,9], 4:[10,11,12]};

// Sums an array of pivot cells (month or quarter cells) into one combined cell, including their
// nested byCommodity/byOrigin breakdowns — used for quarter grouping and reused by the grand total.
function combineCells(cells){
  const out = {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0, TotalRevenue:0, byCommodity:{}, byOrigin:{}, originByBillTo:{}, byBillTo:{}, commodityByOrigin:{}};
  cells.forEach(cell => {
    if(!cell) return;
    out.Orders += cell.Orders; out.Revenue += cell.Revenue; out.Weight += cell.Weight; out.BillWeight += (cell.BillWeight||0);
    out.Fuel += (cell.Fuel||0); out.Acc += (cell.Acc||0); out.TaxOut += (cell.TaxOut||0); out.STax += (cell.STax||0); out.BilledMiles += (cell.BilledMiles||0);
    Object.entries(cell.byCommodity || {}).forEach(([code, v]) => {
      if(!out.byCommodity[code]) out.byCommodity[code] = {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
      out.byCommodity[code].Orders += v.Orders; out.byCommodity[code].Revenue += v.Revenue;
      out.byCommodity[code].Weight += v.Weight; out.byCommodity[code].BillWeight += (v.BillWeight||0); out.byCommodity[code].Fuel += (v.Fuel||0); out.byCommodity[code].Acc += (v.Acc||0); out.byCommodity[code].TaxOut += (v.TaxOut||0); out.byCommodity[code].STax += (v.STax||0);
      out.byCommodity[code].BilledMiles += (v.BilledMiles||0);
    });
    Object.entries(cell.byBillTo || {}).forEach(([bt, v]) => {
      if(!out.byBillTo[bt]) out.byBillTo[bt] = {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
      out.byBillTo[bt].Orders += v.Orders; out.byBillTo[bt].Revenue += v.Revenue;
      out.byBillTo[bt].Weight += v.Weight; out.byBillTo[bt].BillWeight += (v.BillWeight||0); out.byBillTo[bt].Fuel += (v.Fuel||0); out.byBillTo[bt].Acc += (v.Acc||0); out.byBillTo[bt].TaxOut += (v.TaxOut||0); out.byBillTo[bt].STax += (v.STax||0);
      out.byBillTo[bt].BilledMiles += (v.BilledMiles||0);
    });
    Object.entries(cell.byOrigin || {}).forEach(([id, v]) => {
      if(!out.byOrigin[id]) out.byOrigin[id] = {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
      out.byOrigin[id].Orders += v.Orders; out.byOrigin[id].Revenue += v.Revenue;
      out.byOrigin[id].Weight += v.Weight; out.byOrigin[id].BillWeight += (v.BillWeight||0); out.byOrigin[id].Fuel += (v.Fuel||0); out.byOrigin[id].Acc += (v.Acc||0); out.byOrigin[id].TaxOut += (v.TaxOut||0); out.byOrigin[id].STax += (v.STax||0);
      out.byOrigin[id].BilledMiles += (v.BilledMiles||0);
    });
    Object.entries(cell.originByBillTo || {}).forEach(([bt, origins]) => {
      if(!out.originByBillTo[bt]) out.originByBillTo[bt] = {};
      Object.entries(origins).forEach(([id, v]) => {
        if(!out.originByBillTo[bt][id]) out.originByBillTo[bt][id] = {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
        const t = out.originByBillTo[bt][id];
        t.Orders += v.Orders; t.Revenue += v.Revenue; t.Weight += v.Weight; t.BillWeight += (v.BillWeight||0);
        t.Fuel += (v.Fuel||0); t.Acc += (v.Acc||0); t.TaxOut += (v.TaxOut||0); t.STax += (v.STax||0); t.BilledMiles += (v.BilledMiles||0);
      });
    });
    Object.entries(cell.commodityByOrigin || {}).forEach(([code, origins]) => {
      if(!out.commodityByOrigin[code]) out.commodityByOrigin[code] = {};
      Object.entries(origins).forEach(([id, v]) => {
        if(!out.commodityByOrigin[code][id]) out.commodityByOrigin[code][id] = {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
        const t = out.commodityByOrigin[code][id];
        t.Orders += v.Orders; t.Revenue += v.Revenue; t.Weight += v.Weight; t.BillWeight += (v.BillWeight||0);
        t.Fuel += (v.Fuel||0); t.Acc += (v.Acc||0); t.TaxOut += (v.TaxOut||0); t.STax += (v.STax||0); t.BilledMiles += (v.BilledMiles||0);
      });
    });
  });
  out.TotalRevenue = out.Revenue + out.Fuel;
  return out;
}

function buildYoyPivot(rows){
  const years = Array.from(new Set(rows.map(r => r.Year))).sort();
  const byMonthYear = {};
  const emptyCell = () => ({Orders:0,Revenue:0,Weight:0, BillWeight:0,Fuel:0, Acc: 0, TaxOut: 0, STax: 0,BilledMiles:0,TotalRevenue:0, byCommodity:{}, byOrigin:{}, originByBillTo:{}, byBillTo:{}, commodityByOrigin:{}});
  for(let m=1; m<=12; m++){ byMonthYear[m] = {}; years.forEach(y => byMonthYear[m][y] = emptyCell()); }
  rows.forEach(r => {
    if(!byMonthYear[r.Month]) byMonthYear[r.Month] = {};
    if(!byMonthYear[r.Month][r.Year]) byMonthYear[r.Month][r.Year] = emptyCell();
    const cell = byMonthYear[r.Month][r.Year];
    cell.Orders += r.Orders; cell.Revenue += r.Revenue; cell.Weight += r.Weight; cell.BillWeight += (r.BillWeight||0); cell.Fuel += (r.Fuel||0); cell.Acc += (r.Acc||0); cell.TaxOut += (r.TaxOut||0); cell.STax += (r.STax||0); cell.BilledMiles += (r.BilledMiles||0);
    const code = r.CommodityCode || 'UNKNOWN';
    if(!cell.byCommodity[code]) cell.byCommodity[code] = {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
    cell.byCommodity[code].Orders += r.Orders;
    cell.byCommodity[code].Revenue += r.Revenue;
    cell.byCommodity[code].Weight += r.Weight; cell.byCommodity[code].BillWeight += (r.BillWeight||0);
    cell.byCommodity[code].Fuel += (r.Fuel||0); cell.byCommodity[code].Acc += (r.Acc||0); cell.byCommodity[code].TaxOut += (r.TaxOut||0); cell.byCommodity[code].STax += (r.STax||0);
    cell.byCommodity[code].BilledMiles += (r.BilledMiles||0);
    if(r.BillTo){
      const btFlat = r.BillTo;
      if(!cell.byBillTo[btFlat]) cell.byBillTo[btFlat] = {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
      cell.byBillTo[btFlat].Orders += r.Orders;
      cell.byBillTo[btFlat].Revenue += r.Revenue;
      cell.byBillTo[btFlat].Weight += r.Weight; cell.byBillTo[btFlat].BillWeight += (r.BillWeight||0);
      cell.byBillTo[btFlat].Fuel += (r.Fuel||0); cell.byBillTo[btFlat].Acc += (r.Acc||0); cell.byBillTo[btFlat].TaxOut += (r.TaxOut||0); cell.byBillTo[btFlat].STax += (r.STax||0);
      cell.byBillTo[btFlat].BilledMiles += (r.BilledMiles||0);
    }
    if(r.ShipperID){
      if(!cell.byOrigin[r.ShipperID]) cell.byOrigin[r.ShipperID] = {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
      cell.byOrigin[r.ShipperID].Orders += r.Orders;
      cell.byOrigin[r.ShipperID].Revenue += r.Revenue;
      cell.byOrigin[r.ShipperID].Weight += r.Weight; cell.byOrigin[r.ShipperID].BillWeight += (r.BillWeight||0);
      cell.byOrigin[r.ShipperID].Fuel += (r.Fuel||0); cell.byOrigin[r.ShipperID].Acc += (r.Acc||0); cell.byOrigin[r.ShipperID].TaxOut += (r.TaxOut||0); cell.byOrigin[r.ShipperID].STax += (r.STax||0);
      cell.byOrigin[r.ShipperID].BilledMiles += (r.BilledMiles||0);

      const bt = r.BillTo || 'UNKNOWN';
      if(!cell.originByBillTo[bt]) cell.originByBillTo[bt] = {};
      if(!cell.originByBillTo[bt][r.ShipperID]) cell.originByBillTo[bt][r.ShipperID] = {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
      const btCell = cell.originByBillTo[bt][r.ShipperID];
      btCell.Orders += r.Orders; btCell.Revenue += r.Revenue; btCell.Weight += r.Weight; btCell.BillWeight += (r.BillWeight||0);
      btCell.Fuel += (r.Fuel||0); btCell.Acc += (r.Acc||0); btCell.TaxOut += (r.TaxOut||0); btCell.STax += (r.STax||0); btCell.BilledMiles += (r.BilledMiles||0);

      if(!cell.commodityByOrigin[code]) cell.commodityByOrigin[code] = {};
      if(!cell.commodityByOrigin[code][r.ShipperID]) cell.commodityByOrigin[code][r.ShipperID] = {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
      const coCell = cell.commodityByOrigin[code][r.ShipperID];
      coCell.Orders += r.Orders; coCell.Revenue += r.Revenue; coCell.Weight += r.Weight; coCell.BillWeight += (r.BillWeight||0);
      coCell.Fuel += (r.Fuel||0); coCell.Acc += (r.Acc||0); coCell.TaxOut += (r.TaxOut||0); coCell.STax += (r.STax||0); coCell.BilledMiles += (r.BilledMiles||0);
    }
  });
  for(let m=1; m<=12; m++){
    years.forEach(y => { byMonthYear[m][y].TotalRevenue = byMonthYear[m][y].Revenue + byMonthYear[m][y].Fuel; });
  }
  return { years, byMonthYear };
}

// Collapses raw order-level rows (one row per order) into the {Year,Month,CommodityCode,Orders,Revenue,Weight,Fuel}
// shape buildYoyPivot expects.
function summarizeOrderRows(rawRows){
  const map = new Map();
  rawRows.forEach(r => {
    const shipperKey = r.ShipperID || 'UNKNOWN';
    const key = r.Year + '|' + r.Month + '|' + (r.CommodityCode || 'UNKNOWN') + '|' + shipperKey + '|' + r.BillTo;
    if(!map.has(key)) map.set(key, {Year:r.Year, Month:r.Month, CommodityCode:r.CommodityCode || 'UNKNOWN', ShipperID:r.ShipperID || null, BillTo:r.BillTo, Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0});
    const v = map.get(key);
    v.Orders += 1; v.Revenue += r.Revenue; v.Weight += r.Weight; v.BillWeight += (r.BillWeight||0); v.Fuel += (r.Fuel || 0); v.Acc += (r.Acc || 0); v.TaxOut += (r.TaxOut || 0); v.STax += (r.STax || 0); v.BilledMiles += (r.BilledMiles || 0);
  });
  return Array.from(map.values());
}

// ---------- Origin (shipper) multi-select for breakdown modals ----------
let yoyMode = null;       // 'entity' | 'primary'
let yoyEntityCtx = null;  // {billTo, entityType, entityId} when yoyMode === 'entity'
let yoyAllOriginIds = []; // shipper IDs available for the current breakdown context, before origin filtering
let yoySelectedOriginIds = new Set();
let yoyOriginLabels = {}; // shipperId -> "ID - Name"
let yoyOriginNames = {}; // shipperId -> name only (used for alphabetical sorting)

// Real "today" — Year to Date comparisons are cut off at this exact month/day for every year shown,
// e.g. if today is August 24, YTD includes Jan 1–Aug 24 for 2025, 2026, etc. (true like-for-like).
function getTodayMonthDay(){
  const d = new Date();
  return { month: d.getMonth() + 1, day: d.getDate() };
}
function dayOfRow(r){
  // DateStr is 'YYYY-MM-DD'
  return r.DateStr ? parseInt(r.DateStr.slice(8, 10), 10) : 1;
}

function getYoyRawOrderRows(){
  if(!ALL_ROWS) return null;
  if(yoyMode === 'entity'){
    const { billTo, entityType, entityId } = yoyEntityCtx;
    return ALL_ROWS.filter(r =>
      (billTo === null || r.BillTo === billTo) &&
      (entityType === 'shipper' ? r.ShipperID === entityId : r.ConsigneeID === entityId)
    );
  }
  // primary mode: same scope as the main map's active Bill To / Commodity / Currency filters
  return ALL_ROWS.filter(r =>
    selectedBillTos.has(r.BillTo) &&
    (!isCommodityFiltered() || selectedCommodities.has(r.CommodityCode || 'UNKNOWN')) &&
    (currentCurrency === 'all' || r.Currency === (currentCurrency === 'CAD' ? 'CA$' : 'US$'))
  );
}

function refreshYoyOriginOptions(){
  const container = document.getElementById('yoyOriginOptions');
  const btn = document.getElementById('yoyOriginBtn');
  const rawRows = getYoyRawOrderRows();

  if(rawRows === null){
    yoyAllOriginIds = [];
    yoySelectedOriginIds = new Set();
    container.innerHTML = '<div class="customer-result-empty">Origin filtering needs the original file \u2014 click &ldquo;\u27f3 Load New File&rdquo; and reselect the orders file.</div>';
    btn.disabled = true;
    btn.innerHTML = 'Origin: N/A <span class="caret">\u25be</span>';
    return;
  }
  btn.disabled = false;

  yoyOriginLabels = {};
  yoyOriginNames = {};
  const idSet = new Set();
  rawRows.forEach(r => {
    if(!r.ShipperID) return;
    idSet.add(r.ShipperID);
    yoyOriginLabels[r.ShipperID] = r.Shipper ? (r.Shipper + ' (' + r.ShipperID + ')') : r.ShipperID;
    yoyOriginNames[r.ShipperID] = r.Shipper || r.ShipperID;
  });
  yoyAllOriginIds = Array.from(idSet).sort((a,b) => (yoyOriginNames[a]||a).localeCompare(yoyOriginNames[b]||b));
  yoySelectedOriginIds = new Set(yoyAllOriginIds); // default: all selected

  container.innerHTML = yoyAllOriginIds.map((id, i) => `
    <label class="billto-option">
      <input type="checkbox" data-origin="${i}" checked>
      <span>${yoyOriginLabels[id]}</span>
    </label>
  `).join('');
  container.querySelectorAll('input[type=checkbox]').forEach(cb => {
    cb.addEventListener('change', e => {
      const id = yoyAllOriginIds[parseInt(e.target.dataset.origin)];
      if(e.target.checked) yoySelectedOriginIds.add(id); else yoySelectedOriginIds.delete(id);
      updateYoyOriginButtonLabel();
      recomputeYoyPivot();
      renderYoyTable();
    });
  });
  updateYoyOriginButtonLabel();
}

function updateYoyOriginButtonLabel(){
  const btn = document.getElementById('yoyOriginBtn');
  const n = yoySelectedOriginIds.size;
  let label;
  if(n === yoyAllOriginIds.length) label = 'Origin: All';
  else if(n === 0) label = 'Origin: None';
  else if(n === 1) label = 'Origin: ' + yoyOriginLabels[[...yoySelectedOriginIds][0]];
  else label = 'Origin: ' + n + ' selected';
  btn.innerHTML = label + ' <span class="caret">\u25be</span>';
}

// Modal dropdown panels (Origin, Columns) need to escape the modal box's overflow:hidden clipping,
// which otherwise cuts them off partway down and makes the list impossible to scroll to the bottom.
// Switch them to position:fixed with a viewport-computed position/height whenever opened.
function openModalDropdown(btn, panel){
  const willOpen = !panel.classList.contains('open');
  panel.classList.toggle('open');
  if(!willOpen) return;
  const rect = btn.getBoundingClientRect();
  const maxH = Math.max(120, Math.min(340, window.innerHeight - rect.bottom - 20));
  panel.style.position = 'fixed';
  panel.style.top = (rect.bottom + 6) + 'px';
  panel.style.right = (window.innerWidth - rect.right) + 'px';
  panel.style.left = 'auto';
  panel.style.maxHeight = maxH + 'px';
  panel.style.zIndex = '3100';
}

document.getElementById('yoyOriginBtn').addEventListener('click', () => {
  openModalDropdown(document.getElementById('yoyOriginBtn'), document.getElementById('yoyOriginPanel'));
});
document.getElementById('yoyOriginAllBtn').addEventListener('click', () => {
  yoySelectedOriginIds = new Set(yoyAllOriginIds);
  document.querySelectorAll('#yoyOriginOptions input[type=checkbox]').forEach(cb => cb.checked = true);
  updateYoyOriginButtonLabel();
  recomputeYoyPivot();
  renderYoyTable();
});
document.getElementById('yoyOriginNoneBtn').addEventListener('click', () => {
  yoySelectedOriginIds = new Set();
  document.querySelectorAll('#yoyOriginOptions input[type=checkbox]').forEach(cb => cb.checked = false);
  updateYoyOriginButtonLabel();
  recomputeYoyPivot();
  renderYoyTable();
});
document.addEventListener('click', e => {
  const filterEl = document.getElementById('yoyOriginFilter');
  if(filterEl && !filterEl.contains(e.target)){
    document.getElementById('yoyOriginPanel').classList.remove('open');
  }
});

// Recomputes years/byMonthYear from the raw rows honoring the current origin selection,
// and writes the result into yoyState (used whenever the origin filter changes).
function recomputeYoyPivot(){
  if(!yoyState) return;
  const rawRows = getYoyRawOrderRows();
  if(rawRows === null){
    yoyState.scopedRawRows = null;
    return; // fallback (cbt_month-based) pivot was already computed once and stays as-is
  }
  const originFiltered = (yoySelectedOriginIds.size === yoyAllOriginIds.length)
    ? rawRows
    : rawRows.filter(r => r.ShipperID && yoySelectedOriginIds.has(r.ShipperID));
  yoyState.scopedRawRows = originFiltered; // full (un-day-truncated) scope, reused when toggling Full Year / YTD

  const pivotSource = (yoyViewMode === 'ytd') ? applyYtdDayCutoff(originFiltered) : originFiltered;
  const { years, byMonthYear } = buildYoyPivot(summarizeOrderRows(pivotSource));
  yoyState.years = years;
  yoyState.byMonthYear = byMonthYear;
}

// Trims rows to Jan 1 through today's exact month/day, for every year present — a true like-for-like
// year-to-date window rather than a whole-month approximation.
function applyYtdDayCutoff(rows){
  const { month: tm, day: td } = getTodayMonthDay();
  return rows.filter(r => r.Month < tm || (r.Month === tm && dayOfRow(r) <= td));
}

function showPrimaryBreakdown(){
  yoyMode = 'primary';
  yoyEntityCtx = null;

  const commodityLabelLookup = {};
  (DATA.commodity_list || []).forEach(c => { commodityLabelLookup[c.CommodityCode] = c.CommodityDescription + ' (' + c.CommodityCode + ')'; });

  // Describe the active filter scope in the header
  let btText;
  if(!isBillToFiltered()) btText = 'All Bill To accounts';
  else if(selectedBillTos.size === 0) btText = 'No Bill To selected';
  else if(selectedBillTos.size <= 3) btText = [...selectedBillTos].join(', ');
  else btText = selectedBillTos.size + ' Bill To accounts';

  let commText;
  if(!isCommodityFiltered()) commText = 'all commodities';
  else if(selectedCommodities.size === 0) commText = 'no commodities selected';
  else commText = selectedCommodities.size + ' commodit' + (selectedCommodities.size===1?'y':'ies');

  const currText = currentCurrency === 'all' ? 'all currencies' : (currentCurrency === 'CAD' ? 'CA$' : 'US$');
  const rangeText = dateRangeActive ? (' \u00b7 ' + dateRangeStart + ' to ' + dateRangeEnd) : '';

  document.querySelector('#billtoModalOverlay .modal-eyebrow').textContent = `${btText} \u00b7 ${commText} \u00b7 ${currText}${rangeText}`;
  document.getElementById('billtoModalTitle').textContent = 'Primary Filter Breakdown';

  refreshYoyOriginOptions();

  let years, byMonthYear;
  const rawRows = getYoyRawOrderRows();
  if(rawRows === null){
    // fallback: no row-level data available, use the pre-aggregated (unfiltered-by-origin) tables
    const rows = (DATA.cbt_month || []).filter(r =>
      selectedBillTos.has(r['Bill To']) &&
      (!isCommodityFiltered() || selectedCommodities.has(r.CommodityCode))
    );
    ({ years, byMonthYear } = buildYoyPivot(rows));
    yoyState = { billTo: null, entityType: 'primary', entityId: null, entityLabel: 'Primary Filter', years, byMonthYear, commodityLabelLookup, scopedRawRows: null };
  } else {
    yoyState = { billTo: null, entityType: 'primary', entityId: null, entityLabel: 'Primary Filter', years: [], byMonthYear: {}, commodityLabelLookup, scopedRawRows: null };
    recomputeYoyPivot();
  }
  refreshYoyChartFilters();

  renderYoyColumnOptions();
  renderYoyTable();
  document.getElementById('billtoModalOverlay').style.display = 'flex';
}

function showBillToBreakdown(billTo, entityType, entityId){
  yoyMode = 'entity';
  yoyEntityCtx = { billTo, entityType, entityId };

  const fullAll = (ORIGINAL_DATA_BY_CURRENCY && ORIGINAL_DATA_BY_CURRENCY.all) || DATA_BY_CURRENCY.all;
  const commodityLabelLookup = {};
  (fullAll.commodity_list || []).forEach(c => { commodityLabelLookup[c.CommodityCode] = c.CommodityDescription + ' (' + c.CommodityCode + ')'; });

  const entityLabel = entityType === 'shipper' ? 'Origin' : 'Customer';
  let eyebrowText;
  if(billTo === null){
    const codesLookup = entityType === 'shipper' ? SHIP_BILLTO_CODES : CUST_BILLTO_CODES;
    const allCodes = new Set();
    Object.entries(codesLookup).forEach(([key, codes]) => {
      const [id] = key.split('|~|');
      if(id === entityId) codes.forEach(c => allCodes.add(c));
    });
    eyebrowText = 'Combined \u00b7 all Bill To accounts' + (allCodes.size ? ' \u00b7 ' + Array.from(allCodes).join(', ') : '');
  } else {
    const codesLookup = entityType === 'shipper' ? SHIP_BILLTO_CODES : CUST_BILLTO_CODES;
    const codes = codesLookup[entityId + '|~|' + billTo] || [];
    eyebrowText = billTo + (codes.length ? ' \u00b7 ' + codes.join(', ') : '');
  }
  document.querySelector('#billtoModalOverlay .modal-eyebrow').textContent = eyebrowText;

  const entityRecord = entityType === 'shipper'
    ? (SHIPPERS || []).find(x => x['Shipper ID'] === entityId)
    : (CUSTOMERS || []).find(x => x['Consignee ID'] === entityId);
  if(entityRecord){
    const name = entityType === 'shipper' ? entityRecord.Shipper : entityRecord.Consignee;
    const parts = [name, entityRecord.City, entityRecord.Street].filter(Boolean);
    document.getElementById('billtoModalTitle').textContent = parts.join(', ');
  } else {
    document.getElementById('billtoModalTitle').textContent = entityId;
  }

  refreshYoyOriginOptions();

  let years, byMonthYear;
  const rawRows = getYoyRawOrderRows();
  if(rawRows === null){
    const sourceTable = entityType === 'shipper' ? (fullAll.sbt_month || []) : (fullAll.cbt_month || []);
    const idField = entityType === 'shipper' ? 'Shipper ID' : 'Consignee ID';
    const rows = sourceTable.filter(r => (billTo === null || r['Bill To'] === billTo) && r[idField] === entityId);
    ({ years, byMonthYear } = buildYoyPivot(rows));
    yoyState = { billTo, entityType, entityId, entityLabel, years, byMonthYear, commodityLabelLookup, scopedRawRows: null };
  } else {
    yoyState = { billTo, entityType, entityId, entityLabel, years: [], byMonthYear: {}, commodityLabelLookup, scopedRawRows: null };
    recomputeYoyPivot();
  }
  refreshYoyChartFilters();

  renderYoyColumnOptions();
  renderYoyTable();
  document.getElementById('billtoModalOverlay').style.display = 'flex';
}

function fmtCell(val, fmt){
  const cls = val < 0 ? 'yoy-neg' : '';
  return `<td class="num ${cls}">${fmt(val)}</td>`;
}

function changeCells(prevVal, curVal, fmt){
  const delta = curVal - prevVal;
  const pct = prevVal !== 0 ? (delta / prevVal * 100) : (curVal !== 0 ? Infinity : 0);
  const sign = delta > 0 ? '+' : '';
  const cls = delta > 0 ? 'yoy-pos' : (delta < 0 ? 'yoy-neg' : '');
  const pctText = pct === Infinity ? 'New' : (sign + pct.toFixed(1) + '%');
  return `<td class="num ${cls}">${sign}${fmt(delta)}</td><td class="num ${cls}">${pctText}</td>`;
}

function renderYoyColumnOptions(){
  const container = document.getElementById('yoyColumnOptions');
  container.innerHTML = YOY_METRICS.map((met, i) => `
    <label class="billto-option">
      <input type="checkbox" data-metric="${i}" ${yoySelectedMetrics.has(met.key) ? 'checked' : ''}>
      <span>${met.label}</span>
    </label>
  `).join('');
  container.querySelectorAll('input[type=checkbox]').forEach(cb => {
    cb.addEventListener('change', e => {
      const key = YOY_METRICS[parseInt(e.target.dataset.metric)].key;
      if(e.target.checked) yoySelectedMetrics.add(key); else yoySelectedMetrics.delete(key);
      updateYoyColumnButtonLabel();
      renderYoyTable();
    });
  });
  updateYoyColumnButtonLabel();
}

function updateYoyColumnButtonLabel(){
  const btn = document.getElementById('yoyColumnBtn');
  const n = yoySelectedMetrics.size;
  let label;
  if(n === YOY_METRICS.length) label = 'Columns: All';
  else if(n === 0) label = 'Columns: None';
  else if(n === 1) label = 'Columns: ' + YOY_METRICS.find(m => yoySelectedMetrics.has(m.key)).label;
  else label = 'Columns: ' + n + ' selected';
  btn.innerHTML = label + ' <span class="caret">\u25be</span>';
}

document.getElementById('yoyViewSeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  yoyViewMode = e.target.dataset.view;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  if(yoyState && yoyState.scopedRawRows !== null && yoyState.scopedRawRows !== undefined) recomputeYoyPivot();
  renderYoyTable();
});
document.getElementById('yoyResetOrderBtn').addEventListener('click', () => {
  renderYoyTable();
});
document.getElementById('yoyGroupBySeg').addEventListener('click', e => {
  if(e.target.tagName !== 'BUTTON') return;
  yoyGroupBy = e.target.dataset.group;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  renderYoyTable();
});
document.getElementById('yoyColumnBtn').addEventListener('click', () => {
  openModalDropdown(document.getElementById('yoyColumnBtn'), document.getElementById('yoyColumnPanel'));
});
document.getElementById('yoyColumnAllBtn').addEventListener('click', () => {
  yoySelectedMetrics = new Set(YOY_METRICS.map(m => m.key));
  renderYoyColumnOptions();
  renderYoyTable();
});
document.getElementById('yoyColumnNoneBtn').addEventListener('click', () => {
  yoySelectedMetrics = new Set();
  renderYoyColumnOptions();
  renderYoyTable();
});
document.addEventListener('click', e => {
  const filterEl = document.getElementById('yoyColumnFilter');
  if(filterEl && !filterEl.contains(e.target)){
    document.getElementById('yoyColumnPanel').classList.remove('open');
  }
});

function renderYoyTable(){
  const body = document.getElementById('billtoModalBody');
  if(!yoyState || !yoyState.years.length){
    const msg = yoyState && yoyState.entityType === 'primary'
      ? 'No orders match the current filter selection.'
      : 'No orders found for this customer under this Bill To account.';
    body.innerHTML = `<div class="modal-empty">${msg}</div>`;
    document.getElementById('yoyDateRangeLabel').textContent = '';
    return;
  }
  const { years, byMonthYear } = yoyState;
  const metrics = YOY_METRICS.filter(m => yoySelectedMetrics.has(m.key));
  if(!metrics.length){
    body.innerHTML = '<div class="modal-empty">No columns selected \u2014 pick at least one from the Columns menu above.</div>';
    document.getElementById('yoyDateRangeLabel').textContent = '';
    return;
  }

  const showChange = years.length >= 2;
  const yFirst = years[0], yLast = years[years.length - 1];

  // Year-to-date cutoff. When day-precise data is available (a freshly-loaded file), YTD is trimmed
  // to Jan 1 through TODAY'S exact month/day for every year — a true like-for-like window. Without
  // row-level data (a cache-restored session), fall back to a whole-month approximation instead.
  const hasDayPrecision = !!(yoyState.scopedRawRows && yoyState.scopedRawRows.length);
  let cutoffMonth = 12;
  let cutoffDay = null;
  if(yoyViewMode === 'ytd'){
    if(hasDayPrecision){
      const today = getTodayMonthDay();
      cutoffMonth = today.month;
      cutoffDay = today.day;
    } else {
      cutoffMonth = 0;
      for(let m=1; m<=12; m++){
        const cell = byMonthYear[m] && byMonthYear[m][yLast];
        if(cell && cell.Orders > 0) cutoffMonth = m;
      }
      if(cutoffMonth === 0) cutoffMonth = 12; // no data at all in latest year — fall back to showing everything
    }
  }

  // Show the exact start/end date this table currently represents, for every level (per-entity,
  // per-Bill To, or the primary/global breakdown), regardless of Month vs Quarter grouping.
  const rangeStart = `Jan 1, ${yFirst}`;
  let rangeEnd;
  if(yoyViewMode === 'ytd'){
    rangeEnd = hasDayPrecision
      ? `${MONTH_NAMES_FULL[cutoffMonth]} ${cutoffDay}, ${yLast}`
      : `end of ${MONTH_NAMES_FULL[cutoffMonth]} ${yLast}`;
  } else {
    rangeEnd = `Dec 31, ${yLast}`;
  }
  document.getElementById('yoyDateRangeLabel').textContent = `Showing ${rangeStart} \u2013 ${rangeEnd}`;

  let html = `<div class="yoy-table-wrap"><table class="commodity-table yoy-table"><thead><tr><th>${yoyGroupBy === 'quarter' ? 'Quarter' : 'Month'}</th>`;
  metrics.forEach(met => {
    years.forEach(y => { html += `<th class="num">${met.shortLabel} ${y}</th>`; });
    if(showChange){ html += `<th class="num">${met.shortLabel} +/-</th><th class="num">${met.shortLabel} %</th>`; }
  });
  html += '</tr></thead><tbody>';

  const totalCols = 1 + metrics.reduce((n, met) => n + years.length + (showChange ? 2 : 0), 0);
  let btToggleCounter = 0; // unique key suffix for each collapsible Bill To group, across the whole render

  // Builds the "By Commodity" / "By Origin" side-by-side comparison tables shown when a month row
  // (or the grand Total row) is expanded. cellByYear(y) must return {byCommodity, byOrigin} for that scope.
  function buildBreakdownDetailHtml(cellByYear){
    const commCodes = new Set();
    years.forEach(y => {
      const cell = cellByYear(y);
      if(cell) Object.keys(cell.byCommodity || {}).forEach(code => commCodes.add(code));
    });
    const commodityCellFor = (code, y) => {
      const cell = cellByYear(y);
      const raw = (cell && cell.byCommodity && cell.byCommodity[code]) || {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
      return {Orders:raw.Orders, Revenue:raw.Revenue, Weight:raw.Weight, BillWeight:(raw.BillWeight||0), Fuel:raw.Fuel, Acc: raw.Acc, TaxOut: raw.TaxOut, STax: raw.STax, BilledMiles:raw.BilledMiles||0, TotalRevenue:raw.Revenue + raw.Fuel};
    };
    const sortedCodes = Array.from(commCodes).sort((a,b) => {
      const totalA = years.reduce((s,y) => s + commodityCellFor(a,y).Orders, 0);
      const totalB = years.reduce((s,y) => s + commodityCellFor(b,y).Orders, 0);
      return totalB - totalA;
    });
    const anyCommodityMultiOrigin = sortedCodes.some(code => {
      const origins = new Set();
      years.forEach(y => {
        const cell = cellByYear(y);
        if(cell && cell.commodityByOrigin && cell.commodityByOrigin[code]) Object.keys(cell.commodityByOrigin[code]).forEach(id => origins.add(id));
      });
      return origins.size > 1;
    });

    let detailHtml = '<div class="yoy-commodity-detail">';

    // By Bill To: shown whenever more than one Bill To account contributes to this scope
    // (e.g. the Primary Filter Breakdown, or a customer/origin's "Combined — All Bill To" view).
    const billTosFlat = new Set();
    years.forEach(y => {
      const cell = cellByYear(y);
      if(cell) Object.keys(cell.byBillTo || {}).forEach(bt => billTosFlat.add(bt));
    });
    if(billTosFlat.size > 1){
      const billToCellFor = (bt, y) => {
        const cell = cellByYear(y);
        const raw = (cell && cell.byBillTo && cell.byBillTo[bt]) || {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
        return {Orders:raw.Orders, Revenue:raw.Revenue, Weight:raw.Weight, BillWeight:(raw.BillWeight||0), Fuel:raw.Fuel, Acc: raw.Acc, TaxOut: raw.TaxOut, STax: raw.STax, BilledMiles:raw.BilledMiles||0, TotalRevenue:raw.Revenue + raw.Fuel};
      };
      const sortedBillTosFlat = Array.from(billTosFlat).sort((a,b) => a.localeCompare(b));

      detailHtml += '<div class="yoy-subtable-label">By Bill To</div><div class="yoy-table-wrap"><table class="commodity-table yoy-table yoy-commodity-yoy-table"><thead><tr><th>Bill To</th>';
      metrics.forEach(met => {
        years.forEach(y => { detailHtml += `<th class="num">${met.shortLabel} ${y}</th>`; });
        if(showChange){ detailHtml += `<th class="num">${met.shortLabel} +/-</th><th class="num">${met.shortLabel} %</th>`; }
      });
      detailHtml += '</tr></thead><tbody>';

      sortedBillTosFlat.forEach(bt => {
        detailHtml += `<tr><td>${escDaily(bt)}</td>`;
        metrics.forEach(met => {
          years.forEach(y => {
            const cell = billToCellFor(bt, y);
            const hasData = cell.Orders !== 0 || cell.Revenue !== 0 || cell.Weight !== 0;
            detailHtml += hasData ? fmtCell(getMetricValue(cell, met), met.fmt) : '<td class="num"><span class="yoy-empty">\u2014</span></td>';
          });
          if(showChange){
            const prevCell = billToCellFor(bt, yFirst);
            const curCell = billToCellFor(bt, yLast);
            detailHtml += changeCells(getMetricValue(prevCell, met), getMetricValue(curCell, met), met.fmt);
          }
        });
        detailHtml += '</tr>';
      });

      detailHtml += '<tr class="yoy-total-row"><td>Total</td>';
      metrics.forEach(met => {
        years.forEach(y => { detailHtml += fmtCell(getMetricValue(cellByYear(y), met), met.fmt); });
        if(showChange){ detailHtml += changeCells(getMetricValue(cellByYear(yFirst), met), getMetricValue(cellByYear(yLast), met), met.fmt); }
      });
      detailHtml += '</tr></tbody></table></div>';
    }

    detailHtml += '<div class="yoy-subtable-label">By Commodity (expand for Origin breakdown)</div><div class="yoy-table-wrap"><table class="commodity-table yoy-table yoy-commodity-yoy-table"><thead><tr><th>Commodity</th>';
    metrics.forEach(met => {
      years.forEach(y => { detailHtml += `<th class="num">${met.shortLabel} ${y}</th>`; });
      if(showChange){ detailHtml += `<th class="num">${met.shortLabel} +/-</th><th class="num">${met.shortLabel} %</th>`; }
    });
    detailHtml += '</tr></thead><tbody>';

    sortedCodes.forEach(code => {
      // Which origins shipped this specific commodity?
      const originsForCode = new Set();
      years.forEach(y => {
        const cell = cellByYear(y);
        if(cell && cell.commodityByOrigin && cell.commodityByOrigin[code]) Object.keys(cell.commodityByOrigin[code]).forEach(id => originsForCode.add(id));
      });
      const commodityCellForOrigin = (code, id, y) => {
        const cell = cellByYear(y);
        const raw = (cell && cell.commodityByOrigin && cell.commodityByOrigin[code] && cell.commodityByOrigin[code][id]) || {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
        return {Orders:raw.Orders, Revenue:raw.Revenue, Weight:raw.Weight, BillWeight:(raw.BillWeight||0), Fuel:raw.Fuel, Acc: raw.Acc, TaxOut: raw.TaxOut, STax: raw.STax, BilledMiles:raw.BilledMiles||0, TotalRevenue:raw.Revenue + raw.Fuel};
      };
      const codeHasData = years.some(y => commodityCellFor(code, y).Orders > 0);
      const codeExpandable = codeHasData && originsForCode.size > 0;
      const codeKey = 'comm-' + (btToggleCounter++);

      detailHtml += `<tr class="yoy-month-row${codeExpandable ? ' yoy-month-toggle' : ''}" data-month="${codeExpandable ? codeKey : ''}">`;
      detailHtml += `<td>${codeExpandable ? '<span class="yoy-caret">\u25b8</span> ' : ''}${yoyState.commodityLabelLookup[code] || code}</td>`;
      metrics.forEach(met => {
        years.forEach(y => {
          const cell = commodityCellFor(code, y);
          const hasData = cell.Orders !== 0 || cell.Revenue !== 0 || cell.Weight !== 0;
          detailHtml += hasData ? fmtCell(getMetricValue(cell, met), met.fmt) : '<td class="num"><span class="yoy-empty">\u2014</span></td>';
        });
        if(showChange){
          const prevCell = commodityCellFor(code, yFirst);
          const curCell = commodityCellFor(code, yLast);
          detailHtml += changeCells(getMetricValue(prevCell, met), getMetricValue(curCell, met), met.fmt);
        }
      });
      detailHtml += '</tr>';

      if(codeExpandable){
        const sortedOriginsForCode = Array.from(originsForCode).sort((a,b) => (yoyOriginNames[a]||a).localeCompare(yoyOriginNames[b]||b));
        let codeDetailHtml = '<div class="yoy-commodity-detail"><div class="yoy-table-wrap"><table class="commodity-table yoy-table yoy-commodity-yoy-table"><thead><tr><th>Origin</th>';
        metrics.forEach(met => {
          years.forEach(y => { codeDetailHtml += `<th class="num">${met.shortLabel} ${y}</th>`; });
          if(showChange){ codeDetailHtml += `<th class="num">${met.shortLabel} +/-</th><th class="num">${met.shortLabel} %</th>`; }
        });
        codeDetailHtml += '</tr></thead><tbody>';
        sortedOriginsForCode.forEach(id => {
          codeDetailHtml += `<tr><td>${yoyOriginLabels[id] || id}</td>`;
          metrics.forEach(met => {
            years.forEach(y => {
              const cell = commodityCellForOrigin(code, id, y);
              const hasData = cell.Orders !== 0 || cell.Revenue !== 0 || cell.Weight !== 0;
              codeDetailHtml += hasData ? fmtCell(getMetricValue(cell, met), met.fmt) : '<td class="num"><span class="yoy-empty">\u2014</span></td>';
            });
            if(showChange){
              const prevCell = commodityCellForOrigin(code, id, yFirst);
              const curCell = commodityCellForOrigin(code, id, yLast);
              codeDetailHtml += changeCells(getMetricValue(prevCell, met), getMetricValue(curCell, met), met.fmt);
            }
          });
          codeDetailHtml += '</tr>';
        });
        codeDetailHtml += '<tr class="yoy-total-row"><td>Total</td>';
        metrics.forEach(met => {
          years.forEach(y => { codeDetailHtml += fmtCell(getMetricValue(commodityCellFor(code, y), met), met.fmt); });
          if(showChange){ codeDetailHtml += changeCells(getMetricValue(commodityCellFor(code, yFirst), met), getMetricValue(commodityCellFor(code, yLast), met), met.fmt); }
        });
        codeDetailHtml += '</tr></tbody></table></div></div>';
        detailHtml += `<tr class="yoy-detail-row" data-detail-for="${codeKey}" style="display:none;"><td colspan="${totalCols}">${codeDetailHtml}</td></tr>`;
      }
    });

    detailHtml += '<tr class="yoy-total-row"><td>Total</td>';
    metrics.forEach(met => {
      years.forEach(y => { detailHtml += fmtCell(getMetricValue(cellByYear(y), met), met.fmt); });
      if(showChange){ detailHtml += changeCells(getMetricValue(cellByYear(yFirst), met), getMetricValue(cellByYear(yLast), met), met.fmt); }
    });
    detailHtml += '</tr></tbody></table></div>';

    // Origin breakdown: shown whenever there's actually more than one origin to compare in this
    // scope — whether that's every origin (unfiltered) or a specific subset you've selected.
    // Grouped by Origin first; each origin expands to show its own Bill To breakdown underneath.
    const showOriginTable = yoyAllOriginIds.length > 1;
    if(showOriginTable){
      const originIds = new Set();
      years.forEach(y => {
        const cell = cellByYear(y);
        if(cell) Object.keys(cell.byOrigin || {}).forEach(id => originIds.add(id));
      });
      if(originIds.size){
        const originCellFor = (id, y) => {
          const cell = cellByYear(y);
          const raw = (cell && cell.byOrigin && cell.byOrigin[id]) || {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
          return {Orders:raw.Orders, Revenue:raw.Revenue, Weight:raw.Weight, BillWeight:(raw.BillWeight||0), Fuel:raw.Fuel, Acc: raw.Acc, TaxOut: raw.TaxOut, STax: raw.STax, BilledMiles:raw.BilledMiles||0, TotalRevenue:raw.Revenue + raw.Fuel};
        };
        const originCellForCommodity = (code, id, y) => {
          const cell = cellByYear(y);
          const raw = (cell && cell.commodityByOrigin && cell.commodityByOrigin[code] && cell.commodityByOrigin[code][id]) || {Orders:0, Revenue:0, Weight:0, BillWeight:0, Fuel:0, Acc: 0, TaxOut: 0, STax: 0, BilledMiles:0};
          return {Orders:raw.Orders, Revenue:raw.Revenue, Weight:raw.Weight, BillWeight:(raw.BillWeight||0), Fuel:raw.Fuel, Acc: raw.Acc, TaxOut: raw.TaxOut, STax: raw.STax, BilledMiles:raw.BilledMiles||0, TotalRevenue:raw.Revenue + raw.Fuel};
        };

        // Does any origin here ship more than one commodity worth expanding into?
        const commoditiesPresent = new Set();
        years.forEach(y => {
          const cell = cellByYear(y);
          if(cell) Object.keys(cell.byCommodity || {}).forEach(code => commoditiesPresent.add(code));
        });
        const anyMultiCommodity = commoditiesPresent.size > 1;

        detailHtml += '<div class="yoy-subtable-label">By Origin (expand for Commodity breakdown)</div><div class="yoy-table-wrap"><table class="commodity-table yoy-table yoy-commodity-yoy-table"><thead><tr><th>Origin</th>';
        metrics.forEach(met => {
          years.forEach(y => { detailHtml += `<th class="num">${met.shortLabel} ${y}</th>`; });
          if(showChange){ detailHtml += `<th class="num">${met.shortLabel} +/-</th><th class="num">${met.shortLabel} %</th>`; }
        });
        detailHtml += '</tr></thead><tbody>';

        const sortedOriginIds = Array.from(originIds).sort((a,b) => (yoyOriginNames[a]||a).localeCompare(yoyOriginNames[b]||b));

        sortedOriginIds.forEach(id => {
          // Which commodities did this specific origin ship?
          const codesForOrigin = new Set();
          years.forEach(y => {
            const cell = cellByYear(y);
            if(cell && cell.commodityByOrigin){
              Object.entries(cell.commodityByOrigin).forEach(([code, origins]) => { if(origins[id]) codesForOrigin.add(code); });
            }
          });
          const originHasData = years.some(y => originCellFor(id, y).Orders > 0);
          const expandable = originHasData && codesForOrigin.size > 0;
          const originKey = 'orig-' + (btToggleCounter++);

          detailHtml += `<tr class="yoy-month-row${expandable ? ' yoy-month-toggle' : ''}" data-month="${expandable ? originKey : ''}">`;
          detailHtml += `<td>${expandable ? '<span class="yoy-caret">\u25b8</span> ' : ''}${yoyOriginLabels[id] || id}</td>`;
          metrics.forEach(met => {
            years.forEach(y => {
              const cell = originCellFor(id, y);
              const hasData = cell.Orders !== 0 || cell.Revenue !== 0 || cell.Weight !== 0;
              detailHtml += hasData ? fmtCell(getMetricValue(cell, met), met.fmt) : '<td class="num"><span class="yoy-empty">\u2014</span></td>';
            });
            if(showChange){
              const prevCell = originCellFor(id, yFirst);
              const curCell = originCellFor(id, yLast);
              detailHtml += changeCells(getMetricValue(prevCell, met), getMetricValue(curCell, met), met.fmt);
            }
          });
          detailHtml += '</tr>';

          if(expandable){
            const sortedCodesForOrigin = Array.from(codesForOrigin).sort((a,b) => {
              const ta = years.reduce((s,y) => s + originCellForCommodity(a, id, y).Orders, 0);
              const tb = years.reduce((s,y) => s + originCellForCommodity(b, id, y).Orders, 0);
              return tb - ta;
            });
            let originDetailHtml = '<div class="yoy-commodity-detail"><div class="yoy-table-wrap"><table class="commodity-table yoy-table yoy-commodity-yoy-table"><thead><tr><th>Commodity</th>';
            metrics.forEach(met => {
              years.forEach(y => { originDetailHtml += `<th class="num">${met.shortLabel} ${y}</th>`; });
              if(showChange){ originDetailHtml += `<th class="num">${met.shortLabel} +/-</th><th class="num">${met.shortLabel} %</th>`; }
            });
            originDetailHtml += '</tr></thead><tbody>';
            sortedCodesForOrigin.forEach(code => {
              originDetailHtml += `<tr><td>${yoyState.commodityLabelLookup[code] || code}</td>`;
              metrics.forEach(met => {
                years.forEach(y => {
                  const cell = originCellForCommodity(code, id, y);
                  const hasData = cell.Orders !== 0 || cell.Revenue !== 0 || cell.Weight !== 0;
                  originDetailHtml += hasData ? fmtCell(getMetricValue(cell, met), met.fmt) : '<td class="num"><span class="yoy-empty">\u2014</span></td>';
                });
                if(showChange){
                  const prevCell = originCellForCommodity(code, id, yFirst);
                  const curCell = originCellForCommodity(code, id, yLast);
                  originDetailHtml += changeCells(getMetricValue(prevCell, met), getMetricValue(curCell, met), met.fmt);
                }
              });
              originDetailHtml += '</tr>';
            });
            originDetailHtml += '<tr class="yoy-total-row"><td>Total</td>';
            metrics.forEach(met => {
              years.forEach(y => { originDetailHtml += fmtCell(getMetricValue(originCellFor(id, y), met), met.fmt); });
              if(showChange){ originDetailHtml += changeCells(getMetricValue(originCellFor(id, yFirst), met), getMetricValue(originCellFor(id, yLast), met), met.fmt); }
            });
            originDetailHtml += '</tr></tbody></table></div></div>';
            detailHtml += `<tr class="yoy-detail-row" data-detail-for="${originKey}" style="display:none;"><td colspan="${totalCols}">${originDetailHtml}</td></tr>`;
          }
        });

        detailHtml += '<tr class="yoy-total-row"><td>Total</td>';
        metrics.forEach(met => {
          years.forEach(y => { detailHtml += fmtCell(getMetricValue(cellByYear(y), met), met.fmt); });
          if(showChange){ detailHtml += changeCells(getMetricValue(cellByYear(yFirst), met), getMetricValue(cellByYear(yLast), met), met.fmt); }
        });
        detailHtml += '</tr></tbody></table></div>';
      }
    }

    detailHtml += '</div>';
    return detailHtml;
  }

  if(yoyGroupBy === 'quarter'){
    const activeQuarters = [1,2,3,4].filter(q => QUARTER_MONTHS[q][0] <= cutoffMonth);
    activeQuarters.forEach(q => {
      const monthsInQuarter = QUARTER_MONTHS[q].filter(m => m <= cutoffMonth);
      const quarterCellByYear = {};
      years.forEach(y => { quarterCellByYear[y] = combineCells(monthsInQuarter.map(m => byMonthYear[m] && byMonthYear[m][y])); });
      const periodHasData = years.some(y => quarterCellByYear[y].Orders > 0);
      const qKey = 'q' + q;
      html += `<tr class="yoy-month-row${periodHasData ? ' yoy-month-toggle' : ''}" data-month="${qKey}">`;
      html += `<td>${periodHasData ? '<span class="yoy-caret">\u25b8</span> ' : ''}Q${q}</td>`;
      metrics.forEach(met => {
        years.forEach(y => {
          const cell = quarterCellByYear[y];
          const hasData = cell.Orders !== 0 || cell.Revenue !== 0 || cell.Weight !== 0;
          html += hasData ? fmtCell(getMetricValue(cell, met), met.fmt) : '<td class="num"><span class="yoy-empty">\u2014</span></td>';
        });
        if(showChange){
          html += changeCells(getMetricValue(quarterCellByYear[yFirst], met), getMetricValue(quarterCellByYear[yLast], met), met.fmt);
        }
      });
      html += '</tr>';
      if(periodHasData){
        const detailHtml = buildBreakdownDetailHtml(y => quarterCellByYear[y]);
        html += `<tr class="yoy-detail-row" data-detail-for="${qKey}" style="display:none;"><td colspan="${totalCols}">${detailHtml}</td></tr>`;
      }
    });
  } else {
    for(let m=1; m<=cutoffMonth; m++){
      const monthHasData = years.some(y => (byMonthYear[m] && byMonthYear[m][y] && byMonthYear[m][y].Orders > 0));
      html += `<tr class="yoy-month-row${monthHasData ? ' yoy-month-toggle' : ''}" data-month="${m}">`;
      html += `<td>${monthHasData ? '<span class="yoy-caret">\u25b8</span> ' : ''}${MONTH_NAMES_FULL[m]}</td>`;
      metrics.forEach(met => {
        years.forEach(y => {
          const cell = (byMonthYear[m] && byMonthYear[m][y]) || {Orders:0,Revenue:0,Weight:0, BillWeight:0,Fuel:0, Acc: 0, TaxOut: 0, STax: 0,BilledMiles:0,TotalRevenue:0};
          const hasData = cell.Orders !== 0 || cell.Revenue !== 0 || cell.Weight !== 0;
          html += hasData ? fmtCell(getMetricValue(cell, met), met.fmt) : '<td class="num"><span class="yoy-empty">\u2014</span></td>';
        });
        if(showChange){
          const prevCell = (byMonthYear[m] && byMonthYear[m][yFirst]) || {Orders:0,Revenue:0,Weight:0, BillWeight:0,Fuel:0, Acc: 0, TaxOut: 0, STax: 0,BilledMiles:0,TotalRevenue:0};
          const curCell = (byMonthYear[m] && byMonthYear[m][yLast]) || {Orders:0,Revenue:0,Weight:0, BillWeight:0,Fuel:0, Acc: 0, TaxOut: 0, STax: 0,BilledMiles:0,TotalRevenue:0};
          html += changeCells(getMetricValue(prevCell, met), getMetricValue(curCell, met), met.fmt);
        }
      });
      html += '</tr>';

      if(monthHasData){
        const detailHtml = buildBreakdownDetailHtml(y => byMonthYear[m] && byMonthYear[m][y]);
        html += `<tr class="yoy-detail-row" data-detail-for="${m}" style="display:none;"><td colspan="${totalCols}">${detailHtml}</td></tr>`;
      }
    }
  }

  // Grand total row, with its own expandable Commodity/Origin rollup across the whole displayed period.
  const grandCellByYear = {};
  years.forEach(y => {
    const monthCells = [];
    for(let m=1; m<=cutoffMonth; m++){ monthCells.push(byMonthYear[m] && byMonthYear[m][y]); }
    grandCellByYear[y] = combineCells(monthCells);
  });
  const grandHasData = Object.values(grandCellByYear).some(cell => cell.Orders > 0);

  html += `<tr class="yoy-total-row${grandHasData ? ' yoy-month-toggle' : ''}" data-month="total"><td>${grandHasData ? '<span class="yoy-caret">\u25b8</span> ' : ''}Total</td>`;
  metrics.forEach(met => {
    years.forEach(y => { html += fmtCell(getMetricValue(grandCellByYear[y], met), met.fmt); });
    if(showChange){ html += changeCells(getMetricValue(grandCellByYear[yFirst], met), getMetricValue(grandCellByYear[yLast], met), met.fmt); }
  });
  html += '</tr>';
  if(grandHasData){
    const grandDetailHtml = buildBreakdownDetailHtml(y => grandCellByYear[y]);
    html += `<tr class="yoy-detail-row" data-detail-for="total" style="display:none;"><td colspan="${totalCols}">${grandDetailHtml}</td></tr>`;
  }

  html += '</tbody></table></div>';
  if(yoyViewMode === 'ytd'){
    if(hasDayPrecision){
      html += `<div class="yoy-note">Year to Date: showing Jan 1\u2013${MONTH_NAMES_FULL[cutoffMonth]} ${cutoffDay} for every year (today's date), so the current month is compared day-for-day rather than as a full month.</div>`;
    } else {
      html += `<div class="yoy-note">Year to Date: showing Jan\u2013${MONTH_NAMES_FULL[cutoffMonth]} for every year, matching the latest month with data in ${yLast}. (Day-level precision needs the original file \u2014 reload it for an exact day-of-month cutoff.)</div>`;
    }
  } else if(showChange && years.length > 2){
    html += `<div class="yoy-note">+/- and % columns compare ${yFirst} to ${yLast} (earliest vs. latest year with data).</div>`;
  }

  body.innerHTML = html;
  if(yoyChartVisible) renderYoyChart();
}

// ---------- Line chart view: same underlying data as the table, one line per year ----------
let yoyChartVisible = false;
let yoyChartMetricKey = 'Orders';
let yoyChartInstance = null;
const YOY_CHART_COLORS = ['#12233d', '#e8964a', '#3f8f5f', '#c1443f', '#8a93a3', '#6b46c1'];

// Chart-only Bill To / Commodity / Origin filters — independent of the table's Origin filter,
// default to "all selected", and combine freely since they're applied directly to raw order rows.
let yoyChartAllBillTos = [];
let yoyChartSelectedBillTos = new Set();
let yoyChartAllCommodities = [];
let yoyChartSelectedCommodities = new Set();
let yoyChartCommodityLabels = {};
let yoyChartAllOriginIds = [];
let yoyChartSelectedOriginIds = new Set();

function refreshYoyChartFilters(){
  const rawRows = yoyState && yoyState.scopedRawRows;
  const configs = [
    {btn:'yoyChartBillToBtn', options:'yoyChartBillToOptions', label:'Bill To'},
    {btn:'yoyChartCommodityBtn', options:'yoyChartCommodityOptions', label:'Commodity'},
    {btn:'yoyChartOriginBtn', options:'yoyChartOriginOptions', label:'Origin'},
  ];
  if(!rawRows || !rawRows.length){
    yoyChartAllBillTos = []; yoyChartSelectedBillTos = new Set();
    yoyChartAllCommodities = []; yoyChartSelectedCommodities = new Set();
    yoyChartAllOriginIds = []; yoyChartSelectedOriginIds = new Set();
    configs.forEach(c => {
      document.getElementById(c.options).innerHTML = `<div class="customer-result-empty">${c.label} filtering needs the original file \u2014 reload it to enable.</div>`;
      const btn = document.getElementById(c.btn);
      btn.disabled = true;
      btn.innerHTML = `${c.label}: N/A <span class="caret">\u25be</span>`;
    });
    return;
  }
  configs.forEach(c => document.getElementById(c.btn).disabled = false);

  yoyChartAllBillTos = Array.from(new Set(rawRows.map(r => r.BillTo))).sort();
  yoyChartSelectedBillTos.clear(); yoyChartAllBillTos.forEach(id => yoyChartSelectedBillTos.add(id));

  yoyChartCommodityLabels = {};
  rawRows.forEach(r => {
    const code = r.CommodityCode || 'UNKNOWN';
    if(!yoyChartCommodityLabels[code]) yoyChartCommodityLabels[code] = (yoyState.commodityLabelLookup && yoyState.commodityLabelLookup[code]) || code;
  });
  yoyChartAllCommodities = Object.keys(yoyChartCommodityLabels).sort((a,b) => yoyChartCommodityLabels[a].localeCompare(yoyChartCommodityLabels[b]));
  yoyChartSelectedCommodities.clear(); yoyChartAllCommodities.forEach(id => yoyChartSelectedCommodities.add(id));

  yoyChartAllOriginIds = Array.from(new Set(rawRows.filter(r=>r.ShipperID).map(r => r.ShipperID))).sort((a,b) => (yoyOriginNames[a]||a).localeCompare(yoyOriginNames[b]||b));
  yoyChartSelectedOriginIds.clear(); yoyChartAllOriginIds.forEach(id => yoyChartSelectedOriginIds.add(id));

  renderYoyChartFilterOptions('yoyChartBillToOptions', 'yoyChartBillToBtn', yoyChartAllBillTos, yoyChartSelectedBillTos, (id) => id, 'Bill To');
  renderYoyChartFilterOptions('yoyChartCommodityOptions', 'yoyChartCommodityBtn', yoyChartAllCommodities, yoyChartSelectedCommodities, (id) => yoyChartCommodityLabels[id] || id, 'Commodity');
  renderYoyChartFilterOptions('yoyChartOriginOptions', 'yoyChartOriginBtn', yoyChartAllOriginIds, yoyChartSelectedOriginIds, (id) => yoyOriginLabels[id] || id, 'Origin');
}

function renderYoyChartFilterOptions(containerId, btnId, allIds, selectedSet, labelFn, label){
  const container = document.getElementById(containerId);
  container.innerHTML = allIds.map((id, i) => `
    <label class="billto-option">
      <input type="checkbox" data-idx="${i}" checked>
      <span>${labelFn(id)}</span>
    </label>
  `).join('');
  container.querySelectorAll('input[type=checkbox]').forEach(cb => {
    cb.addEventListener('change', e => {
      const id = allIds[parseInt(e.target.dataset.idx)];
      if(e.target.checked) selectedSet.add(id); else selectedSet.delete(id);
      updateYoyChartFilterButtonLabel(btnId, allIds, selectedSet, labelFn, label);
      renderYoyChart();
    });
  });
  updateYoyChartFilterButtonLabel(btnId, allIds, selectedSet, labelFn, label);
}

function updateYoyChartFilterButtonLabel(btnId, allIds, selectedSet, labelFn, label){
  const btn = document.getElementById(btnId);
  const n = selectedSet.size;
  let text;
  if(n === allIds.length) text = `${label}: All`;
  else if(n === 0) text = `${label}: None`;
  else if(n === 1) text = `${label}: ` + labelFn([...selectedSet][0]);
  else text = `${label}: ${n} selected`;
  btn.innerHTML = text + ' <span class="caret">\u25be</span>';
}

document.getElementById('yoyChartBillToBtn').addEventListener('click', () => {
  openModalDropdown(document.getElementById('yoyChartBillToBtn'), document.getElementById('yoyChartBillToPanel'));
});
document.getElementById('yoyChartBillToAllBtn').addEventListener('click', () => {
  yoyChartSelectedBillTos.clear(); yoyChartAllBillTos.forEach(id => yoyChartSelectedBillTos.add(id));
  document.querySelectorAll('#yoyChartBillToOptions input[type=checkbox]').forEach(cb => cb.checked = true);
  updateYoyChartFilterButtonLabel('yoyChartBillToBtn', yoyChartAllBillTos, yoyChartSelectedBillTos, (id) => id, 'Bill To');
  renderYoyChart();
});
document.getElementById('yoyChartBillToNoneBtn').addEventListener('click', () => {
  yoyChartSelectedBillTos.clear();
  document.querySelectorAll('#yoyChartBillToOptions input[type=checkbox]').forEach(cb => cb.checked = false);
  updateYoyChartFilterButtonLabel('yoyChartBillToBtn', yoyChartAllBillTos, yoyChartSelectedBillTos, (id) => id, 'Bill To');
  renderYoyChart();
});

document.getElementById('yoyChartCommodityBtn').addEventListener('click', () => {
  openModalDropdown(document.getElementById('yoyChartCommodityBtn'), document.getElementById('yoyChartCommodityPanel'));
});
document.getElementById('yoyChartCommodityAllBtn').addEventListener('click', () => {
  yoyChartSelectedCommodities.clear(); yoyChartAllCommodities.forEach(id => yoyChartSelectedCommodities.add(id));
  document.querySelectorAll('#yoyChartCommodityOptions input[type=checkbox]').forEach(cb => cb.checked = true);
  updateYoyChartFilterButtonLabel('yoyChartCommodityBtn', yoyChartAllCommodities, yoyChartSelectedCommodities, (id) => yoyChartCommodityLabels[id] || id, 'Commodity');
  renderYoyChart();
});
document.getElementById('yoyChartCommodityNoneBtn').addEventListener('click', () => {
  yoyChartSelectedCommodities.clear();
  document.querySelectorAll('#yoyChartCommodityOptions input[type=checkbox]').forEach(cb => cb.checked = false);
  updateYoyChartFilterButtonLabel('yoyChartCommodityBtn', yoyChartAllCommodities, yoyChartSelectedCommodities, (id) => yoyChartCommodityLabels[id] || id, 'Commodity');
  renderYoyChart();
});

document.getElementById('yoyChartOriginBtn').addEventListener('click', () => {
  openModalDropdown(document.getElementById('yoyChartOriginBtn'), document.getElementById('yoyChartOriginPanel'));
});
document.getElementById('yoyChartOriginAllBtn').addEventListener('click', () => {
  yoyChartSelectedOriginIds.clear(); yoyChartAllOriginIds.forEach(id => yoyChartSelectedOriginIds.add(id));
  document.querySelectorAll('#yoyChartOriginOptions input[type=checkbox]').forEach(cb => cb.checked = true);
  updateYoyChartFilterButtonLabel('yoyChartOriginBtn', yoyChartAllOriginIds, yoyChartSelectedOriginIds, (id) => yoyOriginLabels[id] || id, 'Origin');
  renderYoyChart();
});
document.getElementById('yoyChartOriginNoneBtn').addEventListener('click', () => {
  yoyChartSelectedOriginIds.clear();
  document.querySelectorAll('#yoyChartOriginOptions input[type=checkbox]').forEach(cb => cb.checked = false);
  updateYoyChartFilterButtonLabel('yoyChartOriginBtn', yoyChartAllOriginIds, yoyChartSelectedOriginIds, (id) => yoyOriginLabels[id] || id, 'Origin');
  renderYoyChart();
});

document.addEventListener('click', e => {
  ['yoyChartBillToFilter','yoyChartCommodityFilter','yoyChartOriginFilter'].forEach(fid => {
    const el = document.getElementById(fid);
    if(el && !el.contains(e.target)) document.getElementById(fid.replace('Filter','Panel')).classList.remove('open');
  });
});

function getYoyChartFilteredRawRows(){
  const rawRows = yoyState && yoyState.scopedRawRows;
  if(!rawRows) return null;
  return rawRows.filter(r =>
    (yoyChartSelectedBillTos.size === yoyChartAllBillTos.length || yoyChartSelectedBillTos.has(r.BillTo)) &&
    (yoyChartSelectedCommodities.size === yoyChartAllCommodities.length || yoyChartSelectedCommodities.has(r.CommodityCode || 'UNKNOWN')) &&
    (yoyChartSelectedOriginIds.size === yoyChartAllOriginIds.length || (r.ShipperID && yoyChartSelectedOriginIds.has(r.ShipperID)))
  );
}

function getYoySeriesData(metricKey){
  if(!yoyState || !yoyState.years.length) return {labels:[], series:{}, met:YOY_METRICS[0]};
  const { years } = yoyState;
  const met = YOY_METRICS.find(m => m.key === metricKey) || YOY_METRICS[0];

  const isChartFiltered = yoyState.scopedRawRows && (
    yoyChartSelectedBillTos.size < yoyChartAllBillTos.length ||
    yoyChartSelectedCommodities.size < yoyChartAllCommodities.length ||
    yoyChartSelectedOriginIds.size < yoyChartAllOriginIds.length
  );
  let byMonthYear = yoyState.byMonthYear;
  if(isChartFiltered){
    const filteredRows = getYoyChartFilteredRawRows();
    byMonthYear = buildYoyPivot(summarizeOrderRows(filteredRows)).byMonthYear;
  }

  const hasDayPrecision = !!(yoyState.scopedRawRows && yoyState.scopedRawRows.length);
  let cutoffMonth = 12;
  if(yoyViewMode === 'ytd'){
    if(hasDayPrecision){
      cutoffMonth = getTodayMonthDay().month;
    } else {
      cutoffMonth = 0;
      const yLast = years[years.length - 1];
      for(let m=1; m<=12; m++){ const cell = yoyState.byMonthYear[m] && yoyState.byMonthYear[m][yLast]; if(cell && cell.Orders > 0) cutoffMonth = m; }
      if(cutoffMonth === 0) cutoffMonth = 12;
    }
  }

  const labels = [];
  const series = {};
  years.forEach(y => { series[y] = []; });

  if(yoyGroupBy === 'quarter'){
    const activeQuarters = [1,2,3,4].filter(q => QUARTER_MONTHS[q][0] <= cutoffMonth);
    activeQuarters.forEach(q => {
      labels.push('Q' + q);
      const monthsInQuarter = QUARTER_MONTHS[q].filter(m => m <= cutoffMonth);
      years.forEach(y => {
        const cell = combineCells(monthsInQuarter.map(m => byMonthYear[m] && byMonthYear[m][y]));
        series[y].push(getMetricValue(cell, met));
      });
    });
  } else {
    for(let m=1; m<=cutoffMonth; m++){
      labels.push(MONTH_NAMES_FULL[m].slice(0,3));
      years.forEach(y => {
        const cell = (byMonthYear[m] && byMonthYear[m][y]) || {Orders:0,Revenue:0,Weight:0, BillWeight:0,Fuel:0, Acc: 0, TaxOut: 0, STax: 0,BilledMiles:0,TotalRevenue:0};
        series[y].push(getMetricValue(cell, met));
      });
    }
  }
  return {labels, series, met};
}

function renderYoyChart(){
  const canvas = document.getElementById('yoyChartCanvas');
  if(!canvas || typeof Chart === 'undefined') return;
  const {labels, series, met} = getYoySeriesData(yoyChartMetricKey);
  const years = Object.keys(series);
  const datasets = years.map((y, i) => ({
    label: String(y),
    data: series[y],
    borderColor: YOY_CHART_COLORS[i % YOY_CHART_COLORS.length],
    backgroundColor: YOY_CHART_COLORS[i % YOY_CHART_COLORS.length],
    tension: 0.25,
    pointRadius: 3,
    pointHoverRadius: 5,
  }));
  if(yoyChartInstance){ yoyChartInstance.destroy(); }
  if(!labels.length){ return; }
  yoyChartInstance = new Chart(canvas, {
    type: 'line',
    data: { labels, datasets },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      plugins: {
        legend: { position: 'top', labels: { font: { family: "'Helvetica Neue',Arial,sans-serif" }, boxWidth: 12 } },
        tooltip: {
          callbacks: {
            label: (ctx) => `${ctx.dataset.label}: ${met.fmt(ctx.parsed.y)}`
          }
        }
      },
      scales: {
        y: { beginAtZero: true, ticks: { callback: (v) => met.fmt(v) } },
        x: { grid: { display: false } }
      }
    }
  });
}

function populateYoyChartMetricSelect(){
  const sel = document.getElementById('yoyChartMetricSelect');
  const prevValue = sel.value;
  sel.innerHTML = YOY_METRICS.map(m => `<option value="${m.key}">${m.label}</option>`).join('');
  if(prevValue) sel.value = prevValue;
}
populateYoyChartMetricSelect();
document.getElementById('yoyChartMetricSelect').addEventListener('change', e => {
  yoyChartMetricKey = e.target.value;
  renderYoyChart();
});
document.getElementById('yoyChartToggleBtn').addEventListener('click', () => {
  yoyChartVisible = !yoyChartVisible;
  document.getElementById('yoyChartToolbar').style.display = yoyChartVisible ? 'flex' : 'none';
  document.getElementById('yoyChartContainer').style.display = yoyChartVisible ? 'block' : 'none';
  document.getElementById('billtoModalBody').style.display = yoyChartVisible ? 'none' : 'block';
  document.getElementById('yoyChartToggleBtn').classList.toggle('active', yoyChartVisible);
  if(yoyChartVisible) renderYoyChart();
});

document.addEventListener('click', e => {
  const row = e.target.closest('.popup-billto-clickable');
  if(row && row.dataset.combined === 'true'){
    showBillToBreakdown(null, row.dataset.entityType, row.dataset.entityId);
  } else if(row && row.dataset.billto){
    showBillToBreakdown(row.dataset.billto, row.dataset.entityType, row.dataset.entityId);
  }
});
document.getElementById('billtoModalClose').addEventListener('click', () => {
  document.getElementById('billtoModalOverlay').style.display = 'none';
});
document.getElementById('billtoModalOverlay').addEventListener('click', e => {
  if(e.target.id === 'billtoModalOverlay') document.getElementById('billtoModalOverlay').style.display = 'none';
});
document.getElementById('billtoModalBody').addEventListener('click', e => {
  const th = e.target.closest('.yoy-table thead th');
  if(th){
    sortYoyTable(th);
    return;
  }
  const monthRow = e.target.closest('.yoy-month-toggle');
  if(!monthRow) return;
  const m = monthRow.dataset.month;
  const detailRow = document.querySelector(`.yoy-detail-row[data-detail-for="${m}"]`);
  if(!detailRow) return;
  const isOpen = detailRow.style.display !== 'none';
  detailRow.style.display = isOpen ? 'none' : 'table-row';
  const caret = monthRow.querySelector('.yoy-caret');
  if(caret) caret.textContent = isOpen ? '\u25b8' : '\u25be';
});

// Click any column header in a breakdown table to sort by it. Works generically across the main
// monthly table and the nested Commodity/Origin tables. Month/detail row pairs move together, and
// the Total row always stays pinned to the bottom regardless of sort.
function sortYoyTable(th){
  const table = th.closest('table');
  const theadRow = table.querySelector('thead tr');
  const ths = Array.from(theadRow.children);
  const colIndex = ths.indexOf(th);
  const tbody = table.querySelector('tbody');
  const allRows = Array.from(tbody.children);

  const groups = [];
  for(let i = 0; i < allRows.length; i++){
    const row = allRows[i];
    if(row.classList.contains('yoy-detail-row')) continue; // claimed by its owner row below
    let detail = null;
    if(allRows[i+1] && allRows[i+1].classList.contains('yoy-detail-row')){ detail = allRows[i+1]; }
    groups.push({ row, detail, isTotal: row.classList.contains('yoy-total-row') });
  }
  const dataGroups = groups.filter(g => !g.isTotal);
  const totalGroups = groups.filter(g => g.isTotal);

  const nextDir = th.dataset.sortDir === 'asc' ? 'desc' : 'asc';
  ths.forEach(h => { delete h.dataset.sortDir; h.classList.remove('yoy-sorted-asc','yoy-sorted-desc'); });
  th.dataset.sortDir = nextDir;
  th.classList.add(nextDir === 'asc' ? 'yoy-sorted-asc' : 'yoy-sorted-desc');

  function cellValue(row){
    const cell = row.children[colIndex];
    if(!cell) return '';
    const text = cell.textContent.trim();
    if(text === '\u2014' || text === '') return nextDir === 'asc' ? Infinity : -Infinity; // empty/dash sorts last either direction
    const num = parseFloat(text.replace(/[^0-9.\-]/g, ''));
    return isNaN(num) ? text.toLowerCase() : num;
  }

  dataGroups.sort((a, b) => {
    const va = cellValue(a.row), vb = cellValue(b.row);
    let cmp;
    if(typeof va === 'number' && typeof vb === 'number') cmp = va - vb;
    else cmp = String(va).localeCompare(String(vb));
    return nextDir === 'asc' ? cmp : -cmp;
  });

  tbody.innerHTML = '';
  dataGroups.forEach(g => { tbody.appendChild(g.row); if(g.detail) tbody.appendChild(g.detail); });
  totalGroups.forEach(g => { tbody.appendChild(g.row); if(g.detail) tbody.appendChild(g.detail); });
}

function goToCustomer(consigneeId){
  const entry = custMarkers[consigneeId];
  if(!entry) return;
  // Reset Bill To / Origin / Commodity to their full "all" defaults before showing this customer —
  // otherwise if any of those filters currently excludes this customer, their popup would show
  // zero or partial stats even though they clearly have data (the search itself isn't filtered by
  // these, so a searched-for customer must always be shown with their complete picture). Year/Month/
  // Custom Range and Currency are left exactly as the person set them.
  selectedBillTos = new Set(ALL_BILLTOS);
  comboModeActive = false;
  renderBilltoOptions();
  renderBilltoCombos();
  updateBilltoButtonLabel();
  refreshAvailableCommodities();
  selectedCommodities = new Set(ALL_COMMODITIES);
  renderCommodityOptions();
  updateCommodityButtonLabel();
  refreshAvailableOrigins();
  selectedOrigins = new Set(ALL_ORIGINS);
  renderOriginOptions();
  updateOriginButtonLabel();
  rebuildAll();

  if(!showCustomers){
    showCustomers = true;
    const custToggleEl = document.getElementById('custToggle');
    if (custToggleEl) custToggleEl.classList.add('active');
    applyLayerVisibility();
  }
  map.setView([entry.lat, entry.lon], Math.max(map.getZoom(), 11));
  entry.marker.openPopup();
  searchResults.classList.remove('open');
  searchInput.value = '';
}

searchInput.addEventListener('input', e => renderCustomerSearchResults(e.target.value));
searchInput.addEventListener('focus', e => { if(e.target.value.trim()) renderCustomerSearchResults(e.target.value); });
document.addEventListener('click', e => {
  if(!document.getElementById('customerSearch').contains(e.target)){
    searchResults.classList.remove('open');
  }
});

function switchCurrency(newCurrency){
  currentCurrency = newCurrency;
  DATA = DATA_BY_CURRENCY[currentCurrency];
  rebuildCityRegionLookup();
  rebuildCustomerLookups();
  rebuildShipperLookups();
  // reset Bill To selection to "all accounts available in this currency" and drop any active combo
  ALL_BILLTOS = DATA.bill_to_list || [];
  selectedBillTos = new Set(ALL_BILLTOS);
  comboModeActive = false;
  renderBilltoOptions();
  renderBilltoCombos();
  updateBilltoButtonLabel();
  // reset Commodity selection to "all commodities available under the reset Bill To selection"
  refreshAvailableCommodities();
  renderCommodityOptions();
  updateCommodityButtonLabel();
  refreshAvailableOrigins();
  renderOriginOptions();
  updateOriginButtonLabel();
  rebuildAll();
}

buildCustomersFallback();
buildOriginsFallback();
// Default to "Yesterday" on first load, matching this page's day/week-focused purpose (unlike
// the main Hotspot Map, which defaults to "All Data").
const defaultYesterday = getDateStrOffset(1);
applyCustomDateRange(defaultYesterday, defaultYesterday, 'yesterday');
runGeocoding().then(() => pollForNewGeocodeResults());
}


(function () {
  var btn = document.getElementById('yoyPrintBtn'); if (!btn) return; var oldTitle = '';
  function done() { document.body.classList.remove('printing-breakout'); if (oldTitle) document.title = oldTitle; oldTitle = ''; }
  window.addEventListener('afterprint', done);
  btn.addEventListener('click', function () {
    var t = (document.getElementById('billtoModalTitle') || {}).textContent || 'Breakout'; oldTitle = document.title;
    document.title = 'Breakout - ' + t.trim() + ' - ' + new Date().toISOString().slice(0, 10);
    document.body.classList.add('printing-breakout'); window.print();
  });
})();
</script>
</body>
</html>
