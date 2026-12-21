<?php /* Shared look for the Maintenance reports -- same navy/amber header, Date Selections group, seg buttons and stat bar as the Fuel reports (fuel/broker-chargeback). */ ?>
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

  .controls{display:flex; flex-wrap:wrap; align-items:flex-start; gap:10px; font-family:'Helvetica Neue',Arial,sans-serif;}
  .control-group{
    display:flex; flex-direction:column; align-items:center; gap:5px; padding:6px 10px;
    border:1px solid #33507a; border-radius:8px; background:rgba(28,52,87,.35);
  }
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
  .month-select{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px;
    padding:6px 10px; font-size:11.5px; font-family:'Helvetica Neue',Arial,sans-serif; cursor:pointer; max-width:160px;
  }
  .month-select:disabled{opacity:.45; cursor:not-allowed;}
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
  .pick-btn, .small-btn{
    background:var(--amber); color:#241300; border:none; border-radius:5px; padding:5px 10px;
    font-size:11px; font-weight:700; cursor:pointer; font-family:'Helvetica Neue',Arial,sans-serif;
  }
  .small-btn{background:var(--navy2); color:#d8dee8; padding:5px 8px;}
  .unit-select{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px;
    padding:6px 10px; font-size:11.5px; font-family:'Helvetica Neue',Arial,sans-serif; cursor:pointer; max-width:200px;
  }

  /* This report's stat bar mirrors every $ column in the table below it (Yard/CL/Total
     x Company/Broker/Difference, plus the per-unit-of-fuel rates), so it runs many more
     tiles than the other Fuel reports' stat bars -- tighter padding, a narrower
     min-width and smaller type are what keep all of them on one line instead of
     wrapping or spilling past the window edge. */

  .stat-bar{display:flex; flex-wrap:wrap; gap:0; background:#efece2; border-bottom:1px solid var(--line); font-family:'Helvetica Neue',Arial,sans-serif;}
  .stat{padding:6px 16px; border-right:1px solid var(--line); flex:0 0 auto; min-width:96px;}
  .stat .k{font-size:9px; text-transform:uppercase; letter-spacing:.05em; color:var(--muted); white-space:nowrap;}
  .stat .v{font-size:15px; font-weight:700; color:var(--navy); font-family:'Iowan Old Style',Georgia,serif; white-space:nowrap;}
  .stat .v.flag{color:var(--red);}
  .stat.clickable{cursor:pointer;}
  .stat.clickable:hover{background:#e8e4d8;}
  .stat.clickable.active{box-shadow:inset 0 -3px 0 var(--amber2);}
  .body{flex:1; display:flex; flex-direction:column; min-height:0; background:#fff;}
  .table-search{
    padding:8px 14px; border-bottom:1px solid var(--line); display:flex; gap:8px; flex-wrap:wrap;
    align-items:center; flex-shrink:0; font-family:'Helvetica Neue',Arial,sans-serif;
  }
  .table-search .seg.small button{padding:5px 10px; font-size:10.5px;}
  .table-search .spacer{flex:1;}
  .table-search .count-note{font-size:11px; color:var(--muted);}
  .table-wrap{flex:1; overflow:auto;}
  table{width:100%; border-collapse:collapse; font-size:11.5px; font-family:'Helvetica Neue',Arial,sans-serif;}
  th{
    text-align:right; padding:6px 8px; background:#f6f4ee; color:var(--navy); font-size:9px;
    text-transform:uppercase; letter-spacing:.03em; font-weight:700; position:sticky; top:0; z-index:1;
    border-bottom:1px solid var(--line); white-space:normal; line-height:1.25; vertical-align:bottom;
  }
  th.l, td.l{text-align:left;}
  th[data-sort-key]{cursor:pointer; user-select:none;}
  th[data-sort-key]:hover{background:#efece2;}
  th.sorted{color:var(--amber2);}
  .sort-arrow{display:inline-block; width:9px; margin-left:2px; font-size:9px;}
  td{padding:5px 8px; border-top:1px solid var(--line); text-align:right; white-space:nowrap;}
  tr:hover td{background:#faf8f2;}
  tr.grp-total td{border-top:2px solid var(--navy); font-weight:700; background:#f6f4ee;}
  .empty-state{text-align:center; padding:60px 20px; color:var(--muted); font-size:13px;}
  .text-input{
    background:#0e1a2e; color:#f2ede1; border:1px solid #33507a; border-radius:5px;
    padding:5px 8px; font-size:11.5px; font-family:'Helvetica Neue',Arial,sans-serif; min-width:150px;
  }
  .text-input::placeholder{color:#7f8ba3;}
  .pill{display:inline-block; font-size:10.5px; font-weight:700; padding:2px 8px; border-radius:3px; background:#eef1f3; color:#4b5a6b;}
  .pill.ok{background:#e5f3ec; color:#1f7a4d;}
  .pill.warn{background:#fbf3e1; color:#9c6b12;}
  .pill.bad{background:#fbeae8; color:var(--red);}
  .bar{display:inline-block; vertical-align:middle; width:60px; height:6px; margin-left:6px; background:#ece8dc; border-radius:3px; overflow:hidden;}
  .bar > i{display:block; height:100%; background:var(--green); }
  .bar.warn > i{background:var(--amber2);} .bar.bad > i{background:var(--red);}
  .num-bad{color:var(--red); font-weight:700;}
  .load-error{margin:30px auto; max-width:760px; background:#fbeae8; color:#7a2622; border:1px solid #e3b3af; border-radius:8px; padding:16px 20px; font:13px 'Helvetica Neue',Arial,sans-serif;}
  .columns-popover{position:absolute; top:calc(100% + 6px); right:0; z-index:900; background:#fff; border:1px solid var(--line); border-radius:8px;
    box-shadow:0 6px 20px rgba(18,35,61,0.28); width:210px; max-height:60vh; overflow:auto; padding:6px; font-family:'Helvetica Neue',Arial,sans-serif;}
  .columns-popover label{display:flex; align-items:center; gap:7px; padding:5px 8px; border-radius:5px; cursor:pointer; font-size:12px; color:var(--ink);}
  .columns-popover label:hover{background:#f2f0e8;}
  .columns-popover input{margin:0; cursor:pointer;}
  .columns-popover .cols-reset{padding:4px 8px 2px; font-size:11px;}
  .columns-popover .cols-reset a{color:var(--amber2); cursor:pointer; text-decoration:underline;}
  tr.wo-clk{cursor:pointer;} tr.wo-clk:hover td,tr.wo-clk.wo-on td{background:#f3efe2;}
  tr.wo-detail > td{padding:0; background:#faf8f1; text-align:left;} .wo-box{padding:6px 10px 8px 28px; font-size:11px;}
  .wo-tbl{border-collapse:collapse; width:auto;} .wo-tbl th,.wo-tbl td{padding:3px 10px; border-bottom:1px solid var(--line); white-space:nowrap; text-align:right;} .wo-tbl th.l,.wo-tbl td.l{text-align:left;} .wo-tbl th{font-size:9px; text-transform:uppercase; color:var(--muted); position:static;}
</style>
