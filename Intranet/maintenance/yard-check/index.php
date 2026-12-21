<?php
/**
 * Yard Check -- every tractor and trailer that is in one of our yards right now. A unit counts as in a yard when any of these say so:
 *   GPS      the unit's latest Platform Science ping (dbo.PNetGPSData, last 7 days; tractors) is inside the yard's radius or its place name contains the yard's GPS text
 *   TMW      the unit has no started leg and its last finished leg (dbo.OrderLegs) ended at a company whose name contains the yard's TMW text
 *   Tractor  a trailer on a started leg whose tractor's GPS is in the yard (the trailer is hooked to it)
 * The yards are listed on the page itself (dbo.Yards, sql/141). Only Active units from Vehicle Assets / Trailer Assets are checked. Read-only apart from the yard list.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('maintenance-yard-check');

$unitKey = function ($v) { return preg_replace('/(?<=\d)(TK|T)$/', '', strtoupper(trim((string)$v))); };
$dist = function ($la1, $lo1, $la2, $lo2) {
    $r = 6371000; $p1 = deg2rad($la1); $p2 = deg2rad($la2); $dp = $p2 - $p1; $dl = deg2rad($lo2 - $lo1);
    $a = sin($dp / 2) ** 2 + cos($p1) * cos($p2) * sin($dl / 2) ** 2;
    return 2 * $r * asin(min(1, sqrt($a)));
};
$has = function ($hay, $needle) { $needle = trim((string)$needle); return $needle !== '' && stripos((string)$hay, $needle) !== false; };

$errors = []; $yards = []; $rows = []; $stats = ['tractors' => 0, 'trailers' => 0, 'gpsAsOf' => ''];
try {
    $pdo = get_pdo();
    $yards = $pdo->query("SELECT YardID AS id, Name AS name, Latitude AS lat, Longitude AS lon, RadiusM AS radius, GpsText AS gps, TmwText AS tmw FROM dbo.Yards WHERE Active = 1 ORDER BY Name")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $errors[] = 'The yard list could not be read (run sql/141_Create-Yards-YardCheck-AppPage.sql): ' . safe_err($e); }

if ($yards) {
    $gpsYard = function ($lat, $lon, $loc) use ($yards, $dist, $has) {
        foreach ($yards as $y) {
            if ($y['lat'] !== null && $y['lon'] !== null && $lat !== null && $lon !== null && $dist((float)$lat, (float)$lon, (float)$y['lat'], (float)$y['lon']) <= ($y['radius'] ? (int)$y['radius'] : 300)) return $y['name'];
            if ($has($loc, $y['gps'])) return $y['name'];
        }
        return null;
    };
    $tmwYard = function ($co) use ($yards, $has) { foreach ($yards as $y) if ($has($co, $y['tmw'])) return $y['name']; return null; };

    // Units to check
    $units = [];
    try {
        $hasDom = (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'Domicile')")->fetchColumn();
        foreach ($pdo->query("SELECT LTRIM(RTRIM(Number)) AS n" . ($hasDom ? ", Domicile AS d" : ", NULL AS d") . " FROM dbo.VehicleAssetInfo WHERE ISNULL(Active, 1) <> 0 AND Number IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $u) if ($u['n'] !== '') $units[] = ['n' => $u['n'], 't' => 'Tractor', 'd' => trim((string)$u['d'])];
        foreach ($pdo->query("SELECT LTRIM(RTRIM(Number)) AS n FROM dbo.TrailerAssetInfo WHERE ISNULL(Active, 1) <> 0 AND Number IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $u) if ($u['n'] !== '') $units[] = ['n' => $u['n'], 't' => 'Trailer', 'd' => ''];
    } catch (Throwable $e) { $errors[] = 'The asset lists could not be read: ' . safe_err($e); }

    // Latest GPS ping per tractor
    $gps = [];
    try {
        foreach ($pdo->query("SELECT VehicleNumber AS u, Latitude AS la, Longitude AS lo, Location AS loc, GPSSpeed AS sp, CONVERT(varchar(19), GPSDateTime, 120) AS t
            FROM (SELECT VehicleNumber, Latitude, Longitude, Location, GPSSpeed, GPSDateTime, ROW_NUMBER() OVER (PARTITION BY VehicleNumber ORDER BY GPSDateTime DESC) AS rn
                  FROM dbo.PNetGPSData WHERE GPSDateTime >= DATEADD(day, -7, GETDATE()) AND VehicleNumber IS NOT NULL AND VehicleNumber <> '') x WHERE rn = 1")->fetchAll(PDO::FETCH_ASSOC) as $g) {
            $gps[$unitKey($g['u'])] = $g; if ($g['t'] > $stats['gpsAsOf']) $stats['gpsAsOf'] = $g['t'];
        }
    } catch (Throwable $e) { $errors[] = 'GPS pings could not be read: ' . safe_err($e); }

    // TMW: started legs (unit is out) and the last finished leg per unit
    $std = []; $last = []; $trailerTractor = [];
    try {
        foreach ($pdo->query("SELECT [Tractor], [Trailer], [Order Number] AS o FROM dbo.OrderLegs WHERE [Status] = 'STD' AND [Leg Start] >= DATEADD(DAY, -14, GETDATE())")->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $tr = trim((string)$l['Tractor']); $tl = trim((string)$l['Trailer']);
            if ($tr !== '') $std['Tractor|' . $unitKey($tr)] = $l['o'];
            if ($tl !== '') { $std['Trailer|' . $unitKey($tl)] = $l['o']; if ($tr !== '' && !isset($trailerTractor[$unitKey($tl)])) $trailerTractor[$unitKey($tl)] = $unitKey($tr); }
        }
        foreach ($pdo->query("SELECT [Tractor], [Trailer], [Order Number] AS o, [End Company] AS co, [End Province] AS pr, CONVERT(varchar(16), COALESCE([Leg End], [Leg Start]), 120) AS t
            FROM dbo.OrderLegs WHERE [Status] <> 'STD' AND [Leg Start] <= GETDATE() AND COALESCE([Leg End], [Leg Start]) >= DATEADD(DAY, -60, GETDATE()) ORDER BY COALESCE([Leg End], [Leg Start]) DESC")->fetchAll(PDO::FETCH_ASSOC) as $l) {
            foreach (['Tractor', 'Trailer'] as $c) { $v = trim((string)$l[$c]); if ($v !== '' && !isset($last[$c . '|' . $unitKey($v)])) $last[$c . '|' . $unitKey($v)] = $l; }
        }
    } catch (Throwable $e) { $errors[] = 'TMW legs (dbo.OrderLegs) could not be read: ' . safe_err($e); }

    $now = time();
    foreach ($units as $u) {
        $k = $unitKey($u['n']); $isT = $u['t'] === 'Tractor';
        $g = $isT ? ($gps[$k] ?? null) : null;
        $gy = $g ? $gpsYard($g['la'], $g['lo'], $g['loc']) : null;
        $age = $g ? max(0, (int)round(($now - strtotime($g['t'])) / 3600)) : null;
        $outOrd = $std[$u['t'] . '|' . $k] ?? null;
        $l = $last[$u['t'] . '|' . $k] ?? null;
        $ty = (!$outOrd && $l) ? $tmwYard($l['co']) : null;
        $vy = null; $vt = '';
        if (!$isT && $outOrd && isset($trailerTractor[$k]) && isset($gps[$trailerTractor[$k]])) { $tg = $gps[$trailerTractor[$k]]; $vy = $gpsYard($tg['la'], $tg['lo'], $tg['loc']); $vt = $trailerTractor[$k]; }
        $yard = $gy ?: ($vy ?: $ty);
        if (!$yard) continue;
        $src = []; if ($gy) $src[] = 'GPS'; if ($vy) $src[] = 'With tractor ' . $vt; if ($ty) $src[] = 'TMW';
        $note = '';
        if ($gy && $outOrd) $note = 'GPS is in the yard but TMW has it on a started leg (order ' . trim((string)$outOrd) . ')';
        elseif ($gy && $ty && $gy !== $ty) $note = 'TMW says ' . $ty;
        elseif ($ty && $isT && $g && !$gy && $age !== null && $age <= 24) $note = 'GPS shows it elsewhere now';
        elseif ($ty && $isT && !$g) $note = 'No GPS ping in the last 7 days';
        elseif ($gy && $age > 24) $note = 'GPS ping is ' . $age . ' hours old';
        $rows[] = ['unit' => $u['n'], 'type' => $u['t'], 'yard' => $yard, 'src' => implode(' + ', $src), 'dom' => $u['d'],
            'gpsLoc' => $g ? trim((string)$g['loc']) : '', 'gpsAt' => $g ? $g['t'] : '', 'gpsAge' => $age, 'speed' => $g && $g['sp'] !== null ? (float)$g['sp'] : null,
            'tmwWhere' => $l ? trim((string)$l['co']) . (trim((string)$l['pr']) !== '' ? ', ' . trim((string)$l['pr']) : '') : '', 'tmwAt' => $l ? $l['t'] : '', 'tmwOrder' => $l ? trim((string)$l['o']) : '',
            'out' => $outOrd ? trim((string)$outOrd) : '', 'note' => $note];
    }
    usort($rows, function ($a, $b) { return [$a['yard'], $a['type'], (is_numeric($a['unit']) ? sprintf('%09d', $a['unit']) : $a['unit'])] <=> [$b['yard'], $b['type'], (is_numeric($b['unit']) ? sprintf('%09d', $b['unit']) : $b['unit'])]; });
}
$breadcrumb = '<a href="' . BASE_URL . '/maintenance/">Maintenance</a> / Yard Check';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Yard Check</title>
<?php require __DIR__ . '/../_style.php'; ?>
<style>
  .table-wrap{padding:0 16px 24px;} td,th{text-align:left;}
  th[data-k]{cursor:pointer; user-select:none;} th.sorted::after{content:' \25B2'; font-size:9px;} th.sorted.desc::after{content:' \25BC';}
  .chk{color:#8a5314; font-weight:600;} .muted{color:var(--muted);}
  .btn{padding:5px 12px; border:1px solid #c5ccd6; background:#fff; border-radius:6px; font-size:12px; cursor:pointer;}
  .yards{margin:12px 16px; background:#fff; border:1px solid #d9dfe8; border-radius:8px; padding:10px 14px; font-size:13px;} .yards summary{cursor:pointer; font-weight:600;}
  .yards table{width:auto; margin:8px 0;} .yards input{padding:4px 6px; border:1px solid #c5ccd6; border-radius:5px; font-size:12px;} .yards .err{color:var(--red); margin-left:8px;}
  .tip{font-size:12px; color:var(--muted); margin:4px 0 8px;}
</style>
</head>
<body data-page="yard-check">
<div id="app">
  <div class="topbar"><a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a><nav class="breadcrumb"><?= $breadcrumb ?></nav></div>
  <header id="reportHeader">
    <button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
    </button>
    <div class="controls">
      <div class="control-group"><span class="control-group-label">Yard</span><div class="control-group-row"><select id="fYard" class="unit-select"><option value="">All</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Type</span><div class="control-group-row"><select id="fType" class="unit-select"><option value="">All</option><option>Tractor</option><option>Trailer</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Check</span><div class="control-group-row"><select id="fNote" class="unit-select"><option value="">All</option><option value="note">Needs a look</option><option value="ok">No issue</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Search</span><div class="control-group-row"><input type="text" id="fQ" class="text-input" style="width:140px" placeholder="unit, place, order"></div></div>
      <div class="control-group"><span class="control-group-label">&nbsp;</span><div class="control-group-row"><button type="button" class="btn" id="csvBtn">Export CSV</button></div></div>
    </div>
  </header>
  <div class="stat-bar" id="stats"></div>
  <?php foreach ($errors as $e): ?><div class="load-error" style="margin:8px 16px"><?= h($e) ?></div><?php endforeach; ?>
  <details class="yards" id="yardBox"<?= $yards ? '' : ' open' ?>>
    <summary>Our yards (<?= count($yards) ?>)</summary>
    <div class="tip">A unit is in a yard when its GPS is within the radius of the position (300 m if blank) or the GPS place name contains the GPS text, or TMW's last stop company contains the TMW text. Fill in any one of them.</div>
    <table><thead><tr><th>Name</th><th>Latitude</th><th>Longitude</th><th>Radius (m)</th><th>GPS place text</th><th>TMW company text</th><th></th></tr></thead><tbody id="yardRows"></tbody></table>
    <span id="yardErr" class="err"></span>
  </details>
  <div class="body"><div class="table-wrap">
    <?php if (!$yards): ?>
      <div class="empty-state">Add your yards above and this report lists every tractor and trailer in them.</div>
    <?php else: ?>
      <table id="tbl"><thead><tr>
        <th data-k="yard">Yard</th><th data-k="unit">Unit</th><th data-k="type">Type</th><th data-k="dom">Domicile</th><th data-k="src">Seen by</th>
        <th data-k="gpsLoc">GPS place</th><th data-k="gpsAt">GPS time</th><th data-k="tmwWhere">TMW last stop</th><th data-k="tmwAt">TMW ended</th><th data-k="tmwOrder">Order</th><th data-k="note">Check</th></tr></thead><tbody></tbody></table>
      <div class="empty-state" id="empty" style="display:none">No units are in a yard.</div>
    <?php endif; ?>
  </div></div>
</div>
<script>
(function () {
  "use strict";
<?php readfile(__DIR__ . '/../_common.js'); ?>

  var ALL = <?= json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  var YARDS = <?= json_encode($yards, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  var GPSASOF = <?= json_encode($stats['gpsAsOf']) ?>;
  var $ = function (id) { return document.getElementById(id); };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  var sortKey = 'yard', sortDir = 1, view = [];

  // ---- yard list editor
  function yardRow(y) {
    var v = function (k) { return y && y[k] != null ? esc(y[k]) : ''; };
    return '<tr data-id="' + (y ? y.id : 0) + '"><td><input data-f="name" size="14" value="' + v('name') + '"></td><td><input data-f="lat" size="9" value="' + v('lat') + '"></td><td><input data-f="lon" size="9" value="' + v('lon') + '"></td>' +
      '<td><input data-f="radius" size="6" value="' + v('radius') + '"></td><td><input data-f="gps" size="16" value="' + v('gps') + '"></td><td><input data-f="tmw" size="16" value="' + v('tmw') + '"></td>' +
      '<td><button type="button" class="btn" data-a="save">' + (y ? 'Save' : 'Add') + '</button>' + (y ? ' <button type="button" class="btn" data-a="del">Remove</button>' : '') + '</td></tr>';
  }
  $('yardRows').innerHTML = YARDS.map(yardRow).join('') + yardRow(null);
  $('yardRows').addEventListener('click', function (e) {
    var b = e.target.closest('button[data-a]'); if (!b) return;
    var tr = b.closest('tr'), fd = new FormData(); fd.append('id', tr.dataset.id);
    if (b.dataset.a === 'del') { if (!confirm('Remove this yard?')) return; fd.append('action', 'delete'); }
    else tr.querySelectorAll('input').forEach(function (i) { fd.append(i.dataset.f, i.value); });
    fetch('yard-save.php', {method: 'POST', body: fd, credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) {
      if (j.success) location.reload(); else $('yardErr').textContent = j.error || 'Could not save.';
    }).catch(function () { $('yardErr').textContent = 'Could not save.'; });
  });

  if (!$('tbl')) return;
  YARDS.forEach(function (y) { var o = document.createElement('option'); o.value = o.textContent = y.name; $('fYard').appendChild(o); });
  function when(t) { return t ? t.slice(0, 16) : ''; }
  function rowHtml(r) {
    return '<tr><td>' + esc(r.yard) + '</td><td>' + esc(r.unit) + '</td><td>' + esc(r.type) + '</td><td>' + esc(r.dom) + '</td><td>' + esc(r.src) + '</td>' +
      '<td>' + esc(r.gpsLoc) + (r.speed ? ' <span class="muted">(' + Math.round(r.speed) + ' km/h)</span>' : '') + '</td><td>' + esc(when(r.gpsAt)) + '</td>' +
      '<td>' + esc(r.tmwWhere) + '</td><td>' + esc(when(r.tmwAt)) + '</td><td>' + esc(r.tmwOrder) + '</td><td class="chk">' + esc(r.note) + '</td></tr>';
  }
  function filtered() {
    var y = $('fYard').value, t = $('fType').value, n = $('fNote').value, q = $('fQ').value.trim().toLowerCase();
    return ALL.filter(function (r) {
      if (y && r.yard !== y) return false; if (t && r.type !== t) return false;
      if (n === 'note' && !r.note) return false; if (n === 'ok' && r.note) return false;
      if (q && (r.unit + ' ' + r.gpsLoc + ' ' + r.tmwWhere + ' ' + r.tmwOrder + ' ' + r.yard).toLowerCase().indexOf(q) < 0) return false;
      return true;
    });
  }
  function num(s) { return /^\d+$/.test(s) ? parseInt(s, 10) : null; }
  function render() {
    view = filtered(); var k = sortKey, d = sortDir;
    view.sort(function (a, b) {
      var x = a[k], y = b[k]; if (x == null) x = ''; if (y == null) y = '';
      var c = (k === 'unit' && num(String(x)) != null && num(String(y)) != null) ? num(String(x)) - num(String(y)) : String(x).localeCompare(String(y), undefined, {numeric: true});
      if (!c) c = String(a.unit).localeCompare(String(b.unit), undefined, {numeric: true});
      return c * d;
    });
    var by = {}, tr = 0, tl = 0, nt = 0;
    view.forEach(function (r) { by[r.yard] = by[r.yard] || {a: 0, b: 0}; if (r.type === 'Tractor') { tr++; by[r.yard].a++; } else { tl++; by[r.yard].b++; } if (r.note) nt++; });
    var h = '<div class="stat"><span class="k">In a yard</span><span class="v">' + view.length + '</span></div><div class="stat"><span class="k">Tractors</span><span class="v">' + tr + '</span></div><div class="stat"><span class="k">Trailers</span><span class="v">' + tl + '</span></div><div class="stat"><span class="k">Need a look</span><span class="v' + (nt ? ' flag' : '') + '">' + nt + '</span></div>';
    Object.keys(by).sort().forEach(function (y) { h += '<div class="stat"><span class="k">' + esc(y) + '</span><span class="v">' + (by[y].a + by[y].b) + '</span><span class="k">' + by[y].a + ' tractors, ' + by[y].b + ' trailers</span></div>'; });
    h += '<div class="stat"><span class="k">Latest GPS ping</span><span class="v" style="font-size:14px">' + esc(GPSASOF.slice(0, 16)) + '</span></div>';
    $('stats').innerHTML = h;
    $('tbl').tBodies[0].innerHTML = view.map(rowHtml).join('');
    $('empty').style.display = view.length ? 'none' : 'block';
    document.querySelectorAll('#tbl th[data-k]').forEach(function (th) { th.classList.toggle('sorted', th.dataset.k === sortKey); th.classList.toggle('desc', th.dataset.k === sortKey && sortDir < 0); });
  }
  document.querySelectorAll('#tbl th[data-k]').forEach(function (th) { th.addEventListener('click', function () { if (sortKey === th.dataset.k) sortDir = -sortDir; else { sortKey = th.dataset.k; sortDir = 1; } render(); }); });
  ['fYard', 'fType', 'fNote'].forEach(function (id) { $(id).addEventListener('change', render); }); $('fQ').addEventListener('input', render);
  $('csvBtn').addEventListener('click', function () {
    downloadCsv('yard-check.csv', ['Yard','Unit','Type','Domicile','Seen by','GPS place','GPS time','Speed','TMW last stop','TMW ended','Order','Check'],
      view.map(function (r) { return [r.yard, r.unit, r.type, r.dom, r.src, r.gpsLoc, r.gpsAt, r.speed, r.tmwWhere, r.tmwAt, r.tmwOrder, r.note]; }));
  });
  render();
})();
</script>
</body>
</html>
