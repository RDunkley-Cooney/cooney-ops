<?php
/**
 * Fuel > Fuel Dashboard: the Data Check Overview look for fuel. A header with From / To, then one tile per Fuel page, each showing the same figures
 * (and counting them the same way) as the page it opens, plus an Overall fuel health tile. Read only (report_ro).
 *   Fuel Transactions  dbo.vFuelTransaction (Counted = 1)          Fuel Fill-ups       dbo.vPNetFuelFill (rise 20+ points, card file loaded for the month)
 *   Broker chargeback  dbo.FuelTaxData + dbo.FuelDetail by domicile          Fuel Reconciliation dbo.vFuelMonth (months the dates touch)
 *   Yard Fuel Check    dbo.vFuelYardMonthCheck (confirmations off)  Yard Tanks          dbo.vFuelTankInventory / vFuelTankUsage + the Belleville dips
 *   Yard Dips          dbo.vFuelYardDipDaily                        Fuel Pricing        dbo.FuelPrice against pricing/locations.php
 * The look (header, tile, pills, strip) is the Data Check one: dc_css() in it/deliveries/nav.php plus the tile rules below.
 */
$pageTitle = 'Overview';
$fdBuild = 'build 1865';   // shown in any error so a stale copy on the server is obvious
ini_set('max_execution_time', 120);
require __DIR__ . '/../../includes/functions.php';
require_page_access('fuel-dashboard');
require_once __DIR__ . '/../../includes/ui.php';
require_once __DIR__ . '/../../includes/fuel-table.php';        // ft_ci
require_once __DIR__ . '/../yard-dips/lib.php';                  // YD_TANK_CAPACITY_L, YD_TANK_COUNT
require_once __DIR__ . '/../../includes/fuel-shell.php';         // the Fuel menu (defined once) and the Data Check look (dc_css / dc_side)
$pdo = get_pdo();
$isDate = function ($s) { return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4)); };
$realToday = date('Y-m-d');
$to = $isDate($_GET['to'] ?? '') ? $_GET['to'] : $realToday;
$from = $isDate($_GET['from'] ?? '') ? $_GET['from'] : $to;      // default: Today
if ($from > $to) { $t = $from; $from = $to; $to = $t; }
$days = (int)round((strtotime($to) - strtotime($from)) / 86400) + 1; $multi = $days > 1;
$stN = max(7, min(14, $days)); $stFrom = date('Y-m-d', strtotime($to . ' -' . ($stN - 1) . ' days'));   // the small strip on a tile
$pr = [':a' => $from, ':b' => $to];
$errs = [];
$one = function (string $sql, array $p = []) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($p); $r = $st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); return $r; };
$hasCol = function (string $v, string $c) use ($pdo) { try { return (bool)$pdo->query("SELECT COL_LENGTH('$v', '$c')")->fetchColumn(); } catch (Throwable $e) { return false; } };
$ts = function ($v) {   // the SQL driver gives datetimes as 'Nov  1 2026 12:00:00:000AM'
    $v = trim((string)$v); if ($v === '') return false;
    if (preg_match('/^([A-Za-z]{3})[A-Za-z]*\.?\s+(\d{1,2}),?\s+(\d{4})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?(?::\d{3})?\s*([AP]M)?)?/i', $v, $m)) {
        $h = isset($m[4]) && $m[4] !== '' ? (int)$m[4] : 0; $ap = strtoupper($m[7] ?? ''); if ($ap === 'PM' && $h < 12) $h += 12; if ($ap === 'AM' && $h === 12) $h = 0;
        $t = strtotime($m[2] . ' ' . $m[1] . ' ' . $m[3]); return $t ? $t + $h * 3600 + (int)($m[5] ?? 0) * 60 + (int)($m[6] ?? 0) : false;
    }
    return strtotime(preg_replace('/:\d{3}(?=\s*[AP]M)/i', '', $v));
};
$ymd = function ($v) use ($ts) { $v = trim((string)$v); if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $v, $m)) return $m[1]; $t = $ts($v); return $t ? date('Y-m-d', $t) : ''; };
$fd = function ($s) { $t = strtotime((string)$s); return $t ? date('D, M j', $t) . (date('Y', $t) !== date('Y') ? ', ' . date('Y', $t) : '') : '-'; };
$n0 = function ($v) { return number_format((float)$v); };
$stripDays = []; for ($n = $stN - 1; $n >= 0; $n--) $stripDays[] = date('Y-m-d', strtotime($to . ' -' . $n . ' days'));
$tiles = [];   // [href, title, tone, pill, rows [label, value, tone], strip (day => ok|warn|bad) or null]
$hs = [];      // overall health: label => [good, total]
$latestTx = '';

