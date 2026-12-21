<?php
/**
 * Customer Rates > one account > Contract Audit: the contract rules of the account (rates.php lanes, fuel surcharge program, accessorial policy; see rules.php) run against the completed TMW orders of the account.
 *   1. Fuel surcharge: each order's surcharge against the schedule for its pickup month (the FCA price issued the last Thursday of the month before).
 *   2. Line haul: each order's line haul against the lane rate x tons (primary or backup plant rate).
 *   3. Accessorials: each TMW accessorial line against the contract charge (rate, maximum hours, flat amounts), the Holiday & Sunday premium against the delivery date, and lines the contract has no charge for.
 * Read only (report_ro). Orders = dbo.OrdersReporting (Bill To ID = the account's TMW code), charges = dbo.OrderAccessorials, FCA prices = dbo.FuelPrice 'FCA Weekly'. Differences are "billed less contract":
 * positive = billed more than the contract allows, negative = billed less than the contract gives.
 */
$pageTitle = 'Customer Rates - Contract Audit';
require __DIR__ . '/../includes/functions.php';
if (is_file(__DIR__ . '/../includes/hub-side.php')) require_once __DIR__ . '/../includes/hub-side.php';
require_page_access('customer-rates');
require __DIR__ . '/lib.php';
require __DIR__ . '/rules_lib.php';
$pdo = get_pdo();
$cid = (int)($_GET['id'] ?? 0); $err = ''; $c = null; $R = null;
if ($cid) {
    try {
        $st = $pdo->prepare("SELECT CustomerID, Name, TMWCode, CONVERT(varchar(10), EffectiveDate, 23) AS Eff, CONVERT(varchar(10), ExpiryDate, 23) AS Exp, CONVERT(varchar(10), ExtendedTo, 23) AS Ext FROM dbo.RateCustomer WHERE CustomerID = :c");
        $st->execute([':c' => $cid]); $c = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    } catch (Throwable $e) { $err = 'The customer could not be read: ' . safe_err($e); }
}
if (!$c && !$err) { http_response_code(404); exit('Customer not found'); }
$R = rr_load($pdo, $cid); if ($R['error']) $err = 'The contract rules could not be read -- have sql/266 and sql/267 been run? ' . safe_err(new RuntimeException($R['error']));
$prog = $R['program']; $rules = $R['rules'];
// accounts with no formal contract: the checks the AGREEMENT TERMS give (detention, weekend / holiday premiums, minimum tons and hours) are added, except for a check the account already has as a rule (a contract rule wins)
$derived = []; if (!$err && $cid) { $have = []; foreach ($rules as $r0) $have[$r0['RuleCode']] = true;
    $titles = []; foreach ($rules as $r0) if ($r0['Kind'] === 'ACCESSORIAL') $titles[] = strtolower((string)$r0['Title']);
    foreach (rr_terms_rules(rr_term_texts($pdo, $cid), rr_common_words($pdo), $titles) as $dr) if (empty($have[$dr['code']])) { $rules[] = $dr['row']; $derived[$dr['code']] = $dr; } } $lanes = $R['lanes']; $addons = $R['addons'] ?? []; $bands = $R['bands'] ?? []; $rcode0 = []; foreach ($rules as $r0) $rcode0[$r0['RuleCode']] = $r0; $stopBy = []; $gpsBy = [];
