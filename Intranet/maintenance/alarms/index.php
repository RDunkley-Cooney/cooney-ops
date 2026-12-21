<?php
/**
 * Maintenance > Truck Alarms: alarms the trucks send through PeopleNet (battery, ignition, sudden start/stop, speed, fuel drop, DPF, DEF ...),
 * newest first, on a table and a map. Fuel drops with the ignition off (alarm types 16 and 17: possible theft or a leak) are listed first.
 * Reads dbo.vPNetAlarm (Eastern local times), dbo.vPNetOIFeedStatus (is the feed current) and dbo.DriverAssetInfo (driver name from the PNet ID). Read only.
 * Alarms only arrive from 2026-11-17 (no history), and only the alarms switched on in PFM > Settings.
 */
$pageTitle = 'Truck Alarms';
require __DIR__ . '/../../includes/functions.php';
require_page_access('maintenance-alarms');
require_once __DIR__ . '/../../includes/ui.php';
$isDate = function ($s) { return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4)); };
$today = date('Y-m-d');
$presets = ['custom' => 'Custom Range', 'today' => 'Today', 'yesterday' => 'Yesterday', 'last7' => 'Last 7 Days', 'last30' => 'Last 30 Days', 'thisweek' => 'This Week', 'thismonth' => 'This Month', 'thisyear' => 'This Year', 'lastyear' => 'Last Year'];
$rng = isset($presets[$_GET['r'] ?? '']) ? $_GET['r'] : ($isDate($_GET['from'] ?? '') ? 'custom' : 'last7');
if ($rng === 'custom') { $to = $isDate($_GET['to'] ?? '') ? $_GET['to'] : $today; $from = $isDate($_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-d', strtotime($to . ' -6 days')); }
elseif ($rng === 'today') { $from = $to = $today; }
elseif ($rng === 'yesterday') { $from = $to = date('Y-m-d', strtotime('-1 day')); }
elseif ($rng === 'last7') { $to = $today; $from = date('Y-m-d', strtotime('-6 days')); }
elseif ($rng === 'last30') { $to = $today; $from = date('Y-m-d', strtotime('-29 days')); }
elseif ($rng === 'thisweek') { $to = $today; $from = date('Y-m-d', strtotime('monday this week')); }
elseif ($rng === 'thismonth') { $to = $today; $from = date('Y-m-01'); }
elseif ($rng === 'thisyear') { $to = $today; $from = date('Y-01-01'); }
else { $from = date('Y-01-01', strtotime('-1 year')); $to = date('Y-12-31', strtotime('-1 year')); }
$mo = in_array($_GET['mo'] ?? '', array_map('strval', range(1, 12)), true) ? (int)$_GET['mo'] : 0; $qt = in_array($_GET['qt'] ?? '', ['Q1', 'Q2', 'Q3', 'Q4'], true) ? $_GET['qt'] : '';
if ($mo || $qt) {   // narrow to a month or quarter of the year the range ends in
    $Y = (int)substr($to, 0, 4); $m1 = $mo ?: ((int)substr($qt, 1) - 1) * 3 + 1; $m2 = $mo ?: $m1 + 2;
    $from = sprintf('%04d-%02d-01', $Y, $m1); $to = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $Y, $m2))); $rng = 'custom';
}
if ($from > $to) { $t = $from; $from = $to; $to = $t; }
$typeSel = (int)($_GET['ty'] ?? 0); $unitSel = trim((string)($_GET['u'] ?? '')); if (strlen($unitSel) > 12) $unitSel = substr($unitSel, 0, 12);
$drvSel = trim((string)($_GET['d'] ?? '')); if (strlen($drvSel) > 20) $drvSel = substr($drvSel, 0, 20);
$grpSel = in_array($_GET['g'] ?? '', ['fuel', 'emis', 'elec', 'drive', 'other'], true) ? $_GET['g'] : '';   // stat tile that is switched on
$LIMIT = 3000; $drivers = [];
$T0 = microtime(true); $TM = []; $err = ''; $rows = []; $types = []; $units = []; $total = 0; $stale = null;
try {
    $pdo = get_pdo();
    // one pass over the range gives the type, unit and driver lists (they cover the whole date range, so the drop-downs do not shrink once one is picked)
    $st = $pdo->prepare('SELECT AlarmTypeID, AlarmType, VehicleNumber, DriverID FROM dbo.vPNetAlarm WHERE AlarmTimeLocal >= :f AND AlarmTimeLocal < DATEADD(day, 1, CAST(:t AS date)) GROUP BY AlarmTypeID, AlarmType, VehicleNumber, DriverID');
    $st->execute([':f' => $from, ':t' => $to]);
    $dids = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $types[(int)$r['AlarmTypeID']] = $r['AlarmType'];
        if ($r['VehicleNumber'] !== null) $units[(string)$r['VehicleNumber']] = (string)$r['VehicleNumber'];
        if ($r['DriverID'] !== null && trim((string)$r['DriverID']) !== '') $dids[(string)$r['DriverID']] = 1;
    }
    asort($types, SORT_STRING | SORT_FLAG_CASE); asort($units, SORT_STRING);
    $TM['lists'] = round((microtime(true) - $T0) * 1000);
    $nm = [];   // driver names by ID: the Drivers list on Lists > Driver assets (PNet ID, then Emp #), then the payroll cross-reference as a fallback; the larger sources are only asked about IDs still unnamed
    $addNames = function ($q) use ($pdo, &$nm) {
        try { foreach ($pdo->query($q)->fetchAll(PDO::FETCH_ASSOC) as $r) { $k = strtoupper(trim((string)$r['k'])); $v = trim((string)$r['n']); if ($k !== '' && $v !== '' && !isset($nm[$k])) $nm[$k] = $v; } } catch (Throwable $e) { /* optional */ }
    };
    foreach (['SELECT PNetDriverID AS k, Driver AS n FROM dbo.DriverAssetInfo', 'SELECT [Emp #] AS k, Driver AS n FROM dbo.DriverAssetInfo', 'SELECT TMWDriverID AS k, EmployeeName AS n FROM dbo.PayrollEmployeeXref', 'SELECT PNetDriverID AS k, EmployeeName AS n FROM dbo.PayrollEmployeeXref'] as $q) $addNames($q);
    $miss = []; foreach (array_keys($dids) as $id) if (!isset($nm[strtoupper(trim((string)$id))])) $miss[] = $pdo->quote((string)$id);
    if ($miss) {
        $in = implode(',', array_slice($miss, 0, 500));
        $addNames("SELECT DriverID AS k, MAX(DriverName) AS n FROM dbo.vPNetPerformX WHERE DriverID IN ($in) AND DriverName IS NOT NULL GROUP BY DriverID");
        $addNames("SELECT DriverIDAlpha AS k, MAX(DriverName) AS n FROM dbo.PNetGPSData WHERE DriverIDAlpha IN ($in) AND GPSDateTime >= DATEADD(day, -14, " . $pdo->quote($from) . ") AND ISNULL(DriverIDAlpha, '') <> '' GROUP BY DriverIDAlpha");
    }
    $tc = function ($n) { $n = trim((string)$n); if ($n === '' || $n !== strtoupper($n) && $n !== strtolower($n)) return $n; $n = mb_convert_case(strtolower($n), MB_CASE_TITLE, 'UTF-8'); return preg_replace_callback('/\b(Mc|Mac(?=[a-z]{3}))([a-z])/', function ($m) { return $m[1] . strtoupper($m[2]); }, $n); };   // names stored all upper or all lower case are shown as Title Case; mixed case is left alone
    $lf = function ($n) use ($tc) {   // shown as Last, First ("Christopher Hamelink" -> "Hamelink, Christopher"); a name already written with a comma is kept; one word (a username or an ID) is left as it is
        $n = $tc($n); if ($n === '' || strpos($n, ',') !== false || strpos($n, ' ') === false) return $n;
        $w = preg_split('/\s+/', $n); $suf = ''; if (count($w) > 2 && preg_match('/^(jr\.?|sr\.?|ii|iii|iv)$/i', end($w))) $suf = ' ' . array_pop($w);
        $last = array_pop($w); while ($w && count($w) > 1 && preg_match('/^(de|del|di|da|van|von|der|la|le|st\.?)$/i', end($w))) $last = array_pop($w) . ' ' . $last;
        return $last . ', ' . implode(' ', $w) . $suf;
    };
    $nameOf = function ($id, $log = null) use (&$nm, $lf) { foreach ([$id, $log] as $x) { $k = strtoupper(trim((string)$x)); if ($k !== '' && isset($nm[$k])) return $lf($nm[$k]); } $l = trim((string)$log); return $l !== '' ? $lf($l) : trim((string)$id); };
    $TM['idnames'] = round((microtime(true) - $T0) * 1000);
    $where = 'a.AlarmTimeLocal >= :f AND a.AlarmTimeLocal < DATEADD(day, 1, CAST(:t AS date))'; $par = [':f' => $from, ':t' => $to];
    if ($typeSel) { $where .= ' AND a.AlarmTypeID = :ty'; $par[':ty'] = $typeSel; }
    if ($unitSel !== '') { $where .= ' AND a.VehicleNumber = :u'; $par[':u'] = $unitSel; }
    if ($drvSel !== '') { $where .= ' AND a.DriverID = :d'; $par[':d'] = $drvSel; }
    $cols = 'a.AlarmID, CONVERT(varchar(16), a.AlarmTimeLocal, 120) AS T, a.VehicleNumber, a.AlarmTypeID, a.AlarmType, a.Location, a.Latitude, a.Longitude, a.DriverID, a.FuelPctAtOff, a.FuelPctAtOn, a.FuelDropPct';
    $c = $pdo->prepare("SELECT COUNT(*) FROM dbo.vPNetAlarm a WHERE $where"); $c->execute($par); $total = (int)$c->fetchColumn();
    $st = $pdo->prepare("SELECT TOP $LIMIT $cols FROM dbo.vPNetAlarm a WHERE $where ORDER BY a.AlarmTimeLocal DESC");
    $st->execute($par); $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $TM['rows'] = round((microtime(true) - $T0) * 1000);
    foreach ($rows as $k => $r) { $rows[$k]['LogUser'] = null; $rows[$k]['GpsName'] = null; }
    $unres = []; foreach (array_keys($dids) as $id) if ($nameOf($id) === trim((string)$id)) $unres[] = (string)$id;   // driver IDs with no name in any list
    $needAny = false; foreach ($rows as $r) if ($nameOf($r['DriverID']) === trim((string)$r['DriverID'])) { $needAny = true; break; }
    if ($needAny || $unres) {   // the ELD log-in on that truck at that time, read once for the range and matched here
        try {
            $byTruck = [];   // the driver the asset table (Lists > Driver assets) has on each truck
            foreach (["SELECT LTRIM(RTRIM(Truck)) AS k, Driver AS n FROM dbo.DriverAssetInfo WHERE ISNULL(LTRIM(RTRIM(Truck)), '') <> '' AND ISNULL(LTRIM(RTRIM(Driver)), '') <> '' AND LeaveReason IS NULL", "SELECT LTRIM(RTRIM(Truck)) AS k, Driver AS n FROM dbo.DriverAssetInfo WHERE ISNULL(LTRIM(RTRIM(Truck)), '') <> '' AND ISNULL(LTRIM(RTRIM(Driver)), '') <> ''"] as $tq) {
                try { foreach ($pdo->query($tq)->fetchAll(PDO::FETCH_ASSOC) as $r) if (!isset($byTruck[(string)$r['k']])) $byTruck[(string)$r['k']] = trim((string)$r['n']); break; } catch (Throwable $e0) { /* try the plainer query */ }
            }
            $q = $pdo->prepare("SELECT l.PowerUnit AS U, l.DriverUsername AS D, l.DriverFirstName AS FN, l.DriverLastName AS LN, CONVERT(varchar(19), l.EffectiveAtLocal, 120) AS S, CONVERT(varchar(19), l.EndAtLocal, 120) AS E FROM dbo.vPSDriverLog l WHERE l.RecordKind = 'Status' AND l.EffectiveAtLocal < DATEADD(day, 1, CAST(:t AS date)) AND (l.EndAtLocal IS NULL OR l.EndAtLocal >= :f) ORDER BY l.EffectiveAtLocal");
            $q->execute([':f' => $from, ':t' => $to]); $lg = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $fn = trim((string)$r['FN']); $ln = trim((string)$r['LN']); if ($fn !== '' && $ln !== '') $r['D'] = $ln . ', ' . $fn; $lg[(string)$r['U']][] = $r; }   // the ELD's own first and last name, else the log-in
            $logAt = function ($veh, $t) use ($lg, $byTruck) { if (isset($byTruck[trim((string)$veh)])) return $byTruck[trim((string)$veh)]; foreach (array_reverse($lg[(string)$veh] ?? []) as $e) if ($e['S'] <= $t . ':59' && ($e['E'] === null || $e['E'] > $t . ':00')) return $e['D']; return null; };
            foreach ($rows as $k => $r) if ($nameOf($r['DriverID']) === trim((string)$r['DriverID'])) $rows[$k]['LogUser'] = $logAt($r['VehicleNumber'], $r['T']);
            if ($unres) {   // name the unnamed IDs for the driver filter too (whatever filters are on), from each one's latest alarm in the range
                $in = implode(',', array_map(function ($x) use ($pdo) { return $pdo->quote($x); }, array_slice($unres, 0, 500)));
                $q = $pdo->prepare("SELECT DriverID, VehicleNumber, CONVERT(varchar(16), MAX(AlarmTimeLocal), 120) AS T FROM dbo.vPNetAlarm WHERE AlarmTimeLocal >= :f AND AlarmTimeLocal < DATEADD(day, 1, CAST(:t AS date)) AND DriverID IN ($in) GROUP BY DriverID, VehicleNumber");
                $q->execute([':f' => $from, ':t' => $to]);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $u = $logAt($r['VehicleNumber'], $r['T']); $k = strtoupper(trim((string)$r['DriverID'])); if ($u !== null && trim($u) !== '' && !isset($nm[$k])) $nm[$k] = trim($u); }
            }
        } catch (Throwable $e) { /* names are optional */ }
    }
    foreach (array_keys($dids) as $id) $drivers[(string)$id] = $nameOf($id);
    asort($drivers, SORT_STRING | SORT_FLAG_CASE);
    $TM['names'] = round((microtime(true) - $T0) * 1000);
    foreach ($rows as $k => $r) $rows[$k]['DriverName'] = trim((string)$r['GpsName']) !== '' ? $lf($r['GpsName']) : $nameOf($r['DriverID'], $r['LogUser']);
    try { $fs = $pdo->query("SELECT IsStale, MinutesSinceSuccess FROM dbo.vPNetOIFeedStatus WHERE Feed = 'alarms'")->fetch(PDO::FETCH_ASSOC); if ($fs) $stale = $fs; } catch (Throwable $e) { /* optional */ }
} catch (Throwable $e) { $err = safe_err($e); }
$group = function ($id, $name) {   // colour group for the map and the stats
    if (in_array((int)$id, [16, 17], true) || preg_match('/fuel/i', $name)) return 'fuel';
    if (preg_match('/dpf|def|particulate|filter|fluid/i', $name)) return 'emis';
    if (preg_match('/batt|ignit|power|volt/i', $name)) return 'elec';
    if (preg_match('/speed|sudden|accel|brak|hard|rpm|idle/i', $name)) return 'drive';
    return 'other';
};
$GN = ['fuel' => 'Fuel drop / level', 'emis' => 'DPF / DEF', 'elec' => 'Battery / ignition', 'drive' => 'Driving (speed, sudden stop/start)', 'other' => 'Other'];
$GC = ['fuel' => '#c0392b', 'emis' => '#d9a100', 'elec' => '#2c5f8a', 'drive' => '#7a4fb0', 'other' => '#8a94a3'];
$cnt = array_fill_keys(array_keys($GN), 0); $trucks = []; $drops = [];
foreach ($rows as $k => $r) {
    $g = $group($r['AlarmTypeID'], (string)$r['AlarmType']); $rows[$k]['G'] = $g; $cnt[$g]++; $trucks[(string)$r['VehicleNumber']] = 1;
}
$all = count($rows); $nTrucks = count($trucks);
if ($grpSel !== '') $rows = array_values(array_filter($rows, function ($r) use ($grpSel) { return $r['G'] === $grpSel; }));
foreach ($rows as $r) if (in_array((int)$r['AlarmTypeID'], [16, 17], true)) $drops[] = $r;
usort($drops, function ($a, $b) { return (float)$b['FuelDropPct'] <=> (float)$a['FuelDropPct']; });
$pts = []; foreach ($rows as $i => $r) if ($r['Latitude'] !== null && $r['Longitude'] !== null && (float)$r['Latitude'] != 0) $pts[] = [$i, (float)$r['Latitude'], (float)$r['Longitude'], $r['G'], (string)$r['VehicleNumber'], (string)$r['AlarmType'], (string)$r['T'], (string)$r['Location'], (string)($r['DriverName'] ?: $r['DriverID'])];
$latest = $rows ? $rows[0]['T'] : '';
$breadcrumb = '<a href="' . BASE_URL . '/maintenance/">Maintenance Reports</a> / Truck Alarms';
require __DIR__ . '/../../includes/header.php';
$mn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']; $mOpt = '<option value="">All Months</option>'; foreach ($mn as $i => $nm) $mOpt .= '<option value="' . ($i + 1) . '"' . ($mo === $i + 1 ? ' selected' : '') . '>' . $nm . '</option>';
$qOpt = '<option value="">All Quarters</option>'; foreach (['Q1' => 'Q1 (Jan&ndash;Mar)', 'Q2' => 'Q2 (Apr&ndash;Jun)', 'Q3' => 'Q3 (Jul&ndash;Sep)', 'Q4' => 'Q4 (Oct&ndash;Dec)'] as $k => $l) $qOpt .= '<option value="' . $k . '"' . ($qt === $k ? ' selected' : '') . '>' . $l . '</option>';
$pOpt = ''; foreach ($presets as $k => $l) $pOpt .= '<option value="' . $k . '"' . ($rng === $k ? ' selected' : '') . '>' . h($l) . '</option>';
$clr = "this.form.mo.value=''; this.form.qt.value=''";
echo '<form method="get" id="alForm"><input type="hidden" name="g" value="'. h($grpSel) .'"><header class="ui-filters"><button type="button" class="filters-toggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button><div class="controls">';
echo '<div class="control-group" id="dateSelectionsGroup"><span class="control-group-label">Date Selections</span><div class="control-group-row"><select name="r" class="month-select" style="width:100%; max-width:none;" onchange="' . $clr . '">' . $pOpt . '</select></div>';
echo '<div class="control-group-row"><div class="date-range-box"><input type="date" class="date-input" name="from" value="' . h($from) . '" onchange="this.form.r.value=\'custom\'; ' . $clr . '"><span class="date-range-sep">to</span><input type="date" class="date-input" name="to" value="' . h($to) . '" onchange="this.form.r.value=\'custom\'; ' . $clr . '"></div></div>';
echo '<div class="control-group-row"><select name="mo" class="month-select" onchange="this.form.qt.value=\'\'">' . $mOpt . '</select><select name="qt" class="month-select" onchange="this.form.mo.value=\'\'">' . $qOpt . '</select></div></div>';
echo '<div class="control-group"><span class="control-group-label">Alarm</span><div class="control-group-row">' . ui_select('ty', [0 => 'All types'] + $types, (string)$typeSel) . ui_select('u', ['' => 'All units'] + $units, $unitSel) . ui_select('d', ['' => 'All drivers'] + $drivers, $drvSel) . '</div></div>';
echo '<div class="control-group"><span class="control-group-label">Search</span><div class="control-group-row"><input type="text" id="fQ" class="text-input" style="width:150px" placeholder="driver, unit, place" autocomplete="off"></div></div>';
echo '</div></header></form>';
echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#alForm select, #alForm input"), function (i) { i.addEventListener("change", function () { i.form.submit(); }); });</script>';
$isStale = $stale && (int)$stale['IsStale'];
$sb = [['Alarms', number_format($total), '', $grpSel === '', false], ['Trucks', $nTrucks, null, false, false], ['Fuel drops', $cnt['fuel'], 'fuel', $grpSel === 'fuel', $cnt['fuel'] > 0], ['Battery / ignition', $cnt['elec'], 'elec', $grpSel === 'elec', false], ['DPF / DEF', $cnt['emis'], 'emis', $grpSel === 'emis', false], ['Driving', $cnt['drive'], 'drive', $grpSel === 'drive', false],
       ['Latest', $latest !== '' ? date('M j, g:i A', strtotime($latest)) : '-', null, false, false], ['Data', $isStale ? 'Stale (' . (int)$stale['MinutesSinceSuccess'] . ' min)' : 'Current', null, false, $isStale]];
