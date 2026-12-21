<?php
/**
 * Broker Pay Scenarios -- what brokers would truly take home under a rate increase and a way of charging fuel.
 * Merges Broker Rate Scenarios (the 21-Oct-2026 rate table, $ per tonne by 10-mile band) and Broker Chargeback Scenarios (fuel plans) with the real
 * pay sheets (Payroll > Broker Pay: dbo.BrokerPaySettlement / BrokerPayLine / BrokerPayItem / BrokerPayFuel).
 *
 * For each pay sheet (unit x pay period):
 *   Net as paid          = NetPay on the sheet.
 *   Rate scenario        = each payment line is matched to its order (Billed Miles, Total Weight, 35 t minimum), placed in its band, and the sheet's pay is moved by
 *                          tonnes x (scenario rate - Current rate). Lines with no matching order or no rate stay as paid. So "Current" is exactly what was paid.
 *   Fuel plan            = what the broker is charged for the fuel on the sheet: as deducted on the sheet, at today's Broker Yard / Broker Cardlock rates, or a flat rate.
 *   Net under a scenario = Net as paid + change in line pay - (fuel charged under the plan - fuel deducted on the sheet).
 * Read-only (report_ro). Amounts are before HST.
 */
ini_set('max_execution_time', 120);
require __DIR__ . '/../../includes/functions.php';
require_page_access('fuel-broker-pay-scenarios');
require __DIR__ . '/../broker-rates/rates.php';
$pdo = get_pdo();

