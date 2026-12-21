<?php
/**
 * Drivers Now -- one row per driver from dbo.vPSDriverStatusNow (Platform Science ELD duty status): the driver's current status, since when, the truck and the nearest city.
 * Display only, not an official HOS record. The ELD test login is left out. Until Platform Science switches the stream on the view is empty: "No data yet".
 */
require __DIR__ . '/../../includes/functions.php';
require __DIR__ . '/../../includes/gps-latest.php';
require_page_access('telematics-drivers-now');

$rows = []; $err = null; $viewOk = false;
try {
    $pdo = get_pdo();
    $viewOk = (bool)$pdo->query("SELECT OBJECT_ID('dbo.vPSDriverStatusNow', 'V')")->fetchColumn();
    if ($viewOk) {
        foreach ($pdo->query("SELECT DriverUsername AS u, DriverFirstName AS fn, DriverLastName AS ln, Status AS st, StatusLabel AS lbl, CONVERT(varchar(19), SinceLocal, 120) AS since,
                    MinutesInStatus AS mins, PowerUnit AS unit, City AS city, StateCode AS prov FROM dbo.vPSDriverStatusNow")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (preg_match('/eld\s*test/i', $r['fn'] . ' ' . $r['ln'] . ' ' . $r['u']) || in_array(strtolower(trim((string)$r['unit'])), ['instinct', 'test'], true)) continue;
            $rows[] = ['u' => trim((string)$r['u']), 'name' => trim(trim((string)$r['ln']) . ', ' . trim((string)$r['fn']), ' ,'), 'st' => (string)$r['st'], 'lbl' => (string)$r['lbl'], 'since' => $r['since'],
                'act' => '', 'mins' => $r['mins'] === null ? null : (int)$r['mins'], 'unit' => trim((string)$r['unit']), 'where' => trim(trim((string)$r['city']) . (trim((string)$r['prov']) !== '' ? ', ' . trim((string)$r['prov']) : ''), ' ,')];
        }
        // Latest GPS position of each driver (by driver ID; falls back to the truck they are in)
        $gd = gps_latest($pdo, array_column($rows, 'u'), 'DriverIDAlpha'); $gu = gps_latest($pdo, array_column($rows, 'unit'), 'VehicleNumber');
        foreach ($rows as &$r) { $g = $gd[strtoupper($r['u'])] ?? $gu[strtoupper($r['unit'])] ?? null; $r['gat'] = $g['at'] ?? null; $r['gloc'] = $g['loc'] ?? ''; $r['gsp'] = $g['sp'] ?? null; $r['gmin'] = $g['mins'] ?? null; }
        unset($r);
        // The driver's note on the current status ("Loading", "Inspection", ...): the newest annotation on the status change that has not ended. Optional.
        try {
            $act = [];
            foreach ($pdo->query("SELECT l.DriverUsername AS u, an.[Text] AS tx FROM dbo.vPSDriverLog l
                    OUTER APPLY (SELECT TOP 1 a.[Text] FROM dbo.PSDutyAnnotation a WHERE a.ParentChangeID = l.ChangeID AND a.[Text] IS NOT NULL ORDER BY a.CreatedAtLocal DESC) an
                    WHERE l.RecordKind = 'Status' AND l.EndAtLocal IS NULL AND an.[Text] IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $a) $act[trim((string)$a['u'])] = trim((string)$a['tx']);
            foreach ($rows as &$r) $r['act'] = $act[$r['u']] ?? '';
            unset($r);
        } catch (Throwable $e) { }
    }
} catch (Throwable $e) { $err = safe_err($e); }
$breadcrumb = '<a href="' . BASE_URL . '/telematics/">Telematics Reports</a> / Drivers Now';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Drivers Now</title>
<?php require __DIR__ . '/../../maintenance/_style.php'; ?>
<?php require __DIR__ . '/../_filters.php'; ?>
<style>
  .table-wrap{padding:0 16px 24px;} td,th{text-align:left;} td.n,th.n{text-align:right; font-variant-numeric:tabular-nums;}
  th[data-k]{cursor:pointer; user-select:none;} th.sorted::after{content:' \25B2'; font-size:9px;} th.sorted.desc::after{content:' \25BC';}
  .sp{display:inline-block; font-size:11px; font-weight:600; padding:1px 10px; border-radius:10px; background:#e6e8ec; color:#5b6472;}
  .sp.Driving{background:#dcefe3; color:#1f6b3a;} .sp.On{background:#e3eefa; color:#1f4f8f;} .sp.SleeperBerth{background:#ece3f7; color:#5b2f91;} .sp.Off{background:#e6e8ec; color:#5b6472;}
  .btn{padding:5px 12px; border:1px solid #c5ccd6; background:#fff; border-radius:6px; font-size:12px; cursor:pointer;}
  .noteline{margin:10px 16px; font-size:12px; color:var(--muted);}
</style>
</head>
<body>
<div id="app">
  <div class="topbar"><a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a><nav class="breadcrumb"><?= $breadcrumb ?></nav></div>
  <header id="reportHeader">
    <button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button>
    <div class="controls">
      <div class="control-group"><span class="control-group-label">Status</span><div class="control-group-row"><select id="fSt" class="unit-select"><option value="">All</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Search</span><div class="control-group-row"><input type="text" id="fQ" class="text-input" style="width:150px" placeholder="driver, truck, city, activity"></div></div>
      <div class="control-group"><span class="control-group-label">&nbsp;</span><div class="control-group-row"><button type="button" class="btn" id="csvBtn">Export CSV</button></div></div>
    </div>
  </header>
  <div class="stat-bar" id="stats"></div>
  <div class="body"><div class="table-wrap">
  <?php if ($err): ?><div class="load-error"><strong>Couldn't load Drivers Now.</strong><br><?= h($err) ?></div>
  <?php elseif (!$viewOk || !$rows): ?><div class="empty-state">No data yet. Platform Science has not switched the duty status stream on, or no driver has logged anything.</div>
  <?php else: ?>
    <table id="tbl"><thead><tr><th data-k="name">Driver</th><th data-k="u">Username</th><th data-k="lbl">Status</th><th data-k="act">Activity</th><th data-k="since">Since</th><th data-k="mins" class="n">In status</th><th data-k="unit">Truck</th><th data-k="where">Nearest city</th><th data-k="gloc" title="Where the truck is on the latest GPS point (Platform Science one-minute data, else PeopleNet)">GPS location</th><th data-k="gat">GPS ping</th></tr></thead><tbody></tbody></table>
    <div class="empty-state" id="empty" style="display:none">No drivers match.</div>
  <?php endif; ?>
  </div>
  <div class="noteline">Platform Science ELD feed, shown for information. It is not an official hours-of-service record.</div></div>
</div>
<script>
(function () {
  "use strict";
<?php readfile(__DIR__ . '/../../maintenance/_common.js'); ?>

  var ALL = <?= json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  var $ = function (id) { return document.getElementById(id); };
  if (!$('tbl')) return;
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  function dur(m) { if (m == null) return ''; var h = Math.floor(m / 60); return h ? h + ' h ' + (m % 60) + ' m' : m + ' m'; }
  function gpsAge(r) { if (!r.gat) return ''; var t = r.gat.slice(11, 16), d = r.gat.slice(0, 10); return (d === new Date().toLocaleDateString('en-CA') ? t : r.gat.slice(5, 16)) + (r.gsp != null ? ' \u00b7 ' + r.gsp + ' mph' : ''); }
  var sortKey = 'name', sortDir = 1, view = [];
  var seen = {}; ALL.forEach(function (r) { seen[r.lbl] = 1; }); Object.keys(seen).sort().forEach(function (v) { var o = document.createElement('option'); o.value = o.textContent = v; $('fSt').appendChild(o); });
  function render() {
    var st = $('fSt').value, q = $('fQ').value.trim().toLowerCase();
    view = ALL.filter(function (r) { return (!st || r.lbl === st) && (!q || (r.name + ' ' + r.u + ' ' + r.unit + ' ' + r.where + ' ' + r.act + ' ' + r.gloc).toLowerCase().indexOf(q) >= 0); });
    view.sort(function (a, b) { var x = a[sortKey], y = b[sortKey]; if (x == null || x === '') return 1; if (y == null || y === '') return -1; return (typeof x === 'number' ? x - y : String(x).localeCompare(String(y), undefined, {numeric: true})) * sortDir; });
    var by = {}; view.forEach(function (r) { by[r.lbl] = (by[r.lbl] || 0) + 1; });
    var h = '<div class="stat"><span class="k">Drivers</span><span class="v">' + view.length + '</span></div>';
    Object.keys(by).sort().forEach(function (s) { h += '<div class="stat"><span class="k">' + esc(s) + '</span><span class="v">' + by[s] + '</span></div>'; });
    $('stats').innerHTML = h;
    $('tbl').tBodies[0].innerHTML = view.map(function (r) {
      return '<tr><td>' + esc(r.name) + '</td><td>' + esc(r.u) + '</td><td><span class="sp ' + esc(r.st) + '">' + esc(r.lbl) + '</span></td><td title="' + esc(r.act) + '">' + esc((r.act || '').length > 60 ? r.act.slice(0, 60) + '\u2026' : r.act) + '</td><td>' + esc((r.since || '').slice(0, 16)) + '</td><td class="n" data-v="' + (r.mins == null ? '' : r.mins) + '">' + esc(dur(r.mins)) + '</td><td>' + esc(r.unit) + '</td><td>' + esc(r.where) + '</td><td>' + esc(r.gloc) + '</td><td class="nw" data-v="' + esc(r.gat || '') + '">' + esc(gpsAge(r)) + '</td></tr>';
    }).join('');
    $('empty').style.display = view.length ? 'none' : 'block';
    document.querySelectorAll('#tbl th[data-k]').forEach(function (th) { th.classList.toggle('sorted', th.dataset.k === sortKey); th.classList.toggle('desc', th.dataset.k === sortKey && sortDir < 0); });
  }
  document.querySelectorAll('#tbl th[data-k]').forEach(function (th) { th.addEventListener('click', function () { if (sortKey === th.dataset.k) sortDir = -sortDir; else { sortKey = th.dataset.k; sortDir = 1; } render(); }); });
  $('fSt').addEventListener('change', render); $('fQ').addEventListener('input', render);
  $('csvBtn').addEventListener('click', function () { downloadCsv('drivers-now.csv', ['Driver','Username','Status','Activity','Since','Minutes in status','Truck','Nearest city','GPS location','GPS ping','GPS mph'], view.map(function (r) { return [r.name, r.u, r.lbl, r.act, r.since, r.mins, r.unit, r.where, r.gloc, r.gat, r.gsp]; })); });
  render();
})();
</script>
</body>
</html>
