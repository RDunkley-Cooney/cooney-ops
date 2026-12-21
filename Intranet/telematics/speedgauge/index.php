<?php
/**
 * Telematics > SpeedGauge: speeding analytics from SpeedGauge (dbo.vSpeedGaugeIncident, SpeedGaugeDriverTrend, SpeedGaugeVehicleSummary,
 * vSpeedGaugeDriverScoreNow, SpeedGaugeFleetScore, vSpeedGaugeFeedStatus). Loaded hourly by Task 29; speeds are km/h, distances km, times Eastern.
 * Incidents arrive up to a day late. Driving behaviour only (no payroll data). Everything is read only.
 */
$pageTitle = 'SpeedGauge';
require __DIR__ . '/../../includes/functions.php';
require_page_access('telematics-speedgauge');
$vd = function ($s) { $d = DateTime::createFromFormat('Y-m-d', (string)$s); return $d && $d->format('Y-m-d') === $s ? $s : null; };
$tabs = ['inc' => 'Incidents', 'drv' => 'Drivers', 'trk' => 'Trucks', 'fleet' => 'Fleet score'];
$tab = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'inc';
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
$drvSel = trim((string)($_GET['d'] ?? '')); $unit = trim((string)($_GET['u'] ?? '')); $minOver = (int)($_GET['m'] ?? 0); if (!in_array($minOver, [0, 5, 10, 20, 30], true)) $minOver = 0;
$grpSel = in_array($_GET['g'] ?? '', ['1', '2', '3', '4'], true) ? $_GET['g'] : '';   // speed group tile that is switched on
$freq = in_array($_GET['f'] ?? '', ['monthly', 'weekly', 'daily'], true) ? $_GET['f'] : 'monthly'; if ($tab === 'drv' && $freq === 'daily') $freq = 'monthly';
$per = $vd($_GET['p'] ?? '');
$err = ''; $inc = []; $capped = false; $CAP = 2000; $drvOpts = []; $periods = []; $rowsD = []; $rowsT = []; $useDaily = false; $fleet = []; $feed = []; $grp = []; $stale = false; $staleMin = 0;
$safeUrl = function ($u) { $u = trim((string)$u); return preg_match('~^https://~i', $u) ? $u : ''; };
$fmt = function ($v, $d = 1) { return $v === null || $v === '' ? '' : number_format((float)$v, $d); };
try {
    $pdo = get_pdo();
    try { foreach ($pdo->query("SELECT Feed, MinutesSinceSuccess AS M, IsStale AS S FROM dbo.vSpeedGaugeFeedStatus")->fetchAll(PDO::FETCH_ASSOC) as $r) { if ((int)$r['S']) { $stale = true; $staleMin = max($staleMin, (int)$r['M']); } } } catch (Throwable $e) { $feed = null; }
    // the Terminal / Driver / Unit lists for the period (shared by every tab)
    try { foreach ($pdo->query("SELECT DISTINCT LTRIM(RTRIM(Terminal)) FROM dbo.PNetDriverData WHERE Terminal IS NOT NULL AND LTRIM(RTRIM(Terminal)) <> ''")->fetchAll(PDO::FETCH_COLUMN) as $tn) $termOpts[(string)$tn] = (string)$tn; ksort($termOpts, SORT_NATURAL | SORT_FLAG_CASE); } catch (Throwable $e) { $termOpts = []; }
    $uq = $pdo->prepare("SELECT DISTINCT LTRIM(RTRIM(Vehicle)) FROM dbo.vSpeedGaugeIncident WHERE IncidentTime >= :a AND IncidentTime < DATEADD(day, 1, :b) AND Vehicle IS NOT NULL"); $uq->execute([':a' => $from, ':b' => $to]);
    foreach ($uq->fetchAll(PDO::FETCH_COLUMN) as $un) if ((string)$un !== '') $unitOpts[(string)$un] = (string)$un; ksort($unitOpts, SORT_NATURAL);
    $dq = $pdo->prepare("SELECT ISNULL(NULLIF(LTRIM(RTRIM(TMWDriverID)), ''), '') AS id, MAX(DriverName) AS nm, COUNT(*) AS n FROM dbo.vSpeedGaugeIncident WHERE IncidentTime >= :a AND IncidentTime < DATEADD(day, 1, :b) GROUP BY ISNULL(NULLIF(LTRIM(RTRIM(TMWDriverID)), ''), '')");
    $dq->execute([':a' => $from, ':b' => $to]);
    foreach ($dq->fetchAll(PDO::FETCH_ASSOC) as $r) $drvOpts[(string)$r['id'] === '' ? '__none' : (string)$r['id']] = ((string)$r['id'] === '' ? 'No driver logged in' : trim((string)$r['nm']) . ' (' . trim((string)$r['id']) . ')') . ' · ' . (int)$r['n'];
    asort($drvOpts, SORT_NATURAL | SORT_FLAG_CASE);
    if ($tab === 'inc') {
    $w = 'IncidentTime >= :a AND IncidentTime < DATEADD(day, 1, :b) AND OverLimit >= :m'; $p = [':a' => $from, ':b' => $to, ':m' => $minOver];
        if ($drvSel === '__none') $w .= " AND ISNULL(LTRIM(RTRIM(TMWDriverID)), '') = ''"; elseif ($drvSel !== '') { $w .= ' AND LTRIM(RTRIM(TMWDriverID)) = :d'; $p[':d'] = $drvSel; }
        if ($term !== '' && isset($termOpts[$term])) { $w .= ' AND LTRIM(RTRIM(TMWDriverID)) IN (SELECT LTRIM(RTRIM(DriverIDAlpha)) FROM dbo.PNetDriverData WHERE LTRIM(RTRIM(Terminal)) = :tm)'; $p[':tm'] = $term; }
        if ($qry !== '') { $w .= ' AND (DriverName LIKE :q1 OR TMWDriverID LIKE :q2 OR Vehicle LIKE :q3)'; $p[':q1'] = $p[':q2'] = $p[':q3'] = '%' . str_replace(['%', '_', '['], ['[%]', '[_]', '[[]'], $qry) . '%'; }
        if ($unit !== '') { $w .= ' AND LTRIM(RTRIM(Vehicle)) = :u'; $p[':u'] = $unit; }
        $gq = $pdo->prepare("SELECT COUNT(*) AS n, SUM(CASE WHEN OverLimit < 10 THEN 1 ELSE 0 END) AS g1, SUM(CASE WHEN OverLimit >= 10 AND OverLimit < 20 THEN 1 ELSE 0 END) AS g2, SUM(CASE WHEN OverLimit >= 20 AND OverLimit < 30 THEN 1 ELSE 0 END) AS g3, SUM(CASE WHEN OverLimit >= 30 THEN 1 ELSE 0 END) AS g4 FROM dbo.vSpeedGaugeIncident WHERE $w");
        $gq->execute($p); $grp = $gq->fetch(PDO::FETCH_ASSOC) ?: [];   // totals for the whole range (not capped like the table)
        $wl = $w . ['' => '', '1' => ' AND OverLimit < 10', '2' => ' AND OverLimit >= 10 AND OverLimit < 20', '3' => ' AND OverLimit >= 20 AND OverLimit < 30', '4' => ' AND OverLimit >= 30'][$grpSel];
        $q = $pdo->prepare("SELECT TOP " . ($CAP + 1) . " CONVERT(varchar(19), IncidentTime, 120) AS t, Vehicle AS V, DriverName AS N, TMWDriverID AS D, SpeedLimit AS L, Speed AS S, OverLimit AS O, Heading AS H, Location AS Loc, Latitude AS La, Longitude AS Lo, MapUrl AS U
                            FROM dbo.vSpeedGaugeIncident WHERE $wl ORDER BY IncidentTime DESC");
        $q->execute($p);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (count($inc) >= $CAP) { $capped = true; break; }
            $inc[] = ['t' => (string)$r['t'], 'v' => trim((string)$r['V']), 'n' => trim((string)$r['N']), 'id' => trim((string)$r['D']), 'l' => $r['L'] === null ? null : (float)$r['L'], 's' => $r['S'] === null ? null : (float)$r['S'], 'o' => $r['O'] === null ? null : (float)$r['O'],
                'h' => trim((string)$r['H']), 'loc' => trim((string)$r['Loc']), 'la' => $r['La'] === null ? null : (float)$r['La'], 'lo' => $r['Lo'] === null ? null : (float)$r['Lo'], 'u' => $safeUrl($r['U'])];
        }
    } elseif ($tab === 'drv' || $tab === 'trk') {
        {   // every incident of the selected drivers / trucks as pins on the map
        $pw = 'IncidentTime >= :a AND IncidentTime < DATEADD(day, 1, :b) AND Latitude IS NOT NULL'; $pp = [':a' => $from, ':b' => $to];
        if ($tab === 'drv') {
            if ($drvSel === '__none') $pw .= " AND ISNULL(LTRIM(RTRIM(TMWDriverID)), '') = ''"; elseif ($drvSel !== '') { $pw .= ' AND LTRIM(RTRIM(TMWDriverID)) = :d'; $pp[':d'] = $drvSel; }
            if ($term !== '' && isset($termOpts[$term])) { $pw .= ' AND LTRIM(RTRIM(TMWDriverID)) IN (SELECT LTRIM(RTRIM(DriverIDAlpha)) FROM dbo.PNetDriverData WHERE LTRIM(RTRIM(Terminal)) = :tm)'; $pp[':tm'] = $term; }
            if ($qry !== '') { $pw .= ' AND (DriverName LIKE :q1 OR TMWDriverID LIKE :q2 OR Vehicle LIKE :q3)'; $pp[':q1'] = $pp[':q2'] = $pp[':q3'] = '%' . str_replace(['%', '_', '['], ['[%]', '[_]', '[[]'], $qry) . '%'; }
        } else {
            if ($unit !== '') { $pw .= ' AND LTRIM(RTRIM(Vehicle)) = :u'; $pp[':u'] = $unit; }
            if ($qry !== '') { $pw .= ' AND Vehicle LIKE :q1'; $pp[':q1'] = '%' . str_replace(['%', '_', '['], ['[%]', '[_]', '[[]'], $qry) . '%'; }
        }
        $pq = $pdo->prepare("SELECT TOP 5001 CONVERT(varchar(19), IncidentTime, 120) AS t, LTRIM(RTRIM(Vehicle)) AS V, DriverName AS N, ISNULL(LTRIM(RTRIM(TMWDriverID)), '') AS D, SpeedLimit AS L, Speed AS S, OverLimit AS O, Location AS Loc, Latitude AS La, Longitude AS Lo FROM dbo.vSpeedGaugeIncident WHERE $pw ORDER BY IncidentTime DESC");
        $pq->execute($pp);
        foreach ($pq->fetchAll(PDO::FETCH_ASSOC) as $r) { if (count($inc) >= 5000) break; $inc[] = ['t' => (string)$r['t'], 'v' => (string)$r['V'], 'n' => trim((string)$r['N']), 'id' => (string)$r['D'], 'l' => $r['L'] === null ? null : (float)$r['L'], 's' => $r['S'] === null ? null : (float)$r['S'], 'o' => $r['O'] === null ? null : (float)$r['O'], 'loc' => trim((string)$r['Loc']), 'la' => (float)$r['La'], 'lo' => (float)$r['Lo']]; }
    }
        $like = $qry === '' ? '' : '%' . str_replace(['%', '_', '['], ['[%]', '[_]', '[[]'], $qry) . '%';
        if ($tab === 'drv') {   // weekly rows for the weeks that end in your dates (or in the 6 days after, to cover a part week), added up per driver
            try { $dm = $pdo->query("SELECT CONVERT(varchar(10), MIN(PeriodEnd), 120) FROM dbo.SpeedGaugeDriverTrend WHERE Frequency = 'daily'")->fetchColumn(); $useDaily = $dm && $from >= (string)$dm; } catch (Throwable $e) { $useDaily = false; }   // inside the days that have daily rows, add up exactly your days (so week to date works); earlier dates use whole weeks
            $w = $useDaily ? "t.Frequency = 'daily' AND t.PeriodEnd >= :a AND t.PeriodEnd < DATEADD(day, 1, CAST(:b AS date))" : "t.Frequency = 'weekly' AND t.PeriodEnd >= :a AND t.PeriodEnd < DATEADD(day, 7, DATEADD(day, 1, CAST(:b AS date)))"; $p = [':a' => $from, ':b' => $to];
            if ($drvSel === '__none') $w .= " AND ISNULL(LTRIM(RTRIM(t.TMWDriverID)), '') = ''"; elseif ($drvSel !== '') { $w .= ' AND LTRIM(RTRIM(t.TMWDriverID)) = :d'; $p[':d'] = $drvSel; }
            if ($term !== '' && isset($termOpts[$term])) { $w .= ' AND LTRIM(RTRIM(t.TMWDriverID)) IN (SELECT LTRIM(RTRIM(DriverIDAlpha)) FROM dbo.PNetDriverData WHERE LTRIM(RTRIM(Terminal)) = :tm)'; $p[':tm'] = $term; }
            if ($like !== '') { $w .= ' AND (t.DriverName LIKE :q1 OR t.TMWDriverID LIKE :q2 OR t.NoDriverVehicle LIKE :q3)'; $p[':q1'] = $p[':q2'] = $p[':q3'] = $like; }
            $q = $pdo->prepare("SELECT MAX(t.DriverName) AS N, ISNULL(LTRIM(RTRIM(t.TMWDriverID)), '') AS D, MAX(t.NoDriverVehicle) AS NV,
                                       SUM(t.Incidents) AS I, SUM(t.Observations) AS Ob, SUM(t.IncidentsHighway) AS IH, SUM(t.ObservationsHighway) AS OH, SUM(t.IncidentsCity) AS IC, SUM(t.ObservationsCity) AS OC,
                                       SUM(t.DistanceKm) AS K, SUM(t.AvgOverspeed * t.Incidents) AS AS_, MAX(s.Score) AS Sc, MAX(s.Percentile) AS Pc
                                FROM dbo.SpeedGaugeDriverTrend t LEFT JOIN dbo.vSpeedGaugeDriverScoreNow s ON s.TMWDriverID = t.TMWDriverID AND t.TMWDriverID IS NOT NULL AND t.TMWDriverID <> ''
                                WHERE $w GROUP BY ISNULL(LTRIM(RTRIM(t.TMWDriverID)), ''), CASE WHEN ISNULL(LTRIM(RTRIM(t.TMWDriverID)), '') = '' THEN t.NoDriverVehicle ELSE '' END");
            $q->execute($p);
            $pc = function ($a, $b) { return (float)$b > 0 ? (float)$a / (float)$b * 100 : null; };
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $rowsD[] = ['n' => trim((string)$r['N']) !== '' ? trim((string)$r['N']) : ('Truck ' . trim((string)$r['NV']) . ' (no driver)'), 'id' => trim((string)$r['D']), 'nv' => trim((string)$r['NV']), 'p' => $pc($r['I'], $r['Ob']), 'ph' => $pc($r['IH'], $r['OH']), 'pc' => $pc($r['IC'], $r['OC']),
                'a' => (float)$r['I'] > 0 ? (float)$r['AS_'] / (float)$r['I'] : null, 'k' => $r['K'], 'i' => $r['I'], 'ob' => $r['Ob'], 'sc' => $r['Sc'], 'pct' => $r['Pc']];
            usort($rowsD, function ($x, $y) { return ($y['p'] ?? -1) <=> ($x['p'] ?? -1); });
        } else {   // the daily rows for your dates, added up per truck
            $w = "Frequency = 'daily' AND PeriodEnd >= :a AND PeriodEnd < DATEADD(day, 1, CAST(:b AS date))"; $p = [':a' => $from, ':b' => $to];
            if ($unit !== '') { $w .= ' AND LTRIM(RTRIM(Vehicle)) = :u'; $p[':u'] = $unit; }
            if ($like !== '') { $w .= ' AND Vehicle LIKE :q1'; $p[':q1'] = $like; }
            $q = $pdo->prepare("SELECT LTRIM(RTRIM(Vehicle)) AS V, MAX(VehicleType) AS VT, SUM(SpeedingObservations) AS I, SUM(Observations) AS Ob, SUM(IncidentsHighway) AS IH, SUM(ObservationsHighway) AS OH, SUM(IncidentsCity) AS IC, SUM(ObservationsCity) AS OC,
                                       MAX(MaxSpeedHwy) AS MH, MAX(MaxSpeedCity) AS MC, SUM(DistanceKm) AS K FROM dbo.SpeedGaugeVehicleSummary WHERE $w GROUP BY LTRIM(RTRIM(Vehicle))");
            $q->execute($p); $pc = function ($a, $b) { return (float)$b > 0 ? (float)$a / (float)$b * 100 : null; };
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $rowsT[$r['V']] = ['v' => trim((string)$r['V']), 'vt' => trim((string)$r['VT']), 'p' => $pc($r['I'], $r['Ob']), 'ph' => $pc($r['IH'], $r['OH']), 'pc' => $pc($r['IC'], $r['OC']), 'mh' => $r['MH'], 'mc' => $r['MC'], 'k' => $r['K'], 'i' => $r['I'], 'ob' => $r['Ob'], 'wt' => '', 'wl' => '', 'wlim' => null, 'ws' => null, 'wo' => null, 'wu' => ''];
            try {   // the truck type is looked up on Lists > Vehicles (Daycab / Bunk) instead of SpeedGauge's own type code
                $tm = [];
                foreach ($pdo->query("SELECT UPPER(LTRIM(RTRIM(Number))) AS N, LTRIM(RTRIM(ISNULL(Type, ''))) AS T FROM dbo.VehicleAssetInfo")->fetchAll(PDO::FETCH_ASSOC) as $vr) $tm[$vr['N']] = ucfirst(strtolower($vr['T']));
                foreach ($rowsT as $vk => $vv) $rowsT[$vk]['vt'] = $tm[strtoupper($vv['v'])] ?? '';
            } catch (Throwable $e) { foreach ($rowsT as $vk => $vv) $rowsT[$vk]['vt'] = ''; }
            $wq = $pdo->prepare("SELECT V, WT, WL, WLim, WS, WO, WU FROM (SELECT LTRIM(RTRIM(Vehicle)) AS V, CONVERT(varchar(16), WorstIncidentTime, 120) AS WT, WorstLocation AS WL, WorstSpeedLimit AS WLim, WorstSpeed AS WS, WorstOverLimit AS WO, WorstMapUrl AS WU,
                                        ROW_NUMBER() OVER (PARTITION BY LTRIM(RTRIM(Vehicle)) ORDER BY WorstOverLimit DESC) AS rn FROM dbo.SpeedGaugeVehicleSummary WHERE $w AND WorstOverLimit IS NOT NULL) x WHERE rn = 1");
            $wq->execute($p);
            foreach ($wq->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($rowsT[$r['V']])) $rowsT[$r['V']] = array_merge($rowsT[$r['V']], ['wt' => (string)$r['WT'], 'wl' => trim((string)$r['WL']), 'wlim' => $r['WLim'], 'ws' => $r['WS'], 'wo' => $r['WO'], 'wu' => $safeUrl($r['WU'])]);
            try {   // average km/h over the limit per truck, from the incidents in the dates (same filters)
                $aw = 'IncidentTime >= :a AND IncidentTime < DATEADD(day, 1, :b)'; $ap = [':a' => $from, ':b' => $to];
                if ($unit !== '') { $aw .= ' AND LTRIM(RTRIM(Vehicle)) = :u'; $ap[':u'] = $unit; }
                if ($like !== '') { $aw .= ' AND Vehicle LIKE :q1'; $ap[':q1'] = $like; }
                $aq = $pdo->prepare("SELECT LTRIM(RTRIM(Vehicle)) AS V, AVG(CAST(OverLimit AS float)) AS A FROM dbo.vSpeedGaugeIncident WHERE $aw GROUP BY LTRIM(RTRIM(Vehicle))"); $aq->execute($ap);
                foreach ($aq->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($rowsT[$r['V']])) $rowsT[$r['V']]['a'] = $r['A'] === null ? null : (float)$r['A'];
            } catch (Throwable $e) { }
            $rowsT = array_values($rowsT); usort($rowsT, function ($x, $y) { return ($y['p'] ?? -1) <=> ($x['p'] ?? -1); });
        }
    } else {
        foreach ($pdo->query("SELECT TOP 12 Period AS P, Score AS S, CountryMin AS Mn, CountryP25 AS P25, CountryP50 AS P50, CountryP75 AS P75, CountryMax AS Mx FROM dbo.SpeedGaugeFleetScore ORDER BY Period DESC")->fetchAll(PDO::FETCH_ASSOC) as $r)
            $fleet[] = ['p' => (string)$r['P'], 's' => (float)$r['S'], 'mn' => (float)$r['Mn'], 'p25' => (float)$r['P25'], 'p50' => (float)$r['P50'], 'p75' => (float)$r['P75'], 'mx' => (float)$r['Mx']];
        $fleet = array_reverse($fleet);
        foreach ($fleet as &$fr) {   // Cooney's place among the Canadian fleets, worked out from the quartile points (straight lines between min, 25th, median, 75th, best)
            $pts = [[$fr['mn'], 0], [$fr['p25'], 25], [$fr['p50'], 50], [$fr['p75'], 75], [$fr['mx'], 100]]; $fr['pct'] = $fr['s'] <= $pts[0][0] ? 0 : ($fr['s'] >= $pts[4][0] ? 100 : null);
            for ($k = 0; $k < 4 && $fr['pct'] === null; $k++) if ($fr['s'] <= $pts[$k + 1][0]) $fr['pct'] = $pts[$k][1] + ($pts[$k + 1][0] > $pts[$k][0] ? ($fr['s'] - $pts[$k][0]) / ($pts[$k + 1][0] - $pts[$k][0]) * ($pts[$k + 1][1] - $pts[$k][1]) : 0);
        } unset($fr);
    }
} catch (Throwable $e) { $err = safe_err($e); }
$breadcrumb = '<a href="' . BASE_URL . '/telematics/">Telematics Reports</a> / SpeedGauge';
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/ui.php';
$qs = function (array $o) use ($tab, $grpSel, $rng, $from, $to, $drvSel, $unit, $term, $qry, $mo, $qt, $minOver, $freq, $per) { return '?' . http_build_query(array_merge(['tab' => $tab, 'g' => $grpSel, 'r' => $rng, 'from' => $from, 'to' => $to, 'd' => $drvSel, 'u' => $unit, 't' => $term, 'q' => $qry, 'mo' => $mo ?: '', 'qt' => $qt, 'm' => $minOver, 'f' => $freq, 'p' => $per], $o)); };
$showY = substr($from, 0, 4) !== substr($to, 0, 4);   // the year only when the dates cross a year
$when = function ($s) use ($showY) { $t = strtotime($s); return $t ? date($showY ? 'M d Y H:i' : 'M d H:i', $t) : ''; };
$ord = function ($n) { $n = (int)round($n); $x = $n % 100; return $n . (($x >= 11 && $x <= 13) ? 'th' : [1 => 'st', 2 => 'nd', 3 => 'rd'][$n % 10] ?? 'th'); };
$mlab = function ($p) { $t = strtotime($p . '-01'); return $t ? date('M Y', $t) : (string)$p; };
$mon = function ($s) { $t = strtotime($s); return $t ? date('M d Y', $t) : (string)$s; };
?>
<style>
  main.page{max-width:none !important; width:100%; box-sizing:border-box; padding:0 !important;}
  main.page > header.ui-filters, main.page > form > header.ui-filters{margin-left:0 !important; margin-right:0 !important;}
  main.page .ui-stats{margin-left:0 !important; margin-right:0 !important;}
  main.page .stat-bar{flex:0 0 auto !important; height:auto !important; min-height:0 !important; max-height:none !important; align-items:flex-start; align-content:flex-start; border-radius:0 !important;}
  main.page .stat-bar .stat{height:auto !important; border-radius:0 !important; margin:0 !important;}
  .stat-bar{display:flex; flex-wrap:wrap; gap:0; background:#efece2; border-bottom:1px solid var(--line,#e4e0d6); font-family:'Helvetica Neue',Arial,sans-serif;}
  .stat-bar .stat{padding:6px 16px; border-right:1px solid var(--line,#e4e0d6); flex:0 0 auto; min-width:96px;}
  .stat-bar .stat .k{font-size:9px; text-transform:uppercase; letter-spacing:.05em; color:var(--muted,#5b6472); white-space:nowrap;}
  .stat-bar .stat .v{font-size:15px; font-weight:700; color:var(--navy,#0e1a2e); font-family:'Iowan Old Style',Georgia,serif; white-space:nowrap;} .stat-bar .stat .v.flag{color:var(--red,#b23a2e);}
  .stat-bar .stat.clickable{cursor:pointer;} .stat-bar .stat.clickable:hover{background:#e8e4d8;} .stat-bar .stat.on{background:#dfe8f5; box-shadow:inset 0 -3px 0 var(--navy,#0e1a2e);}
  .sg-tabs{display:flex; gap:4px; padding:6px 12px 0;} .sg-tabs a{padding:5px 14px; border:1px solid var(--line); border-bottom:0; border-radius:7px 7px 0 0; text-decoration:none; color:var(--ink-soft); background:var(--panel); font-size:13px;} .sg-tabs a.on{color:var(--ink); font-weight:700; background:#fff;}
  .sg-body{padding:8px 12px 20px;} .sg-note{font-size:12px; color:var(--ink-soft); margin:8px 0;} .sg-stale{background:#fdf0d3; color:#8a5a00; border:1px solid #e8cf8f; border-radius:6px; padding:6px 10px; font-size:12.5px; margin-bottom:8px;}
  .leaflet-tooltip{white-space:normal !important; max-width:300px; width:max-content; line-height:1.35;} #sgMap{height:340px; border:1px solid var(--line); border-radius:8px; margin-bottom:8px;}
  .sg-mw{position:relative;} .sg-mapnote{position:absolute; top:10px; left:50px; z-index:900; background:#fff; border:1px solid var(--line); border-radius:6px; padding:4px 10px; font-size:12px; box-shadow:0 1px 4px rgba(0,0,0,.2);} tr.sg-pick,#tbl tr[data-i]{cursor:pointer;} tr.sel td{background:#fff3c4;} tr.dtl > td{background:#fafbfd; padding:4px 10px 10px 24px;} table.sg-sub{width:100%; border-collapse:collapse; font-size:12px;} table.sg-sub th{text-align:left; color:var(--ink-soft); font-weight:600; padding:3px 8px; border-bottom:1px solid var(--line);} table.sg-sub td{padding:3px 8px; border-bottom:1px solid #eef1f5; cursor:pointer;} table.sg-sub th.num,table.sg-sub td.num{text-align:right; font-variant-numeric:tabular-nums;} table.sg-sub tbody tr:hover td{background:#fff3c4;} .sg-lk{cursor:pointer; text-decoration:underline dotted;} .sg-lk:hover{color:#0e5a85; text-decoration:underline;}
  .sg-split{display:block;} @media (min-width:1100px){.sg-split{display:grid; grid-template-columns:minmax(0,1.15fr) minmax(0,1fr); gap:8px; height:calc(100vh - 330px); min-height:360px;} .sg-split #sgMap{height:100%; margin:0;} .sg-mw{min-height:0;} .sg-tw{min-height:0; overflow:auto; border:1px solid var(--line); border-radius:8px; background:#fff;} .sg-tw .report-table thead th{position:sticky; top:0; background:#fff; z-index:2;} .sg-tw .sg-note{padding:0 10px;}} .sg-over{font-weight:700; color:#b23a2e;} .sg-warn{font-weight:700; color:#9a6b00;} .report-table td{padding:5px 10px; font-size:13px;} .report-table td.l{white-space:nowrap;}
  .sg-chart{background:#fff; border:1px solid var(--line); border-radius:8px; padding:10px; margin-bottom:10px;} .sg-leg{display:flex; gap:16px; flex-wrap:wrap; font-size:12px; margin-top:6px;} .sg-leg i{display:inline-block; width:18px; height:3px; margin-right:6px; vertical-align:middle;}
  .report-table th.num{text-align:right;} .report-table td.num{font-family:inherit;}
  .sg-bar{display:inline-block; height:8px; background:#2c5f8a; border-radius:2px; vertical-align:middle; margin-right:6px;}
</style>
<?php
$groups = null;
if ($groups === null) {
    $so = function ($name, $label, $opts, $sel) { $o = '<option value="">' . h($label) . ': All</option>'; foreach ($opts as $v => $l) $o .= '<option value="' . h((string)$v) . '"' . ((string)$v === (string)$sel ? ' selected' : '') . '>' . h((string)$l) . '</option>'; return '<select name="' . h($name) . '" class="month-select">' . $o . '</select>'; };
    $mn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']; $mOpt = '<option value="">All Months</option>'; foreach ($mn as $i => $nm) $mOpt .= '<option value="' . ($i + 1) . '"' . ($mo === $i + 1 ? ' selected' : '') . '>' . $nm . '</option>';
    $qOpt = '<option value="">All Quarters</option>'; foreach (['Q1' => 'Q1 (Jan&ndash;Mar)', 'Q2' => 'Q2 (Apr&ndash;Jun)', 'Q3' => 'Q3 (Jul&ndash;Sep)', 'Q4' => 'Q4 (Oct&ndash;Dec)'] as $k => $l) $qOpt .= '<option value="' . $k . '"' . ($qt === $k ? ' selected' : '') . '>' . $l . '</option>';
    $pOpt = ''; foreach ($presets as $k => $l) $pOpt .= '<option value="' . $k . '"' . ($rng === $k ? ' selected' : '') . '>' . h($l) . '</option>';
    echo '<form method="get" id="sgForm"><input type="hidden" name="tab" value="' . h($tab) . '"><input type="hidden" name="g" value="' . h($grpSel) . '">';
    echo '<header class="ui-filters"><button type="button" class="filters-toggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button><div class="controls">';
    echo '<div class="control-group" id="assetSelectionsGroup"><div style="display:flex; align-items:center; justify-content:space-between; width:100%; gap:8px;"><span class="control-group-label">Asset Selections</span><button type="button" id="sgReset" title="Reset Terminal, Driver, Unit and search back to All" style="background:none; border:none; color:var(--amber); font-size:9px; text-transform:uppercase; letter-spacing:.05em; text-decoration:underline; cursor:pointer; font-family:inherit; padding:0;">Reset</button></div>';
    echo '<div class="control-group-row sel-grid">' . $so('t', 'Terminal', $termOpts, $term) . $so('d', 'Driver', $drvOpts, $drvSel) . $so('u', 'Unit', $unitOpts, $unit) . '<input type="text" name="q" class="asset-search-input" value="' . h($qry) . '" placeholder="Search driver or unit&hellip;" autocomplete="off"></div></div>';
    echo '<div class="control-group" id="dateSelectionsGroup"><span class="control-group-label">Date Selections</span><div class="control-group-row"><select name="r" class="month-select" style="width:100%; max-width:none;" onchange="this.form.mo.value=\'\'; this.form.qt.value=\'\'">' . $pOpt . '</select></div>';
    echo '<div class="control-group-row"><div class="date-range-box"><input type="date" class="date-input" name="from" value="' . h($from) . '" max="' . h($yday) . '" onchange="this.form.r.value=\'custom\'; this.form.mo.value=\'\'; this.form.qt.value=\'\'"><span class="date-range-sep">to</span><input type="date" class="date-input" name="to" value="' . h($to) . '" max="' . h($yday) . '" onchange="this.form.r.value=\'custom\'; this.form.mo.value=\'\'; this.form.qt.value=\'\'"></div></div>';
    echo '<div class="control-group-row"><select name="mo" class="month-select" onchange="this.form.qt.value=\'\'">' . $mOpt . '</select><select name="qt" class="month-select" onchange="this.form.mo.value=\'\'">' . $qOpt . '</select></div></div>';
    if ($tab === 'inc') echo '<div class="control-group"><span class="control-group-label">Speeding</span><div class="control-group-row">' . ui_select('m', [0 => 'Over by any amount', 5 => 'Over by 5+ km/h', 10 => 'Over by 10+ km/h', 20 => 'Over by 20+ km/h', 30 => 'Over by 30+ km/h'], (string)$minOver) . '</div></div>';
    echo '</div></header></form>';
    echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#sgForm select"), function (s) { s.addEventListener("change", function () { s.form.submit(); }); }); document.getElementById("sgReset").addEventListener("click", function () { var f = document.getElementById("sgForm"); f.t.value = ""; f.d.value = ""; f.u.value = ""; f.q.value = ""; f.submit(); });</script>';
}
echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#sgForm input:not([type=hidden])"), function (i) { i.addEventListener("change", function () { i.form.submit(); }); i.addEventListener("keydown", function (e) { if (e.key === "Enter") { e.preventDefault(); i.form.submit(); } }); });</script>';
// The standard stat bar (same markup and look as the other reports): [label, value, ['tile' => category, 'on' => bool, 'flag' => bool]]; a tile with a category is clickable.
function sg_stats(array $items) {
    echo '<!-- sg stat bar v2 --><div class="stat-bar" id="sgStats">';
    foreach ($items as $x) {
        $o = is_array($x[2] ?? null) ? $x[2] : []; $tile = array_key_exists('tile', $o);
        echo '<div class="stat' . ($tile ? ' clickable' : '') . (!empty($o['on']) ? ' on' : '') . '"' . ($tile ? ' data-cat="' . htmlspecialchars((string)$o['tile'], ENT_QUOTES) . '"' : '') . '><div class="k">' . htmlspecialchars((string)$x[0]) . '</div><div class="v' . (!empty($o['flag']) ? ' flag' : '') . '">' . htmlspecialchars((string)$x[1]) . '</div></div>';
    }
    echo '</div>';
}
$nDrv = count(array_unique(array_filter(array_map(function ($r) { return $r['id'] !== '' ? $r['id'] : null; }, $inc)))); $nTrk = count(array_unique(array_map(function ($r) { return $r['v']; }, $inc)));
$overs = array_filter(array_map(function ($r) { return $r['o']; }, $inc), function ($x) { return $x !== null; });
if ($tab === 'inc') sg_stats([['Incidents', number_format((int)($grp['n'] ?? count($inc)))] + [2 => ['tile' => '', 'on' => $grpSel === '']], ['Under 10 km/h over', number_format((int)($grp['g1'] ?? 0)), ['tile' => '1', 'on' => $grpSel === '1']], ['10 to 19 over', number_format((int)($grp['g2'] ?? 0)), ['tile' => '2', 'on' => $grpSel === '2']], ['20 to 29 over', number_format((int)($grp['g3'] ?? 0)), ['tile' => '3', 'on' => $grpSel === '3', 'flag' => (int)($grp['g3'] ?? 0) > 0]], ['30+ over', number_format((int)($grp['g4'] ?? 0)), ['tile' => '4', 'on' => $grpSel === '4', 'flag' => (int)($grp['g4'] ?? 0) > 0]], ['Drivers', $nDrv], ['Trucks', $nTrk], ['Worst over limit', $overs ? (int)round(max($overs)) . ' km/h' : '-', ['flag' => $overs && max($overs) >= 30]], ['Average over', $overs ? round(array_sum($overs) / count($overs), 1) . ' km/h' : '-'], ['Data', $stale ? 'Stale (' . $staleMin . ' min)' : 'Current', ['flag' => $stale]]], 'sgStats');
elseif ($tab === 'drv') sg_stats([['Drivers', count($rowsD)], ['Highest % speeding', $rowsD ? $fmt(max(array_map(function ($r) { return (float)$r['p']; }, $rowsD))) . '%' : '-'], ['Incidents', number_format(array_sum(array_map(function ($r) { return (int)$r['i']; }, $rowsD)))], ['Data', $stale ? 'Stale (' . $staleMin . ' min)' : 'Current', ['flag' => $stale]]]);
elseif ($tab === 'trk') sg_stats([['Trucks', count($rowsT)], ['Highest % speeding', $rowsT ? $fmt(max(array_map(function ($r) { return (float)$r['p']; }, $rowsT))) . '%' : '-'], ['Incidents', number_format(array_sum(array_map(function ($r) { return (int)$r['i']; }, $rowsT)))], ['Data', $stale ? 'Stale (' . $staleMin . ' min)' : 'Current', ['flag' => $stale]]]);
else { $last = $fleet ? end($fleet) : null; sg_stats([['Cooney score', $last ? (int)$last['s'] : '-'], ['Cooney percentile', $last ? $ord($last['pct']) : '-'], ['Canada median', $last ? (int)$last['p50'] : '-'], ['Canada top quarter', $last ? (int)$last['p75'] . '+' : '-'], ['Month', $last ? $mlab($last['p']) : '-']]); }
?>
<script>Array.prototype.forEach.call(document.querySelectorAll("#sgStats .stat.clickable"), function (t) { t.addEventListener("click", function () { var f = document.getElementById("sgForm"); f.elements["g"].value = t.dataset.cat; f.submit(); }); });</script>
<nav class="sg-tabs"><?php foreach ($tabs as $k => $l): ?><a href="<?= h($qs(['tab' => $k])) ?>" class="<?= $k === $tab ? 'on' : '' ?>"><?= h($l) ?></a><?php endforeach; ?></nav>
<div class="sg-body">
<?php if ($err): ?><div class="load-error"><strong>Couldn't load SpeedGauge.</strong><br><?= h($err) ?></div><?php else: ?>
<?php if ($stale): ?><div class="sg-stale">The SpeedGauge loader has not succeeded for <?= (int)$staleMin ?> minutes, so the newest data may be missing.</div><?php endif; ?>

<?php if ($tab === 'inc'): ?>
  <?php if (!$inc): ?><div class="empty">No speeding incidents match.</div><?php else: ?>
  <div class="sg-split"><div class="sg-mw"><div id="sgMap"></div><div id="sgMapNote" class="sg-mapnote" hidden></div></div><div class="sg-tw">
  <?php if ($capped): ?><div class="sg-note">Showing the newest <?= $CAP ?>; narrow the dates to see the rest.</div><?php endif; ?>
  <table class="report-table" id="tbl"><thead><tr><th class="sortable" data-k="t">Time</th><th class="sortable" data-k="n">Driver</th><th class="sortable" data-k="v">Truck</th><th class="sortable" data-k="loc">Location</th><th class="sortable num" data-k="l">Limit</th><th class="sortable num" data-k="s">Speed</th><th class="sortable num" data-k="o">Over</th></tr></thead><tbody>
  <?php foreach ($inc as $i => $r): ?>
    <tr data-i="<?= $i ?>"><td class="l" data-v="<?= h($r['t']) ?>"><?= h($when($r['t'])) ?></td><td><?= $r['n'] !== '' ? '<span class="sg-lk" data-lk="d" title="Show all of this driver\'s incidents on the map">' . h($r['n']) . '</span>' : '<span class="sg-lk sg-note" data-lk="d" title="Show all of this truck\'s no-driver incidents on the map">No driver logged in</span>' ?></td><td><span class="sg-lk" data-lk="v" title="Show all of this truck's incidents on the map"><?= h($r['v']) ?></span></td><td><?= h($r['loc']) ?><?= $r['h'] !== '' ? ' <span class="sg-note">' . h($r['h']) . '</span>' : '' ?></td>
      <td class="num"><?= $fmt($r['l'], 0) ?></td><td class="num"><?= $fmt($r['s'], 0) ?></td><td class="num <?= $r['o'] >= 30 ? 'sg-over' : ($r['o'] >= 20 ? 'sg-warn' : '') ?>">+<?= $fmt($r['o'], 0) ?></td>
      </tr>
  <?php endforeach; ?>
  </tbody></table>
  </div></div>
  <?php endif; ?>

<?php elseif ($tab === 'drv'): ?>
  <?php if (!$rowsD): ?><div class="empty">No driver data for those dates. Daily driver figures only go back to the first day loaded; earlier dates use whole weeks, which are not available until the week has finished. Try a longer range, such as Last 30 Days.</div><?php else: ?>
  <div class="sg-split"><div class="sg-mw"><div id="sgMap"></div><div id="sgMapNote" class="sg-mapnote" hidden></div></div><div class="sg-tw">
  <table class="report-table" id="tbl"><thead><tr><th class="sortable" data-k="n">Driver</th><th class="sortable num" data-k="sc">Safety score</th><th class="sortable num" data-k="pct">Percentile</th><th class="sortable num sorted" data-k="p">% speeding</th><th class="sortable num" data-k="ph">Highway %</th><th class="sortable num" data-k="pc">City %</th><th class="sortable num" data-k="a">Avg km/h over</th><th class="sortable num" data-k="i">Incidents</th><th class="sortable num" data-k="k">Distance km</th></tr></thead><tbody>
  <?php $mx = max(array_map(function ($r) { return (float)$r['p']; }, $rowsD)) ?: 1; foreach ($rowsD as $r): ?>
    <tr class="sg-pick" data-id="<?= h($r['id']) ?>" data-v="<?= h($r['nv']) ?>" data-n="<?= h($r['id'] !== '' || $r['nv'] === '' ? $r['n'] : '') ?>"><td><?= h($r['n']) ?></td><td class="num"><?= $r['sc'] !== null ? (int)$r['sc'] : '' ?></td><td class="num"><?= $r['pct'] !== null ? $fmt($r['pct'], 0) : '' ?></td>
      <td class="num"><span class="sg-bar" style="width:<?= round((float)$r['p'] / $mx * 60) ?>px"></span><?= $fmt($r['p'], 2) ?></td><td class="num"><?= $fmt($r['ph'], 2) ?></td><td class="num"><?= $fmt($r['pc'], 2) ?></td><td class="num"><?= $fmt($r['a'], 1) ?></td><td class="num"><?= $fmt($r['i'], 0) ?></td><td class="num"><?= $fmt($r['k'], 0) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table>
  </div></div>
  <?php endif; ?>

<?php elseif ($tab === 'trk'): ?>
  <?php if (!$rowsT): ?><div class="empty">No truck data for those dates.</div><?php else: ?>
  <div class="sg-split"><div class="sg-mw"><div id="sgMap"></div><div id="sgMapNote" class="sg-mapnote" hidden></div></div><div class="sg-tw">
  <table class="report-table" id="tbl"><thead><tr><th class="sortable" data-k="v">Truck</th><th class="sortable num sorted" data-k="p">% speeding</th><th class="sortable num" data-k="ph">Highway %</th><th class="sortable num" data-k="pc">City %</th><th class="sortable num" data-k="a">Avg km/h over</th><th class="sortable num" data-k="i">Incidents</th><th class="sortable num" data-k="k">Distance km</th><th class="sortable num" data-k="mh">Top speed hwy</th><th class="sortable num" data-k="mc">Top speed city</th></tr></thead><tbody>
  <?php $mxT = max(array_map(function ($r) { return (float)$r['p']; }, $rowsT)) ?: 1; foreach ($rowsT as $r): ?>
    <tr class="sg-pick" data-v="<?= h($r['v']) ?>"><td><?= h($r['v']) ?></td>
      <td class="num"><span class="sg-bar" style="width:<?= round((float)$r['p'] / $mxT * 60) ?>px"></span><?= $fmt($r['p'], 2) ?></td><td class="num"><?= $fmt($r['ph'], 2) ?></td><td class="num"><?= $fmt($r['pc'], 2) ?></td><td class="num"><?= isset($r['a']) ? $fmt($r['a'], 1) : '' ?></td><td class="num"><?= $fmt($r['i'], 0) ?></td><td class="num"><?= $fmt($r['k'], 0) ?></td><td class="num"><?= $fmt($r['mh'], 0) ?></td><td class="num"><?= $fmt($r['mc'], 0) ?></td>
</tr>
  <?php endforeach; ?>
  </tbody></table>
  <div class="sg-note">Daily truck totals for your dates; % speeding is speeding observations divided by observations. Speeds in km/h. Terminal and Driver do not apply here; use Unit or search.</div>
  </div></div>
  <?php endif; ?>

<?php else: ?>
  <?php if (!$fleet): ?><div class="empty">No fleet score data.</div><?php else: ?>
  <?php
    $W = 760; $H = 230; $L = 38; $R = 14; $T = 10; $B = 38; $n = count($fleet);
    $lo = floor((min(array_map(function ($r) { return min($r['s'], $r['p25']); }, $fleet)) - 20) / 50) * 50; $hi = ceil((max(array_map(function ($r) { return max($r['s'], $r['p75']); }, $fleet)) + 20) / 50) * 50;
    $X = function ($i) use ($n, $W, $L, $R) { return $L + ($n > 1 ? $i * ($W - $L - $R) / ($n - 1) : 0); }; $Y = function ($v) use ($lo, $hi, $H, $T, $B) { return $T + ($hi - $v) / ($hi - $lo) * ($H - $T - $B); };
    $band = ''; foreach ($fleet as $i => $r) $band .= round($X($i), 1) . ',' . round($Y($r['p75']), 1) . ' '; for ($i = $n - 1; $i >= 0; $i--) $band .= round($X($i), 1) . ',' . round($Y($fleet[$i]['p25']), 1) . ' ';
    $line = function ($k) use ($fleet, $X, $Y) { $o = ''; foreach ($fleet as $i => $r) $o .= round($X($i), 1) . ',' . round($Y($r[$k]), 1) . ' '; return $o; };
  ?>
  <div class="sg-chart" style="max-width:820px"><svg viewBox="0 0 <?= $W ?> <?= $H ?>" width="100%" style="max-height:260px" role="img" aria-label="Cooney's SpeedGauge safety score against Canadian fleets by month">
    <?php for ($v = $lo; $v <= $hi; $v += 50): ?><line x1="<?= $L ?>" x2="<?= $W - $R ?>" y1="<?= round($Y($v), 1) ?>" y2="<?= round($Y($v), 1) ?>" stroke="#e3e8ee"/><text x="<?= $L - 6 ?>" y="<?= round($Y($v) + 4, 1) ?>" font-size="11" text-anchor="end" fill="#6b7686"><?= $v ?></text><?php endfor; ?>
    <polygon points="<?= trim($band) ?>" fill="#2c5f8a" opacity=".12"/>
    <polyline points="<?= trim($line('p50')) ?>" fill="none" stroke="#6b7686" stroke-width="2" stroke-dasharray="5 4"/>
    <polyline points="<?= trim($line('s')) ?>" fill="none" stroke="#0e1a2e" stroke-width="2.5"/>
    <?php foreach ($fleet as $i => $r): ?><circle cx="<?= round($X($i), 1) ?>" cy="<?= round($Y($r['s']), 1) ?>" r="4" fill="#0e1a2e" stroke="#fff" stroke-width="2"><title><?= h($r['p'] . ': Cooney ' . (int)$r['s'] . ', Canadian median ' . (int)$r['p50']) ?></title></circle><text x="<?= round($X($i), 1) ?>" y="<?= $H - 20 ?>" font-size="11" text-anchor="middle" fill="#6b7686"><?= h(date('M', strtotime($r['p'] . '-01'))) ?></text><?php if ($i === 0 || substr($r['p'], 5, 2) === '01'): ?><text x="<?= round($X($i), 1) ?>" y="<?= $H - 6 ?>" font-size="10" text-anchor="middle" fill="#6b7686"><?= h(substr($r['p'], 0, 4)) ?></text><?php endif; ?><?php endforeach; ?>
  </svg>
  <div class="sg-leg"><span><i style="background:#0e1a2e"></i>Cooney</span><span><i style="background:#6b7686"></i>Canadian fleets, median</span><span><i style="background:#2c5f8a; opacity:.3; height:10px"></i>Canadian fleets, 25th to 75th percentile</span></div></div>
  <table class="report-table" style="max-width:820px"><thead><tr><th>Month</th><th class="num">Cooney</th><th class="num">Cooney percentile</th><th class="num">Canada 25th</th><th class="num">Canada median</th><th class="num">Canada 75th</th><th class="num">Canada best</th></tr></thead><tbody>
  <?php foreach (array_reverse($fleet) as $r): ?><tr><td><?= h($mlab($r['p'])) ?></td><td class="num"><b><?= (int)$r['s'] ?></b></td><td class="num"><b><?= h($ord($r['pct'])) ?></b></td><td class="num"><?= (int)$r['p25'] ?></td><td class="num"><?= (int)$r['p50'] ?></td><td class="num"><?= (int)$r['p75'] ?></td><td class="num"><?= (int)$r['mx'] ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <div class="sg-note">SpeedGauge Safety Score runs 350 to 850; higher is safer. Cooney percentile is worked out from SpeedGauge's quartile points (best, 75th, median, 25th, lowest) by drawing straight lines between them, so it is an estimate. Updated monthly, so the latest month is the previous full month. This tab shows the last 12 months whatever the filters say.</div>
  <?php endif; ?>
<?php endif; ?>
<?php endif; ?>
</div>
<?php if (!$err && ($tab === 'inc' || $tab === 'drv' || $tab === 'trk')): ?>
<script><?php readfile(__DIR__ . '/../../assets/map-basemap.js'); ?></script>
<script>
(function () {
  "use strict";
  if (!document.getElementById('sgMap')) return;
  var ALL = <?= json_encode($inc, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>, TAB = <?= json_encode($tab) ?>, SHOWY = <?= json_encode($showY) ?>, MN = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
  function fd(t) { return MN[+t.slice(5, 7) - 1] + ' ' + t.slice(8, 10) + (SHOWY ? ' ' + t.slice(0, 4) : '') + ' ' + t.slice(11, 16); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  var l = document.createElement('link'); l.rel = 'stylesheet'; l.href = '<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.css'; document.head.appendChild(l);
  var s = document.createElement('script'); s.src = '<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js';
  s.onload = function () {
    var map = L.map('sgMap'), mk = [], group = L.layerGroup().addTo(map), note = document.getElementById('sgMapNote'), sel = null;
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { subdomains: 'abc', attribution: '&copy; OpenStreetMap contributors', maxZoom: 19 }).addTo(map); if (window.addMapSatToggle) addMapSatToggle(map);
    ALL.forEach(function (r, i) {
      if (r.la == null || r.lo == null) { mk.push(null); return; }
      var col = r.o >= 30 ? '#b23a2e' : r.o >= 20 ? '#d9480f' : '#c58a00';
      var m = L.circleMarker([r.la, r.lo], { radius: 6, color: '#fff', weight: 2, fillColor: col, fillOpacity: 1 }).bindTooltip(esc(fd(r.t)) + ' truck ' + esc(r.v) + ' · ' + Math.round(r.s) + ' in a ' + Math.round(r.l) + ' (+' + Math.round(r.o) + ')' + (r.n ? ' · ' + esc(r.n) : ''));
      if (TAB === 'inc') m.on('click', function () { var tr = document.querySelector('#tbl tr[data-i="' + i + '"]'); if (tr) { tr.scrollIntoView({ block: 'center' }); mark(tr); } });
      m.addTo(group); mk.push(m);
    });
    function bounds(pred) { var ll = []; ALL.forEach(function (r, i) { if (mk[i] && pred(r)) ll.push([r.la, r.lo]); }); return ll; }
    function mark(tr) { Array.prototype.forEach.call(document.querySelectorAll('#tbl tr.sel'), function (x) { x.classList.remove('sel'); }); if (tr) tr.classList.add('sel'); }
    function showAll() { group.clearLayers(); mk.forEach(function (m) { if (m) group.addLayer(m); }); var ll = bounds(function () { return true; }); if (ll.length) map.fitBounds(ll, { padding: [24, 24] }); else map.setView([44, -79], 7); note.hidden = true; }
    function collapse() { Array.prototype.forEach.call(document.querySelectorAll('#tbl tr.dtl'), function (x) { x.parentNode.removeChild(x); }); }
    function expand(tr, pred) {   // a list under the row of every incident behind that driver's / truck's figures; click one to find it on the map
      collapse(); var items = []; ALL.forEach(function (r, i) { if (pred(r)) items.push(i); });
      var h = items.length ? '<table class="sg-sub"><thead><tr><th>Time</th>' + (TAB === 'drv' ? '<th>Truck</th>' : '<th>Driver</th>') + '<th>Location</th><th class="num">Limit</th><th class="num">Speed</th><th class="num">Over</th></tr></thead><tbody>' + items.map(function (i) { var r = ALL[i]; return '<tr data-j="' + i + '"><td>' + esc(fd(r.t)) + '</td><td>' + esc(TAB === 'drv' ? r.v : (r.n || 'No driver')) + '</td><td>' + esc(r.loc) + '</td><td class="num">' + Math.round(r.l) + '</td><td class="num">' + Math.round(r.s) + '</td><td class="num ' + (r.o >= 30 ? 'sg-over' : r.o >= 20 ? 'sg-warn' : '') + '">+' + Math.round(r.o) + '</td></tr>'; }).join('') + '</tbody></table>' : '<div class="sg-note">No incidents in these dates for this selection.</div>';
      var d = document.createElement('tr'); d.className = 'dtl'; d.innerHTML = '<td colspan="' + tr.cells.length + '">' + h + '</td>'; tr.parentNode.insertBefore(d, tr.nextSibling);
      Array.prototype.forEach.call(d.querySelectorAll('tbody tr'), function (x) { x.addEventListener('click', function (e) { e.stopPropagation(); var i = +x.dataset.j, r = ALL[i], m = mk[i]; if (m) { map.setView([r.la, r.lo], Math.max(map.getZoom(), 14)); m.openTooltip(); } }); });
    }
    function showOnly(pred, label) {
      group.clearLayers(); var ll = []; ALL.forEach(function (r, i) { if (mk[i] && pred(r)) { group.addLayer(mk[i]); ll.push([r.la, r.lo]); } });
      if (ll.length) { map.fitBounds(ll, { padding: [40, 40], maxZoom: 13 }); note.textContent = label + ': ' + ll.length + ' incident' + (ll.length === 1 ? '' : 's') + ' on the map'; } else note.textContent = label + ': no incidents with a map position';
      note.hidden = false;
    }
    showAll();
    Array.prototype.forEach.call(document.querySelectorAll('#tbl tbody tr'), function (tr) {
      tr.addEventListener('click', function (e) {
        if (e.target.closest('a') || tr.classList.contains('dtl')) return;
        if (TAB === 'inc') {
          var i = +tr.dataset.i, r = ALL[i], m = mk[i], lk = e.target.closest('.sg-lk');
          if (lk) {   // a driver or truck name: all of that driver's / truck's incidents in view
            var kind = lk.dataset.lk, k2 = kind + '|' + (kind === 'd' ? r.id + '|' + (r.id === '' ? r.v : '') : r.v);
            if (sel === k2) { sel = null; mark(null); showAll(); return; }
            sel = k2; mark(tr);
            if (kind === 'd') showOnly(function (x) { return r.id !== '' ? x.id === r.id : (x.id === '' && x.v === r.v); }, r.id !== '' ? (r.n || r.id) : 'Truck ' + r.v + ' (no driver)'); else showOnly(function (x) { return x.v === r.v; }, 'Truck ' + r.v);
            return;
          }
          if (sel !== null) { sel = null; showAll(); }   // bring every pin back first, then go to this one
          mark(tr); if (m) { map.setView([r.la, r.lo], Math.max(map.getZoom(), 14)); m.openTooltip(); } return;
        }
        var key = tr.dataset.id + '|' + tr.dataset.v;
        if (sel === key) { sel = null; mark(null); collapse(); showAll(); return; }
        sel = key; mark(tr);
        var label = (tr.cells[0].textContent || '').trim();
        if (TAB === 'drv') {   // match on the TMW ID (any letter case), else on the name, else (no driver logged in) on the truck
          var id = (tr.dataset.id || '').toUpperCase(), v = tr.dataset.v || '', nm = (tr.dataset.n || '').toUpperCase().replace(/\s+/g, ' ').trim();
          var pd = function (r) { return (id !== '' && (r.id || '').toUpperCase() === id) || (nm !== '' && (r.n || '').toUpperCase().replace(/\s+/g, ' ').trim() === nm) || (id === '' && nm === '' && v !== '' && r.id === '' && r.v === v); };
          showOnly(pd, label); expand(tr, pd);
        }
        else { var tv = tr.dataset.v, pt = function (r) { return r.v === tv; }; showOnly(pt, 'Truck ' + tv); expand(tr, pt); }
      });
    });
    function fit() { if (window.sgLock) sgLock(); var sp = document.querySelector('.sg-split'), b = document.querySelector('.sg-body'); if (sp && b && window.innerWidth >= 1100) { var off = sp.getBoundingClientRect().top - b.getBoundingClientRect().top + b.scrollTop; sp.style.height = Math.max(320, b.clientHeight - off - 10) + 'px'; } else if (sp) sp.style.height = ''; map.invalidateSize(); }
    fit(); window.addEventListener('resize', function () { fit(); });
    setTimeout(function () { fit(); if (!sel) showAll(); }, 300);
  };
  document.head.appendChild(s);
})();
</script>
<?php endif; ?>
<?php if (!$err && ($tab === 'inc' || $tab === 'drv' || $tab === 'trk')): ?>
<script>
(function () {   // click a column heading to sort (numbers as numbers)
  var tb = document.querySelector('#tbl tbody'); if (!tb) return; var ths = document.querySelectorAll('#tbl th.sortable');
  Array.prototype.forEach.call(ths, function (th, ci) {
    th.addEventListener('click', function () {
      var idx = Array.prototype.indexOf.call(th.parentNode.children, th), asc = !th.classList.contains('sorted') || !th.classList.contains('asc'), num = th.classList.contains('num');
      Array.prototype.forEach.call(tb.querySelectorAll('tr.dtl'), function (x) { x.parentNode.removeChild(x); });
      var rows = Array.prototype.slice.call(tb.rows);
      rows.sort(function (a, b) { var x = a.cells[idx].dataset.v || a.cells[idx].textContent.trim(), y = b.cells[idx].dataset.v || b.cells[idx].textContent.trim(); if (num) { x = parseFloat(x.replace(/[^0-9.\-]/g, '')); y = parseFloat(y.replace(/[^0-9.\-]/g, '')); x = isNaN(x) ? -1e12 : x; y = isNaN(y) ? -1e12 : y; return asc ? x - y : y - x; } return asc ? x.localeCompare(y) : y.localeCompare(x); });
      rows.forEach(function (r) { tb.appendChild(r); }); Array.prototype.forEach.call(ths, function (t) { t.classList.remove('sorted', 'asc'); }); th.classList.add('sorted'); if (asc) th.classList.add('asc');
    });
  });
})();
</script>
<?php endif; ?>
<script>
(function () {   // the page itself never scrolls: filter bar, stats bar and tabs stay put, and only the area under them scrolls
  window.sgLock = function () {
    var b = document.querySelector('.sg-body'); if (!b) return; var f = document.querySelector('footer'), fh = f ? f.offsetHeight : 0;
    b.style.height = Math.max(240, window.innerHeight - b.getBoundingClientRect().top - fh) + 'px'; b.style.overflow = 'auto'; b.style.boxSizing = 'border-box';
    document.documentElement.style.overflow = 'hidden'; document.body.style.overflow = 'hidden';
  };
  sgLock(); window.addEventListener('resize', sgLock); window.addEventListener('load', sgLock); setTimeout(sgLock, 300);
  var hdr = document.querySelector('header.ui-filters'); if (hdr) { var t = hdr.querySelector('.filters-toggle'); if (t) t.addEventListener('click', function () { setTimeout(sgLock, 50); setTimeout(sgLock, 250); }); }
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
