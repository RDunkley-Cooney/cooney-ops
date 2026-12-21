<?php
// Driver / Truck Utilization > Service Driver Invoices > GPS detail for one billed shift (?shift=<ShiftID>).
// Every PeopleNet record from 3 h before the billed start to 3 h after the billed end (dbo.vServiceDriverShiftGPS), shaded by
// Before shift / In shift / After shift, with the route on a map. Read only (report_ro).
$pageTitle = 'Service Driver Shift GPS';
require __DIR__ . '/../../includes/functions.php';
if (!user_can_access_page('utilization-service-revenue')) require_page_access('utilization-service-invoices');   // also used by the utilization-service-revenue page
require __DIR__ . '/lib.php';
$pdo = get_pdo();

$sid = (int)($_GET['shift'] ?? 0);
$err = '';
$sh = null;
$pts = [];
if ($sid > 0) {
    try {
        $st = $pdo->prepare("SELECT s.ShiftID, s.InvoiceID, s.InvoiceNumber, s.Vendor, CONVERT(varchar(10), s.WorkDate, 23) AS WorkDate, s.DriverName,
                                    CONVERT(varchar(19), s.ShiftStart, 120) AS ShiftStart, CONVERT(varchar(19), s.ShiftEnd, 120) AS ShiftEnd, s.Hours
                             FROM dbo.ServiceDriverShift s WHERE s.ShiftID = :s");
        $st->execute([':s' => $sid]);
        $sh = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) { $err = 'The shift could not be read: ' . safe_err($e); }
    if ($sh) {
        try {
            $q1 = "SELECT [PNet Driver ID] AS Pnet, Seq, CONVERT(varchar(19), [GPS Time], 120) AS T, [Period] AS Period, [Vehicle] AS Veh,
                                        [GPS Speed] AS Spd, [ECM Speed] AS Ecm, [Moving] AS Mv, Ignition AS Ign, Location AS Loc, Latitude AS Lat, Longitude AS Lon,
                                        [Minutes Since Previous] AS Gap";
            $q2 = " FROM dbo.vServiceDriverShiftGPS WHERE ShiftID = :s ORDER BY [GPS Time]";
            try { $st = $pdo->prepare($q1 . ", [Source] AS Src, [Trailer] AS Trl, [Duty Status] AS Duty" . $q2); $st->execute([':s' => $sid]); }   // Source / Trailer / Duty Status: added 2026-11-04
            catch (Throwable $e0) { $st = $pdo->prepare($q1 . $q2); $st->execute([':s' => $sid]); }
            $pts = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { $err = 'The GPS detail could not be read -- has the view dbo.vServiceDriverShiftGPS been created, and SELECT granted to report_ro? ' . safe_err($e); }
    }
}
$breadcrumb = '<a href="' . BASE_URL . '/payables/">Payables</a> / <a href="' . BASE_URL . '/payables/service-drivers/invoices.php">Service Driver Invoices</a>'
    . ($sh ? ' / <a href="' . BASE_URL . '/payables/service-drivers/invoices.php?id=' . (int)$sh['InvoiceID'] . '">' . h($sh['InvoiceNumber']) . '</a> / GPS' : ' / GPS');
require __DIR__ . '/../../includes/header.php';

$cnt = ['Before shift' => 0, 'In shift' => 0, 'After shift' => 0]; $mov = 0; $long = 0; $vehs = [];
foreach ($pts as $p) {
    if (isset($cnt[$p['Period']])) $cnt[$p['Period']]++;
    if ((int)$p['Mv'] === 1) $mov++;
    if ($p['Gap'] !== null && $p['Gap'] !== '' && (int)$p['Gap'] > 30) $long++;
    if (trim((string)$p['Veh']) !== '') $vehs[trim((string)$p['Veh'])] = 1;
}
$wd = $sh ? $sh['WorkDate'] : '';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.css" />
<style>
.topbar { background: #17212B; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; } .topbar .breadcrumb a { text-decoration: none; } .topbar .breadcrumb a:hover { text-decoration: underline; }
.sg-cards { display: flex; flex-wrap: wrap; gap: 4px 24px; margin: 0 0 8px; }
.sg-cards b { display: block; font-size: 10px; font-weight: 600; color: var(--ink-soft); text-transform: uppercase; letter-spacing: .04em; }
.sg-cards span { font-size: 14px; font-weight: 600; font-variant-numeric: tabular-nums; }
#sgMap { height: 320px; border: 1px solid var(--line); margin: 0 0 8px; }
#sgTable td, #sgTable th { padding: 2px 8px; line-height: 1.25; white-space: nowrap; }
#sgTable td.num { text-align: right; font-variant-numeric: tabular-nums; }
#sgTable tr.p-before td, #sgTable tr.p-after td { background: rgba(214, 160, 40, .14); }
#sgTable tr.p-in td { background: transparent; }
#sgTable tr.sg-hit { cursor: pointer; }
#sgTable tr.sg-hit:hover td { background: rgba(60, 120, 200, .12); }
#sgTable td.red { color: #b23a2e; font-weight: 600; }
.sg-key { font-size: 12px; color: var(--ink-soft); margin: 0 0 6px; }
.sg-key i { display: inline-block; width: 10px; height: 10px; margin: 0 4px 0 12px; vertical-align: -1px; border-radius: 2px; }
</style>
<?php if ($err !== ''): ?><p class="empty"><?= h($err) ?></p><?php elseif (!$sh): ?><p class="empty">Shift not found. Open it from a Service Driver invoice.</p><?php else: ?>
<div class="sg-cards">
    <div><b>Driver</b><span><?= h($sh['DriverName']) ?></span></div>
    <div><b>Date</b><span><?= h(sd_date($wd)) ?></span></div>
    <div><b>Billed</b><span><?= h(sd_time($sh['ShiftStart'], $wd)) ?> &ndash; <?= h(sd_time($sh['ShiftEnd'], $wd)) ?></span></div>
    <div><b>Billed hours</b><span><?= h(sd_hm($sh['Hours'])) ?></span></div>
    <div><b>Records</b><span><?= count($pts) ?></span></div>
    <div><b>Before / In / After</b><span><?= $cnt['Before shift'] ?> / <?= $cnt['In shift'] ?> / <?= $cnt['After shift'] ?></span></div>
    <div><b>Moving</b><span><?= $mov ?></span></div>
    <div><b>Gaps over 30 min</b><span><?= $long ?></span></div>
    <div><b>Vehicle</b><span><?= h(implode(', ', array_keys($vehs))) ?></span></div>
</div>
<?php if (!$pts): ?>
<p class="empty">No PeopleNet records for this driver in the shift's window (3 hours either side of the billed hours). Check the PeopleNet ID on the Service Driver ID Map.</p>
<?php else: ?>
<div class="sg-key"><i style="background:#3b78c8"></i>In shift<i style="background:#d6a028"></i>Before / after shift<i style="background:#2e8b57"></i>First record<i style="background:#b23a2e"></i>Last record &middot; click a row to find it on the map</div>
<div id="sgMap"></div>
<div class="table-scroll table-fill" data-fit-below>
<table class="report-table" id="sgTable">
<thead><tr><th class="num">#</th><th>Time</th><th>Period</th><th>Vehicle</th><th>Source</th><th>Trailer</th><th>Duty status</th><th class="num">mph</th><th>Moving</th><th>Ignition</th><th class="num">Since previous</th><th>Location</th></tr></thead>
<tbody>
<?php foreach ($pts as $i => $p):
    $cls = $p['Period'] === 'In shift' ? 'p-in' : 'p-before'; $hasPos = $p['Lat'] !== null && $p['Lat'] !== '' && $p['Lon'] !== null && $p['Lon'] !== '';
    $gap = ($p['Gap'] !== null && $p['Gap'] !== '') ? (int)$p['Gap'] : null; ?>
<tr class="<?= $cls ?><?= $hasPos ? ' sg-hit' : '' ?>" data-i="<?= $i ?>">
    <td class="num"><?= (int)$p['Seq'] ?></td>
    <td><?= h(sd_time($p['T'], $wd)) ?></td>
    <td><?= h($p['Period']) ?></td>
    <td><?= h($p['Veh']) ?></td>
    <td><?= h($p['Src'] ?? '') ?></td><td><?= h($p['Trl'] ?? '') ?></td><td><?= h($p['Duty'] ?? '') ?></td>
    <td class="num"><?= h((string)$p['Spd']) ?></td>
    <td><?= (int)$p['Mv'] === 1 ? 'Moving' : 'Stopped' ?></td>
    <td><?= h($p['Ign']) ?></td>
    <td class="num<?= $gap !== null && $gap > 30 ? ' red' : '' ?>"><?= $gap === null ? '' : h($gap . ' m') ?></td>
    <td><?= h($p['Loc']) ?></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<script src="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js"></script>
<script>
(function () {
  "use strict";
  var P = <?= json_encode(array_map(function ($p) use ($wd) {
      return ['la' => $p['Lat'] === null || $p['Lat'] === '' ? null : (float)$p['Lat'], 'lo' => $p['Lon'] === null || $p['Lon'] === '' ? null : (float)$p['Lon'],
              'in' => $p['Period'] === 'In shift', 'mv' => (int)$p['Mv'], 't' => sd_time($p['T'], $wd), 'l' => (string)$p['Loc']];
  }, $pts)) ?>;
  var map = L.map("sgMap");
  L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", { subdomains: "abc", attribution: "&copy; OpenStreetMap contributors", maxZoom: 19 }).addTo(map);
  var mk = {}, all = [], prev = null, firstI = -1, lastI = -1;
  P.forEach(function (p, i) {
    if (p.la === null || p.lo === null) return;
    var ll = [p.la, p.lo]; all.push(ll);
    if (firstI < 0) firstI = i; lastI = i;
    if (prev && prev.i !== null) L.polyline([prev.ll, ll], { color: p.in && prev.in ? "#3b78c8" : "#d6a028", weight: 3, opacity: .8 }).addTo(map);
    prev = { ll: ll, in: p.in, i: i };
  });
  P.forEach(function (p, i) {
    if (p.la === null || p.lo === null) return;
    var end = i === firstI || i === lastI, col = i === firstI ? "#2e8b57" : (i === lastI ? "#b23a2e" : (p.in ? "#3b78c8" : "#d6a028"));
    var m = L.circleMarker([p.la, p.lo], { radius: end ? 7 : (p.mv ? 4 : 3), color: "#fff", weight: 1, fillColor: col, fillOpacity: 1 }).addTo(map);
    m.bindPopup("<b>" + p.t + "</b><br>" + (p.mv ? "Moving" : "Stopped") + (p.l ? "<br>" + p.l.replace(/&/g, "&amp;").replace(/</g, "&lt;") : ""));
    mk[i] = m;
  });
  if (all.length) map.fitBounds(all, { padding: [20, 20], maxZoom: 15 }); else map.setView([44.4, -78.5], 6);
  document.querySelector("#sgTable tbody").addEventListener("click", function (e) {
    var tr = e.target.closest("tr"); if (!tr) return; var m = mk[tr.getAttribute("data-i")];
    if (m) { map.setView(m.getLatLng(), Math.max(map.getZoom(), 13)); m.openPopup(); window.scrollTo(0, 0); }
  });
})();
</script>
<?php endif; endif; ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
