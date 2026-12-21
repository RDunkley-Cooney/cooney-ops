<?php
/**
 * Telematics > SpeedGauge Dashboard: driver leaderboard, fleet bar chart and a per-driver dashboard (KPIs, weekly trend, speed groups, highway/city, map).
 * Reads dbo.SpeedGaugeDriverTrend (weekly), dbo.vSpeedGaugeIncident, dbo.vSpeedGaugeDriverScoreNow, dbo.SpeedGaugeFleetScore. Read only. Driving behaviour only (no payroll data).
 */
$pageTitle = 'SpeedGauge Dashboard';
require __DIR__ . '/../../includes/functions.php';
require_page_access('telematics-speedgauge-dashboard');
$vd = function ($s) { $d = DateTime::createFromFormat('Y-m-d', (string)$s); return $d && $d->format('Y-m-d') === $s ? $s : null; };
$yday = date('Y-m-d', strtotime('-1 day'));   // today is never shown: SpeedGauge publishes a day late
$presets = ['custom' => 'Custom Range', 'yesterday' => 'Yesterday', 'last7' => 'Last 7 Days', 'last30' => 'Last 30 Days', 'thisweek' => 'This Week', 'thismonth' => 'This Month', 'thisyear' => 'This Year', 'lastyear' => 'Last Year'];
$rng = isset($presets[$_GET['r'] ?? '']) ? $_GET['r'] : ($vd($_GET['from'] ?? '') ? 'custom' : 'last30');
if ($rng === 'custom') { $to = $vd($_GET['to'] ?? '') ?: $yday; $from = $vd($_GET['from'] ?? '') ?: date('Y-m-d', strtotime($to . ' -29 days')); }
elseif ($rng === 'yesterday') { $from = $to = $yday; }
elseif ($rng === 'last7') { $to = $yday; $from = date('Y-m-d', strtotime($to . ' -6 days')); }
elseif ($rng === 'thisweek') { $to = $yday; $from = date('Y-m-d', strtotime('monday this week')); if ($from > $to) $from = $to; }
elseif ($rng === 'thismonth') { $to = $yday; $from = date('Y-m-01'); if ($from > $to) $from = date('Y-m-01', strtotime('-1 month')); }
elseif ($rng === 'thisyear') { $to = $yday; $from = date('Y-01-01'); if ($from > $to) $from = date('Y-01-01', strtotime('-1 year')); }
elseif ($rng === 'lastyear') { $from = date('Y-01-01', strtotime('-1 year')); $to = date('Y-12-31', strtotime('-1 year')); }
else { $to = $yday; $from = date('Y-m-d', strtotime($to . ' -29 days')); }
$mo = in_array($_GET['mo'] ?? '', array_map('strval', range(1, 12)), true) ? (int)$_GET['mo'] : 0; $qt = in_array($_GET['qt'] ?? '', ['Q1', 'Q2', 'Q3', 'Q4'], true) ? $_GET['qt'] : '';
if ($mo || $qt) {   // narrow to a month or quarter of the year the range ends in
    $Y = (int)substr($to, 0, 4); $m1 = $mo ?: ((int)substr($qt, 1) - 1) * 3 + 1; $m2 = $mo ?: $m1 + 2;
    $from = sprintf('%04d-%02d-01', $Y, $m1); $to = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $Y, $m2))); $rng = 'custom';
}
if ($to > $yday) $to = $yday; if ($from > $to) $from = $to;
$term = trim((string)($_GET['t'] ?? '')); $qry = trim((string)($_GET['q'] ?? '')); $termOpts = []; $unitOpts = [];
$drvSel = trim((string)($_GET['d'] ?? '')); $unit = trim((string)($_GET['u'] ?? '')); $minOver = 0;
$drvSel = trim((string)($_GET['d'] ?? ''));   // the driver shown in the detail panel ('' = whole fleet); the list always shows every driver
$err = ''; $drivers = []; $weeks = []; $inc = []; $fleetScore = null; $stale = false; $staleMin = 0; $drvOpts = [];
try {
    $pdo = get_pdo();
    try { foreach ($pdo->query("SELECT MinutesSinceSuccess AS M, IsStale AS S FROM dbo.vSpeedGaugeFeedStatus")->fetchAll(PDO::FETCH_ASSOC) as $r) { if ((int)$r['S']) { $stale = true; $staleMin = max($staleMin, (int)$r['M']); } } } catch (Throwable $e) {}
    try { foreach ($pdo->query("SELECT DISTINCT LTRIM(RTRIM(Terminal)) FROM dbo.PNetDriverData WHERE Terminal IS NOT NULL AND LTRIM(RTRIM(Terminal)) <> ''")->fetchAll(PDO::FETCH_COLUMN) as $tn) $termOpts[(string)$tn] = (string)$tn; ksort($termOpts, SORT_NATURAL | SORT_FLAG_CASE); } catch (Throwable $e) { $termOpts = []; }
    $tw = ''; $tp = [];
    if ($term !== '' && isset($termOpts[$term])) { $tw = ' AND LTRIM(RTRIM(t.TMWDriverID)) IN (SELECT LTRIM(RTRIM(DriverIDAlpha)) FROM dbo.PNetDriverData WHERE LTRIM(RTRIM(Terminal)) = :tm)'; $tp[':tm'] = $term; }
    $like = $qry === '' ? '' : '%' . str_replace(['%', '_', '['], ['[%]', '[_]', '[[]'], $qry) . '%';
    if ($like !== '') { $tw .= ' AND (t.DriverName LIKE :q1 OR t.TMWDriverID LIKE :q2)'; $tp[':q1'] = $tp[':q2'] = $like; }
    // weekly rows for the weeks that end in the dates (or the 6 days after, to cover a part week), drivers with a logged-in ID only
    $w = "t.Frequency = 'weekly' AND t.PeriodEnd >= :a AND t.PeriodEnd < DATEADD(day, 7, DATEADD(day, 1, CAST(:b AS date))) AND ISNULL(LTRIM(RTRIM(t.TMWDriverID)), '') <> ''" . $tw;
    $p = [':a' => $from, ':b' => $to] + $tp;
    $q = $pdo->prepare("SELECT LTRIM(RTRIM(t.TMWDriverID)) AS D, MAX(t.DriverName) AS N, SUM(t.Incidents) AS I, SUM(t.Observations) AS Ob, SUM(t.DistanceKm) AS K, SUM(t.AvgOverspeed * t.Incidents) AS AS_,
                               SUM(t.IncidentsHighway) AS IH, SUM(t.IncidentsCity) AS IC, MAX(s.Score) AS Sc, MAX(s.Percentile) AS Pc
                        FROM dbo.SpeedGaugeDriverTrend t LEFT JOIN dbo.vSpeedGaugeDriverScoreNow s ON s.TMWDriverID = t.TMWDriverID WHERE $w GROUP BY LTRIM(RTRIM(t.TMWDriverID))");
    $q->execute($p);
    $pc = function ($a, $b) { return (float)$b > 0 ? round((float)$a / (float)$b * 100, 3) : null; };
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $drivers[] = ['id' => (string)$r['D'], 'n' => trim((string)$r['N']) !== '' ? trim((string)$r['N']) : (string)$r['D'], 'p' => $pc($r['I'], $r['Ob']), 'i' => (int)$r['I'], 'ob' => (float)$r['Ob'], 'k' => (float)$r['K'],
        'a' => (float)$r['I'] > 0 ? round((float)$r['AS_'] / (float)$r['I'], 1) : null, 'ih' => (int)$r['IH'], 'ic' => (int)$r['IC'], 'sc' => $r['Sc'] === null ? null : (int)$r['Sc'], 'pct' => $r['Pc'] === null ? null : (float)$r['Pc']];
    usort($drivers, function ($x, $y) { return ($y['p'] ?? -1) <=> ($x['p'] ?? -1); });
    foreach ($drivers as $d) $drvOpts[$d['id']] = $d['n'] . ' (' . $d['id'] . ')';
    asort($drvOpts, SORT_NATURAL | SORT_FLAG_CASE);
    $wq = $pdo->prepare("SELECT LTRIM(RTRIM(t.TMWDriverID)) AS D, CONVERT(varchar(10), t.PeriodEnd, 120) AS PE, t.Incidents AS I, t.Observations AS Ob, t.DistanceKm AS K, t.IncidentsHighway AS IH, t.ObservationsHighway AS OH, t.IncidentsCity AS IC, t.ObservationsCity AS OC
                         FROM dbo.SpeedGaugeDriverTrend t WHERE $w ORDER BY t.PeriodEnd");
    $wq->execute($p);
    foreach ($wq->fetchAll(PDO::FETCH_ASSOC) as $r) $weeks[] = [(string)$r['D'], (string)$r['PE'], (int)$r['I'], (float)$r['Ob'], (float)$r['K'], (int)$r['IH'], (float)$r['OH'], (int)$r['IC'], (float)$r['OC']];
    $iw = 'IncidentTime >= :a AND IncidentTime < DATEADD(day, 1, :b) AND Latitude IS NOT NULL AND ISNULL(LTRIM(RTRIM(TMWDriverID)), \'\') <> \'\''; $ip = [':a' => $from, ':b' => $to];
    if ($term !== '' && isset($termOpts[$term])) { $iw .= ' AND LTRIM(RTRIM(TMWDriverID)) IN (SELECT LTRIM(RTRIM(DriverIDAlpha)) FROM dbo.PNetDriverData WHERE LTRIM(RTRIM(Terminal)) = :tm)'; $ip[':tm'] = $term; }
    if ($like !== '') { $iw .= ' AND (DriverName LIKE :q1 OR TMWDriverID LIKE :q2)'; $ip[':q1'] = $ip[':q2'] = $like; }
    $iq = $pdo->prepare("SELECT TOP 5001 CONVERT(varchar(19), IncidentTime, 120) AS t, LTRIM(RTRIM(TMWDriverID)) AS D, LTRIM(RTRIM(Vehicle)) AS V, SpeedLimit AS L, Speed AS S, OverLimit AS O, Location AS Loc, Latitude AS La, Longitude AS Lo FROM dbo.vSpeedGaugeIncident WHERE $iw ORDER BY IncidentTime DESC");
    $iq->execute($ip);
    foreach ($iq->fetchAll(PDO::FETCH_ASSOC) as $r) { if (count($inc) >= 5000) break; $inc[] = [(string)$r['t'], (string)$r['D'], (string)$r['V'], $r['L'] === null ? null : (float)$r['L'], $r['S'] === null ? null : (float)$r['S'], $r['O'] === null ? 0 : (float)$r['O'], trim((string)$r['Loc']), (float)$r['La'], (float)$r['Lo']]; }
    try {   // the worst incident per driver in the dates (highest km/h over the limit), with the speed, the limit and the day
        $mw = str_replace(' AND Latitude IS NOT NULL', '', $iw);
        $mq = $pdo->prepare("SELECT D, O, S, L, T FROM (SELECT LTRIM(RTRIM(TMWDriverID)) AS D, OverLimit AS O, Speed AS S, SpeedLimit AS L, CONVERT(varchar(10), IncidentTime, 120) AS T, ROW_NUMBER() OVER (PARTITION BY LTRIM(RTRIM(TMWDriverID)) ORDER BY OverLimit DESC, IncidentTime DESC) AS rn FROM dbo.vSpeedGaugeIncident WHERE $mw) x WHERE rn = 1");
        $mq->execute($ip); $mxBy = [];
        foreach ($mq->fetchAll(PDO::FETCH_ASSOC) as $r) $mxBy[(string)$r['D']] = $r;
        foreach ($drivers as $k => $d) if (isset($mxBy[$d['id']])) { $m = $mxBy[$d['id']]; $drivers[$k]['mx'] = $m['O'] === null ? null : (float)$m['O']; $drivers[$k]['ms'] = $m['S'] === null ? null : (float)$m['S']; $drivers[$k]['ml'] = $m['L'] === null ? null : (float)$m['L']; $drivers[$k]['mt'] = (string)$m['T']; }
    } catch (Throwable $e) { }
    try { $r = $pdo->query("SELECT TOP 1 Period AS P, Score AS S, CountryP50 AS P50 FROM dbo.SpeedGaugeFleetScore ORDER BY Period DESC")->fetch(PDO::FETCH_ASSOC); if ($r) $fleetScore = ['s' => (int)$r['S'], 'm' => (int)$r['P50']]; } catch (Throwable $e) {}
} catch (Throwable $e) { $err = safe_err($e); }
$breadcrumb = '<a href="' . BASE_URL . '/telematics/">Telematics Reports</a> / SpeedGauge Dashboard';
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/ui.php';
$totI = array_sum(array_column($drivers, 'i')); $totOb = array_sum(array_column($drivers, 'ob')); $totK = array_sum(array_column($drivers, 'k'));
?>
<style>
  main.page{max-width:none !important; width:100%; box-sizing:border-box; padding:0 !important;}
  main.page > header.ui-filters, main.page > form > header.ui-filters{margin-left:0 !important; margin-right:0 !important;}
  main.page .ui-stats{margin-left:0 !important; margin-right:0 !important;}
  .db-body{padding:8px 12px 20px;} .db-stale{background:#fdf0d3; color:#8a5a00; border:1px solid #e8cf8f; border-radius:6px; padding:6px 10px; font-size:12.5px; margin-bottom:8px;}
  .db-card{background:#fff; border:1px solid var(--line); border-radius:8px; padding:10px 12px; min-width:0;} .db-card h3{margin:0 0 6px; font-size:12px; font-weight:700; color:var(--ink-soft); text-transform:uppercase; letter-spacing:.04em;}
  .db-grid{display:grid; gap:8px; grid-template-columns:minmax(0,1fr);} @media (min-width:1100px){.db-grid{grid-template-columns:minmax(330px,.8fr) minmax(0,2fr); align-items:start;} .db-grid > .db-list{max-height:none; height:0; min-height:100%; align-self:stretch;}}
  .db-list{max-height:calc(100vh - 360px); min-height:300px; overflow:auto; padding:0;} .db-list table{width:100%; border-collapse:collapse; font-size:12.5px;} .db-list th{position:sticky; top:0; background:#fff; z-index:2; text-align:left; padding:6px 8px; border-bottom:1px solid var(--line); color:var(--ink-soft); font-weight:600; cursor:pointer; white-space:nowrap;} .db-list th.num,.db-list td.num{text-align:right; font-variant-numeric:tabular-nums;}
  .db-list td{padding:4px 8px; border-bottom:1px solid #eef1f5;} .db-list tbody tr{cursor:pointer;} .db-list tbody tr:hover td{background:#f3f7fb;} .db-list tr.on td{background:#fff3c4;}
  .db-g td.h,.db-h{font-weight:700;} .hg{background:#d8efe0;} .ha{background:#fbeabd;} .hr{background:#f6cfc9;}
  .db-right{display:grid; gap:8px; grid-template-columns:minmax(0,1fr); align-content:start;} @media (min-width:1300px){.db-right{grid-template-columns:minmax(0,1fr) minmax(0,1fr);} .db-wide{grid-column:1 / -1;}}
  .db-title{display:flex; align-items:baseline; gap:10px; flex-wrap:wrap;} .db-title b{font-size:20px;} .db-title span{color:var(--ink-soft); font-size:12.5px;} .db-title button{margin-left:auto; border:1px solid var(--line); background:#fff; border-radius:6px; padding:3px 10px; cursor:pointer; font-size:12px;}
  .stat-bar{display:flex; flex-wrap:wrap; gap:0; background:#efece2; border-bottom:1px solid var(--line,#e4e0d6); font-family:'Helvetica Neue',Arial,sans-serif;}
  .stat-bar .stat{padding:6px 16px; border-right:1px solid var(--line,#e4e0d6); flex:0 0 auto; min-width:96px;}
  .stat-bar .stat .k{font-size:9px; text-transform:uppercase; letter-spacing:.05em; color:var(--muted,#5b6472); white-space:nowrap;}
  .stat-bar .stat .v{font-size:15px; font-weight:700; color:var(--navy,#0e1a2e); font-family:'Iowan Old Style',Georgia,serif; white-space:nowrap;} .stat-bar .stat .v.flag{color:var(--red,#b23a2e);} .stat-bar .stat .v.g{color:#2f8f5b;} .stat-bar .stat .v.a{color:#b07a00;} .stat-bar .stat .v.r{color:#b23a2e;}
  .stat-bar .stat .s{font-size:10px; color:var(--muted,#5b6472); white-space:nowrap;}
  .db-kpis{display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)); gap:6px;} .db-kpi{background:#fff; border:1px solid var(--line); border-radius:6px; padding:4px 10px; line-height:1.2;} .db-kpi .k{display:block; font-size:10px; color:var(--ink-soft); text-transform:uppercase; letter-spacing:.04em;} .db-kpi .v{display:inline; font-size:17px; font-weight:700;} .db-kpi .s{display:inline; font-size:11px; color:var(--ink-soft); margin-left:6px;} .db-kpi.g .v{color:#1f7a4a;} .db-kpi.a .v{color:#9a6b00;} .db-kpi.r .v{color:#b23a2e;}
  .db-leg{display:flex; gap:14px; flex-wrap:wrap; font-size:12px; margin-top:6px;} .db-leg i{display:inline-block; width:12px; height:12px; border-radius:2px; margin-right:5px; vertical-align:-1px;}
  svg.db-svg{width:100%; height:auto; display:block;} svg text{font-family:inherit; fill:var(--ink-soft); font-size:11px;} .db-bar{cursor:pointer;}
  /* click a chart's title to fill the space of all four charts; click again (or Esc) to go back */
  .db-exp > h3{cursor:pointer;} .db-exp > h3::after{content:'\2922'; float:right; font-size:14px; color:var(--ink-soft);} .db-exp.db-max > h3::after{content:'\2921';}
  .db-right.has-max > .db-exp:not(.db-max){display:none;} .db-right.has-max > .db-exp.db-max{grid-column:1 / -1;}
  .db-exp.db-max .db-svg{max-height:calc(100vh - 380px); width:100%;} .db-exp.db-max #dbMap{height:calc(100vh - 380px); min-height:340px;}
  #dbMap{height:340px; border-radius:6px;} .leaflet-tooltip{white-space:normal !important; max-width:300px; width:max-content; line-height:1.35;}
  #dbTip{position:fixed; z-index:5000; background:#1d2733; color:#fff; font-size:12px; padding:5px 9px; border-radius:5px; pointer-events:none; display:none; max-width:260px; line-height:1.35;}
</style>
<?php
$so = function ($name, $label, $opts, $sel) { $o = '<option value="">' . h($label) . ': All</option>'; foreach ($opts as $v => $l) $o .= '<option value="' . h((string)$v) . '"' . ((string)$v === (string)$sel ? ' selected' : '') . '>' . h((string)$l) . '</option>'; return '<select name="' . h($name) . '" class="month-select">' . $o . '</select>'; };
$mn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']; $mOpt = '<option value="">All Months</option>'; foreach ($mn as $i => $nm) $mOpt .= '<option value="' . ($i + 1) . '"' . ($mo === $i + 1 ? ' selected' : '') . '>' . $nm . '</option>';
$qOpt = '<option value="">All Quarters</option>'; foreach (['Q1' => 'Q1 (Jan&ndash;Mar)', 'Q2' => 'Q2 (Apr&ndash;Jun)', 'Q3' => 'Q3 (Jul&ndash;Sep)', 'Q4' => 'Q4 (Oct&ndash;Dec)'] as $k => $l) $qOpt .= '<option value="' . $k . '"' . ($qt === $k ? ' selected' : '') . '>' . $l . '</option>';
$pOpt = ''; foreach ($presets as $k => $l) $pOpt .= '<option value="' . $k . '"' . ($rng === $k ? ' selected' : '') . '>' . h($l) . '</option>';
echo '<form method="get" id="sgForm">';
echo '<header class="ui-filters"><button type="button" class="filters-toggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button><div class="controls">';
echo '<div class="control-group" id="assetSelectionsGroup"><div style="display:flex; align-items:center; justify-content:space-between; width:100%; gap:8px;"><span class="control-group-label">Asset Selections</span><button type="button" id="sgReset" title="Reset Terminal, Driver and search back to All" style="background:none; border:none; color:var(--amber); font-size:9px; text-transform:uppercase; letter-spacing:.05em; text-decoration:underline; cursor:pointer; font-family:inherit; padding:0;">Reset</button></div>';
echo '<div class="control-group-row sel-grid">' . $so('t', 'Terminal', $termOpts, $term) . $so('d', 'Driver', $drvOpts, $drvSel) . '<input type="text" name="q" class="asset-search-input" value="' . h($qry) . '" placeholder="Search driver&hellip;" autocomplete="off"></div></div>';
echo '<div class="control-group" id="dateSelectionsGroup"><span class="control-group-label">Date Selections</span><div class="control-group-row"><select name="r" class="month-select" style="width:100%; max-width:none;" onchange="this.form.mo.value=\'\'; this.form.qt.value=\'\'">' . $pOpt . '</select></div>';
echo '<div class="control-group-row"><div class="date-range-box"><input type="date" class="date-input" name="from" value="' . h($from) . '" max="' . h($yday) . '" onchange="this.form.r.value=\'custom\'; this.form.mo.value=\'\'; this.form.qt.value=\'\'"><span class="date-range-sep">to</span><input type="date" class="date-input" name="to" value="' . h($to) . '" max="' . h($yday) . '" onchange="this.form.r.value=\'custom\'; this.form.mo.value=\'\'; this.form.qt.value=\'\'"></div></div>';
echo '<div class="control-group-row"><select name="mo" class="month-select" onchange="this.form.qt.value=\'\'">' . $mOpt . '</select><select name="qt" class="month-select" onchange="this.form.mo.value=\'\'">' . $qOpt . '</select></div></div>';
echo '</div></header></form>';
echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#sgForm select"), function (s) { s.addEventListener("change", function () { s.form.submit(); }); }); Array.prototype.forEach.call(document.querySelectorAll("#sgForm input:not([type=hidden])"), function (i) { i.addEventListener("change", function () { i.form.submit(); }); i.addEventListener("keydown", function (e) { if (e.key === "Enter") { e.preventDefault(); i.form.submit(); } }); }); document.getElementById("sgReset").addEventListener("click", function () { var f = document.getElementById("sgForm"); f.t.value = ""; f.d.value = ""; f.q.value = ""; f.submit(); });</script>';
$fp = $totOb > 0 ? $totI / $totOb * 100 : null;
echo '<div class="stat-bar" id="dbStats"></div>';
?>
<div class="db-body" id="dbBody">
<?php if ($err !== ''): ?><div class="db-stale">Could not load SpeedGauge data: <?= h($err) ?></div><?php endif; ?>
<?php if ($stale): ?><div class="db-stale">The hourly SpeedGauge loader has not succeeded for <?= (int)$staleMin ?> minutes, so the newest data may be missing.</div><?php endif; ?>
<?php if (!$drivers && $err === ''): ?><div class="db-stale">No SpeedGauge driver data for these dates.</div><?php endif; ?>
<div class="db-card" style="margin-bottom:8px;"><h3>Driver average &mdash; % of readings speeding (click a bar to open the driver)</h3><div id="dbBars"></div>
  <div class="db-leg"><span><i style="background:#2f8f5b"></i>At or under fleet average</span><span><i style="background:#d9a100"></i>Up to twice the average</span><span><i style="background:#c0392b"></i>More than twice the average</span><span><i style="background:#1d2733;height:2px;margin-top:5px"></i>Fleet average</span></div></div>
<div class="db-grid">
  <div class="db-card db-list"><table id="dbTbl"><thead><tr><th data-k="n">Driver</th><th class="num" data-k="sc">Score</th><th class="num" data-k="p">% spd</th><th class="num" data-k="i">Inc</th><th class="num" data-k="r">/1,000 km</th></tr></thead><tbody></tbody></table></div>
  <div class="db-right">
    <div class="db-wide db-title"><b id="dbName">Whole fleet</b><span id="dbSub"></span><button type="button" id="dbClear" style="display:none">Back to whole fleet</button></div>
    <div class="db-card db-exp"><h3 title="Click to enlarge">Weekly % speeding</h3><div id="dbTrend"></div><div class="db-leg" id="dbTrendLeg"></div></div>
    <div class="db-card db-exp"><h3 title="Click to enlarge">Incidents by speed over the limit, per week</h3><div id="dbStack"></div><div class="db-leg"><span><i style="background:#f2c94c"></i>Under 10 km/h</span><span><i style="background:#f2994a"></i>10&ndash;19</span><span><i style="background:#d9480f"></i>20&ndash;29</span><span><i style="background:#a61e1e"></i>30+</span></div></div>
    <div class="db-card db-exp"><h3 title="Click to enlarge">Highway vs city incidents</h3><div id="dbDonut"></div></div>
    <div class="db-card db-exp"><h3 title="Click to enlarge">Where it happened</h3><div id="dbMap"></div></div>
  </div>
</div>
</div>
<div id="dbTip"></div>
<script><?php readfile(__DIR__ . '/../../assets/map-basemap.js'); ?></script>
<script>
(function () {
  "use strict";
  var STALE = <?= json_encode($stale ? 'Stale (' . $staleMin . ' min)' : 'Current') ?>, DRV = <?= json_encode($drivers, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>, WK = <?= json_encode($weeks) ?>, INC = <?= json_encode($inc, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>, SCORE = <?= json_encode($fleetScore) ?>;
  var sel = <?= json_encode($drvSel) ?>, sortK = 'p', sortD = -1, byId = {}, map = null, grp = null;
  var MN = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
  DRV.forEach(function (d) { d.r = d.k > 0 ? d.i / d.k * 1000 : null; byId[d.id] = d; });
  if (!byId[sel]) sel = '';
  var fleetP = (function () { var i = 0, o = 0; DRV.forEach(function (d) { i += d.i; o += d.ob; }); return o > 0 ? i / o * 100 : 0; })();
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  function f1(v, n) { return v == null ? '-' : Number(v).toFixed(n == null ? 1 : n); }
  function band(p) { return p == null ? '' : p <= fleetP ? 'g' : p <= fleetP * 2 ? 'a' : 'r'; }
  var COL = { g: '#2f8f5b', a: '#d9a100', r: '#c0392b' };
  function lab(d) { return MN[+d.slice(5, 7) - 1] + ' ' + (+d.slice(8, 10)); }
  var tip = document.getElementById('dbTip');
  function showTip(e, html) { tip.innerHTML = html; tip.style.display = 'block'; tip.style.left = Math.min(window.innerWidth - 270, e.clientX + 12) + 'px'; tip.style.top = (e.clientY + 14) + 'px'; }
  function hideTip() { tip.style.display = 'none'; }
  function wire(root) { Array.prototype.forEach.call(root.querySelectorAll('[data-tip]'), function (el) { el.addEventListener('mousemove', function (e) { showTip(e, el.getAttribute('data-tip')); }); el.addEventListener('mouseleave', hideTip); }); }

  function bars() {
    var a = DRV.filter(function (d) { return d.p != null; }), W = 1000, H = 190, L = 34, B = 8, T = 10, n = a.length; var host = document.getElementById('dbBars');
    if (!n) { host.innerHTML = ''; return; }
    var mx = Math.max.apply(null, a.map(function (d) { return d.p; })) * 1.08 || 1, bw = (W - L) / n, s = '<svg class="db-svg" viewBox="0 0 ' + W + ' ' + H + '" preserveAspectRatio="none" style="height:190px">';
    for (var g = 0; g <= 4; g++) { var gv = mx * g / 4, y = H - B - (H - B - T) * g / 4; s += '<line x1="' + L + '" x2="' + W + '" y1="' + y + '" y2="' + y + '" stroke="#e4e8ee"/><text x="' + (L - 4) + '" y="' + (y + 4) + '" text-anchor="end">' + gv.toFixed(gv < 10 ? 1 : 0) + '%</text>'; }
    a.forEach(function (d, i) { var h = (H - B - T) * d.p / mx, x = L + i * bw + 1, w = Math.max(1.5, bw - 2);
      s += '<rect class="db-bar" data-id="' + esc(d.id) + '" data-tip="' + esc(d.n) + '<br>' + f1(d.p, 2) + '% speeding &middot; ' + d.i + ' incidents" x="' + x + '" y="' + (H - B - h) + '" width="' + w + '" height="' + h + '" rx="1.5" fill="' + COL[band(d.p)] + '"' + (d.id === sel ? ' stroke="#1d2733" stroke-width="2"' : (sel ? ' opacity=".45"' : '')) + '/>'; });
    var ya = H - B - (H - B - T) * fleetP / mx; s += '<line x1="' + L + '" x2="' + W + '" y1="' + ya + '" y2="' + ya + '" stroke="#1d2733" stroke-dasharray="5 4" stroke-width="1.5"/></svg>';
    host.innerHTML = s; wire(host); Array.prototype.forEach.call(host.querySelectorAll('.db-bar'), function (r) { r.addEventListener('click', function () { pick(r.getAttribute('data-id')); }); });
  }
  function list() {
    var a = DRV.slice(); a.sort(function (x, y) { var u = x[sortK], v = y[sortK]; if (sortK === 'n') return sortD * String(u).localeCompare(String(v)); if (u == null) return 1; if (v == null) return -1; return sortD * (u - v) || 0; });
    var h = ''; a.forEach(function (d) { var b = band(d.p); h += '<tr data-id="' + esc(d.id) + '"' + (d.id === sel ? ' class="on"' : '') + '><td>' + esc(d.n) + '</td><td class="num">' + (d.sc == null ? '' : d.sc) + '</td><td class="num h' + (b ? b : '') + ' db-h" style="' + (b === 'g' ? 'background:#d8efe0' : b === 'a' ? 'background:#fbeabd' : b === 'r' ? 'background:#f6cfc9' : '') + '">' + f1(d.p, 2) + '</td><td class="num">' + d.i + '</td><td class="num">' + f1(d.r, 2) + '</td></tr>'; });
    var tb = document.querySelector('#dbTbl tbody'); tb.innerHTML = h;
    Array.prototype.forEach.call(tb.querySelectorAll('tr'), function (r) { r.addEventListener('click', function () { pick(r.getAttribute('data-id')); }); });
    var on = tb.querySelector('tr.on'); if (on && on.scrollIntoView) { var c = document.querySelector('.db-list'); if (on.offsetTop < c.scrollTop || on.offsetTop > c.scrollTop + c.clientHeight - 30) c.scrollTop = Math.max(0, on.offsetTop - 60); }
  }
  Array.prototype.forEach.call(document.querySelectorAll('#dbTbl th'), function (th) { th.addEventListener('click', function () { var k = th.getAttribute('data-k'); if (sortK === k) sortD = -sortD; else { sortK = k; sortD = k === 'n' ? 1 : -1; } list(); }); });

  function weekly() {   // [{pe, i, ob, k, ih, ic}] for the selection (or the whole fleet)
    var m = {}; WK.forEach(function (r) { if (sel && r[0] !== sel) return; var o = m[r[1]] || (m[r[1]] = { pe: r[1], i: 0, ob: 0, k: 0 }); o.i += r[2]; o.ob += r[3]; o.k += r[4]; });
    return Object.keys(m).sort().map(function (k) { return m[k]; });
  }
  function fleetWeekly() { var save = sel; sel = ''; var r = weekly(); sel = save; return r; }
  function line(ser, host, legHost) {
    var W = 560, H = 210, L = 38, R = 10, T = 10, B = 24, all = [], xs = {};
    ser.forEach(function (s) { s.pts.forEach(function (p) { if (p.y != null) all.push(p.y); xs[p.x] = 1; }); });
    var X = Object.keys(xs).sort(); if (!X.length) { host.innerHTML = '<div style="color:var(--ink-soft);font-size:12.5px">No data.</div>'; return; }
    var mx = Math.max.apply(null, all.concat([0.1])) * 1.1, px = function (i) { return L + (X.length === 1 ? (W - L - R) / 2 : (W - L - R) * i / (X.length - 1)); }, py = function (v) { return H - B - (H - B - T) * v / mx; };
    var s = '<svg class="db-svg" viewBox="0 0 ' + W + ' ' + H + '">';
    for (var g = 0; g <= 4; g++) { var y = py(mx * g / 4); s += '<line x1="' + L + '" x2="' + (W - R) + '" y1="' + y + '" y2="' + y + '" stroke="#e4e8ee"/><text x="' + (L - 4) + '" y="' + (y + 4) + '" text-anchor="end">' + (mx * g / 4).toFixed(mx < 10 ? 1 : 0) + '%</text>'; }
    var step = Math.ceil(X.length / 8); X.forEach(function (x, i) { if (i % step === 0) s += '<text x="' + px(i) + '" y="' + (H - 6) + '" text-anchor="middle">' + lab(x) + '</text>'; });
    ser.forEach(function (sr) { var d = '', up = false; sr.pts.forEach(function (p) { var i = X.indexOf(p.x); if (p.y == null) { up = false; return; } d += (up ? 'L' : 'M') + px(i).toFixed(1) + ' ' + py(p.y).toFixed(1); up = true; });
      s += '<path d="' + d + '" fill="none" stroke="' + sr.c + '" stroke-width="2"' + (sr.dash ? ' stroke-dasharray="5 4"' : '') + ' stroke-linejoin="round"/>';
      sr.pts.forEach(function (p) { if (p.y == null) return; var i = X.indexOf(p.x); s += '<circle cx="' + px(i).toFixed(1) + '" cy="' + py(p.y).toFixed(1) + '" r="' + (sr.dash ? 3 : 4) + '" fill="' + sr.c + '" stroke="#fff" stroke-width="2" data-tip="' + esc(sr.n) + '<br>Week ending ' + lab(p.x) + ': ' + p.y.toFixed(2) + '%"/>'; }); });
    host.innerHTML = s + '</svg>'; wire(host); legHost.innerHTML = ser.map(function (sr) { return '<span><i style="background:' + sr.c + ';height:3px;margin-top:5px"></i>' + esc(sr.n) + '</span>'; }).join('');
  }
  function trend() {
    var a = weekly(), f = fleetWeekly(), ser = [];
    ser.push({ n: 'Fleet', c: '#8a94a3', dash: !!sel, pts: f.map(function (w) { return { x: w.pe, y: w.ob > 0 ? w.i / w.ob * 100 : null }; }) });
    if (sel) ser.push({ n: byId[sel].n, c: '#2c5f8a', pts: a.map(function (w) { return { x: w.pe, y: w.ob > 0 ? w.i / w.ob * 100 : null }; }) });
    line(ser, document.getElementById('dbTrend'), document.getElementById('dbTrendLeg'));
  }
  function incSel() { return INC.filter(function (r) { return !sel || r[1] === sel; }); }
  function mondayKey(t) { var d = new Date(t.slice(0, 10) + 'T00:00:00'); var wd = (d.getDay() + 6) % 7; d.setDate(d.getDate() - wd); return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
  function stack() {
    var a = incSel(), m = {}; a.forEach(function (r) { var k = mondayKey(r[0]), o = m[k] || (m[k] = [0, 0, 0, 0]), v = r[5]; o[v < 10 ? 0 : v < 20 ? 1 : v < 30 ? 2 : 3]++; });
    var K = Object.keys(m).sort(), host = document.getElementById('dbStack'); if (!K.length) { host.innerHTML = '<div style="color:var(--ink-soft);font-size:12.5px">No incidents with a position.</div>'; return; }
    var W = 560, H = 210, L = 38, R = 10, T = 10, B = 24, mx = Math.max.apply(null, K.map(function (k) { return m[k].reduce(function (x, y) { return x + y; }, 0); })), bw = (W - L - R) / K.length, C = ['#f2c94c', '#f2994a', '#d9480f', '#a61e1e'], N = ['Under 10', '10-19', '20-29', '30+'];
    var s = '<svg class="db-svg" viewBox="0 0 ' + W + ' ' + H + '">'; for (var g = 0; g <= 4; g++) { var y = H - B - (H - B - T) * g / 4; s += '<line x1="' + L + '" x2="' + (W - R) + '" y1="' + y + '" y2="' + y + '" stroke="#e4e8ee"/><text x="' + (L - 4) + '" y="' + (y + 4) + '" text-anchor="end">' + Math.round(mx * g / 4) + '</text>'; }
    var step = Math.ceil(K.length / 8);
    K.forEach(function (k, i) { var x = L + i * bw + Math.min(6, bw * .15), w = Math.max(3, bw - Math.min(12, bw * .3)), yb = H - B; if (i % step === 0) s += '<text x="' + (x + w / 2) + '" y="' + (H - 6) + '" text-anchor="middle">' + lab(k) + '</text>';
      for (var j = 0; j < 4; j++) { var h = (H - B - T) * m[k][j] / mx; if (!m[k][j]) continue; s += '<rect x="' + x + '" y="' + (yb - h) + '" width="' + w + '" height="' + Math.max(0, h - 1.5) + '" fill="' + C[j] + '" data-tip="Week of ' + lab(k) + '<br>' + N[j] + ' km/h over: ' + m[k][j] + '"/>'; yb -= h; } });
    host.innerHTML = s + '</svg>'; wire(host);
  }
  function donut() {
    var h = 0, c = 0; if (sel) { h = byId[sel].ih; c = byId[sel].ic; } else DRV.forEach(function (d) { h += d.ih; c += d.ic; });
    var host = document.getElementById('dbDonut'), t = h + c; if (!t) { host.innerHTML = '<div style="color:var(--ink-soft);font-size:12.5px">No incidents.</div>'; return; }
    var R = 62, C = 2 * Math.PI * R, ph = h / t, s = '<div style="display:flex; align-items:center; gap:24px; flex-wrap:wrap"><svg viewBox="0 0 170 170" style="width:170px; height:170px"><g transform="rotate(-90 85 85)"><circle cx="85" cy="85" r="' + R + '" fill="none" stroke="#7fa6c4" stroke-width="24" data-tip="City: ' + c + ' (' + Math.round((1 - ph) * 100) + '%)"/><circle cx="85" cy="85" r="' + R + '" fill="none" stroke="#2c5f8a" stroke-width="24" stroke-dasharray="' + (C * ph - 2) + ' ' + C + '" data-tip="Highway: ' + h + ' (' + Math.round(ph * 100) + '%)"/></g><text x="85" y="90" text-anchor="middle" style="font-size:22px;font-weight:700;fill:var(--ink)">' + t + '</text></svg>';
    s += '<div class="db-leg" style="flex-direction:column; gap:6px"><span><i style="background:#2c5f8a"></i>Highway ' + h + ' (' + Math.round(ph * 100) + '%)</span><span><i style="background:#7fa6c4"></i>City ' + c + ' (' + Math.round((1 - ph) * 100) + '%)</span></div></div>'; host.innerHTML = s; wire(host);
  }
  function kpis() {
    var i = 0, ob = 0, k = 0, as = 0, d = sel ? byId[sel] : null;
    (d ? [d] : DRV).forEach(function (x) { i += x.i; ob += x.ob; k += x.k; as += (x.a || 0) * x.i; });
    var p = ob > 0 ? i / ob * 100 : null, cls = d ? band(p) : '', rate = k > 0 ? i / k * 1000 : null, t = '';
    function kp(k_, v, s, c) { t += '<div class="stat"><div class="k">' + k_ + '</div><div class="v ' + (c || '') + '">' + v + '</div>' + (s ? '<div class="s">' + s + '</div>' : '') + '</div>'; }
    if (d) kp('Safety Score', d.sc == null ? '-' : d.sc, d.pct == null ? '' : Math.round(d.pct) + 'th percentile' + (SCORE ? ' &middot; Cooney ' + SCORE.s : ''));
    else kp('Cooney score', SCORE ? SCORE.s : '-', SCORE ? 'Canada median ' + SCORE.m : '');
    kp('% speeding', p == null ? '-' : p.toFixed(2) + '%', d ? 'Fleet ' + fleetP.toFixed(2) + '%' : '', cls);
    kp('Incidents', i, '');
    kp('Avg km/h over', i > 0 ? (as / i).toFixed(1) : '-', '');
    var mxd = null; (d ? [d] : DRV).forEach(function (x) { if (x.mx != null && (mxd === null || x.mx > mxd.mx)) mxd = x; });
    kp('Max km/h over', mxd ? String(+(+mxd.mx).toFixed(1)) : '-', mxd ? (d ? '' : esc(mxd.n) + ' &middot; ') + (mxd.ms != null && mxd.ml != null ? mxd.ms + ' in a ' + mxd.ml + ' zone &middot; ' : '') + mxd.mt : '');
    kp('Distance', Math.round(k).toLocaleString() + ' km', '');
    kp('Incidents / 1,000 km', rate == null ? '-' : rate.toFixed(2), '');
    if (!d) kp('Drivers', DRV.length, '');
    kp('Data', STALE, '', STALE === 'Current' ? '' : 'flag');
    document.getElementById('dbStats').innerHTML = t;
  }
  function mapView() {
    var a = incSel(); if (!window.L) return;
    if (!map) { map = L.map('dbMap'); L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { subdomains: 'abc', attribution: '&copy; OpenStreetMap contributors', maxZoom: 19 }).addTo(map); if (window.addMapSatToggle) addMapSatToggle(map); grp = L.layerGroup().addTo(map); }
    grp.clearLayers(); var pts = [];
    a.forEach(function (r) { var o = r[5], c = o >= 30 ? '#a61e1e' : o >= 20 ? '#d9480f' : o >= 10 ? '#f2994a' : '#f2c94c', nm = byId[r[1]] ? byId[r[1]].n : r[1];
      var m = L.circleMarker([r[7], r[8]], { radius: 5, color: '#fff', weight: 1, fillColor: c, fillOpacity: .9 }).addTo(grp);
      m.bindTooltip(esc(nm) + '<br>' + r[0].slice(0, 16) + '<br>Unit ' + esc(r[2]) + ' &middot; ' + f1(r[4], 0) + ' in a ' + f1(r[3], 0) + '<br>' + f1(o, 0) + ' km/h over' + (r[6] ? '<br>' + esc(r[6]) : '')); pts.push([r[7], r[8]]); });
    setTimeout(function () { map.invalidateSize(); if (pts.length) map.fitBounds(pts, { padding: [20, 20], maxZoom: 14 }); else map.setView([44.2, -77.4], 7); }, 50);
  }
  function head() {
    var d = sel ? byId[sel] : null; document.getElementById('dbName').textContent = d ? d.n : 'Whole fleet';
    document.getElementById('dbSub').textContent = d ? d.id : (DRV.length + ' drivers');
    document.getElementById('dbClear').style.display = d ? '' : 'none';
  }
  function pick(id) { sel = sel === id ? '' : id; var u = new URL(location.href); if (sel) u.searchParams.set('d', sel); else u.searchParams.delete('d'); history.replaceState(null, '', u); var f = document.getElementById('sgForm'); if (f && f.d) f.d.value = sel; render(); }
  document.getElementById('dbClear').addEventListener('click', function () { pick(sel); });
  document.querySelector('.db-right').addEventListener('click', function (e) {
    var h = e.target.closest('.db-exp > h3'); if (!h) return;
    var c = h.parentNode, r = c.parentNode, on = !c.classList.contains('db-max');
    Array.prototype.forEach.call(r.querySelectorAll('.db-exp'), function (x) { x.classList.remove('db-max'); });
    if (on) c.classList.add('db-max'); r.classList.toggle('has-max', on);
    h.title = on ? 'Click to shrink' : 'Click to enlarge';
    if (typeof map !== 'undefined' && map) setTimeout(function () { map.invalidateSize(); render(); }, 60);
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { var m = document.querySelector('.db-exp.db-max > h3'); if (m) m.click(); } });
  function render() { head(); bars(); list(); kpis(); trend(); stack(); donut(); mapView(); }
  render();
  var l = document.createElement('link'); l.rel = 'stylesheet'; l.href = '<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.css'; document.head.appendChild(l);
  var s = document.createElement('script'); s.src = '<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js'; s.onload = mapView; document.head.appendChild(s);
  window.sgLock = function () {
    var b = document.getElementById('dbBody'); if (!b) return; var f = document.querySelector('footer'), fh = f ? f.offsetHeight : 0;
    b.style.height = Math.max(240, window.innerHeight - b.getBoundingClientRect().top - fh) + 'px'; b.style.overflow = 'auto'; b.style.boxSizing = 'border-box';
    document.documentElement.style.overflow = 'hidden'; document.body.style.overflow = 'hidden';
  };
  sgLock(); window.addEventListener('resize', sgLock); window.addEventListener('load', sgLock); setTimeout(sgLock, 300);
  var hdr = document.querySelector('header.ui-filters'); if (hdr) { var t = hdr.querySelector('.filters-toggle'); if (t) t.addEventListener('click', function () { setTimeout(sgLock, 50); setTimeout(sgLock, 250); }); }
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