// ---- 1. Fuel Transactions: counted rows, the page's default (no source / site / truck filter) ----
$tx = ['NC' => 0, 'L' => 0.0, 'A' => 0.0, 'Tr' => 0]; $txDay = [];
try {
    $r = $one("SELECT SUM(CASE WHEN Counted = 1 THEN 1 ELSE 0 END) AS NC, SUM(CASE WHEN Counted = 1 THEN Litres ELSE 0 END) AS L, SUM(CASE WHEN Counted = 1 THEN Amount ELSE 0 END) AS A,
        COUNT(DISTINCT CASE WHEN Counted = 1 AND Direction = 'Truck' THEN VehicleNumber END) AS Trucks FROM dbo.vFuelTransaction WHERE TransDate >= :a AND TransDate < DATEADD(day, 1, :b) AND Counted = 1", $pr);
    $tx = ['NC' => (int)($r[0]['NC'] ?? 0), 'L' => (float)($r[0]['L'] ?? 0), 'A' => (float)($r[0]['A'] ?? 0), 'Tr' => (int)($r[0]['Trucks'] ?? 0)];
    foreach ($one("SELECT CONVERT(varchar(10), TransDate, 23) AS D, COUNT(*) AS N FROM dbo.vFuelTransaction WHERE TransDate >= :a AND TransDate < DATEADD(day, 1, :b) AND Counted = 1 GROUP BY CONVERT(varchar(10), TransDate, 23)", [':a' => $stFrom, ':b' => $to]) as $x) $txDay[(string)$x['D']] = (int)$x['N'];
    $r = $one("SELECT CONVERT(varchar(10), MAX(TransDate), 23) AS D FROM dbo.vFuelTransaction WHERE Counted = 1"); $latestTx = (string)($r[0]['D'] ?? '');
} catch (Throwable $e) { $errs[] = 'Fuel Transactions (' . $fdBuild . '): ' . safe_err($e); }
$strip = []; foreach ($stripDays as $d) $strip[$d] = ($txDay[$d] ?? 0) > 0 ? 'ok' : (date('N', strtotime($d)) <= 5 ? 'warn' : 'none');
$tiles[] = [BASE_URL . '/fuel/transactions/?' . http_build_query(['r' => 'custom', 'from' => $from, 'to' => $to]), 'Fuel Transactions', $tx['NC'] > 0 ? 'ok' : 'na', $tx['NC'] > 0 ? '✓ ' . $n0($tx['NC']) . ' rows' : 'No rows', [
    ['Rows counted', $n0($tx['NC'])], ['Litres', $n0($tx['L'])], ['Amount', '$' . number_format($tx['A'], 2)], ['Cost per litre', $tx['L'] > 0 ? '$' . number_format($tx['A'] / $tx['L'], 4) : '-'], ['Trucks', $n0($tx['Tr'])]], $strip, 'fuel-transactions'];

// ---- 2. Fuel Fill-ups: rises of 20+ points; "no card purchase" only counts for a month whose card file is in ----
$fu = ['N' => 0, 'Tr' => 0, 'Un' => 0, 'Lo' => 0, 'L' => null, 'Avg' => null, 'Last' => '', 'CardTo' => '']; $fuDay = []; $fuOk = true;
try {
    $mc = $hasCol('dbo.vPNetFuelFill', 'AnyMatched') ? 'AnyMatched' : 'CardMatched';
    $loaded = []; foreach ($one("SELECT DISTINCT CONVERT(varchar(7), CardDate, 120) AS M FROM dbo.vPNetFuelFill WHERE CardDate IS NOT NULL") as $x) $loaded[(string)$x['M']] = 1;
    $w = "FillDate >= :a AND FillDate < DATEADD(day, 1, CAST(:b AS date)) AND RisePct >= 20";
    foreach ($one("SELECT CONVERT(varchar(7), LevelAfterAt, 120) AS M, COUNT(*) AS N, SUM(CASE WHEN $mc = 1 THEN 0 ELSE 1 END) AS Un, SUM(CASE WHEN WasLow = 1 THEN 1 ELSE 0 END) AS Lo FROM dbo.vPNetFuelFill WHERE $w GROUP BY CONVERT(varchar(7), LevelAfterAt, 120)", $pr) as $x) {
        $fu['N'] += (int)$x['N']; $fu['Lo'] += (int)$x['Lo']; if (isset($loaded[(string)$x['M']])) $fu['Un'] += (int)$x['Un'];
    }
    $r = $one("SELECT COUNT(DISTINCT VehicleNumber) AS T, SUM(EstLitres) AS L, AVG(CAST(RisePct AS float)) AS A, CONVERT(varchar(16), MAX(LevelAfterAt), 120) AS Lt FROM dbo.vPNetFuelFill WHERE $w", $pr); $fu['Tr'] = (int)($r[0]['T'] ?? 0);
    $fu['L'] = isset($r[0]['L']) && $r[0]['L'] !== null ? (float)$r[0]['L'] : null; $fu['Avg'] = isset($r[0]['A']) && $r[0]['A'] !== null ? (float)$r[0]['A'] : null; $fu['Last'] = (string)($r[0]['Lt'] ?? '');
    if ($loaded) $fu['CardTo'] = max(array_keys($loaded));
    foreach ($one("SELECT CONVERT(varchar(10), FillDate, 23) AS D, CONVERT(varchar(7), LevelAfterAt, 120) AS M, COUNT(*) AS N, SUM(CASE WHEN $mc = 1 THEN 0 ELSE 1 END) AS Un FROM dbo.vPNetFuelFill WHERE FillDate >= :a AND FillDate < DATEADD(day, 1, CAST(:b AS date)) AND RisePct >= 20 GROUP BY CONVERT(varchar(10), FillDate, 23), CONVERT(varchar(7), LevelAfterAt, 120)", [':a' => $stFrom, ':b' => $to]) as $x) {
        $d = (string)$x['D']; if (!isset($fuDay[$d])) $fuDay[$d] = ['N' => 0, 'Un' => 0]; $fuDay[$d]['N'] += (int)$x['N']; if (isset($loaded[(string)$x['M']])) $fuDay[$d]['Un'] += (int)$x['Un'];
    }
} catch (Throwable $e) { $fuOk = false; $errs[] = 'Fuel Fill-ups (' . $fdBuild . '): ' . safe_err($e); }
$strip = []; foreach ($stripDays as $d) $strip[$d] = empty($fuDay[$d]['N']) ? 'none' : ($fuDay[$d]['Un'] > 0 ? 'warn' : 'ok');
$tiles[] = [BASE_URL . '/fuel/fill-ups/?' . http_build_query(['r' => 'custom', 'from' => $from, 'to' => $to]), 'Fuel Fill-ups', $fu['Un'] > 0 ? 'bad' : ($fu['N'] > 0 ? 'ok' : 'na'), $fu['Un'] > 0 ? $fu['Un'] . ' no purchase' : ($fu['N'] > 0 ? '✓ All matched' : 'No fill-ups'), [
    ['Fill-ups', $n0($fu['N'])], ['Trucks', $n0($fu['Tr'])], ['No card purchase', $n0($fu['Un']), 'bad'], ['Started low (25% or less)', $n0($fu['Lo'])],
    ['Estimated litres', $fu['L'] === null ? '-' : '~' . $n0($fu['L'])], ['Average fill (tank points)', $fu['Avg'] === null ? '-' : number_format($fu['Avg'], 0) . ' pts'],
    ['Latest fill', $fu['Last'] !== '' ? date('M j, g:i A', strtotime($fu['Last'])) : '-'], ['Card data to', $fu['CardTo'] !== '' ? date('M Y', strtotime($fu['CardTo'] . '-01')) : 'none']], $strip, 'fuel-fillups'];
if ($fuOk && $fu['N'] > 0) $hs['Fill-ups with a purchase'] = [$fu['N'] - $fu['Un'], $fu['N']];

// ---- 3. Broker chargeback by terminal: the Broker Chargeback page's figures for the months the dates touch, grouped by the unit's domicile ----
$cbT = []; $cbUnits = []; $cbOk = true;
$cbFrom = "FROM " . fuel_tax_src() . " t JOIN dbo.VehicleAssetInfo va ON va.Number = t.VehicleNumber AND va.Owned = 'Broker'
    OUTER APPLY (
        SELECT SUM(CASE WHEN flx.SupplierType = 'External' THEN fd.Litres * pr.BrokerCardlock ELSE fd.Litres * pr.BrokerYard END) AS Owed,
            SUM(CASE WHEN flx.SupplierType = 'External' THEN COALESCE(NULLIF(fd.TotalCost, 0), fd.Litres * COALESCE(NULLIF(fd.CostPerLitre, 0), pr.FCAPrice))
                 ELSE fd.Litres * (CASE WHEN COALESCE(NULLIF(LTRIM(RTRIM(flx.StandardName)), ''), fd.Location) LIKE '%Belleville%' THEN pr.BellevilleYard
                       WHEN COALESCE(NULLIF(LTRIM(RTRIM(flx.StandardName)), ''), fd.Location) LIKE '%Bran%ford%' THEN pr.BrantfordYard
                       ELSE COALESCE(pr.BellevilleYard, pr.BrantfordYard) END) END) AS Company
        FROM " . fuel_detail_src() . " fd LEFT JOIN dbo.FuelLocationXref flx ON flx.RawName = fd.Location
        OUTER APPLY (SELECT (SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Broker Yard' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC) AS BrokerYard,
            (SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Broker Cardlock' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC) AS BrokerCardlock,
            (SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Branford Yard' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC) AS BrantfordYard,
            (SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Belleville Yard' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC) AS BellevilleYard,
            (SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'FCA Monthly' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC) AS FCAPrice) pr
        WHERE fd.VehicleNumber = t.VehicleNumber AND fd.PurchaseDate >= t.PeriodStartDate AND fd.PurchaseDate <= t.PeriodEndDate
    ) bc";
$cbFsc = "OUTER APPLY (SELECT SUM(o.[Fuel Surcharge]) AS Fsc FROM [DBA].[dbo].[OrdersReporting] o WHERE o.[Order Status] = 'CMP'
        AND LTRIM(RTRIM(o.[Delivery Tractor])) IN (CAST(t.VehicleNumber AS varchar(20)), CAST(t.VehicleNumber AS varchar(20)) + 'T')
        AND o.[Delivery Date Only] >= t.PeriodStartDate AND o.[Delivery Date Only] < DATEADD(day, 1, t.PeriodEndDate)) oc";
$cbDomOk = $hasCol('dbo.VehicleAssetInfo', 'Domicile');
$cbPr = [':a' => date('Y-01-01'), ':b' => date('Y-m-d')];   // this year to date, like the Broker Chargeback page's default: fuel tax months land after the month ends, so a few days (or today) would show nothing
$cbWhere = "WHERE t.PeriodStartDate <= :b AND t.PeriodEndDate >= :a";
$cbRows = [];
try {
    try { $cbRows = $one("SELECT " . ($cbDomOk ? "va.Domicile" : "CAST(NULL AS varchar(50))") . " AS Dom, t.VehicleNumber AS V, bc.Owed, bc.Company, oc.Fsc $cbFrom $cbFsc $cbWhere", $cbPr); }
    catch (Throwable $e) { $cbRows = $one("SELECT " . ($cbDomOk ? "va.Domicile" : "CAST(NULL AS varchar(50))") . " AS Dom, t.VehicleNumber AS V, bc.Owed, bc.Company, CAST(NULL AS float) AS Fsc $cbFrom $cbWhere", $cbPr); }
} catch (Throwable $e) { $cbOk = false; $errs[] = 'Broker chargeback by terminal (' . $fdBuild . '): ' . safe_err($e); }
foreach ($cbRows as $r) {
    $k = trim((string)($r['Dom'] ?? '')); if ($k === '') $k = 'No terminal';
    if (!isset($cbT[$k])) $cbT[$k] = ['Owed' => 0.0, 'Fsc' => 0.0, 'Co' => 0.0, 'U' => []];
    $cbT[$k]['Owed'] += (float)$r['Owed']; $cbT[$k]['Fsc'] += (float)$r['Fsc']; $cbT[$k]['Co'] += (float)$r['Company']; $cbT[$k]['U'][(string)$r['V']] = 1; $cbUnits[(string)$r['V']] = 1;
}
uksort($cbT, function ($x, $y) use ($cbT) { return ($x === 'No terminal') - ($y === 'No terminal') ?: strcmp($x, $y); });
$cbDiffAll = 0.0; $cbOwedAll = 0.0; $cbNeg = 0; $cbRowsT = [['Broker units', $n0(count($cbUnits))]];
$mny = function ($v) { return ($v < 0 ? '-' : '') . '$' . number_format(abs($v), 0); };
foreach ($cbT as $k => $o) {
    $diff = $o['Owed'] + $o['Fsc'] - $o['Co']; $cbDiffAll += $diff; $cbOwedAll += $o['Owed'] + $o['Fsc']; if ($diff < 0) $cbNeg++;
    $cbRowsT[] = [$k . ' (' . count($o['U']) . ')', $mny($o['Owed'] + $o['Fsc']) . ' / ' . ($diff >= 0 ? '+' : '') . $mny($diff), $diff < 0 ? 'bad' : ''];
}
$cbRowsT = array_slice($cbRowsT, 0, 5);
if (count($cbT) > 1 || $cbT) $cbRowsT[] = ['Total difference', ($cbDiffAll >= 0 ? '+' : '') . $mny($cbDiffAll), $cbDiffAll < 0 ? 'bad' : 'ok'];
$tiles[] = [BASE_URL . '/fuel/broker-chargeback/', 'Chargeback by terminal', !$cbT ? 'na' : ($cbDiffAll < 0 ? 'warn' : 'ok'), !$cbT ? 'No data' : ($cbDiffAll < 0 ? $mny($cbDiffAll) . ' short' : '✓ Covers cost'), $cbRowsT, null, 'fuel-broker-chargeback'];

// ---- 4. Fuel Reconciliation: the months the dates touch (dbo.vFuelMonth) ----
$rc = ['M' => 0, 'Open' => 0, 'Rev' => 0, 'MRev' => 0]; $rcOk = true;
try {
    foreach ($one("SELECT * FROM dbo.vFuelMonth WHERE MonthStart >= DATEADD(month, DATEDIFF(month, 0, :a), 0) AND MonthStart < DATEADD(month, 1, DATEADD(month, DATEDIFF(month, 0, :b), 0))", $pr) as $r) {
        $rc['M']++; $sk = ft_ci($r, 'Status'); if ((string)($sk ? $r[$sk] : '') !== 'Closed') $rc['Open']++;
        $rk = ft_ci($r, 'ToReview'); $rv = (int)($rk ? $r[$rk] : 0); $rc['Rev'] += $rv; if ($rv > 0) $rc['MRev']++;
    }
} catch (Throwable $e) { $rcOk = false; $errs[] = 'Fuel Reconciliation (' . $fdBuild . '): ' . safe_err($e); }
$tiles[] = [BASE_URL . '/fuel/reconciliation/?' . http_build_query(['r' => 'custom', 'from' => $from, 'to' => $to]), 'Fuel Reconciliation', $rc['M'] === 0 ? 'na' : ($rc['Rev'] > 0 ? 'warn' : 'ok'), $rc['M'] === 0 ? 'No months' : ($rc['Rev'] > 0 ? $n0($rc['Rev']) . ' to review' : '✓ Nothing to review'), [
    ['Months', (string)$rc['M']], ['Not closed', (string)$rc['Open']], ['To review', $n0($rc['Rev']), 'warn']], null, 'fuel-reconciliation'];
if ($rcOk && $rc['M'] > 0) $hs['Months with nothing to review'] = [$rc['M'] - $rc['MRev'], $rc['M']];

// ---- 5. Yard Fuel Check: month and product rows from dbo.vFuelYardMonthCheck, less the fills marked confirmed correct ----
$yc = ['M' => 0, 'Diff' => 0, 'Qty' => 0, 'NoCard' => 0, 'NoPump' => 0]; $ycOk = true;
$val = function ($r, $names) { foreach ((array)$names as $n) foreach ($r as $k => $v) if (strcasecmp($k, $n) === 0) return $v; return null; };
$mv = function ($r) use ($val) { $v = $val($r, ['MonthStart', 'Month', 'MonthDate']); return $v !== null ? $v : reset($r); };
try {
    $cf = sys_get_temp_dir() . '/intranet_yardcheck_months.json';   // the Yard Fuel Check page keeps the same 5-minute copy
    if (is_file($cf) && filemtime($cf) > time() - 300 && ($cj = json_decode((string)file_get_contents($cf), true)) && is_array($cj)) $sum = $cj;
    else { $sum = $pdo->query("SELECT * FROM dbo.vFuelYardMonthCheck ORDER BY 1 DESC")->fetchAll(PDO::FETCH_ASSOC); @file_put_contents($cf, json_encode($sum), LOCK_EX); }
    try {
        if ((int)$pdo->query("SELECT COUNT(*) FROM dbo.FuelYardConfirm")->fetchColumn() > 0) {
            $cn = [];
            foreach ($pdo->query("SELECT d.MonthStart, d.ProductType, d.MatchStatus, COUNT(*) AS N FROM dbo.FuelYardConfirm c JOIN dbo.vFuelYardMatchDetail d ON ISNULL(d.FuelYardTransID, 0) = c.FuelYardTransID AND ISNULL(d.FuelDetailID, 0) = c.FuelDetailID
                WHERE d.MatchStatus IN ('Qty differs', 'No card row', 'No pump row') GROUP BY d.MonthStart, d.ProductType, d.MatchStatus")->fetchAll(PDO::FETCH_ASSOC) as $r) $cn[$ymd($r['MonthStart']) . '|' . $r['ProductType']][$r['MatchStatus']] = (int)$r['N'];
            $colOf = ['Qty differs' => 'QtyDiffers', 'No card row' => 'NoCardRow', 'No pump row' => 'NoPumpRow'];
            foreach ($sum as $i => $r) { $key = $ymd($mv($r)) . '|' . $val($r, ['ProductType', 'Product']); foreach ($cn[$key] ?? [] as $stt => $n) foreach ($r as $k => $v) if (strcasecmp($k, $colOf[$stt]) === 0) $sum[$i][$k] = max(0, (int)$v - $n); }
        }
    } catch (Throwable $e2) { }
    $y1 = substr($from, 0, 7); $y2 = substr($to, 0, 7); $months = [];
    foreach ($sum as $r) {
        $ym = substr($ymd($mv($r)), 0, 7); if ($ym !== '' && ($ym < $y1 || $ym > $y2)) continue;
        $q1 = (int)$val($r, 'QtyDiffers'); $q2 = (int)$val($r, 'NoCardRow'); $q3 = (int)$val($r, 'NoPumpRow');
        if ($q1 + $q2 + $q3 > 0) $yc['Diff']++; $yc['Qty'] += $q1; $yc['NoCard'] += $q2; $yc['NoPump'] += $q3; $months[$ymd($mv($r))] = 1;
    }
    $yc['M'] = count($months);
} catch (Throwable $e) { $ycOk = false; $errs[] = 'Yard Fuel Check (' . $fdBuild . '): ' . safe_err($e); }
$tiles[] = [BASE_URL . '/fuel/yard-check/?' . http_build_query(['r' => 'custom', 'from' => $from, 'to' => $to]), 'Yard Fuel Check', $yc['M'] === 0 ? 'na' : ($yc['Diff'] > 0 ? 'bad' : 'ok'), $yc['M'] === 0 ? 'No months' : ($yc['Diff'] > 0 ? $yc['Diff'] . ($yc['Diff'] === 1 ? ' month differs' : ' months differ') : '✓ Months agree'), [
    ['Months', (string)$yc['M']], ['Months with differences', (string)$yc['Diff'], 'bad'], ['Qty differs', $n0($yc['Qty']), 'bad'], ['No card row', $n0($yc['NoCard']), 'bad'], ['No pump row', $n0($yc['NoPump']), 'bad']], null, 'fuel-yard-check'];
if ($ycOk && $yc['M'] > 0) $hs['Yard months without differences'] = [$yc['M'] - $yc['Diff'], $yc['M']];

// ---- 6. Yard Tanks and 7. Yard Dips: the latest tank monitor reading per tank, and Belleville's two tanks from the hand dips (as the Yard Tanks page adds them up) ----
$ytM = ['Net' => 0.0, 'Cap' => 0.0, 'Gross' => 0.0, 'Min' => null, 'N' => 0]; $ytD = ['Net' => null, 'Cap' => 0.0, 'Gross' => 0.0, 'Dl' => null]; $ytUse = ['U' => null, 'D' => null, 'N' => null]; $bAvg = null; $yt = ['Tanks' => 0, 'Net' => 0.0, 'Cap' => 0.0, 'Gross' => 0.0, 'Old' => 0, 'Water' => 0, 'Min' => null]; $ytOk = true; $dipAll = []; $lastDip = null;
try {
    $tanks = $one("SELECT * FROM (SELECT *, ROW_NUMBER() OVER (PARTITION BY Site, TankName ORDER BY ReadingTime DESC) AS rn FROM dbo.vFuelTankInventory) x WHERE rn = 1 ORDER BY Site, TankName");
    $avgDay = []; foreach ($one("SELECT Site, TankName, SUM(UsedNetL) AS U, SUM(Hours) AS H FROM dbo.vFuelTankUsage WHERE ToTime >= :f GROUP BY Site, TankName", [':f' => date('Y-m-d', strtotime('-14 days'))]) as $r) if ((float)$r['H'] > 0) $avgDay[trim((string)$r['Site']) . '|' . trim((string)$r['TankName'])] = (float)$r['U'] / ((float)$r['H'] / 24);
    $ur = $one("SELECT SUM(UsedNetL) AS U, SUM(DeliveredNetL) AS D, SUM(Deliveries) AS N FROM dbo.vFuelTankUsage WHERE ToTime >= :f AND ToTime < :t", [':f' => $from, ':t' => date('Y-m-d', strtotime($to . ' +1 day'))]);
    if (isset($ur[0]) && $ur[0]['U'] !== null) $ytUse = ['U' => (float)$ur[0]['U'], 'D' => (float)$ur[0]['D'], 'N' => (int)$ur[0]['N']];
    foreach ($tanks as $r) {
        $key = trim((string)$r['Site']) . '|' . trim((string)$r['TankName']); $rt = $ts($r['ReadingTime']); $net = (float)$r['NetL'];
        $yt['Tanks']++; $yt['Net'] += $net; $yt['Cap'] += (float)$r['CapacityL']; $yt['Gross'] += (float)$r['GrossL']; $ytM['N']++; $ytM['Net'] += $net; $ytM['Cap'] += (float)$r['CapacityL']; $ytM['Gross'] += (float)$r['GrossL'];
        if (!$rt || $rt < strtotime('-2 days')) $yt['Old']++; if ((float)$r['WaterL'] > 0) $yt['Water']++;
        $dl = isset($avgDay[$key]) && $avgDay[$key] > 0 ? $net / $avgDay[$key] : null; if ($dl !== null && ($yt['Min'] === null || $dl < $yt['Min'])) $yt['Min'] = $dl; if ($dl !== null && ($ytM['Min'] === null || $dl < $ytM['Min'])) $ytM['Min'] = $dl;
    }
} catch (Throwable $e) { $ytOk = false; $errs[] = 'Yard Tanks (' . $fdBuild . '): ' . safe_err($e); }
try {
    $dsel = "SELECT CONVERT(varchar(10), DipDate, 120) AS D, TanksKeyed, TotalL FROM dbo.vFuelYardDipDaily WHERE Site = 'Belleville' ORDER BY DipDate";
    $dipAll = $one($dsel);
    foreach (array_reverse($dipAll) as $r) if ((int)$r['TanksKeyed'] === 2) { $lastDip = $r; break; }
    if ($lastDip) {
        $bAvg = null; $r = $one("SELECT SUM(Litres) AS S FROM " . fuel_pump_src() . " WHERE UPPER(LTRIM(RTRIM(Site))) LIKE 'BELLE%' AND ProductType = 'Diesel' AND TransDate >= DATEADD(day, -14, CAST(GETDATE() AS date)) AND TransDate < CAST(GETDATE() AS date)");
        if (isset($r[0]['S']) && (float)$r[0]['S'] > 0) $bAvg = (float)$r[0]['S'] / 14;
        $bG = (float)$lastDip['TotalL']; $yt['Tanks'] += YD_TANK_COUNT; $yt['Net'] += $bG; $yt['Gross'] += $bG; $yt['Cap'] += YD_TANK_CAPACITY_L * YD_TANK_COUNT;
        $ytD = ['Net' => $bG, 'Cap' => YD_TANK_CAPACITY_L * YD_TANK_COUNT, 'Gross' => $bG, 'Dl' => $bAvg ? $bG / $bAvg : null]; $bDl = $bAvg ? $bG / $bAvg : null; if ($bDl !== null && ($yt['Min'] === null || $bDl < $yt['Min'])) $yt['Min'] = $bDl;
        if (strtotime($lastDip['D']) < strtotime('-2 days')) $yt['Old']++;
    }
} catch (Throwable $e) { $errs[] = 'Yard Dips (' . $fdBuild . '): ' . safe_err($e); }
$ytFlags = $yt['Water'] + ($yt['Min'] !== null && $yt['Min'] < 5 ? 1 : 0);
$ytPct = function ($g, $c) use ($n0) { return $c > 0 ? number_format($g / $c * 100, 0) . '%' : '-'; };
$ytDl = function ($d) { return $d === null ? '-' : number_format($d, 1); };
$tiles[] = [BASE_URL . '/fuel/yard-tanks/?' . http_build_query(['r' => 'custom', 'from' => $from, 'to' => $to]), 'Yard Tanks', $yt['Tanks'] === 0 ? 'na' : ($ytFlags > 0 ? 'bad' : 'ok'), $yt['Tanks'] === 0 ? 'No tanks' : ($ytFlags > 0 ? $ytFlags . ' flagged' : '✓ Levels fine'), [
    ['Belleville litres (dips)', $ytD['Net'] === null ? '-' : $n0($ytD['Net'])], ['Belleville capacity (L)', $ytD['Cap'] > 0 ? $n0($ytD['Cap']) : '-'], ['Belleville full', $ytPct($ytD['Gross'], $ytD['Cap'])], ['Belleville days left', $ytDl($ytD['Dl']), $ytD['Dl'] !== null && $ytD['Dl'] < 5 ? 'bad' : ''],
    ['Brantford litres (net)', $ytM['N'] ? $n0($ytM['Net']) : '-'], ['Brantford full', $ytPct($ytM['Gross'], $ytM['Cap'])], ['Brantford days left', $ytDl($ytM['Min']), $ytM['Min'] !== null && $ytM['Min'] < 5 ? 'bad' : ''],
    ['Brantford used in dates (L)', $ytUse['U'] === null ? '-' : $n0($ytUse['U'])], ['Brantford delivered in dates (L)', $ytUse['D'] === null ? '-' : $n0($ytUse['D'])],
    ['Brantford tanks with water', (string)$yt['Water'], 'bad']], null, 'fuel-yard-tanks'];
$yi = count($tiles) - 1; foreach ($tiles[$yi][4] as $ri => $rw) $tiles[$yi][4][$ri] = [$rw[0], $rw[1], $rw[2] ?? '', $ri < 4 ? 'bel' : 'bra'];
if ($ytOk && $yt['Tanks'] > 0) $hs['Tanks without a flag'] = [max(0, $yt['Tanks'] - $yt['Old'] - $yt['Water']), $yt['Tanks']];

$lastD = $dipAll ? end($dipAll) : null; $dipDays = $lastD ? (int)floor((strtotime($realToday) - strtotime($lastD['D'])) / 86400) : null; $dipIn = 0;
foreach ($dipAll as $r) if ($r['D'] >= $from && $r['D'] <= $to) $dipIn++;
$dipOld = $lastD && strtotime($lastD['D']) < strtotime('-2 days');
$dipFull = null; $dipChg = null; $dipLeft = null;
if ($lastDip) {
    $dipFull = YD_TANK_CAPACITY_L * YD_TANK_COUNT > 0 ? (float)$lastDip['TotalL'] / (YD_TANK_CAPACITY_L * YD_TANK_COUNT) * 100 : null;
    $prevDip = null; foreach ($dipAll as $r) { if ($r['D'] >= $lastDip['D']) break; if ((int)$r['TanksKeyed'] === 2) $prevDip = $r; }
    if ($prevDip) $dipChg = (float)$lastDip['TotalL'] - (float)$prevDip['TotalL'];
    if ($bAvg) $dipLeft = (float)$lastDip['TotalL'] / $bAvg;
}
// Brantford has no dips: its daily tank inventory file gives each tank's net litres (the last reading of each day is used)
$bt = ['D' => '', 'c' => null, 'pct' => null, 'ch' => null, 'left' => null, 'old' => false, 'days' => null];
try {
    $dayT = [];
    foreach ($one("SELECT TankName, CONVERT(varchar(19), ReadingTime, 120) AS RT, NetL, GrossL, CapacityL FROM dbo.vFuelTankInventory WHERE UPPER(LTRIM(RTRIM(Site))) LIKE 'BRA%' AND UPPER(TankName) NOT LIKE '%DEF%' AND ReadingTime >= DATEADD(day, -10, CAST(:t AS date)) ORDER BY ReadingTime", [':t' => $realToday]) as $r) {
        $t = isset($r['RT']) ? strtotime((string)$r['RT']) : false; if (!$t) continue; $dayT[date('Y-m-d', $t)][trim((string)$r['TankName'])] = [(float)$r['NetL'], (float)$r['GrossL'], (float)$r['CapacityL']];
    }
    if ($dayT) {
        ksort($dayT); $nT = 0; foreach ($dayT as $tk) $nT = max($nT, count($tk));
        $sumDay = function ($tk) { $c = 0.0; $g = 0.0; $cp = 0.0; foreach ($tk as $x) { $c += $x[0]; $g += $x[1]; $cp += $x[2]; } return [$c, $g, $cp]; };
        $lastDay = array_key_last($dayT); [$bc, $bg, $bcap] = $sumDay($dayT[$lastDay]); $bt['D'] = $lastDay; $bt['c'] = $bc; $bt['pct'] = $bcap > 0 ? $bg / $bcap * 100 : null;
        $bt['days'] = (int)floor((strtotime($realToday) - strtotime($lastDay)) / 86400); $bt['old'] = $bt['days'] > 2;
        $prevKeys = array_filter(array_keys($dayT), function ($d) use ($lastDay, $dayT, $nT) { return $d < $lastDay && count($dayT[$d]) === $nT; });
        if ($prevKeys && count($dayT[$lastDay]) === $nT) { [$pc] = $sumDay($dayT[max($prevKeys)]); $bt['ch'] = $bc - $pc; }
        $r = $one("SELECT SUM(Litres) AS S FROM " . fuel_pump_src() . " WHERE UPPER(LTRIM(RTRIM(Site))) LIKE 'BRA%' AND ProductType = 'Diesel' AND TransDate >= DATEADD(day, -14, CAST(GETDATE() AS date)) AND TransDate < CAST(GETDATE() AS date)");
        if (isset($r[0]['S']) && (float)$r[0]['S'] > 0) $bt['left'] = $bc / ((float)$r[0]['S'] / 14);
    }
} catch (Throwable $e) { $errs[] = 'Yard Dips, Brantford (' . $fdBuild . '): ' . safe_err($e); }
$tiles[] = [BASE_URL . '/fuel/yard-dips/', 'Yard Dips', (!$lastD && $bt['D'] === '') ? 'na' : (($dipOld || $bt['old']) ? 'warn' : 'ok'), (!$lastD && $bt['D'] === '') ? 'No data' : ($dipOld ? 'Dip ' . $dipDays . ' days old' : ($bt['old'] ? 'Brantford file ' . $bt['days'] . ' days old' : '✓ Up to date')), [
    ['Belleville: last dip', $lastD ? $fd($lastD['D']) . ($dipOld ? ' (' . $dipDays . ' d ago)' : '') : '-', $dipOld ? 'warn' : ''], ['Combined litres', !$lastD ? '-' : ((int)$lastD['TanksKeyed'] < 2 ? 'only 1 tank' : $n0($lastD['TotalL']))], ['Full', $dipFull === null ? '-' : number_format($dipFull, 0) . '%'], ['Change since previous dip', $dipChg === null ? '-' : ($dipChg > 0 ? '+' : '') . $n0($dipChg) . ' L'], ['Days left', $dipLeft === null ? '-' : number_format($dipLeft, 1), $dipLeft !== null && $dipLeft < 5 ? 'bad' : ''],
    ['Brantford: latest reading', $bt['D'] !== '' ? $fd($bt['D']) : '-', $bt['old'] ? 'warn' : ''], ['Litres', $bt['c'] === null ? '-' : $n0($bt['c'])], ['Full', $bt['pct'] === null ? '-' : number_format($bt['pct'], 0) . '%'], ['Change since previous day', $bt['ch'] === null ? '-' : (round($bt['ch']) > 0 ? '+' : '') . $n0($bt['ch']) . ' L'], ['Days left', $bt['left'] === null ? '-' : number_format($bt['left'], 1), $bt['left'] !== null && $bt['left'] < 5 ? 'bad' : '']], null, 'fuel-yard-dips'];
$yi = count($tiles) - 1; foreach ($tiles[$yi][4] as $ri => $rw) $tiles[$yi][4][$ri] = [$rw[0], $rw[1], $rw[2] ?? '', $ri < 5 ? 'bel' : 'bra'];   // the first five rows are Belleville's, the rest Brantford's
if ($lastD) $hs['Yard dips up to date'] = [$dipOld ? 0 : 1, 1];

// ---- 8. Fuel Pricing: a price row runs until the next row for the same location starts; "current" is the latest start on or before today ----
$fp = ['Loc' => 0, 'Priced' => 0, 'Latest' => '', 'Up' => 0, 'N' => 0, 'InRange' => 0]; $fpPrice = []; $fpOk = true;
try {
    $locs = require __DIR__ . '/../pricing/locations.php'; $fp['Loc'] = count($locs); $cur = [];
    foreach ($one("SELECT Location, CONVERT(varchar(10), StartDate, 120) AS S, Price FROM dbo.FuelPrice") as $r) {
        $fp['N']++; if ($r['S'] >= $from && $r['S'] <= $to) $fp['InRange']++;
        if ($r['S'] > $realToday) { $fp['Up']++; continue; }
        if (!isset($cur[$r['Location']]) || $r['S'] > $cur[$r['Location']]) { $cur[$r['Location']] = (string)$r['S']; $fpPrice[$r['Location']] = (float)$r['Price']; }
        if ($r['S'] > $fp['Latest']) $fp['Latest'] = (string)$r['S'];
    }
    foreach ($locs as $l) if (isset($cur[$l])) $fp['Priced']++;
} catch (Throwable $e) { $fpOk = false; $errs[] = 'Fuel Pricing (' . $fdBuild . '): ' . safe_err($e); }
$fpGap = $fp['Loc'] - $fp['Priced'];
$tiles[] = [BASE_URL . '/fuel/pricing/', 'Fuel Pricing', $fp['Loc'] === 0 ? 'na' : ($fpGap > 0 ? 'warn' : 'ok'), $fp['Loc'] === 0 ? 'No data' : ($fpGap > 0 ? $fpGap . ' unpriced' : '✓ All priced'), [
    ['Locations with a current price', $fp['Priced'] . ' of ' . $fp['Loc']], ['Locations without one', (string)$fpGap, 'warn'], ['Latest price starts', $fp['Latest'] !== '' ? $fd($fp['Latest']) : '-'], ['Upcoming changes', (string)$fp['Up']], ['Prices on file', (string)$fp['N']], ['Changes in these dates', (string)$fp['InRange']],
    ['Days since latest change', $fp['Latest'] !== '' ? (string)max(0, (int)floor((strtotime($realToday) - strtotime($fp['Latest'])) / 86400)) : '-'],
    ['Highest current price', $fpPrice ? '$' . number_format(max($fpPrice), 4) . ' ' . array_search(max($fpPrice), $fpPrice) : '-'], ['Lowest current price', $fpPrice ? '$' . number_format(min($fpPrice), 4) . ' ' . array_search(min($fpPrice), $fpPrice) : '-']], null, 'fuel-pricing'];
if ($fpOk && $fp['Loc'] > 0) $hs['Locations with a current price'] = [$fp['Priced'], $fp['Loc']];

// ---- Overall fuel health: the average of the shares above that have data (no judgement of its own) ----
$hsFr = []; foreach ($hs as $l0 => [$g0, $t0]) if ($t0 > 0) $hsFr[$l0] = max(0, min(1, $g0 / $t0));
$hsScore = $hsFr ? (int)round(array_sum($hsFr) / count($hsFr) * 100) : 0; $hsTone = !$hsFr ? 'na' : ($hsScore >= 90 ? 'ok' : ($hsScore >= 60 ? 'warn' : 'bad'));
asort($hsFr);   // weakest first, so the rows shown are the ones pulling the score down
$hsRows = [['Score', $hsScore . ' / 100']]; foreach ($hsFr as $l0 => $f0) { $pc0 = (int)floor($f0 * 100); $hsRows[] = [$l0, $pc0 . '%', $pc0 >= 90 ? 'ok' : ($pc0 >= 60 ? 'warn' : 'bad')]; }
$hsRows = array_slice($hsRows, 0, 6);
array_unshift($tiles, ['', 'Overall fuel health', $hsTone, !$hsFr ? 'No data' : ($hsTone === 'ok' ? '✓ Healthy' : ($hsTone === 'warn' ? 'Fair' : 'Poor')), $hsRows, null, '']);

$self = BASE_URL . '/fuel/dashboard/';
$breadcrumb = '<a href="' . BASE_URL . '/fuel/">Fuel Reporting</a> / Overview';
require __DIR__ . '/../../includes/header.php';
$ctl = '<form method="get" id="fxForm" class="dbx-ctl"><label>From <input type="date" name="from" value="' . h($from) . '" max="' . h($realToday) . '" class="month-select" style="padding:2px 6px"></label><label>To <input type="date" name="to" value="' . h($to) . '" max="' . h($realToday) . '" class="month-select" style="padding:2px 6px">' . ($to !== $realToday || $from !== $realToday ? ' <a class="bp-link" href="' . h($self) . '">Today</a>' : '') . '</label></form>';
?>
<div class="pp-full"></div>
<?php dc_css(); ?>
<style>
.dbx-body { padding: 8px 12px 14px; display: flex; flex-direction: column; gap: 8px; }
#db.dbx-fit { height: var(--dbh, auto); overflow: hidden; }
#db.dbx-fit > * { flex: none; } #db.dbx-fit > .dbx-grid { flex: 1 1 0; min-height: 0; }
.dbx-pill { font-size: 11px; font-weight: 700; padding: 1px 8px; border-radius: 9px; white-space: nowrap; display: inline-block; } .dbx-pill.bad { background: #f6cfc9; color: #8f2a20; } .dbx-pill.warn { background: #fbeabd; color: #7a5300; } .dbx-pill.ok { background: #cfe9d8; color: #1f5f3a; }
.dbx-strip { display: grid; grid-template-columns: repeat(15, minmax(0, 1fr)); gap: 2px; } .dbx-strip i { display: block; width: auto; min-width: 0; height: 14px; margin: 0; padding: 0; border: 0; border-radius: 2px; background: #e3e7ee; font-style: normal; } .dbx-strip i.ok { background: #5cbd85; } .dbx-strip i.warn { background: #f0c040; } .dbx-strip i.bad { background: #e0604f; }
.dbx-head { background: var(--panel, #fff); border: 1px solid var(--line, #e1e6ef); border-radius: 10px; padding: 0 16px; box-sizing: border-box; height: 52px; min-height: 52px; flex-wrap: nowrap; } .dbx-head h2 small { font-size: 13px; font-weight: 500; color: var(--ink-soft); margin-left: 6px; } .dbx-ctl { display: flex; gap: 10px; margin: 0; } .dbx-ctl label { font-size: 11px; color: var(--ink-soft); display: flex; align-items: center; gap: 5px; } .dbx-ctl select { font-size: 12px; padding: 3px 6px; }
.dbx-head { display: flex; align-items: center; gap: 12px; flex-wrap: nowrap; } .dbx-head .dbx-ctl { margin-left: auto; } .dbx-head h2 { margin: 0 !important; padding: 0 !important; border: 0 !important; font-size: 18px; line-height: 1.2; } .dbx-head h2::before, .dbx-head h2::after { display: none !important; } .dbx-ttl { display: flex; align-items: baseline; gap: 12px; min-width: 0; } .dbx-head h2 { display: flex !important; align-items: baseline; gap: 8px; } .dbx-head h2 small { margin: 0 !important; line-height: 1.2; } .dbx-head > .dim { line-height: 1.2; } .dbx-hist { background: #fdf0d3; border: 1px solid #e8cf8f; color: #8a5a00; border-radius: 8px; padding: 6px 12px; font-size: 12px; } .dbx-head .dbx-pill { font-size: 12px; padding: 3px 11px; }
.dbx-menu { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; } @media (max-width: 1100px) { .dbx-menu { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
.dbx-mt { margin: 0 !important; align-self: stretch; box-sizing: border-box; display: flex; flex-direction: column; gap: 5px; text-decoration: none; color: inherit; background: #fff; border: 1px solid var(--line); border-radius: 8px; padding: 8px 12px 10px; box-shadow: 0 1px 3px rgba(20,40,70,.08); }
.dbx-mt:hover { box-shadow: 0 3px 10px rgba(20,40,70,.16); border-color: var(--accent); } div.dbx-mt:hover { box-shadow: 0 1px 3px rgba(20,40,70,.08); border-color: var(--line); }
#db.dbx-fit > .dbx-menu { flex: 1 1 0; min-height: 0; grid-template-rows: repeat(3, minmax(0, 1fr)); } #db.dbx-fit .dbx-mt { min-height: 0; overflow: hidden; }
.dbx-mt .hd { display: flex; justify-content: space-between; align-items: center; gap: 8px; } .dbx-mt .t { font-size: 12px; font-weight: 700; color: var(--ink-soft); text-transform: uppercase; letter-spacing: .04em; }
.dbx-mt .ch { display: flex; gap: 4px; flex-wrap: wrap; justify-content: flex-end; } .dbx-mt .ch { align-items: center; } .dbx-mt .dbx-pill { line-height: 16px; margin: 0 !important; padding: 1px 8px !important; border: 0 !important; height: auto !important; min-height: 0 !important; align-self: center; } .dbx-mt .r { min-height: 0; padding: 0; display: flex; flex: 1 1 0; align-items: center; justify-content: space-between; font-size: 13px; border-top: 1px solid #eef1f5; } .dbx-mt .r b { font-size: 13px; } .dbx-mt .sl { font-size: 10px; color: var(--ink-soft); line-height: 1; margin-top: 2px; } .dbx-mt .dbx-strip { flex: none; grid-template-columns: repeat(7, minmax(0, 1fr)); } .dbx-mt .dbx-strip i { height: 8px !important; } .dbx-mt .r b { font-variant-numeric: tabular-nums; }
 .dbx-strip i.ok { background: #5cbd85; } .dbx-strip i.warn { background: #f0c040; } .dbx-strip i.bad { background: #e0604f; }
.dbx-fixbar{display:flex; flex-wrap:wrap; align-items:center; gap:4px 6px; background:var(--panel,#fff); border:1px solid var(--line,#e1e6ef); border-radius:10px; padding:4px 12px; min-height:30px; box-sizing:border-box; font-size:12px;} .dbx-fixbar .lbl{font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:#5d6575; margin-right:4px;} .dbx-fixbar.has .lbl{color:#8f2a20;} .dbx-fixbar.none .lbl{color:#1f6b3b;} .dbx-fixbar .chip{border-radius:999px; padding:1px 10px; font-weight:600; text-decoration:none; white-space:nowrap;} .dbx-fixbar .chip.bad{background:#f6cfc9; color:#8f2a20;} .dbx-fixbar .chip.warn{background:#fbeabd; color:#7a5300;} .dbx-fixbar a.chip:hover{filter:brightness(.95);}
.dbx-mt .r{align-items:center !important; box-sizing:border-box;} .dbx-mt .r > span, .dbx-mt .r > b{display:flex; align-items:center; align-self:center; margin:0 !important; padding:0 !important; line-height:1.2 !important; height:auto;} .dbx-mt .r > .dbx-pill{padding:1px 8px !important; line-height:16px !important;}
.dbx-mt .rw{display:block; position:relative; flex:1 1 0; min-height:0; overflow:hidden;} .dbx-mt table.rt{position:absolute; top:0; left:0; width:100%; height:100%; border-collapse:collapse; table-layout:auto; margin:0;} .dbx-mt .rt td{vertical-align:middle !important; padding:0 !important; border:0 !important; border-top:1px solid #eef1f5 !important; font-size:13px; line-height:1.2; background:transparent; color:inherit;} .dbx-mt .rt td.vv{text-align:right; white-space:nowrap; padding-left:8px !important;} .dbx-mt .rt .c{display:inline-block; font-size:13px; line-height:1.2; margin:0; padding:0; font-weight:inherit;} .dbx-mt .rt b.c{font-weight:700; font-variant-numeric:tabular-nums;} .dbx-mt .rt td .dbx-pill{vertical-align:middle;}
.dbx-mt .rt tr.g-bel td.l{border-left:3px solid #2e6db4 !important; padding-left:7px !important;} .dbx-mt .rt tr.g-bra td.l{border-left:3px solid #d98a1c !important; padding-left:7px !important;}   /* Belleville rows blue, Brantford rows amber, as on Yard Dips */
.dbx-mt .rt tr.g-bel + tr.g-bra td{border-top:3px solid #5d6575 !important;}   /* a bold line between the two yards */
.dbx-pill.na { background: #e3e7ee; color: #45506a; }
</style>
<?php dc_side('Fuel', '<path d="M3 22h12"/><path d="M4 22V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v18"/><path d="M4 10h8"/>', fuel_menu(), 'fuel-dashboard'); ?>
<div class="dbx-body" id="db">
<?php foreach ($errs as $e) echo '<p class="bad">' . h($e) . '</p>'; ?>
<div class="dbx-head"><div class="dbx-ttl"><h2>Overview <small><?= $multi ? h(date('M j', strtotime($from)) . ' to ' . date('M j, Y', strtotime($to))) : h(date('l, M j', strtotime($to))) ?></small></h2><span class="dim"><?= $latestTx !== '' ? 'latest purchase recorded ' . h($fd($latestTx)) : 'no purchases recorded' ?></span></div><span style="flex:1"></span><?= $ctl ?></div>
<?php // Needs attention: every tile or row flagged red/amber, as a link to the page where it gets fixed
$fix = [];
foreach ($tiles as [$mh, $mt, $mc, $mp, $mr, $mstrip, $mkey]) {
    $lk = $mh !== '' && ($mkey === '' || user_can_access_page($mkey)) ? $mh : '';
    $rowsFlag = 0;
    foreach ($mr as $mrow) { $tn = $mrow[2] ?? ''; $v = (string)$mrow[1]; if (in_array($tn, ['bad', 'warn'], true) && $v !== '0' && $v !== '-' && $v !== '') { $fix[] = [$tn, $mt . ': ' . $mrow[0] . ' ' . $v, $lk]; $rowsFlag++; } }
    if ($rowsFlag === 0 && in_array($mc, ['bad', 'warn'], true)) $fix[] = [$mc, $mt . ': ' . $mp, $lk];
} ?>
<div class="dbx-fixbar <?= $fix ? 'has' : 'none' ?>"><span class="lbl"><?= $fix ? 'Needs attention (' . count($fix) . ')' : '&#10003; Nothing needs attention' ?></span><?php foreach ($fix as [$ft2, $fx, $fl]): ?><<?= $fl !== '' ? 'a href="' . h($fl) . '"' : 'span' ?> class="chip <?= h($ft2) ?>"><?= h($fx) ?></<?= $fl !== '' ? 'a' : 'span' ?>><?php endforeach; ?></div>
<div class="dbx-menu"><?php foreach ($tiles as [$mh, $mt, $mc, $mp, $mr, $mstrip, $mkey]): $link = $mh !== '' && ($mkey === '' || user_can_access_page($mkey)); ?><<?= $link ? 'a' : 'div' ?> class="dbx-mt <?= h($mc) ?>"<?php if ($link): ?> href="<?= h($mh) ?>"<?php endif; ?>><span class="hd"><span class="t"><?= h($mt) ?></span><span class="dbx-pill <?= h($mc) ?>"><?= h($mp) ?></span></span>
<span class="rw"><table class="rt"><tbody><?php foreach ($mr as $mrow): $ml = $mrow[0]; $mv2 = $mrow[1]; $mtn = $mrow[2] ?? ''; ?><tr<?= !empty($mrow[3]) ? ' class="g-' . h($mrow[3]) . '"' : '' ?> style="height:<?= number_format(100 / max(1, count($mr)), 3, '.', '') ?>%"><td class="l"><span class="c"><?= h($ml) ?></span></td><td class="vv"><?php if ($mtn !== '' && ((string)$mv2 !== '0' || in_array($mtn, ['bad', 'warn'], true))): ?><span class="dbx-pill <?= h((string)$mv2 !== '0' ? $mtn : 'ok') ?>"><?= h((string)$mv2) ?></span><?php else: ?><b class="c"><?= h((string)$mv2) ?></b><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></span>
<?php if ($mstrip): ?><span class="sl">Last <?= (int)$stN ?> days, to <?= h(date('M j', strtotime($to))) ?></span><span class="dbx-strip" style="grid-template-columns:repeat(<?= (int)$stN ?>,minmax(0,1fr))"><?php foreach ($stripDays as $d) echo '<i class="' . h($mstrip[$d] ?? 'none') . '" title="' . h(date('D M j', strtotime($d))) . '"></i>'; ?></span><?php else: ?><span class="sl"><?= $mt === 'Overall fuel health' ? 'Follows the dates chosen, plus where things stand now' : ($mt === 'Fuel Reconciliation' || $mt === 'Yard Fuel Check' ? 'Follows the dates chosen' : ($mt === 'Chargeback by terminal' ? 'This year to date: the dates do not change this' : 'Where things stand now: the dates do not change this')) ?></span><?php endif; ?></<?= $link ? 'a' : 'div' ?>><?php endforeach; ?></div>
</div></div></div>
<script>(function () { var f = document.getElementById("fxForm"); if (f) Array.prototype.forEach.call(f.querySelectorAll("input"), function (i) { i.addEventListener("change", function () { f.submit(); }); }); })();</script>
<script>(function () { var db = document.getElementById("db"); if (!db) return;
  function fit() { if (window.innerWidth >= 1100 && window.innerHeight >= 620) { db.classList.remove("dbx-fit"); db.style.removeProperty("--dbh"); var top = db.getBoundingClientRect().top + window.pageYOffset; db.style.setProperty("--dbh", Math.max(520, window.innerHeight - top - 14) + "px"); db.classList.add("dbx-fit"); } else { db.classList.remove("dbx-fit"); } }
  fit(); window.addEventListener("resize", fit); window.addEventListener("load", fit); })();</script>
<script>(function () {
  // Optically centre each row's text: put the middle of the capital letters (not the font's line box) on the middle of the row, whatever font the browser ends up using.
  var cv = document.createElement("canvas").getContext("2d");
  function one(el) {
    var cs = getComputedStyle(el); el.style.transform = "";
    cv.font = cs.fontStyle + " " + cs.fontWeight + " " + cs.fontSize + " " + cs.fontFamily;
    var m = cv.measureText("H"); if (!m.fontBoundingBoxAscent || !m.actualBoundingBoxAscent) return;
    var fa = m.fontBoundingBoxAscent, fd = m.fontBoundingBoxDescent, cap = m.actualBoundingBoxAscent;
    var lh = parseFloat(cs.lineHeight); if (isNaN(lh)) lh = fa + fd;
    var base = (lh - (fa + fd)) / 2 + fa;              // baseline, measured down from the top of the line box
    var off = (base - cap / 2) - lh / 2;               // how far the capitals' middle sits below the box middle
    if (Math.abs(off) > 0.2) el.style.transform = "translateY(" + (-off).toFixed(2) + "px)";
  }
  function all() { Array.prototype.forEach.call(document.querySelectorAll(".dbx-mt .rt .c"), one); }
  all(); window.addEventListener("load", all); if (document.fonts && document.fonts.ready) document.fonts.ready.then(all);
})();</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
