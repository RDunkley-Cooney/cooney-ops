<?php
/**
 * Fuel > Yard Fuel Check: compares the yard pump system (hourly import, Task 31) with the monthly fuel-card file for yard fuel and DEF.
 * Top: one row per month and product (dbo.vFuelYardMonthCheck). Click a month for its fills (dbo.vFuelYardMatchDetail), by default everything that is not a plain Match.
 * Header shows which source the reports use right now (dbo.FuelYardSetting.UseCardData, changed in SQL only). Read only.
 */
$pageTitle = 'Yard Fuel Check';
require __DIR__ . '/../../includes/functions.php';
require_page_access('fuel-yard-check');
require_once __DIR__ . '/../../includes/ui.php';
$monthSel = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['m'] ?? '')) ? $_GET['m'] : '';
$prodSel = in_array($_GET['p'] ?? '', ['Diesel', 'DEF'], true) ? $_GET['p'] : '';
$statuses = ['Match', 'Close', 'Qty differs', 'No card row', 'No pump row', 'Card not in yet'];
$stSel = (string)($_GET['s'] ?? ''); if ($stSel !== 'all' && $stSel !== 'conf' && $stSel !== 'removed' && $stSel !== 'pooled' && strncmp($stSel, 'pool:', 5) !== 0 && !in_array($stSel, $statuses, true)) $stSel = '';
   // '' = everything but Match
