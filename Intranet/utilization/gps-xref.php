<?php
$pageTitle = 'GPS Location Cross-Reference';
ini_set('max_execution_time', 120);
require __DIR__ . '/../includes/functions.php';
require_page_access('utilization-gps-xref');
require __DIR__ . '/../customer-summary/lib.php';
$pdo = get_pdo(); // report_ro: reads only; saves go through gps-xref-save.php (fuel_editor)

// One row per consignee seen in dbo.OrderGpsStops (filled by dbo.RefreshOrderGpsStops), with the geofence name
// currently mapped and the most common GPS location name of the stops that were matched to its deliveries.
$rows = [];
$geo = [];
$err = '';
try {
    $rows = $pdo->query("
        SELECT c.ConsigneeID, c.Consignee, c.ConsCity, c.Deliveries, c.Geofenced, x.GeofenceName AS Mapped,
               sug.GeofenceName AS Suggest, sug.N AS SuggestN, x.OverrideLat, x.OverrideLon, gp.La AS GpsLa, gp.Lo AS GpsLo,
               st.Stale, st.LastPaired, x.UpdatedDate AS XrefChanged, x.DisplayName AS Disp, x.MatchRadiusM AS Rad, c.Positioned, c.Stopped
        FROM (SELECT ConsigneeID, MAX(Consignee) AS Consignee, MAX(ConsCity) AS ConsCity, COUNT(*) AS Deliveries,
                     SUM(CASE WHEN MatchType = 'geofence' THEN 1 ELSE 0 END) AS Geofenced,
                     SUM(CASE WHEN MatchType = 'position' THEN 1 ELSE 0 END) AS Positioned, SUM(CASE WHEN MatchType = 'stop' THEN 1 ELSE 0 END) AS Stopped
              FROM dbo.OrderGpsStops WHERE ConsigneeID IS NOT NULL AND ConsigneeID <> '' GROUP BY ConsigneeID) c
        LEFT JOIN dbo.GpsLocationXref x ON x.ConsigneeID = c.ConsigneeID
        OUTER APPLY (SELECT TOP 1 g.GeofenceName, COUNT(*) AS N FROM dbo.OrderGpsStops g
                      WHERE g.ConsigneeID = c.ConsigneeID AND g.MatchType = 'stop' AND g.GeofenceName IS NOT NULL AND g.GeofenceName <> ''
                      GROUP BY g.GeofenceName ORDER BY COUNT(*) DESC) sug
        OUTER APPLY (SELECT AVG(g2.GpsLat) AS La, AVG(g2.GpsLon) AS Lo FROM dbo.OrderGpsStops g2
                      WHERE g2.ConsigneeID = c.ConsigneeID AND g2.MatchType <> 'none' AND g2.GpsLat IS NOT NULL
                        AND g2.GeofenceName = COALESCE(NULLIF(x.GeofenceName, ''), sug.GeofenceName)) gp
        OUTER APPLY (SELECT (SELECT COUNT(*) FROM dbo.OrderGpsStops g4 WHERE g4.ConsigneeID = c.ConsigneeID AND g4.RefreshedDate < x.UpdatedDate) AS Stale,
                            (SELECT MAX(g5.RefreshedDate) FROM dbo.OrderGpsStops g5 WHERE g5.ConsigneeID = c.ConsigneeID) AS LastPaired) st
        ORDER BY c.Deliveries DESC")->fetchAll();
    // Customer position from the Customer Summary geocode cache (latest order address of each consignee in the last 12 months).
    $geo = []; $geoSrc = [];
    try {
        [$db, $schema, ] = cs_split_table(cs_orders_table());
        $pre = ($db ? "[$db]." : '') . "[$schema].";
        $addr = $pdo->query("
            SELECT Id, Street, City, Prov, Postal FROM (
                SELECT LTRIM(RTRIM([Consignee ID])) AS Id, [Consignee Street Address] AS Street, [Consignee City] AS City, [Consignee Province] AS Prov, [Consignee Postal] AS Postal,
                       ROW_NUMBER() OVER (PARTITION BY LTRIM(RTRIM([Consignee ID])) ORDER BY [Delivery Date Only] DESC) AS rn
                FROM {$pre}[OrdersReporting] WHERE [Order Status] = 'CMP' AND [Delivery Date Only] >= DATEADD(month, -12, GETDATE()) AND [Consignee ID] IS NOT NULL) x
            WHERE rn = 1")->fetchAll();
        $cache = cs_effective_geocode_cache();   // order (TMW) position first, address geocode otherwise
        foreach ($addr as $a) {
            $g = $cache[cs_build_geocode_query($a['Street'], $a['City'], $a['Prov'], $a['Postal'])] ?? null;
            if ($g) { $geo[trim((string)$a['Id'])] = [(float)$g['lat'], (float)$g['lon']]; if (($g['src'] ?? '') === 'order') $geoSrc[trim((string)$a['Id'])] = 1; }
        }
    } catch (Throwable $e) { error_log('utilization/gps-xref.php geocode: ' . $e->getMessage()); }
} catch (Throwable $e) {
    error_log('utilization/gps-xref.php: ' . $e->getMessage());
    $err = 'The GPS stop table could not be read. Database said: ' . mb_substr(preg_replace('/\\s+/', ' ', safe_err($e)), 0, 400) . ' -- If it mentions a timeout or a lock, a rebuild may still be running (see the SQL in the chat); otherwise run sql/84 and sql/85, then EXEC dbo.RefreshOrderGpsStops.';
}
$total = count($rows);
$mapped = count(array_filter($rows, fn($r) => trim((string)$r['Mapped']) !== ''));

$breadcrumb = '<a href="' . BASE_URL . '/utilization/">Driver / Truck Utilization</a> / GPS Location Cross-Reference';
require __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.css" />
<script src="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js"></script>
<style>.mapback{display:none; position:fixed; inset:0; z-index:5000; background:rgba(10,20,38,.55); align-items:center; justify-content:center; padding:20px;} .mapback.open{display:flex;} .mapbox{background:#fff; border-radius:8px; width:min(1000px,100%); max-height:92vh; display:flex; flex-direction:column; overflow:hidden;} .maphead{display:flex; align-items:center; gap:12px; padding:10px 16px; border-bottom:1px solid #ddd;} .maphead h2{margin:0; font-size:15px; flex:1;} .mapsum{padding:8px 16px; font-size:12.5px; border-bottom:1px solid #ddd;} #xmap{height:520px; width:100%; position:relative;} .mapbtn{cursor:pointer;} .gpsbad{background:#fde0de; color:#a3231d; font-weight:700; border-radius:4px; padding:1px 6px;} #gx th[data-c]{cursor:pointer; user-select:none;} #gx th.sorted::after{content:' \\25be';} #gx th.sorted.asc::after{content:' \\25b4';}.page { max-width: none; } .gx td, .gx th { padding: 5px 8px; } .gx input.geo { width: 100%; min-width: 260px; } .gx input.saved { outline: 2px solid #2e8b57; } .gx .sug { color: var(--muted, #667); cursor: pointer; text-decoration: underline dotted; }</style>
<?php if ($err): ?><p class="empty"><?= h($err) ?></p><?php else: ?>
<ul class="status-strip"><li>Customers <strong><?= h($total) ?></strong></li><li>Mapped <strong id="statMapped"><?= h($mapped) ?></strong></li><li>Unmapped <strong id="statUnmapped"><?= h($total - $mapped) ?></strong></li></ul>
<div class="xref-toolbar"><label class="xref-search"><input type="text" id="q" placeholder="Filter by customer id, name or city…" autocomplete="off"></label>
<label><input type="checkbox" id="onlyUn" checked> Unmapped only</label> <label><input type="checkbox" id="onlyFar"> Distance over <input type="number" id="farKm" value="0.3" min="0.01" max="50" step="0.1" style="width:64px"> km only</label></div>
<div class="table-fill">
<table class="report-table gx" id="gx">
<thead><tr><th data-c="0">Customer ID</th><th data-c="1">Customer</th><th data-c="2">City</th><th data-c="3" data-n="1">Deliveries</th><th data-c="4" data-n="1">Matched by geofence</th><th data-c="5">Suggested GPS name</th><th data-c="6">GPS geofence name</th><th data-c="7" title="Customer position from the address (geocode)">Customer lat, lon</th><th data-c="8" title="Type lat, lon to override the geocoded position">Override lat, lon</th><th data-c="9" title="Average GPS position at the mapped (or suggested) geofence">GPS lat, lon</th><th data-c="10" data-n="1" title="How far apart the customer position (override if set) and the GPS position are. Red = over the limit set above (0.3 km by default): one of the two is wrong - open the Map to see which. Nothing is changed automatically.">Distance km</th><th data-c="11" title="Whether this customer's deliveries were paired after the geofence name was last saved. Saving a name re-pairs them automatically; this shows the result afterwards.">GPS pairing</th><th data-c="12" title="The name the reports show for this customer's site instead of the GPS place text (for example the company name). Does not affect matching.">Show as</th><th data-c="13" data-n="1" title="Metres around the customer's position that count as being at the customer when there is no geofence name (blank = 250 m).">Match radius (m)</th><th>Map</th></tr></thead>
<tbody>
<?php foreach ($rows as $r): ?>
<tr data-id="<?= h($r['ConsigneeID']) ?>" data-csrc="<?= isset($geoSrc[trim($r['ConsigneeID'])]) ? 'order' : 'geocode' ?>" data-clat="<?= isset($geo[trim($r['ConsigneeID'])]) ? h($geo[trim($r['ConsigneeID'])][0]) : '' ?>" data-clon="<?= isset($geo[trim($r['ConsigneeID'])]) ? h($geo[trim($r['ConsigneeID'])][1]) : '' ?>" data-gla="<?= $r['GpsLa'] !== null ? h(round((float)$r['GpsLa'], 6)) : '' ?>" data-glo="<?= $r['GpsLo'] !== null ? h(round((float)$r['GpsLo'], 6)) : '' ?>" data-un="<?= trim((string)$r['Mapped']) === '' ? '1' : '0' ?>" data-s="<?= h(strtolower($r['ConsigneeID'] . ' ' . $r['Consignee'] . ' ' . $r['ConsCity'])) ?>">
<td><?= h($r['ConsigneeID']) ?></td><td class="cust mapbtn" title="Click to see this customer on a map with its GPS locations" style="text-decoration:underline dotted; cursor:pointer;"><?= h($r['Consignee']) ?></td><td><?= h($r['ConsCity']) ?></td><td><?= h($r['Deliveries']) ?></td><td><?= h($r['Geofenced']) ?></td>
<td><?php if ($r['Suggest']): ?><span class="sug" data-use="<?= h($r['Suggest']) ?>"><?= h($r['Suggest']) ?></span> (<?= h($r['SuggestN']) ?>)<?php endif; ?></td>
<td><input class="geo" type="text" maxlength="100" value="<?= h($r['Mapped']) ?>"><div class="gmsg" style="font-size:11px; min-height:14px; color:#2e8b57;"></div></td><td class="gc"></td><td><input class="ov" type="text" maxlength="40" placeholder="lat, lon" value="<?= $r['OverrideLat'] !== null && $r['OverrideLon'] !== null ? h($r['OverrideLat'] . ', ' . $r['OverrideLon']) : '' ?>" style="width:150px"></td><td class="gg"></td><td class="gd"></td><td class="pp" style="font-size:12px;" title="<?= h('Last paired ' . ($r['LastPaired'] ?? 'never') . '; settings last saved ' . ($r['XrefChanged'] ?? 'never')) ?>"><?php
    $nG = (int)$r['Geofenced']; $nP = (int)$r['Positioned']; $nS = (int)$r['Stopped']; $nT = (int)$r['Deliveries'];
    $parts = []; if ($nG) $parts[] = $nG . ' by name'; if ($nP) $parts[] = $nP . ' by position'; if ($nS) $parts[] = $nS . ' by stop'; if ($nT - $nG - $nP - $nS > 0) $parts[] = ($nT - $nG - $nP - $nS) . ' unmatched';
    if (trim((string)$r['Mapped']) !== '' && $nG === 0): ?><span class="gpsbad">Name matches 0 of <?= h($nT) ?> \u2014 check spelling</span> <?= h(implode(', ', $parts)) ?><?php
    elseif ((int)$r['Stale'] > 0): ?><span class="gpsbad"><?= h((int)$r['Stale']) ?> of <?= h($nT) ?> older than the last change \u2014 re-save to re-pair</span><?php
    else: ?><span style="color:#2e8b57"><?= h(implode(', ', $parts)) ?></span><?php endif; ?></td><td><input class="disp" type="text" maxlength="100" placeholder="(GPS text)" value="<?= h($r['Disp']) ?>" style="width:100%; min-width:170px;"></td><td><input class="rad" type="number" min="20" max="5000" step="10" placeholder="250" value="<?= h($r['Rad']) ?>" style="width:74px;"></td><td><button type="button" class="mapbtn" title="Show the customer and the GPS locations on a map">Map</button></td></tr>
<?php endforeach; ?>
</tbody></table>
</div>
<?php endif; ?>
<div class="mapback" id="mapBack"><div class="mapbox" role="dialog" aria-modal="true"><div class="maphead"><h2 id="mapTitle">Map</h2><button type="button" id="mapClose">Close</button></div><div class="mapsum" id="mapSum"></div><div class="mapsum" id="mapInfo" style="max-height:140px; overflow:auto;"></div><div id="xmap"></div></div></div>
<script>
(function () {
  var tb = document.getElementById('gx'); if (!tb) return;
  var xm = null, layer = null;
  function km(a, b, c, d) { var R = 6371, r = Math.PI / 180, dl = (c - a) * r, dn = (d - b) * r, x = Math.sin(dl / 2) * Math.sin(dl / 2) + Math.cos(a * r) * Math.cos(c * r) * Math.sin(dn / 2) * Math.sin(dn / 2); return 2 * R * Math.asin(Math.sqrt(x)); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function openMap(tr) {
    var id = tr.getAttribute('data-id'), name = tr.querySelector('input.geo').value.trim();
    document.getElementById('mapTitle').textContent = 'Customer ' + id + ' \u2014 ' + tr.children[1].textContent;
    document.getElementById('mapSum').textContent = 'Loading\u2026'; document.getElementById('mapInfo').innerHTML = ''; document.getElementById('mapBack').classList.add('open');
    if (!xm) {
      try {
        xm = L.map('xmap').setView([44.4, -78.5], 6);
        var tl = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { subdomains: 'abc', maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(xm), loaded = false, swapped = false;
        tl.on('load', function () { loaded = true; });
        tl.on('tileerror', function () { if (loaded || swapped) return; swapped = true; xm.removeLayer(tl); L.tileLayer('https://{s}.basemaps.cartocdn.com/light_all/{z}/{x}/{y}{r}.png', { subdomains: 'abcd', maxZoom: 19, attribution: '&copy; OpenStreetMap contributors &copy; CARTO' }).addTo(xm); });
      } catch (er) { document.getElementById('mapSum').textContent = 'The map library could not be loaded (' + er.message + ').'; return; }
    }
    setTimeout(function () { xm.invalidateSize(); }, 50);
    if (layer) { xm.removeLayer(layer); } layer = L.featureGroup().addTo(xm);
    fetch('gps-xref-map.php?id=' + encodeURIComponent(id), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
      if (!j.ok) throw new Error(j.error || 'x');
      var sum = [], on = [], c = j.cons;
      if (c && c.lat != null) { L.marker([c.lat, c.lon]).bindTooltip('Customer: ' + esc(c.name) + '<br>' + esc(c.addr) + '<br>' + c.lat.toFixed(5) + ', ' + c.lon.toFixed(5)).addTo(layer); sum.push('Blue pin = the customer\u2019s ' + (c.ov ? 'OVERRIDE position (' + c.addr + ' is not used)' : (c.src === 'order' ? 'position imported with the orders from TMW (' + c.addr + ')' : 'address, geocoded (' + c.addr + ')')) + '.'); }
      else sum.push('The customer\u2019s address has not been geocoded yet, so there is no address pin.');
      (j.pts || []).forEach(function (p) {
        var hit = name !== '' && p.loc === name; if (hit) on.push(p);
        L.circleMarker([p.la, p.lo], { radius: 7, color: hit ? '#1b7a3d' : '#c9762c', fillColor: hit ? '#2e8b57' : '#e8964a', fillOpacity: .8, weight: 2 }).bindTooltip(esc(p.loc || '(no name)') + '<br>' + p.la + ', ' + p.lo + '<br>' + esc(p.t) + ' \u00b7 order ' + esc(p.o)).addTo(layer);
      });
      sum.push((j.pts || []).length ? 'Circles = where the truck\u2019s GPS was at this customer\u2019s recent deliveries (green = GPS place name equals the name in the box' + (name ? ' \u201c' + name + '\u201d' : ' \u2014 empty') + ', orange = a different name).' : 'No GPS pairing yet for this customer: run dbo.RefreshOrderGpsStops.');
      if (c && c.lat != null && (j.pts || []).length) {
        var pts = on.length ? on : j.pts, la = 0, lo = 0; pts.forEach(function (p) { la += p.la; lo += p.lo; }); la /= pts.length; lo /= pts.length;
        var d = km(c.lat, c.lon, la, lo); sum.push((on.length ? 'Named GPS points are ' : 'GPS points are ') + d.toFixed(2) + ' km from the address pin' + (d > farThr() ? ' \u2014 CHECK this mapping.' : ' \u2014 looks right.') + ' (Check limit: ' + farThr() + ' km, set at the top of the page.)');
      }
      document.getElementById('mapSum').textContent = sum.join(' ');
      var g = {}; (j.pts || []).forEach(function (p) { var k = p.loc || '(no name)'; (g[k] || (g[k] = { n: 0, la: 0, lo: 0 })); g[k].n++; g[k].la += p.la; g[k].lo += p.lo; });
      var ih = '<table style="border-collapse:collapse; font-size:12px;"><thead><tr><th style="text-align:left; padding:2px 10px 2px 0;">Location</th><th style="text-align:left; padding:2px 10px;">Latitude</th><th style="text-align:left; padding:2px 10px;">Longitude</th><th style="text-align:left; padding:2px 10px;">GPS points</th></tr></thead><tbody>';
      ih += '<tr><td style="padding:2px 10px 2px 0;"><b>Customer address</b></td><td style="padding:2px 10px;">' + (c && c.lat != null ? c.lat.toFixed(5) : 'not geocoded') + '</td><td style="padding:2px 10px;">' + (c && c.lat != null ? c.lon.toFixed(5) : '') + '</td><td></td></tr>';
      Object.keys(g).sort(function (a, b) { return (b === name) - (a === name) || g[b].n - g[a].n; }).forEach(function (k) {
        ih += '<tr' + (k === name ? ' style="background:#e3f1e8;"' : '') + '><td style="padding:2px 10px 2px 0;">GPS: ' + esc(k) + '</td><td style="padding:2px 10px;">' + (g[k].la / g[k].n).toFixed(5) + '</td><td style="padding:2px 10px;">' + (g[k].lo / g[k].n).toFixed(5) + '</td><td style="padding:2px 10px;">' + g[k].n + '</td></tr>';
      });
      document.getElementById('mapInfo').innerHTML = ih + '</tbody></table>';
      xm.invalidateSize();
      if (layer.getLayers().length) xm.fitBounds(layer.getBounds().pad(0.3), { maxZoom: 17 });
    }).catch(function () { document.getElementById('mapSum').textContent = 'The map data could not be loaded.'; });
  }
  function hav(a, b, c, d) { return km(a, b, c, d); }
  function farThr() { var e = document.getElementById('farKm'), v = e ? parseFloat(e.value) : NaN; return v > 0 ? v : 0.3; }
  try { var sv = localStorage.getItem('gpsxref_far_km'); if (sv && +sv > 0) document.getElementById('farKm').value = sv; } catch (x) {}
  function parseLL(t) { var m = /^\s*(-?\d+(?:\.\d+)?)\s*[, ]\s*(-?\d+(?:\.\d+)?)\s*$/.exec(t || ''); if (!m) return null; var a = +m[1], b = +m[2]; return (Math.abs(a) <= 90 && Math.abs(b) <= 180) ? [a, b] : null; }
  function fmtLL(a, b) { return a.toFixed(5) + ', ' + b.toFixed(5); }
  function calc(tr) {
    var cl = tr.getAttribute('data-clat'), co = tr.getAttribute('data-clon'), gl = tr.getAttribute('data-gla'), go = tr.getAttribute('data-glo');
    var geo = cl !== '' && co !== '' ? [+cl, +co] : null, gps = gl !== '' && go !== '' ? [+gl, +go] : null, ov = parseLL(tr.querySelector('input.ov').value);
    tr.querySelector('.gc').textContent = geo ? fmtLL(geo[0], geo[1]) : 'not geocoded'; if (geo) tr.querySelector('.gc').title = tr.getAttribute('data-csrc') === 'order' ? 'From the order (TMW company position)' : 'From the address (geocoded)';
    var gg = tr.querySelector('.gg'); gg.innerHTML = gps ? fmtLL(gps[0], gps[1]) + (!ov ? '<br><a class="usegps" style="cursor:pointer; font-size:11px; text-decoration:underline;" title="Use the GPS position as this customer\u2019s override position">use as override</a>' : '') : '';
    var eff = ov || geo, d = tr.querySelector('.gd'); d.className = 'gd'; d.textContent = '';
    if (eff && gps) { var k = hav(eff[0], eff[1], gps[0], gps[1]); d.textContent = k.toFixed(2); d.title = ov ? 'Using the override position' : (tr.getAttribute('data-csrc') === 'order' ? 'Using the position imported with the orders (TMW)' : 'Using the geocoded position'); if (k > farThr()) d.className = 'gd gpsbad'; }
    tr.setAttribute('data-far', d.className.indexOf('gpsbad') >= 0 ? '1' : '0');
  }
  Array.prototype.forEach.call(tb.tBodies[0].rows, calc);
  var sortCol = -1, sortAsc = true;
  function cellVal(tr, c) { var td = tr.children[c], inp = td.querySelector('input'); return (inp ? inp.value : td.textContent).trim(); }
  tb.tHead.addEventListener('click', function (e) {
    var th = e.target.closest('th[data-c]'); if (!th) return;
    var c = +th.getAttribute('data-c'), num = th.getAttribute('data-n') === '1';
    sortAsc = sortCol === c ? !sortAsc : !num; sortCol = c;
    var rows = Array.prototype.slice.call(tb.tBodies[0].rows);
    rows.sort(function (a, b) {
      var x = cellVal(a, c), y = cellVal(b, c), r;
      if (num) { var nx = parseFloat(x), ny = parseFloat(y); if (isNaN(nx) !== isNaN(ny)) return isNaN(nx) ? 1 : -1; r = (nx || 0) - (ny || 0); }
      else { if (!x !== !y) return !x ? 1 : -1; r = x.toLowerCase() < y.toLowerCase() ? -1 : x.toLowerCase() > y.toLowerCase() ? 1 : 0; }
      return sortAsc ? r : -r;
    });
    rows.forEach(function (r) { tb.tBodies[0].appendChild(r); });
    Array.prototype.forEach.call(tb.tHead.querySelectorAll('th'), function (h) { h.classList.remove('sorted', 'asc'); });
    th.classList.add('sorted'); if (sortAsc) th.classList.add('asc');
  });
  document.getElementById('mapClose').addEventListener('click', function () { document.getElementById('mapBack').classList.remove('open'); });
  var mb = document.getElementById('mapBack'), downOnBack = false;
  mb.addEventListener('mousedown', function (e) { downOnBack = e.target === mb; });
  mb.addEventListener('click', function (e) { if (downOnBack && e.target === mb) mb.classList.remove('open'); downOnBack = false; });
  mb.querySelector('.mapbox').addEventListener('click', function (e) { e.stopPropagation(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') mb.classList.remove('open'); });
  tb.addEventListener('click', function (e) {
    var u = e.target.closest('.usegps');
    if (u) { var tr = u.closest('tr'), inp = tr.querySelector('input.ov'); inp.value = (+tr.getAttribute('data-gla')).toFixed(6) + ', ' + (+tr.getAttribute('data-glo')).toFixed(6); inp.dispatchEvent(new Event('change', { bubbles: true })); return; }
    var b = e.target.closest('.mapbtn'); if (b) openMap(b.closest('tr'));
  });
  var q = document.getElementById('q'), un = document.getElementById('onlyUn'), far = document.getElementById('onlyFar');
  function filt() {
    var t = q.value.trim().toLowerCase();
    Array.prototype.forEach.call(tb.tBodies[0].rows, function (r) {
      var ok = (!un.checked || r.getAttribute('data-un') === '1') && (!far.checked || r.getAttribute('data-far') === '1') && (!t || r.getAttribute('data-s').indexOf(t) >= 0);
      r.style.display = ok ? '' : 'none';
    });
  }
  q.addEventListener('input', filt); un.addEventListener('change', filt); far.addEventListener('change', filt);
  document.getElementById('farKm').addEventListener('change', function () { try { localStorage.setItem('gpsxref_far_km', String(farThr())); } catch (x) {} Array.prototype.forEach.call(tb.tBodies[0].rows, calc); filt(); });
  filt();
  // One save path for every editable box: posts the field, then shows what the re-pairing did.
  function pairHTML(tr, c) {
    var named = tr.querySelector('input.geo').value.trim() !== '', parts = [];
    if (c.g) parts.push(c.g + ' by name'); if (c.p) parts.push(c.p + ' by position'); if (c.s) parts.push(c.s + ' by stop'); if (c.t - c.g - c.p - c.s > 0) parts.push((c.t - c.g - c.p - c.s) + ' unmatched');
    if (named && c.g === 0 && c.t > 0) return '<span class="gpsbad">Name matches 0 of ' + c.t + ' — check spelling</span> ' + parts.join(', ');
    return '<span style="color:#2e8b57">' + (parts.join(', ') || 'No deliveries') + '</span>';
  }
  function post(tr, input, params) {
    var body = new URLSearchParams(); body.set('id', tr.getAttribute('data-id'));
    Object.keys(params).forEach(function (k) { body.set(k, params[k]); });
    input.disabled = true; input.title = 'Saving and re-pairing past deliveries…';
    return fetch('gps-xref-save.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() })
      .then(function (res) { return res.json(); })
      .then(function (j) {
        if (!j.success) throw new Error(j.error || 'save failed');
        input.classList.add('saved'); setTimeout(function () { input.classList.remove('saved'); }, 900);
        var gm = tr.querySelector('.gmsg'), pp = tr.querySelector('.pp');
        {
          if (gm) { gm.style.color = '#2e8b57'; gm.textContent = j.message || 'Saved.'; setTimeout(function () { gm.textContent = ''; }, 15000); }
          if (pp && j.counts) pp.innerHTML = pairHTML(tr, j.counts);
        }
        return j;
      }).catch(function (e) { alert('Could not save: ' + e.message); })
      .then(function (j) { input.disabled = false; return j; });
  }
  function recount() {
    var n = 0; Array.prototype.forEach.call(tb.tBodies[0].rows, function (r) { if (r.getAttribute('data-un') === '0') n++; });
    document.getElementById('statMapped').textContent = n; document.getElementById('statUnmapped').textContent = tb.tBodies[0].rows.length - n;
  }
  function save(tr, input) {
    post(tr, input, { geo: input.value.trim() }).then(function () { tr.setAttribute('data-un', input.value.trim() ? '0' : '1'); recount(); });
  }
  tb.addEventListener('change', function (e) {
    var tr = e.target.closest('tr'), cl = e.target.classList;
    if (cl.contains('geo')) save(tr, e.target);
    else if (cl.contains('disp')) post(tr, e.target, { action: 'display', display: e.target.value.trim() });
    else if (cl.contains('rad')) {
      var v = e.target.value.trim();
      if (v !== '' && !(/^\d+$/.test(v) && +v >= 20 && +v <= 5000)) { alert('Enter a radius from 20 to 5000 metres, or leave it blank for 250.'); e.target.value = ''; return; }
      post(tr, e.target, { action: 'radius', radius: v });
    } else if (cl.contains('ov')) {
      var vv = e.target.value.trim(), ll = parseLL(vv);
      if (vv !== '' && !ll) { alert('Enter the override as: latitude, longitude (for example 43.5448, -80.2482).'); e.target.value = ''; calc(tr); }
      post(tr, e.target, { action: 'override', olat: ll ? ll[0] : '', olon: ll ? ll[1] : '' }).then(function () { calc(tr); });
    }
  });
  tb.addEventListener('click', function (e) {
    var s = e.target.closest('.sug'); if (!s) return;
    var tr = s.closest('tr'), inp = tr.querySelector('input.geo'); inp.value = s.getAttribute('data-use'); save(tr, inp);
  });
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