$isDate = function ($s) { return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4)); };
$to = $isDate($_GET['to'] ?? '') ? $_GET['to'] : date('Y-m-d');
$from = $isDate($_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-d', strtotime('-6 months'));
if ($from > $to) { $t = $from; $from = $to; $to = $t; }
if ((strtotime($to) - strtotime($from)) > 800 * 86400) $from = date('Y-m-d', strtotime($to . ' -800 days'));
$num = function ($k, $def = null) { $v = $_GET[$k] ?? ''; return is_string($v) && $v !== '' && is_numeric($v) ? (float)$v : $def; };
$minT = max(0.0, min(60.0, $num('min', 35.0)));
$chg = max(-90.0, min(300.0, $num('chg', 0.0)));
$stat = in_array($_GET['st'] ?? '', ['1', '0'], true) ? $_GET['st'] : '';
$loc = trim((string)($_GET['loc'] ?? ''));
$by = ($_GET['by'] ?? '') === 'sheet' ? 'sheet' : 'unit'; $show = ($_GET['sh'] ?? '') === 'chg' ? 'chg' : 'net';
$lnId = (int)($_GET['ln'] ?? 0);
$uSel = trim((string)($_GET['u'] ?? ''));

$rows = broker_rate_rows(); $NB = count($rows);
// ---- Scenarios chosen on the page. Rate scenarios (rs): cur, t25, t35, t31, t3116 (the table's columns) or x:a0.30+p2 (custom: add $ per tonne, then add %, in order).
//      Fuel plans (fs): sheet, broker, flat:1.45, yc:1.40:1.60 (yard:cardlock), bp:0.05 (Broker rates plus $ per litre).
$fmtN = function ($v) { return rtrim(rtrim(number_format((float)$v, 4, '.', ''), '0'), '.'); };
$RSB = ['cur' => [0, 'Current'], 't25' => [1, '+$0.25'], 't35' => [2, '+$0.35'], 't31' => [3, '+3.10%'], 't3116' => [4, '+3.10% then +1.60%']];
$FSB = ['sheet' => 'As deducted on the sheet', 'broker' => 'Today: Broker rates'];
$tokens = function ($k, $def) { $raw = (string)($_GET[$k] ?? ''); $o = []; foreach (array_slice(explode(',', $raw), 0, 24) as $t) { $t = trim($t); if ($t !== '' && !in_array($t, $o, true)) $o[] = $t; } return $o ?: $def; };
$RS = []; $RSkeys = [];
foreach ($tokens('rs', ['cur', 't25', 't35', 't31', 't3116']) as $t) {
    if (isset($RSB[$t])) { $RS[] = ['k' => $t, 'lab' => $RSB[$t][1], 'col' => $RSB[$t][0], 'steps' => null]; $RSkeys[] = $t; continue; }
    if (preg_match('/^x:((?:[ap]-?\d+(?:\.\d+)?)(?:\+[ap]-?\d+(?:\.\d+)?)*)$/', $t, $m)) {
        $steps = []; $lab = [];
        foreach (explode('+', $m[1]) as $st) { $ty = $st[0]; $v = (float)substr($st, 1); $steps[] = [$ty, $v]; $lab[] = $ty === 'a' ? ($v < 0 ? '-$' : '+$') . number_format(abs($v), 2) : ($v < 0 ? '' : '+') . $fmtN($v) . '%'; }
        $RS[] = ['k' => $t, 'lab' => implode(' then ', $lab), 'col' => null, 'steps' => $steps]; $RSkeys[] = $t;
    }
}
if (!$RS) { foreach ($RSB as $k => $d) $RS[] = ['k' => $k, 'lab' => $d[1], 'col' => $d[0], 'steps' => null]; $RSkeys = array_keys($RSB); }
$NR = count($RS); $cols = array_column($RS, 'lab');
$RT0 = []; $RT = [];   // rate per tonne by band: Current, and each chosen scenario
for ($b = 0; $b < $NB; $b++) {
    $RT0[$b] = $rows[$b][2][0];
    foreach ($RS as $r => $sc) {
        if ($sc['steps'] === null) { $RT[$r][$b] = $rows[$b][2][$sc['col']]; continue; }
        $v = $RT0[$b]; foreach ($sc['steps'] as $stp) $v = round($stp[0] === 'a' ? $v + $stp[1] : $v * (1 + $stp[1] / 100), 2);
        $RT[$r][$b] = $v;
    }
}
$FP = []; $FPkeys = [];
foreach ($tokens('fs', ['sheet', 'broker']) as $t) {
    if (isset($FSB[$t])) { $FP[] = ['k' => $t, 'lab' => $FSB[$t], 'a' => 0.0, 'b' => 0.0]; $FPkeys[] = $t; }
    elseif (preg_match('/^flat:(-?\d+(?:\.\d+)?)$/', $t, $m)) { $FP[] = ['k' => $t, 'lab' => 'Flat $' . number_format((float)$m[1], 2) . ' per litre', 'a' => (float)$m[1], 'b' => 0.0]; $FPkeys[] = $t; }
    elseif (preg_match('/^yc:(-?\d+(?:\.\d+)?):(-?\d+(?:\.\d+)?)$/', $t, $m)) { $FP[] = ['k' => $t, 'lab' => 'Flat yard $' . number_format((float)$m[1], 2) . ' / cardlock $' . number_format((float)$m[2], 2), 'a' => (float)$m[1], 'b' => (float)$m[2]]; $FPkeys[] = $t; }
    elseif (preg_match('/^bp:(-?\d+(?:\.\d+)?)$/', $t, $m)) { $FP[] = ['k' => $t, 'lab' => 'Broker rates ' . ((float)$m[1] < 0 ? '-' : '+') . '$' . number_format(abs((float)$m[1]), 3) . ' per litre', 'a' => (float)$m[1], 'b' => 0.0]; $FPkeys[] = $t; }
}
if (!$FP) { foreach ($FSB as $k => $l) $FP[] = ['k' => $k, 'lab' => $l, 'a' => 0.0, 'b' => 0.0]; $FPkeys = array_keys($FSB); }
$NP = count($FP); $plans = array_column($FP, 'lab');
$rsParam = implode(',', $RSkeys); $fsParam = implode(',', $FPkeys);
$rsDesc = ['cur' => 'Today\'s rates: the dollars per tonne brokers are paid now, set by how far the load travelled (the rate table dated 21-Oct-2026).',
    't25' => 'Every rate in the table goes up 25 cents per tonne.', 't35' => 'Every rate in the table goes up 35 cents per tonne.',
    't31' => 'Every rate in the table goes up 3.10%.', 't3116' => 'Every rate goes up 3.10%, and then that new rate goes up a further 1.60%.'];
$fpDescOf = function ($fpl) use ($chg) {
    $k = $fpl['k'];
    if ($k === 'sheet') return 'What payroll actually deducted from the brokers for fuel on their pay sheets.' . ($chg != 0 ? ' Moved by the fuel price change you entered.' : '');
    if ($k === 'broker') return 'The litres on the pay sheets charged at today\'s Broker Yard and Broker Cardlock prices (from Fuel Pricing, on the day of each purchase).' . ($chg != 0 ? ' Moved by the fuel price change you entered.' : '');
    if (strncmp($k, 'flat:', 5) === 0) return 'Every litre the broker used is charged the same flat price, whether it came from our yard or a cardlock.';
    if (strncmp($k, 'yc:', 3) === 0) return 'One flat price per litre for fuel taken at our yards and another flat price for fuel bought at cardlocks on the road.';
    return 'Today\'s Broker Yard and Broker Cardlock prices, plus a fixed amount added to every litre.';
};
$rsTip = []; foreach ($RS as $r => $sc) $rsTip[$r] = $sc['lab'] . ': ' . (isset($rsDesc[$sc['k']]) ? $rsDesc[$sc['k']] : 'Every rate in the table is raised by ' . $sc['lab'] . ', in that order.');
$fpTip = []; foreach ($FP as $p => $fpl) $fpTip[$p] = $fpl['lab'] . ': ' . $fpDescOf($fpl);

$errors = []; $S = []; $locs = []; $hasDom = false;
try {
    $hasDom = (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'Domicile')")->fetchColumn();
    if ($hasDom) foreach ($pdo->query("SELECT DISTINCT LTRIM(RTRIM(Domicile)) FROM dbo.VehicleAssetInfo WHERE Owned = 'Broker' AND Domicile IS NOT NULL AND LTRIM(RTRIM(Domicile)) <> '' ORDER BY 1")->fetchAll(PDO::FETCH_NUM) as $r) $locs[] = (string)$r[0];
} catch (Throwable $e) { $hasDom = false; }
if (!in_array($loc, $locs, true)) $loc = '';
$flt = '';
if ($stat === '1') $flt .= " AND (va.Active IS NULL OR va.Active = 1)";
if ($stat === '0') $flt .= " AND va.Active = 0";
if ($loc !== '' && $hasDom) $flt .= " AND LTRIM(RTRIM(va.Domicile)) = " . $pdo->quote($loc);
$vaApply = "OUTER APPLY (SELECT TOP (1) v.Active" . ($hasDom ? ", v.Domicile" : "") . " FROM dbo.VehicleAssetInfo v WHERE CAST(v.Number AS varchar(20)) = LTRIM(RTRIM(s.Unit))) va";
$range = "s.PayPeriodEnd >= '$from' AND s.PayPeriodEnd <= '$to'";
$setIn = "SELECT s.SettlementID FROM dbo.BrokerPaySettlement s $vaApply WHERE $range$flt";
$mn = number_format($minT, 2, '.', '');
/** Order number => [Billed Miles, Total Weight] from OrdersReporting, read in chunks by exact order number (the view is not scanned line by line). Completed orders win. */
$ordMap = function (array $ords) use ($pdo) {
    $ords = array_values(array_unique(array_filter($ords, function ($o) { return $o !== '' && preg_match('/^[A-Za-z0-9\-]+$/', $o); }))); $map = [];
    foreach (array_chunk($ords, 400) as $ch) {
        $run = function ($vals) use ($pdo) { return $pdo->query("SELECT LTRIM(RTRIM(CAST(o.[Order Number] AS varchar(30)))) AS ord, o.[Billed Miles] AS mi, o.[Total Weight] AS wt, o.[Order Status] AS stt FROM [DBA].[dbo].[OrdersReporting] o WHERE o.[Order Number] IN (" . implode(',', array_map([$pdo, 'quote'], $vals)) . ")")->fetchAll(PDO::FETCH_ASSOC); };
        try { $rs = $run($ch); } catch (Throwable $e) { $d = array_values(array_filter($ch, 'ctype_digit')); $rs = $d ? $run($d) : []; }
        foreach ($rs as $r) { $k = (string)$r['ord']; if (!isset($map[$k]) || ($r['stt'] === 'CMP' && !$map[$k][2])) $map[$k] = [$r['mi'] === null ? null : (float)$r['mi'], $r['wt'] === null ? null : (float)$r['wt'], $r['stt'] === 'CMP']; }
    }
    return $map;
};
try {
    // 1) the pay sheets
    foreach ($pdo->query("SELECT s.SettlementID AS id, CONVERT(varchar(10), s.PayPeriodEnd, 23) AS pp, LTRIM(RTRIM(s.Unit)) AS unit, s.CompanyName AS co, s.DriverName AS dr, ISNULL(s.PaymentLines, 0) AS loads,
            ISNULL(s.CementGross, 0) AS cement, ISNULL(s.TotalEarnings, 0) AS earn, ISNULL(s.Deductions, 0) AS ded, ISNULL(s.NetPay, 0) AS net,
            ISNULL(s.FuelYardLitres, 0) AS yl, ISNULL(s.FuelRoadLitres, 0) AS rl, ISNULL(s.DEFLitres, 0) AS defl
        FROM dbo.BrokerPaySettlement s $vaApply WHERE $range$flt ORDER BY s.Unit, s.PayPeriodEnd")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $S[(int)$r['id']] = ['id' => (int)$r['id'], 'pp' => $r['pp'], 'unit' => $r['unit'], 'co' => (string)$r['co'], 'dr' => (string)$r['dr'], 'loads' => (int)$r['loads'], 'cement' => (float)$r['cement'], 'earn' => (float)$r['earn'],
            'ded' => (float)$r['ded'], 'net' => (float)$r['net'], 'yl' => (float)$r['yl'], 'rl' => (float)$r['rl'], 'defl' => (float)$r['defl'], 'defN' => 0, 'fuelSheet' => 0.0, 'defSheet' => 0.0, 'bY' => 0.0, 'bR' => 0.0, 'brokerCost' => 0.0, 'brokerCostY' => 0.0, 'brokerCostR' => 0.0, 'gross' => 0.0, 'matched' => 0, 'mActual' => 0.0, 'mTable' => 0.0,
            'delta' => array_fill(0, $NR, 0.0), 'noPrice' => 0];
    }
    if ($S) {
        $setIn = implode(',', array_keys($S));   // the sheets found above
        // 2) fuel (and DEF) deducted on the sheets
        // DEF is a deduction of its own (Category DEF) but is also found keyed under Fuel with DEF in the item name, so both count as DEF
        $isDef = "(i.Category LIKE 'DEF%' OR i.Item LIKE 'DEF%' OR i.Item LIKE '%[^A-Za-z]DEF%' OR i.Item LIKE '%diesel exhaust%')";
        foreach ($pdo->query("SELECT i.SettlementID AS id, CASE WHEN $isDef THEN 'DEF' ELSE 'Fuel' END AS c, COUNT(*) AS n, SUM(ISNULL(i.Amount, 0)) AS a FROM dbo.BrokerPayItem i WHERE i.ItemType = 'Deduction' AND (i.Category IN ('Fuel', 'DEF') OR $isDef) AND i.SettlementID IN ($setIn) GROUP BY i.SettlementID, CASE WHEN $isDef THEN 'DEF' ELSE 'Fuel' END")->fetchAll(PDO::FETCH_ASSOC) as $r)
            if (isset($S[(int)$r['id']])) { $S[(int)$r['id']][$r['c'] === 'Fuel' ? 'fuelSheet' : 'defSheet'] = (float)$r['a']; if ($r['c'] === 'DEF') $S[(int)$r['id']]['defN'] = (int)$r['n']; }
        // 3) diesel on the sheets at today's Broker rates, by purchase date (yard litres at Broker Yard, road litres at Broker Cardlock)
        $q = "SELECT f.SettlementID AS id, SUM(CASE WHEN ISNULL(f.YardQty, 0) + ISNULL(f.RoadQty, 0) = 0 THEN 0 ELSE ISNULL(f.YardQty, 0) END) AS yq,
                     SUM(CASE WHEN ISNULL(f.YardQty, 0) + ISNULL(f.RoadQty, 0) = 0 THEN ISNULL(f.Litres, 0) ELSE ISNULL(f.RoadQty, 0) END) AS rq,
                     SUM(CASE WHEN ISNULL(f.YardQty, 0) + ISNULL(f.RoadQty, 0) = 0 THEN 0 ELSE ISNULL(f.YardQty, 0) * ISNULL(pr.BY_, 0) END) AS costy,
                     SUM(CASE WHEN ISNULL(f.YardQty, 0) + ISNULL(f.RoadQty, 0) = 0 THEN ISNULL(f.Litres, 0) * ISNULL(pr.BC, 0) ELSE ISNULL(f.RoadQty, 0) * ISNULL(pr.BC, 0) END) AS costr,
                     SUM(CASE WHEN pr.BY_ IS NULL OR pr.BC IS NULL THEN 1 ELSE 0 END) AS np
              FROM dbo.BrokerPayFuel f
              OUTER APPLY (SELECT (SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Broker Yard' AND fp.StartDate <= f.PurchaseDate ORDER BY fp.StartDate DESC) AS BY_,
                                  (SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Broker Cardlock' AND fp.StartDate <= f.PurchaseDate ORDER BY fp.StartDate DESC) AS BC) pr
              WHERE f.FuelType = 'Diesel' AND f.SettlementID IN ($setIn) GROUP BY f.SettlementID";
        foreach ($pdo->query($q)->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($S[(int)$r['id']])) { $x = &$S[(int)$r['id']]; $x['bY'] = (float)$r['yq']; $x['bR'] = (float)$r['rq']; $x['brokerCostY'] = (float)$r['costy']; $x['brokerCostR'] = (float)$r['costr']; $x['brokerCost'] = (float)$r['costy'] + (float)$r['costr']; $x['noPrice'] = (int)$r['np']; unset($x); }
        // 4) payment lines matched to their order, by sheet and distance band (-2 no order, -1 no miles)
        $pl = $pdo->query("SELECT l.SettlementID AS id, LTRIM(RTRIM(CAST(l.OrderNumber AS varchar(30)))) AS ord, ISNULL(l.Gross, 0) AS gross FROM dbo.BrokerPayLine l WHERE l.SettlementID IN ($setIn)")->fetchAll(PDO::FETCH_ASSOC);
        $om = $ordMap(array_map(function ($r) { return (string)$r['ord']; }, $pl));
        foreach ($pl as $r) {
            $id = (int)$r['id']; if (!isset($S[$id])) continue; $g = (float)$r['gross']; $S[$id]['gross'] += $g;
            $o = $om[(string)$r['ord']] ?? null; if (!$o || $o[0] === null || $o[0] <= 0) continue;
            $b = intdiv((int)ceil($o[0]) - 1, 10); if ($b < 0 || $b >= $NB) continue;
            $tw = max((float)$o[1], $minT); $S[$id]['matched']++; $S[$id]['mActual'] += $g; $S[$id]['mTable'] += $tw * $rows[$b][2][0];
            for ($i = 0; $i < $NR; $i++) $S[$id]['delta'][$i] += $tw * ($RT[$i][$b] - $RT0[$b]);
        }
    }
} catch (Throwable $e) { $errors[] = 'The broker pay data could not be read: ' . safe_err($e); }

// Fuel charged to the broker under each plan (before the fuel price change, which moves the first two plans)
$cf = 1 + $chg / 100;
foreach ($S as $id => &$x) {
    $x['fuel'] = []; $x['fuelY'] = []; $x['fuelR'] = [];
    // the fuel deducted on the sheet is split yard / cardlock by the Broker-rate cost of each (else by litres)
    $bc = $x['brokerCostY'] + $x['brokerCostR']; $lt = $x['yl'] + $x['rl'];
    $x['fuelYs'] = $bc > 0 ? $x['fuelSheet'] * $x['brokerCostY'] / $bc : ($lt > 0 ? $x['fuelSheet'] * $x['yl'] / $lt : 0.0);
    foreach ($FP as $pi => $fpl) {
        $k = $fpl['k'];
        if ($k === 'sheet') { $y = $x['fuelYs'] * $cf; $r2 = ($x['fuelSheet'] - $x['fuelYs']) * $cf; }
        elseif ($k === 'broker') { $y = $x['brokerCostY'] * $cf; $r2 = $x['brokerCostR'] * $cf; }
        elseif (strncmp($k, 'flat:', 5) === 0) { $y = $x['yl'] * $fpl['a']; $r2 = $x['rl'] * $fpl['a']; }
        elseif (strncmp($k, 'yc:', 3) === 0) { $y = $x['yl'] * $fpl['a']; $r2 = $x['rl'] * $fpl['b']; }
        else { $y = $x['brokerCostY'] * $cf + $x['bY'] * $fpl['a']; $r2 = $x['brokerCostR'] * $cf + $x['bR'] * $fpl['a']; }
        $x['fuelY'][$pi] = $y; $x['fuelR'][$pi] = $r2; $x['fuel'][$pi] = $y + $r2;
    }
    // litres on the sheet itself (settlement totals) drive the flat plans; Broker rates use the per-purchase litres
    $x['lit'] = $x['yl'] + $x['rl'];
}
unset($x);
$totals = function (array $sheets) use ($NR, $NP) {
    $t = ['n' => 0, 'cement' => 0.0, 'earn' => 0.0, 'ded' => 0.0, 'net' => 0.0, 'fuelSheet' => 0.0, 'defSheet' => 0.0, 'delta' => array_fill(0, $NR, 0.0), 'fuel' => array_fill(0, $NP, 0.0), 'fuelY' => array_fill(0, $NP, 0.0), 'fuelR' => array_fill(0, $NP, 0.0), 'fuelYs' => 0.0, 'yl' => 0.0, 'rl' => 0.0];
    foreach ($sheets as $x) {
        $t['n']++; foreach (['cement', 'earn', 'ded', 'net', 'fuelSheet', 'defSheet', 'fuelYs', 'yl', 'rl'] as $k2) $t[$k2] += $x[$k2];
        for ($i = 0; $i < $NR; $i++) $t['delta'][$i] += $x['delta'][$i];
        for ($p = 0; $p < $NP; $p++) { $t['fuel'][$p] += $x['fuel'][$p]; $t['fuelY'][$p] += $x['fuelY'][$p]; $t['fuelR'][$p] += $x['fuelR'][$p]; }
    }
    return $t;
};
$netOf = function (array $x, int $r, int $p) { $f = $x['fuel'][$p]; return $f === null ? null : $x['net'] + $x['delta'][$r] - ($f - $x['fuelSheet']); };

$T = ['n' => 0, 'loads' => 0, 'cement' => 0.0, 'earn' => 0.0, 'ded' => 0.0, 'net' => 0.0, 'fuelSheet' => 0.0, 'defSheet' => 0.0, 'yl' => 0.0, 'rl' => 0.0, 'matched' => 0, 'mActual' => 0.0, 'mTable' => 0.0, 'delta' => array_fill(0, $NR, 0.0), 'fuel' => array_fill(0, $NP, 0.0), 'fuelY' => array_fill(0, $NP, 0.0), 'fuelR' => array_fill(0, $NP, 0.0), 'fuelYs' => 0.0, 'defl' => 0.0, 'defN' => 0, 'noPrice' => 0, 'gross' => 0.0];
foreach ($S as $x) {
    $T['n']++; foreach (['loads', 'cement', 'earn', 'ded', 'net', 'fuelSheet', 'defSheet', 'yl', 'rl', 'matched', 'mActual', 'mTable', 'noPrice', 'gross', 'fuelYs', 'defl', 'defN'] as $k) $T[$k] += $x[$k];
    for ($i = 0; $i < $NR; $i++) $T['delta'][$i] += $x['delta'][$i];
    for ($p = 0; $p < $NP; $p++) { $T['fuel'][$p] += $x['fuel'][$p]; $T['fuelY'][$p] += $x['fuelY'][$p]; $T['fuelR'][$p] += $x['fuelR'][$p]; }
}
$U = [];   // by unit
foreach ($S as $x) { $u = $x['unit']; if (!isset($U[$u])) $U[$u] = ['unit' => $u, 'dr' => $x['dr'], 'co' => $x['co'], 'sheets' => []]; $U[$u]['sheets'][] = $x; if ($x['dr'] !== '') $U[$u]['dr'] = $x['dr']; }
uksort($U, 'strnatcasecmp');

$lines = []; $lnSet = null;
if ($lnId > 0 && isset($S[$lnId])) {
    $lnSet = $S[$lnId];
    try {
        $lines = $pdo->query("SELECT l.LineNumber AS ln, LTRIM(RTRIM(CAST(l.OrderNumber AS varchar(30)))) AS ord, CONVERT(varchar(10), l.OrderDateTime, 23) AS d, l.ShipperCity AS sc, l.ConsigneeCity AS cc, ISNULL(l.Gross, 0) AS gross, ISNULL(l.Total, 0) AS total
            FROM dbo.BrokerPayLine l WHERE l.SettlementID = $lnId ORDER BY l.LineNumber")->fetchAll(PDO::FETCH_ASSOC);
        $om2 = $ordMap(array_map(function ($r) { return (string)$r['ord']; }, $lines));
        foreach ($lines as &$Lr) { $o = $om2[(string)$Lr['ord']] ?? null; $Lr['hasOrd'] = $o ? 1 : 0; $Lr['mi'] = $o ? $o[0] : null; $Lr['wt'] = $o ? $o[1] : null; }
        unset($Lr);
    } catch (Throwable $e) { $errors[] = 'The payment lines could not be read: ' . safe_err($e); }
}

$m2 = function ($v) { return $v === null ? '' : (($v < 0 ? '-' : '') . '$' . number_format(abs($v), 2)); };
$sg = function ($v) { return $v === null ? '' : (abs($v) < 0.005 ? '' : (($v > 0 ? '+' : '-') . '$' . number_format(abs($v), 2))); };
$tn = function ($v) { return number_format($v, 1); };
$cls = function ($v) { return $v === null || abs($v) < 0.005 ? 'zero' : ($v > 0 ? 'up' : 'dn'); };
$qs = function (array $o = []) use ($from, $to, $minT, $chg, $rsParam, $fsParam, $stat, $loc, $by, $show, $uSel) {
    return '?' . http_build_query(array_filter(array_merge(['from' => $from, 'to' => $to, 'min' => $minT, 'chg' => $chg, 'rs' => $rsParam, 'fs' => $fsParam, 'st' => $stat, 'loc' => $loc, 'by' => $by, 'sh' => $show, 'u' => $uSel], $o), function ($v) { return $v !== null && $v !== ''; }));
};
$breadcrumb = '<a href="' . BASE_URL . '/what-if/">What If</a> / Broker Pay Scenarios';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Broker Pay Scenarios</title>
<?php require __DIR__ . '/../../maintenance/_style.php'; ?>
<style>
  .table-wrap{padding:0 16px 28px;}
  h3{font:700 13px 'Helvetica Neue',Arial,sans-serif; color:var(--navy); margin:22px 0 4px;}
  .sub{font:12px 'Helvetica Neue',Arial,sans-serif; color:var(--muted); margin:0 0 8px; max-width:1000px; line-height:1.45;}
  td.l, th.l{text-align:left;} td.n, th.n{text-align:right; font-variant-numeric:tabular-nums;}
  tr.cur td{background:#f3f6fb;} tr.tot td{border-top:2px solid var(--navy); font-weight:700; background:#f6f4ee;}
  td.up{color:#2c6e46;} td.dn{color:#8e2c27;} td.zero{color:var(--muted);}
  .pc0{--pc:#3f7bd0; --pb:#edf3fc;} .pc1{--pc:#3f9a5a; --pb:#eef7f0;} .pc2{--pc:#d49220; --pb:#fdf5e4;} .pc3{--pc:#9a52a0; --pb:#f7edf7;} .pc4{--pc:#2a9aa6; --pb:#e9f6f7;} .pc5{--pc:#cf5a52; --pb:#fceeed;} .pc6{--pc:#6b7f2a; --pb:#f2f6e3;} .pc7{--pc:#5a6bcf; --pb:#eef0fc;}
  table th[class*="pc"]{border-top:3px solid var(--pc); background:var(--pb);} td[class*="pc"]{background:var(--pb);} td.f{border-left:2px solid var(--navy);}
  tr.fsub td{background:#f8f9fb;}
  tr.unitrow td, tr.sheetrow td{background:#f8f9fb;} .rcaret{display:inline-block; width:12px; color:#8a97ab; font-size:10px;}
  .warn{background:#fbf3e1; color:#7a5410; border:1px solid #ecd9a8; border-radius:6px; padding:8px 12px; font:12px 'Helvetica Neue',Arial,sans-serif; margin:10px 0; max-width:1000px;}
  details.rt{margin:14px 0; font:12px 'Helvetica Neue',Arial,sans-serif;} details.rt summary{cursor:pointer; color:var(--navy); font-weight:600;} details.rt table{width:auto; margin-top:6px;}
  .pin{width:74px; background:#0e1a2e; color:#f2ede1; border:1px solid #33507a; border-radius:5px; padding:4px 6px; font:11.5px 'Helvetica Neue',Arial,sans-serif; text-align:right;}
  a.lnk{color:var(--navy); text-decoration:underline; cursor:pointer;}
</style>
</head>
<body data-page="fuel-broker-pay-scenarios">
<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><?= $breadcrumb ?></nav>
  </div>
  <header id="reportHeader">
    <form method="get" class="controls" id="f">
      <div class="control-group"><span class="control-group-label">Pay period end</span>
        <div class="control-group-row"><div class="date-range-box"><input type="date" class="date-input" name="from" value="<?= h($from) ?>"><span class="date-range-sep">to</span><input type="date" class="date-input" name="to" value="<?= h($to) ?>"></div></div></div>
      <div class="control-group"><span class="control-group-label" title="Active on the asset list (Maintenance > Vehicle Assets)">Unit status</span>
        <div class="control-group-row"><select name="st" class="unit-select"><option value="">All</option><option value="1"<?= $stat === '1' ? ' selected' : '' ?>>Active</option><option value="0"<?= $stat === '0' ? ' selected' : '' ?>>Inactive</option></select></div></div>
<?php if ($locs): ?>      <div class="control-group"><span class="control-group-label" title="The terminal the truck works out of (Domicile on Vehicle Assets)">Location</span>
        <div class="control-group-row"><select name="loc" class="unit-select"><option value="">All</option><?php foreach ($locs as $lc): ?><option value="<?= h($lc) ?>"<?= $lc === $loc ? ' selected' : '' ?>><?= h($lc) ?></option><?php endforeach; ?></select></div></div>
<?php endif; ?>
      <div class="control-group"><span class="control-group-label" title="Orders lighter than this are priced as this many tonnes">Minimum tonnes per order</span><div class="control-group-row"><input type="number" class="pin" name="min" step="0.5" min="0" max="60" value="<?= h((string)$minT) ?>"></div></div>
      <div class="control-group"><span class="control-group-label" title="What if the price of fuel moves by this much? The fuel deducted on the sheet and the Broker-rate charge move with it; flat plans stay as typed.">Fuel price change %</span><div class="control-group-row"><input type="number" class="pin" name="chg" step="0.5" value="<?= h((string)$chg) ?>"></div></div>
      <input type="hidden" name="rs" id="rsIn" value="<?= h($rsParam) ?>"><input type="hidden" name="fs" id="fsIn" value="<?= h($fsParam) ?>"><input type="hidden" name="scn" id="scnIn" value="<?= ($_GET['scn'] ?? '') === '1' ? '1' : '' ?>">
      <div class="control-group"><span class="control-group-label">Rows</span><div class="control-group-row"><select name="by" class="unit-select"><option value="unit">By unit</option><option value="sheet"<?= $by === 'sheet' ? ' selected' : '' ?>>By unit and pay period</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Show</span><div class="control-group-row"><select name="sh" class="unit-select"><option value="net">Net pay</option><option value="chg"<?= $show === 'chg' ? ' selected' : '' ?>>Change from net as paid</option></select></div></div>
      <div class="control-group"><div class="control-group-row"><button type="submit" class="pick-btn">Load</button></div></div>
    </form>
  </header>
  <div class="stat-bar">
    <span>Pay sheets: <b><?= number_format($T['n']) ?></b></span><span>Units: <b><?= number_format(count($U)) ?></b></span><span>Loads: <b><?= number_format($T['loads']) ?></b></span>
    <span>Net pay as paid: <b><?= $m2($T['net']) ?></b></span>
  </div>
  <div class="body"><div class="table-wrap">
<?php foreach ($errors as $e): ?><div class="load-error"><?= h($e) ?></div><?php endforeach; ?>

    <details class="rt" id="scn" style="margin-top:12px"<?= ($_GET['scn'] ?? '') === '1' ? ' open' : '' ?>><summary>Scenarios: add or remove (<?= $NR ?> rate tables, <?= $NP ?> fuel plans)</summary>
      <div style="display:flex;gap:40px;flex-wrap:wrap;margin-top:8px;font:12px 'Helvetica Neue',Arial,sans-serif">
        <div><b>Rate tables ($ per tonne)</b>
          <div id="rsList" style="margin:6px 0"></div>
          <div class="sub" style="margin:4px 0">Add a rate scenario: add $ per tonne, then add %, then add another %. Fill what you need.</div>
          <div>+ $/t <input type="number" step="0.01" id="rsA" class="pin" style="width:64px"> &nbsp;then + % <input type="number" step="0.01" id="rsP1" class="pin" style="width:64px"> &nbsp;then + % <input type="number" step="0.01" id="rsP2" class="pin" style="width:64px"> <button type="button" class="pick-btn" id="rsAdd" style="padding:3px 10px">Add</button></div>
        </div>
        <div><b>Fuel plans</b>
          <div id="fsList" style="margin:6px 0"></div>
          <div class="sub" style="margin:4px 0">Add a fuel plan.</div>
          <div><select id="fsType" class="unit-select" style="background:#fff;color:#1b2430;border-color:#cdd3dc"><option value="flat">Flat $ per litre</option><option value="yc">Flat yard and cardlock $ per litre</option><option value="bp">Broker rates plus $ per litre</option></select>
            <input type="number" step="0.001" id="fsA" class="pin" style="width:70px" placeholder="$/L"> <input type="number" step="0.001" id="fsB" class="pin" style="width:70px;display:none" placeholder="cardlock $/L"> <button type="button" class="pick-btn" id="fsAdd" style="padding:3px 10px">Add</button></div>
        </div>
      </div>
      <div style="margin-top:10px"><button type="button" class="pick-btn" id="scnApply" style="padding:4px 14px">Apply scenarios</button> <span class="sub">The tables update as soon as you add, remove or tick a scenario. Current is always used as the base, even if it is not shown.</span></div>
    </details>
<?php if (!$errors && !$S): ?><div class="empty-state">No broker pay sheets with a pay period end in these dates.</div>
<?php elseif (!$errors): ?>
<?php if ($T['noPrice'] > 0): ?><div class="warn"><?= number_format($T['noPrice']) ?> fuel purchase(s) on the sheets have no Broker Yard / Broker Cardlock price on their date in Fuel Pricing, so the Broker-rate fuel plan is understated for them.</div><?php endif; ?>
<?php $unm = $T['loads'] - $T['matched']; if ($unm > 0): ?><div class="warn"><?= number_format($unm) ?> of <?= number_format($T['loads']) ?> payment lines have no matching order, no miles, or are over 650 miles, so their pay stays as paid in every rate scenario.</div><?php endif; ?>

    <details class="rt" open style="margin-top:12px"><summary>How to read this report (in plain language)</summary>
      <div class="sub" style="max-width:900px;margin-top:8px">
        <p><b>What this report answers.</b> If we raise what brokers are paid for hauling, and change how we charge them for fuel, how much does a broker actually take home? It starts from the real pay sheets payroll produced for each broker truck in each pay period, then changes only the parts being tested. Everything else (hourly, bonus and weekend pay, DEF and other deductions) stays exactly as it was paid. All amounts are before HST.</p>
        <p><b>The two things being tested.</b> The <b>rate table</b> is what we pay per tonne of freight. The <b>fuel plan</b> is how we charge the broker for fuel. Each combination gives a different take-home pay. Table 1 shows every combination (fuel plans down the side, rate tables across the top). Tables 2 and 3 show what each choice changes on its own, and table 4 shows what never changes.</p>
        <p style="margin-bottom:4px"><b>Rate tables (across the top)</b></p>
        <ul style="margin:0 0 10px 18px;padding:0">
<?php foreach ($RS as $sc): ?>          <li><b><?= h($sc['lab']) ?>:</b> <?= h($sc['k'] !== '' && isset($rsDesc[$sc['k']]) ? $rsDesc[$sc['k']] : 'Every rate in the table is raised by ' . $sc['lab'] . ', in that order.') ?></li>
<?php endforeach; ?>
        </ul>
        <p>How the rate change is worked out: each load the broker hauled is matched to its order. Its distance (miles, pickup to delivery) puts it in a 10-mile band, and its weight in tonnes (never less than <?= h((string)$minT) ?>) is multiplied by that band's rate per tonne. The extra pay under a scenario is the tonnes times the difference between the new rate and today's rate. Loads we cannot match to an order or a distance stay exactly as paid.</p>
        <p style="margin-bottom:4px"><b>Fuel plans (down the side)</b></p>
        <ul style="margin:0 0 10px 18px;padding:0">
<?php foreach ($FP as $fpl): ?>          <li><b><?= h($fpl['lab']) ?>:</b> <?= h($fpDescOf($fpl)) ?></li>
<?php endforeach; ?>
        </ul>
        <p style="margin-bottom:4px"><b>The figures</b></p>
        <ul style="margin:0 0 10px 18px;padding:0">
          <li><b>As paid:</b> what was really paid and deducted on the pay sheets for the dates chosen. This is the starting point everything is compared with, so the small change figure in table 1 is measured against it.</li>
          <li><b>Line-haul pay:</b> what the brokers earned for the loads they hauled (the Gross on each payment line). This is the only part the rate table changes.</li>
          <li><b>Total earnings:</b> line-haul pay plus any hourly, bonus and weekend pay, before anything is deducted.</li>
          <li><b>Fuel charged:</b> what the broker pays for fuel under that plan. Click a plan in table 3 to split it into <b>Yard</b> (fuel taken at our own yards) and <b>Cardlock</b> (fuel bought on the road). For the &ldquo;as deducted&rdquo; plan the split is an estimate, because the pay sheets do not record yard and cardlock dollars separately.</li>
          <li><b>DEF deducted:</b> diesel exhaust fluid charged to the broker. It is the same in every scenario.</li>
          <li><b>Other deductions:</b> everything else taken off the pay sheet (insurance, union dues, inspections and so on). Same in every scenario.</li>
          <li><b>Net pay:</b> the broker's take-home: total earnings, less fuel, DEF and other deductions.</li>
          <li><b>Change from net as paid:</b> how much more (+) or less (&minus;) the broker takes home than they really did. It is the extra line pay from the rate change, less any increase in fuel charged (or plus any decrease).</li>
        </ul>
        <p><b>Fuel price change %:</b> a what-if for the price of fuel. Entering 10 raises the fuel deducted on the sheets and the Broker-rate charge by 10%. Flat plans do not move, because they are fixed prices.</p>
        <p><b>Tip:</b> in table 1, read across a row to see what a rate increase does and down a column to see what a different fuel plan does. The top-left figure (Current rates with fuel as deducted) is net pay as paid. &ldquo;Current&rdquo; appears under every fuel plan because it is the rate table, not the fuel plan: the line pay is the same but the fuel charged differs, so the net differs.</p>
      </div>
    </details>

    <h3>Summary: every rate table and fuel plan</h3>
    <p class="sub">The totals for all <?= number_format($T['n']) ?> pay sheets in the dates chosen. Four small tables: the answer first (net pay for every combination), then what the rate table changes, what the fuel plan changes, and what never changes.</p>
<?php $sumSeq = 0;
$sumHtml = function (array $T) use ($m2, $sg, $cls, $plans, $cols, $NR, &$sumSeq, $rsTip, $fpTip, $FP, $chg) { ob_start();
$oth = $T['ded'] - $T['fuelSheet'] - $T['defSheet']; $lit = $T['yl'] + $T['rl']; $sid0 = ++$sumSeq; ?>
    <h4 style="margin:14px 0 2px">1. Net pay: every rate table with every fuel plan</h4>
    <p class="sub">The broker's take-home (before HST). Down the side is how we charge fuel; across the top is what we pay per tonne. The small figure is the change from net pay as paid (<?= $m2($T['net']) ?>). Read across a row to see what a rate increase does; read down a column to see what a different fuel plan does.</p>
    <div style="overflow-x:auto;max-width:100%"><table style="width:auto"><thead><tr><th class="l">Fuel plan / Rate table</th>
<?php foreach ($cols as $r => $cn): ?><th class="n pc<?= $r % 8 ?>" title="<?= h($rsTip[$r]) ?>"><?= h($cn) ?></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($plans as $p => $pn): ?>
      <tr><td class="l" title="<?= h($fpTip[$p]) ?>"><b><?= h($pn) ?></b></td>
<?php foreach ($cols as $r => $cn): $d = $T['delta'][$r]; $fch = $T['fuel'][$p] - $T['fuelSheet']; $v = $T['net'] + $d - $fch;
  $tip = 'Net pay as paid ' . $m2($T['net']) . ', plus ' . ($d == 0 ? 'no change in line pay (' . $cn . ' is the rate paid today)' : $sg($d) . ' extra line pay at ' . $cn) . ', less ' . (abs($fch) < 0.005 ? 'no change in fuel charged' : ($fch > 0 ? $m2($fch) . ' more fuel charged than the sheets deducted' : $m2(-$fch) . ' less fuel charged than the sheets deducted')) . ' = ' . $m2($v); ?>
        <td class="n pc<?= $r % 8 ?>" title="<?= h($tip) ?>"><b><?= $m2($v) ?></b><br><span class="<?= $cls($v - $T['net']) ?>" style="font-size:11px"><?= abs($v - $T['net']) < 0.005 ? 'no change' : $sg($v - $T['net']) ?></span></td>
<?php endforeach; ?></tr>
<?php endforeach; ?>
    </tbody></table></div>

    <h4 style="margin:16px 0 2px">2. What the rate table changes: line-haul pay</h4>
    <p class="sub">Only line-haul pay (and so total earnings) moves with the rate table. It is the same whatever the fuel plan.</p>
    <div style="overflow-x:auto;max-width:100%"><table style="width:auto"><thead><tr><th class="l"></th><th class="n" title="What the pay sheets really show">As paid</th>
<?php foreach ($cols as $r => $cn): ?><th class="n pc<?= $r % 8 ?>" title="<?= h($rsTip[$r]) ?>"><?= h($cn) ?></th><?php endforeach; ?></tr></thead><tbody>
      <tr><td class="l" title="What the brokers earned for the loads they hauled (the Gross on each payment line). The only pay the rate table changes.">Line-haul pay</td><td class="n"><?= $m2($T['cement']) ?></td>
<?php foreach ($cols as $r => $cn): ?><td class="n pc<?= $r % 8 ?>" title="<?= h('As paid ' . $m2($T['cement']) . ($T['delta'][$r] == 0 ? ', no change at ' . $cn : ', ' . $sg($T['delta'][$r]) . ' extra at ' . $cn)) ?>"><?= $m2($T['cement'] + $T['delta'][$r]) ?></td><?php endforeach; ?></tr>
      <tr><td class="l" title="Line-haul pay plus any hourly, bonus and weekend pay, before deductions.">Total earnings</td><td class="n"><?= $m2($T['earn']) ?></td>
<?php foreach ($cols as $r => $cn): ?><td class="n pc<?= $r % 8 ?>"><?= $m2($T['earn'] + $T['delta'][$r]) ?></td><?php endforeach; ?></tr>
      <tr class="tot"><td class="l" title="The extra the broker is paid compared with the pay sheets.">Extra pay vs as paid</td><td class="n"></td>
<?php foreach ($cols as $r => $cn): ?><td class="n pc<?= $r % 8 ?> <?= $cls($T['delta'][$r]) ?>"><?= abs($T['delta'][$r]) < 0.005 ? 'none' : $sg($T['delta'][$r]) ?></td><?php endforeach; ?></tr>
    </tbody></table></div>

    <h4 style="margin:16px 0 2px">3. What the fuel plan changes: fuel charged</h4>
    <p class="sub">Only fuel charged moves with the fuel plan. It is the same whatever the rate table. Click a plan to split it into yard fuel (taken at our yards) and cardlock fuel (bought on the road).<?= $chg != 0 ? ' The price of fuel has been moved ' . ($chg > 0 ? '+' : '') . h((string)$chg) . '% for the first two plans.' : '' ?> On the pay sheets: <?= number_format($T['yl']) ?> litres from yards, <?= number_format($T['rl']) ?> on the road. Deducted: <?= $m2($T['fuelSheet']) ?>.</p>
    <table style="width:auto"><thead><tr><th class="l">Fuel plan</th><th class="n">Fuel charged</th><th class="n" title="Fuel charged minus what the sheets deducted. Plus means the broker pays more than today; minus means less.">Broker pays vs deducted</th><th class="n">Average $/L</th></tr></thead><tbody>
<?php foreach ($plans as $p => $pn): $sid = $sid0 . '-' . $p; $vs = $T['fuel'][$p] - $T['fuelSheet']; ?>
      <tr class="fhead" data-s="<?= $sid ?>" style="cursor:pointer" title="<?= h($fpTip[$p] . ' Click to split yard and cardlock.') ?>"><td class="l"><span class="rcaret">&#9656;</span> <b><?= h($pn) ?></b></td><td class="n"><?= $m2($T['fuel'][$p]) ?></td><td class="n <?= abs($vs) < 0.005 ? 'zero' : ($vs > 0 ? 'dn' : 'up') ?>"><?= abs($vs) < 0.005 ? 'same' : ($vs > 0 ? $m2($vs) . ' more' : $m2(-$vs) . ' less') ?></td><td class="n"><?= $lit > 0 ? number_format($T['fuel'][$p] / $lit, 4) : '' ?></td></tr>
      <tr class="fsub" data-s="<?= $sid ?>" style="display:none"><td class="l">&nbsp;&nbsp;Yard</td><td class="n"><?= $m2($T['fuelY'][$p]) ?></td><td class="n"></td><td class="n"><?= $T['yl'] > 0 ? number_format($T['fuelY'][$p] / $T['yl'], 4) : '' ?></td></tr>
      <tr class="fsub" data-s="<?= $sid ?>" style="display:none"><td class="l">&nbsp;&nbsp;Cardlock</td><td class="n"><?= $m2($T['fuel'][$p] - $T['fuelY'][$p]) ?></td><td class="n"></td><td class="n"><?= $T['rl'] > 0 ? number_format(($T['fuel'][$p] - $T['fuelY'][$p]) / $T['rl'], 4) : '' ?></td></tr>
<?php endforeach; ?>
    </tbody></table>

    <h4 style="margin:16px 0 2px">4. What never changes, as paid</h4>
    <table style="width:auto"><tbody>
      <tr><td class="l">Total earnings</td><td class="n"><?= $m2($T['earn']) ?></td></tr>
      <tr><td class="l">less fuel deducted</td><td class="n"><?= $m2($T['fuelSheet']) ?></td></tr>
      <tr><td class="l" title="Diesel exhaust fluid charged to the broker. The same in every scenario.">less DEF deducted</td><td class="n"><?= $m2($T['defSheet']) ?></td></tr>
      <tr><td class="l" title="Insurance, union dues, inspections and so on. The same in every scenario.">less other deductions</td><td class="n"><?= $m2($oth) ?></td></tr>
      <tr class="tot"><td class="l">Net pay as paid</td><td class="n"><?= $m2($T['net']) ?></td></tr>
    </tbody></table>
<?php return ob_get_clean(); }; ?>
<?= $sumHtml($T) ?>
    <p class="sub" style="margin-top:6px">DEF: <?= number_format($T['defl'], 1) ?> litres on the pay sheets and <?= number_format($T['defN']) ?> DEF deduction line(s) found, <?= $m2($T['defSheet']) ?> in all.<?= ($T['defl'] > 0 && $T['defN'] == 0) ? ' The sheets show DEF litres but no deduction was found under the Category DEF or an item named DEF, so it may be keyed under another name.' : '' ?></p>
    <p class="sub" style="margin-top:6px">Does the rate table match what was paid? For the <?= number_format($T['matched']) ?> lines matched to an order, the sheets paid <?= $m2($T['mActual']) ?> and the Current rate table gives <?= $m2($T['mTable']) ?> (<?= $m2($T['mActual'] - $T['mTable']) ?> difference).</p>

    <h3>Every scenario, <?= $by === 'sheet' ? 'by unit and pay period' : 'by unit' ?></h3>
    <p class="sub"><?= $show === 'chg' ? 'Change from net pay as paid' : 'Net pay' ?> for each rate table (colour columns) under each way of charging fuel (groups). Net pay as paid and the fuel plans' own cost are on the left so every row can be compared across.<?= $by === 'sheet' ? ' Lines opens the payment lines of that pay sheet.' : '' ?></p>
    <div style="overflow-x:auto;max-width:100%">
    <table style="width:auto"><thead>
      <tr><th class="l" rowspan="2"><?= $by === 'sheet' ? 'Unit / Pay period end' : 'Unit' ?></th><th class="l" rowspan="2">Driver</th><th class="n" rowspan="2">Loads</th><th class="n" rowspan="2">Line pay as paid</th><th class="n" rowspan="2">Fuel deducted</th><th class="n" rowspan="2">Other deductions</th><th class="n" rowspan="2">Net as paid</th>
<?php foreach ($plans as $p => $pn): ?><th class="n" colspan="<?= $NR ?>" style="border-left:2px solid var(--navy);text-align:center" title="<?= h($fpTip[$p]) ?>">Fuel: <?= h($pn) ?></th><?php endforeach; ?></tr>
      <tr><?php foreach ($plans as $p => $pn): foreach ($cols as $r => $cn): ?><th class="n pc<?= $r % 8 ?>"<?= $r === 0 ? ' style="border-left:2px solid var(--navy)"' : '' ?> title="<?= h($rsTip[$r]) ?>"><?= h($cn) ?></th><?php endforeach; endforeach; ?></tr></thead><tbody>
<?php
$cell = function (array $x, int $r, int $p) use ($netOf, $show, $m2, $sg, $cls) {
    $v = $netOf($x, $r, $p); if ($v === null) return '<td class="n pc' . ($r % 8) . '"></td>';
    return $show === 'chg' ? '<td class="n pc' . ($r % 8) . ' ' . $cls($v - $x['net']) . '">' . $sg($v - $x['net']) . '</td>' : '<td class="n pc' . ($r % 8) . '">' . $m2($v) . '</td>';
};
$agg = function (array $sheets) use ($NR, $NP) {
    $a = ['loads' => 0, 'gross' => 0.0, 'fs' => 0.0, 'od' => 0.0, 'net' => 0.0, 'delta' => array_fill(0, $NR, 0.0), 'fuel' => array_fill(0, $NP, 0.0), 'fuelSheet' => 0.0, 'fnull' => array_fill(0, $NP, false)];
    foreach ($sheets as $x) {
        $a['loads'] += $x['loads']; $a['gross'] += $x['gross']; $a['fs'] += $x['fuelSheet']; $a['od'] += $x['ded'] - $x['fuelSheet']; $a['net'] += $x['net']; $a['fuelSheet'] += $x['fuelSheet'];
        for ($i = 0; $i < $NR; $i++) $a['delta'][$i] += $x['delta'][$i];
        for ($p = 0; $p < $NP; $p++) { if ($x['fuel'][$p] === null) $a['fnull'][$p] = true; else $a['fuel'][$p] += $x['fuel'][$p]; }
    }
    foreach ($a['fnull'] as $p => $nl) if ($nl) $a['fuel'][$p] = null;
    return $a;
};
$rowOf = function (string $label, string $dr, array $a, bool $bold, string $extra = '') use ($m2, $cell, $plans, $cols) {
    $h = '<tr' . ($bold ? ' style="font-weight:600"' : '') . '><td class="l">' . $label . $extra . '</td><td class="l">' . h($dr) . '</td><td class="n">' . number_format($a['loads']) . '</td><td class="n">' . $m2($a['gross']) . '</td><td class="n">' . $m2($a['fs']) . '</td><td class="n">' . $m2($a['od']) . '</td><td class="n">' . $m2($a['net']) . '</td>';
    foreach ($plans as $p => $pn) foreach ($cols as $r => $cn) $h .= str_replace('<td class="n pc' . ($r % 8) . '', '<td class="n pc' . ($r % 8) . ($r === 0 ? ' f' : ''), $cell($a, $r, $p));
    return $h . '</tr>';
};
foreach ($U as $un => $ud) {
    $a = $agg($ud['sheets']);
    // rows of a unit are the same shape as a sheet, so the same cell code is used
    $a['net'] = $a['net']; 
    echo $rowOf('<a class="lnk" href="' . h($qs(['u' => $un, 'ln' => null])) . '#unitsum" title="Show this unit\'s summary">Unit ' . h($un) . '</a>', $ud['dr'], $a, true);
    if ($by === 'sheet') foreach ($ud['sheets'] as $x) echo $rowOf(h($x['pp']) . ' &nbsp;<a class="lnk" href="' . h($qs(['ln' => $x['id']])) . '#lines">Lines</a>', $x['dr'], $agg([$x]), false);
}
echo str_replace('<tr>', '<tr class="tot">', $rowOf('Total', '', $agg($S), false));
?>
    </tbody></table></div>
    <p class="sub" style="margin-top:6px">Line pay as paid is the Gross of the payment lines. Other deductions are everything deducted except fuel (DEF counts as other). Hourly, bonus and weekend pay are as paid.</p>

<?php if ($uSel !== '' && isset($U[$uSel])): $ud2 = $U[$uSel]; ?>
    <h3 id="unitsum">Unit <?= h($uSel) ?><?= $ud2['dr'] !== '' ? ', ' . h($ud2['dr']) : '' ?>: summary under every scenario</h3>
    <p class="sub">The same summary for this unit's <?= count($ud2['sheets']) ?> pay sheet(s). Payment lines: <?php foreach ($ud2['sheets'] as $x2): ?><a class="lnk" href="<?= h($qs(['ln' => $x2['id']])) ?>#lines"><?= h($x2['pp']) ?></a> &nbsp;<?php endforeach; ?></p>
    <?= $sumHtml($totals($ud2['sheets'])) ?>
<?php endif; ?>

<?php if ($lnSet): ?>
    <h3 id="lines">Payment lines: unit <?= h($lnSet['unit']) ?>, pay period ending <?= h($lnSet['pp']) ?></h3>
    <p class="sub">Each line as paid, matched to its order (Billed Miles, Total Weight, <?= h((string)$minT) ?> t minimum). "Table, Current" is tonnes &times; the Current rate for the band; the difference is what was paid over or under it. The last columns are the line pay under each increase.</p>
    <table style="width:auto"><thead><tr><th class="l">Line</th><th class="l">Order</th><th class="l">Date</th><th class="l">From</th><th class="l">To</th><th class="n">Billed miles</th><th class="l">Band</th><th class="n">Tonnes paid</th><th class="n">Paid (Gross)</th>
<th class="n">Table, Current</th><?php foreach ($cols as $i => $cn): if ($RS[$i]['k'] === 'cur') continue; ?><th class="n pc<?= $i % 8 ?>"><?= h($cn) ?></th><?php endforeach; ?><th class="n">Paid vs table</th></tr></thead><tbody>
<?php foreach ($lines as $L): $mi = $L['mi'] === null ? null : (float)$L['mi']; $bd = ($L['hasOrd'] && $mi !== null && $mi > 0) ? intdiv((int)ceil($mi) - 1, 10) : -1; $ok = $bd >= 0 && $bd < $NB; $tw = max((float)$L['wt'], $minT); $g = (float)$L['gross']; ?>
      <tr><td class="l"><?= h($L['ln']) ?></td><td class="l"><?= h($L['ord']) ?></td><td class="l"><?= h($L['d']) ?></td><td class="l"><?= h($L['sc']) ?></td><td class="l"><?= h($L['cc']) ?></td><td class="n"><?= $mi === null ? '' : number_format($mi, 1) ?></td><td class="l"><?= !$L['hasOrd'] ? 'No order' : ($mi === null || $mi <= 0 ? 'No miles' : ($bd >= $NB ? 'Over 650' : $rows[$bd][0] . '-' . $rows[$bd][1])) ?></td><td class="n"><?= $ok ? $tn($tw) : '' ?></td><td class="n"><?= $m2($g) ?></td>
<td class="n"><?= $ok ? $m2($tw * $RT0[$bd]) : '' ?></td><?php foreach ($cols as $i => $cn): if ($RS[$i]['k'] === 'cur') continue; ?><td class="n pc<?= $i % 8 ?>"><?= $ok ? $m2($g + $tw * ($RT[$i][$bd] - $RT0[$bd])) : $m2($g) ?></td><?php endforeach; ?><td class="n <?= $ok ? $cls($g - $tw * $RT0[$bd]) : 'zero' ?>"><?= $ok ? $sg($g - $tw * $RT0[$bd]) : '' ?></td></tr>
<?php endforeach; if (!$lines): ?><tr><td class="l" colspan="15">No payment lines on this sheet.</td></tr><?php endif; ?>
    </tbody></table>
    <p class="sub" style="margin-top:6px">Under each increase, a line shows what was paid plus tonnes &times; (scenario rate &minus; Current rate), so a line paid above or below the table keeps its difference. Lines with no matching order stay as paid.</p>
<?php endif; ?>
<?php endif; ?>

    <details class="rt"><summary>Rates used ($ per tonne; the table dated 21-Oct-2026 and any scenarios you added)</summary>
      <table><thead><tr><th class="l">Miles</th><?php foreach ($cols as $i => $cn): ?><th class="n pc<?= $i % 8 ?>"><?= h($cn) ?></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($rows as $b => $r): ?><tr><td class="l"><?= $r[0] ?>-<?= $r[1] ?></td><?php foreach ($cols as $i => $cn): ?><td class="n pc<?= $i % 8 ?>"><?= number_format($RT[$i][$b], 2) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
      </tbody></table></details>
  </div></div>
</div>
<script>
(function () {
  var RSB = <?= json_encode(array_map(function ($d) { return $d[1]; }, $RSB)) ?>, FSB = <?= json_encode($FSB) ?>;
  var rs = <?= json_encode($RSkeys) ?>, fs = <?= json_encode($FPkeys) ?>;
  var RSLAB = <?= json_encode(array_combine($RSkeys, array_column($RS, 'lab'))) ?>, FSLAB = <?= json_encode(array_combine($FPkeys, array_column($FP, 'lab'))) ?>;
  var fh = document.querySelectorAll('tr.fhead');
  for (var q = 0; q < fh.length; q++) fh[q].addEventListener('click', function () {
    var id = this.getAttribute('data-s'), open = !this.classList.contains('open');
    this.classList.toggle('open', open); this.querySelector('.rcaret').innerHTML = open ? '&#9662;' : '&#9656;';
    var k = document.querySelectorAll('tr.fsub[data-s="' + id + '"]');
    for (var j = 0; j < k.length; j++) k[j].style.display = open ? '' : 'none';
  });
  function $(id) { return document.getElementById(id); }
  function esc(t) { return String(t).replace(/&/g, '&amp;').replace(/</g, '&lt;'); }
  function draw(boxId, builtin, list, labs, kind) {
    var h = '', k;
    Object.keys(builtin).forEach(function (b) { h += '<label style="display:block;cursor:pointer"><input type="checkbox" data-k="' + b + '"' + (list.indexOf(b) >= 0 ? ' checked' : '') + '> ' + esc(builtin[b]) + '</label>'; });
    list.forEach(function (t, i) { if (!builtin[t]) h += '<div>&#10003; ' + esc(labs[t] || t) + ' <a href="#" data-del="' + i + '" style="color:#8e2c27;text-decoration:none" title="Remove">&times;</a></div>'; });
    $(boxId).innerHTML = h;
    $(boxId).onclick = function (e) {
      var t = e.target;
      if (t.getAttribute && t.getAttribute('data-del') !== null) { e.preventDefault(); list.splice(parseInt(t.getAttribute('data-del'), 10), 1); apply(); }
      else if (t.type === 'checkbox') {
        var key = t.getAttribute('data-k'), at = list.indexOf(key);
        if (t.checked && at < 0) list.push(key); else if (!t.checked && at >= 0) list.splice(at, 1);
        // keep built-ins in their usual order, custom ones after
        var order = Object.keys(builtin), bi = list.filter(function (x) { return builtin[x]; }).sort(function (a, b) { return order.indexOf(a) - order.indexOf(b); }), cu = list.filter(function (x) { return !builtin[x]; });
        list.length = 0; bi.concat(cu).forEach(function (x) { list.push(x); });
        apply();
      }
    };
  }
  function sync() { $('rsIn').value = rs.length ? rs.join(',') : 'cur'; $('fsIn').value = fs.length ? fs.join(',') : 'sheet'; }
  function apply() { sync(); $('scnIn').value = '1'; $('f').submit(); }
  function redraw() { sync(); draw('rsList', RSB, rs, RSLAB, 'rs'); draw('fsList', FSB, fs, FSLAB, 'fs'); }
  function num(id) { var v = $(id).value; return v === '' || isNaN(parseFloat(v)) ? null : parseFloat(v); }
  $('rsAdd').onclick = function () {
    var steps = [], a = num('rsA'), p1 = num('rsP1'), p2 = num('rsP2');
    if (a !== null) steps.push('a' + a); if (p1 !== null) steps.push('p' + p1); if (p2 !== null) steps.push('p' + p2);
    if (!steps.length) return;
    var t = 'x:' + steps.join('+'), lab = steps.map(function (s) { var v = parseFloat(s.slice(1)); return s[0] === 'a' ? (v < 0 ? '-$' : '+$') + Math.abs(v).toFixed(2) : (v < 0 ? '' : '+') + v + '%'; }).join(' then ');
    if (rs.indexOf(t) < 0) { rs.push(t); RSLAB[t] = lab; }
    $('rsA').value = $('rsP1').value = $('rsP2').value = ''; redraw(); apply();
  };
  $('fsType').onchange = function () { $('fsB').style.display = this.value === 'yc' ? '' : 'none'; $('fsA').placeholder = this.value === 'yc' ? 'yard $/L' : '$/L'; };
  $('fsAdd').onclick = function () {
    var ty = $('fsType').value, a = num('fsA'), b = num('fsB'), t, lab;
    if (a === null || (ty === 'yc' && b === null)) return;
    if (ty === 'flat') { t = 'flat:' + a; lab = 'Flat $' + a.toFixed(2) + ' per litre'; }
    else if (ty === 'yc') { t = 'yc:' + a + ':' + b; lab = 'Flat yard $' + a.toFixed(2) + ' / cardlock $' + b.toFixed(2); }
    else { t = 'bp:' + a; lab = 'Broker rates ' + (a < 0 ? '-' : '+') + '$' + Math.abs(a).toFixed(3) + ' per litre'; }
    if (fs.indexOf(t) < 0) { fs.push(t); FSLAB[t] = lab; }
    $('fsA').value = $('fsB').value = ''; redraw(); apply();
  };
  $('scnApply').onclick = apply;
  redraw();
})();
</script>
</body>
</html>