$grpSel = in_array($_GET['g'] ?? '', ['diff', 'qty', 'nocard', 'nopump', 'unexpl'], true) ? $_GET['g'] : '';   // stat tile that is switched on
$grpStatus = ['qty' => 'Qty differs', 'nocard' => 'No card row', 'nopump' => 'No pump row'];   // what each tile shows in a month's detail
$acctSel = trim((string)($_GET['a'] ?? '')); if (strlen($acctSel) > 40) $acctSel = substr($acctSel, 0, 40);   // pump account (vFuelYardTrans.Account); blank = all
$isDate = function ($s) { return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4)); };
$today = date('Y-m-d');
$presets = ['custom' => 'Custom Range', 'today' => 'Today', 'yesterday' => 'Yesterday', 'last7' => 'Last 7 Days', 'last30' => 'Last 30 Days', 'thisweek' => 'This Week', 'thismonth' => 'This Month', 'thisyear' => 'This Year', 'lastyear' => 'Last Year'];
$rng = isset($presets[$_GET['r'] ?? '']) ? $_GET['r'] : ($isDate($_GET['from'] ?? '') ? 'custom' : 'thisyear');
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
// When the dates cover a single month, show that month's fills without needing a click on its row
if ($monthSel !== '' && (substr($monthSel, 0, 7) < substr($from, 0, 7) || substr($monthSel, 0, 7) > substr($to, 0, 7))) $monthSel = '';   // a month picked earlier that the new dates no longer cover
$autoMonth = false; if ($monthSel === '' && substr($from, 0, 7) === substr($to, 0, 7)) { $monthSel = substr($from, 0, 7) . '-01'; $autoMonth = true; }
// The SQL driver returns datetimes as 'Nov  1 2026 12:00:00:000AM', which strtotime cannot read; drop the ':000' before AM/PM first.
function yc_ts($v) { $v = preg_replace('/:\d{3}(?=\s*[AP]M)/i', '', trim((string)$v)); return $v === '' ? false : strtotime($v); }
$confMap = []; $rsMap = []; $accounts = []; $LIMIT = 3000; $err = ''; $sum = []; $det = []; $years = []; $setting = null; $total = 0;
$val = function ($r, $names) { foreach ((array)$names as $n) foreach ($r as $k => $v) if (strcasecmp($k, $n) === 0) return $v; return null; };
$fmtN = function ($v, $d = 0) { return $v === null || $v === '' ? '' : number_format((float)$v, $d); };
$mv = function ($r) use ($val) { $v = $val($r, ['MonthStart', 'Month', 'MonthDate']); return $v !== null ? $v : reset($r); };   // the month column; falls back to the first column
$ymd = function ($v) {   // Y-m-d from whatever the driver returns ('Nov  1 2026 12:00:00:000AM', '2026-11-01 ...')
    $v = trim((string)$v);
    if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $v, $m)) return $m[1];
    if (preg_match('/^([A-Za-z]{3})[A-Za-z]*\.?\s+(\d{1,2}),?\s+(\d{4})/', $v, $m) && ($t = strtotime($m[2] . ' ' . $m[1] . ' ' . $m[3]))) return date('Y-m-d', $t);
    $t = yc_ts($v); return $t ? date('Y-m-d', $t) : '';
};
$mon = function ($v) use ($ymd) { $t = strtotime($ymd($v)); return $t ? date('M Y', $t) : (string)$v; };
$T0 = microtime(true); $TM = [];
try {
    $pdo = get_pdo();
    try { $setting = $pdo->query("SELECT TOP 1 * FROM dbo.FuelYardSetting")->fetch(PDO::FETCH_ASSOC) ?: null; } catch (Throwable $e0) { }
    $acctView = true;   // dbo.vFuelYardMonthCheckAccount: month, product and account, with the card side too (only read when an account is picked)
    try {   // the account list comes from the small account table, not from grouping the big view on every load
        foreach ($pdo->query("SELECT LTRIM(RTRIM(Account)) AS A FROM dbo.FuelYardAccount WHERE ISNULL(LTRIM(RTRIM(Account)), '') <> '' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN) as $a) $accounts[(string)$a] = (string)$a;
        $accounts['(card only)'] = '(card only)';
    } catch (Throwable $e1) {
        try { foreach ($pdo->query("SELECT LTRIM(RTRIM(Account)) AS A FROM " . fuel_pump_src() . " WHERE ISNULL(LTRIM(RTRIM(Account)), '') <> '' GROUP BY LTRIM(RTRIM(Account)) ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN) as $a) $accounts[(string)$a] = (string)$a; } catch (Throwable $e1b) { }
    }
    $TM['setting+accounts'] = round((microtime(true) - $T0) * 1000); $T1 = microtime(true);
    if ($acctSel !== '' && $acctView) {
        try { $q = $pdo->prepare("SELECT * FROM dbo.vFuelYardMonthCheckAccount WHERE Account = :a ORDER BY 1 DESC"); $q->execute([':a' => $acctSel]); $sum = $q->fetchAll(PDO::FETCH_ASSOC); }
        catch (Throwable $e1c) { $acctView = false; }
    }
    if ($acctSel !== '' && !$acctView) {
        $q = $pdo->prepare("SELECT DATEFROMPARTS(YEAR(TransDate), MONTH(TransDate), 1) AS MonthStart, ProductType, COUNT(*) AS PumpRows, SUM(Litres) AS PumpLitres FROM " . fuel_pump_src() . " WHERE LTRIM(RTRIM(Account)) = :a GROUP BY DATEFROMPARTS(YEAR(TransDate), MONTH(TransDate), 1), ProductType ORDER BY 1 DESC, 2");
        $q->execute([':a' => $acctSel]); $sum = $q->fetchAll(PDO::FETCH_ASSOC);
    } elseif ($acctSel === '') {   // the month totals only change when the hourly pump import runs, so keep them for 5 minutes
        $cf = sys_get_temp_dir() . '/intranet_yardcheck_months.json';
        if (is_file($cf) && filemtime($cf) > time() - 300 && ($cj = json_decode((string)file_get_contents($cf), true)) && is_array($cj)) { $sum = $cj; $TM['month cache'] = 1; }
        else { $sum = $pdo->query("SELECT * FROM dbo.vFuelYardMonthCheck ORDER BY 1 DESC")->fetchAll(PDO::FETCH_ASSOC); @file_put_contents($cf, json_encode($sum), LOCK_EX); }
    }
    $TM['month table'] = round((microtime(true) - $T1) * 1000); $T2 = microtime(true);
    if ($monthSel !== '') {
        try {   // the detail view carries Account / AccountDesc
            $q = $pdo->prepare("SELECT TOP $LIMIT * FROM dbo.vFuelYardMatchDetail WHERE MonthStart = :m" . ($acctSel !== '' ? " AND LTRIM(RTRIM(Account)) = :a" : ''));
            $q->execute([':m' => $monthSel] + ($acctSel !== '' ? [':a' => $acctSel] : [])); $det = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e2) {   // older view without Account: add it from the pump transactions
            try {
                $q = $pdo->prepare("SELECT TOP $LIMIT d.*, LTRIM(RTRIM(t.Account)) AS Account FROM dbo.vFuelYardMatchDetail d LEFT JOIN dbo.vFuelYardTrans t ON t.FuelYardTransID = d.FuelYardTransID WHERE d.MonthStart = :m" . ($acctSel !== '' ? " AND LTRIM(RTRIM(t.Account)) = :a" : ''));
                $q->execute([':m' => $monthSel] + ($acctSel !== '' ? [':a' => $acctSel] : [])); $det = $q->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e3) {
                $q = $pdo->prepare("SELECT TOP $LIMIT * FROM dbo.vFuelYardMatchDetail WHERE MonthStart = :m");
                $q->execute([':m' => $monthSel]); $det = $q->fetchAll(PDO::FETCH_ASSOC);
            }
        }
        $total = count($det); $TM['detail'] = round((microtime(true) - $T2) * 1000);
        try { foreach ($pdo->query("SELECT FuelYardTransID, FuelDetailID, ConfirmedBy, ConfirmedAt, Kind FROM dbo.FuelYardConfirm")->fetchAll(PDO::FETCH_ASSOC) as $r) $confMap[(int)$r['FuelYardTransID'] . '|' . (int)$r['FuelDetailID']] = $r; } catch (Throwable $e4) { }   // sql/197 not run yet: nothing confirmed
        try { foreach ($pdo->query("SELECT FuelYardTransID, OrigUnit, ActualUnit, Note, ChangedBy FROM dbo.FuelYardFillUnit")->fetchAll(PDO::FETCH_ASSOC) as $r) $rsMap[(int)$r['FuelYardTransID']] = $r; } catch (Throwable $e5) { }   // sql/249 not run yet: nothing reassigned
        foreach ($det as $k => $r) $det[$k]['_conf'] = $confMap[(int)($r['FuelYardTransID'] ?? 0) . '|' . (int)($r['FuelDetailID'] ?? 0)] ?? null;
    }
} catch (Throwable $e) { $err = safe_err($e); }
// Fills marked "confirmed correct" come off the Qty differs / No card row / No pump row counts (the views themselves know nothing of confirmations).
try {
    $pdoC = get_pdo();
    if ((int)$pdoC->query("SELECT COUNT(*) FROM dbo.FuelYardConfirm")->fetchColumn() > 0) {
        $cn = [];
        foreach ($pdoC->query("SELECT d.MonthStart, d.ProductType, ISNULL(d.Account, '(card only)') AS Account, d.MatchStatus, COUNT(*) AS N
            FROM dbo.FuelYardConfirm c JOIN dbo.vFuelYardMatchDetail d ON ISNULL(d.FuelYardTransID, 0) = c.FuelYardTransID AND ISNULL(d.FuelDetailID, 0) = c.FuelDetailID
            WHERE d.MatchStatus IN ('Qty differs', 'No card row', 'No pump row') GROUP BY d.MonthStart, d.ProductType, ISNULL(d.Account, '(card only)'), d.MatchStatus")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $key = $ymd($r['MonthStart']) . '|' . $r['ProductType'] . '|' . ($acctSel !== '' ? trim((string)$r['Account']) : '');
            if ($acctSel !== '' && trim((string)$r['Account']) !== $acctSel) continue;
            $cn[$key][$r['MatchStatus']] = ($cn[$key][$r['MatchStatus']] ?? 0) + (int)$r['N'];
        }
        $colOf = ['Qty differs' => 'QtyDiffers', 'No card row' => 'NoCardRow', 'No pump row' => 'NoPumpRow'];
        // Removed fills (duplicates etc.) leave the check altogether: their rows and litres come off the pump / card totals too
        $rmv = [];
        try { foreach ($pdoC->query("SELECT d.MonthStart, d.ProductType, ISNULL(d.Account, '(card only)') AS Account, SUM(CASE WHEN d.FuelYardTransID IS NOT NULL THEN 1 ELSE 0 END) AS PR, SUM(ISNULL(d.PumpLitres, 0)) AS PL, SUM(CASE WHEN d.FuelDetailID IS NOT NULL THEN 1 ELSE 0 END) AS CR, SUM(ISNULL(d.CardLitres, 0)) AS CL
            FROM dbo.FuelYardConfirm c JOIN dbo.vFuelYardMatchDetail d ON ISNULL(d.FuelYardTransID, 0) = c.FuelYardTransID AND ISNULL(d.FuelDetailID, 0) = c.FuelDetailID
            WHERE c.Kind = 'Removed' GROUP BY d.MonthStart, d.ProductType, ISNULL(d.Account, '(card only)')")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($acctSel !== '' && trim((string)$r['Account']) !== $acctSel) continue;
            $key = $ymd($r['MonthStart']) . '|' . $r['ProductType'] . '|' . ($acctSel !== '' ? trim((string)$r['Account']) : '');
            foreach (['PR', 'PL', 'CR', 'CL'] as $f) $rmv[$key][$f] = ($rmv[$key][$f] ?? 0) + (float)$r[$f];
        } } catch (Throwable $eR) { }
        foreach ($sum as $i => $r) {
            $key = $ymd($mv($r)) . '|' . $val($r, ['ProductType', 'Product']) . '|' . ($acctSel !== '' ? $acctSel : '');
            if (empty($rmv[$key])) continue;
            foreach ($r as $k => $v) {
                if (strcasecmp($k, 'PumpRows') === 0) $sum[$i][$k] = max(0, (int)$v - (int)$rmv[$key]['PR']);
                elseif (strcasecmp($k, 'PumpLitres') === 0) $sum[$i][$k] = max(0, (float)$v - $rmv[$key]['PL']);
                elseif (strcasecmp($k, 'CardRows') === 0) $sum[$i][$k] = max(0, (int)$v - (int)$rmv[$key]['CR']);
                elseif (strcasecmp($k, 'CardLitres') === 0) $sum[$i][$k] = max(0, (float)$v - $rmv[$key]['CL']);
            }
        }
        foreach ($sum as $i => $r) {
            $key = $ymd($mv($r)) . '|' . $val($r, ['ProductType', 'Product']) . '|' . ($acctSel !== '' ? $acctSel : '');
            foreach ($cn[$key] ?? [] as $stt => $n) foreach ($r as $k => $v) if (strcasecmp($k, $colOf[$stt]) === 0) $sum[$i][$k] = max(0, (int)$v - $n);
        }
    }
} catch (Throwable $eC) { }

// POOLS: a pump fill with no card row is allocated to a pool instead of staying a problem. Account other than CBS: a pool per account. CBS: units on the asset list stay as they are (a real gap);
// any other unit goes to "CBS Misc". Pooled fills come off the No card row counts and have their own totals below, so every litre out of the ground is accounted for.
$assetSet = []; try { foreach (get_pdo()->query("SELECT Number FROM dbo.VehicleAssetInfo")->fetchAll(PDO::FETCH_COLUMN) as $n0) $assetSet[strtoupper(trim((string)$n0))] = 1; } catch (Throwable $eAs) { }
$poolOf = function ($acct, $veh) use ($assetSet) {
    $a = trim((string)$acct); if ($a === '' || strcasecmp($a, '(card only)') === 0) return '';
    if (strcasecmp($a, 'CBS') !== 0) return $a;
    return isset($assetSet[strtoupper(trim((string)$veh))]) ? '' : 'CBS Misc';
};
$poolCnt = []; $poolLit = []; $poolAll = [];
try {
    $pc = sys_get_temp_dir() . '/intranet_yardcheck_pool3.json'; $pr0 = null;
    if (is_file($pc) && filemtime($pc) > time() - 300 && ($pj = json_decode((string)file_get_contents($pc), true)) && is_array($pj)) $pr0 = $pj;
    if ($pr0 === null) {
        $base = "SELECT d.MonthStart, d.ProductType, ISNULL(LTRIM(RTRIM(d.Account)), '') AS Account, UPPER(LTRIM(RTRIM(d.VehicleNumber))) AS V, COUNT(*) AS NA, [[N]] AS N, SUM(d.PumpLitres) AS L FROM dbo.vFuelYardMatchDetail d [[JOIN]] WHERE d.MatchStatus = 'No card row'[[W]]";
        $grp = " GROUP BY d.MonthStart, d.ProductType, ISNULL(LTRIM(RTRIM(d.Account)), ''), UPPER(LTRIM(RTRIM(d.VehicleNumber)))";
        // N = fills not yet confirmed (what comes off the No card row count); NA and L = every fill, confirmed or not, so a confirmed fill is still pooled in the litres
        try { $pr0 = get_pdo()->query(str_replace(['[[N]]', '[[JOIN]]', '[[W]]'], ['SUM(CASE WHEN c.ConfirmID IS NULL THEN 1 ELSE 0 END)', 'LEFT JOIN dbo.FuelYardConfirm c ON c.FuelYardTransID = ISNULL(d.FuelYardTransID, 0) AND c.FuelDetailID = ISNULL(d.FuelDetailID, 0)', " AND ISNULL(c.Kind, '') <> 'Removed'"], $base) . $grp)->fetchAll(PDO::FETCH_ASSOC); }
        catch (Throwable $ePc) { $pr0 = get_pdo()->query(str_replace(['[[N]]', '[[JOIN]]', '[[W]]'], ['COUNT(*)', '', ''], $base) . $grp)->fetchAll(PDO::FETCH_ASSOC); }
        @file_put_contents($pc, json_encode($pr0), LOCK_EX);
    }
    foreach ($pr0 as $r) {
        if ($poolOf($r['Account'], $r['V']) === '') continue;
        if ($acctSel !== '' && trim((string)$r['Account']) !== $acctSel) continue;
        $key = $ymd($r['MonthStart']) . '|' . $r['ProductType'] . '|' . ($acctSel !== '' ? $acctSel : '');
        $poolCnt[$key] = ($poolCnt[$key] ?? 0) + (int)$r['N']; $poolAll[$key] = ($poolAll[$key] ?? 0) + (int)($r['NA'] ?? $r['N']); $poolLit[$key] = ($poolLit[$key] ?? 0.0) + (float)($r['L'] ?? 0);
    }
    foreach ($sum as $i => $r) {
        $key = $ymd($mv($r)) . '|' . $val($r, ['ProductType', 'Product']) . '|' . ($acctSel !== '' ? $acctSel : '');
        if (!empty($poolCnt[$key])) foreach ($r as $k => $v) if (strcasecmp($k, 'NoCardRow') === 0) $sum[$i][$k] = max(0, (int)$v - $poolCnt[$key]);
    }
} catch (Throwable $ePool) { $poolCnt = []; }
foreach ($det as $k => $r) if ((string)$val($r, 'MatchStatus') === 'No card row') { $pl = $poolOf($r['Account'] ?? '', $r['VehicleNumber'] ?? ''); if ($pl !== '') $det[$k]['_pool'] = $pl; }
// filters applied in PHP so the page works whatever extra columns the views carry
$sumBase = array_values(array_filter($sum, function ($r) use ($val, $prodSel, $from, $to, $ymd, $mv) {   // the date range and product: what the stat bar adds up
    if ($prodSel !== '' && ($p = $val($r, ['ProductType', 'Product'])) !== null && $p !== $prodSel) return false;
    $ym = substr($ymd($mv($r)), 0, 7); if ($ym !== '' && ($ym < substr($from, 0, 7) || $ym > substr($to, 0, 7))) return false;   // months touched by the date range
    return true;
}));
$cnt = function ($r, $k) use ($val) { return (int)$val($r, $k); };
$sumShown = array_values(array_filter($sumBase, function ($r) use ($ymd, $mv, $monthSel, $grpSel, $cnt) {
    if ($monthSel !== '' && $ymd($mv($r)) !== $ymd($monthSel)) return false;   // a month was clicked: only its rows stay on top
    if ($grpSel === 'qty') return $cnt($r, 'QtyDiffers') > 0;
    if ($grpSel === 'nocard') return $cnt($r, 'NoCardRow') > 0;
    if ($grpSel === 'nopump') return $cnt($r, 'NoPumpRow') > 0;
    if ($grpSel === 'diff') return $cnt($r, 'QtyDiffers') + $cnt($r, 'NoCardRow') + $cnt($r, 'NoPumpRow') > 0;
    return true;
}));
$detShown = array_values(array_filter($det, function ($r) use ($val, $prodSel, $stSel, $grpStatus, $grpSel) {
    if ($prodSel !== '' && ($p = $val($r, ['ProductType', 'Product'])) !== null && $p !== $prodSel) return false;
    $s = (string)$val($r, 'MatchStatus');
    $conf = !empty($r['_conf']); $pooled = !empty($r['_pool']);
    if ($grpSel === 'unexpl') return !$pooled && in_array($s, ['No card row', 'No pump row', 'Qty differs', 'Close'], true);   // the fills behind the Unexplained litres, confirmed or not
    if ($stSel === 'pooled') return $pooled;
    if (strncmp($stSel, 'pool:', 5) === 0) return $pooled && (string)$r['_pool'] === substr($stSel, 5);
    if ($stSel === '') return !$conf && !$pooled && (isset($grpStatus[$grpSel]) ? $s === $grpStatus[$grpSel] : $s !== 'Match');   // needs review: not a match and not yet confirmed
    if ($stSel === 'conf') return $conf && ($r['_conf']['Kind'] ?? 'Confirmed') !== 'Removed';
    if ($stSel === 'removed') return $conf && ($r['_conf']['Kind'] ?? '') === 'Removed';
    return $stSel === 'all' || $s === $stSel;
}));
$tcol = null; if ($det) foreach (array_keys($det[0]) as $k) if (preg_match('/time|date/i', $k) && !preg_match('/^MonthStart$/i', $k)) { $tcol = $k; break; }
if ($tcol) usort($detShown, function ($a, $b) use ($tcol) { return (yc_ts((string)$b[$tcol]) ?: 0) <=> (yc_ts((string)$a[$tcol]) ?: 0); });
$nDiff = $tQty = $tNoCard = $tNoPump = $tPR = $tMatched = 0; $tPump = $tCard = 0.0; $months = [];
$statRows = $monthSel === '' ? $sumBase : array_values(array_filter($sumBase, function ($r) use ($ymd, $mv, $monthSel) { return $ymd($mv($r)) === $ymd($monthSel); }));   // a month was clicked: the stat bar shows that month
foreach ($statRows as $r) {
    $q1 = $cnt($r, 'QtyDiffers'); $q2 = $cnt($r, 'NoCardRow'); $q3 = $cnt($r, 'NoPumpRow');
    if ($q1 + $q2 + $q3 > 0) $nDiff++; $tQty += $q1; $tPR += $cnt($r, 'PumpRows'); $tMatched += $cnt($r, 'Match') + $cnt($r, 'Close') + $q1; $tNoCard += $q2; $tNoPump += $q3; $tPump += (float)$val($r, 'PumpLitres'); $tCard += (float)$val($r, 'CardLitres'); $months[$ymd($mv($r))] = 1;
}
$tDiffPct = $tPump > 0 && $tCard > 0 ? ($tCard - $tPump) / $tPump * 100 : null;   // all vehicles
// The same difference for trucks on our asset list (Lists > Vehicles) alone: the detail view summed by vehicle for the dates shown, then split by whether the unit is an asset.
$dAsset = null; $aPump = $aCard = 0.0;
try {
    $assetNums = []; foreach (get_pdo()->query("SELECT Number FROM dbo.VehicleAssetInfo")->fetchAll(PDO::FETCH_COLUMN) as $n) $assetNums[strtoupper(trim((string)$n))] = 1;
    $vA = $monthSel !== '' ? $ymd($monthSel) : substr($from, 0, 8) . '01'; $vB = $monthSel !== '' ? $ymd($monthSel) : $to;
    $cf2 = sys_get_temp_dir() . '/intranet_yardcheck_veh_' . md5($vA . '|' . $vB . '|' . $prodSel . '|' . $acctSel) . '.json'; $vr = null;
    if (is_file($cf2) && filemtime($cf2) > time() - 300) { $vr = json_decode((string)file_get_contents($cf2), true); }
    if (!is_array($vr)) {
        $pr = [':a' => $vA, ':b' => $vB]; $w = 'MonthStart >= :a AND MonthStart <= :b';
        if ($prodSel !== '') { $w .= ' AND ProductType = :p'; $pr[':p'] = $prodSel; }
        if ($acctSel === '(card only)') $w .= ' AND Account IS NULL';
        elseif ($acctSel !== '') { $w .= ' AND LTRIM(RTRIM(Account)) = :c'; $pr[':c'] = $acctSel; }
        $q = get_pdo()->prepare("SELECT UPPER(LTRIM(RTRIM(VehicleNumber))) AS V, SUM(PumpLitres) AS P, SUM(CardLitres) AS C FROM dbo.vFuelYardMatchDetail WHERE $w GROUP BY UPPER(LTRIM(RTRIM(VehicleNumber)))");
        $q->execute($pr); $vr = $q->fetchAll(PDO::FETCH_ASSOC); @file_put_contents($cf2, json_encode($vr), LOCK_EX);
    }
    foreach ($vr as $r) if (isset($assetNums[(string)$r['V']])) { $aPump += (float)$r['P']; $aCard += (float)$r['C']; }
    if ($aPump > 0 && $aCard > 0) $dAsset = ($aCard - $aPump) / $aPump * 100;
} catch (Throwable $eA) { }
// Pooled fills in the months shown (the stat tile)
$nPooled = 0; $litPooled = 0.0; foreach ($statRows as $r) { $pk = $ymd($mv($r)) . '|' . $val($r, ['ProductType', 'Product']) . '|' . ($acctSel !== '' ? $acctSel : ''); $nPooled += (int)($poolAll[$pk] ?? 0); $litPooled += (float)($poolLit[$pk] ?? 0); }
// BELLEVILLE, DIP BY DIP: what came out of the tanks (the change between two dips) against what the yard pump gave out in the same hours, split by where each pump fill is accounted for.
$ptab = []; $pcols = []; $pErr = ''; $ptot = [];
try {
    $dq = "SELECT CONVERT(varchar(10), DipDate, 120) AS D, %s TanksKeyed, TotalL FROM dbo.vFuelYardDipDaily WHERE Site = 'Belleville' AND DipDate >= DATEADD(day, -45, CAST(:a AS date)) AND DipDate <= CAST(:b AS date) ORDER BY DipDate";
    try { $q = get_pdo()->prepare(sprintf($dq, "CONVERT(varchar(5), DipTime, 108) AS Tm,")); $q->execute([':a' => $from, ':b' => $to]); $dips = $q->fetchAll(PDO::FETCH_ASSOC); }
    catch (Throwable $eD) { $q = get_pdo()->prepare(sprintf($dq, "NULL AS Tm,")); $q->execute([':a' => $from, ':b' => $to]); $dips = $q->fetchAll(PDO::FETCH_ASSOC); }
    $dipAt = function ($d, $tm) { return strtotime($d . ' ' . (!empty($tm) ? $tm : '00:00') . ':00'); };
    $iv = []; $prev = null;
    foreach ($dips as $r) { if ((int)$r['TanksKeyed'] < 2) continue; if ($prev && $r['D'] >= $from && $r['D'] <= $to) $iv[] = ['site' => 'Belleville', 'D' => $r['D'], 'PD' => $prev['D'], 't0' => $dipAt($prev['D'], $prev['Tm']), 't1' => $dipAt($r['D'], $r['Tm']), 'ch' => (float)$r['TotalL'] - (float)$prev['TotalL'], 'tot' => (float)$r['TotalL']]; $prev = $r; }
    try {   // Brantford has a tank monitor, not dips: its daily inventory file gives each tank's net litres at each reading; the change between readings is summed over the tanks, per day
        $q = get_pdo()->prepare("SELECT CONVERT(varchar(10), ToTime, 120) AS D, CONVERT(varchar(19), FromTime, 120) AS F, CONVERT(varchar(19), ToTime, 120) AS T, FromNetL, ToNetL FROM dbo.vFuelTankUsage WHERE UPPER(LTRIM(RTRIM(Site))) LIKE 'BRA%' AND UPPER(TankName) NOT LIKE '%DEF%' AND ToTime >= :a AND ToTime < DATEADD(day, 1, CAST(:b AS date))");
        $q->execute([':a' => $from, ':b' => $to]); $bd = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!isset($r['FromNetL'], $r['ToNetL'])) continue; $d = (string)$r['D']; $t0 = strtotime((string)$r['F']); $t1 = strtotime((string)$r['T']); if (!$t0 || !$t1) continue;
            if (!isset($bd[$d])) $bd[$d] = ['t0' => $t0, 't1' => $t1, 'ch' => 0.0, 'tot' => 0.0]; $bd[$d]['t0'] = min($bd[$d]['t0'], $t0); $bd[$d]['t1'] = max($bd[$d]['t1'], $t1); $bd[$d]['ch'] += (float)$r['ToNetL'] - (float)$r['FromNetL']; $bd[$d]['tot'] += (float)$r['ToNetL'];
        }
        foreach ($bd as $d => $x) $iv[] = ['site' => 'Brantford', 'D' => $d, 'PD' => date('Y-m-d', $x['t0']), 't0' => $x['t0'], 't1' => $x['t1'], 'ch' => $x['ch'], 'tot' => $x['tot']];
    } catch (Throwable $eB) { }
    if ($monthSel !== '') { $mE = date('Y-m-d', strtotime($monthSel . ' +1 month')); $iv = array_values(array_filter($iv, function ($x) use ($monthSel, $mE) { return $x['D'] >= $monthSel && $x['D'] < $mE; })); }   // follows the month picked in the Months tile
    if ($iv) {
        $a0 = min(array_column($iv, 't0')); $b0 = max(array_column($iv, 't1'));
        $q = get_pdo()->prepare("SELECT CONVERT(varchar(19), PumpDateTime, 120) AS T, MatchStatus, ISNULL(LTRIM(RTRIM(Account)), '') AS A, UPPER(LTRIM(RTRIM(VehicleNumber))) AS V, PumpLitres AS L, UPPER(LTRIM(RTRIM(Site))) AS S FROM dbo.vFuelYardMatchDetail WHERE PumpDateTime >= :a AND PumpDateTime < :b AND ProductType = 'Diesel' AND (UPPER(LTRIM(RTRIM(Site))) LIKE 'BELLE%' OR UPPER(LTRIM(RTRIM(Site))) LIKE 'BRA%')");
        $q->execute([':a' => date('Y-m-d H:i:s', $a0), ':b' => date('Y-m-d H:i:s', $b0)]); $pumps = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $st = (string)$r['MatchStatus']; $t = strtotime((string)$r['T']); if (!$t) continue;
            $bk = in_array($st, ['Match', 'Close', 'Qty differs'], true) ? 'Card matched' : ($st === 'Card not in yet' ? 'Card not in yet' : ($st === 'No card row' ? ($poolOf($r['A'], $r['V']) ?: 'Unallocated') : ''));
            if ($bk === '' || $r['L'] === null) continue; $pumps[] = [$t, (float)$r['L'], $bk, strncmp((string)$r['S'], 'BELLE', 5) === 0 ? 'Belleville' : 'Brantford']; $pcols[$bk] = 1;
        }
        $fixed = ['Card matched', 'Card not in yet']; $pl = array_values(array_diff(array_keys($pcols), array_merge($fixed, ['Unallocated']))); sort($pl);
        $pcols = array_values(array_intersect($fixed, array_keys($pcols))); foreach ($pl as $x) $pcols[] = $x; $hasUn = false;
        foreach ($pumps as $pp) if ($pp[2] === 'Unallocated') $hasUn = true; if ($hasUn) $pcols[] = 'Unallocated';
        usort($iv, function ($p, $q) { return [$q['D'], $p['site']] <=> [$p['D'], $q['site']]; });
        foreach ($iv as $x) {
            $row = ['site' => $x['site'], 'D' => $x['D'], 'PD' => $x['PD'], 'ch' => $x['ch'], 'by' => array_fill_keys($pcols, 0.0), 'p' => 0.0];
            foreach ($pumps as $pp) if ($pp[3] === $x['site'] && $pp[0] >= $x['t0'] && $pp[0] < $x['t1']) { $row['by'][$pp[2]] += $pp[1]; $row['p'] += $pp[1]; }
            $row['gap'] = $x['ch'] + $row['p']; $ptab[] = $row;
        }
    }
} catch (Throwable $ePt) { $pErr = safe_err($ePt); }
// EXCEPTIONS: yard diesel fills (100 L or more) that look wrong whatever the card file says, because a fill on the wrong card still matches (pump and card file both carry the same unit).
// Checks: a fill bigger than the unit's tank, a fill after the unit's Terminated date (or before its In Service date) on the asset list, the odometer going backwards or not moving, a very high L/100 km, a driver fuelling a unit that is not their usual one, a second big fill within 6 hours.
$exc = []; $excErr = '';
try {
    $eF = $from; $eT = $to;
    if ($monthSel !== '') { $mE = date('Y-m-d', strtotime($monthSel . ' +1 month -1 day')); if ($monthSel > $eF) $eF = $monthSel; if ($mE < $eT) $eT = $mE; }
    $eSql = "SELECT T.FuelYardTransID AS ID, CONVERT(varchar(19), T.TransDateTime, 120) AS Tm, T.VehicleNumber AS Unit, T.DriverName AS Drv, T.Litres AS L, T.Odometer AS Odo, T.OdometerPrev AS OdoP, T.L100kmSinceLast AS Econ, T.Account AS Acct, T.UserUnit AS KeyU, T.UnitDesc AS KeyD, T.VehicleCardUnit AS CardU, T.VehicleCardDesc AS CardD, [[RCOL]] AS Reas, A.FuelTankL AS Tank, [[DATECOLS]]
        FROM dbo.vFuelYardTrans T LEFT JOIN dbo.VehicleAssetInfo A ON UPPER(LTRIM(RTRIM(A.Number))) = UPPER(LTRIM(RTRIM(T.VehicleNumber)))
        WHERE T.ProductType = 'Diesel' AND T.Litres >= 100 AND T.TransDate >= :ef AND T.TransDate <= :et" . ($acctSel !== '' && $acctSel !== '(card only)' ? " AND LTRIM(RTRIM(T.Account)) = :ac" : '') . " ORDER BY T.VehicleNumber, T.TransDateTime";
    $ep = [':ef' => $eF, ':et' => $eT]; if ($acctSel !== '' && $acctSel !== '(card only)') $ep[':ac'] = $acctSel;
    $dtOk = 'CONVERT(varchar(10), A.InServiceDate, 120) AS InSv, CONVERT(varchar(10), A.TerminationDate, 120) AS TermDt'; $dtNo = 'CAST(NULL AS varchar(10)) AS InSv, CAST(NULL AS varchar(10)) AS TermDt';
    $dtTmw = $dtOk . ', CONVERT(varchar(10), A.[In Service], 23) AS TmwIn, CONVERT(varchar(10), A.[Retired], 23) AS TmwRet';   // from TMW (TMT when TMW has none), filled nightly: used only when no date was typed on the Vehicles list
    $q = null;   // newest columns first: sql/249 (ReassignedTo) and sql/248 (dates) may not have been run yet
    foreach ([[$dtTmw, 'T.ReassignedTo'], [$dtOk, 'T.ReassignedTo'], [$dtOk, 'CAST(NULL AS varchar(20))'], [$dtNo, 'CAST(NULL AS varchar(20))']] as $vr) {
        try { $q = get_pdo()->prepare(str_replace(['[[DATECOLS]]', '[[RCOL]]'], [$vr[0], $vr[1]], $eSql)); $q->execute($ep); break; } catch (Throwable $eDt) { $q = null; }
    }
    if ($q === null) throw new RuntimeException('the exception query could not run');
    $eRows = $q->fetchAll(PDO::FETCH_ASSOC);
    $prof = [];   // each driver's usual unit over the 90 days to the end date
    $q = get_pdo()->prepare("SELECT DriverName AS Drv, VehicleNumber AS Unit, COUNT(*) AS N FROM " . fuel_pump_src() . " WHERE ProductType = 'Diesel' AND DriverName IS NOT NULL AND VehicleNumber IS NOT NULL AND TransDate >= DATEADD(day, -90, CAST(:e1 AS date)) AND TransDate <= CAST(:e2 AS date) GROUP BY DriverName, VehicleNumber");
    $q->execute([':e1' => $eT, ':e2' => $eT]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $d0 = strtoupper(trim((string)$r['Drv'])); $prof[$d0]['t'] = ($prof[$d0]['t'] ?? 0) + (int)$r['N']; if ((int)$r['N'] > ($prof[$d0]['n'] ?? 0)) { $prof[$d0]['n'] = (int)$r['N']; $prof[$d0]['u'] = trim((string)$r['Unit']); } }
    $revd = []; try { foreach (get_pdo()->query("SELECT FuelYardTransID FROM dbo.FuelYardConfirm WHERE FuelDetailID = -1 AND MatchStatus = 'Exception'")->fetchAll(PDO::FETCH_COLUMN) as $x0) $revd[(int)$x0] = 1; } catch (Throwable $er) { }
    $prevT = null; $prevU = null;
    $aliasPr = [];   // known renumberings (dbo.FuelYardUnitAlias, e.g. 823 became 874): keyed one, card the other is expected, not a flag
    try { foreach (get_pdo()->query('SELECT CardUnit, PumpUnit FROM dbo.FuelYardUnitAlias')->fetchAll(PDO::FETCH_ASSOC) as $al) { $x1 = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$al['CardUnit'])); $x2 = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$al['PumpUnit'])); $aliasPr[$x1 . '|' . $x2] = 1; $aliasPr[$x2 . '|' . $x1] = 1; } } catch (Throwable $ea) { }
    foreach ($eRows as $r) {
        if ($poolOf($r['Acct'] ?? '', $r['Unit'] ?? '') !== '') continue;   // pooled accounts / units are accounted for in the pools; a fill there is only a problem if the litres are out, and Unexplained shows that
        $why = []; $L = (float)$r['L']; $u = trim((string)$r['Unit']); $t = strtotime((string)$r['Tm']);
        if ($r['Tank'] !== null && (float)$r['Tank'] > 0 && $L > (float)$r['Tank'] * 1.05) $why[] = 'Fill ' . number_format($L) . ' L is more than the ' . number_format((float)$r['Tank']) . ' L tank';
        $fd = substr((string)$r['Tm'], 0, 10);
        if (!empty($r['TermDt']) && $fd > $r['TermDt']) $why[] = 'Unit was terminated on ' . date('M j, Y', strtotime($r['TermDt'])) . ' (the asset list)';
        if (!empty($r['InSv']) && $fd < $r['InSv']) $why[] = 'Unit was not in service until ' . date('M j, Y', strtotime($r['InSv']));
        // no date typed on the Vehicles list: the TMW dates, with 3 days of slack either side (a new unit fuels just before TMW has it in service, a retired one just after)
        if (empty($r['TermDt']) && !empty($r['TmwRet']) && $fd > date('Y-m-d', strtotime($r['TmwRet'] . ' +3 days'))) $why[] = 'Unit was retired on ' . date('M j, Y', strtotime($r['TmwRet'])) . ' (TMW)';
        if (empty($r['InSv']) && !empty($r['TmwIn']) && $fd < date('Y-m-d', strtotime($r['TmwIn'] . ' -3 days'))) $why[] = 'Unit was not in service until ' . date('M j, Y', strtotime($r['TmwIn'])) . ' (TMW)';
        $nz = function ($x) { return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$x)); };   // what the driver keyed at the pump against the unit the card belongs to
        $kyU = $nz($r['KeyU']) !== '' ? $nz($r['KeyU']) : $nz($r['KeyD']); $cdU = $nz($r['CardU']) !== '' ? $nz($r['CardU']) : $nz($r['CardD']); $sug = '';
        if ($kyU !== '' && $cdU !== '' && strpos($kyU, $cdU) === false && strpos($cdU, $kyU) === false && !isset($aliasPr[$kyU . '|' . $cdU])) { $why[] = 'Keyed ' . trim((string)($nz($r['KeyU']) !== '' ? $r['KeyU'] : $r['KeyD'])) . ' at the pump, but the card is ' . trim((string)($nz($r['CardU']) !== '' ? $r['CardU'] : $r['CardD'])); $sug = trim((string)($nz($r['KeyU']) !== '' ? $r['KeyU'] : $r['KeyD'])); }
        $o = (float)$r['Odo']; $op = (float)$r['OdoP'];
        if ($o > 0 && $op > 0 && $o < $op) $why[] = 'Odometer went backwards (' . number_format($op) . ' to ' . number_format($o) . ')';
        elseif ($o > 0 && $op > 0 && $o == $op && $L >= 200) $why[] = 'Odometer has not moved since the last fill';
        if ($r['Econ'] !== null && (float)$r['Econ'] > 100 && $L >= 150) $why[] = number_format((float)$r['Econ'], 0) . ' L/100 km since the last fill';
        $d0 = strtoupper(trim((string)$r['Drv']));
        if ($d0 !== '' && isset($prof[$d0]) && $prof[$d0]['n'] >= 10 && $prof[$d0]['n'] / $prof[$d0]['t'] >= 0.85 && strcasecmp($prof[$d0]['u'], $u) !== 0 && $poolOf($r['Acct'], $u) === '')   // not for a pooled card (CTI and the like): its drivers change by design $why[] = 'Driver usually fuels unit ' . $prof[$d0]['u'] . ' (' . $prof[$d0]['n'] . ' of ' . $prof[$d0]['t'] . ' fills)';
        if ($prevU !== null && strcasecmp($prevU, $u) === 0 && $t && $prevT && $t - $prevT < 6 * 3600) $why[] = 'Second big fill ' . number_format(($t - $prevT) / 3600, 1) . ' h after the last';
        $prevU = $u; $prevT = $t;
        if ($why && !trim((string)$r['Reas']) && empty($revd[(int)$r['ID']])) $exc[] = ['sug' => $sug, 'id' => (int)$r['ID'], 'tm' => (string)$r['Tm'], 'unit' => $u, 'drv' => trim((string)$r['Drv']), 'l' => $L, 'why' => implode('; ', $why)];
    }
    usort($exc, function ($a, $b) { return strcmp($b['tm'], $a['tm']); });
} catch (Throwable $eEx) { $excErr = safe_err($eEx); }
$useCard = $setting ? (int)$val($setting, 'UseCardData') : null;
$confBy = $setting ? trim((string)$val($setting, 'ConfirmedBy')) : ''; $confAt = $setting ? (string)$val($setting, 'ConfirmedAt') : '';
$qs = function (array $o) use ($monthSel, $prodSel, $stSel, $acctSel, $from, $to, $grpSel) { return '?' . http_build_query(array_filter($o + ['m' => $monthSel, 'p' => $prodSel, 's' => $stSel, 'a' => $acctSel, 'g' => $grpSel, 'from' => $from, 'to' => $to], function ($v) { return $v !== '' && $v !== null; })); };
$breadcrumb = '<a href="' . BASE_URL . '/fuel/">Fuel Reporting</a> / Yard Fuel Check' . (user_can_access_page('fuel-yard-tanks') ? ' &nbsp;&middot;&nbsp; <a href="' . BASE_URL . '/fuel/yard-tanks/">Yard Tanks &rarr;</a>' : '');
require __DIR__ . '/../../includes/header.php';
echo '<!-- yard check ms: ' . h(json_encode($TM)) . ' total ' . round((microtime(true) - $T0) * 1000) . ' -->';
$mn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']; $mOpt = '<option value="">All Months</option>'; foreach ($mn as $i => $nm) $mOpt .= '<option value="' . ($i + 1) . '"' . ($mo === $i + 1 ? ' selected' : '') . '>' . $nm . '</option>';
$qOpt = '<option value="">All Quarters</option>'; foreach (['Q1' => 'Q1 (Jan&ndash;Mar)', 'Q2' => 'Q2 (Apr&ndash;Jun)', 'Q3' => 'Q3 (Jul&ndash;Sep)', 'Q4' => 'Q4 (Oct&ndash;Dec)'] as $k => $l) $qOpt .= '<option value="' . $k . '"' . ($qt === $k ? ' selected' : '') . '>' . $l . '</option>';
$pOpt = ''; foreach ($presets as $k => $l) $pOpt .= '<option value="' . $k . '"' . ($rng === $k ? ' selected' : '') . '>' . h($l) . '</option>';
$clr = "this.form.mo.value=''; this.form.qt.value=''; this.form.m.value=''";
require_once __DIR__ . '/../../includes/fuel-shell.php';
fuel_shell_start('fuel-yard-check');
$poolOpts = []; foreach ($det as $r) if (!empty($r['_pool'])) $poolOpts['pool:' . $r['_pool']] = 'Pool: ' . $r['_pool']; if (strncmp($stSel, 'pool:', 5) === 0 && !isset($poolOpts[$stSel])) $poolOpts[$stSel] = 'Pool: ' . substr($stSel, 5); ksort($poolOpts);
$ctl = '<form method="get" id="ycForm" class="dbx-ctl"><input type="hidden" name="m" value="' . h($autoMonth ? '' : $monthSel) . '"><input type="hidden" name="g" value="' . h($grpSel) . '">'
     . '<select name="r" class="month-select" onchange="' . $clr . '">' . $pOpt . '</select>'
     . '<input type="date" class="month-select" style="padding:2px 6px" name="from" value="' . h($from) . '" onchange="this.form.r.value=\'custom\'; ' . $clr . '"><span class="dim">to</span><input type="date" class="month-select" style="padding:2px 6px" name="to" value="' . h($to) . '" onchange="this.form.r.value=\'custom\'; ' . $clr . '">'
     . '<select name="mo" class="month-select" onchange="this.form.qt.value=\'\'; this.form.m.value=\'\'">' . $mOpt . '</select><select name="qt" class="month-select" onchange="this.form.mo.value=\'\'; this.form.m.value=\'\'">' . $qOpt . '</select>'
     . ui_select('p', ['' => 'Diesel and DEF', 'Diesel' => 'Diesel', 'DEF' => 'DEF'], $prodSel) . ui_select('a', ['' => 'All accounts'] + $accounts, $acctSel)
     . ui_select('s', ['' => 'Needs review', 'conf' => 'Confirmed correct', 'removed' => 'Removed', 'pooled' => 'Pooled (all pools)'] + $poolOpts + ['all' => 'All fills'] + array_combine($statuses, $statuses), $stSel)
     . '<input type="text" id="fQ" class="month-select" style="padding:2px 6px;background:#fff;color:inherit;max-width:110px" placeholder="Search" title="Search the fills shown for a month: unit, driver, site" autocomplete="off"></form>';
