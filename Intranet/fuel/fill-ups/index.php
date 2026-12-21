<?php
/**
 * Fuel > Fuel Fill-ups: fill-ups found from the PeopleNet tank level (dbo.vPNetFuelFill: one row per rise of 10 points or more between PerformX periods),
 * each matched to the fuel-card purchases (dbo.FuelDetail) for that unit the same or the previous day, or to a yard pump fill the same day (dbo.vFuelYard, via
 * the view's Yard* columns), or to a daily supplier purchase (PetroPass, Stinson) the same or the previous day (the view's Supplier* columns). A fill with neither, in a month whose card file is loaded, is the one to look at. Reads dbo.vPNetFuelFill, dbo.vPNetOIFeedStatus and dbo.DriverAssetInfo. Read only.
 */
$pageTitle = 'Fuel Fill-ups';
require __DIR__ . '/../../includes/functions.php';
require_page_access('fuel-fillups');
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
$unitSel = trim((string)($_GET['u'] ?? '')); if (strlen($unitSel) > 12) $unitSel = substr($unitSel, 0, 12);
$drvSel = trim((string)($_GET['d'] ?? '')); if (strlen($drvSel) > 60) $drvSel = substr($drvSel, 0, 60);
$minRise = in_array((int)($_GET['rise'] ?? 20), [10, 15, 20, 30, 40], true) ? (int)($_GET['rise'] ?? 20) : 20;   // rises of 10-20 points can be gauge movement
$locSel = trim((string)($_GET['loc'] ?? '')); if (strlen($locSel) > 80) $locSel = substr($locSel, 0, 80);   // where the fuel was bought: yard | s:<supplier> | c:<card location>
$ownSel = in_array($_GET['own'] ?? '', ['company', 'broker'], true) ? $_GET['own'] : '';   // Owned on Vehicle Assets: company trucks, broker trucks, or both
$ownVal = $ownSel === 'company' ? 'Company' : ($ownSel === 'broker' ? 'Broker' : '');
$ownSql = function ($col) use ($ownVal) { return $ownVal === '' ? '' : " AND EXISTS (SELECT 1 FROM dbo.VehicleAssetInfo vo WHERE vo.Owned = '$ownVal' AND UPPER(LTRIM(RTRIM(vo.Number))) IN (UPPER(LTRIM(RTRIM($col))), UPPER(REPLACE(LTRIM(RTRIM($col)), 'T', ''))))"; };
$grpSel = in_array($_GET['g'] ?? '', ['nocard', 'low', 'tank'], true) ? $_GET['g'] : '';   // stat tile that is switched on
$scopeUnits = null; $hasYard = false; $hasSup = false; $hasTS = false; $hasES = false; $supErr = ''; $LIMIT = 3000; $err = ''; $rows = []; $units = []; $drivers = []; $stale = null; $loaded = []; $total = 0;
$tc = function ($n) { $n = trim((string)$n); if ($n === '' || $n !== strtoupper($n) && $n !== strtolower($n)) return $n; $n = mb_convert_case(strtolower($n), MB_CASE_TITLE, 'UTF-8'); return preg_replace_callback('/\b(Mc|Mac(?=[a-z]{3}))([a-z])/', function ($m) { return $m[1] . strtoupper($m[2]); }, $n); };
$lf = function ($n) use ($tc) {   // Last, First
    $n = $tc($n); if ($n === '' || strpos($n, ',') !== false || strpos($n, ' ') === false) return $n;
    $w = preg_split('/\s+/', $n); $suf = ''; if (count($w) > 2 && preg_match('/^(jr\.?|sr\.?|ii|iii|iv)$/i', end($w))) $suf = ' ' . array_pop($w);
    $last = array_pop($w); while ($w && count($w) > 1 && preg_match('/^(de|del|di|da|van|von|der|la|le|st\.?)$/i', end($w))) $last = array_pop($w) . ' ' . $last;
    return $last . ', ' . implode(' ', $w) . $suf;
};
try {
    $pdo = get_pdo();
    $dw = 'FillDate >= :f AND FillDate < DATEADD(day, 1, CAST(:t AS date))' . $ownSql('VehicleNumber'); $dp = [':f' => $from, ':t' => $to];
    $st = $pdo->prepare("SELECT VehicleNumber, DriverID, MAX(DriverName) AS DriverName FROM dbo.vPNetFuelFill WHERE $dw GROUP BY VehicleNumber, DriverID"); $st->execute($dp); $fillRows = $st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor();   // read the whole list before the next query runs on this connection
    $pairs = []; $scopeUnits = null;
    $byTruck = []; $asset = []; foreach (['SELECT LTRIM(RTRIM(Truck)) AS k, Driver AS n FROM dbo.DriverAssetInfo WHERE ISNULL(LTRIM(RTRIM(Truck)), \'\') <> \'\'' ] as $q) { try { foreach ($pdo->query($q)->fetchAll(PDO::FETCH_ASSOC) as $r) if (!isset($byTruck[(string)$r['k']])) $byTruck[(string)$r['k']] = trim((string)$r['n']); } catch (Throwable $e0) { } }
    foreach ($fillRows as $r) {
        if ($r['VehicleNumber'] !== null && trim((string)$r['VehicleNumber']) !== '') $units[trim((string)$r['VehicleNumber'])] = trim((string)$r['VehicleNumber']);
        $did = trim((string)$r['DriverID']); $nm = trim((string)$r['DriverName']); if ($nm === '') $nm = $byTruck[trim((string)$r['VehicleNumber'])] ?? '';
        $dk = $lf($nm) !== '' ? 'n:' . $lf($nm) : $did;   // the driver's key in the pick list
        if ($lf($nm) !== '') $drivers['n:' . $lf($nm)] = $lf($nm);   // one entry per driver name, however many IDs or trucks the fills carry
        elseif ($did !== '') $drivers[$did] = $did;   // fills with no driver ID: the driver is the one assigned to that truck
        if ($dk !== '') $pairs[] = [trim((string)$r['VehicleNumber']), $dk];   // which driver used which unit in these dates
    }
    // The unit and driver lists follow each other: pick a unit and the drivers are those who used it; pick a driver and the units are the ones they drove
    $scopeUnits = null;
    if ($unitSel !== '') { $scopeUnits = [strtoupper($unitSel)]; $okD = []; foreach ($pairs as $pr) if (strtoupper($pr[0]) === strtoupper($unitSel)) $okD[$pr[1]] = 1; if ($drvSel !== '') $okD[$drvSel] = 1; $drivers = array_intersect_key($drivers, $okD); }
    if ($drvSel !== '') { $okU = []; foreach ($pairs as $pr) if ($pr[1] === $drvSel) $okU[$pr[0]] = 1; if ($unitSel !== '') $okU[$unitSel] = 1; $units = array_intersect_key($units, $okU); if ($unitSel === '') $scopeUnits = array_map('strtoupper', array_keys($okU)); }
    asort($units, SORT_STRING); asort($drivers, SORT_STRING | SORT_FLAG_CASE);
    try { foreach ($pdo->query("SELECT DISTINCT CONVERT(varchar(7), CardDate, 120) AS M FROM dbo.vPNetFuelFill WHERE CardDate IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $m) $loaded[(string)$m] = 1; } catch (Throwable $e1) { }
    $where = "$dw AND RisePct >= :rise"; $par = $dp + [':rise' => $minRise];
    if ($unitSel !== '') { $where .= ' AND VehicleNumber = :u'; $par[':u'] = $unitSel; }
    if ($drvSel !== '' && strncmp($drvSel, 'n:', 2) !== 0) { $where .= ' AND DriverID = :d'; $par[':d'] = $drvSel; }   // an "n:" choice is a name, matched below
    $locs = [];   // pick list for the dates chosen: the yard pump, each supplier whose daily data matched, each card location
    try { $lq = $pdo->prepare("SELECT DISTINCT CardLocation FROM dbo.vPNetFuelFill WHERE $dw AND CardMatched = 1 AND CardLocation IS NOT NULL"); $lq->execute($dp); foreach ($lq->fetchAll(PDO::FETCH_COLUMN) as $cl) { $cl = trim((string)$cl); if ($cl !== '') $locs['c:' . $cl] = $cl; } } catch (Throwable $el) { }
    try { $lq = $pdo->prepare("SELECT DISTINCT SupplierSources FROM dbo.vPNetFuelFill WHERE $dw AND SupplierMatched = 1"); $lq->execute($dp); foreach ($lq->fetchAll(PDO::FETCH_COLUMN) as $ss) foreach (explode(',', (string)$ss) as $nm) { $nm = trim($nm); if ($nm !== '') $locs['s:' . $nm] = $nm; } } catch (Throwable $el) { }
    $ysites = []; try { $lq = $pdo->prepare("SELECT DISTINCT YardSite FROM dbo.vPNetFuelFill WHERE $dw AND YardMatched = 1 AND YardSite IS NOT NULL"); $lq->execute($dp); foreach ($lq->fetchAll(PDO::FETCH_COLUMN) as $ys) { $ys = trim((string)$ys); if ($ys !== '') $ysites['ys:' . $ys] = ucfirst(strtolower($ys)) . ' yard pump'; } } catch (Throwable $el) { }
    asort($locs, SORT_STRING | SORT_FLAG_CASE); asort($ysites); $locs = ['yard' => 'Yard pump (all yards)'] + $ysites + $locs;
    if ($locSel === 'yard') { $where .= ' AND YardMatched = 1'; }
    elseif (strncmp($locSel, 'ys:', 3) === 0) { $where .= ' AND YardMatched = 1 AND YardSite = :loc'; $par[':loc'] = substr($locSel, 3); }
    elseif (strncmp($locSel, 's:', 2) === 0) { $where .= " AND SupplierMatched = 1 AND (', ' + SupplierSources + ',') LIKE :loc"; $par[':loc'] = '%, ' . str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], substr($locSel, 2)) . ',%'; }
    elseif (strncmp($locSel, 'c:', 2) === 0) { $where .= ' AND CardMatched = 1 AND CardLocation = :loc'; $par[':loc'] = substr($locSel, 2); }
    $c = $pdo->prepare("SELECT COUNT(*) FROM dbo.vPNetFuelFill WHERE $where"); $c->execute($par); $total = (int)$c->fetchColumn();
    $base = "VehicleNumber, DriverID, DriverName, CONVERT(varchar(16), LevelAfterAt, 120) AS T, LevelBeforePct, LevelAfterPct, RisePct, EstLitres, TankLitres, CardPurchases, CardLitres, CardCost, CardLocation, CONVERT(varchar(10), CardDate, 120) AS CardDay, CardMatched, WasLow";
    $yardCols = ", YardFills, YardLitres, CONVERT(varchar(16), YardAt, 120) AS YardTime, YardMatched, AnyMatched";   // the view's yard columns
    $supCols = ", SupplierFills, SupplierLitres, CONVERT(varchar(16), SupplierAt, 120) AS SupplierTime, SupplierSources, SupplierMatched";   // daily supplier purchases (PetroPass, Stinson), added by the Data chat's script 11
    $supDet = ", SupplierCost, SupplierLocation, SupplierCard, CONVERT(varchar(10), SupplierDate, 120) AS SupplierDay";   // the matched purchase's cost, place, card and date (script 11, second version)
    $yardDet = ", YardSite, YardAccount, YardCost, CONVERT(varchar(10), YardDate, 120) AS YardDay, YardCard";   // the matched yard fill's site, pump account, cost and date (script 11, third version)
    // The view now sizes each truck from VehicleAssetInfo.FuelTankL (else the PNetTruckTank table) and says so in TankSource / LevelSource; older views lack them.
    try { $hasTS = (bool)$pdo->query("SELECT COL_LENGTH('dbo.vPNetFuelFill', 'TankSource')")->fetchColumn() && (bool)$pdo->query("SELECT COL_LENGTH('dbo.vPNetFuelFill', 'LevelSource')")->fetchColumn(); } catch (Throwable $eTs) { $hasTS = false; }
    if ($hasTS) $base .= ", TankSource, LevelSource";
    // scripts 11 + 12: EstSource says how Est. litres was worked out: Measured (the truck's own litres per point) or Tank size (rise x usable tank)
    try { $hasES = true; foreach (['EstSource', 'LitresPerPoint', 'LitresPerPointFills', 'EstLitresTankSize'] as $ec) if (!(bool)$pdo->query("SELECT COL_LENGTH('dbo.vPNetFuelFill', '$ec')")->fetchColumn()) $hasES = false; } catch (Throwable $eEs) { $hasES = false; }
    if ($hasES) $base .= ", EstSource, LitresPerPoint, LitresPerPointFills, EstLitresTankSize";
    $hasDet = false; $hasYDet = false;
    // newest view first, then older ones, so the page keeps working until the database script has been run: yard + supplier + purchase details, yard + supplier, yard only, card only
    foreach ([[$yardCols . $supCols . $supDet . $yardDet, 4], [$yardCols . $supCols . $supDet, 3], [$yardCols . $supCols, 2], [$yardCols, 1], ['', 0]] as [$cols, $lvl]) {
        try {
            $st = $pdo->prepare("SELECT TOP $LIMIT $base$cols FROM dbo.vPNetFuelFill WHERE $where ORDER BY LevelAfterAt DESC");
            $st->execute($par); $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            $hasYard = $lvl >= 1; $hasSup = $lvl >= 2; $hasDet = $lvl === 3 || $lvl === 4; $hasYDet = $lvl >= 4; break;
        } catch (Throwable $eC) { if ($supErr === '' && $lvl === 2) $supErr = safe_err($eC); if ($lvl === 0) throw $eC; }
    }
    try { $fs = $pdo->query("SELECT IsStale, MinutesSinceSuccess FROM dbo.vPNetOIFeedStatus WHERE Feed = 'performx'")->fetch(PDO::FETCH_ASSOC); if ($fs) $stale = $fs; } catch (Throwable $e2) { }
} catch (Throwable $e) { $err = safe_err($e); }
// Each truck's own fuel tank size (Lists > Vehicle Assets, litres; sql/229). With it, Est. litres = Rise x tank size; without it the view's own estimate (its default tank size) is kept.
$tankOf = [];
try { foreach ($pdo->query("SELECT UPPER(LTRIM(RTRIM(Number))) AS N, FuelTankL FROM dbo.VehicleAssetInfo WHERE FuelTankL IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $tk) { $tankOf[$tk['N']] = (int)$tk['FuelTankL']; $tankOf[$tk['N'] . 'T'] = (int)$tk['FuelTankL']; } } catch (Throwable $et) { $tankOf = []; }
// Per-truck gauge calibration (dbo.PNetTruckFuelCal, scripts 11 + 12): each truck's measured litres per point against its entered tank. Optional; shown as it comes.
$cal = [];
try { $cal = $pdo->query("SELECT TOP 300 * FROM dbo.PNetTruckFuelCal c WHERE 1 = 1" . $ownSql('c.VehicleNumber') . " ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC); if ($cal && array_key_exists('DiffPct', $cal[0])) usort($cal, function ($a, $b) { return abs((float)($b['DiffPct'] ?? 0)) <=> abs((float)($a['DiffPct'] ?? 0)); }); } catch (Throwable $ec) { $cal = []; }
// Suspect fuel sensors, from the last 14 days of the truck data: no level at all, or a level that never moves while the truck burns fuel. Every truck fills at the end of its shift, so a daily snapshot at 100 is normal;
// a level stuck near 100 counts only when no fill-up has been seen. Fuel burned is rough (the truck data has overlapping windows).
$sus = [];
try {
    $sq = $pdo->query("SELECT LTRIM(RTRIM(t.VehicleNumber)) AS V, COUNT(*) AS Periods, CAST(SUM(t.FuelL) AS int) AS Burned, COUNT(t.FuelLevel1Percent) AS WithLevel, MIN(t.FuelLevel1Percent) AS MinPct, MAX(t.FuelLevel1Percent) AS MaxPct,
        (SELECT COUNT(*) FROM dbo.vPNetFuelFill f WHERE LTRIM(RTRIM(f.VehicleNumber)) = LTRIM(RTRIM(t.VehicleNumber)) AND f.LevelAfterAt >= DATEADD(day, -14, GETDATE()) AND f.RisePct >= 10) AS Fills
        FROM dbo.vTruckData t WHERE t.StartDateTime >= DATEADD(day, -14, GETDATE())" . $ownSql('t.VehicleNumber') . " GROUP BY LTRIM(RTRIM(t.VehicleNumber)), t.VehicleNumber HAVING SUM(t.FuelL) > 300");
    foreach ($sq->fetchAll(PDO::FETCH_ASSOC) as $sr) {
        $why = ''; $mn = $sr['MinPct'] === null ? null : (float)$sr['MinPct']; $mx = $sr['MaxPct'] === null ? null : (float)$sr['MaxPct'];
        if ((int)$sr['WithLevel'] === 0 || ($mn === 0.0 && $mx === 0.0)) $why = 'No level reported';
        elseif ($mx - $mn < 5) { if ($mn >= 95) { if ((int)$sr['Fills'] === 0) $why = 'Level stuck near 100, no fill-ups seen'; } else $why = 'Level never moves'; }
        if ($why !== '') { $sr['Why'] = $why; $sus[] = $sr; }
    }
    usort($sus, function ($a, $b) { return [$a['Why'], (string)$a['V']] <=> [$b['Why'], (string)$b['V']]; });
} catch (Throwable $es2) { $sus = []; }
// Fuel check, last 14 days: what the engine says the truck burned, against the litres bought (pump / card / supplier) and the gauge's estimate for the same fill-ups. Daily windows only (20 h or more) so the overlapping partial windows are not counted twice.
// Only fill-ups with a known purchase count on the pump and gauge sides, so the two are comparable. A truck with no engine fuel cannot be checked.
$chk = [];
try {
    $bt = [];
    if ($hasYard) $bt[] = 'WHEN f.YardMatched = 1 AND f.YardLitres > 0 THEN f.YardLitres';
    $bt[] = 'WHEN f.CardPurchases > 0 AND f.CardMatched = 1 AND f.CardLitres > 0 THEN f.CardLitres';
    if ($hasSup) $bt[] = 'WHEN f.SupplierMatched = 1 AND f.SupplierLitres > 0 THEN f.SupplierLitres';
    $blx = 'CASE ' . implode(' ', $bt) . ' END';
    $ck = $pdo->query("SELECT LTRIM(RTRIM(w.VehicleNumber)) AS V, COUNT(*) AS Days, SUM(w.FuelL) AS Engine, SUM(w.KilometersCalculated) AS Km, SUM(p.Pump) AS Pump, SUM(p.Gauge) AS Gauge, SUM(p.Fills) AS Fills, SUM(p.Unmatched) AS Unmatched
        FROM dbo.vTruckData w OUTER APPLY (SELECT SUM($blx) AS Pump, SUM(CASE WHEN $blx IS NOT NULL THEN f.EstLitres END) AS Gauge, COUNT($blx) AS Fills, SUM(CASE WHEN $blx IS NULL THEN 1 ELSE 0 END) AS Unmatched
            FROM dbo.vPNetFuelFill f WHERE LTRIM(RTRIM(f.VehicleNumber)) = LTRIM(RTRIM(w.VehicleNumber)) AND f.LevelAfterAt >= w.StartDateTime AND f.LevelAfterAt < w.EndDateTime AND f.RisePct >= 10) p
        WHERE w.StartDateTime >= DATEADD(day, -14, GETDATE()) AND DATEDIFF(hour, w.StartDateTime, w.EndDateTime) >= 20" . $ownSql('w.VehicleNumber') . " GROUP BY LTRIM(RTRIM(w.VehicleNumber)) HAVING SUM(w.KilometersCalculated) > 500");
    foreach ($ck->fetchAll(PDO::FETCH_ASSOC) as $cr0) {
        $en = (float)$cr0['Engine']; $km = (float)$cr0['Km']; $pu = (float)$cr0['Pump']; $ga = (float)$cr0['Gauge']; $fi = (int)$cr0['Fills'];
        $cr0['EngL100'] = ($en > 0 && $km > 0) ? $en * 100 / $km : null;
        $cr0['PumpDiff'] = ($en > 300 && $fi > 0) ? ($pu - $en) * 100 / $en : null;
        $cr0['GaugeDiff'] = ($en > 300 && $fi > 0) ? ($ga - $en) * 100 / $en : null;
        $cr0['Worst'] = ($cr0['PumpDiff'] === null) ? -1 : max(abs($cr0['PumpDiff']), abs($cr0['GaugeDiff']));
        $chk[] = $cr0;
    }
    usort($chk, function ($a, $b) { return [$b['Worst'], (string)$a['V']] <=> [$a['Worst'], (string)$b['V']]; });
} catch (Throwable $ek) { $chk = []; }
if ($scopeUnits !== null) {   // a unit or driver is picked: the three tiles below show just those trucks
    $inScope = function ($v) use ($scopeUnits) { return in_array(strtoupper(trim((string)$v)), $scopeUnits, true); };
    $cal = array_values(array_filter($cal, function ($r) use ($inScope) { return $inScope($r['VehicleNumber'] ?? ''); }));
    $sus = array_values(array_filter($sus, function ($r) use ($inScope) { return $inScope($r['V']); }));
    $chk = array_values(array_filter($chk, function ($r) use ($inScope) { return $inScope($r['V']); }));
}
$nCard = 0; $nTank = 0; $nLow = 0; $lit = 0.0; $trucks = [];
foreach ($rows as $k => $r) {
    $tkL = $tankOf[strtoupper(trim((string)$r['VehicleNumber']))] ?? null;
    $rows[$k]['EstOwn'] = $tkL !== null && $r['RisePct'] !== null; $rows[$k]['TankL'] = $tkL;
    if ($hasTS) {   // the view's own Est. litres: used as it comes; a figure sized from the truck's own Usable Tank (not the PNetTruckTank default) has no ~
        $rows[$k]['TS'] = trim((string)($r['TankSource'] ?? '')); $rows[$k]['EstOwn'] = $r['EstLitres'] !== null && preg_match('/vehicle|asset|fueltank/i', $rows[$k]['TS']) === 1;
    } elseif ($rows[$k]['EstOwn']) { $rows[$k]['EstLitres'] = round((float)$r['RisePct'] / 100 * $tkL, 1); $r['EstLitres'] = $rows[$k]['EstLitres']; }
    $es = $hasES ? trim((string)($r['EstSource'] ?? '')) : '';
    if ($hasES) $rows[$k]['EstOwn'] = $es === 'Measured';   // Measured: plain; Tank size: shown with a ~
    $tip = '';
    if ($hasES && $es === 'Measured') $tip = 'Measured: rise x this truck\'s own litres per point (' . number_format((float)$r['LitresPerPoint'], 2) . ' L per point, from ' . (int)$r['LitresPerPointFills'] . ' fills)' . ($r['EstLitresTankSize'] !== null ? '. Using the tank size instead: ' . number_format((float)$r['EstLitresTankSize'], 0) . ' L' : '');
    elseif ($hasES && $es === 'Tank size') $tip = 'Tank size: rise x the usable tank' . ($tkL ? ' (' . (int)$tkL . ' L)' : '') . '. This truck does not have 3 or more purchase-matched fills to measure its own litres per point yet.';
    elseif ($rows[$k]['EstOwn']) $tip = 'Rise x this truck\'s tank size (' . (int)$tkL . ' L)';
    else $tip = ($hasTS && ($rows[$k]['TS'] ?? '') !== '' ? 'Tank size from: ' . $rows[$k]['TS'] . '. ' : '') . 'From the default tank size' . ($r['TankLitres'] !== null ? ' (' . number_format((float)$r['TankLitres'], 0) . ' L)' : '') . '. Enter this truck\'s Usable Tank (L) on Lists > Vehicle Assets to use its own.';
    $rows[$k]['EstTip'] = $tip;
    $bl = null; if ($hasYard && (int)($r['YardMatched'] ?? 0) === 1 && (float)($r['YardLitres'] ?? 0) > 0) $bl = (float)$r['YardLitres']; elseif ((int)$r['CardPurchases'] > 0 && (int)$r['CardMatched'] === 1 && (float)$r['CardLitres'] > 0) $bl = (float)$r['CardLitres']; elseif ($hasSup && (int)($r['SupplierMatched'] ?? 0) === 1 && (float)($r['SupplierLitres'] ?? 0) > 0) $bl = (float)$r['SupplierLitres'];
    $rows[$k]['Imp'] = ($bl !== null && (float)$r['RisePct'] >= 20) ? $bl * 100 / (float)$r['RisePct'] : null;   // the tank size this fill-up implies
    $rows[$k]['ImpOff'] = $rows[$k]['Imp'] !== null && $tkL && abs($rows[$k]['Imp'] / $tkL - 1) > 0.15; if ($rows[$k]['ImpOff']) $nTank++;
    $nmx = trim((string)$r['DriverName']); if ($nmx === '') $nmx = $byTruck[trim((string)$r['VehicleNumber'])] ?? '';
    $rows[$k]['Drv'] = $lf($nmx) !== '' ? $lf($nmx) : trim((string)$r['DriverID']);
    $mLoaded = isset($loaded[substr((string)$r['T'], 0, 7)]);   // the card file for that month is in, so "no card purchase" means something
    $matched = $hasYard ? (int)$r['AnyMatched'] === 1 : (int)$r['CardMatched'] === 1;   // card purchase or yard pump fill
    $rows[$k]['St'] = $matched ? 'ok' : (!$mLoaded ? 'unk' : 'no');
    if ($rows[$k]['St'] === 'no') $nCard++; if ((int)$r['WasLow'] === 1) $nLow++; if ($r['EstLitres'] !== null) $lit += (float)$r['EstLitres']; $trucks[(string)$r['VehicleNumber']] = 1;
}
if (strncmp($drvSel, 'n:', 2) === 0) { $dn = substr($drvSel, 2); $rows = array_values(array_filter($rows, function ($r) use ($dn) { return $r['Drv'] === $dn; })); }
$all = count($rows);
if ($grpSel === 'nocard') $rows = array_values(array_filter($rows, function ($r) { return $r['St'] === 'no'; }));
elseif ($grpSel === 'tank') $rows = array_values(array_filter($rows, function ($r) { return $r['ImpOff']; }));
elseif ($grpSel === 'low') $rows = array_values(array_filter($rows, function ($r) { return (int)$r['WasLow'] === 1; }));
$latest = $all ? max(array_column($rows ?: [], 'T') ?: ['']) : '';
$cardTo = $loaded ? max(array_keys($loaded)) : '';
$breadcrumb = '<a href="' . BASE_URL . '/fuel/">Fuel Reporting</a> / Fuel Fill-ups';
require __DIR__ . '/../../includes/header.php';
$mn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']; $mOpt = '<option value="">All Months</option>'; foreach ($mn as $i => $nm) $mOpt .= '<option value="' . ($i + 1) . '"' . ($mo === $i + 1 ? ' selected' : '') . '>' . $nm . '</option>';
$qOpt = '<option value="">All Quarters</option>'; foreach (['Q1' => 'Q1 (Jan&ndash;Mar)', 'Q2' => 'Q2 (Apr&ndash;Jun)', 'Q3' => 'Q3 (Jul&ndash;Sep)', 'Q4' => 'Q4 (Oct&ndash;Dec)'] as $k => $l) $qOpt .= '<option value="' . $k . '"' . ($qt === $k ? ' selected' : '') . '>' . $l . '</option>';
$pOpt = ''; foreach ($presets as $k => $l) $pOpt .= '<option value="' . $k . '"' . ($rng === $k ? ' selected' : '') . '>' . h($l) . '</option>';
$clr = "this.form.mo.value=''; this.form.qt.value=''";
$isStale = $stale && (int)$stale['IsStale'];
require_once __DIR__ . '/../../includes/fuel-shell.php';
fuel_shell_start('fuel-fillups');
$ctl = '<form method="get" id="alForm" class="dbx-ctl"><input type="hidden" name="g" value="' . h($grpSel) . '">'
     . '<select name="r" class="month-select" onchange="' . $clr . '">' . $pOpt . '</select>'
     . '<input type="date" class="month-select" style="padding:2px 6px" name="from" value="' . h($from) . '" onchange="this.form.r.value=\'custom\'; ' . $clr . '"><span class="dim">to</span><input type="date" class="month-select" style="padding:2px 6px" name="to" value="' . h($to) . '" onchange="this.form.r.value=\'custom\'; ' . $clr . '">'
     . '<select name="mo" class="month-select" onchange="this.form.qt.value=\'\'">' . $mOpt . '</select><select name="qt" class="month-select" onchange="this.form.mo.value=\'\'">' . $qOpt . '</select>'
     . ui_select('own', ['' => 'Co. + broker', 'company' => 'Company', 'broker' => 'Broker'], $ownSel) . ui_select('u', ['' => 'All units'] + $units, $unitSel) . ui_select('d', ['' => 'All drivers'] + $drivers, $drvSel) . ui_select('loc', ['' => 'All locations'] + ($locs ?? []), $locSel) . ui_select('rise', [10 => 'Rise 10+ points', 15 => 'Rise 15+ points', 20 => 'Rise 20+ points', 30 => 'Rise 30+ points', 40 => 'Rise 40+ points'], (string)$minRise)
     . '<input type="text" id="fQ" class="month-select" style="padding:2px 6px;background:#fff;color:inherit;max-width:110px" placeholder="Search" title="Search unit, driver or place" autocomplete="off"></form>';
fuel_shell_head('Fuel Fill-ups', $ctl);
echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#alForm select, #alForm input"), function (i) { i.addEventListener("change", function () { i.form.submit(); }); });</script>';
$sb = [['Fill-ups', number_format($all), '', $grpSel === '', false], ['Trucks', count($trucks), null, false, false], ['No card purchase', $nCard, 'nocard', $grpSel === 'nocard', $nCard > 0], ['Started low', $nLow, 'low', $grpSel === 'low', false], ['Tank off 15%+', $nTank, 'tank', $grpSel === 'tank', $nTank > 0],
       ['Est. litres', $lit > 0 ? number_format($lit) : '-', null, false, false], ['Card data to', $cardTo !== '' ? date('M Y', strtotime($cardTo . '-01')) : 'none', null, false, false], ['Latest', $latest !== '' ? date('M j, g:i A', strtotime($latest)) : '-', null, false, false], ['Data', $isStale ? 'Stale (' . (int)$stale['MinutesSinceSuccess'] . ' min)' : 'Current', null, false, $isStale]];
$sbTip = ['Started low' => 'Started at 25% or less', 'Tank off 15%+' => 'Implied tank size is more than 15% away from the truck\'s Usable Tank (L)', 'Est. litres' => 'Fuel levels come from the Tank 1 sender only (no truck reports Tank 2), so Est. litres is a guide. The pump and card litres are the real numbers. Trucks that send no level at all cannot show fill-ups.'];
echo '<div class="stat-bar" id="alStats" style="--n:' . count($sb) . '">';
foreach ($sb as $x) echo '<div class="stat' . ($x[2] !== null ? ' clickable' : '') . ($x[3] ? ' on' : '') . '"' . ($x[2] !== null ? ' data-cat="' . h($x[2]) . '"' : '') . (isset($sbTip[$x[0]]) ? ' title="' . h($sbTip[$x[0]]) . '"' : '') . '><span class="k">' . h($x[0]) . '</span><span class="v' . ($x[4] ? ' flag' : '') . '">' . h((string)$x[1]) . '</span></div>';
echo '</div>';
echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#alStats .stat.clickable"), function (t) { t.addEventListener("click", function () { var f = document.getElementById("alForm"); f.elements["g"].value = t.dataset.cat; f.submit(); }); });</script>';
?>
<style>
  #alStats{margin:0 !important; grid-template-columns:repeat(var(--n),minmax(0,1fr)) !important; gap:6px !important;} #alStats .stat{padding:3px 8px 4px !important; height:auto !important; min-height:0 !important; overflow:visible !important;} #alStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; overflow:hidden; text-overflow:ellipsis;} #alStats .stat .v{font-size:17px !important; white-space:nowrap;}
  @media (max-width:1500px){ #alStats{grid-template-columns:repeat(auto-fit,minmax(130px,1fr)) !important;} #alStats .stat .v{font-size:20px !important;} }
  #alStats .stat.clickable{cursor:pointer;}
  .dbx-head .dbx-ctl{align-items:center;}
  .dbx-head .dbx-ctl select, .dbx-head .dbx-ctl input[type=date], .dbx-head .dbx-ctl input[type=text], .dbx-head .dbx-ctl .dp-btn{height:26px !important; box-sizing:border-box !important; line-height:1.1 !important;}   /* every filter the same height, so they centre on the title */
  .dbx-head .dbx-ctl .dp{display:inline-flex !important; align-items:center; max-width:112px; min-width:0;} .dbx-head .dbx-ctl .dp-btn{width:100%; white-space:nowrap !important; overflow:hidden; text-overflow:ellipsis; text-align:left; padding:2px 16px 2px 6px !important; font-size:12px !important;}
  .dbx-head .dbx-ctl{flex-wrap:nowrap; gap:5px; min-width:0;} .dbx-head .dbx-ctl > *{min-width:0; flex:0 1 auto; max-width:112px; font-size:12px !important;} .dbx-head .dbx-ctl > input[type=date]{max-width:118px;} .dbx-head .dbx-ctl > .dim{flex:none;} .dbx-head .dbx-ctl .month-select, .dbx-head .dbx-ctl select{padding:2px 4px !important;}   /* all the filters on the title line */
  .al-note{background:#fdf0d3; color:#8a5a00; border:1px solid #e8cf8f; border-radius:6px; padding:6px 10px; font-size:12.5px;}
  .ff-flow{display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); grid-auto-rows:minmax(0,1fr); gap:6px; flex:1 1 auto; min-height:0; overflow:hidden;} .ff-flow > .al-note{grid-column:1 / -1; grid-row:auto; align-self:start; height:auto;}   /* the tables are equal tiles, two across */
  @media (max-width:1100px){ .ff-flow{grid-template-columns:minmax(0,1fr); overflow:auto; grid-auto-rows:minmax(260px,1fr);} }
  .al-tw{overflow:auto; border:1px solid var(--line,#e1e6ef); background:#fff;} .al-tw table{border-collapse:collapse; width:100%; font-size:12.5px;} .al-tw td, .al-tw th{padding:4px 8px; text-align:left; border-bottom:1px solid #eceff4; white-space:nowrap;} .al-tw th{position:sticky; top:0; z-index:3; background:#f7f5ee; font-size:10.5px; text-transform:uppercase; letter-spacing:.04em; color:#5b6472; cursor:pointer;} .al-tw .n{text-align:right;}
  .ff-sec{background:var(--panel,#fff); border:1px solid var(--line,#e1e6ef); border-radius:10px; padding:6px 12px 8px; box-sizing:border-box; display:flex; flex-direction:column; margin:0 !important;}
  .ff-bar{display:flex; align-items:center; gap:8px; font:700 13px/20px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; color:var(--navy,#0e1a2e); margin:0 0 4px; min-height:20px; user-select:none;}
  .fs-xb{margin-left:auto; font:inherit; font-size:11px; font-weight:600; padding:1px 8px; border:1px solid var(--line,#e1e6ef); border-radius:6px; background:var(--panel,#fff); color:var(--accent,#2b5d8a); cursor:pointer;} .fs-xb:hover{background:#eef4fc;}
  .ff-sec{min-height:0; overflow:hidden;} .ff-sec > .al-tw{flex:1 1 0; min-height:0; max-height:none !important;}
  .ff-flow.ff-focus > .ff-sec:not(.ff-xl), .ff-flow.ff-focus > .al-note{display:none !important;} .ff-flow.ff-focus{grid-template-columns:minmax(0,1fr); grid-template-rows:minmax(0,1fr); grid-auto-rows:0;} .ff-flow.ff-focus > .ff-xl{grid-column:1; grid-row:1;}
  #ffTbl td, #ffTbl th{padding:4px 6px !important;} #ffTbl td{max-width:190px; overflow:hidden; text-overflow:ellipsis;}   /* shorter headings and tighter cells so the table fits without sideways scrolling
  */
  .ff-no{color:#b23a2e; font-weight:700;} .ff-ok{color:#2c6e46;} .ff-unk{color:#7a8594;}
</style>
<div class="ff-flow" id="ffFlow">
<?php if ($err !== ''): ?><div class="al-note">Could not load fill-ups: <?= h($err) ?></div><?php endif; ?>
<?php if ($supErr !== '' && $err === ''): ?><div class="al-note">The supplier (PetroPass / Stinson) columns could not be read, so those matches are not shown: <?= h($supErr) ?></div><?php endif; ?>
<?php if ($stale && (int)$stale['IsStale']): ?><div class="al-note">The PeopleNet loader has not succeeded for <?= (int)$stale['MinutesSinceSuccess'] ?> minutes, so the newest fill-ups may be missing.</div><?php endif; ?>
<div class="ff-sec" id="ffSec"><div class="ff-bar" id="ffBar" title="">Fill-ups (<?= number_format(count($rows)) ?>)</div>
<div class="al-tw" id="ffWrap"><table id="ffTbl"><thead><tr><th>Filled</th><th>Unit</th><th>Driver</th><th class="n">Before %</th><th class="n">After %</th><th class="n">Rise</th><th class="n" title="Estimated litres: the rise in tank level worked out in litres">Est. L</th><th class="n" title="The truck's Usable Tank (L) from Lists > Vehicle Assets: what a fill from empty to full really takes. Est. litres uses this when it is entered.">Tank (L)</th><th class="n" title="Litres actually bought (yard pump, else card, else supplier) divided by the Rise: the tank size this fill-up implies. Shown for rises of 20 points or more. Amber when it is more than 15% away from the truck's Usable Tank (L).">Implied (L)</th><th>Matched to</th><th class="n" title="Card litres">Card L</th><th class="n" title="Card cost">Card $</th><th title="Card location">Card place</th><th title="Card number">Card #</th><th>Card date</th><th class="n" title="Yard litres">Yard L</th><th title="Yard pump time">Yard time</th><?php if ($hasSup): ?><th class="n" title="Supplier litres">Supp. L</th><th title="Supplier time">Supp. time</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($rows as $r): $imp = $r['Imp']; $impOff = $r['ImpOff'];
    $cls = $r['St'] === 'no' ? 'ff-no' : ($r['St'] === 'ok' ? 'ff-ok' : 'ff-unk'); $hasCard = (int)$r['CardPurchases'] > 0 && (int)$r['CardMatched'] === 1; $hasYd = $hasYard && (int)($r['YardMatched'] ?? 0) === 1; $hasSp = $hasSup && (int)($r['SupplierMatched'] ?? 0) === 1;
    $lab = $r['St'] === 'no' ? 'No card purchase' : ($r['St'] === 'ok' ? trim(($hasCard ? ((int)$r['CardPurchases'] > 1 ? (int)$r['CardPurchases'] . ' purchases' : 'Card') : '') . ($hasCard && $hasYd ? ' + ' : '') . ($hasYd ? 'Yard pump' : '') . (($hasCard || $hasYd) && $hasSp ? ' + ' : '') . ($hasSp ? (trim((string)($r['SupplierSources'] ?? '')) ?: 'Supplier') : '')) ?: 'Matched' : 'Card file not loaded'); ?>
<tr><td data-v="<?= h($r['T']) ?>"><?= h(date('M j, g:i A', strtotime($r['T']))) ?></td><td><?= h($r['VehicleNumber']) ?></td><td><?= h($r['Drv']) ?></td><td class="n"><?= (int)$r['WasLow'] === 1 ? '<span class="ff-no" title="Started at 25% or less">' . h(number_format((float)$r['LevelBeforePct'], 0)) . '</span>' : h(number_format((float)$r['LevelBeforePct'], 0)) ?></td><td class="n"><?= h(number_format((float)$r['LevelAfterPct'], 0)) ?></td><td class="n"<?= $hasTS && trim((string)($r['LevelSource'] ?? '')) !== '' ? ' title="Level from: ' . h(trim((string)$r['LevelSource'])) . '"' : '' ?>><?= h(number_format((float)$r['RisePct'], 0)) ?></td><td class="n"<?= $r['EstLitres'] === null ? '' : ' title="' . h($r['EstTip']) . '"' ?>><?= $r['EstLitres'] !== null ? ($r['EstOwn'] ? '' : '<span style="color:#8a94a3">~</span>') . h(number_format((float)$r['EstLitres'], 0)) : '' ?></td><td class="n"><?= $r['TankL'] ? h(number_format((float)$r['TankL'], 0)) : '' ?></td><td class="n"<?= $impOff ? ' style="color:#b8651b;font-weight:600" title="More than 15% away from this truck\'s Fuel Tank of ' . (int)$r['TankL'] . ' L"' : '' ?>><?= $imp !== null ? h(number_format($imp, 0)) : '' ?></td><td class="<?= $cls ?>"><?= h($lab) ?></td><td class="n"><?= $r['CardLitres'] !== null && $hasCard ? h(number_format((float)$r['CardLitres'], 0)) : '' ?></td><td class="n"><?= $r['CardCost'] !== null && $hasCard ? h('$' . number_format((float)$r['CardCost'], 2)) : ($hasYDet && $hasYd && $r['YardCost'] !== null ? h('$' . number_format((float)$r['YardCost'], 2)) : ($hasDet && $hasSp && $r['SupplierCost'] !== null ? h('$' . number_format((float)$r['SupplierCost'], 2)) : '')) ?></td><td><?= $hasCard ? h($r['CardLocation']) : ($hasYDet && $hasYd ? h(ucfirst(strtolower(trim((string)$r['YardSite']))) . ' yard') : ($hasDet && $hasSp ? h(trim((string)$r['SupplierLocation'])) : '')) ?></td><td><?= $hasCard ? '' : ($hasYDet && $hasYd ? h(trim((string)$r['YardCard'])) : ($hasDet && $hasSp ? h(trim((string)$r['SupplierCard'])) : '')) ?></td><td><?= $hasCard ? h($r['CardDay']) : ($hasYDet && $hasYd ? h($r['YardDay']) : ($hasDet && $hasSp ? h($r['SupplierDay']) : '')) ?></td><td class="n"><?= $hasYd && $r['YardLitres'] !== null ? h(number_format((float)$r['YardLitres'], 0)) : '' ?></td><td><?= $hasYd && !empty($r['YardTime']) ? h(date('g:i A', strtotime($r['YardTime']))) : '' ?></td><?php if ($hasSup): ?><td class="n"><?= $hasSp && $r['SupplierLitres'] !== null ? h(number_format((float)$r['SupplierLitres'], 0)) : '' ?></td><td><?= $hasSp && !empty($r['SupplierTime']) ? h(date('g:i A', strtotime($r['SupplierTime']))) : '' ?></td><?php endif; ?></tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="<?= $hasSup ? 19 : 17 ?>" style="color:#5b6472">No fill-ups in this range<?= $err === '' && $minRise > 10 ? ' at a rise of ' . $minRise . ' points or more. Try a smaller rise.' : '.' ?></td></tr><?php endif; ?>
</tbody></table></div></div>
<?php if ($cal): $calCols = array_keys($cal[0]);
    $calHead = ['vehiclenumber' => ['Unit', 0], 'fills' => ['Fills', 1], 'litresperpoint' => ['L / point', 1], 'minlitresperpoint' => ['Min L / pt', 1], 'maxlitresperpoint' => ['Max L / pt', 1], 'impliedtankl' => ['Implied tank (L)', 1], 'tankl' => ['Entered tank (L)', 1], 'diffpct' => ['Diff %', 1], 'firstfill' => ['First fill', 0], 'lastfill' => ['Last fill', 0], 'refreshedat' => ['Refreshed', 0]]; ?>
<div class="ff-sec" id="calSec"><div class="ff-bar" id="calBar" title="Each truck's own measured litres per point of gauge rise (from its purchase-matched fills) against the tank size entered on Vehicle Assets. A large Diff % means that truck's gauge does not match its tank (only Tank 1 is read).">Gauge calibration (<?= count($cal) ?> trucks, all dates)</div>
<div class="al-tw" id="calWrap"><table id="calTbl"><thead><tr><?php foreach ($calCols as $cc): $ch = $calHead[strtolower($cc)] ?? [$cc, 0]; ?><th<?= $ch[1] ? ' class="n"' : '' ?>><?= h($ch[0]) ?></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($cal as $cr): ?><tr><?php foreach ($calCols as $cc): $cv = $cr[$cc]; $lc = strtolower($cc); $ch = $calHead[$lc] ?? [$cc, is_numeric($cv) ? 1 : 0];
    if ($cv === null || $cv === '') { $txt = ''; } elseif ($lc === 'diffpct') { $txt = ((float)$cv > 0 ? '+' : '') . number_format((float)$cv, 1); } elseif ($lc === 'litresperpoint' || $lc === 'minlitresperpoint' || $lc === 'maxlitresperpoint') { $txt = number_format((float)$cv, 2); }
    elseif (in_array($lc, ['firstfill', 'lastfill'], true)) { $txt = date('D, M j', strtotime((string)$cv)); } elseif ($lc === 'refreshedat') { $txt = date('D, M j, g:i A', strtotime((string)$cv)); }
    elseif ($ch[1]) { $txt = number_format((float)$cv, 0); } else { $txt = (string)$cv; } ?>
<td<?= $ch[1] ? ' class="n"' : '' ?> data-v="<?= h((string)$cv) ?>"<?= $lc === 'diffpct' && $cv !== null && abs((float)$cv) > 15 ? ' style="color:#b8651b;font-weight:600"' : '' ?>><?= h($txt) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
</tbody></table></div></div>
<?php else: ?>
<div class="ff-sec" id="calSec"><div class="ff-bar" id="calBar">Gauge calibration, all dates</div>
<div class="al-tw" id="calWrap"><div style="padding:10px 12px;color:#5b6472">No data</div></div></div>
<?php endif; ?>
<?php if ($sus): ?>
<div class="ff-sec" id="susSec"><div class="ff-bar" id="susBar" title="Trucks whose fuel level looks broken over the last 14 days: no level reported, or a level that never moves while the truck burns fuel. Every truck fills at the end of its shift, so a level of 100 at the daily snapshot is normal and is not flagged unless no fill-up was seen.">Suspect fuel sensors (<?= count($sus) ?> trucks, last 14 days)</div>
<div class="al-tw" id="susWrap"><table id="susTbl"><thead><tr><th>Unit</th><th>Problem</th><th class="n">Level low</th><th class="n">Level high</th><th class="n">Fill-ups seen</th><th class="n">Fuel burned (L, rough)</th><th class="n">Periods</th></tr></thead><tbody>
<?php foreach ($sus as $sr): ?><tr><td><?= h($sr['V']) ?></td><td><?= h($sr['Why']) ?></td><td class="n" data-v="<?= h((string)$sr['MinPct']) ?>"><?= $sr['MinPct'] === null ? '' : h(number_format((float)$sr['MinPct'], 0)) ?></td><td class="n" data-v="<?= h((string)$sr['MaxPct']) ?>"><?= $sr['MaxPct'] === null ? '' : h(number_format((float)$sr['MaxPct'], 0)) ?></td><td class="n" data-v="<?= (int)$sr['Fills'] ?>"><?= (int)$sr['Fills'] ?></td><td class="n" data-v="<?= (int)$sr['Burned'] ?>"><?= h(number_format((int)$sr['Burned'])) ?></td><td class="n" data-v="<?= (int)$sr['Periods'] ?>"><?= (int)$sr['Periods'] ?></td></tr><?php endforeach; ?>
</tbody></table></div></div>
<?php else: ?>
<div class="ff-sec" id="susSec"><div class="ff-bar" id="susBar">Suspect fuel sensors, last 14 days</div>
<div class="al-tw" id="susWrap"><div style="padding:10px 12px;color:#5b6472">No data</div></div></div>
<?php endif; ?>
<?php if ($chk): $fnum = function ($v, $d = 0) { return $v === null ? '' : number_format((float)$v, $d); };
    $fdif = function ($v) { if ($v === null) return '<td class="n" data-v="-999999"></td>'; $st = abs($v) > 15 ? ' style="color:#b8651b;font-weight:600"' : ''; return '<td class="n" data-v="' . round($v, 1) . '"' . $st . '>' . ($v > 0 ? '+' : '') . number_format($v, 1) . '</td>'; }; ?>
<div class="ff-sec" id="chkSec"><div class="ff-bar" id="chkBar" title="Last 14 days, whole days only. Engine = fuel the truck's engine reports burning. Pump = litres bought for the fill-ups seen (yard pump, card or supplier). Gauge = the litres this page estimates from the tank level for the same fill-ups. Each Diff % is against the engine; more than 15% is amber. Only fill-ups with a known purchase are counted on the Pump and Gauge sides. Trucks with no engine fuel cannot be checked. Worst first.">Fuel check, last 14 days (<?= count($chk) ?> trucks)</div>
<div class="al-tw" id="chkWrap"><table id="chkTbl"><thead><tr><th>Unit</th><th class="n">Days</th><th class="n">Km</th><th class="n">Engine (L)</th><th class="n">Engine L/100 km</th><th class="n">Fill-ups</th><th class="n">Not matched</th><th class="n">Pump (L)</th><th class="n">Gauge (L)</th><th class="n">Pump vs engine %</th><th class="n">Gauge vs engine %</th></tr></thead><tbody>
<?php foreach ($chk as $cr): $noEng = (float)$cr['Engine'] <= 300; ?><tr><td><?= h($cr['V']) ?><?= $noEng ? ' <span style="color:#5b6472">(no engine fuel)</span>' : '' ?></td>
<td class="n" data-v="<?= (int)$cr['Days'] ?>"><?= (int)$cr['Days'] ?></td><td class="n" data-v="<?= (int)$cr['Km'] ?>"><?= $fnum($cr['Km']) ?></td><td class="n" data-v="<?= (int)$cr['Engine'] ?>"><?= $fnum($cr['Engine']) ?></td><td class="n" data-v="<?= $cr['EngL100'] === null ? '' : round($cr['EngL100'], 1) ?>"><?= $fnum($cr['EngL100'], 1) ?></td>
<td class="n" data-v="<?= (int)$cr['Fills'] ?>"><?= (int)$cr['Fills'] ?></td><td class="n" data-v="<?= (int)$cr['Unmatched'] ?>"><?= (int)$cr['Unmatched'] ?></td><td class="n" data-v="<?= (int)$cr['Pump'] ?>"><?= $fnum($cr['Pump']) ?></td><td class="n" data-v="<?= (int)$cr['Gauge'] ?>"><?= $fnum($cr['Gauge']) ?></td><?= $fdif($cr['PumpDiff']) ?><?= $fdif($cr['GaugeDiff']) ?></tr><?php endforeach; ?>
</tbody></table></div></div>
<?php else: ?>
<div class="ff-sec" id="chkSec"><div class="ff-bar" id="chkBar">Fuel check, last 14 days</div>
<div class="al-tw" id="chkWrap"><div style="padding:10px 12px;color:#5b6472">No data</div></div></div>
<?php endif; ?>
<?php if ($total > $LIMIT): ?><div class="al-note" style="margin-top:8px">Showing the newest <?= $LIMIT ?> of <?= number_format($total) ?>. Narrow the dates or pick a unit.</div><?php endif; ?>
</div>
<?php fuel_shell_end(); ?>
<script>
(function () {
  "use strict";
  var wrap = document.getElementById('ffWrap'), tb = document.querySelector('#ffTbl tbody');
  var s1 = document.getElementById('ffSec');
  var subs = ['cal', 'sus', 'chk'].map(function (k) { var sec = document.getElementById(k + 'Sec'); return sec ? { key: k, sec: sec, wrap: document.getElementById(k + 'Wrap'), bar: document.getElementById(k + 'Bar') } : null; }).filter(Boolean);
  function fit() { }
  var flow = document.getElementById('ffFlow'), secs = [s1].concat(subs.map(function (x) { return x.sec; }));
  secs.forEach(function (sec) {   // each table is its own tile with an Expand button (as on Yard Tanks): it fills the page, the others hide
    var bar = sec.querySelector('.ff-bar'), bt = document.createElement('button'); bt.type = 'button'; bt.className = 'fs-xb'; bt.textContent = 'Expand'; bt.title = 'Show this block at full size';
    bt.addEventListener('click', function () { var on = !sec.classList.contains('ff-xl');
      secs.forEach(function (o) { o.classList.remove('ff-xl'); o.querySelector('.fs-xb').textContent = 'Expand'; o.classList.remove('shut'); });
      if (on) { sec.classList.add('ff-xl'); bt.textContent = 'Collapse'; } flow.classList.toggle('ff-focus', on); try { sessionStorage.setItem('ffXl', on ? sec.id : ''); } catch (e) { } });
    bar.appendChild(bt); });
  try { var xs = sessionStorage.getItem('ffXl'); if (xs) { var xe = document.getElementById(xs); if (xe && xe.querySelector('.fs-xb')) xe.querySelector('.fs-xb').click(); } } catch (e) { }   // a filter change reloads the page: keep the expanded tile expanded
  var fq = document.getElementById('fQ');   // Search box: rows whose text contains every word typed
  if (fq) { fq.addEventListener('input', function () { var ws = fq.value.trim().toLowerCase().split(/\s+/).filter(Boolean); Array.prototype.forEach.call(tb.rows, function (r) { var s = r.textContent.toLowerCase(); r.style.display = ws.every(function (w) { return s.indexOf(w) >= 0; }) ? '' : 'none'; }); }); fq.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); }); }
  Array.prototype.forEach.call(document.querySelectorAll('#ffTbl thead th'), function (h, c) { h.addEventListener('click', function () {   // click a heading to sort
    var dir = h.dataset.d === 'a' ? -1 : 1; h.dataset.d = dir === 1 ? 'a' : 'd';
    Array.prototype.slice.call(tb.rows).filter(function (r) { return r.cells.length > c; }).sort(function (a, b) { var x = a.cells[c].dataset.v || a.cells[c].textContent.trim(), y = b.cells[c].dataset.v || b.cells[c].textContent.trim(); return dir * String(x).localeCompare(String(y), undefined, { numeric: true }); }).forEach(function (r) { tb.appendChild(r); });
  }); });
  ['calTbl', 'susTbl', 'chkTbl'].forEach(function (id) { var ct = document.getElementById(id); if (!ct) return; Array.prototype.forEach.call(ct.querySelectorAll('thead th'), function (h, c) { h.addEventListener('click', function () {   // sort these tables by a heading
    var dir = h.dataset.d === 'a' ? -1 : 1; h.dataset.d = dir === 1 ? 'a' : 'd'; var body = ct.tBodies[0];
    Array.prototype.slice.call(body.rows).sort(function (a, b) { var x = a.cells[c].dataset.v || a.cells[c].textContent.trim(), y = b.cells[c].dataset.v || b.cells[c].textContent.trim(), nx = parseFloat(x), ny = parseFloat(y); return dir * ((isNaN(nx) || isNaN(ny)) ? String(x).localeCompare(String(y)) : nx - ny); }).forEach(function (row) { body.appendChild(row); });
  }); }); });
  fit();
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
