<?php
/**
 * Ontario 511 map -- the tractors and the Ontario 511 information on one map (read-only).
 *   Events and closures, planned roadwork, 511 cameras, truck rest areas, service centres and inspection stations as layers;
 *   tractors from Asset Locations (rows endpoint) coloured by whether an event is on their route ahead.
 * Data: ../asset-locations/index.php?rows=1 (tractors), layers.php and cameras.php in ../asset-locations/ (dbo.Ontario511*, SELECT for report_ro).
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('telematics-511-map');
$breadcrumb = '<a href="' . BASE_URL . '/telematics/">Telematics Reports</a> / Ontario 511 Map';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Ontario 511 Map</title>
<?php require __DIR__ . '/../../maintenance/_style.php'; ?>
<?php require __DIR__ . '/../_filters.php'; ?>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.css" />
<script src="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js"></script>
<style>
  .stat-bar{display:flex; gap:0; background:#efece2; border-bottom:1px solid var(--line, #d7d2c3); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; overflow-x:auto;}
  .stat{padding:6.75px 18px; border-right:1px solid var(--line, #d7d2c3); flex-shrink:0; min-width:110px;}
  .stat .k{font-size:9.5px; text-transform:uppercase; letter-spacing:.07em; color:var(--muted, #6b7686);}
  .stat .v{font-size:16px; font-weight:700; color:var(--navy, #12233d); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;} .stat .v.flag{color:#c0392b;}
  .layers{display:flex; flex-wrap:wrap; gap:4px 12px; font-size:12px; padding:2px 0;} .layers label{display:flex; align-items:center; gap:4px; cursor:pointer; white-space:nowrap;}
  .sw{display:inline-block; width:10px; height:10px; border-radius:2px;}
  .banner{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; background:#fdecea; color:#8a1f12; border-bottom:1px solid #f1b8b0; font-size:12px; padding:6px 16px;} .banner.warn{background:#fff6e0; color:#7a5200; border-color:#ecd49a;}
  #wrap{display:flex; height:calc(100vh - 230px); min-height:420px; width:100%;} #omap{flex:1; height:100%; min-width:0;}
  #side{display:none; width:440px; max-width:60%; flex-shrink:0; background:#fff; border-left:1px solid #d7d2c3; overflow:auto; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; font-size:12px; line-height:1.5; color:#12233d;}
  #wrap.sideopen #side{display:block;} #side .sidehead{display:flex; justify-content:space-between; align-items:center; padding:8px 14px; border-bottom:1px solid #e6e2d6; position:sticky; top:0; background:#fff; font-weight:700; font-size:11px; text-transform:uppercase; letter-spacing:.06em; color:#6b7686;} #sideclose{border:1px solid #c5ccd6; background:#fff; border-radius:6px; font-size:11.5px; padding:2px 10px; cursor:pointer;} #sidebody{padding:10px 14px 16px;} #sidebody a.cb{color:#2e6db4; cursor:pointer; text-decoration:underline;}
  .mk{width:20px; height:20px; border-radius:4px; color:#fff; font:700 11px/20px -apple-system,Segoe UI,Roboto,sans-serif; text-align:center; border:1.5px solid #fff; box-shadow:0 0 3px rgba(0,0,0,.5);}
  .mk.rest{background:#2f8f4e;} .mk.svc{background:#7b4fb0;} .mk.ins{background:#d98a1c;} .mk.cam{background:#5c6773; border-radius:50%; width:14px; height:14px; line-height:12px; font-size:9px;}
  .leaflet-popup-content, .leaflet-tooltip{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; font-size:11.5px; line-height:1.4;} .leaflet-popup-content{margin:10px 14px;}
  .stl{white-space:nowrap;} .leaflet-popup-content a.cb{color:#2e6db4; cursor:pointer; text-decoration:underline;} .pm{color:#6b7686;}
</style>
</head>
<body data-page="ontario-511-map">
<div id="app">
  <div class="topbar"><a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a><nav class="breadcrumb"><?= $breadcrumb ?></nav></div>
  <header id="reportHeader">
    <button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
    </button>
    <div class="controls">
      <div class="control-group"><span class="control-group-label">Layers</span><div class="layers">
        <label><input type="checkbox" id="lTruck" checked> Tractors</label>
        <label><input type="checkbox" id="lEv" checked> <span class="sw" style="background:#c0392b"></span> Closures and incidents</label>
        <label><input type="checkbox" id="lRoad"> <span class="sw" style="background:#d98a1c"></span> Roadwork / construction</label>
        <label><input type="checkbox" id="lPlan"> <span class="sw" style="background:#9aa3ad"></span> Planned roadwork</label>
        <label><input type="checkbox" id="lRest"> <span class="sw" style="background:#2f8f4e"></span> Truck rest areas</label>
        <label><input type="checkbox" id="lSvc"> <span class="sw" style="background:#7b4fb0"></span> Service centres</label>
        <label><input type="checkbox" id="lIns"> <span class="sw" style="background:#d98a1c"></span> Inspection stations</label>
        <label><input type="checkbox" id="lCam"> <span class="sw" style="background:#5c6773"></span> Cameras (zoom in)</label>
      </div></div>
      <div class="control-group"><span class="control-group-label">Duty Status</span><div class="control-group-row"><select id="fDuty" class="unit-select"><option value="">All</option></select></div></div>
      <div class="control-group"><span class="control-group-label">On time</span><div class="control-group-row"><select id="fOt" class="unit-select"><option value="">All</option><option value="ok">On time</option><option value="tight">Tight</option><option value="late">Late</option><option value="risk">Tight or late</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Tractors</span><div class="control-group-row"><select id="fAff" class="unit-select"><option value="">All</option><option value="ev">With an event ahead</option><option value="closed">With a full closure ahead</option><option value="hooked">Hooked to a trailer</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Search</span><div class="control-group-row"><input type="text" id="fQ" class="text-input" style="width:200px" placeholder="unit, driver, place"></div></div>
    </div>
  </header>
  <div class="stat-bar" id="stats"></div>
  <div id="banners"></div>
  <div id="wrap"><div id="omap"></div><aside id="side"><div class="sidehead"><span>Details</span><button type="button" id="sideclose">Close</button></div><div id="sidebody"></div></aside></div>
</div>
<script>
(function () {
  var $ = function (id) { return document.getElementById(id); };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  var AL = '../asset-locations/';
  var T = [], LY = null, em = null, g = {};
  function hav(a, b, c, d) { var R = 6371, p = Math.PI / 180, x = Math.sin((c - a) * p / 2) ** 2 + Math.cos(a * p) * Math.cos(c * p) * Math.sin((d - b) * p / 2) ** 2; return 2 * R * Math.asin(Math.min(1, Math.sqrt(x))); }
  function dutyBase(r) { return String(r.duty || '').replace(/\s+since\s.*$/, '').trim(); }
  function shortAt(s) { var d = new Date(), td = ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); return String(s).replace(/(\d\d-\d\d) (\d\d:\d\d)/g, function (m, a, t) { return a === td ? t : m; }); }

  em = L.map('omap').setView([44.2, -78.5], 7);
  var tl = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { subdomains: 'abc', maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(em);
  ['truck', 'ev', 'road', 'plan', 'rest', 'svc', 'ins', 'cam', 'sel', 'nc', 'hl'].forEach(function (k) { g[k] = L.layerGroup(); });

  function nearestStops(la, lo, n) {
    var all = [];
    (LY.rest || []).forEach(function (s) { all.push({ k: 'Truck rest area', s: s, d: hav(la, lo, s.la, s.lo) }); });
    (LY.service || []).forEach(function (s) { all.push({ k: 'Service centre', s: s, d: hav(la, lo, s.la, s.lo) }); });
    all.sort(function (a, b) { return a.d - b.d; });
    return all.slice(0, n);
  }
  function stopLine(x) {
    var s = x.s, bits = [];
    if (s.park) bits.push(/^(y|yes)$/i.test(s.park) ? 'truck parking' : 'parking ' + s.park); if (s.fuel) bits.push(/^(y|yes)$/i.test(s.fuel) ? 'fuel' : 'fuel ' + s.fuel); if (s.hrs) bits.push(s.hrs); if (s.st && !/^open$/i.test(s.st)) bits.push(s.st);
    return esc(s.n) + ' <span class="pm">(' + esc(s.rd || '') + ', ' + Math.round(x.d) + ' km' + (bits.length ? ', ' + esc(bits.join(', ')) : '') + ')</span>';
  }
  function camName(c) { return (c.rd + ' ' + (/^unknown$/i.test(c.dir) ? '' : c.dir) + ' ' + c.loc).replace(/\s+/g, ' ').trim(); }
  function camHtml(cams) {
    if (!cams.length) return '<br><span class="pm">No cameras nearby.</span>';
    return '<br>' + cams.slice(0, 6).map(function (c) { return (c.url ? '<a href="' + esc(c.url) + '" target="_blank" rel="noopener">' : '') + esc(camName(c)) + (c.url ? '</a>' : '') + (c.d != null ? ' <span class="pm">' + c.d + ' km</span>' : ''); }).join('<br>');
  }
  function loadCams(la, lo, km, box, done) {   // fills the box in the open pop-up (no popup.update(): that re-runs the content and wipes the box)
    fetch(AL + 'cameras.php?lat=' + la + '&lon=' + lo + '&km=' + km, { credentials: 'same-origin' }).then(function (x) { return x.json(); }).then(function (j) {
      box.innerHTML = j.success ? camHtml(j.cameras) : '<br>' + esc(j.error || 'failed'); if (j.success && done) done();
      g.nc.clearLayers(); if (!em.hasLayer(g.nc)) g.nc.addTo(em);   // the cameras as grey dots too, so the list can be closed and the map still shows them
      (j.cameras || []).forEach(function (c) { L.circleMarker([c.la, c.lo], { radius: 5, color: '#fff', weight: 1.5, fillColor: '#5c6773', fillOpacity: 1 }).bindTooltip(camName(c)).bindPopup('<b>Camera</b><br>' + esc(camName(c)) + (c.d != null ? ' <span class="pm">' + c.d + ' km away</span>' : '') + (c.url ? '<br><a href="' + esc(c.url) + '" target="_blank" rel="noopener">Open the camera on 511</a>' : '')).addTo(g.nc); });
    }).catch(function () { box.innerHTML = '<br>The cameras could not be loaded.'; });
  }
  // Details go in a panel beside the map (not a pop-up, which covers the markers). Any layer's bindPopup(content) now fills the panel on click.
  var sideLayer = null;
  function highlight(layer) {   // a yellow ring (or underline, for a road line) on the item whose details are showing
    g.hl.clearLayers(); if (!layer) return;
    if (layer.getLatLng) L.circleMarker(layer.getLatLng(), { radius: 15, color: '#ffd400', weight: 4, fillColor: '#ffd400', fillOpacity: .18, interactive: false }).addTo(g.hl);
    else if (layer.getLatLngs) L.polyline(layer.getLatLngs(), { color: '#ffd400', weight: 14, opacity: .65, interactive: false }).addTo(g.hl);
  }
  function closePanel() { highlight(null); g.nc.clearLayers(); if (sideLayer) { sideLayer.fire('panelclose'); sideLayer = null; } $('wrap').classList.remove('sideopen'); em.invalidateSize(); }
  L.Layer.include({ bindPopup: function (content) { var self = this; this.on('click', function (e) { L.DomEvent.stopPropagation(e); showPanel(typeof content === 'function' ? content(self) : content, self); }); return this; } });
  function showPanel(html, layer) {
    if (sideLayer && sideLayer !== layer) sideLayer.fire('panelclose');
    if (!g.nc.hasLayer(layer)) g.nc.clearLayers();   // the nearby-camera dots belong to the selection; they go when something else is picked
    sideLayer = layer; highlight(layer); var was = $('wrap').classList.contains('sideopen');
    $('sidebody').innerHTML = html; $('side').scrollTop = 0; $('wrap').classList.add('sideopen'); if (!was) em.invalidateSize();
    wirePanel($('sidebody')); layer.fire('panelopen');
  }
  $('sideclose').addEventListener('click', closePanel);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closePanel(); });
  function wirePanel(el) {
    Array.prototype.forEach.call(el.querySelectorAll('a.cb'), function (a) {
      a.addEventListener('click', function (ev) {
        ev.preventDefault(); ev.stopPropagation(); var box = el.querySelector('.camout'); if (!box) return;
        if (a.dataset.done) {   // loaded already: the caret shows or hides the list and the dots
          var hide = box.style.display !== 'none'; box.style.display = hide ? 'none' : ''; a.textContent = (hide ? '\u25B8 ' : '\u25BE ') + a.dataset.label;
          if (hide) em.removeLayer(g.nc); else g.nc.addTo(em); return;
        }
        box.innerHTML = '<br>Loading...';
        loadCams(+a.dataset.la, +a.dataset.lo, +a.dataset.km, box, function () { a.dataset.label = a.textContent; a.dataset.done = '1'; a.textContent = '\u25BE ' + a.dataset.label; });
      });
    });
  }

  function yn(v) { v = String(v == null ? '' : v).trim(); return /^y$/i.test(v) ? 'Yes' : /^n$/i.test(v) ? 'No' : v; }
  function evColor(e) { return !e.cur ? '#9aa3ad' : (e.fc ? '#c0392b' : '#d98a1c'); }
  function drawEvents() {
    g.ev.clearLayers(); g.road.clearLayers(); g.plan.clearLayers();
    var aff = {}; T.forEach(function (r) { (r.evs || []).forEach(function (x) { aff[x.id] = (aff[x.id] || 0) + 1; }); });
    (LY.events || []).forEach(function (e) {
      var grp = !e.cur ? g.plan : (/roadwork/i.test(e.type) && !e.fc ? g.road : g.ev), col = evColor(e), ll = e.pts;
      var near = 0; T.forEach(function (r) { var dm = 1e9; for (var i = 0; i < ll.length; i += Math.max(1, Math.floor(ll.length / 8))) { var d = hav(r.lat, r.lon, ll[i][0], ll[i][1]); if (d < dm) dm = d; } if (dm <= 25) near++; });
      var html = '<b>' + esc(e.road) + (e.fc ? ' - full closure' : '') + '</b><br>' + esc(e.desc || e.type) + (e.lanes && String(e.desc).indexOf(e.lanes) < 0 ? '<br>' + esc(e.lanes) : '') + (e.planned ? '<br><span class="pm">Planned end ' + esc(e.planned.slice(5, 16)) + '</span>' : '') + '<br>' + near + ' tractors within 25 km' + (aff[e.id] ? ', ' + aff[e.id] + ' with this on their route' : '') +
        '<br><a href="#" class="cb" data-la="' + ll[0][0] + '" data-lo="' + ll[0][1] + '" data-km="5">Cameras near this event</a><span class="camout"></span>';
      if (ll.length > 1) L.polyline(ll, { color: col, weight: e.cur ? 6 : 3, opacity: e.cur ? .85 : .6, dashArray: e.cur ? null : '6 6' }).bindPopup(html).addTo(grp);
      L.circleMarker(ll[0], { radius: e.cur ? 7 : 5, color: '#fff', weight: 1.5, fillColor: col, fillOpacity: 1 }).bindPopup(html).addTo(grp);
    });
  }
  function passes(r) {
    var d = $('fDuty').value, o = $('fOt').value, a = $('fAff').value, q = $('fQ').value.trim().toLowerCase();
    if (d && dutyBase(r) !== d) return false;
    if (o === 'risk') { if (r.otCls !== 'tight' && r.otCls !== 'late') return false; } else if (o && r.otCls !== o) return false;
    if (a === 'ev' && !(r.evs && r.evs.length)) return false; if (a === 'closed' && r.routeCls !== 'late') return false; if (a === 'hooked' && !r.with) return false;
    if (q && (r.unit + ' ' + r.place + ' ' + (r.login || '') + ' ' + (r.with || '')).toLowerCase().indexOf(q) < 0) return false;
    return true;
  }
  function truckPopup(r) {
    var st = nearestStops(r.lat, r.lon, 3);
    return '<b>' + esc(r.unit) + '</b>' + (r.login ? ' - ' + esc(shortAt(String(r.login).replace(/ since /, ' '))) : '') + '<br>' + esc(r.place || '') + (r.speed ? ' <span class="pm">(' + Math.round(r.speed) + ' km/h)</span>' : '') +
      (r.duty ? '<br>' + esc(shortAt(r.duty)) : '') + (r.with ? '<br>Hooked to ' + esc(r.with) : '') + (r.next ? '<br>' + esc(r.next) : '') + (r.ontime ? '<br><b style="color:' + (r.otCls === 'late' ? '#c0392b' : r.otCls === 'tight' ? '#8a5314' : '#1f6b3a') + '">' + esc(r.ontime) + '</b>' : '') +
      (r.route ? '<br><b>Route ahead:</b> ' + esc(r.route) : '') + (r.roadc ? '<br><b>Road:</b> ' + esc(r.roadc) : '') +
      '<br><b>Nearest stops:</b><br>' + st.map(function (x) { return '<span class="stl">' + stopLine(x) + '</span>'; }).join('<br>') +
      '<br><a href="#" class="cb" data-la="' + r.lat + '" data-lo="' + r.lon + '" data-km="5">Cameras near this truck</a><span class="camout"></span>';
  }
  function frontTrucks() { g.truck.eachLayer(function (l) { if (l._map && l.bringToFront) l.bringToFront(); }); }   // tractors above the event lines and dots, so they can be clicked
  function drawTrucks() {
    g.truck.clearLayers(); g.sel.clearLayers(); var n = 0, ev = 0, fc = 0, late = 0;
    T.forEach(function (r) {
      if (!passes(r)) return; n++;
      var has = r.evs && r.evs.length, old = r.at && (Date.now() - new Date(String(r.at).replace(' ', 'T')).getTime()) > 3600000;
      if (has) ev++; if (r.routeCls === 'late') fc++; if (r.otCls === 'late') late++;
      var col = has ? '#c0392b' : (old ? '#8a93a0' : '#2e6db4');
      var m = L.circleMarker([r.lat, r.lon], { radius: has ? 8 : 6, color: r.otCls === 'late' ? '#000' : '#fff', weight: r.otCls === 'late' ? 2 : 1.5, fillColor: col, fillOpacity: 1 }).bindTooltip(r.unit).bindPopup(function () { return truckPopup(r); });
      m.on('panelopen', function () { g.sel.clearLayers(); if (r.dla != null) { L.polyline([[r.lat, r.lon], [r.dla, r.dlo]], { color: '#2e6db4', weight: 4, opacity: .9, dashArray: '8 6' }).bindTooltip('Anticipated route to the delivery').addTo(g.sel); L.marker([r.dla, r.dlo]).bindPopup('Delivery<br>' + esc(String(r.next || '').replace(/^Delivering to /, ''))).addTo(g.sel); } });
      m.on('panelclose', function () { g.sel.clearLayers(); });
      m.addTo(g.truck);
    });
    frontTrucks();
    $('stats').innerHTML = [['Tractors shown', n, ''], ['With an event ahead', ev, ev ? 'flag' : ''], ['Full closure ahead', fc, fc ? 'flag' : ''], ['Late', late, late ? 'flag' : ''], ['Events', (LY.events || []).filter(function (e) { return e.cur; }).length, ''], ['Closures', (LY.events || []).filter(function (e) { return e.cur && e.fc; }).length, '']]
      .map(function (x) { return '<div class="stat"><div class="k">' + x[0] + '</div><div class="v ' + x[2] + '">' + x[1] + '</div></div>'; }).join('');
  }
  function stopLayers() {
    (LY.rest || []).forEach(function (s) { L.marker([s.la, s.lo], { icon: L.divIcon({ className: '', html: '<div class="mk rest">P</div>', iconSize: [20, 20] }) }).bindPopup('<b>' + esc(s.n) + '</b><br><span class="stl">' + esc((s.rd + ' ' + s.dir + ' ' + s.loc).trim()) + '</span><br>' + esc([s.type, s.st].filter(Boolean).join(', ')) + (s.hrs ? '<br>Hours: ' + esc(s.hrs) : '') + (s.park ? '<br>Truck parking: ' + esc(yn(s.park)) : '') + (s.fuel ? '<br>Fuel: ' + esc(yn(s.fuel)) : '') + (s.food ? '<br>Food: ' + esc(yn(s.food)) : '') + (s.wc ? '<br>Washrooms: ' + esc(yn(s.wc)) : '') + (s.cm ? '<br><span class="pm">' + esc(s.cm) + '</span>' : '')).addTo(g.rest); });
    (LY.service || []).forEach(function (s) { L.marker([s.la, s.lo], { icon: L.divIcon({ className: '', html: '<div class="mk svc">S</div>', iconSize: [20, 20] }) }).bindPopup('<b>' + esc(s.n) + '</b><br><span class="stl">' + esc(s.rd) + (s.via ? ' (via ' + esc(s.via) + ')' : '') + '</span>' + (s.park ? '<br>Commercial parking: ' + esc(yn(s.park)) : '') + (s.fuel ? '<br>Fuel: ' + esc(yn(s.fuel)) : '') + (s.food ? '<br>Food: ' + esc(yn(s.food)) : '') + (s.am ? '<br>' + esc(s.am) : '') + (s.web ? '<br><a href="' + esc(s.web) + '" target="_blank" rel="noopener">Website</a>' : '')).addTo(g.svc); });
    (LY.inspect || []).forEach(function (s) { L.marker([s.la, s.lo], { icon: L.divIcon({ className: '', html: '<div class="mk ins">I</div>', iconSize: [20, 20] }) }).bindPopup('<b>' + esc(s.n) + '</b><br>' + esc((s.rd + ' ' + s.dir).trim()) + (s.loc ? '<br><span class="stl">' + esc(s.loc) + '</span>' : '') + (s.ct ? '<br>' + esc(s.ct) : '') + '<br><span class="pm">Location only; the 511 feed has no open or closed status.</span>').addTo(g.ins); });
  }
  var camReq = 0;
  function loadCamBox() {
    if (!$('lCam').checked) return;
    if (em.getZoom() < 10) { g.cam.clearLayers(); return; }
    var b = em.getBounds(), mine = ++camReq;
    fetch(AL + 'cameras.php?s=' + b.getSouth() + '&w=' + b.getWest() + '&n=' + b.getNorth() + '&e=' + b.getEast(), { credentials: 'same-origin' }).then(function (x) { return x.json(); }).then(function (j) {
      if (mine !== camReq || !j.success) return; g.cam.clearLayers();
      j.cameras.forEach(function (c) { L.marker([c.la, c.lo], { icon: L.divIcon({ className: '', html: '<div class="mk cam">&#9673;</div>', iconSize: [14, 14] }) }).bindPopup('<b>' + esc((c.rd + ' ' + c.dir).trim()) + '</b><br>' + esc(c.loc) + (c.url ? '<br><a href="' + esc(c.url) + '" target="_blank" rel="noopener">Open the camera</a>' : '')).addTo(g.cam); });
    }).catch(function () {});
  }
  function setLayers() {
    [['lTruck', 'truck'], ['lEv', 'ev'], ['lRoad', 'road'], ['lPlan', 'plan'], ['lRest', 'rest'], ['lSvc', 'svc'], ['lIns', 'ins'], ['lCam', 'cam']].forEach(function (p) { if ($(p[0]).checked) g[p[1]].addTo(em); else em.removeLayer(g[p[1]]); });
    g.sel.addTo(em); g.nc.addTo(em); g.hl.addTo(em); frontTrucks(); loadCamBox();
  }
  ['lTruck', 'lEv', 'lRoad', 'lPlan', 'lRest', 'lSvc', 'lIns', 'lCam'].forEach(function (id) { $(id).addEventListener('change', setLayers); });
  ['fDuty', 'fOt', 'fAff'].forEach(function (id) { $(id).addEventListener('change', drawTrucks); }); $('fQ').addEventListener('input', drawTrucks);
  em.on('moveend', loadCamBox);

  $('stats').innerHTML = '<div class="stat"><div class="k">Loading</div><div class="v">...</div></div>';
  Promise.all([fetch(AL + 'index.php?rows=1', { credentials: 'same-origin' }).then(function (x) { return x.json(); }), fetch(AL + 'layers.php', { credentials: 'same-origin' }).then(function (x) { return x.json(); })]).then(function (res) {
    T = res[0].rows || []; LY = res[1]; var b = '';
    (LY.alerts || []).forEach(function (a) { b += '<div class="banner">511 alert' + (a.rg ? ' (' + esc(a.rg) + ')' : '') + ': ' + esc(a.m) + '</div>'; });
    if (LY.stale) b += '<div class="banner warn">Ontario 511 data is stale (' + esc(LY.stale) + '); the map may be out of date.</div>';
    (LY.errors || []).concat(res[0].errors || []).forEach(function (m) { b += '<div class="banner warn">' + esc(m) + '</div>'; });
    if (res[0].gpsAsOf) b += '<div class="banner warn" style="background:#eef3f9;color:#34506e;border-color:#cfdbe9">Tractor positions as of ' + esc(shortAt(String(res[0].gpsAsOf).slice(5, 16))) + '</div>';
    $('banners').innerHTML = b;
    var seen = {}; T.forEach(function (r) { var d = dutyBase(r); if (d) seen[d] = 1; });
    Object.keys(seen).sort().forEach(function (d) { var o = document.createElement('option'); o.value = o.textContent = d; $('fDuty').appendChild(o); });
    stopLayers(); drawEvents(); drawTrucks(); setLayers();
    var pts = T.map(function (r) { return [r.lat, r.lon]; }); if (pts.length) em.fitBounds(L.latLngBounds(pts), { padding: [30, 30], maxZoom: 9 });
  }).catch(function (e) { $('stats').innerHTML = '<div class="stat"><div class="k">Could not load</div><div class="v">' + esc(e.message || e) + '</div></div>'; });
})();
</script>
</body>
</html>
