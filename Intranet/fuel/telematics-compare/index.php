<?php
/**
 * Fuel vs Telematics -- compares what the Fuel Reporting data says a unit did in a period
 * (dbo.FuelTaxData: miles/km and litres/gallons) against what telematics says it did over
 * the same period: trip distance and ECM fuel from dbo.PNetTruckData, and distance
 * travelled per the GPS odometer in dbo.vGPSPosition. See api/data.php for exactly how each
 * source is rolled up. The page fetches one date range at a time and does its sorting,
 * grouping, unit conversion and variance maths client-side.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('fuel-telematics-compare');

$breadcrumb = '<a href="' . BASE_URL . '/fuel/">Fuel Reporting</a> / Fuel vs Telematics';
$defStart = (new DateTime('first day of last month'))->format('Y-m-d');
$defEnd   = (new DateTime('last day of last month'))->format('Y-m-d');
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Fuel vs Telematics</title>
<style>
  :root{
    --navy:#12233d; --navy2:#1c3457; --paper:#f6f4ee; --ink:#1b2430; --muted:#6b7686;
    --amber:#e8964a; --amber2:#c9762c; --line:#dedad0; --green:#2c6e46; --red:#c1443f;
  }
  *{box-sizing:border-box;}
  html,body{margin:0;padding:0;height:100%;background:var(--paper);font-family:'Iowan Old Style','Georgia',serif;color:var(--ink);}
  #app{display:flex;flex-direction:column;height:100vh;}
  .topbar{background:#17212B;color:#fff;padding:10.5px 24px;flex-shrink:0;display:flex;align-items:baseline;gap:16px;
    font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  .topbar-home{color:#fff;text-decoration:none;font-weight:600;letter-spacing:.01em;}
  .topbar .breadcrumb{color:#C7D2DB;font-size:13px;}
  .topbar .breadcrumb a{color:#C7D2DB;text-decoration:none;}
  .topbar .breadcrumb a:hover{text-decoration:underline;}
  header{padding:14px 20px 12px;background:var(--navy);color:#f2ede1;border-bottom:3px solid var(--amber);}
  .controls{display:flex;flex-wrap:wrap;align-items:flex-start;gap:10px;font-family:'Helvetica Neue',Arial,sans-serif;}
  .control-group{display:flex;flex-direction:column;align-items:center;gap:5px;padding:6px 10px;border:1px solid #33507a;border-radius:8px;background:rgba(28,52,87,.35);}
  .control-group-label{font-size:9px;text-transform:uppercase;letter-spacing:.07em;color:#9aa5bb;white-space:nowrap;text-align:center;}
  .control-group-row{display:flex;align-items:center;gap:8px;flex-wrap:wrap;justify-content:center;}
  .seg{display:flex;border:1px solid #33507a;border-radius:6px;overflow:hidden;}
  .seg button{background:var(--navy2);color:#d8dee8;border:none;padding:6px 12px;font-size:11.5px;cursor:pointer;letter-spacing:.02em;
    font-family:'Helvetica Neue',Arial,sans-serif;border-right:1px solid #33507a;}
  .seg button:last-child{border-right:none;}
  .seg button.active{background:var(--amber);color:#241300;font-weight:700;}
  .seg button:hover:not(.active){background:#243f66;}
  .seg.small button{padding:5px 10px;font-size:10.5px;}
  .date-range-box{display:flex;align-items:center;gap:6px;background:var(--navy2);border:1px solid #33507a;border-radius:6px;padding:5px 8px;}
  .date-input,.num-input{background:#0e1a2e;color:#f2ede1;border:1px solid #33507a;border-radius:5px;padding:4px 6px;font-size:11px;
    font-family:'Helvetica Neue',Arial,sans-serif;color-scheme:dark;}
  .num-input{width:56px;text-align:right;}
  .date-range-sep{color:#9aa5bb;font-size:10.5px;}
  .pick-btn,.small-btn{background:var(--amber);color:#241300;border:none;border-radius:5px;padding:5px 10px;font-size:11px;font-weight:700;cursor:pointer;font-family:'Helvetica Neue',Arial,sans-serif;}
  .small-btn{background:var(--navy2);color:#d8dee8;padding:5px 8px;border:1px solid #33507a;}
  .small-btn:hover{background:#243f66;}
  .unit-select{background:var(--navy2);color:#d8dee8;border:1px solid #33507a;border-radius:6px;padding:6px 10px;font-size:11.5px;
    font-family:'Helvetica Neue',Arial,sans-serif;cursor:pointer;max-width:200px;}
  .chk{display:flex;align-items:center;gap:6px;font-size:11.5px;color:#d8dee8;cursor:pointer;font-family:'Helvetica Neue',Arial,sans-serif;}

  .stat-bar{display:flex;flex-wrap:wrap;gap:0;background:#efece2;border-bottom:1px solid var(--line);font-family:'Helvetica Neue',Arial,sans-serif;}
  .stat{padding:6px 12px;border-right:1px solid var(--line);flex:1 1 auto;min-width:96px;}
  .stat .k{font-size:8.5px;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);white-space:nowrap;}
  .stat .v{font-size:14px;font-weight:700;color:var(--navy);font-family:'Iowan Old Style',Georgia,serif;white-space:nowrap;}
  .stat .v.flag{color:var(--red);}

  .body{flex:1;display:flex;flex-direction:column;min-height:0;background:#fff;}
  .table-search{padding:8px 14px;border-bottom:1px solid var(--line);display:flex;gap:10px;flex-wrap:wrap;align-items:center;flex-shrink:0;font-family:'Helvetica Neue',Arial,sans-serif;}
  .table-search .small-btn{background:#fff;color:var(--navy);border:1px solid var(--line);}
  .table-search .small-btn:hover{background:#f2f0e8;}
  .table-search .note{font-size:11px;color:var(--muted);}
  .table-wrap{flex:1;overflow:auto;}
  table{border-collapse:collapse;font-size:11px;font-family:'Helvetica Neue',Arial,sans-serif;min-width:100%;}
  th{text-align:right;padding:5px 7px;background:#f6f4ee;color:var(--navy);font-size:8.5px;text-transform:uppercase;letter-spacing:.02em;font-weight:700;
    position:sticky;top:0;z-index:2;border-bottom:1px solid var(--line);white-space:normal;line-height:1.25;vertical-align:bottom;cursor:pointer;user-select:none;}
  th:hover{background:#efece2;}
  th.lead{text-align:left;}
  th.sorted{color:var(--amber2);}
  th.grp-src{border-left:2px solid var(--line);}
  td{padding:5px 7px;border-bottom:1px solid #eee9dc;text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums;}
  td.lead{text-align:left;}
  td.grp-src,th.grp-src{border-left:2px solid var(--line);}
  tr.grp-row{cursor:pointer;background:#faf8f2;font-weight:600;}
  tr.grp-row:hover,tr.leaf:hover{background:#f3efe3;}
  tr.child td.lead{padding-left:26px;font-weight:400;}
  tr.child{background:#fffdf8;}
  .chevron{display:inline-block;width:10px;color:var(--amber2);transition:transform .12s;}
  tr.grp-row.open .chevron{transform:rotate(90deg);}
  .bad{color:var(--red);font-weight:700;background:#fbeceb;}
  .na{color:#b3b9c3;}
  .tag{font-size:9px;background:#efece2;border-radius:3px;padding:1px 4px;color:var(--muted);margin-left:4px;}
  tr.leaf,tr.child{cursor:pointer;}
  tr.leaf.open,tr.child.open{background:#fdf1d8;}
  tr.detail-row>td{padding:0;background:#faf8f2;text-align:left;white-space:normal;}
  .detail-wrap{position:sticky;left:0;width:calc(100vw - 24px);max-width:100%;padding:10px 16px 14px 26px;}
  .detail-wrap h4{margin:12px 0 4px;font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:var(--navy);}
  .detail-wrap h4 small{font-weight:400;text-transform:none;letter-spacing:0;color:var(--muted);margin-left:6px;}
  .detail-wrap table{min-width:0;background:#fff;box-shadow:inset 0 0 0 1px var(--line);margin-bottom:4px;}
  .detail-wrap th{position:static;cursor:default;background:#f6f4ee;}
  .detail-wrap th:hover{background:#f6f4ee;}
  .detail-wrap tr.total td{font-weight:700;background:#f6f4ee;border-top:2px solid var(--line);}
  .detail-wrap .recon{font-size:12px;line-height:1.55;color:var(--ink);background:#fff;border:1px solid var(--line);border-radius:6px;padding:8px 12px;font-family:'Helvetica Neue',Arial,sans-serif;}
  .detail-wrap .recon b{color:var(--navy);}
  .detail-wrap .cap{color:var(--red);font-size:11px;}
  .empty,.errbox{padding:28px;text-align:center;color:var(--muted);font-family:'Helvetica Neue',Arial,sans-serif;font-size:13px;}
  .errbox{color:var(--red);}
  .columns-popover{position:absolute;top:calc(100% + 6px);right:0;z-index:900;background:#fff;border:1px solid var(--line);border-radius:8px;
    box-shadow:0 6px 20px rgba(18,35,61,.28);width:230px;padding:6px;max-height:70vh;overflow:auto;}
  .columns-popover label{display:flex;align-items:center;gap:7px;padding:5px 8px;border-radius:5px;cursor:pointer;font-size:12px;color:var(--ink);}
  .columns-popover label:hover{background:#f2f0e8;}
  .columns-popover .divider{height:1px;background:var(--line);margin:4px 2px;}
</style>
<style id="colHideStyle"></style>
</head>
<body>
<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><?= $breadcrumb ?></nav>
  </div>
  <header>
    <div class="controls">
      <div class="control-group">
        <div class="control-group-label">Tax period overlapping</div>
        <div class="control-group-row">
          <div class="date-range-box">
            <input type="date" class="date-input" id="startDate" value="<?= h($defStart) ?>">
            <span class="date-range-sep">to</span>
            <input type="date" class="date-input" id="endDate" value="<?= h($defEnd) ?>">
          </div>
          <button class="pick-btn" id="applyBtn" type="button">Apply</button>
        </div>
        <div class="control-group-row">
          <button class="small-btn" type="button" data-preset="lastMonth">Last month</button>
          <button class="small-btn" type="button" data-preset="thisMonth">This month</button>
          <button class="small-btn" type="button" data-preset="last3">Last 3 months</button>
          <button class="small-btn" type="button" data-preset="ytd">Year to date</button>
        </div>
      </div>
      <div class="control-group">
        <div class="control-group-label">Distance</div>
        <div class="seg" id="distSeg"><button type="button" data-v="mi" class="active">Miles</button><button type="button" data-v="km">Km</button></div>
      </div>
      <div class="control-group">
        <div class="control-group-label">Fuel</div>
        <div class="seg" id="fuelSeg"><button type="button" data-v="G" class="active">Gallons</button><button type="button" data-v="L">Litres</button></div>
      </div>
      <div class="control-group">
        <div class="control-group-label">Unit</div>
        <select class="unit-select" id="unitSel"><option value="">All units</option></select>
      </div>
      <div class="control-group">
        <div class="control-group-label">Owned</div>
        <select class="unit-select" id="ownedSel"><option value="">All</option></select>
      </div>
      <div class="control-group">
        <div class="control-group-label">Unit Status</div>
        <select class="unit-select" id="activeSel"><option value="">Both</option><option value="1">Active</option><option value="0">Inactive</option></select>
      </div>
      <div class="control-group">
        <div class="control-group-label">Flag variances at or above</div>
        <div class="control-group-row">
          <input type="number" class="num-input" id="threshold" value="10" min="0" step="1"><span class="date-range-sep">%</span>
          <label class="chk"><input type="checkbox" id="onlyFlagged"> Only flagged</label>
        </div>
      </div>
      <div class="control-group">
        <div class="control-group-label">GPS odometer</div>
        <label class="chk"><input type="checkbox" id="gpsOn" checked> Include (slower)</label>
      </div>
    </div>
  </header>
  <div class="stat-bar" id="statBar"></div>
  <div class="body" id="ftcBody">
    <div class="table-search">
      <div class="seg small" id="groupSeg"><button type="button" data-g="none" class="active">Unit / Period</button><button type="button" data-g="unit">By Unit</button></div>
      <span class="note" id="note"></span>
      <div style="margin-left:auto;position:relative;display:flex;gap:8px;">
        <button class="small-btn" id="csvBtn" type="button">Export CSV</button>
        <button class="small-btn" id="columnsBtn" type="button">Choose Columns &#9662;</button>
        <div class="columns-popover" id="columnsPopover" style="display:none;"></div>
      </div>
    </div>
    <div class="table-wrap"><div id="tableHost"><div class="empty">Loading&hellip;</div></div></div>
  </div>
</div>
<script>
(function () {
  var API = 'api/data.php';
  var MI = 1.609344;
  var state = { rows: [], gps: true, dist: 'mi', fuel: 'G', group: 'none', sortKey: 'unit', sortDir: 1, open: {}, openRow: {}, detail: {}, loaded: false };

  function esc(s){ return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  function $(id){ return document.getElementById(id); }
  function fmt(n, dp){ return n == null || !isFinite(n) ? null : n.toLocaleString('en-CA', {minimumFractionDigits: dp, maximumFractionDigits: dp}); }
  function ymd(d){ return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }

  // ---- value access per source, in the chosen units -------------------------------------
  function dist(src, r){
    var k = src + (state.dist === 'mi' ? 'Mi' : 'Km');           // fMi / gMi / eMi (or Km)
    return r[k];
  }
  function fuel(src, r){                                         // GPS has no fuel
    return r[src + state.fuel];                                  // fG / fL / tG / tL
  }
  function sum(list, get){
    var s = null;
    list.forEach(function (r) { var v = get(r); if (v != null) s = (s || 0) + v; });
    return s;
  }
  // Sums of two getters over only the rows where BOTH exist, so one source missing a period
  // never makes the other look like a variance.
  function paired(list, g1, g2){
    var a = 0, b = 0, n = 0;
    list.forEach(function (r) { var x = g1(r), y = g2(r); if (x != null && y != null) { a += x; b += y; n++; } });
    return n ? [a, b] : null;
  }
  function diff(list, g1, g2){
    var p = paired(list, g1, g2);
    if (!p) return {d: null, p: null};
    return {d: p[0] - p[1], p: p[1] !== 0 ? (p[0] - p[1]) / p[1] * 100 : null};
  }
  function economy(list, src){
    var p = paired(list, function (r) { return dist(src, r); }, function (r) { return fuel(src, r); });
    if (!p || p[1] <= 0 || p[0] <= 0) return null;
    return (state.dist === 'km' && state.fuel === 'L') ? p[1] / p[0] * 100 : p[0] / p[1];
  }
  function ecoLabel(){
    if (state.dist === 'mi' && state.fuel === 'G') return 'MPG';
    if (state.dist === 'km' && state.fuel === 'L') return 'L/100km';
    return state.dist === 'mi' ? 'mi/L' : 'km/gal';
  }
  var dU = function () { return state.dist === 'mi' ? 'mi' : 'km'; };
  var fU = function () { return state.fuel === 'G' ? 'gal' : 'L'; };

  // ---- columns --------------------------------------------------------------------------
  // kind: 'n' plain number, 'd' signed difference, 'p' percent variance (flaggable)
  var COLS = [
    {key:'trips',  label:function(){return 'Telematics Records Used';}, kind:'i', val:function(l){ return sum(l, function(r){return r.trips;}); }},
    {key:'spanning', label:function(){return 'Records Crossing Month Edge (Excluded)';}, kind:'i', val:function(l){ return sum(l, function(r){return r.spanning;}); }},
    {key:'pings',  label:function(){return 'GPS Pings';},                   kind:'i', val:function(l){ return state.gps ? sum(l, function(r){return r.pings;}) : null; }},
    {key:'fDist',  label:function(){return 'Distance (' + dU() + ') Fuel Rpt';}, kind:'n', src:1, val:function(l){ return sum(l, function(r){return dist('f', r);}); }},
    {key:'gDist',  label:function(){return 'Distance (' + dU() + ') GPS odometer';},  kind:'n', val:function(l){ return sum(l, function(r){return dist('g', r);}); }},
    {key:'eDist',  label:function(){return 'Distance (' + dU() + ') ECM odometer';},  kind:'n', val:function(l){ return sum(l, function(r){return dist('e', r);}); }},
    {key:'tDist',  label:function(){return 'Distance (' + dU() + ') Telematics odometer';}, kind:'n', val:function(l){ return sum(l, function(r){return dist('t', r);}); }},
    {key:'dFT',    label:function(){return 'Fuel Rpt − Tel (' + dU() + ')';}, kind:'d', val:function(l){ return diff(l, function(r){return dist('f', r);}, function(r){return dist('t', r);}).d; }},
    {key:'pFT',    label:function(){return 'Fuel Rpt vs Tel %';}, kind:'p', val:function(l){ return diff(l, function(r){return dist('f', r);}, function(r){return dist('t', r);}).p; }},
    {key:'dFG',    label:function(){return 'Fuel Rpt − GPS (' + dU() + ')';}, kind:'d', val:function(l){ return diff(l, function(r){return dist('f', r);}, function(r){return dist('g', r);}).d; }},
    {key:'pFG',    label:function(){return 'Fuel Rpt vs GPS %';}, kind:'p', val:function(l){ return diff(l, function(r){return dist('f', r);}, function(r){return dist('g', r);}).p; }},
    {key:'dFE',    label:function(){return 'Fuel Rpt − ECM (' + dU() + ')';}, kind:'d', val:function(l){ return diff(l, function(r){return dist('f', r);}, function(r){return dist('e', r);}).d; }},
    {key:'pFE',    label:function(){return 'Fuel Rpt vs ECM %';}, kind:'p', val:function(l){ return diff(l, function(r){return dist('f', r);}, function(r){return dist('e', r);}).p; }},
    {key:'fFuel',  label:function(){return 'Fuel (' + fU() + ') Fuel Rpt';},  kind:'n', src:1, val:function(l){ return sum(l, function(r){return fuel('f', r);}); }},
    {key:'tFuel',  label:function(){return 'Fuel (' + fU() + ') Telematics';}, kind:'n', val:function(l){ return sum(l, function(r){return fuel('t', r);}); }},
    {key:'dupFuel', label:function(){return 'Fuel (' + fU() + ') Duplicate Removed';}, kind:'n', val:function(l){ return sum(l, function(r){ var raw = state.fuel === 'G' ? r.tRawG : r.tRawL, got = fuel('t', r); return raw != null && got != null ? Math.max(0, raw - got) : null; }); }},
    {key:'dFuel',  label:function(){return 'Fuel Rpt − Tel (' + fU() + ')';}, kind:'d', val:function(l){ return diff(l, function(r){return fuel('f', r);}, function(r){return fuel('t', r);}).d; }},
    {key:'pFuel',  label:function(){return 'Fuel Rpt vs Tel %';}, kind:'p', val:function(l){ return diff(l, function(r){return fuel('f', r);}, function(r){return fuel('t', r);}).p; }},
    {key:'ratioFuel', label:function(){return 'Telematics ÷ Fuel Rpt Fuel (×)';}, kind:'e', val:function(l){ var p = paired(l, function(r){return fuel('t', r);}, function(r){return fuel('f', r);}); return p && p[1] > 0 ? p[0] / p[1] : null; }},
    {key:'fEco',   label:function(){return ecoLabel() + ' Fuel Rpt';},  kind:'e', src:1, val:function(l){ return economy(l, 'f'); }},
    {key:'tEco',   label:function(){return ecoLabel() + ' Telematics';}, kind:'e', val:function(l){ return economy(l, 't'); }},
    {key:'dEco',   label:function(){return ecoLabel() + ' Fuel Rpt − Tel';}, kind:'d', val:function(l){ var a = economy(l, 'f'), b = economy(l, 't'); return a != null && b != null ? a - b : null; }},
  ];
  var COL_BY_KEY = {}; COLS.forEach(function (c) { COL_BY_KEY[c.key] = c; });

  var HIDE_KEY = 'fuel-telematics-compare-hidden-columns';
  var hidden = new Set();
  try { var sv = JSON.parse(localStorage.getItem(HIDE_KEY) || '[]'); if (Array.isArray(sv)) hidden = new Set(sv.filter(function (k) { return COL_BY_KEY[k]; })); } catch (e) {}
  function applyHidden(){
    $('colHideStyle').textContent = Array.from(hidden).map(function (k) { return '[data-col="' + k + '"]{display:none;}'; }).join('\n');
    try { localStorage.setItem(HIDE_KEY, JSON.stringify(Array.from(hidden))); } catch (e) {}
  }
  function renderPopover(){
    $('columnsPopover').innerHTML = COLS.map(function (c) {
      return '<label><input type="checkbox" data-k="' + c.key + '"' + (hidden.has(c.key) ? '' : ' checked') + '>' + esc(c.label()) + '</label>';
    }).join('') + '<div class="divider"></div><label><input type="checkbox" id="allCols"> Show all columns</label>';
  }

  // ---- cell formatting ------------------------------------------------------------------
  function threshold(){ var t = parseFloat($('threshold').value); return isFinite(t) ? t : 10; }
  function cellHTML(c, v){
    var cls = c.src ? ' grp-src' : '';
    var attr = ' data-col="' + c.key + '"';
    if (v == null) return '<td class="na' + cls + '"' + attr + '>&mdash;</td>';
    var s, extra = '';
    if (c.kind === 'i') s = fmt(v, 0);
    else if (c.kind === 'n') s = fmt(v, 1);
    else if (c.kind === 'e') s = fmt(v, 2);
    else if (c.kind === 'd') s = (v > 0 ? '+' : '') + fmt(v, c.key === 'dEco' ? 2 : 1);
    else { s = (v > 0 ? '+' : '') + fmt(v, 1) + '%'; if (Math.abs(v) >= threshold()) extra = ' bad'; }
    return '<td class="' + (cls + extra).trim() + '"' + attr + '>' + s + '</td>';
  }
  function flagged(list){
    var t = threshold();
    return COLS.some(function (c) { if (c.kind !== 'p') return false; var v = c.val(list); return v != null && Math.abs(v) >= t; });
  }
  function headHTML(){
    var h = '<tr><th class="lead" data-sort="unit">Unit' + arrow('unit') + '</th><th class="lead" data-sort="period">Period' + arrow('period') + '</th>';
    COLS.forEach(function (c) {
      h += '<th data-col="' + c.key + '" data-sort="' + c.key + '" class="' + (c.src ? 'grp-src ' : '') + (state.sortKey === c.key ? 'sorted' : '') + '">' + esc(c.label()) + arrow(c.key) + '</th>';
    });
    return h + '</tr>';
  }
  function arrow(k){ return state.sortKey === k ? (state.sortDir > 0 ? ' ▲' : ' ▼') : ''; }

  // ---- filtering, sorting ---------------------------------------------------------------
  function visibleRows(){
    var u = $('unitSel').value, o = $('ownedSel').value, only = $('onlyFlagged').checked;
    return state.rows.filter(function (r) {
      if (u && r.unit !== u) return false;
      if (o && (r.owned || '(none)') !== o) return false;
      var act = $('activeSel').value;
      if (act === '1' && r.active === 0) return false;     // no asset row counts as active
      if (act === '0' && r.active !== 0) return false;
      if (only && !flagged([r])) return false;
      return true;
    });
  }
  function unitNum(u){ var n = parseInt(u, 10); return isNaN(n) || String(n) !== String(u).trim() ? Infinity : n; }
  function cmpUnit(a, b){
    var x = unitNum(a), y = unitNum(b);
    if (x !== y) return x < y ? -1 : 1;
    return String(a) < String(b) ? -1 : String(a) > String(b) ? 1 : 0;
  }
  function sortItems(items){      // items: [{unit, start, list}]
    var k = state.sortKey, dir = state.sortDir;
    return items.slice().sort(function (a, b) {
      var c;
      if (k === 'unit') c = cmpUnit(a.unit, b.unit) || (a.start < b.start ? -1 : a.start > b.start ? 1 : 0);
      else if (k === 'period') c = a.start < b.start ? -1 : a.start > b.start ? 1 : cmpUnit(a.unit, b.unit);
      else {
        var va = COL_BY_KEY[k].val(a.list), vb = COL_BY_KEY[k].val(b.list);
        if (COL_BY_KEY[k].kind === 'p' || COL_BY_KEY[k].kind === 'd') { va = va == null ? null : Math.abs(va); vb = vb == null ? null : Math.abs(vb); }
        if (va == null && vb == null) c = 0; else if (va == null) return 1; else if (vb == null) return -1; else c = va - vb;
      }
      return c * dir;
    });
  }

  // ---- render ---------------------------------------------------------------------------
  function rowHTML(item, opts){
    var l = item.list, isGrp = opts.group, cells = COLS.map(function (c) { return cellHTML(c, c.val(l)); }).join('');
    var cls = (isGrp ? 'grp-row' + (state.open[item.unit] ? ' open' : '') : 'leaf' + (state.openRow[l[0].id] ? ' open' : '')) + (opts.child ? ' child' : '');
    var lead, lead2;
    if (isGrp) {
      lead = '<span class="chevron">&#9656;</span> ' + esc(item.unit) + (l[0].owned ? '<span class="tag">' + esc(l[0].owned) + '</span>' : '');
      lead2 = l.length + ' period' + (l.length === 1 ? '' : 's');
    } else {
      var r = l[0];
      lead = opts.child ? '' : esc(r.unit) + (r.owned ? '<span class="tag">' + esc(r.owned) + '</span>' : '');
      lead2 = esc(r.start) + (r.end !== r.start ? ' &rarr; ' + esc(r.end) : '') ;
    }
    return '<tr class="' + cls + '"' + (isGrp ? ' data-unit="' + esc(item.unit) + '"' : ' data-rid="' + l[0].id + '" title="Click to see the records behind this row"') + '><td class="lead">' + lead + '</td><td class="lead">' + lead2 + '</td>' + cells + '</tr>';
  }
  function render(){
    var rows = visibleRows(), host = $('tableHost');
    renderStats(rows);
    if (!state.loaded) return;
    if (!rows.length) { host.innerHTML = '<div class="empty">No fuel tax periods match these filters.</div>'; return; }
    var html = '<table><thead>' + headHTML() + '</thead><tbody>';
    if (state.group === 'unit') {
      var byUnit = {}, order = [];
      rows.forEach(function (r) { if (!byUnit[r.unit]) { byUnit[r.unit] = []; order.push(r.unit); } byUnit[r.unit].push(r); });
      var items = sortItems(order.map(function (u) { return {unit: u, start: byUnit[u][0].start, list: byUnit[u]}; }));
      items.forEach(function (it) {
        html += rowHTML(it, {group: true});
        if (state.open[it.unit]) {
          sortItems(it.list.map(function (r) { return {unit: r.unit, start: r.start, list: [r]}; }).sort(function (a, b) { return a.start < b.start ? -1 : 1; }))
            .forEach(function (ch) { html += rowHTML(ch, {child: true}) + detailRowHTML(ch.list[0]); });
        }
      });
    } else {
      sortItems(rows.map(function (r) { return {unit: r.unit, start: r.start, list: [r]}; })).forEach(function (it) { html += rowHTML(it, {}) + detailRowHTML(it.list[0]); });
    }
    host.innerHTML = html + '</tbody></table>';
  }
  function statTile(k, v, flag){ return '<div class="stat"><div class="k">' + esc(k) + '</div><div class="v' + (flag ? ' flag' : '') + '">' + (v == null ? '&mdash;' : v) + '</div></div>'; }
  function pct(v){ return v == null ? null : (v > 0 ? '+' : '') + fmt(v, 1) + '%'; }
  function renderStats(rows){
    var colv = function (k) { return COL_BY_KEY[k].val(rows); };
    var t = threshold(), flaggedN = rows.filter(function (r) { return flagged([r]); }).length;
    var f = function (v, dp) { return v == null ? null : fmt(v, dp); };
    var ratios = rows.map(function (r) { return COL_BY_KEY.ratioFuel.val([r]); }).filter(function (v) { return v != null && isFinite(v); }).sort(function (a, b) { return a - b; });
    var q = function (p) { if (!ratios.length) return null; var i = (ratios.length - 1) * p, lo = Math.floor(i), hi = Math.ceil(i); return ratios[lo] + (ratios[hi] - ratios[lo]) * (i - lo); };
    $('statBar').innerHTML = [
      statTile('Unit-periods', fmt(rows.length, 0)),
      statTile('Flagged (≥' + t + '%)', fmt(flaggedN, 0), flaggedN > 0),
      statTile('Fuel Rpt dist (' + dU() + ')', f(colv('fDist'), 0)),
      statTile('GPS odometer dist', f(colv('gDist'), 0)),
      statTile('Telematics dist', f(colv('tDist'), 0)),
      statTile('ECM odometer dist', f(colv('eDist'), 0)),
      statTile('Fuel Rpt vs Tel dist', pct(colv('pFT')), Math.abs(colv('pFT') || 0) >= t),
      statTile('Fuel Rpt vs GPS dist', pct(colv('pFG')), Math.abs(colv('pFG') || 0) >= t),
      statTile('Fuel Rpt vs ECM dist', pct(colv('pFE')), Math.abs(colv('pFE') || 0) >= t),
      statTile('Fuel Rpt fuel (' + fU() + ')', f(colv('fFuel'), 0)),
      statTile('Telematics fuel', f(colv('tFuel'), 0)),
      statTile('Tel ÷ Fuel Rpt fuel: median (middle half)', ratios.length ? fmt(q(0.5), 2) + '× (' + fmt(q(0.25), 2) + '–' + fmt(q(0.75), 2) + ')' : null),
      statTile('Fuel Rpt vs Tel fuel', pct(colv('pFuel')), Math.abs(colv('pFuel') || 0) >= t)
    ].join('');
    var noGps = state.gps ? rows.filter(function (r) { return r.gMi == null && r.eMi == null; }).length : null;
    var noTel = rows.filter(function (r) { return !r.trips; }).length;
    var spans = rows.reduce(function (a, r) { return a + (r.spanning || 0); }, 0);
    $('note').textContent = (noTel ? noTel + ' period(s) with no telematics records fully inside the month. ' : '') +
      (spans ? spans + ' record(s) crossing a month edge are excluded. ' : '') + (noGps ? noGps + ' with no GPS odometer data. ' : '') +
      'Variances compare only periods where both sources have data.';
  }


  // ---- drill-down: the records behind one unit/period row --------------------------------
  var GAL = 3.785411784;
  function detailRowHTML(r){
    if (!state.openRow[r.id]) return '';
    var d = state.detail[r.id], body;
    if (!d) body = '<div class="empty">Loading records&hellip;</div>';
    else if (d.error) body = '<div class="errbox">' + esc(d.error) + '</div>';
    else body = detailBody(r, d);
    return '<tr class="detail-row"><td colspan="40"><div class="detail-wrap">' + body + '</div></td></tr>';
  }
  function n1(v, dp){ var s = fmt(v, dp == null ? 1 : dp); return s == null ? '<span class="na">&mdash;</span>' : s; }
  function tbl(heads, rowsHtml, totalHtml){
    return '<table><thead><tr>' + heads.map(function (h) { return '<th' + (h.lead ? ' class="lead"' : '') + '>' + esc(h.t || h) + '</th>'; }).join('') + '</tr></thead><tbody>' + rowsHtml + (totalHtml || '') + '</tbody></table>';
  }
  function detailBody(r, d){
    var km = state.dist === 'km', gal = state.fuel === 'G', conv = km ? MI : 1;
    var du = km ? 'km' : 'mi', fu = gal ? 'gal' : 'L';
    var fRpt = {dist: km ? r.fKm : r.fMi, fuel: gal ? r.fG : r.fL};
    var fv = function (litres) { return litres == null ? null : (gal ? litres / GAL : litres); };
    var pl = 0; d.purchases.forEach(function (p) { pl += p.litres || 0; });
    var pRows = d.purchases.map(function (p) {
      return '<tr><td class="lead">' + esc(p.date) + '</td><td class="lead">' + esc(p.location) + '</td><td>' + n1(fv(p.litres)) + '</td><td>' + n1(p.totalCost, 2) + '</td><td>' + n1(p.costPerLitre, 4) + '</td></tr>';
    }).join('');
    var pTot = '<tr class="total"><td class="lead">Total (' + d.purchases.length + ')</td><td></td><td>' + n1(fv(pl)) + '</td><td></td><td></td></tr>';

    // Telematics records touching the period. Status and credited share come from the API
    // (ftc_resolve_records) so this table and the report's totals can never disagree.
    var STATUS = {used: 'Used', partial: 'Partly new &mdash; counted for its new odometer share', duplicate: 'Duplicate of earlier record(s) &mdash; fuel not counted',
                  crosses: 'Crosses period edge &mdash; excluded'};
    var tRows = d.trips.map(function (t) {
      var oS = km ? t.odoSKm : t.odoS, oE = km ? t.odoEKm : t.odoE, raw = gal ? t.g : t.l;
      var counted = (t.status === 'used' || t.status === 'partial' || t.status === 'duplicate') ? (raw == null ? null : raw * t.share) : null;
      var cls = t.status === 'used' ? '' : (t.status === 'partial' ? ' style="background:#fff6e3"' : ' class="na"');
      return '<tr' + cls + '><td class="lead">' + esc(t.id) + '</td><td class="lead">' + esc(t.start) + '</td><td class="lead">' + esc(t.end) + '</td><td>' + n1(oS) + '</td><td>' + n1(oE) + '</td><td>' + n1(oS != null && oE != null ? oE - oS : null) + '</td><td>' + n1(raw, 2) + '</td><td>' + (t.status === 'crosses' ? '<span class="na">&mdash;</span>' : fmt(t.share * 100, 0) + '%') + '</td><td>' + n1(counted, 2) + '</td><td>' + n1(t.mpg, 2) + '</td><td class="lead">' + (STATUS[t.status] || '') + '</td></tr>';
    }).join('');
    var ts = d.tripSummary, tOS = null, tOE = null, tFuel = gal ? ts.fuelG : ts.fuelL, tRaw = gal ? ts.rawG : ts.rawL;
    var tDistTot = km ? ts.odoKm : ts.odoMi;
    var tTot = '<tr class="total"><td class="lead">Counted (' + ts.used + ' of ' + d.trips.length + ')</td><td></td><td></td><td></td><td></td><td>' + n1(tDistTot) + '</td><td>' + n1(tRaw, 2) + '</td><td></td><td>' + n1(tFuel, 2) + '</td><td></td><td></td></tr>';
    var gMin = null, gMax = null, eMin = null, eMax = null, gSum = 0, pings = 0, firstP = null, lastP = null;
    var c = function (v) { return v == null ? null : v * conv; };
    var gRows = d.gpsDays.map(function (g) {
      pings += g.pings;
      if (g.gpsMin != null) { gMin = gMin == null ? g.gpsMin : Math.min(gMin, g.gpsMin); gMax = gMax == null ? g.gpsMax : Math.max(gMax, g.gpsMax); gSum += g.gpsMax - g.gpsMin; }
      if (g.ecmMin != null) { eMin = eMin == null ? g.ecmMin : Math.min(eMin, g.ecmMin); eMax = eMax == null ? g.ecmMax : Math.max(eMax, g.ecmMax); }
      if (!firstP || g.first < firstP) firstP = g.first;
      if (!lastP || g.last > lastP) lastP = g.last;
      var gd = g.gpsMin != null ? (g.gpsMax - g.gpsMin) * conv : null, ed = g.ecmMin != null ? (g.ecmMax - g.ecmMin) * conv : null;
      return '<tr><td class="lead">' + esc(g.day) + '</td><td>' + fmt(g.pings, 0) + '</td><td class="lead">' + esc(g.first.slice(11)) + '</td><td class="lead">' + esc(g.last.slice(11)) + '</td>' +
        '<td>' + n1(c(g.gpsMin)) + '</td><td>' + n1(c(g.gpsMax)) + '</td><td>' + n1(gd) + '</td><td>' + n1(c(g.ecmMin)) + '</td><td>' + n1(c(g.ecmMax)) + '</td><td>' + n1(ed) + '</td></tr>';
    }).join('');
    var gTot = '<tr class="total"><td class="lead">Period (' + d.gpsDays.length + ' days)</td><td>' + fmt(pings, 0) + '</td><td class="lead">' + esc((firstP || '').slice(5)) + '</td><td class="lead">' + esc((lastP || '').slice(5)) + '</td>' +
      '<td>' + n1(c(gMin)) + '</td><td>' + n1(c(gMax)) + '</td><td>' + n1(gMin == null ? null : (gMax - gMin) * conv) + '</td>' +
      '<td>' + n1(c(eMin)) + '</td><td>' + n1(c(eMax)) + '</td><td>' + n1(eMin == null ? null : (eMax - eMin) * conv) + '</td></tr>';
    var recon = '<div class="recon"><b>' + esc(r.unit) + '</b> &middot; ' + esc(r.start) + ' &rarr; ' + esc(r.end) + '<br>' +
      '<b>Fuel Report</b> (tax record): ' + n1(fRpt.dist) + ' ' + du + ', ' + n1(fRpt.fuel) + ' ' + fu + ' &nbsp;|&nbsp; ' +
      '<b>Purchases listed</b>: ' + n1(fv(pl)) + ' ' + fu + ' in ' + d.purchases.length + ' fill(s) &nbsp;|&nbsp; ' +
      '<b>Telematics</b>: ' + (ts.used ? (tDistTot != null ? n1(tDistTot) + ' ' + du + ' odometer range, ' : '') + n1(tFuel) + ' ' + fu + ' counted (' + n1(tRaw) + ' ' + fu + ' on the records before removing duplicates; ' + ts.used + ' record(s))' : 'no records fully inside the period') + ' &nbsp;|&nbsp; ' +
      '<b>GPS</b>: ' + (gMin != null ? 'odometer ' + n1(c(gMin)) + ' &rarr; ' + n1(c(gMax)) + ' = ' + n1((gMax - gMin) * conv) + ' ' + du + ' (sum of daily changes ' + n1(gSum * conv) + ')' : 'no GPS odometer readings') + ' &nbsp;|&nbsp; <b>ECM</b>: ' + (eMin != null ? 'odometer ' + n1(c(eMin)) + ' &rarr; ' + n1(c(eMax)) + ' = ' + n1((eMax - eMin) * conv) + ' ' + du : 'no ECM odometer readings') + '</div>';
    var cap = function (arr) { return arr.length >= d.cap ? '<span class="cap"> &mdash; showing the first ' + d.cap + ' only</span>' : ''; };
    return recon +
      '<h4>Fuel purchases <small>dbo.FuelDetail &middot; this unit, purchase date within the period</small>' + cap(d.purchases) + '</h4>' +
      (d.purchases.length ? tbl([{t:'Purchased', lead:1}, {t:'Location', lead:1}, 'Fuel (' + fu + ')', 'Total cost', 'Cost / L'], pRows, pTot) : '<div class="empty">No fuel purchases found.' + (d.purchaseDiag ? ' FuelDetail holds ' + fmt(+d.purchaseDiag.N, 0) + ' purchase(s) for unit &ldquo;' + esc(r.unit) + '&rdquo;' + (+d.purchaseDiag.N ? ' dated ' + esc(d.purchaseDiag.MinD) + ' to ' + esc(d.purchaseDiag.MaxD) : '') + (+d.purchaseDiag.trimmedMatch ? '; ' + d.purchaseDiag.trimmedMatch + ' match once spaces are trimmed from the unit number' : '') + '.' : '') + '</div>') +
      '<h4>Telematics records <small>dbo.vTruckData &middot; every record touching the period; only those fully inside it are used, and each is credited just the share of its odometer range not already covered by earlier records</small>' + cap(d.trips) + '</h4>' +
      (d.trips.length ? tbl([{t:'Record id', lead:1}, {t:'Start', lead:1}, {t:'End', lead:1}, 'Odometer start', 'Odometer end', 'Distance (' + du + ')', 'Fuel (' + fu + ') on record', 'Share new', 'Fuel counted (' + fu + ')', 'MPG', {t:'Status', lead:1}], tRows, tTot) : '<div class="empty">No telematics records for this unit in the period.</div>') +
      (state.gps ? '<h4>GPS odometer by day <small>dbo.vGPSPosition &middot; first and last reading each day, shown in ' + du + '</small></h4>' +
      (d.gpsDays.length ? tbl([{t:'Day', lead:1}, 'Pings', {t:'First ping', lead:1}, {t:'Last ping', lead:1}, 'GPS odo start', 'GPS odo end', 'GPS change', 'ECM odo start', 'ECM odo end', 'ECM change'], gRows, gTot) : '<div class="empty">No GPS pings for this unit in the period.</div>') : '');
  }
  function toggleRow(id){
    state.openRow[id] = !state.openRow[id];
    if (state.openRow[id] && !state.detail[id]) {
      var r = state.rows.filter(function (x) { return x.id === id; })[0];
      var url = API + '?mode=detail&unit=' + encodeURIComponent(r.unit) + '&id=' + r.id + '&pstart=' + r.start + '&pend=' + r.end + '&gps=' + (state.gps ? '1' : '0');
      fetch(url, {credentials: 'same-origin'}).then(function (x) { return x.json(); })
        .then(function (d) { state.detail[id] = d.ok ? d : {error: d.error || 'Could not load the records.'}; render(); })
        .catch(function (e) { state.detail[id] = {error: e.message}; render(); });
    }
    render();
  }

  // ---- data -----------------------------------------------------------------------------
  function fillSelect(sel, values, allLabel){
    var cur = sel.value;
    sel.innerHTML = '<option value="">' + allLabel + '</option>' + values.map(function (v) { return '<option value="' + esc(v) + '">' + esc(v) + '</option>'; }).join('');
    sel.value = values.indexOf(cur) >= 0 ? cur : '';
  }
  function load(){
    var host = $('tableHost'); host.innerHTML = '<div class="empty">Loading&hellip; (GPS odometer lookups can take a little while for long ranges)</div>';
    state.loaded = false;
    var gps = $('gpsOn').checked ? '1' : '0';
    var url = API + '?start=' + encodeURIComponent($('startDate').value) + '&end=' + encodeURIComponent($('endDate').value) + '&gps=' + gps;
    fetch(url, {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { host.innerHTML = '<div class="errbox">' + esc(d.error || 'Could not load the report.') + '</div>'; return; }
      state.rows = d.rows; state.gps = d.gps; state.loaded = true; state.open = {}; state.openRow = {}; state.detail = {};
      var units = [], seen = {}, owns = {};
      d.rows.forEach(function (r) { if (!seen[r.unit]) { seen[r.unit] = 1; units.push(r.unit); } owns[r.owned || '(none)'] = 1; });
      units.sort(cmpUnit);
      fillSelect($('unitSel'), units, 'All units');
      fillSelect($('ownedSel'), Object.keys(owns).sort(), 'All');
      render();
    }).catch(function (e) { host.innerHTML = '<div class="errbox">Could not load the report: ' + esc(e.message) + '</div>'; });
  }

  // ---- events ---------------------------------------------------------------------------
  function seg(id, key){
    $(id).addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) return;
      [].forEach.call($(id).children, function (x) { x.classList.toggle('active', x === b); });
      state[key] = b.getAttribute(key === 'group' ? 'data-g' : 'data-v');
      renderPopover(); render();
    });
  }
  seg('distSeg', 'dist'); seg('fuelSeg', 'fuel'); seg('groupSeg', 'group');
  $('applyBtn').addEventListener('click', load);
  $('unitSel').addEventListener('change', render);
  $('ownedSel').addEventListener('change', render);
  $('activeSel').addEventListener('change', render);
  $('onlyFlagged').addEventListener('change', render);
  $('threshold').addEventListener('input', render);
  document.querySelector('.controls').addEventListener('click', function (e) {
    var b = e.target.closest('[data-preset]'); if (!b) return;
    var n = new Date(), s, en;
    switch (b.getAttribute('data-preset')) {
      case 'lastMonth': s = new Date(n.getFullYear(), n.getMonth() - 1, 1); en = new Date(n.getFullYear(), n.getMonth(), 0); break;
      case 'thisMonth': s = new Date(n.getFullYear(), n.getMonth(), 1); en = new Date(n.getFullYear(), n.getMonth() + 1, 0); break;
      case 'last3':     s = new Date(n.getFullYear(), n.getMonth() - 3, 1); en = new Date(n.getFullYear(), n.getMonth(), 0); break;
      default:          s = new Date(n.getFullYear(), 0, 1); en = n;
    }
    $('startDate').value = ymd(s); $('endDate').value = ymd(en); load();
  });
  $('tableHost').addEventListener('click', function (e) {
    var th = e.target.closest('th[data-sort]');
    if (th) {
      var k = th.getAttribute('data-sort');
      if (state.sortKey === k) state.sortDir = -state.sortDir; else { state.sortKey = k; state.sortDir = (k === 'unit' || k === 'period') ? 1 : -1; }
      render(); return;
    }
    var lf = e.target.closest('tr[data-rid]');
    if (lf) { toggleRow(parseInt(lf.getAttribute('data-rid'), 10)); return; }
    var tr = e.target.closest('tr.grp-row');
    if (tr) { var u = tr.getAttribute('data-unit'); state.open[u] = !state.open[u]; render(); }
  });
  $('columnsBtn').addEventListener('click', function (e) {
    e.stopPropagation(); var p = $('columnsPopover'); renderPopover(); p.style.display = p.style.display === 'none' ? '' : 'none';
  });
  $('columnsPopover').addEventListener('click', function (e) { e.stopPropagation(); });
  $('columnsPopover').addEventListener('change', function (e) {
    if (e.target.id === 'allCols') { hidden.clear(); }
    else { var k = e.target.getAttribute('data-k'); if (e.target.checked) hidden.delete(k); else hidden.add(k); }
    applyHidden(); renderPopover();
  });
  document.addEventListener('click', function () { $('columnsPopover').style.display = 'none'; });

  $('csvBtn').addEventListener('click', function () {
    var rows = visibleRows(), out = [];
    var q = function (s) { s = String(s == null ? '' : s); return /[",\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s; };
    var cols = COLS.filter(function (c) { return !hidden.has(c.key); });
    out.push(['Unit', 'Owned', 'Period start', 'Period end'].concat(cols.map(function (c) { return c.label(); })).map(q).join(','));
    sortItems(rows.map(function (r) { return {unit: r.unit, start: r.start, list: [r]}; })).forEach(function (it) {
      var r = it.list[0];
      out.push([r.unit, r.owned, r.start, r.end].concat(cols.map(function (c) { var v = c.val(it.list); return v == null ? '' : Math.round(v * 100) / 100; })).map(q).join(','));
    });
    var a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([out.join('\n')], {type: 'text/csv'}));
    a.download = 'fuel-vs-telematics_' + $('startDate').value + '_' + $('endDate').value + '.csv';
    document.body.appendChild(a); a.click(); a.remove();
  });

  applyHidden(); renderPopover(); load();
})();
</script>
</body>
</html>
