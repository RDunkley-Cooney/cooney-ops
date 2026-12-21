<?php
/**
 * Driver Hours & Logins (was Hours Available) -- Hours tab: one row per driver from dbo.vPSDriverAvailability (Platform Science): driving / shift / break / cycle time left under the hours-of-service rules,
 * when the driver must stop, today's totals and open violations, and the driver's last login and logout. Logins tab: every truck login and logout (dbo.PSLogin), newest first. For dispatch planning only, not an official HOS record.
 * Until Platform Science switches the stream on the view is empty: "No data yet". The ELD test login is left out.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('telematics-hours-available');

$rows = []; $terminals = []; $err = null; $viewOk = false;
try {
    $pdo = get_pdo();
    $viewOk = (bool)$pdo->query("SELECT OBJECT_ID('dbo.vPSDriverAvailability', 'V')")->fetchColumn();
    if ($viewOk) {
        $termOf = [];
        try { foreach ($pdo->query("SELECT DISTINCT DriverIDAlpha AS u, Terminal AS t FROM dbo.PNetDriverData WHERE DriverIDAlpha IS NOT NULL AND DriverIDAlpha <> '' AND Terminal IS NOT NULL AND Terminal <> ''")->fetchAll(PDO::FETCH_ASSOC) as $r) { $termOf[strtoupper(trim((string)$r['u']))] = trim((string)$r['t']); $terminals[trim((string)$r['t'])] = 1; } ksort($terminals); } catch (Throwable $e) { }
        foreach ($pdo->query("SELECT DriverUsername AS u, DriverFirstName AS fn, DriverLastName AS ln, LastStatus AS st, LastStatusLabel AS lbl, CONVERT(varchar(19), LastStatusAtLocal, 120) AS since, VehicleID AS unit,
                    DrivingLeft AS dl, OverallDrivingSec AS dsec, ShiftDrivingLeft AS sdl, ShiftOnDutyLeft AS sol, BeforeBreakLeft AS bb, DayDrivingLeft AS ddl, CycleOnDutyLeft AS cyc,
                    CONVERT(varchar(19), NextStopAtLocal, 120) AS stopby, TodayDriving AS td, TodayOnDuty AS tod, OpenViolations AS ov, CONVERT(varchar(19), CalculatedAtLocal, 120) AS calc, MinutesSinceCalculated AS age
                FROM dbo.vPSDriverAvailability")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (preg_match('/eld\s*test/i', $r['fn'] . ' ' . $r['ln'] . ' ' . $r['u'])) continue;
            $u = trim((string)$r['u']);
            $rows[] = ['u' => $u, 'name' => trim(trim((string)$r['ln']) . ', ' . trim((string)$r['fn']), ' ,'), 't' => $termOf[strtoupper($u)] ?? '', 'st' => (string)$r['st'], 'lbl' => (string)$r['lbl'], 'since' => $r['since'], 'unit' => trim((string)$r['unit']),
                'dl' => (string)$r['dl'], 'dsec' => $r['dsec'] === null ? null : (int)$r['dsec'], 'sdl' => (string)$r['sdl'], 'sol' => (string)$r['sol'], 'bb' => (string)$r['bb'], 'ddl' => (string)$r['ddl'], 'cyc' => (string)$r['cyc'],
                'stopby' => $r['stopby'], 'td' => (string)$r['td'], 'tod' => (string)$r['tod'], 'ov' => (int)$r['ov'], 'calc' => $r['calc'], 'age' => $r['age'] === null ? null : (int)$r['age']];
        }
    }
} catch (Throwable $e) { $err = safe_err($e); }

// Truck logins and logouts (dbo.PSLogin): last of each per driver (30 days) and the event list for the Logins tab
$days = (int)($_GET['days'] ?? 7); if (!in_array($days, [1, 3, 7, 14, 30], true)) $days = 7;
$events = []; $evErr = null;
try {
    $pdo = $pdo ?? get_pdo();
    $names = []; foreach ($rows as $r0) $names[strtoupper($r0['u'])] = $r0['name'];
    try { foreach ($pdo->query("SELECT DriverUsername AS u, DriverFirstName AS fn, DriverLastName AS ln FROM dbo.vPSUnitDriverNow WHERE DriverUsername IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $x) { $k = strtoupper(trim((string)$x['u'])); if ($k !== '' && !isset($names[$k])) $names[$k] = trim(trim((string)$x['ln']) . ', ' . trim((string)$x['fn']), ' ,'); } } catch (Throwable $e1) { }
    $lastIn = []; $lastOut = [];
    foreach ($pdo->query("SELECT DriverUsername AS u, EventType AS ev, CONVERT(varchar(19), MAX(EffectiveAtLocal), 120) AS at FROM dbo.PSLogin
            WHERE EventType IN ('Login', 'Logout') AND EffectiveAtLocal >= DATEADD(day, -30, GETDATE()) GROUP BY DriverUsername, EventType")->fetchAll(PDO::FETCH_ASSOC) as $x) {
        if ($x['ev'] === 'Login') $lastIn[strtoupper(trim((string)$x['u']))] = $x['at']; else $lastOut[strtoupper(trim((string)$x['u']))] = $x['at'];
    }
    foreach ($rows as &$r1) { $k = strtoupper($r1['u']); $r1['lin'] = $lastIn[$k] ?? ''; $r1['lout'] = $lastOut[$k] ?? ''; }
    unset($r1);
    foreach ($pdo->query("SELECT TOP 4000 DriverUsername AS u, EventType AS ev, CONVERT(varchar(19), EffectiveAtLocal, 120) AS at, PowerUnit AS unit, OdometerMiles AS odo, City AS city, StateCode AS prov
            FROM dbo.PSLogin WHERE EventType IN ('Login', 'Logout') AND EffectiveAtLocal >= DATEADD(day, -$days, GETDATE()) ORDER BY EffectiveAtLocal DESC")->fetchAll(PDO::FETCH_ASSOC) as $x) {
        $u = trim((string)$x['u']);
        if (preg_match('/eld\s*test/i', $u) || in_array(strtolower(trim((string)$x['unit'])), ['instinct', 'test'], true)) continue;
        $events[] = ['at' => $x['at'], 'ev' => $x['ev'], 'u' => $u, 'name' => $names[strtoupper($u)] ?? $u, 'unit' => trim((string)$x['unit']), 'odo' => $x['odo'] === null ? null : (float)$x['odo'],
            'where' => trim(trim((string)$x['city']) . (trim((string)$x['prov']) !== '' ? ', ' . trim((string)$x['prov']) : ''), ' ,')];
    }
} catch (Throwable $e) { $evErr = safe_err($e); }
// GPS location at each login/logout: the truck's ping nearest the event time (within 2 hours), named like the Locations page
foreach ($events as &$ev0) { $ev0['gps'] = ''; }
unset($ev0);
if ($events) {
    try {
        require_once __DIR__ . '/../_places.php';
        $uk = function ($v) { return preg_replace('/(?<=\d)T$/', '', strtoupper(trim((string)$v))); };
        $pairs = []; $idx = [];
        foreach ($events as $i => $e) {
            if ($e['unit'] === '' || !preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d/', (string)$e['at'])) continue;
            $key = $uk($e['unit']) . '|' . substr($e['at'], 0, 16);
            if (!isset($idx[$key])) { $idx[$key] = []; $pairs[$key] = '(' . $pdo->quote($key) . ', ' . $pdo->quote($uk($e['unit'])) . ', ' . $pdo->quote($uk($e['unit']) . 'T') . ', ' . $pdo->quote(trim($e['unit'])) . ', ' . $pdo->quote(substr($e['at'], 0, 16) . ':00') . ')'; }
            $idx[$key][] = $i;
        }
        foreach (array_chunk(array_values($pairs), 100) as $chunk) {
            foreach ($pdo->query("SELECT p.k, g.loc, g.la, g.lo FROM (VALUES " . implode(',', $chunk) . ") AS p(k, u, u2, u3, t)
                CROSS APPLY (SELECT TOP 1 v.Location AS loc, v.Latitude AS la, v.Longitude AS lo FROM dbo.vGPSPosition v
                             WHERE v.VehicleNumber IN (p.u, p.u2, p.u3) AND v.GPSDateTime <= DATEADD(hour, 2, CAST(p.t AS datetime)) AND v.GPSDateTime >= DATEADD(hour, -2, CAST(p.t AS datetime)) AND v.Latitude IS NOT NULL
                             ORDER BY ABS(DATEDIFF(second, v.GPSDateTime, CAST(p.t AS datetime))) ASC) g")->fetchAll(PDO::FETCH_ASSOC) as $g) {
                $lab = ping_place_label(trim((string)$g['loc']));
                if ($lab === '') $lab = number_format((float)$g['la'], 4) . ', ' . number_format((float)$g['lo'], 4);
                foreach ($idx[$g['k']] ?? [] as $i) $events[$i]['gps'] = $lab;
            }
        }
    } catch (Throwable $e) { /* GPS location is optional */ }
}
$breadcrumb = '<a href="' . BASE_URL . '/telematics/">Telematics Reports</a> / Driver Hours &amp; Logins';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Driver Hours &amp; Logins</title>
<?php require __DIR__ . '/../../maintenance/_style.php'; ?>
<?php require __DIR__ . '/../_filters.php'; ?>
<style>
  .stat-bar{display:flex; gap:0; background:#efece2; border-bottom:1px solid var(--line, #d7d2c3); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; overflow-x:auto;}
  .stat{padding:6.75px 18px; border-right:1px solid var(--line, #d7d2c3); flex-shrink:0; min-width:110px;}
  .stat .k{font-size:9.5px; text-transform:uppercase; letter-spacing:.07em; color:var(--muted, #6b7686);}
  .stat .v{font-size:16px; font-weight:700; color:var(--navy, #12233d); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  .table-wrap{padding:0 16px 24px;} td,th{text-align:left;} td.n,th.n{text-align:right; font-variant-numeric:tabular-nums;}
  th[data-k]{cursor:pointer; user-select:none;} th.sorted::after{content:' \25B2'; font-size:9px;} th.sorted.desc::after{content:' \25BC';}
  .sp{display:inline-block; font-size:11px; font-weight:600; padding:1px 10px; border-radius:10px; background:#e6e8ec; color:#5b6472;}
  .sp.Driving{background:#dcefe3; color:#1f6b3a;} .sp.On{background:#e3eefa; color:#1f4f8f;} .sp.SleeperBerth{background:#ece3f7; color:#5b2f91;}
  .big{font-size:16px; font-weight:700;} .big.red{color:#b3261e;} .big.amber{color:#b26a00;}
  tr.stale td{color:#9aa3af;} .ov{display:inline-block; min-width:18px; text-align:center; font-weight:700; color:#fff; background:#b3261e; border-radius:9px; padding:0 6px;}
  .btn{padding:5px 12px; border:1px solid #c5ccd6; background:#fff; border-radius:6px; font-size:12px; cursor:pointer;}
  .tabs{display:flex; gap:4px; padding:10px 16px 0;} .tabs button{padding:6px 16px; border:1px solid #b9c8de; border-bottom:none; border-radius:7px 7px 0 0; background:#eef4fc; color:#1b2430; font-size:13px; cursor:pointer;} .tabs button.on{background:#2e6db4; color:#fff; font-weight:700; border-color:#2e6db4;}
  .sp.in{background:#dcefe3; color:#1f6b3a;} .sp.out{background:#fbe3e1; color:#a3231d;}
  .noteline{margin:10px 16px; font-size:12px; color:var(--muted);} a.dl{color:inherit; text-decoration:underline dotted;}
</style>
</head>
<body>
<div id="app">
  <div class="topbar"><a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a><nav class="breadcrumb"><?= $breadcrumb ?></nav></div>
  <header id="reportHeader">
    <button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button>
    <div class="controls">
      <span id="hoursCtl" style="display:contents">
      <div class="control-group"><span class="control-group-label">Terminal</span><div class="control-group-row"><select id="fTerm" class="unit-select"><option value="">All</option><?php foreach (array_keys($terminals) as $t): ?><option><?= h($t) ?></option><?php endforeach; ?></select></div></div>
      <div class="control-group"><span class="control-group-label">Status</span><div class="control-group-row"><select id="fSt" class="unit-select"><option value="">All</option><option value="work">Driving or on duty</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Show</span><div class="control-group-row"><select id="fShow" class="unit-select"><option value="">Everyone</option><option value="2">Under 2 h driving left</option><option value="1">Under 1 h driving left</option><option value="v">With open violations</option><option value="fresh">Hide stale rows</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Search</span><div class="control-group-row"><input type="text" id="fQ" class="text-input" style="width:150px" placeholder="driver, truck"></div></div>
      </span>
      <span id="loginCtl" style="display:none">
      <div class="control-group"><span class="control-group-label">Status</span><div class="control-group-row"><select id="lEv" class="unit-select"><option value="">All</option><option value="in">Still logged in</option><option value="done">Logged out</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Period</span><div class="control-group-row"><select id="lDays" class="unit-select"><?php foreach ([1 => 'Last 24 hours', 3 => 'Last 3 days', 7 => 'Last 7 days', 14 => 'Last 14 days', 30 => 'Last 30 days'] as $dn => $dl): ?><option value="<?= $dn ?>"<?= $dn === $days ? ' selected' : '' ?>><?= h($dl) ?></option><?php endforeach; ?></select></div></div>
      <div class="control-group"><span class="control-group-label">Search</span><div class="control-group-row"><input type="text" id="lQ" class="text-input" style="width:190px" placeholder="driver, truck, city"></div></div>
      </span>
      <div class="control-group"><span class="control-group-label">&nbsp;</span><div class="control-group-row"><button type="button" class="btn" id="csvBtn">Export CSV</button></div></div>
    </div>
  </header>
  <div class="tabs"><button type="button" id="tabH" class="on">Hours</button><button type="button" id="tabL">Logins &amp; logouts</button></div>
  <div class="stat-bar" id="stats"></div>
  <div class="body" id="hoursPane"><div class="table-wrap">
  <?php if ($err): ?><div class="load-error"><strong>Couldn't load Hours Available.</strong><br><?= h($err) ?></div>
  <?php elseif (!$viewOk || !$rows): ?><div class="empty-state">No data yet. Platform Science has not switched the hours available stream on.</div>
  <?php else: ?>
    <table id="tbl"><thead><tr><th data-k="name">Driver</th><th data-k="lbl">Status</th><th data-k="unit">Truck</th><th data-k="lin">Last login</th><th data-k="lout">Last logout</th><th data-k="dsec" class="n" title="Driving left before any limit is reached: the number to plan with">Driving left</th><th data-k="sdlm" class="n">Shift driving</th><th data-k="solm" class="n">Shift on duty</th><th data-k="bbm" class="n" title="On-duty time left before a 30-minute break is needed">Before break</th><th data-k="cycm" class="n">Cycle on duty</th><th data-k="stopby" title="Must stop driving by">Stop by</th><th data-k="tdm" class="n">Today driving</th><th data-k="ov" class="n">Violations</th></tr></thead><tbody></tbody></table>
    <div class="empty-state" id="empty" style="display:none">No drivers match.</div>
  <?php endif; ?>
  </div>
</div>
  <div class="body" id="loginPane" style="display:none"><div class="table-wrap">
  <?php if ($evErr): ?><div class="load-error"><strong>Couldn't load the logins.</strong><br><?= h($evErr) ?></div>
  <?php elseif (!$events): ?><div class="empty-state">No truck logins or logouts in this period.</div>
  <?php else: ?>
    <table id="ltbl"><thead><tr><th data-k="name">Driver</th><th data-k="unit">Truck</th><th data-k="inAt">Logged in</th><th data-k="outAt">Logged out</th><th data-k="mins" class="n">Time on truck</th><th data-k="inWhere">Login city</th><th data-k="inGps">Login GPS location</th><th data-k="outWhere">Logout city</th><th data-k="outGps">Logout GPS location</th></tr></thead><tbody></tbody></table>
    <div class="empty-state" id="lempty" style="display:none">Nothing matches.</div>
  <?php endif; ?>
  </div></div>
</div>
<script>
(function () {
  "use strict";
<?php readfile(__DIR__ . '/../../maintenance/_common.js'); ?>

  var ALL = <?= json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  var $ = function (id) { return document.getElementById(id); };
  var HOURS_OK = !!$('tbl');
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  function mins(t) { var m = /^(-?)(\d+):(\d+)/.exec(String(t || '')); return m ? (m[1] ? -1 : 1) * (+m[2] * 60 + +m[3]) : null; }
  var EVENTS = <?= json_encode($events, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  ALL.forEach(function (r) { r.sdlm = mins(r.sdl); r.solm = mins(r.sol); r.bbm = mins(r.bb); r.cycm = mins(r.cyc); r.tdm = mins(r.td); r.stale = r.st === 'Off' && r.age != null && r.age > 60; });
  var sortKey = 'dsec', sortDir = 1, view = [];
  function render() {
    var te = $('fTerm').value, st = $('fSt').value, sh = $('fShow').value, q = $('fQ').value.trim().toLowerCase();
    view = ALL.filter(function (r) {
      if (te && r.t !== te) return false;
      if (st === 'work' && r.st !== 'Driving' && r.st !== 'On') return false;
      if (sh === '1' && !(r.dsec != null && r.dsec < 3600 && !r.stale)) return false;
      if (sh === '2' && !(r.dsec != null && r.dsec < 7200 && !r.stale)) return false;
      if (sh === 'v' && !r.ov) return false;
      if (sh === 'fresh' && r.stale) return false;
      return !q || (r.name + ' ' + r.u + ' ' + r.unit).toLowerCase().indexOf(q) >= 0;
    });
    view.sort(function (a, b) { var x = a[sortKey], y = b[sortKey]; if (x == null || x === '') return 1; if (y == null || y === '') return -1; return (typeof x === 'number' ? x - y : String(x).localeCompare(String(y), undefined, {numeric: true})) * sortDir; });
    var u1 = 0, u2 = 0, ov = 0; view.forEach(function (r) { if (!r.stale && r.dsec != null) { if (r.dsec < 3600) u1++; else if (r.dsec < 7200) u2++; } if (r.ov) ov++; });
    $('stats').innerHTML = '<div class="stat"><div class="k">Drivers</div><div class="v">' + view.length + '</div></div><div class="stat"><div class="k">Under 1 h</div><div class="v">' + u1 + '</div></div><div class="stat"><div class="k">1 to 2 h</div><div class="v">' + u2 + '</div></div><div class="stat"><div class="k">With violations</div><div class="v">' + ov + '</div></div>';
    $('tbl').tBodies[0].innerHTML = view.map(function (r) {
      var cls = r.stale || r.dsec == null ? '' : r.dsec < 3600 ? ' red' : r.dsec < 7200 ? ' amber' : '';
      return '<tr' + (r.stale ? ' class="stale"' : '') + '><td><a class="dl" href="../driver-log/?driver%5B%5D=' + encodeURIComponent(r.u) + '" title="Open the driver log">' + esc(r.name) + '</a></td><td><span class="sp ' + esc(r.st) + '" title="since ' + esc((r.since || '').slice(0, 16)) + '">' + esc(r.lbl) + '</span></td><td>' + esc(r.unit) + '</td><td class="nw">' + esc((r.lin || '').slice(5, 16)) + '</td><td class="nw">' + esc((r.lout || '').slice(5, 16)) + '</td>'
        + '<td class="n"><span class="big' + cls + '">' + esc(r.dl) + '</span></td><td class="n">' + esc(r.sdl) + '</td><td class="n">' + esc(r.sol) + '</td><td class="n">' + esc(r.bb) + '</td><td class="n">' + esc(r.cyc) + '</td><td class="nw">' + esc((r.stopby || '').slice(5, 16)) + '</td><td class="n">' + esc(r.td) + '</td><td class="n">' + (r.ov ? '<span class="ov">' + r.ov + '</span>' : '') + '</td></tr>';
    }).join('');
    $('empty').style.display = view.length ? 'none' : 'block';
    document.querySelectorAll('#tbl th[data-k]').forEach(function (th) { th.classList.toggle('sorted', th.dataset.k === sortKey); th.classList.toggle('desc', th.dataset.k === sortKey && sortDir < 0); });
  }
  document.querySelectorAll('#tbl th[data-k]').forEach(function (th) { th.addEventListener('click', function () { if (sortKey === th.dataset.k) sortDir = -sortDir; else { sortKey = th.dataset.k; sortDir = 1; } render(); }); });
  ['fTerm', 'fSt', 'fShow'].forEach(function (i) { $(i).addEventListener('change', render); }); $('fQ').addEventListener('input', render);
  $('csvBtn').addEventListener('click', function () { if (tab === 'l') { downloadCsv('truck-logins-logouts.csv', ['Driver','Username','Truck','Logged in','Logged out','Minutes on truck','Login city','Login GPS location','Logout city','Logout GPS location'], lView.map(function (r) { return [r.name, r.u, r.unit, r.inAt, r.outAt, r.mins, r.inWhere, r.inGps, r.outWhere, r.outGps]; })); return; } downloadCsv('hours-available.csv', ['Driver','Username','Terminal','Status','Truck','Driving left','Shift driving left','Shift on duty left','Before break','Cycle on duty left','Stop by','Today driving','Today on duty','Open violations','Calculated'], view.map(function (r) { return [r.name, r.u, r.t, r.lbl, r.unit, r.dl, r.sdl, r.sol, r.bb, r.cyc, r.stopby, r.td, r.tod, r.ov, r.calc]; })); });
  if (HOURS_OK) render();

  // ---- Logins & logouts tab
  var lSort = 'inAt', lDir = -1, lView = [], tab = 'h';
  // Pair each login with the logout that follows it (same driver), oldest first
  var VISITS = (function () {
    var ev = EVENTS.slice().reverse(), open = {}, out = [];
    ev.forEach(function (e) {
      if (e.ev === 'Login') {
        if (open[e.u]) { out.push(open[e.u]); }   // new login with no logout between: earlier visit has no logout
        open[e.u] = {u: e.u, name: e.name, unit: e.unit, inAt: e.at, inWhere: e.where, inGps: e.gps, outGps: '', outAt: '', outWhere: '', mins: null, still: true};
      } else {
        var v = open[e.u];
        if (v) { v.outAt = e.at; v.outWhere = e.where; v.outGps = e.gps; v.still = false; v.mins = Math.max(0, Math.round((new Date(e.at.replace(' ', 'T')) - new Date(v.inAt.replace(' ', 'T'))) / 60000)); out.push(v); delete open[e.u]; }
        else out.push({u: e.u, name: e.name, unit: e.unit, inAt: '', inWhere: '', inGps: '', outGps: e.gps, outAt: e.at, outWhere: e.where, mins: null, still: false});
      }
    });
    Object.keys(open).forEach(function (k) { out.push(open[k]); });
    return out;
  })();
  function dur(m) { if (m == null) return ''; var h = Math.floor(m / 60); return h ? h + ' h ' + (m % 60) + ' m' : m + ' m'; }
  function renderLogins() {
    if (!$('ltbl')) { $('stats').innerHTML = ''; return; }
    var st = $('lEv').value, q = $('lQ').value.trim().toLowerCase();
    lView = VISITS.filter(function (r) { return (!st || (st === 'in' ? r.still : !r.still)) && (!q || (r.name + ' ' + r.u + ' ' + r.unit + ' ' + r.inWhere + ' ' + r.outWhere + ' ' + r.inGps + ' ' + r.outGps).toLowerCase().indexOf(q) >= 0); });
    lView.sort(function (a, b) { var x = a[lSort], y = b[lSort]; if (x == null || x === '') return 1; if (y == null || y === '') return -1; return (typeof x === 'number' ? x - y : String(x).localeCompare(String(y), undefined, {numeric: true})) * lDir; });
    var still = 0, dr = {}, tk = {};
    lView.forEach(function (r) { if (r.still) still++; dr[r.u] = 1; if (r.unit) tk[r.unit] = 1; });
    $('stats').innerHTML = '<div class="stat"><div class="k">Truck visits</div><div class="v">' + lView.length + '</div></div><div class="stat"><div class="k">Still logged in</div><div class="v">' + still + '</div></div><div class="stat"><div class="k">Drivers</div><div class="v">' + Object.keys(dr).length + '</div></div><div class="stat"><div class="k">Trucks</div><div class="v">' + Object.keys(tk).length + '</div></div>';
    $('ltbl').tBodies[0].innerHTML = lView.map(function (r) {
      return '<tr><td><a class="dl" href="../driver-log/?driver%5B%5D=' + encodeURIComponent(r.u) + '" title="Open the driver log">' + esc(r.name) + '</a></td><td>' + esc(r.unit) + '</td><td class="nw">' + esc((r.inAt || '').slice(0, 16)) + '</td><td class="nw">' + (r.still ? '<span class="sp in">Still in</span>' : esc((r.outAt || '').slice(0, 16))) + '</td><td class="n nw">' + esc(dur(r.mins)) + '</td><td>' + esc(r.inWhere) + '</td><td>' + esc(r.inGps) + '</td><td>' + esc(r.outWhere) + '</td><td>' + esc(r.outGps) + '</td></tr>';
    }).join('');
    $('lempty').style.display = lView.length ? 'none' : 'block';
    document.querySelectorAll('#ltbl th[data-k]').forEach(function (th) { th.classList.toggle('sorted', th.dataset.k === lSort); th.classList.toggle('desc', th.dataset.k === lSort && lDir < 0); });
  }
  document.querySelectorAll('#ltbl th[data-k]').forEach(function (th) { th.addEventListener('click', function () { if (lSort === th.dataset.k) lDir = -lDir; else { lSort = th.dataset.k; lDir = (th.dataset.k === 'inAt' || th.dataset.k === 'outAt' || th.dataset.k === 'mins') ? -1 : 1; } renderLogins(); }); });
  $('lEv').addEventListener('change', renderLogins); $('lQ').addEventListener('input', renderLogins);
  $('lDays').addEventListener('change', function () { location.search = '?days=' + $('lDays').value + '&tab=l'; });
  function showTab(t) {
    tab = t;
    $('tabH').classList.toggle('on', t === 'h'); $('tabL').classList.toggle('on', t === 'l');
    $('hoursPane').style.display = t === 'h' ? '' : 'none'; $('loginPane').style.display = t === 'l' ? '' : 'none';
    $('hoursCtl').style.display = t === 'h' ? 'contents' : 'none'; $('loginCtl').style.display = t === 'l' ? 'contents' : 'none';
    if (t === 'l') renderLogins(); else if (HOURS_OK) render(); else $('stats').innerHTML = '';
  }
  $('tabH').addEventListener('click', function () { showTab('h'); }); $('tabL').addEventListener('click', function () { showTab('l'); });
  if (/[?&]tab=l\b/.test(location.search)) showTab('l');
})();
</script>
</body>
</html>