$anyHourly = false; foreach (array_merge($lanes, $addons) as $l0) if (rr_unit_of($l0['TblUnit'] ?? $l0['RateUnit'] ?? '') === 'hour') $anyHourly = true;
// the agreement's minimum hours: a MIN_HOURS rule, else read from the agreement terms ("Minimum hourly charge is 5 hours")
$minHours = (isset($rcode0['MIN_HOURS']) && $rcode0['MIN_HOURS']['Charge'] !== null && (float)$rcode0['MIN_HOURS']['Charge'] > 0) ? (float)$rcode0['MIN_HOURS']['Charge'] : null; $minHSrc = $minHours !== null ? 'the MIN_HOURS rule' : '';
$blockMin = (isset($rcode0['MIN_HOURS']) && (int)$rcode0['MIN_HOURS']['IncrementMinutes'] > 0) ? (int)$rcode0['MIN_HOURS']['IncrementMinutes'] : 15;   // the billing block of an hourly lane, in minutes (15 unless the rule says otherwise)
if ($anyHourly && $minHours === null && $cid) { try { $mq = $pdo->prepare("SELECT TermText FROM dbo.RateTerm WHERE CustomerID = :c ORDER BY SortOrder, TermID"); $mq->execute([':c' => $cid]); foreach ($mq->fetchAll(PDO::FETCH_COLUMN) as $tt) if (preg_match('/minimum[^.\d]{0,40}?(\d+(?:\.\d+)?)\s*(?:hours?|hrs?)\b/i', (string)$tt, $mm)) { $minHours = (float)$mm[1]; $minHSrc = 'the agreement terms'; break; } } catch (Throwable $e) { } }
$isDate = function ($s) { return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4)); };
$today = date('Y-m-d'); $start = ($prog['Eff'] ?? null) ?: ($c['Eff'] ?? null) ?: date('Y-01-01');
$to = $isDate($_GET['to'] ?? '') ? $_GET['to'] : $today; $from = $isDate($_GET['from'] ?? '') ? $_GET['from'] : $start;
if ($from > $to) { $t = $from; $from = $to; $to = $t; }
if ((strtotime($to) - strtotime($from)) > 800 * 86400) $from = date('Y-m-d', strtotime($to . ' -800 days'));
$wd = in_array($_GET['wt'] ?? '1', ['1', '1000', '2204.62'], true) ? (float)($_GET['wt'] ?? 1) : 1.0;     // what the order weight is in: tonnes, kilograms or pounds
$fw = ($_GET['fw'] ?? 'cur') === 'next' ? 'next' : 'cur';
$tol = $prog ? (float)$prog['Tolerance'] : 0.15; $rtol = 0.5;     // surcharge points / line-haul percent that still count as matching
$base = $prog ? (float)$prog['BasePrice'] : 0.0; $portion = $prog ? (float)$prog['FuelPortion'] : 0.0;
$pctMode = $prog && in_array($prog['PriceSource'], ['FCATL', 'FCAHEAVY', 'FCALTL'], true);   // a share of the prior month's average FCA surcharge % (TL, Heavy TL or LTL) instead of a price schedule
$avgMode = $prog && !$pctMode && ($prog['Timing'] ?? '') === 'AVGPRIOR';   // the surcharge from the AVERAGE FCA price of the previous month and the contract formula (Amrize ECAN table)
$amrSheet = $avgMode ? rr_amrize_months() : [];
$pctLbl = $pctMode ? ['FCATL' => 'TL', 'FCAHEAVY' => 'Heavy TL', 'FCALTL' => 'LTL'][$prog['PriceSource']] : ''; $pctMonths = [];
$errors = []; $orders = []; $lines = []; $weeks = []; $noOrder = []; $where2 = [];
if (!$err && $c) {
    $where = "o.[Order Status] = 'CMP'"; $bind = [];
    $codes = rates_codes($c['TMWCode'] ?? '');
    if ($codes) { [$inT, $bT] = rates_in($codes, 't'); $where .= " AND o.[Bill To ID] IN $inT"; $bind += $bT; [$inA, $bA] = rates_in($codes, 'u'); }
    else $where = null;
    if ($where !== null) {
        $pdExpr = "CAST(ISNULL(o.[Pickup Arrival], ISNULL(o.[Pickup Departure], o.[Delivery Date Only])) AS date)";
        try {
            $hasPA = (bool)$pdo->query("SELECT COL_LENGTH('dbo.OrdersReporting', 'Pickup Arrival')")->fetchColumn() && (bool)$pdo->query("SELECT COL_LENGTH('dbo.OrdersReporting', 'Pickup Departure')")->fetchColumn();
            if (!$hasPA) $pdExpr = "CAST(o.[Delivery Date Only] AS date)";
        } catch (Throwable $e) { $pdExpr = "CAST(o.[Delivery Date Only] AS date)"; }
        $where .= " AND $pdExpr >= '$from' AND $pdExpr < DATEADD(day, 1, '$to')";
        try {
            $st = $pdo->prepare("SELECT o.[Order Number] AS Ord, CONVERT(varchar(10), $pdExpr, 120) AS Pu, CONVERT(varchar(10), CAST(o.[Delivery Date Only] AS date), 120) AS Dd,
                                        o.[Shipper City] AS SC, o.[Consignee] AS Cn, o.[Consignee ID] AS CnId, o.[Consignee City] AS DC, o.[Consignee Province] AS DP, o.[Total Weight] AS Wt, o.[Billed Miles] AS Bm, o.[Line Haul Revenue] AS Lh, o.[Fuel Surcharge] AS Fsc
                                 FROM [DBA].[dbo].[OrdersReporting] o WHERE $where ORDER BY $pdExpr, o.[Order Number]");
            $st->execute($bind); $orders = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { $errors[] = 'The orders could not be read: ' . safe_err($e); }
        // the charge lines: dbo.OrderAccessorials is loaded from TMW invoicing (invoice detail), so it holds the S-invoice (miscellaneous) charges too. Lines linked to an order come through the order join;
        // the S lines TMW could not link to an order ([Link Method] = 'Unlinked') join to no order and are found by [Bill To ID] and [Bill Date]. [Unit] (hours or minutes) is used when the table has it.
        $hasUnit = false; $hasBT = false;
        try { $hasUnit = (bool)$pdo->query("SELECT COL_LENGTH('dbo.OrderAccessorials', 'Unit')")->fetchColumn(); $hasBT = (bool)$pdo->query("SELECT COL_LENGTH('dbo.OrderAccessorials', 'Bill To ID')")->fetchColumn() && (bool)$pdo->query("SELECT COL_LENGTH('dbo.OrderAccessorials', 'Bill Date')")->fetchColumn(); } catch (Throwable $e) { }
        $unitSel = $hasUnit ? ", A.[Unit] AS Unit" : ", CAST(NULL AS varchar(10)) AS Unit";
        if ($orders) {
            try {
                $st = $pdo->prepare("SELECT A.[Order Number] AS Ord, A.[Charge Code] AS Code, A.[Charge Description] AS Descr, A.[Quantity] AS Qty, A.[Rate] AS Rate, A.[Amount] AS Amt$unitSel
                                     FROM [DBA].[dbo].[OrderAccessorials] A WHERE A.[Category] = 'Accessorial' AND A.[Order Number] IN (SELECT o.[Order Number] FROM [DBA].[dbo].[OrdersReporting] o WHERE $where)");
                $st->execute($bind); $lines = $st->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) { $errors[] = 'The accessorial charges could not be read (report_ro needs SELECT on dbo.OrderAccessorials, sql/75): ' . safe_err($e); }
        }
        if ($hasBT) {   // where this bill-to's charge lines are, by how TMW linked them: how many sit on orders in these dates, on other orders, or on no order
            try { $st = $pdo->prepare("SELECT A.[Link Method] AS LM, COUNT(*) AS N, SUM(A.[Amount]) AS Amt, SUM(CASE WHEN w.N1 IS NOT NULL THEN 1 ELSE 0 END) AS InWin, SUM(CASE WHEN x.N1 IS NOT NULL THEN 1 ELSE 0 END) AS InOrd
                                       FROM [DBA].[dbo].[OrderAccessorials] A
                                       LEFT JOIN (SELECT DISTINCT o.[Order Number] AS N1 FROM [DBA].[dbo].[OrdersReporting] o WHERE $where) w ON w.N1 = A.[Order Number]
                                       LEFT JOIN (SELECT DISTINCT o2.[Order Number] AS N1 FROM [DBA].[dbo].[OrdersReporting] o2) x ON x.N1 = A.[Order Number]
                                       WHERE A.[Category] = 'Accessorial' AND A.[Bill To ID] IN $inA AND A.[Bill Date] >= :f2 AND A.[Bill Date] < DATEADD(day, 1, :e2) GROUP BY A.[Link Method]");
                $st->execute($bind + $bA + [':f2' => $from, ':e2' => $to]); $where2 = $st->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) { $where2 = []; $errors[] = 'The summary of where the charge lines are could not be read: ' . safe_err($e); }
            try { $st = $pdo->prepare("SELECT CASE WHEN A.[Link Method] = 'Unlinked' THEN A.[Source Invoice] ELSE A.[Order Number] END AS Ord, A.[Link Method] AS LM, CONVERT(varchar(10), A.[Bill Date], 120) AS Pu, A.[Charge Code] AS Code, A.[Charge Description] AS Descr, A.[Quantity] AS Qty, A.[Rate] AS Rate, A.[Amount] AS Amt$unitSel
                                       FROM [DBA].[dbo].[OrderAccessorials] A WHERE A.[Category] = 'Accessorial' AND A.[Bill To ID] IN $inA AND A.[Bill Date] >= :f2 AND A.[Bill Date] < DATEADD(day, 1, :e2)
                                         AND NOT EXISTS (SELECT 1 FROM [DBA].[dbo].[OrdersReporting] o WHERE o.[Order Number] = A.[Order Number] AND $where)");
                $st->execute($bind + $bA + [':f2' => $from, ':e2' => $to]); $noOrder = $st->fetchAll(PDO::FETCH_ASSOC);   // S lines with no order, and lines on orders outside these pickup dates / outside the Orders table: by bill date
            } catch (Throwable $e) { $errors[] = 'The invoice lines on no order in these dates could not be read: ' . safe_err($e); }
        }
        // detention: the entered on-site times of the pickup / delivery (dbo.OrderStops) and, for deliveries, the GPS ones (dbo.OrderGpsStops)
        if (isset($rcode0['LOAD_DET']) || isset($rcode0['UNLOAD_DET']) || isset($rcode0['MIN_HOURS']) || $anyHourly) {
            try {
                $st = $pdo->prepare("SELECT s.[Order Number] AS Ord, s.[Stop Type] AS Typ, s.[Stop Seq] AS Sq, CONVERT(varchar(19), s.[Arrival], 120) AS Arr, CONVERT(varchar(19), s.[Departure], 120) AS Dep, CONVERT(varchar(19), s.[Appt Latest], 120) AS Appt
                                     FROM [DBA].[dbo].[OrderStops] s WHERE s.[Stop Type] IN ('PUP', 'DRP') AND s.[Stop Status] = 'DNE' AND s.[Order Number] IN (SELECT o.[Order Number] FROM [DBA].[dbo].[OrdersReporting] o WHERE $where)");
                $st->execute($bind);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $k = trim((string)$r['Ord']); $ty = $r['Typ'] === 'PUP' ? 'pup' : 'drp'; $sq = (int)$r['Sq'];
                    if (!isset($stopBy[$k][$ty]) || ($ty === 'pup' ? $sq < $stopBy[$k][$ty]['sq'] : $sq > $stopBy[$k][$ty]['sq'])) $stopBy[$k][$ty] = ['sq' => $sq, 'arr' => $r['Arr'], 'dep' => $r['Dep'], 'appt' => $r['Appt']]; }   // the first pickup, the last delivery
            } catch (Throwable $e) { $errors[] = 'The stop times could not be read, so detention cannot be checked (report_ro needs SELECT on dbo.OrderStops, sql/82): ' . safe_err($e); }
            try {
                $st = $pdo->prepare("SELECT g.OrderNo AS Ord, CONVERT(varchar(19), g.GpsArrive, 120) AS Arr, CONVERT(varchar(19), g.GpsDepart, 120) AS Dep FROM [DBA].[dbo].[OrderGpsStops] g WHERE g.GpsArrive IS NOT NULL AND g.GpsDepart IS NOT NULL AND g.OrderNo IN (SELECT LTRIM(RTRIM(o.[Order Number])) FROM [DBA].[dbo].[OrdersReporting] o WHERE $where)");
                $st->execute($bind); foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $gpsBy[trim((string)$r['Ord'])] = ['arr' => $r['Arr'], 'dep' => $r['Dep']];
            } catch (Throwable $e) { }   // no GPS stops table or no access: the entered times are used alone
        }
        try { if ($pctMode) $pctMonths = rr_fca_pct_months($pdo, ['FCATL' => 'CanadaTLPct', 'FCAHEAVY' => 'CanadaHeavyTLPct', 'FCALTL' => 'CanadaLTLPct'][$prog['PriceSource']]); else $weeks = rr_fca_weeks($pdo); } catch (Throwable $e) { $errors[] = ($pctMode ? 'The FCA ' . $pctLbl . ' % could not be read (dbo.FuelPriceFcaDetail, loaded by the fuel import): ' : 'The FCA prices could not be read: ') . safe_err($e); }
    }
}
$num = function ($v) { return ($v === null || $v === '') ? null : (float)$v; };
$unitFix = function (array $l) use ($num) {   // a quantity in minutes (Unit MIN) is turned into hours, and its rate per minute into a rate per hour
    $q = $num($l['Qty']); $r = $num($l['Rate']); if (preg_match('/^MIN/i', trim((string)($l['Unit'] ?? ''))) && $q !== null) { $q /= 60; if ($r !== null) $r *= 60; } return [$q, $r]; };
$rcode = []; foreach ($rules as $r) $rcode[$r['RuleCode']] = $r; $minTons = (isset($rcode['MIN_TONS']) && $rcode['MIN_TONS']['Charge'] !== null && (float)$rcode['MIN_TONS']['Charge'] > 0) ? (float)$rcode['MIN_TONS']['Charge'] : null;
// no MIN_TONS rule: the minimum tonnage is read from an agreement term such as "Minimum tonnage charged per load: 35 ton."
if ($minTons === null && $cid) { try { $tq = $pdo->prepare("SELECT TermText FROM dbo.RateTerm WHERE CustomerID = :c ORDER BY SortOrder, TermID"); $tq->execute([':c' => $cid]); foreach ($tq->fetchAll(PDO::FETCH_COLUMN) as $tt) if (preg_match('/minimum\s+(?:tonnage|weight)[^.\d]{0,60}?(\d+(?:\.\d+)?)\s*(?:metric\s+)?(?:tons?|tonnes?)\b/i', (string)$tt, $mm) && (float)$mm[1] > 0) { $minTons = (float)$mm[1]; break; } } catch (Throwable $e) { } }
// credit memos (negative) and rebills are separate invoices, so lines are netted per order and charge: the credit cancels the original and what is left is checked (a quantity in minutes becomes hours first)
$net = function (array $ls) use ($unitFix, $num) {
    $g = [];
    foreach ($ls as $l) { $amt = $num($l['Amt']); if ($amt === null) continue; [$q, $r] = $unitFix($l); if ($q !== null) $q = abs($q) * ($amt < 0 ? -1 : 1);
        $k = trim((string)$l['Ord']) . '|' . trim((string)$l['Code']) . '|' . trim((string)$l['Descr']);
        if (!isset($g[$k])) { $g[$k] = $l; $g[$k]['Amt'] = 0.0; $g[$k]['Qty'] = null; $g[$k]['Rate'] = $r; $g[$k]['Unit'] = null; $g[$k]['n'] = 0; }
        $g[$k]['Amt'] += $amt; if ($q !== null) $g[$k]['Qty'] = ($g[$k]['Qty'] ?? 0.0) + $q; $g[$k]['n']++; }
    $out = []; foreach ($g as $l) { if (abs($l['Amt']) < 0.005) continue; if ($l['n'] > 1 && $l['Qty'] !== null && abs($l['Qty']) > 1e-9) $l['Rate'] = $l['Amt'] / $l['Qty']; $out[] = $l; }
    return $out; };
$lines = $net($lines); $noOrder = $net($noOrder);
$linesBy = []; foreach ($lines as $l) $linesBy[trim((string)$l['Ord'])][] = $l;
$F = []; $mon = []; $rule = []; $other = []; $S = ['n' => 0, 'fsc' => 0, 'fscOk' => 0, 'rate' => 0, 'rateOk' => 0, 'prem' => 0, 'premMiss' => 0.0, 'over' => 0.0, 'under' => 0.0, 'flag' => 0, 'nolane' => 0, 'noprice' => 0, 'det' => 0, 'detOk' => 0, 'detNo' => 0];
foreach ($rules as $r) if ($r['Kind'] === 'ACCESSORIAL') $rule[$r['RuleCode']] = ['r' => $r, 'lines' => 0, 'orders' => [], 'amt' => 0.0, 'flag' => 0, 'diff' => 0.0];
$add = function (string $type, array $o, string $what, ?float $billed, ?float $contract, ?float $diff) use (&$F, &$S) {
    $F[] = ['type' => $type, 'ord' => trim((string)$o['Ord']), 'pu' => $o['Pu'], 'cn' => trim((string)$o['Cn']), 'city' => trim((string)$o['DC']), 'what' => $what, 'billed' => $billed, 'contract' => $contract, 'diff' => $diff];
    if ($diff !== null && in_array($type, ['fsc', 'rate', 'prem', 'acc', 'det'], true)) { if ($diff > 0.005) $S['over'] += $diff; elseif ($diff < -0.005) $S['under'] += $diff; }
};
$money = function ($v, $d = 2) { return $v === null ? '' : ($v < 0 ? '-$' : '$') . number_format(abs((float)$v), $d); };
$pct = function ($v, $d = 1) { return $v === null ? '' : number_format((float)$v, $d) . '%'; };

// an hourly lane rate (the rate table's unit is per hour): the line haul should be the rate x the hours, at least the agreement's minimum hours. The hours are the pickup arrival to the last delivery departure on the stops.
$hourChk = function (array $rates, array $o, float $lh, string $lab, array $alt = []) use (&$S, $add, $money, $minHours, $minHSrc, $stopBy, $blockMin) {
    $k = trim((string)$o['Ord']); $el = null; $p0 = $stopBy[$k]['pup']['arr'] ?? null; $d0 = $stopBy[$k]['drp']['dep'] ?? ($stopBy[$k]['drp']['arr'] ?? null);
    if ($p0 && $d0) { $h0 = (strtotime($d0) - strtotime($p0)) / 3600; if ($h0 > 0 && $h0 < 72) $el = $h0; }
    $target = max($minHours ?? 0, $el ?? 0); $rate = null;
    foreach ($rates as $rt) { if ($rt <= 0) continue; if ($rate === null || ($target > 0 ? abs($lh - $rt * $target) < abs($lh - $rate * $target) : false)) $rate = $rt; }
    if ($rate === null) return; $S['rate']++; $impl = $lh / $rate; $hf = function ($h) { return rr_hours($h); };
    $base = 'Hourly rate ' . $money($rate) . ' (' . $lab . '): the line haul ' . $money($lh) . ' is ' . $hf($impl);
    if ($minHours !== null && $impl < $minHours - 0.01) { $add('rate', $o, $base . ', below the agreement\'s minimum of ' . $hf($minHours) . ' (from ' . $minHSrc . ')', $lh, $rate * $minHours, $lh - $rate * $minHours); return; }
    $nb = 60 / $blockMin; $hint = '';   // another rate on file for this lane (an earlier year's) that gives a whole number of blocks at or above the minimum: most likely the rate the invoice was made at
    foreach ($alt as $ar) { if ($ar <= 0 || abs($ar - $rate) < 0.005) continue; $i2 = $lh / $ar; if (abs($i2 * $nb - round($i2 * $nb)) <= 0.02 && ($minHours === null || $i2 >= $minHours - 0.01)) { $hint = '. The line haul is exactly ' . $hf($i2) . ' at ' . $money($ar) . ', another rate on file for this lane, so it was probably billed at that rate'; break; } }
    $blk = abs($impl * $nb - round($impl * $nb)) > 0.02;   // hours are billed in blocks ($blockMin minutes: 1 / $nb of the hourly rate each)
    if ($blk) { $add('rate', $o, $base . ', which is not a whole number of ' . $blockMin . ' minute blocks (each is ' . $money($rate / $nb) . ')' . $hint, $lh, null, null); return; }
    if ($el !== null) {
        $bh = max($minHours ?? 0, ceil($el * $nb - 0.01) / $nb); $exp = $rate * $bh;   // the time on the stops, rounded up to the next block, never less than the minimum
        if (abs($lh - $exp) <= max(1.0, 0.005 * $lh)) { $S['rateOk']++; return; }
        $why = ', but the stops show ' . $hf($el) . ' from pickup arrival to delivery departure, ' . $hf($bh) . ' in ' . $blockMin . ' minute blocks' . ($minHours !== null ? ' (minimum ' . $hf($minHours) . ')' : '') . $hint;
        $add('rate', $o, $base . $why, $lh, $exp, $lh - $exp); return;
    }
    if ($minHours !== null && abs($impl - $minHours) <= 0.01) { $S['rateOk']++; return; }   // billed exactly the minimum: nothing to check it against
    $add('rate', $o, $base . '; there are no pickup / delivery times on the order to check the hours against', $lh, null, null);
};foreach ($orders as $o) {
    $S['n']++; $lh = (float)$o['Lh']; $fsc = (float)$o['Fsc']; $ym = substr($o['Pu'], 0, 7); $t = $num($o['Wt']); $t = ($t !== null && $wd > 0) ? $t / $wd : null; $dayO = $o['Pu'];
    // ---- 1. fuel surcharge
    if ($prog && $lh > 0) {
        $f = $pctMode ? rr_order_fsc_pct($pctMonths, $portion, $o['Pu']) : ($avgMode ? rr_order_fsc_avg($weeks, $base, $portion, $o['Pu'], $amrSheet) : rr_order_fsc($weeks, $R['steps'], $base, $portion, $o['Pu'], $fw)); $x = &$mon[$ym];
        if (!isset($x)) $x = ['n' => 0, 'lh' => 0.0, 'fsc' => 0.0, 'exp' => 0.0, 'ok' => 0, 'price' => $f['price'], 'thu' => $f['thu'], 'week' => $f['week'], 'pct' => $f['pct'], 'src' => $f['src'], 'chk' => 0];
        $x['n']++; $x['lh'] += $lh; $x['fsc'] += $fsc;
        if ($f['pct'] === null) { $S['noprice']++; }
        else {
            $exp = $lh * $f['pct'] / 100; $bp = $fsc / $lh * 100; $ok = abs($bp - $f['pct']) <= $tol || abs($fsc - $exp) <= 0.05;
            $x['exp'] += $exp; $x['chk']++; $S['fsc']++; if ($ok) { $x['ok']++; $S['fscOk']++; }
            else $add('fsc', $o, 'Surcharge ' . $pct($bp) . ' of line haul; the contract gives ' . $pct($f['pct']) . ($pctMode ? ' (' . rtrim(rtrim(number_format($portion, 3), '0'), '.') . '% of the ' . $pct($f['price']) . ' average FCA ' . $pctLbl . ' % for ' . date('M Y', strtotime($f['prior'] . '-01')) . ', ' . (int)$f['weeks'] . ' weeks)' : ($avgMode ? ' (' . rtrim(rtrim(number_format($portion, 3), '0'), '.') . '% fuel portion on the ' . number_format($f['price'], 4) . ' $/L ' . ($f['src'] === 'Amrize sheet' ? 'Amrize sheet price' : 'average FCA') . ' for ' . date('M Y', strtotime($f['prior'] . '-01')) . ($f['src'] === 'Amrize sheet' ? '' : ', ' . (int)$f['weeks'] . ' weeks') . ')' : ' (FCA ' . number_format($f['price'], 4) . ' $/L, week of ' . date('M j', strtotime($f['week'])) . ')')), $fsc, $exp, $fsc - $exp);
        }
        unset($x);
    }
    $tR = ($minTons !== null && $t !== null && $t > 0 && $t < $minTons) ? $minTons : $t;   // a contract minimum tonnage is invoiced when the load is lighter
    // ---- 2. line haul rate
    if (($lanes || $addons || $bands) && $lh > 0) {
        $fr = $lanes ? rr_find_rate($lanes, $o['Cn'], $o['DC'], $o['DP'], $o['SC'], $dayO, $o['CnId'] ?? null) : ['rates' => [], 'how' => 'none', 'plant' => '', 'refs' => []];
        $ad = (!$fr['rates'] && $addons) ? rr_find_addon($addons, $o['DC'], $o['DP'], $o['SC'], $dayO) : null;
        if ($ad && $ad['rate'] !== null && $ad['unit'] === 'hour') { $alt = []; foreach ($addons as $l2) { if ((int)$l2["ItemID"] === (int)$ad["lane"]["ItemID"] || rr_norm((string)$l2['Origin']) !== rr_norm((string)$ad['lane']['Origin']) || rr_norm((string)$l2['Destination']) !== rr_norm((string)$ad['lane']['Destination'])) continue; foreach ($l2['prices'] as $pv) $alt[] = (float)$pv; }
            $hourChk([(float)$ad['rate']], $o, $lh, trim((string)$ad['lane']['Origin']) . ' to ' . trim((string)$ad['lane']['Destination']), array_values(array_unique($alt))); }
        elseif ($ad && $ad['rate'] !== null) {   // an add-on lane: outside the awarded agreement, a flat rate per load (per ton when the table says so)
            $unitA = $ad['unit']; $autoA = '';
            if ($unitA === 'auto') { $unitA = ($tR !== null && $tR > 0 && abs($lh - $ad['rate'] * $tR) < abs($lh - $ad['rate'])) ? 'ton' : 'load'; $autoA = ' (the rate table has no rate unit, so it is read as per ' . $unitA . ', whichever fits the line haul better)'; }   // the table does not say per ton or per load: take the reading that fits the billed line haul
            $expA = $unitA === 'ton' ? ($tR !== null && $tR > 0 ? $ad['rate'] * $tR : null) : $ad['rate']; $S['rate']++;
            if ($expA === null) $add('rate', $o, 'Add-on lane ' . trim((string)$ad['lane']['Origin']) . ' to ' . trim((string)$ad['lane']['Destination']) . ' is per ton, but the order has no weight' . $autoA, $lh, null, null);
            elseif (abs($lh - $expA) <= max(1.0, $rtol / 100 * $lh)) $S['rateOk']++;
            else $add('rate', $o, 'Add-on lane ' . trim((string)$ad['lane']['Origin']) . ' to ' . trim((string)$ad['lane']['Destination']) . ' (not in the awarded agreement): line haul ' . $money($lh) . ', the lane rate is ' . $money($ad['rate']) . ($unitA === 'ton' ? ' per ton' : ' per load') . ($unitA === 'ton' && $tR > 0 ? '; the line haul works out to ' . $money($lh / $tR, 2) . ' per ton on the order\'s ' . number_format($tR, 2) . ' tons' . ($tR !== $t ? ' (the order\'s ' . number_format($t, 2) . ' tons, billed at the ' . rtrim(rtrim(number_format($minTons, 2), '0'), '.') . ' ton minimum)' : '') . ', which is the lane rate on ' . number_format($lh / $ad['rate'], 2) . ' tons' : '') . $autoA, $lh, $expA, $lh - $expA);
        }
        elseif ($bands && !$fr['rates']) {   // no lane: the mileage tariff, by the order's billed miles
            $bm = $num($o['Bm']); $mb = rr_find_band($bands, $bm, $o['SC'], $dayO); $S['rate']++;
            if ($bm === null || $bm <= 0) { $S['rate']--; $S['nolane']++; $add('rate', $o, 'No billed miles on the order, so the mileage tariff band cannot be found', $lh, null, null); }
            elseif (!$mb) { $S['rate']--; $S['nolane']++; $add('rate', $o, 'No mileage band for ' . number_format($bm, 1) . ' miles from ' . trim((string)$o['SC']) . ' (no lane for ' . trim((string)$o['DC']) . ' ' . trim((string)$o['DP']) . ' either)', $lh, null, null); }
            else {
                $unitB = $mb['unit']; $autoB = '';
                if ($unitB === 'auto') { $unitB = ($tR !== null && $tR > 0 && abs($lh - $mb['rate'] * $tR) < abs($lh - $mb['rate'])) ? 'ton' : 'load'; $autoB = ' (the mileage table has no rate unit, so it is read as per ' . $unitB . ', whichever fits the line haul better)'; }
                $expB = $unitB === 'ton' ? ($tR !== null && $tR > 0 ? $mb['rate'] * $tR : null) : $mb['rate']; $bl = (int)$mb['band']['MileFrom'] . '-' . ($mb['band']['MileTo'] !== null ? (int)$mb['band']['MileTo'] : 'up');
                if ($expB === null) $add('rate', $o, 'Mileage band ' . $bl . ' miles is per ton, but the order has no weight' . $autoB, $lh, null, null);
                elseif (abs($lh - $expB) <= max(1.0, $rtol / 100 * $lh)) $S['rateOk']++;
                else $add('rate', $o, 'Mileage tariff, band ' . $bl . ' miles (' . number_format($bm, 1) . ' billed): line haul ' . $money($lh) . ', the band rate is ' . $money($mb['rate']) . ($unitB === 'ton' ? ' per ton on ' . number_format($tR, 2) . ' tons' . ($tR !== $t ? ' (the order\'s ' . number_format($t, 2) . ' tons, billed at the ' . rtrim(rtrim(number_format($minTons, 2), '0'), '.') . ' ton minimum)' : '') : ' per load') . $autoB, $lh, $expB, $lh - $expB);
            }
        }
        elseif ($ad && $ad['originMiss']) { $S['nolane']++; $add('rate', $o, 'No lane from ' . trim((string)$o['SC']) . ' to ' . trim((string)$o['DC']) . ' ' . trim((string)$o['DP']) . '; the add-on lanes there are from ' . implode(', ', $ad['from']), $lh, null, null); }
        elseif (!$fr['rates']) { $S['nolane']++; $add('rate', $o, 'No contract lane found for ' . trim((string)$o['Cn']) . ', ' . trim((string)$o['DC']) . ' ' . trim((string)$o['DP']), $lh, null, null); }
        elseif (!empty($fr['hourly'])) { $hourChk($fr['rates'], $o, $lh, trim((string)$o['SC']) . ' to ' . trim((string)$o['DC'])); }
        elseif ($tR === null || $tR <= 0) { $add('rate', $o, 'No weight on the order, so the rate cannot be checked', $lh, null, null); }
        else {
            $best = null; foreach ($fr['rates'] as $rt) { if ($best === null || abs($lh - $rt * $tR) < abs($lh - $best * $tR)) $best = $rt; }
            $exp = $best * $tR; $diff = $lh - $exp; $S['rate']++;
            if (abs($diff) <= max(1.0, $rtol / 100 * $lh)) $S['rateOk']++;
            else $add('rate', $o, 'Line haul ' . $money($lh / $tR, 4) . ' per ton on ' . number_format($tR, 2) . ' tons; the contract ' . (count($fr['rates']) > 1 ? 'rates for this lane are ' . implode(', ', array_map(function ($v) { return '$' . number_format($v, 2); }, $fr['rates'])) : 'rate is $' . number_format($best, 2)) . ($fr['plant'] ? ' (' . $fr['plant'] . ' plant' . ($fr['how'] === 'city' ? ', plant name not matched' : '') . ')' : ''), $lh, $exp, $diff);
        }
    }
    // ---- 3. accessorial lines of the order
    $premBilled = 0.0; $detB = []; $ol = $linesBy[trim((string)$o['Ord'])] ?? [];
    foreach ($ol as $l) {
        $amt = $num($l['Amt']); if ($amt === null) continue; $ru = rr_rule_for_line($rules, $l['Code'], $l['Descr']); [$uq, $ur] = $unitFix($l);
        if (!$ru) { $k = trim((string)$l['Code']) . '|' . trim((string)$l['Descr']); $other[$k] = ($other[$k] ?? ['code' => trim((string)$l['Code']), 'descr' => trim((string)$l['Descr']), 'n' => 0, 'amt' => 0.0]); $other[$k]['n']++; $other[$k]['amt'] += $amt;
            $add('notin', $o, 'Charge not in the contract: ' . trim((string)$l['Code'] . ' ' . (string)$l['Descr']), $amt, null, null); continue; }
        $code = $ru['RuleCode']; if ($code === 'LOAD_DET' || $code === 'UNLOAD_DET') $detB[$code] = ($detB[$code] ?? 0.0) + $amt; $y = &$rule[$code]; $y['lines']++; $y['orders'][trim((string)$o['Ord'])] = 1; $y['amt'] += $amt; if ($code === 'HOLSUN') $premBilled += $amt;
        if ($code !== 'HOLSUN') { $fl = rr_check_line($ru, ['qty' => $uq, 'rate' => $ur, 'amt' => $amt], $lh);
            if ($fl) { $y['flag']++; $S['flag']++; $dsum = 0.0; foreach ($fl as $q) { $add('acc', $o, $ru['Title'] . ': ' . $q['what'], $amt, $q['diff'] !== null ? $amt - $q['diff'] : null, $q['diff']); if ($q['diff'] !== null) $dsum += $q['diff']; } $y['diff'] += $dsum; } }
        unset($y);
    }
    // ---- 4. detention: the free time and the quarter-hour charge, from the entered arrival / departure (and the appointment when unloading); the GPS times when there are no entered ones
    // one free time shared by the loading and the unloading ("3 hours free combined at loading and unloading"): the on-site times are added together and the free time taken off once
    $shared = isset($rcode['LOAD_DET'], $rcode['UNLOAD_DET']) && !empty($rcode['LOAD_DET']['Shared']) && !empty($rcode['UNLOAD_DET']['Shared']);
    if ($shared) {
        $ordK = trim((string)$o['Ord']); $rP = $rcode['LOAD_DET']; $rU = $rcode['UNLOAD_DET']; $z = ['FreeMinutes' => 0, 'MaxHours' => null]; $sp = $stopBy[$ordK]['pup'] ?? null; $sd = $stopBy[$ordK]['drp'] ?? null; $gd = $gpsBy[$ordK] ?? null; $src = 'entered';
        $tp = $sp ? rr_detention(array_merge($rP, $z), $sp['arr'], $sp['dep']) : null; $td = $sd ? rr_detention(array_merge($rU, $z), $sd['arr'], $sd['dep'], $sd['appt']) : null;
        if (!$td && $gd) { $td = rr_detention(array_merge($rU, $z), $gd['arr'], $gd['dep'], $sd ? $sd['appt'] : null); $src = 'GPS'; }
        $bil = ($detB['LOAD_DET'] ?? 0.0) + ($detB['UNLOAD_DET'] ?? 0.0);
        if (!$tp || !$td) { if ($bil > 0.5) { $S['detNo']++; $add('det', $o, 'Detention billed, but TMW has no arrival and departure times for the ' . (!$tp ? 'pickup' : 'delivery') . ' to check it against', $bil, null, null); } }
        else {
            $S['det']++; $free = (int)($rU['FreeMinutes'] ?? 0); $inc = (int)($rU['IncrementMinutes'] ?? 15); if ($inc < 1) $inc = 15; $incc = $rU['IncrementCharge'] !== null ? (float)$rU['IncrementCharge'] : (float)$rU['Charge'] * $inc / 60;
            $tot = $tp['min'] + $td['min']; $owed = round(ceil(max(0, $tot - $free) / $inc) * $incc, 2);
            $how = 'Loading ' . rr_hm($tp['min']) . ' + unloading ' . rr_hm($td['min']) . ' = ' . rr_hm($tot) . ' on site (' . $src . ' times), ' . rr_hm($free) . ' free, shared';
            if ($owed - $bil > 0.5) { $rule['UNLOAD_DET']['flag']++; $rule['UNLOAD_DET']['diff'] += $bil - $owed; $add('det', $o, $how . ($bil > 0.5 ? ', billed less than owed' : ', owed but not billed'), $bil, $owed, $bil - $owed); }
            elseif ($bil - $owed > 0.5) { $rule['UNLOAD_DET']['flag']++; $rule['UNLOAD_DET']['diff'] += $bil - $owed; $add('det', $o, $how . ($owed < 0.5 ? ', so no detention is owed' : ', billed more than owed'), $bil, $owed, $bil - $owed); }
            else $S['detOk']++;
        }
    }
    foreach (['LOAD_DET' => ['pup', 'Loading'], 'UNLOAD_DET' => ['drp', 'Unloading']] as $dc => $dk) {
        if ($shared || !isset($rcode[$dc])) continue; $ordK = trim((string)$o['Ord']); $sp = $stopBy[$ordK][$dk[0]] ?? null; $gp = $dk[0] === 'drp' ? ($gpsBy[$ordK] ?? null) : null; $bil = $detB[$dc] ?? 0.0;
        $dt = $sp ? rr_detention($rcode[$dc], $sp['arr'], $sp['dep'], $dk[0] === 'drp' ? $sp['appt'] : null) : null; $src = 'entered'; $dg = $gp ? rr_detention($rcode[$dc], $gp['arr'], $gp['dep'], $dk[0] === 'drp' && $sp ? $sp['appt'] : null) : null;
        if (!$dt && $dg) { $dt = $dg; $src = 'GPS'; }
        if (!$dt) { if ($bil > 0.5) { $S['detNo']++; $add('det', $o, $dk[1] . ' detention billed, but TMW has no arrival and departure times for the ' . ($dk[0] === 'pup' ? 'pickup' : 'delivery') . ' to check it against', $bil, null, null); } continue; }
        $S['det']++; $gpsTxt = ($src === 'entered' && $dg) ? '; GPS on site ' . rr_hm($dg['min']) . ($dg['amt'] != $dt['amt'] ? ', which would be ' . $money($dg['amt']) : '') : '';
        $how = $dk[1] . ': ' . rr_hm($dt['min']) . ' on site' . ($dt['fromAppt'] ? ' from the appointment (' . date('g:i a', strtotime($dt['start'])) . ')' : '') . ' (' . $src . ' times), ' . rr_hm((float)($rcode[$dc]['FreeMinutes'] ?? 0)) . ' free';
        if ($dt['amt'] - $bil > 0.5) { $rule[$dc]['flag']++; $rule[$dc]['diff'] += $bil - $dt['amt']; $add('det', $o, $how . ($bil > 0.5 ? ', billed less than owed' : ', owed but not billed') . $gpsTxt, $bil, $dt['amt'], $bil - $dt['amt']); }
        elseif ($bil - $dt['amt'] > 0.5) { $rule[$dc]['flag']++; $rule[$dc]['diff'] += $bil - $dt['amt']; $add('det', $o, $how . ($dt['amt'] < 0.5 ? ', so no detention is owed' : ', billed more than owed') . $gpsTxt, $bil, $dt['amt'], $bil - $dt['amt']); }
        else $S['detOk']++;
    }
    // ---- Holiday and Sunday premium: eligibility comes from the delivery date and the consignee's province
    if (isset($rcode['HOLSUN']) && $lh > 0 && $o['Dd']) {
        $why = rr_premium_day($o['Dd'], (string)$o['DP']); $hs = $rcode['HOLSUN']; $pcP = (float)$hs['Charge'];
        if ($why === '' && isset($rcode['SATURDAY']) && (int)date('N', strtotime($o['Dd'])) === 6) { $why = 'Saturday'; $pcP = (float)$rcode['SATURDAY']['Charge']; }   // a contract with a separate (lower) Saturday premium
        $expP = $pcP / 100 * $lh; $y = &$rule['HOLSUN'];
        if ($why !== '') { $S['prem']++;
            if ($premBilled < 0.5) { $S['premMiss'] += $expP; $y['flag']++; $y['diff'] -= $expP; $add('prem', $o, 'Delivered on ' . ($why === 'Sunday' ? 'a Sunday' : $why) . ' (' . date('D, M j', strtotime($o['Dd'])) . '): the ' . rtrim(rtrim(number_format($pcP, 1), '0'), '.') . '% premium is not billed', 0.0, $expP, -$expP); }
            elseif (abs($premBilled - $expP) > max(1.0, 0.02 * $expP)) { $y['flag']++; $y['diff'] += $premBilled - $expP; $add('prem', $o, 'Premium for ' . ($why === 'Sunday' ? 'a Sunday' : $why) . ' delivery is ' . $money($premBilled) . '; ' . rtrim(rtrim(number_format($pcP, 1), '0'), '.') . '% of line haul is ' . $money($expP), $premBilled, $expP, $premBilled - $expP); }
        } elseif ($premBilled > 0.5) { $y['flag']++; $y['diff'] += $premBilled; $add('prem', $o, 'Holiday / Sunday premium billed, but the delivery (' . date('D, M j', strtotime($o['Dd'])) . ') was not a Sunday or a holiday in ' . (rr_prov((string)$o['DP']) ?: 'that province'), $premBilled, 0.0, $premBilled); }
        unset($y);
    }
}
// ---- charge lines on invoices that belong to no order: matched to the contract charges and checked for rate / amount (the detention and premium checks need an order)
foreach ($noOrder as $l) {
    $amt = $num($l['Amt']); if ($amt === null) continue; $unl = trim((string)($l['LM'] ?? '')) === 'Unlinked'; $tag = $unl ? ', not tied to an order' : ', on an order outside these pickup dates'; $po = ['Ord' => $l['Ord'], 'Pu' => $l['Pu'], 'Cn' => $unl ? '(invoice, no order)' : '(order outside the dates)', 'DC' => ''];
    $ru = rr_rule_for_line($rules, $l['Code'], $l['Descr']); [$uq, $ur] = $unitFix($l);
    if (!$ru) { $k = trim((string)$l['Code']) . '|' . trim((string)$l['Descr']); $other[$k] = ($other[$k] ?? ['code' => trim((string)$l['Code']), 'descr' => trim((string)$l['Descr']), 'n' => 0, 'amt' => 0.0]); $other[$k]['n']++; $other[$k]['amt'] += $amt;
        $add('notin', $po, 'Charge not in the contract: ' . trim((string)$l['Code'] . ' ' . (string)$l['Descr']) . ' (' . ($unl ? 'invoice ' : 'order ') . trim((string)$l['Ord']) . $tag . ')', $amt, null, null); continue; }
    $y = &$rule[$ru['RuleCode']]; $y['lines']++; $y['amt'] += $amt; $S['noOrd'] = ($S['noOrd'] ?? 0) + 1;
    $fl = rr_check_line($ru, ['qty' => $uq, 'rate' => $ur, 'amt' => $amt], 0.0);
    if ($fl) { $y['flag']++; $S['flag']++; foreach ($fl as $q) { $add('acc', $po, $ru['Title'] . ': ' . $q['what'] . ' (' . ($unl ? 'invoice ' : 'order ') . trim((string)$l['Ord']) . $tag . ')', $amt, $q['diff'] !== null ? $amt - $q['diff'] : null, $q['diff']); if ($q['diff'] !== null) $y['diff'] += $q['diff']; } }
    unset($y);
}
ksort($mon); usort($F, function ($a, $b) { return strcmp((string)$b['pu'], (string)$a['pu']) ?: strcmp($a['ord'], $b['ord']); });
$TYPES = ['fsc' => 'Fuel surcharge', 'rate' => 'Line haul rate', 'prem' => 'Holiday / Sunday', 'acc' => 'Charge vs contract', 'det' => 'Detention', 'notin' => 'Not in the contract'];
$SHORT = ['fsc' => 'Fuel', 'rate' => 'Line haul', 'prem' => 'Hol / Sun', 'acc' => 'Charge', 'det' => 'Detention', 'notin' => 'Not in contract'];
// findings that were looked at and cleared (sql/278): they leave the open list and the over / under totals, and stay under "Resolved" with who, when and why
$RES = []; $resOn = true; $resReasons = ['TMW rate error, overbilled and corrected', 'TMW rate error, underbilled and corrected', 'Billing error, credited or rebilled', 'Customer agreed to the difference', 'The audit read the contract wrongly', 'Other'];
try { $rq = get_pdo_rates()->prepare("SELECT FindingKey, Reason, Note, ResolvedBy, CONVERT(varchar(16), ResolvedAt, 120) AS At FROM dbo.RateAuditResolution WHERE CustomerID = :c AND ReopenedAt IS NULL"); $rq->execute([':c' => (int)$c['CustomerID']]); foreach ($rq->fetchAll(PDO::FETCH_ASSOC) as $r0) $RES[$r0['FindingKey']] = $r0; }
catch (Throwable $e) { $resOn = false; }
$S['resN'] = 0; $S['resAmt'] = 0.0;
foreach ($F as $i0 => $f0) {
    $F[$i0]['k'] = sha1($f0['type'] . '|' . $f0['ord'] . '|' . number_format((float)$f0['billed'], 2, '.', '') . '|' . number_format((float)$f0['contract'], 2, '.', ''));
    if (isset($RES[$F[$i0]['k']])) { $F[$i0]['res'] = $RES[$F[$i0]['k']]; $S['resN']++; $dd = $f0['diff']; if ($dd !== null) { $S['resAmt'] += $dd; if (in_array($f0['type'], ['fsc', 'rate', 'prem', 'acc', 'det'], true)) { if ($dd > 0.005) $S['over'] -= $dd; elseif ($dd < -0.005) $S['under'] -= $dd; } } }
}
$cnt = array_fill_keys(array_keys($TYPES), 0); foreach ($F as $f) if (empty($f['res'])) $cnt[$f['type']]++;
$nOpen = count($F) - $S['resN'];
$d = function (?string $v) { $t = $v ? strtotime($v) : 0; return $t ? date('M j, Y', $t) : ''; };
$cutoff = null; if ($rcode && isset($rcode['ACC_INVOICE'])) { $y0 = (int)date('Y'); $s0 = $y0 . '-10-02'; $e0 = $y0 . '-12-15'; if ($today >= $s0 && $today <= $e0) $cutoff = ['days' => rates_days($e0), 'from' => $s0, 'to' => $e0]; }
$breadcrumb = '<a href="' . BASE_URL . '/rates/">Customer Rates</a> / <a href="' . BASE_URL . '/rates/customer.php?id=' . (int)$cid . '">' . h($c['Name'] ?? 'Account') . '</a> / Contract Audit';
require __DIR__ . '/../includes/header.php';
rates_shell_start('customer-rates');
$ctl = '<form method="get" class="au-f"><input type="hidden" name="id" value="' . (int)$cid . '">'
     . '<label>From <input type="date" name="from" value="' . h($from) . '"></label><label>To <input type="date" name="to" value="' . h($to) . '"></label>'
     . '<label title="What the order weight in TMW is counted in">Weight <select name="wt"><option value="1"' . ($wd == 1.0 ? ' selected' : '') . '>tonnes</option><option value="1000"' . ($wd == 1000.0 ? ' selected' : '') . '>kilograms</option><option value="2204.62"' . ($wd > 2000 && $wd < 2300 ? ' selected' : '') . '>pounds</option></select></label>'
     . '<label title="Which FCA week the last-Thursday release counts for">FCA price <select name="fw"><option value="cur"' . ($fw === 'cur' ? ' selected' : '') . '>week of that Thursday</option><option value="next"' . ($fw === 'next' ? ' selected' : '') . '>week after</option></select></label>'
     . '<button class="fs-xb" type="submit">Run</button><a class="fs-xb" href="' . h(BASE_URL) . '/rates/rules.php?id=' . (int)$cid . '">Contract rules</a><a class="fs-xb" href="' . h(BASE_URL) . '/rates/customer.php?id=' . (int)$cid . '">Back to customer</a></form>';
fuel_shell_head('Contract Audit', $ctl, ($c['Name'] ?? '') . ($prog ? '' : ' (no fuel program on file)'));
?>
<style>
.au-f{display:flex; flex-wrap:wrap; align-items:center; gap:6px 10px; font-size:11px; color:#44506a;} .au-f label{display:inline-flex; align-items:center; gap:4px;} .au-f input,.au-f select{font:inherit; font-size:11px; padding:1px 4px; border:1px solid var(--line,#e1e6ef); border-radius:5px; background:#fff; color:#1b2430;}
#ovStats{display:grid !important; grid-template-columns:repeat(auto-fit,minmax(138px,1fr)); gap:6px !important; background:none !important; border:0 !important; margin:0 !important; padding:0 !important; height:auto !important; min-height:0 !important;}
#ovStats .stat{display:block !important; box-sizing:border-box !important; background:#fff !important; border:1px solid var(--line,#e1e6ef) !important; border-top:3px solid #cfd7e4 !important; border-radius:8px !important; box-shadow:0 1px 3px rgba(20,40,70,.08) !important; padding:3px 8px 4px !important; min-width:0 !important; height:auto !important; min-height:0 !important; flex:none !important;}
#ovStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; text-transform:uppercase; overflow:hidden; text-overflow:ellipsis; color:#5b6b7f;} #ovStats .stat .v{font-size:16px !important; font-weight:700; display:block;} #ovStats .stat .v.flag{color:#b23a2e;} #ovStats .stat .v.ok{color:#1f7a4d;} #ovStats .stat .v small{font-size:10px; font-weight:400; color:#5b6b7f;}
.fs-xb { font: inherit; font-size: 11px; font-weight: 600; padding: 1px 8px; border: 1px solid var(--line, #e1e6ef); border-radius: 6px; background: var(--panel, #fff); color: var(--accent, #2b5d8a); cursor: pointer; text-decoration: none; display: inline-block; line-height: 18px; } .fs-xb:hover { background: #eef4fc; }
.ov-grid { flex: 1 1 auto; min-height: 0; display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); grid-template-rows: minmax(0, 1fr) minmax(0, 1fr); gap: 10px; }
.ov-grid > .fx-card { display: flex; flex-direction: column; min-height: 0; overflow: hidden; } .ov-grid.has-open { grid-template-columns: minmax(0, 1fr); grid-template-rows: minmax(0, 1fr); } .ov-grid.has-open > .fx-card:not(.open) { display: none; }
@media (max-width: 1100px) { .ov-grid { grid-template-columns: minmax(0, 1fr); grid-template-rows: none; } }
.ov-h { display: flex; align-items: center; gap: 8px; font: 700 13px/20px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; min-height: 26px; margin: 0 0 4px; flex: none; } .ov-h small { font-weight: 400; color: #5b6b7f; font-size: 11px; } .ov-h .sp { flex: 1; } .ov-h select { font: inherit; font-size: 11px; font-weight: 400; }
.ov-sc { overflow: auto; flex: 1 1 auto; min-height: 0; } .ov-sc thead th { position: sticky; top: 0; z-index: 1; } .ov-t { width: 100%; } .ov-t th, .ov-t td { white-space: nowrap; padding: 3px 8px; font-size: 12px; line-height: 1.25; } .ov-t th { padding: 5px 8px; } .ov-t td.n, .ov-t th.n { text-align: right; font-variant-numeric: tabular-nums; }
.ov-t td.w { white-space: normal; min-width: 170px; } .ov-t td.tr { max-width: 120px; overflow: hidden; text-overflow: ellipsis; } .ov-t a.cu { color: var(--accent, #2b5d8a); text-decoration: none; font-weight: 600; } .ov-dim { color: #7b8794; } .ov-bad { color: #b23a2e; font-weight: 600; } .ov-soon { color: #9a6a00; font-weight: 600; } .ov-ok { color: #1f7a4d; font-weight: 600; } .ov-empty { color: #1f7a4d; font-size: 12px; padding: 8px 4px; }
.au-warn { background: #fbf3e1; color: #7a5410; border: 1px solid #ecd9a8; border-radius: 6px; padding: 6px 12px; font-size: 12px; margin: 0 0 8px; flex: none; } .au-err { background: #fbeae8; color: #8e2c27; border: 1px solid #efc3be; border-radius: 6px; padding: 6px 12px; font-size: 12px; margin: 0 0 8px; flex: none; }
.pillx { display: inline-block; padding: 0 7px; border-radius: 9px; font-size: 10.5px; font-weight: 600; background: #e5e7eb; color: #4b5563; } .pillx.auto { background: #dcefe3; color: #245c3a; }
#ovGrid .ov-t thead th { cursor: pointer; user-select: none; } #ovGrid .ov-t thead th:hover { background: #e3ebf6; } #ovGrid .ov-t th.s-asc::after { content: " \25B2"; font-size: 9px; } #ovGrid .ov-t th.s-desc::after { content: " \25BC"; font-size: 9px; }
</style>
<?php if ($err): ?><div class="fx-card"><p class="empty"><?= h($err) ?></p></div>
<?php elseif (empty($c['TMWCode'])): ?><div class="fx-card"><p class="empty">This account has no TMW code yet, so its orders cannot be found. Open the customer and enter its TMW code (the Bill To ID in TMW), then come back.</p></div>
<?php else: ?>
<?php foreach ($errors as $e): ?><div class="au-err"><?= h($e) ?></div><?php endforeach; ?>
<?php if ($cutoff): ?><div class="au-warn"><b>Invoice cut-off:</b> accessorial invoices for shipments from <?= h($d($cutoff['from'])) ?> on must be received by <?= h($d($cutoff['to'])) ?> (<?= (int)$cutoff['days'] === 0 ? 'today' : (int)$cutoff['days'] . ' day' . ((int)$cutoff['days'] === 1 ? '' : 's') . ' left' ?>), and every accessorial invoice within 90 days of shipment, or it will not be paid.</div><?php endif; ?>
<div class="stat-bar" id="ovStats">
    <div class="stat" title="Completed orders in these dates"><span class="k">Orders</span><span class="v"><?= (int)$S['n'] ?></span></div>
    <div class="stat" title="Orders whose fuel surcharge matches the contract schedule"><span class="k">Fuel surcharge OK</span><span class="v<?= $S['fsc'] && $S['fscOk'] < $S['fsc'] ? ' flag' : ' ok' ?>"><?= (int)$S['fscOk'] ?> <small>of <?= (int)$S['fsc'] ?></small></span></div>
    <div class="stat" title="Orders whose line haul equals the lane rate x tons"><span class="k">Line haul OK</span><span class="v<?= $S['rate'] && $S['rateOk'] < $S['rate'] ? ' flag' : ' ok' ?>"><?= (int)$S['rateOk'] ?> <small>of <?= (int)$S['rate'] ?></small></span></div>
    <div class="stat" title="Orders with no matching lane in the contract"><span class="k">No contract lane</span><span class="v<?= $S['nolane'] ? ' flag' : ' ok' ?>"><?= (int)$S['nolane'] ?></span></div>
    <div class="stat" title="Orders delivered on a Sunday or a contract holiday"><span class="k">Holiday / Sunday orders</span><span class="v"><?= (int)$S['prem'] ?></span></div>
    <div class="stat" title="Orders whose detention (free time and quarter-hour charge, from the arrival and departure times) is billed as the contract says"><span class="k">Detention OK</span><span class="v<?= $S['det'] && $S['detOk'] < $S['det'] ? ' flag' : ' ok' ?>"><?= (int)$S['detOk'] ?> <small>of <?= (int)$S['det'] ?></small></span></div>
<?php if ($S['resN']): ?>    <div class="stat" title="Findings that were looked at and cleared. They are kept under Resolved in the Findings box with who cleared them, when and why."><span class="k">Resolved</span><span class="v"><?= (int)$S['resN'] ?> <small><?= h($money($S['resAmt'], 0)) ?></small></span></div>
<?php endif; ?>    <div class="stat" title="Holiday / Sunday premium the contract gives that is not billed"><span class="k">Premium not billed</span><span class="v<?= $S['premMiss'] > 0.5 ? ' flag' : ' ok' ?>"><?= h($money($S['premMiss'], 0)) ?></span></div>
    <div class="stat" title="Findings where we billed more than the contract allows"><span class="k">Billed above contract</span><span class="v<?= $S['over'] > 0.5 ? ' flag' : ' ok' ?>"><?= h($money($S['over'], 0)) ?></span></div>
    <div class="stat" title="Findings where we billed less than the contract gives"><span class="k">Billed below contract</span><span class="v<?= $S['under'] < -0.5 ? ' flag' : ' ok' ?>"><?= h($money(-$S['under'], 0)) ?></span></div>
</div>
<div class="ov-grid" id="ovGrid">
    <div class="fx-card"><div class="ov-h"><span>Fuel surcharge by month <small><?= count($mon) ?></small></span><span class="sp"></span><button type="button" class="fs-xb ov-xb">Expand</button></div>
        <div class="ov-sc"><?php if (!$prog): ?><div class="ov-empty ov-dim">No fuel surcharge program is on file for this account.</div><?php elseif (!$mon): ?><div class="ov-empty ov-dim">No orders with line haul in these dates.</div><?php else: ?><table class="report-table ov-t"><thead><tr><th>Pickup month</th><th class="n">Orders</th><?php if ($pctMode): ?><th class="n" title="Average FCA <?= h($pctLbl) ?> % of the month before (from the weekly FCA surcharge table)">FCA <?= h($pctLbl) ?> % (avg)</th><?php else: ?><th title="<?= $avgMode ? 'Amrize sheet price for the month, else the average FCA price of the weeks starting in the month before' : 'FCA price used: the week that contains the last Thursday of the month before' ?>"><?= $avgMode ? 'FCA $/L (avg)' : 'FCA $/L' ?></th><?php endif; ?><th class="n">Contract %</th><th class="n">Billed %</th><th class="n">Contract $</th><th class="n">Billed $</th><th class="n" title="Billed less contract">Difference</th><th class="n">Matching</th></tr></thead><tbody>
<?php $T = ['n' => 0, 'lh' => 0.0, 'fsc' => 0.0, 'exp' => 0.0, 'ok' => 0, 'chk' => 0];
foreach ($mon as $m => $x): foreach (['n', 'lh', 'fsc', 'exp', 'ok', 'chk'] as $k) $T[$k] += $x[$k]; $bp = $x['lh'] > 0 ? $x['fsc'] / $x['lh'] * 100 : null; $df = $x['pct'] !== null ? $x['fsc'] - $x['exp'] : null; ?>
            <tr><td data-s="<?= h($m) ?>"><?= h(date('M Y', strtotime($m . '-01'))) ?></td><td class="n"><?= (int)$x['n'] ?></td><?php if ($pctMode): ?><td class="n" title="Average of the FCA <?= h($pctLbl) ?> % for <?= h($x['week'] === null && $x['price'] !== null ? date('M Y', strtotime($x['thu'])) : '') ?>"><?= $x['price'] !== null ? h($pct($x['price'])) : '<span class="ov-bad">no FCA %</span>' ?></td><?php else: ?><td title="<?= $avgMode ? 'Amrize sheet price, else the average of the FCA weeks starting in ' . h(date('M Y', strtotime($x['thu']))) : 'Week of ' . h($x['week'] ? $d($x['week']) : '') . ', last Thursday ' . h($d($x['thu'])) ?>"><?= $x['price'] !== null ? h(number_format($x['price'], 4)) : '<span class="ov-bad">no price</span>' ?></td><?php endif; ?><td class="n"><?= h($pct($x['pct'])) ?></td><td class="n"><?= h($pct($bp)) ?></td><td class="n"><?= $x['pct'] !== null ? h($money($x['exp'])) : '' ?></td><td class="n"><?= h($money($x['fsc'])) ?></td><td class="n <?= $df === null || abs($df) < 0.5 ? '' : ($df > 0 ? 'ov-soon' : 'ov-bad') ?>"><?= $df !== null ? h($money($df)) : '' ?></td><td class="n <?= $x['ok'] < $x['chk'] ? 'ov-bad' : 'ov-ok' ?>"><?= (int)$x['ok'] ?> of <?= (int)$x['chk'] ?></td></tr>
<?php endforeach; ?>
            <tr class="tot" style="font-weight:700"><td>Total</td><td class="n"><?= (int)$T['n'] ?></td><td></td><td class="n"></td><td class="n"><?= $T['lh'] > 0 ? h($pct($T['fsc'] / $T['lh'] * 100)) : '' ?></td><td class="n"><?= h($money($T['exp'])) ?></td><td class="n"><?= h($money($T['fsc'])) ?></td><td class="n"><?= h($money($T['fsc'] - $T['exp'])) ?></td><td class="n"><?= (int)$T['ok'] ?> of <?= (int)$T['chk'] ?></td></tr>
        </tbody></table><?php endif; ?></div></div>
    <div class="fx-card"><div class="ov-h"><span>Findings <small id="fCount"><?= (int)$nOpen ?></small></span><span class="sp"></span>
<?php if ($resOn && $F): ?>        <span id="fTick" class="ov-dim" style="font-weight:400;font-size:11px"></span><button type="button" class="fs-xb" id="fResBtn" disabled title="Tick the findings that have been dealt with, then clear them with a reason. They are kept under Resolved.">Resolve selected</button><select id="fView" title="Open findings, or the ones that were cleared"><option value="">Open (<?= (int)$nOpen ?>)</option><option value="1">Resolved (<?= (int)$S['resN'] ?>)</option></select>
<?php endif; ?>        <select id="fType"><option value="">All checks</option><?php foreach ($TYPES as $k => $lbl): ?><option value="<?= h($k) ?>"><?= h($lbl) ?> (<?= (int)$cnt[$k] ?>)</option><?php endforeach; ?></select><button type="button" class="fs-xb ov-xb">Expand</button></div>
<?php if ($resOn && $F): ?>        <div id="fResBox" hidden style="background:#f5f8fc;border:1px solid #d9e2ee;border-radius:6px;padding:6px 10px;margin:0 0 6px;font-size:11px;display:none;flex:none"><b>Clear <span id="fResN">0</span> findings</b> &nbsp; <label>Why <select id="fResWhy"><?php foreach ($resReasons as $rr0): ?><option><?= h($rr0) ?></option><?php endforeach; ?></select></label> <label>Note <input type="text" id="fResNote" maxlength="500" style="width:300px" placeholder="e.g. TMW rate table had $2,600, corrected to $2,200 on Dec 10"></label> <button type="button" class="fs-xb" id="fResGo">Resolve</button> <button type="button" class="fs-xb" id="fResX">Cancel</button> <span id="fResMsg" class="ov-bad"></span><div class="ov-dim">They leave the open list and the over / under totals, and stay under Resolved with your name, the date, the reason and the note. A resolved finding can be reopened.</div></div>
<?php endif; ?>
        <div class="ov-sc"><?php if (!$F): ?><div class="ov-empty"><?= $S['n'] ? 'Nothing differs from the contract in these dates.' : 'No completed orders found in these dates.' ?></div><?php else: ?><table class="report-table ov-t" id="fTbl"><thead><tr><?php if ($resOn): ?><th style="width:22px"><input type="checkbox" id="fAll" title="Tick all the findings showing"></th><?php endif; ?><th>Pickup</th><th>Order</th><th>Delivered to</th><th>Check</th><th>What</th><th class="n">Billed</th><th class="n">Contract</th><th class="n" title="Billed less contract: positive = billed more than the contract allows">Difference</th></tr></thead><tbody>
<?php foreach (array_slice($F, 0, 2500) as $f): ?>
            <tr data-t="<?= h($f['type']) ?>" data-k="<?= h($f['k']) ?>" data-r="<?= !empty($f['res']) ? '1' : '' ?>" data-j="<?= h(json_encode(['k' => $f['k'], 't' => $f['type'], 'o' => $f['ord'], 'pu' => $f['pu'], 'w' => $f['what'], 'b' => $f['billed'], 'c' => $f['contract'], 'd' => $f['diff']])) ?>"<?= !empty($f['res']) ? ' hidden' : '' ?>><?php if ($resOn): ?><td><input type="checkbox" class="fCk"></td><?php endif; ?><td data-s="<?= h($f['pu']) ?>"><?= h(date('M j', strtotime($f['pu']))) ?></td><td><?= h($f['ord']) ?></td><td class="tr" title="<?= h($f['cn'] . ' ' . $f['city']) ?>"><?= h($f['cn'] !== '' ? $f['cn'] : $f['city']) ?></td><td><?= h($SHORT[$f['type']]) ?></td><td class="w"><?= h($f['what']) ?><?php if (!empty($f['res'])): $rs = $f['res']; ?><br><span class="ov-ok" style="font-weight:400">Resolved by <?= h($rs['ResolvedBy']) ?> on <?= h($d(substr((string)$rs['At'], 0, 10))) ?>: <?= h($rs['Reason']) ?><?= trim((string)$rs['Note']) !== '' ? ' &middot; ' . h($rs['Note']) : '' ?></span> <button type="button" class="fs-xb fReopen">Reopen</button><?php endif; ?></td><td class="n"><?= h($money($f['billed'])) ?></td><td class="n"><?= h($money($f['contract'])) ?></td><td class="n <?= $f['diff'] === null ? '' : ($f['diff'] > 0 ? 'ov-soon' : 'ov-bad') ?>"><?= $f['diff'] !== null ? h($money($f['diff'])) : '' ?></td></tr>
<?php endforeach; ?>
        </tbody></table><?php if (count($F) > 2500): ?><div class="ov-dim" style="padding:4px 8px;font-size:11px">Showing the newest 2,500 of <?= count($F) ?> findings; narrow the dates to see the rest.</div><?php endif; endif; ?></div></div>
    <div class="fx-card"><div class="ov-h"><span>Charges billed against the contract</span><span class="sp"></span><button type="button" class="fs-xb ov-xb">Expand</button></div>
        <div class="ov-sc"><table class="report-table ov-t"><thead><tr><th>Charge</th><th>Contract</th><th class="n">Lines</th><th class="n">Billed</th><th class="n">Flagged</th><th class="n" title="Billed less contract on the flagged lines">Difference</th></tr></thead><tbody>
<?php foreach ($rule as $code => $y): $r = $y['r']; $u = (string)$r['ChargeUnit']; $cc = $r['Charge'] !== null ? (float)$r['Charge'] : null;
    $lbl = $cc === null ? '' : ($u === 'PCT_RATE' ? rtrim(rtrim(number_format($cc, 1), '0'), '.') . '% of rate' : '$' . rtrim(rtrim(number_format($cc, 2), '0'), '.') . ($u === 'HOUR' ? '/hr' : ($u === 'MILE' ? '/mile' : ' each'))); ?>
            <tr><td><?= h($r['Title']) ?></td><td><?= h($lbl) ?></td><td class="n"><?= (int)$y['lines'] ?></td><td class="n"><?= h($money($y['amt'])) ?></td><td class="n <?= $y['flag'] ? 'ov-bad' : '' ?>"><?= (int)$y['flag'] ?></td><td class="n <?= $y['diff'] > 0.005 ? 'ov-soon' : ($y['diff'] < -0.005 ? 'ov-bad' : '') ?>"><?= abs($y['diff']) > 0.005 ? h($money($y['diff'])) : '' ?></td></tr>
<?php endforeach; ?>
<?php if ($other): ?>
            <tr><td colspan="6" style="background:#eef3f9;font-weight:700">TMW charges that match no contract charge <span class="ov-dim" style="font-weight:400">(set the TMW words on Contract rules if one of these is a contract charge)</span></td></tr>
<?php uasort($other, function ($a, $b) { return $b['amt'] <=> $a['amt']; }); foreach ($other as $x): ?>
            <tr><td colspan="2"><?= h(trim($x['code'] . ' ' . $x['descr'])) ?></td><td class="n"><?= (int)$x['n'] ?></td><td class="n"><?= h($money($x['amt'])) ?></td><td></td><td></td></tr>
<?php endforeach; endif; ?>
        </tbody></table>
        <p class="ov-dim" style="font-size:11px;padding:4px 8px;margin:6px 0 0">Looked for accessorial lines with Bill To ID <b><?= h(implode(', ', rates_codes($c['TMWCode'] ?? ''))) ?></b> and a bill date from <?= h($d($from)) ?> to <?= h($d($to)) ?>.<?= $where2 ? '' : ' None were found.' ?></p>
<?php if ($where2): ?>
        <table class="report-table ov-t" style="margin-top:6px"><thead><tr><th colspan="6" style="font-weight:700">Where this account's charge lines are (by bill date in these dates)</th></tr><tr><th>How TMW linked them</th><th class="n">Lines</th><th class="n">Amount</th><th class="n" title="Lines on an order this audit read (completed, picked up in these dates)">On these orders</th><th class="n" title="Lines on an order that is in the Orders table but not among the orders this audit read">On other orders</th><th class="n" title="Lines whose order is not in the Orders table at all">No order found</th></tr></thead><tbody>
<?php foreach ($where2 as $w2): $lm = trim((string)$w2['LM']); $unl = $lm === 'Unlinked'; ?>
            <tr><td><?= h($lm) ?></td><td class="n"><?= (int)$w2['N'] ?></td><td class="n"><?= h($money((float)$w2['Amt'])) ?></td><td class="n"><?= $unl ? '' : (int)$w2['InWin'] ?></td><td class="n"><?= $unl ? '' : (int)$w2['InOrd'] - (int)$w2['InWin'] ?></td><td class="n"><?= $unl ? '' : (int)$w2['N'] - (int)$w2['InOrd'] ?></td></tr>
<?php endforeach; ?>
        </tbody></table>
<?php endif; ?>
<?php if ($derived): ?>        <p class="ov-dim" style="font-size:11px;padding:4px 8px;margin:0">Checks read from the agreement terms (no contract rule for them): <?= h(implode('; ', array_map(function ($x) { return $x['text'] . ' (clause ' . ($x['clause'] + 1) . ')'; }, array_values($derived)))) ?>.</p>
<?php endif; ?>
        <p class="ov-dim" style="font-size:11px;padding:4px 8px;margin:0">Charge lines are TMW's invoice lines (dbo.OrderAccessorials): <?= count($lines) ?> on orders in these dates<?= $hasBT ? ', ' . count($noOrder) . ' more by bill date (S-invoice lines with no order, and lines on orders outside these pickup dates or the Orders table). Credit memos and rebills are netted per order and charge' : '; the S-invoice lines with no order need the Bill To ID and Bill Date columns' ?>. Detention is worked out from the arrival and departure times TMW has (the pickup for loading, the delivery for unloading, counted from the appointment when the truck was early), after the free time, in quarter hours. Where TMW has no times for a delivery the GPS arrival and departure are used. <?= (int)$S['detNo'] ? (int)$S['detNo'] . ' billed detention charge' . ((int)$S['detNo'] === 1 ? ' has' : 's have') . ' no times to check against.' : '' ?></p></div></div>
    <div class="fx-card"><div class="ov-h"><span>What is checked <small>from Contract rules</small></span><span class="sp"></span><a class="fs-xb" href="<?= h(BASE_URL) ?>/rates/rules.php?id=<?= (int)$cid ?>">Open rules</a><button type="button" class="fs-xb ov-xb">Expand</button></div>
        <div class="ov-sc"><table class="report-table ov-t"><thead><tr><th>Rule</th><th>Checked</th><th>Contract section</th></tr></thead><tbody>
<?php if ($prog): ?>            <tr><td>Fuel surcharge</td><td><span class="pillx auto">Automatic</span></td><td class="ov-dim w"><?= h($prog['SourceRef']) ?></td></tr><?php endif; ?>
<?php if ($lanes): ?>            <tr><td>Lane rates (primary and backup plant)</td><td><span class="pillx auto">Automatic</span></td><td class="ov-dim w">Schedule A, rate table (p.1)</td></tr><?php endif; ?>
<?php foreach ($rules as $r): ?>            <tr><td><?= h($r['Title']) ?></td><td><span class="pillx<?= $r['AuditMode'] === 'AUTO' ? ' auto' : '' ?>"><?= $r['AuditMode'] === 'AUTO' ? 'Automatic' : 'Reference' ?></span></td><td class="ov-dim w"><?= h($r['SourceRef']) ?></td></tr>
<?php endforeach; ?>
        </tbody></table></div></div>
</div>
<script>(function () {
  var g = document.getElementById("ovGrid"); g.addEventListener("click", function (e) { var b = e.target.closest ? e.target.closest(".ov-xb") : null; if (!b) return; var c = b.closest(".fx-card"), on = !c.classList.contains("open"); Array.prototype.forEach.call(g.children, function (k) { k.classList.remove("open"); var x = k.querySelector(".ov-xb"); if (x) x.textContent = "Expand"; }); if (on) { c.classList.add("open"); b.textContent = "Collapse"; } g.classList.toggle("has-open", on); });
  var sel = document.getElementById("fType"), tb = document.getElementById("fTbl"), cn = document.getElementById("fCount");
  var vw = document.getElementById("fView");
  function applyF() { if (!tb) return; var n = 0, res = vw && vw.value === "1"; Array.prototype.forEach.call(tb.tBodies[0].rows, function (r) { var ok = (!sel.value || r.dataset.t === sel.value) && ((r.dataset.r === "1") === res); r.hidden = !ok; if (!ok) { var k = r.querySelector(".fCk"); if (k) k.checked = false; } if (ok) n++; }); cn.textContent = n; tick(); }
  var rb = document.getElementById("fResBtn"), box = document.getElementById("fResBox"), tk = document.getElementById("fTick"), all = document.getElementById("fAll");
  function ticked() { return tb ? Array.prototype.filter.call(tb.tBodies[0].rows, function (r) { var k = r.querySelector(".fCk"); return k && k.checked && !r.hidden; }) : []; }
  function tick() { if (!rb) return; var t = ticked(), sum = 0; t.forEach(function (r) { var j = JSON.parse(r.dataset.j); if (j.d !== null) sum += j.d; }); tk.textContent = t.length ? t.length + " ticked, " + (sum < 0 ? "-$" : "$") + Math.abs(sum).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : ""; var res = vw && vw.value === "1"; rb.disabled = !t.length || res; if (!t.length || res) box.style.display = "none"; document.getElementById("fResN").textContent = t.length; }
  if (sel && tb) { sel.addEventListener("change", applyF); if (vw) vw.addEventListener("change", applyF); }
  if (tb) { tb.addEventListener("change", function (e) { if (e.target.classList && e.target.classList.contains("fCk")) tick(); }); if (all) all.addEventListener("click", function (e) { e.stopPropagation(); Array.prototype.forEach.call(tb.tBodies[0].rows, function (r) { var k = r.querySelector(".fCk"); if (k && !r.hidden) k.checked = all.checked; }); tick(); }); }
  function post(act, rows, extra, done) { var fd = new FormData(); fd.append("cid", "<?= (int)($c['CustomerID'] ?? 0) ?>"); fd.append("action", act); fd.append("items", JSON.stringify(rows.map(function (r) { var j = JSON.parse(r.dataset.j); return { k: j.k, t: j.t, o: j.o, pu: j.pu, w: j.w, b: j.b, c: j.c, d: j.d }; }))); for (var k in extra) fd.append(k, extra[k]);
    fetch("<?= h(BASE_URL) ?>/rates/audit-resolve.php", { method: "POST", body: fd, credentials: "same-origin" }).then(function (r) { return r.json(); }).then(function (j) { if (j.success) { location.reload(); } else done(j.error || "Could not save"); }).catch(function () { done("Could not reach the server"); }); }
  if (rb) { rb.addEventListener("click", function () { box.style.display = "block"; document.getElementById("fResMsg").textContent = ""; });
    document.getElementById("fResX").addEventListener("click", function () { box.style.display = "none"; });
    document.getElementById("fResGo").addEventListener("click", function () { var m = document.getElementById("fResMsg"); m.textContent = "Saving..."; post("resolve", ticked(), { reason: document.getElementById("fResWhy").value, note: document.getElementById("fResNote").value }, function (e) { m.textContent = e; }); }); }
  if (tb) tb.addEventListener("click", function (e) { var b = e.target.closest ? e.target.closest(".fReopen") : null; if (!b) return; b.disabled = true; post("reopen", [b.closest("tr")], {}, function (er) { b.disabled = false; alert(er); }); });
  // sort a table by a column: click a heading, click again to reverse. Rows from a full-width section row or a Total row on stay where they are.
  function cellKey(td) { if (!td) return null; var v = (td.dataset.s !== undefined ? td.dataset.s : td.textContent).trim(); if (v === "" ) return null; var c = v.replace(/[$,%\s]/g, "").replace(/^\((.*)\)$/, "-$1"); if (/^-?\d+(\.\d+)?$/.test(c)) return parseFloat(c); var m = /^(-?)\$?([\d,]+(\.\d+)?)/.exec(v); if (m && td.classList.contains("n")) return parseFloat(m[1] + m[2].replace(/,/g, "")); return v.toLowerCase(); }
  Array.prototype.forEach.call(document.querySelectorAll("#ovGrid .ov-t"), function (t) { var hd = t.tHead && t.tHead.rows[0]; if (!hd) return;
    Array.prototype.forEach.call(hd.cells, function (th, ci) { th.addEventListener("click", function () { var tb = t.tBodies[0], rows = Array.prototype.slice.call(tb.rows), cut = rows.length;
      for (var i = 0; i < rows.length; i++) { if (rows[i].classList.contains("tot") || rows[i].querySelector("td[colspan]")) { cut = i; break; } }
      var body = rows.slice(0, cut), tail = rows.slice(cut), asc = !th.classList.contains("s-asc");
      Array.prototype.forEach.call(hd.cells, function (x) { x.classList.remove("s-asc", "s-desc"); }); th.classList.add(asc ? "s-asc" : "s-desc");
      var ks = body.map(function (r, n) { return { r: r, k: cellKey(r.cells[ci]), n: n }; });
      ks.sort(function (a, b) { if (a.k === null && b.k === null) return a.n - b.n; if (a.k === null) return 1; if (b.k === null) return -1; var c; if (typeof a.k === "number" && typeof b.k === "number") c = a.k - b.k; else { var x = String(a.k), y = String(b.k); c = x < y ? -1 : x > y ? 1 : 0; } return c ? (asc ? c : -c) : a.n - b.n; });
      ks.forEach(function (o) { tb.insertBefore(o.r, tail[0] || null); }); }); }); });
})();</script>
<?php endif; ?>
<?php fuel_shell_end(); ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