fuel_shell_head('Yard Fuel Check', $ctl);
echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#ycForm select, #ycForm input"), function (i) { if (i.id === "fQ") return; i.addEventListener("change", function () { i.form.submit(); }); });</script>';
// Where the Unexplained litres come from (the dates and product shown; a clicked month narrows it): matched pairs that differ a little, fills with no card row and no pool, and card rows with no pump fill.
$bd = null;
try {
    $bM1 = $monthSel !== '' ? $monthSel : substr($from, 0, 7) . '-01'; $bM2 = $monthSel !== '' ? $monthSel : substr($to, 0, 7) . '-01';
    $q = get_pdo()->prepare("SELECT MatchStatus AS S, COUNT(*) AS N, SUM(PumpLitres) AS P, SUM(CardLitres) AS C FROM dbo.vFuelYardMatchDetail WHERE MonthStart >= :m1 AND MonthStart <= :m2" . ($prodSel !== '' ? " AND ProductType = :pt" : '') . ($acctSel !== '' ? " AND LTRIM(RTRIM(Account)) = :ac" : '') . " GROUP BY MatchStatus");
    $bp = [':m1' => $bM1, ':m2' => $bM2]; if ($prodSel !== '') $bp[':pt'] = $prodSel; if ($acctSel !== '') $bp[':ac'] = $acctSel; $q->execute($bp);
    $bd = ['mN' => 0, 'mP' => 0.0, 'mC' => 0.0, 'ncN' => 0, 'ncP' => 0.0, 'npN' => 0, 'npC' => 0.0];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (in_array($r['S'], ['Match', 'Close', 'Qty differs'], true)) { $bd['mN'] += (int)$r['N']; $bd['mP'] += (float)$r['P']; $bd['mC'] += (float)$r['C']; }
        elseif ($r['S'] === 'No card row') { $bd['ncN'] += (int)$r['N']; $bd['ncP'] += (float)$r['P']; }
        elseif ($r['S'] === 'No pump row') { $bd['npN'] += (int)$r['N']; $bd['npC'] += (float)$r['C']; }
    }
} catch (Throwable $eBd) { $bd = null; }
$gapL = $tPump - $tCard; $unexpl = $gapL - $litPooled; $sgn = function ($v) { return ($v > 0 ? '+' : '') . number_format($v); };
$sb = [['Months', count($months), '', $grpSel === '', false],
       ['Pump litres', $tPump > 0 ? number_format($tPump) : '-', null, false, false], ['Card litres', $tCard > 0 ? number_format($tCard) : '-', null, false, false],
       ['Pump - card (L)', $tPump > 0 && $tCard > 0 ? $sgn($gapL) : '-', null, false, false], ['Pooled (L)', $litPooled > 0 ? number_format($litPooled) : '-', null, false, false],
       ['Unexplained (L)', $tPump > 0 && $tCard > 0 ? $sgn($unexpl) : '-', 'unexpl', $grpSel === 'unexpl', $tPump > 0 && $tCard > 0 && abs($unexpl) > 0.005 * $tPump],
       ['Matched fills', $tPR > 0 ? number_format($tMatched) . ' / ' . number_format($tPR) : '-', null, false, false],
       ['Qty differs', number_format($tQty), 'qty', $grpSel === 'qty', $tQty > 0],
       ['No card row', number_format($tNoCard), 'nocard', $grpSel === 'nocard', $tNoCard > 0], ['No pump row', number_format($tNoPump), 'nopump', $grpSel === 'nopump', $tNoPump > 0],
       ['Exceptions', $excErr !== '' ? '?' : number_format(count($exc)), null, false, count($exc) > 0],
       ['Reports read', $useCard === null ? 'Unknown' : ($useCard ? 'Card file' : 'Pump'), null, false, false],
       ['Confirmed', $confBy !== '' ? $confBy . ($confAt !== '' && yc_ts($confAt) ? ' ' . date('M j', yc_ts($confAt)) : '') : '-', null, false, false]];