echo '<div class="stat-bar" id="alStats">';
foreach ($sb as $x) echo '<div class="stat' . ($x[2] !== null ? ' clickable' : '') . ($x[3] ? ' on' : '') . '"' . ($x[2] !== null ? ' data-cat="' . h($x[2]) . '"' : '') . '><div class="k">' . h($x[0]) . '</div><div class="v' . ($x[4] ? ' flag' : '') . '">' . h((string)$x[1]) . '</div></div>';
echo '</div>';
echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#alStats .stat.clickable"), function (t) { t.addEventListener("click", function () { var f = document.getElementById("alForm"); f.elements["g"].value = t.dataset.cat; f.submit(); }); });</script>';
?>
<style>
  main.page{max-width:none !important; width:100%; box-sizing:border-box; padding:0 !important;}
  main.page > header.ui-filters, main.page > form > header.ui-filters{margin-left:0 !important; margin-right:0 !important;}
  main.page .ui-stats{margin-left:0 !important; margin-right:0 !important;}
  .stat-bar{display:flex; flex-wrap:wrap; gap:0; background:#efece2; border-bottom:1px solid var(--line,#e4e0d6); font-family:'Helvetica Neue',Arial,sans-serif;}
  .stat-bar .stat{padding:6px 16px; border-right:1px solid var(--line,#e4e0d6); flex:0 0 auto; min-width:96px;}
  .stat-bar .stat .k{font-size:9px; text-transform:uppercase; letter-spacing:.05em; color:var(--muted,#5b6472); white-space:nowrap;}
  .stat-bar .stat .v{font-size:15px; font-weight:700; color:var(--navy,#0e1a2e); font-family:'Iowan Old Style',Georgia,serif; white-space:nowrap;} .stat-bar .stat .v.flag{color:var(--red,#b23a2e);}
  .stat-bar .stat.clickable{cursor:pointer;} .stat-bar .stat.clickable:hover{background:#e8e4d8;} .stat-bar .stat.on{background:#dfe8f5; box-shadow:inset 0 -3px 0 var(--navy,#0e1a2e);}
  .al-body{padding:10px 16px 12px;} .al-note{background:#fdf0d3; color:#8a5a00; border:1px solid #e8cf8f; border-radius:6px; padding:6px 10px; font-size:12.5px; margin-bottom:8px;}
  .al-grid{display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1.15fr); gap:12px; align-items:stretch;} .al-grid > #alMapCard{order:-1;} .al-left{display:flex; flex-direction:column; min-height:0; min-width:0;} .al-left .al-tw{flex:1 1 auto; min-height:120px; overflow:auto; border-bottom:1px solid var(--line,#e4e0d6);} .al-left .al-tw thead th{position:sticky; top:0; z-index:3; background:#f7f5ee;} #alMapCard{display:flex; flex-direction:column; min-height:0; margin-bottom:0;} #alMapCard #alMap{flex:1 1 auto; min-height:240px;}
  @media (max-width:1000px){ .al-grid{grid-template-columns:1fr;} }
  .al-card{background:#fff; border:1px solid var(--line,#e4e0d6); border-radius:8px; padding:10px 12px; margin-bottom:10px;} .al-card h3{margin:0 0 6px; font-size:11px; text-transform:uppercase; letter-spacing:.05em; color:#5b6472;}
  .al-drops{max-height:210px; overflow:auto;} .al-card table{border-collapse:collapse; width:100%; font-size:12.5px;} .al-card td, .al-card th{padding:3px 6px; text-align:left; border-bottom:1px solid #eceff4;} .al-card th{font-size:10.5px; color:#5b6472; text-transform:uppercase;}
  .al-card .n{text-align:right;} .al-bad{color:#b23a2e; font-weight:700;}
  #alMap{border-radius:6px;} .leaflet-tooltip{white-space:normal !important; max-width:300px; width:max-content; line-height:1.35;}
  .al-leg{display:flex; flex-wrap:wrap; gap:4px 14px; margin-top:6px; font-size:12px; color:#3a4658;} .al-leg i{display:inline-block; width:10px; height:10px; border-radius:50%; margin-right:5px;}
  .dt .gdot{display:inline-block; width:9px; height:9px; border-radius:50%; margin-right:6px;} #alTbl tbody tr{cursor:pointer;} #alTbl tbody tr.on td{background:#eaf1fb;}
</style>
<div class="al-body">
<?php if ($err !== ''): ?><div class="al-note">Could not load alarms: <?= h($err) ?></div><?php endif; ?>
<?php if ($stale && (int)$stale['IsStale']): ?><div class="al-note">The PeopleNet loader has not succeeded for <?= (int)$stale['MinutesSinceSuccess'] ?> minutes, so the newest alarms may be missing.</div><?php endif; ?>
<?php if ($total > $LIMIT): ?><div class="al-note">Showing the newest <?= number_format($LIMIT) ?> of <?= number_format($total) ?> alarms. Narrow the dates or pick a type or unit to see the rest.</div><?php endif; ?>
<div class="al-grid" id="alGrid">
  <div class="al-left">
    <div class="al-card"><h3>Fuel drops with the ignition off (<?= count($drops) ?>)</h3>
      <?php if ($drops): ?><div class="al-drops"><table><thead><tr><th>When</th><th>Unit</th><th>Driver</th><th class="n">Was</th><th class="n">Now</th><th class="n">Drop</th><th>Near</th></tr></thead><tbody>
      <?php foreach ($drops as $d): ?><tr data-i="<?= (int)array_search($d['AlarmID'], array_column($rows, 'AlarmID')) ?>" style="cursor:pointer"><td><?= h(date('M j, g:i A', strtotime($d['T']))) ?></td><td><?= h($d['VehicleNumber']) ?></td><td><?= h($d['DriverName'] ?: $d['DriverID']) ?></td><td class="n"><?= $d['FuelPctAtOff'] !== null ? h(round((float)$d['FuelPctAtOff'])) . '%' : '' ?></td><td class="n"><?= $d['FuelPctAtOn'] !== null ? h(round((float)$d['FuelPctAtOn'])) . '%' : '' ?></td><td class="n al-bad"><?= $d['FuelDropPct'] !== null ? h(round((float)$d['FuelDropPct'])) . '%' : '' ?></td><td><?= h($d['Location']) ?></td></tr><?php endforeach; ?>
      </tbody></table></div><?php else: ?><div style="color:#5b6472;font-size:13px">No fuel drops in this range.</div><?php endif; ?>
    </div>
    <div class="al-tw"><table class="report-table dt" id="alTbl"><thead><tr><th>When</th><th>Unit</th><th>Driver</th><th>Alarm</th><th>Near</th></tr></thead><tbody>
    <?php foreach ($rows as $i => $r): ?><tr data-i="<?= $i ?>"><td data-v="<?= h($r['T']) ?>"><?= h(date('M j, g:i A', strtotime($r['T']))) ?></td><td><?= h($r['VehicleNumber']) ?></td><td><?= h($r['DriverName'] ?: $r['DriverID']) ?></td><td><i class="gdot" style="background:<?= $GC[$r['G']] ?>"></i><?= h($r['AlarmType']) ?></td><td><?= h($r['Location']) ?></td></tr>
    <?php endforeach; if (!$rows): ?><tr><td colspan="5" style="color:#5b6472">No alarms in this range<?= $err === '' ? '. Alarms only arrive from Nov 17, 2026, and only the ones switched on in PFM > Settings.' : '.' ?></td></tr><?php endif; ?>
    </tbody></table></div>
  </div>
  <div class="al-card" id="alMapCard"><h3>Where they happened (<?= count($pts) ?> with a position)</h3><div id="alMap"></div>
    <div class="al-leg"><?php foreach ($GN as $k => $l): ?><span><i style="background:<?= $GC[$k] ?>"></i><?= h($l) ?></span><?php endforeach; ?></div></div>
</div>
</div>
<script><?php readfile(__DIR__ . '/../../assets/map-basemap.js'); ?></script>
<script>
(function () {
  "use strict";
  var PTS = <?= json_encode($pts, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?>, COL = <?= json_encode($GC) ?>, map = null, mk = {}, lay = null, QV = '';
  function esc(t) { return String(t == null ? '' : t).replace(/[&<>"]/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]; }); }
  function build() {
    if (!window.L || map) return;
    map = L.map('alMap'); L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { subdomains: 'abc', attribution: '&copy; OpenStreetMap contributors', maxZoom: 19 }).addTo(map);
    if (window.addMapSatToggle) addMapSatToggle(map);
    var g = L.layerGroup().addTo(map), b = []; lay = g;
    PTS.forEach(function (p) {
      var m = L.circleMarker([p[1], p[2]], { radius: p[3] === 'fuel' ? 8 : 6, color: '#fff', weight: 1.5, fillColor: COL[p[3]], fillOpacity: .9 }).addTo(g);
      m.bindTooltip('<b>' + esc(p[5]) + '</b><br>Unit ' + esc(p[4]) + (p[8] ? ' &middot; ' + esc(p[8]) : '') + '<br>' + esc(p[6]) + (p[7] ? '<br>' + esc(p[7]) : ''));
      m.on('click', function () { pick(p[0], false); }); mk[p[0]] = m; b.push([p[1], p[2]]);
    });
    setTimeout(function () { applyQ(); map.invalidateSize(); if (b.length) map.fitBounds(b, { padding: [20, 20], maxZoom: 13 }); else map.setView([44.2, -77.4], 7); }, 50);
  }
  function applyQ() {   // Search box: keeps the alarms whose row text (when, unit, driver, alarm, place) contains every word typed; the map pins follow
    var ws = QV.split(/\s+/).filter(Boolean), shown = {};
    Array.prototype.forEach.call(document.querySelectorAll('#alTbl tbody tr[data-i], .al-drops tbody tr[data-i]'), function (r) { var t = r.textContent.toLowerCase(), ok = ws.every(function (w) { return t.indexOf(w) >= 0; }); r.style.display = ok ? '' : 'none'; if (ok && r.closest('#alTbl')) shown[r.dataset.i] = 1; });
    if (map && lay) Object.keys(mk).forEach(function (i) { if (shown[i] || !ws.length) { if (!lay.hasLayer(mk[i])) lay.addLayer(mk[i]); } else lay.removeLayer(mk[i]); });
  }
  var fq = document.getElementById('fQ'); if (fq) { fq.addEventListener('input', function () { QV = fq.value.trim().toLowerCase(); applyQ(); }); fq.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); }); }
  function pick(i, pan) {   // a row click shows its pin; a pin click highlights its row
    Array.prototype.forEach.call(document.querySelectorAll('#alTbl tbody tr.on'), function (r) { r.classList.remove('on'); });
    var row = document.querySelector('#alTbl tbody tr[data-i="' + i + '"]'); if (row) { row.classList.add('on'); if (!pan) row.scrollIntoView({ block: 'nearest' }); }
    var m = mk[i]; if (m && map) { if (pan) map.setView(m.getLatLng(), Math.max(map.getZoom(), 12)); m.openTooltip(); }
  }
  document.addEventListener('click', function (e) { var r = e.target.closest('tr[data-i]'); if (r) pick(r.dataset.i, true); });
  var th = document.querySelectorAll('#alTbl thead th');   // click a heading to sort
  Array.prototype.forEach.call(th, function (h, c) { h.style.cursor = 'pointer'; h.addEventListener('click', function () {
    var tb = document.querySelector('#alTbl tbody'), dir = h.dataset.d === 'a' ? -1 : 1; h.dataset.d = dir === 1 ? 'a' : 'd';
    Array.prototype.slice.call(tb.rows).filter(function (r) { return r.cells.length > c; }).sort(function (a, b) { var x = a.cells[c].dataset.v || a.cells[c].textContent, y = b.cells[c].dataset.v || b.cells[c].textContent; return dir * String(x).localeCompare(String(y), undefined, { numeric: true }); }).forEach(function (r) { tb.appendChild(r); });
  }); });
  var l = document.createElement('link'); l.rel = 'stylesheet'; l.href = '<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.css'; document.head.appendChild(l);
  var s = document.createElement('script'); s.src = '<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js'; s.onload = build; document.head.appendChild(s);
  function fit() { var g = document.getElementById('alGrid'); if (!g) return; var f = document.querySelector('footer'), fh = f ? f.offsetHeight : 0; if (window.innerWidth > 1000) { g.style.height = Math.max(380, window.innerHeight - g.getBoundingClientRect().top - fh - 14) + 'px'; } else { g.style.height = ''; document.getElementById('alMap').style.height = '420px'; } if (map) map.invalidateSize(); }
  fit(); window.addEventListener('resize', fit); window.addEventListener('load', function () { fit(); setTimeout(fit, 200); }); setTimeout(fit, 300); setTimeout(fit, 900);
  var hdr = document.querySelector('header.ui-filters'); if (hdr) { var t = hdr.querySelector('.filters-toggle'); if (t) t.addEventListener('click', function () { setTimeout(fit, 60); setTimeout(fit, 260); }); }
})();
</script>
<!-- alarms timing ms (cumulative): <?= h(json_encode($TM + ['total' => round((microtime(true) - $T0) * 1000)])) ?> -->
<?php require __DIR__ . '/../../includes/footer.php'; ?>