$sbTip = ['Pump litres' => 'Everything the yard pump gave out (diesel and DEF unless you filter)', 'Card litres' => 'What the fuel-card file billed for the yard', 'Pump - card (L)' => 'Pump litres minus card litres: above zero means the pump gave out more than the card file shows', 'Pooled (L)' => 'Pump litres in fills allocated to a pool on purpose (no card row expected): ' . number_format($nPooled) . ' fills. Month Detail > Pooled lists them.', 'Unexplained (L)' => 'Pump - card, less the pooled litres: should be near zero (red above 0.5% of pump litres). Click it to list the fills behind it, confirmed or not.' . ($bd ? ' Made up of: ' . number_format($bd['mN']) . ' matched pairs where the pump is ' . $sgn($bd['mP'] - $bd['mC']) . ' L against the card' . ($bd['mC'] > 0 ? ' (' . number_format(($bd['mP'] - $bd['mC']) / $bd['mC'] * 100, 2) . '%)' : '') . '; ' . number_format($bd['ncN']) . ' no-card-row fills (' . number_format($bd['ncP']) . ' L) less ' . number_format($litPooled) . ' L pooled = ' . $sgn($bd['ncP'] - $litPooled) . ' L; ' . number_format($bd['npN']) . ' card rows with no pump fill (' . $sgn(-$bd['npC']) . ' L).' : ''), 'Matched fills' => 'Pump fills paired with a card row, out of all pump fills', 'Exceptions' => 'Diesel fills over 100 L that look wrong even if card and pump agree (see the Exceptions table). Reviewed ones are not counted.', 'Reports read' => $useCard === null ? '' : ($useCard ? 'The reports read the card file, and the pump for months the card file is not in yet' : 'The reports read the yard pump'), 'Asset diff' => 'Card litres against pump litres for trucks on the asset list (Lists > Vehicles)', 'All diff' => 'Card litres against pump litres for all vehicles', 'Confirmed' => 'Who confirmed the report source, and when', 'Pooled fills' => 'No card row fills allocated to a pool: an account other than CBS, or a CBS unit that is not on the asset list (CBS Misc). Use Month Detail > Pooled to list them.'];
echo '<div class="stat-bar" id="ycStats" style="--n:' . count($sb) . '">';
foreach ($sb as $x) echo '<div class="stat' . ($x[2] !== null ? ' clickable' : '') . ($x[3] ? ' on' : '') . '"' . ($x[2] !== null ? ' data-cat="' . h($x[2]) . '"' : '') . (!empty($sbTip[$x[0]]) ? ' title="' . h($sbTip[$x[0]]) . '"' : '') . '><span class="k">' . h($x[0]) . '</span><span class="v' . ($x[4] ? ' flag' : '') . '">' . h((string)$x[1]) . '</span></div>';
echo '</div>';
echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#ycStats .stat.clickable"), function (t) { t.addEventListener("click", function () { var f = document.getElementById("ycForm"); f.elements["g"].value = t.classList.contains("on") ? "" : t.dataset.cat; f.submit(); }); });</script>';
?>
<style>
  #ycStats{margin:0 !important; grid-template-columns:repeat(var(--n),minmax(0,1fr)) !important; gap:6px !important;} #ycStats .stat{padding:3px 8px 4px !important; height:auto !important; min-height:0 !important; overflow:visible !important;} #ycStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; overflow:hidden; text-overflow:ellipsis;} #ycStats .stat .v{font-size:17px !important; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;}
  @media (max-width:1500px){ #ycStats{grid-template-columns:repeat(auto-fit,minmax(130px,1fr)) !important;} #ycStats .stat .v{font-size:20px !important;} }
  #ycStats .stat.clickable{cursor:pointer;}
  .dbx-head .dbx-ctl{align-items:center;}
  .dbx-head .dbx-ctl select, .dbx-head .dbx-ctl input[type=date], .dbx-head .dbx-ctl input[type=text], .dbx-head .dbx-ctl .dp-btn{height:26px !important; box-sizing:border-box !important; line-height:1.1 !important;}
  .dbx-head .dbx-ctl .dp{display:inline-flex !important; align-items:center; max-width:112px; min-width:0;} .dbx-head .dbx-ctl .dp-btn{width:100%; white-space:nowrap !important; overflow:hidden; text-overflow:ellipsis; text-align:left; padding:2px 16px 2px 6px !important; font-size:12px !important;}
  .dbx-head .dbx-ctl{flex-wrap:nowrap; gap:5px; min-width:0;} .dbx-head .dbx-ctl > *{min-width:0; flex:0 1 auto; max-width:112px; font-size:12px !important;} .dbx-head .dbx-ctl > input[type=date]{max-width:118px;} .dbx-head .dbx-ctl > .dim{flex:none;} .dbx-head .dbx-ctl .month-select, .dbx-head .dbx-ctl select{padding:2px 4px !important;}
  .cf-btn{font:inherit; font-size:11.5px; padding:2px 8px; border:1px solid #2e6db4; border-radius:5px; background:#fff; color:#2e6db4; cursor:pointer;} .cf-btn:hover{background:#eef4fc;}
  .al-note{background:#fdf0d3; color:#8a5a00; border:1px solid #e8cf8f; border-radius:6px; padding:6px 10px; font-size:12.5px;}
  .yc-flow{display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1fr); grid-template-rows:minmax(0,1fr) minmax(0,1fr); gap:6px; flex:1 1 auto; min-height:0; overflow:hidden;} .yc-flow > .al-note{grid-column:1 / -1; align-self:start;} 
  .yc-sec{background:var(--panel,#fff); border:1px solid var(--line,#e1e6ef); border-radius:10px; padding:6px 12px 8px; box-sizing:border-box; display:flex; flex-direction:column; margin:0 !important; min-height:0; overflow:hidden;}
  .yc-bar{display:flex; align-items:center; gap:8px; font:700 13px/20px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; color:var(--navy,#0e1a2e); margin:0 0 4px; min-height:20px; flex:none; user-select:none;} .yc-bar a{font-weight:400; font-size:12px;} .yc-bar .cf-btn{font-weight:400;}
  .fs-xb{margin-left:auto; font:inherit; font-size:11px; font-weight:600; padding:1px 8px; border:1px solid var(--line,#e1e6ef); border-radius:6px; background:var(--panel,#fff); color:var(--accent,#2b5d8a); cursor:pointer;} .fs-xb:hover{background:#eef4fc;}
  #ycDetT td, #ycDetT th{padding:3px 6px !important; font-size:12px;} #ycDetT td{max-width:150px; overflow:hidden; text-overflow:ellipsis;} #ycDetT .cf-btn{padding:1px 6px; font-size:11px;}
  .al-tw{overflow:auto; border:1px solid var(--line,#e1e6ef); background:#fff; flex:1 1 0; min-height:0;} .al-tw table{border-collapse:collapse; width:100%; font-size:12.5px;} .al-tw td, .al-tw th{padding:4px 8px; text-align:left; border-bottom:1px solid #eceff4; white-space:nowrap;} .al-tw th{position:sticky; top:0; z-index:3; background:#f7f5ee; font-size:10.5px; text-transform:uppercase; letter-spacing:.04em; color:#5b6472;} .al-tw .n{text-align:right;}
  .al-tw th{cursor:pointer; user-select:none;} .al-tw th.srt-a::after{content:' \25B2'; font-size:8px;} .al-tw th.srt-d::after{content:' \25BC'; font-size:8px;}
  tr.pick{cursor:pointer;} tr.pick:hover td{background:#f1f5fb;} .bad{color:#b23a2e; font-weight:700;} .ok{color:#2c6e46;}
  .yc-empty{flex:1 1 0; display:flex; align-items:center; justify-content:center; color:#7a8594; font-size:13px; border:1px dashed var(--line,#e1e6ef); border-radius:6px;}
  .yc-flow.yc-focus{grid-template-columns:minmax(0,1fr); grid-template-rows:minmax(0,1fr);} .yc-flow.yc-focus > .yc-sec:not(.yc-xl), .yc-flow.yc-focus > .al-note{display:none !important;} .yc-flow.yc-focus > .yc-xl{grid-row:1 !important; grid-column:1 !important;}
</style>
<div class="yc-flow" id="ycFlow">
<?php if ($err !== ''): ?><div class="al-note">Could not load the yard fuel check: <?= h($err) ?></div><?php endif; ?>
<div class="yc-sec" id="ycSecM"><div class="yc-bar">Months</div>
<div class="al-tw" id="ycSum"><table><thead><tr><th>Month</th><th>Product</th><th>Card file</th><th class="n">Pump rows</th><th class="n">Pump litres</th><th class="n">Card rows</th><th class="n">Card litres</th><th class="n">Match</th><th class="n">Close</th><th class="n">Qty differs</th><th class="n">No card row</th><th class="n">No pump row</th><th class="n">Litres diff %</th></tr></thead><tbody>
<?php foreach ($sumShown as $r): $raw = $mv($r); $ms = $ymd($raw) ?: (string)$raw; $qd = (int)$val($r, 'QtyDiffers'); $nc = (int)$val($r, 'NoCardRow'); $np = (int)$val($r, 'NoPumpRow'); $fi = $val($r, 'CardFileIn'); ?>
<tr class="pick<?= ($ms === $monthSel && !$autoMonth) ? ' sel' : '' ?>" data-href="<?= h($qs(['m' => $ms])) ?>"><td><?= h($mon($raw)) ?></td><td><?= h((string)$val($r, ['ProductType', 'Product'])) ?></td><td class="<?= $fi ? 'ok' : '' ?>"><?= $fi === null ? '' : ($fi ? 'In' : 'Not in yet') ?></td><td class="n"><?= h($fmtN($val($r, 'PumpRows'))) ?></td><td class="n"><?= h($fmtN($val($r, 'PumpLitres'))) ?></td><td class="n"><?= h($fmtN($val($r, 'CardRows'))) ?></td><td class="n"><?= h($fmtN($val($r, 'CardLitres'))) ?></td><td class="n"><?= h($fmtN($val($r, 'Match'))) ?></td><td class="n"><?= h($fmtN($val($r, 'Close'))) ?></td><td class="n<?= $qd ? ' bad' : '' ?>"><?= h($fmtN($qd)) ?></td><td class="n<?= $nc ? ' bad' : '' ?>"><?= h($fmtN($nc)) ?></td><td class="n<?= $np ? ' bad' : '' ?>"><?= h($fmtN($np)) ?></td><td class="n"><?= h($fmtN($val($r, 'LitresDiffPct'), 1)) ?></td></tr>
<?php endforeach; if (!$sumShown): ?><tr><td colspan="13" style="color:#5b6472">No months to show.<?php if ($err === ''): ?> The view returned <?= (int)count($sum) ?> row<?= count($sum) === 1 ? '' : 's' ?><?= $sum ? ' (columns: ' . h(implode(', ', array_keys($sum[0]))) . '; first month value: ' . h((string)reset($sum[0])) . ')' : '' ?>, filters: <?= h($from . ' to ' . $to) ?>, product <?= h($prodSel ?: 'all') ?>.<?php endif; ?></td></tr><?php endif; ?>
</tbody></table></div></div>
<div class="yc-sec" id="ycSecP"><div class="yc-bar" title="The tank change between two readings (Belleville: hand dips; Brantford: the daily tank inventory file) against what that yard's pump gave out in the same hours (diesel), split by where each pump fill is accounted for. Gap = tank change + pumped: above zero is a delivery (or fuel not pumped through the pump), below zero is fuel that left the tanks with no pump record.">Tank change against pumped fuel, by pool</div>
<?php if ($pErr !== ''): ?><div class="al-note">Could not read the dips or pump fills: <?= h($pErr) ?></div>
<?php elseif (!$ptab): ?><div class="yc-empty">No pair of dips or tank readings ends inside these dates</div>
<?php else: ?><div class="al-tw"><table id="ycPoolT"><thead><tr><th>Site</th><th>Date</th><th>Since</th><th class="n">Tank change (L)</th><th class="n">Pumped (L)</th><?php foreach ($pcols as $pc2): ?><th class="n"><?= h($pc2) ?></th><?php endforeach; ?><th class="n" title="Tank change + pumped">Gap (L)</th></tr></thead><tbody>
<?php foreach ($ptab as $x): ?><tr><td><?= h($x['site']) ?></td><td data-v="<?= h($x['D']) ?>"><?= h(date('M j', strtotime($x['D']))) ?></td><td data-v="<?= h($x['PD']) ?>"><?= h(date('M j', strtotime($x['PD']))) ?></td><td class="n"><?= h(number_format($x['ch'])) ?></td><td class="n"><?= h(number_format($x['p'])) ?></td><?php foreach ($pcols as $pc2): ?><td class="n<?= ($pc2 === 'Unallocated' && $x['by'][$pc2] > 0) ? ' bad' : '' ?>"><?= $x['by'][$pc2] > 0 ? h(number_format($x['by'][$pc2])) : '' ?></td><?php endforeach; ?><td class="n<?= abs($x['gap']) > 0.05 * max(1, $x['p']) && $x['gap'] < 0 ? ' bad' : '' ?>"><?= h(($x['gap'] > 0 ? '+' : '') . number_format($x['gap'])) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div><?php endif; ?></div>
<div class="yc-sec" id="ycSecE"><div class="yc-bar" title="Diesel fills of 100 L or more that look wrong whatever the card file says. A fill on the wrong card still matches, so these checks use the pump record: tank size, unit status, odometer, fuel economy, the driver's usual unit and repeat fills. Reviewed marks one as checked; nothing in the pump or card data changes.">Exceptions &mdash; fills to look at<?= $exc ? ' (' . number_format(count($exc)) . ')' : '' ?><span id="ycMsgE" style="font-weight:400"></span></div>
<?php if ($excErr !== ''): ?><div class="al-note">Could not run the exception checks: <?= h($excErr) ?></div>
<?php elseif (!$exc): ?><div class="yc-empty">No fills look wrong in these dates</div>
<?php else: ?><div class="al-tw"><table id="ycExcT"><thead><tr><th>Pump time</th><th>Unit</th><th>Driver</th><th class="n">Litres</th><th>Why it was flagged</th><th>Review</th></tr></thead><tbody>
<?php foreach (array_slice($exc, 0, 300) as $x): ?><tr><td data-v="<?= h($x['tm']) ?>"><?= h(date('M j, g:i A', strtotime($x['tm']))) ?></td><td><?= h($x['unit']) ?></td><td><?= h($x['drv']) ?></td><td class="n"><?= h(number_format($x['l'], 1)) ?></td><td style="white-space:normal"><?= h($x['why']) ?></td><td><button type="button" class="cf-btn" data-act="confirm" data-t="<?= (int)$x['id'] ?>" data-d="-1" data-s="Exception" title="Mark as checked: this fill looks right">Reviewed</button> <button type="button" class="cf-btn" data-act="reassign" data-t="<?= (int)$x['id'] ?>" data-u="<?= h($x['sug']) ?>" data-cur="<?= h($x['unit']) ?>" title="The fuel belongs to another unit: assign it there">Reassign</button></td></tr>
<?php endforeach; ?>
</tbody></table></div><?php endif; ?></div>
<div class="yc-sec" id="ycSecD">
<?php if ($monthSel !== ''): ?>
<div class="yc-bar" id="ycDetH">Fills for <?= h($mon($monthSel)) ?> &mdash; <?= h(number_format(count($detShown))) ?> shown<?= $total >= $LIMIT ? ' (first ' . $LIMIT . ')' : '' ?><?php if (!$autoMonth): ?><a href="<?= h($qs(['m' => ''])) ?>">Show all months</a><?php endif; ?><?php if ($grpSel === 'unexpl' && $bd): ?><span style="font-weight:400;font-size:12px;color:#5b6472">Unexplained = matched pairs <?= h($sgn($bd['mP'] - $bd['mC'])) ?> L (<?= h(number_format($bd['mN'])) ?> pairs) + no card row <?= h($sgn($bd['ncP'] - $litPooled)) ?> L after pooling + no pump row <?= h($sgn(-$bd['npC'])) ?> L. Matched pairs are not listed: each is within 1% or 1 L.</span><?php endif; ?>
<button type="button" id="cfAll" class="cf-btn" style="display:none">Confirm all shown correct</button><span id="ycMsg" style="font-weight:400"></span></div>
<?php $ycShort = ['VehicleNumber' => 'Unit', 'ProductType' => 'Product', 'MatchStatus' => 'Status', 'PumpDateTime' => 'Pump time', 'PumpLitres' => 'Pump L', 'DriverName' => 'Driver', 'CardDate' => 'Card date', 'CardLitres' => 'Card L', 'CardLocation' => 'Card place', 'LitresDiff' => 'Diff L', 'MatchPass' => 'Pass', 'AccountDesc' => 'Account name']; $cols = $det ? array_values(array_filter(array_keys($det[0]), function ($k) { return !preg_match('/^(MonthStart|FuelYardTransID|FuelDetailID|_conf)$/i', $k); })) : []; ?>
<div class="al-tw" id="ycDet"><table id="ycDetT"><thead><tr><?php foreach ($cols as $k): ?><th title="<?= h(trim(preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $k))) ?>"><?= h($ycShort[$k] ?? trim(preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $k))) ?></th><?php endforeach; ?><th>Review</th></tr></thead><tbody>
<?php foreach ($detShown as $r): ?><tr><?php foreach ($cols as $k): $v = $r[$k]; $isN = is_numeric($v) && !preg_match('/date|time|status|id$/i', $k); ?><td<?= $isN ? ' class="n"' : '' ?>><?php
    if ($k === 'VehicleNumber' && isset($rsMap[(int)($r['FuelYardTransID'] ?? 0)])) echo '<span title="Reassigned from ' . h((string)$rsMap[(int)$r['FuelYardTransID']]['OrigUnit']) . ' by ' . h(trim((string)$rsMap[(int)$r['FuelYardTransID']]['ChangedBy'])) . '" style="color:#2e6db4;font-weight:700">' . h((string)$v) . ' &#8618;</span>';
    elseif ($k === 'MatchStatus') echo !empty($r['_pool']) ? '<span class="ok" title="No card row, allocated to this pool">Pooled: ' . h($r['_pool']) . '</span>' : '<span class="' . ($v === 'Match' ? 'ok' : 'bad') . '">' . h((string)$v) . '</span>';
    elseif ($isN) echo h(preg_match('/litre|diff/i', $k) ? number_format((float)$v, 1) : (string)$v);
    elseif (preg_match('/datetime|time/i', $k) && $v !== null && yc_ts((string)$v)) echo h(date('M j, g:i A', yc_ts((string)$v)));
    else echo h((string)$v);
?></td><?php endforeach; $tk = (int)($r['FuelYardTransID'] ?? 0); $dk = (int)($r['FuelDetailID'] ?? 0); $stt = (string)$val($r, 'MatchStatus'); ?><td><?php
    if (!empty($r['_pool'])) echo '<span class="ok" title="Allocated to a pool, nothing to confirm">Pool</span>';
    elseif ($stt !== 'Match' && ($tk > 0 || $dk > 0)) {
        $cf = $r['_conf'] ?? null;
        $rem = $cf && ($cf['Kind'] ?? '') === 'Removed';
        if ($cf) echo '<span class="' . ($rem ? 'bad' : 'ok') . '" title="' . ($rem ? 'Removed from the check' : 'Confirmed correct') . '">' . ($rem ? '&#10005; Removed ' : '&#10003; ') . h(trim((string)$cf['ConfirmedBy'])) . ($cf['ConfirmedAt'] && yc_ts($cf['ConfirmedAt']) ? ', ' . h(date('M j', yc_ts($cf['ConfirmedAt']))) : '') . '</span> <button type="button" class="cf-btn" data-act="undo" data-t="' . $tk . '" data-d="' . $dk . '" data-s="' . h($stt) . '">Undo</button>';
        else echo '<button type="button" class="cf-btn" data-act="confirm" data-t="' . $tk . '" data-d="' . $dk . '" data-s="' . h($stt) . '" title="Confirm this fill is correct">Confirm</button> <button type="button" class="cf-btn" data-act="remove" data-t="' . $tk . '" data-d="' . $dk . '" data-s="' . h($stt) . '" title="Leave this fill out of the check">Remove</button>';
    }
    $unm = in_array($stt, ['No card row', 'No pump row'], true) && empty($r['_pool']);
    $mp9 = (int)$val($r, 'MatchPass') === 9;
    if ($unm && ($tk > 0 || $dk > 0)) echo ' <button type="button" class="cf-btn" data-act="match" data-t="' . $tk . '" data-d="' . $dk . '" title="Pair this with the ' . ($tk > 0 ? 'card row' : 'pump fill') . ' it belongs to">Match&hellip;</button>';
    elseif ($mp9) echo ' <button type="button" class="cf-btn" data-act="unlink" data-t="' . $tk . '" data-d="' . $dk . '" title="Paired by hand: take the pair apart">Unlink</button>';
    if ($tk > 0) {
        if (isset($rsMap[$tk])) echo ' <button type="button" class="cf-btn" data-act="unassign" data-t="' . $tk . '" title="Put this fill back on ' . h((string)$rsMap[$tk]['OrigUnit']) . ' (' . h(trim((string)$rsMap[$tk]['Note'])) . ')">Undo reassign</button>';
        else echo ' <button type="button" class="cf-btn" data-act="reassign" data-t="' . $tk . '" data-cur="' . h((string)$val($r, 'VehicleNumber')) . '" title="The fuel belongs to another unit: assign it there">Reassign</button>';
    }
?></td></tr>
<?php endforeach; if (!$detShown): ?><tr><td colspan="<?= max(1, count($cols)) + 1 ?>" style="color:#5b6472">Nothing to show for this month with these filters.</td></tr><?php endif; ?>
</tbody></table></div>
<?php else: ?>
<div class="yc-bar" id="ycDetH">Fills for a month</div><div class="yc-empty">Click a month above to see its fills</div>
<?php endif; ?>
</div>
</div>
<?php fuel_shell_end(); ?>
<script>
(function () {
  "use strict";
  Array.prototype.forEach.call(document.querySelectorAll('tr.pick'), function (r) { r.addEventListener('click', function () { location.href = r.dataset.href; }); });
  var det = document.getElementById('ycDet'), ycSort = {}, ycSaved = {};
  try { ycSaved = JSON.parse(sessionStorage.getItem('ycState') || '{}') || {}; sessionStorage.removeItem('ycState'); } catch (e) { ycSaved = {}; }
  function keepPlace() { try { var q = document.getElementById('fQ'); sessionStorage.setItem('ycState', JSON.stringify({ sort: ycSort, scroll: det ? det.scrollTop : 0, q: q ? q.value : '', m: <?= json_encode($monthSel) ?> })); } catch (e) { } }   // a confirm reloads the page; remember the sort, search and scroll so you land back where you were
  function cellVal(c) {   // what a cell sorts on: its number if it has one, then a date, else its text
    var t = (c.dataset.v || c.textContent).trim(), n = parseFloat(t.replace(/[,$%\s]/g, ''));
    if (t !== '' && !isNaN(n) && /^[-+$]?[\d,.]+%?$/.test(t.replace(/\s/g, ''))) return { n: n };
    var d = /[A-Za-z]{3} \d/.test(t) ? Date.parse(t + (/\d{4}/.test(t) ? '' : ' 2000')) : NaN; if (!isNaN(d)) return { n: d };
    return { s: t.toLowerCase(), e: t === '' };
  }
  Array.prototype.forEach.call(document.querySelectorAll('#ycSum table, #ycDetT, #ycPoolT, #ycExcT'), function (tbl) {   // click a heading to sort that table
    var body = tbl.tBodies[0]; if (!body) return;
    function sortBy(h, c, dir) {
      ycSort[tbl.id || 'sum'] = { c: c, dir: dir };
      Array.prototype.forEach.call(tbl.tHead.rows[0].cells, function (o) { o.classList.remove('srt-a', 'srt-d'); }); h.classList.add(dir === 1 ? 'srt-a' : 'srt-d');
      Array.prototype.slice.call(body.rows).filter(function (r) { return r.cells.length > c; }).map(function (r) { return { r: r, v: cellVal(r.cells[c]) }; }).sort(function (a, b) {
        if (a.v.e !== b.v.e && (a.v.e || b.v.e)) return a.v.e ? 1 : -1;   // blanks always last
        if (a.v.n !== undefined && b.v.n !== undefined) return dir * (a.v.n - b.v.n);
        return dir * String(a.v.s !== undefined ? a.v.s : a.v.n).localeCompare(String(b.v.s !== undefined ? b.v.s : b.v.n), undefined, { numeric: true });
      }).forEach(function (o) { body.appendChild(o.r); });
    }
    Array.prototype.forEach.call(tbl.tHead.rows[0].cells, function (h, c) { h.addEventListener('click', function () { sortBy(h, c, h.classList.contains('srt-a') ? -1 : 1); }); });
    var sv = ycSaved.sort && ycSaved.sort[tbl.id || 'sum']; if (sv && tbl.tHead.rows[0].cells[sv.c]) sortBy(tbl.tHead.rows[0].cells[sv.c], sv.c, sv.dir);   // after a reload: the same sort as before
  });
  var flow = document.getElementById('ycFlow'), secs = [document.getElementById('ycSecM'), document.getElementById('ycSecP'), document.getElementById('ycSecE'), document.getElementById('ycSecD')];
  secs.forEach(function (sec) {   // each table is its own tile with an Expand button: it fills the page, the other hides
    var bar = sec.querySelector('.yc-bar'), bt = document.createElement('button'); bt.type = 'button'; bt.className = 'fs-xb'; bt.textContent = 'Expand'; bt.title = 'Show this block at full size';
    bt.addEventListener('click', function () { var on = !sec.classList.contains('yc-xl');
      secs.forEach(function (o) { o.classList.remove('yc-xl'); o.querySelector('.fs-xb').textContent = 'Expand'; });
      if (on) { sec.classList.add('yc-xl'); bt.textContent = 'Collapse'; } flow.classList.toggle('yc-focus', on); try { sessionStorage.setItem('ycXl', on ? sec.id : ''); } catch (e) { } });
    bar.appendChild(bt); });
  try { var xs = sessionStorage.getItem('ycXl'); if (xs) { var xe = document.getElementById(xs); if (xe && xe.querySelector('.fs-xb')) xe.querySelector('.fs-xb').click(); } } catch (e) { }
  var msgEl = document.getElementById('ycMsg') || document.getElementById('ycMsgE');
  function say(t, bad) { if (msgEl) { msgEl.textContent = t; msgEl.style.color = bad ? '#b23a2e' : '#2c6e46'; } }
  function send(act, items, done) {
    say('Saving...', false);
    fetch('confirm.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: act, items: items }) })
      .then(function (r) { return r.text().then(function (t) { var j = null; try { j = JSON.parse(t); } catch (e) { }
        if (j && j.success) { say('Saved (' + j.changed + ')', false); done(); }
        else if (j) say('Not saved: ' + (j.error || 'error'), true);
        else say('Not saved: the server answered HTTP ' + r.status + (r.status === 404 ? ' (confirm.php is not on the server yet)' : '') + ' with: ' + t.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 200), true); }); })
      .catch(function (e) { say('Could not reach the server: ' + e, true); });
  }
  function matchPicker(b) {   // list the unpaired rows on the other side near this one; a click pairs them
    var t = +b.dataset.t, d = +b.dataset.d, old = document.getElementById('ycPick'); if (old) old.remove();
    var box = document.createElement('div'); box.id = 'ycPick'; box.style.cssText = 'position:fixed;z-index:9999;left:50%;top:15%;transform:translateX(-50%);background:#fff;border:1px solid #9aa6b8;border-radius:8px;box-shadow:0 8px 30px rgba(0,0,0,.25);padding:12px 14px;min-width:520px;max-width:90vw;max-height:70vh;overflow:auto;font-size:12.5px';
    box.innerHTML = 'Looking for ' + (t > 0 ? 'card rows' : 'pump fills') + '...'; document.body.appendChild(box);
    function close() { box.remove(); }
    fetch('confirm.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'candidates', items: [{ t: t, d: d }] }) })
      .then(function (r) { return r.json(); }).then(function (j) {
        if (!j || !j.success) { box.innerHTML = 'Could not look up: ' + ((j && j.error) || 'error') + ' <button class="cf-btn" id="ycPickX">Close</button>'; document.getElementById('ycPickX').onclick = close; return; }
        var h = '<div style="font-weight:700;margin-bottom:6px">Pair this ' + (t > 0 ? 'pump fill' : 'card row') + ' (' + Number(j.ref.litres).toFixed(1) + ' L, ' + j.ref.day + ') with:</div>';
        if (!j.rows.length) h += '<div style="color:#5b6472">Nothing unpaired within 7 days.</div>';
        else { h += '<table style="border-collapse:collapse;width:100%"><tr style="text-align:left;color:#5b6472"><th>Date</th><th>Unit</th><th style="text-align:right">Litres</th><th style="text-align:right">Diff</th><th>' + (t > 0 ? 'Card place' : 'Driver') + '</th><th></th></tr>';
          j.rows.forEach(function (r) { var df = Number(r.litres) - Number(j.ref.litres);
            h += '<tr><td>' + r.day + '</td><td>' + (r.unit || '') + '</td><td style="text-align:right">' + Number(r.litres).toFixed(1) + '</td><td style="text-align:right;' + (Math.abs(df) > 1 ? 'color:#b23a2e;font-weight:700' : '') + '">' + (df > 0 ? '+' : '') + df.toFixed(1) + '</td><td>' + String(r.place || '').replace(/[<>&]/g, '') + '</td><td><button class="cf-btn pk" data-id="' + r.id + '">Pair</button></td></tr>'; });
          h += '</table>'; }
        h += '<div style="margin-top:8px"><button class="cf-btn" id="ycPickX">Cancel</button></div>'; box.innerHTML = h; document.getElementById('ycPickX').onclick = close;
        Array.prototype.forEach.call(box.querySelectorAll('.pk'), function (k) { k.onclick = function () {
          var id = +k.dataset.id, note = window.prompt('Note (optional), e.g. why these belong together:', ''); if (note === null) note = '';
          close(); send('link', [{ t: t > 0 ? t : id, d: t > 0 ? id : d, n: note.trim() }], function () { keepPlace(); location.reload(); }); }; });
      }).catch(function (e) { box.innerHTML = 'Could not reach the server: ' + e + ' <button class="cf-btn" id="ycPickX">Close</button>'; document.getElementById('ycPickX').onclick = close; });
  }
  function item(b) { return { t: +b.dataset.t, d: +b.dataset.d, s: b.dataset.s }; }
  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('.cf-btn[data-act]') : null; if (!b) return;
    if (b.dataset.act === 'reassign') {   // the fuel belongs to another unit (e.g. a card for one truck used on a broker truck)
      var u = window.prompt('Assign this fill (now unit ' + (b.dataset.cur || '?') + ') to which unit number?', b.dataset.u || ''); if (u === null || u.trim() === '') return;
      var n = window.prompt('Note (optional), e.g. why:', ''); if (n === null) n = '';
      send('reassign', [{ t: +b.dataset.t, u: u.trim(), n: n.trim() }], function () { keepPlace(); location.reload(); }); return;
    }
    if (b.dataset.act === 'unlink') { send('unlink', [{ t: +b.dataset.t, d: +b.dataset.d }], function () { keepPlace(); location.reload(); }); return; }
    if (b.dataset.act === 'match') { matchPicker(b); return; }
    if (b.dataset.act === 'unassign') { send('unassign', [{ t: +b.dataset.t }], function () { keepPlace(); location.reload(); }); return; }
    if (b.dataset.act === 'remove' && !window.confirm('Remove this fill from the check? The pump and card records are not changed.')) return;
    send(b.dataset.act, [item(b)], function () { keepPlace(); location.reload(); });
  });
  var cfAll = document.getElementById('cfAll');
  function showAll() {   // offer to confirm every unconfirmed fill still listed
    if (!cfAll || !det) return; var n = 0;
    Array.prototype.forEach.call(det.querySelectorAll('.cf-btn[data-act=confirm]'), function (b) { if (b.closest('tr').style.display !== 'none') n++; });
    cfAll.style.display = n > 1 ? '' : 'none'; cfAll.textContent = 'Confirm all ' + n + ' shown correct';
  }
  if (cfAll) { showAll(); cfAll.addEventListener('click', function () {
    var items = []; Array.prototype.forEach.call(det.querySelectorAll('.cf-btn[data-act=confirm]'), function (b) { if (b.closest('tr').style.display !== 'none') items.push(item(b)); });
    if (items.length && window.confirm('Confirm ' + items.length + ' fills as correct?')) send('confirm', items, function () { keepPlace(); location.reload(); });
  }); }
  var fq = document.getElementById('fQ'), tb = document.querySelector('#ycDetT tbody');
  if (fq) { fq.addEventListener('input', function () { if (!tb) return; var ws = fq.value.trim().toLowerCase().split(/\s+/).filter(Boolean); Array.prototype.forEach.call(tb.rows, function (r) { var s = r.textContent.toLowerCase(); r.style.display = ws.every(function (w) { return s.indexOf(w) >= 0; }) ? '' : 'none'; }); showAll(); }); fq.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); }); }
  if (ycSaved.m !== undefined && ycSaved.m === <?= json_encode($monthSel) ?>) {   // back from a confirm: put the search and scroll position back
    var q0 = document.getElementById('fQ'); if (q0 && ycSaved.q) { q0.value = ycSaved.q; q0.dispatchEvent(new Event('input')); }
    var back = function () { if (det) det.scrollTop = ycSaved.scroll || 0; }; back(); setTimeout(back, 120);
  }
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
