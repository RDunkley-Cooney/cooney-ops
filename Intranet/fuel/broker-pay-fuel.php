<?php
// Fuel Reporting > Broker Pay Fuel Check.
// Compares, for each broker unit in a pay period, the fuel on the broker pay sheet (dbo.BrokerPaySettlement / BrokerPayFuel / BrokerPayItem, Task 23)
// with the fuel purchase records (dbo.FuelDetail) for the same dates: litres, and dollars deducted against what the Broker rate would bill
// (the Broker Yard / Broker Cardlock rates, or the union contract's own fuel prices for a unit that has them). Read only (report_ro).
$pageTitle = 'Broker Pay Fuel Check';
ini_set('max_execution_time', 120);
require __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../payroll/brokers/lib.php';   // bp_fuel_aligned(): the side-by-side table
require_page_access('fuel-broker-pay-fuel');
$pdo = get_pdo();

function bf_money($v, bool $blank = false): string {
    if ($v === null || $v === '') return '';
    $f = (float)$v; if ($blank && abs($f) < 0.005) return '';
    return ($f < 0 ? '-' : '') . '$' . number_format(abs($f), 2);
}
function bf_l($v, bool $blank = false): string {
    if ($v === null || $v === '') return '';
    $f = (float)$v; if ($blank && abs($f) < 0.005) return '';
    return number_format($f, 1);
}
function bf_date($v, bool $y = true): string { if ($v === null || $v === '') return ''; $t = strtotime((string)$v); return $t ? date($y ? 'D, M j, Y' : 'D, M j', $t) : (string)$v; }
/** The fuel purchases: dbo.vFuelPurchaseAll (card file rows, plus daily PetroPass / pump / Stinson purchases the card file does not have yet; sql/13_BrokerFuelCheck_Views.sql),
 *  aliased as fd with the FuelDetail column names; falls back to dbo.FuelDetail when the view is not there. Returns [from-sql, 'Ext' expression, 'OnCard' expression]. */
function bf_purchases($pdo): array {
    static $r = null; if ($r !== null) return $r;
    try { $pdo->query("SELECT TOP (1) 1 FROM dbo.vFuelPurchaseAll")->fetchAll();
        $mv = bp_fuel_move_ready($pdo);   // a purchase moved to another unit (sql/279) counts for that unit; MovedFrom says where it was bought
        $r = ["(SELECT COALESCE(p.FuelDetailID, -p.FuelTransactionID) AS id, UPPER(LTRIM(RTRIM(" . ($mv ? 'ISNULL(mv.ToUnit, p.UnitNumber)' : 'p.UnitNumber') . "))) AS VehicleNumber, " . ($mv ? 'mv.FromUnit' : 'CAST(NULL AS varchar(30))') . " AS MovedFrom, p.PurchaseDate, p.Location, p.Litres, p.Invoice, p.OnCardFile AS OnCard, p.ProductType, CASE WHEN p.Source IN ('PetroPass', 'Stinson', 'Esso') THEN 1 ELSE 0 END AS Ext FROM dbo.vFuelPurchaseAll p" . ($mv ? ' LEFT JOIN dbo.BrokerFuelUnitMove mv ON mv.RecID = COALESCE(p.FuelDetailID, -p.FuelTransactionID) AND UPPER(LTRIM(RTRIM(mv.FromUnit))) = UPPER(LTRIM(RTRIM(p.UnitNumber)))' : '') . " WHERE p.ProductType IN ('Diesel', 'DEF'))", 'fd.Ext', 'fd.OnCard'];
    } catch (Throwable $e) { $r = ['(SELECT d.*, CAST(NULL AS varchar(30)) AS MovedFrom FROM dbo.FuelDetail d)', '0', '1']; }
    return $r;
}
/** Are the daily-feed purchases being picked up by the tax records? For broker units over a span: the PetroPass / Stinson / Esso / yard purchases not on the card file yet (waiting), and each unit-month where the card file (which the fuel tax records are matched to) differs from the fuel tax grid. */
function bf_taxmatch($pdo, string $a, string $b): array {
    $o = ['feedN' => 0, 'feedL' => 0.0, 'feed' => [], 'months' => 0, 'bad' => [], 'ok' => false];
    $ex = "EXISTS (SELECT 1 FROM dbo.BrokerPaySettlement bs WHERE UPPER(LTRIM(RTRIM(bs.Unit))) = UPPER(LTRIM(RTRIM(%s))))";
    try {
        $st = $pdo->prepare("SELECT UPPER(LTRIM(RTRIM(p.UnitNumber))) AS U, COUNT(*) AS N, SUM(p.Litres) AS L, CONVERT(varchar(10), MIN(p.PurchaseDate), 23) AS D1, CONVERT(varchar(10), MAX(p.PurchaseDate), 23) AS D2
            FROM dbo.vFuelPurchaseAll p WHERE p.OnCardFile = 0 AND p.ProductType IN ('Diesel', 'DEF') AND p.PurchaseDate >= :a AND p.PurchaseDate <= :b AND " . sprintf($ex, 'p.UnitNumber') . " GROUP BY UPPER(LTRIM(RTRIM(p.UnitNumber))) ORDER BY 1");
        $st->execute([':a' => $a, ':b' => $b]);
        foreach ($st->fetchAll() as $r) { $o['feed'][] = $r; $o['feedN'] += (int)$r['N']; $o['feedL'] += (float)$r['L']; }
    } catch (Throwable $e) {}
    try {
        $st = $pdo->prepare("SELECT UPPER(LTRIM(RTRIM(v.UnitNumber))) AS U, CONVERT(varchar(10), v.MonthStart, 23) AS M, v.DetailLitres, v.TaxLitres, v.DiffLitres, v.Flag, v.Status
            FROM dbo.vFuelDetailVsTax v WHERE v.MonthStart >= DATEADD(day, 1 - DAY(CAST(:a AS date)), CAST(:a2 AS date)) AND v.MonthStart <= CAST(:b AS date) AND " . sprintf($ex, 'v.UnitNumber') . " ORDER BY v.UnitNumber, v.MonthStart");
        $st->execute([':a' => $a, ':a2' => $a, ':b' => $b]);
        foreach ($st->fetchAll() as $r) { $o['months']++; if (!in_array(trim((string)($r['Flag'] ?? '')), ['', '0', 'OK', 'No'], true)) $o['bad'][] = $r; }
        $o['ok'] = true;
    } catch (Throwable $e) {}
    return $o;
}
function bf_pill(string $s): string {
    $cls = $s === 'OK' ? 'pill-success' : ($s === 'No fuel records' || $s === 'Not on pay sheet' || $s === 'Records pending' ? 'pill-nodata' : 'pill-failed');
    return '<span class="pill ' . $cls . '"><span class="pill-dot" aria-hidden="true"></span>' . h($s) . '</span>';
}

// A pay-sheet fuel line belongs to the sheet (settlement) it was keyed on, but its date can be mistyped: flag a date outside that sheet's pay period.
function bf_ps_sql(): string { return "CONVERT(varchar(10), DATEADD(day, 1, ISNULL((SELECT MAX(p.PayPeriodEnd) FROM dbo.BrokerPaySettlement p WHERE p.PayPeriodEnd < s.PayPeriodEnd), DATEADD(day, -14, s.PayPeriodEnd))), 23) AS PS"; }   // the first day of the sheet's pay period
function bf_flag_outside(array &$sheet): void {
    foreach ($sheet as &$x) $x['outside'] = (isset($x['PS'], $x['PP']) && $x['PS'] !== '' && $x['PP'] !== '' && ((string)$x['D'] < (string)$x['PS'] || (string)$x['D'] > (string)$x['PP']));
    unset($x);
}
// A line with its date outside the period is still looked up in the fuel records: same litres (within 0.05) on any day of the records shown, nearest date first.
function bf_match_outside(array &$sheet, array $rec, array &$used, array &$defIdx): void {
    foreach ($sheet as $i => &$sr) {
        if (empty($sr['outside']) || !empty($sr['manual']) || (isset($sr['match']) && $sr['match'] !== null) || !in_array($sr['FuelType'], ['Diesel', 'DEF'], true)) continue;
        $best = null; $bk = 9e9;
        foreach ($rec as $j => $rr) {
            if (isset($used[$j])) continue;
            $lt = abs((float)$rr['Litres'] - (float)$sr['Litres']); if ($lt > 0.05) continue;
            $k = abs((strtotime($rr['D']) - strtotime($sr['D'])) / 86400) * 10 + $lt;
            if ($k < $bk) { $best = $j; $bk = $k; }
        }
        if ($best !== null) { $used[$best] = true; $sr['match'] = $best; if ($sr['FuelType'] === 'DEF') $defIdx[$best] = true; }
    }
    unset($sr);
}
// Missed-purchase summary (view=missed): for each unit's pay statement, the diesel purchases that are in the fuel records but not on the pay sheet
// ("missed on pay") and the ones on the pay sheet with no fuel record ("missed in fuel records"). Same matching as the unit page below (hand merges, same-day
// litres within 0.5 L, split purchases, a mis-keyed day within 7 days). A record-only purchase belongs to the pay period it falls in; a unit with no statement
// that period shows as "(no statement)". DEF is included and tagged (DEF) in the detail; a DEF line is paired with a same-day record first.
function bf_missed_summary($pdo, array $units, string $start, string $spanEnd, array $allEnds, string $pLo, string $pHi, string $RATE, string $BCOST, bool $incDef = true): array {
    [$FDSRC, $FDEXT, $FDONCARD] = bf_purchases($pdo);
    sort($allEnds);
    $stmts = [];
    $st = $pdo->prepare("SELECT LTRIM(RTRIM(Unit)) AS Unit, MAX(CompanyName) AS CompanyName, MAX(DriverName) AS DriverName, CONVERT(varchar(10), PayPeriodEnd, 23) AS PP FROM dbo.BrokerPaySettlement WHERE PayPeriodEnd >= :lo AND PayPeriodEnd <= :hi GROUP BY LTRIM(RTRIM(Unit)), PayPeriodEnd");
    $st->execute([':lo' => $pLo, ':hi' => $pHi]);
    foreach ($st->fetchAll() as $x) $stmts[$x['Unit']][$x['PP']] = $x;
    $out = []; $checked = 0; $items = []; $all = [];
    $add = function (string $u, string $pp, string $side, float $l, ?float $c, string $d = '', string $loc = '', string $t = 'Diesel', string $note = '') use (&$out, &$stmts, &$items) {
        $items[] = ['unit' => $u, 'pp' => $pp, 'side' => $side, 'd' => $d, 'loc' => $loc, 'l' => $l, 'c' => $c, 't' => $t, 'n' => $note];
        $k = $u . '|' . $pp;
        if (!isset($out[$k])) { $m = $stmts[$u][$pp] ?? null; $out[$k] = ['unit' => $u, 'pp' => $pp, 'co' => $m ? (string)$m['CompanyName'] : '', 'dr' => $m ? (string)$m['DriverName'] : '', 'stmt' => (bool)$m, 'pn' => 0, 'pl' => 0.0, 'pc' => 0.0, 'rn' => 0, 'rl' => 0.0, 'rc' => 0.0]; }
        $out[$k][$side . 'n']++; $out[$k][$side . 'l'] += $l; $out[$k][$side . 'c'] += (float)$c;
    };
    foreach ($units as $u) {
        $checked += count($stmts[$u] ?? []);
        $st = $pdo->prepare("SELECT f.FuelID, f.FuelType, CONVERT(varchar(10), f.PurchaseDate, 23) AS D, f.Location, f.Vendor, f.YardQty, f.RoadQty, f.Litres, CONVERT(varchar(10), s.PayPeriodEnd, 23) AS PP, " . bf_ps_sql() . "
                             FROM dbo.BrokerPayFuel f JOIN dbo.BrokerPaySettlement s ON s.SettlementID = f.SettlementID
                             WHERE LTRIM(RTRIM(s.Unit)) = :u AND s.PayPeriodEnd >= :a AND s.PayPeriodEnd <= :b" . bp_fuel_note_sql($pdo) . " ORDER BY f.PurchaseDate, f.FuelID");   // the sheet's own lines (by settlement), whatever date was keyed
        $st->execute([':u' => $u, ':a' => $pLo, ':b' => $pHi]); $sheet = $st->fetchAll(); bf_flag_outside($sheet);
        if (!$incDef) $sheet = array_values(array_filter($sheet, fn($x) => $x['FuelType'] !== 'DEF'));
        $st = $pdo->prepare("SELECT fd.id AS RecID, fd.MovedFrom, CONVERT(varchar(10), fd.PurchaseDate, 23) AS D, fd.Location, ISNULL(NULLIF(LTRIM(RTRIM(flx.StandardName)), ''), fd.Location) AS StdLoc, CASE WHEN {$FDEXT} = 1 THEN 'External' ELSE flx.SupplierType END AS SupplierType, fd.Litres, fd.Invoice, {$FDONCARD} AS OnCard,
                                    pr.BrokerYard, pr.BrokerCardlock, $BCOST AS BrokerCost, fd.ProductType AS Prod
                             FROM {$FDSRC} fd LEFT JOIN dbo.FuelLocationXref flx ON flx.RawName = fd.Location $RATE
                             WHERE LTRIM(RTRIM(fd.VehicleNumber)) = :u AND fd.PurchaseDate >= :a AND fd.PurchaseDate <= :b ORDER BY fd.PurchaseDate, fd.id");
        $st->execute([':u' => $u, ':a' => $start, ':b' => $spanEnd]); $rec = $st->fetchAll();
        if (!$incDef) $rec = array_values(array_filter($rec, fn($x) => strcasecmp((string)($x['Prod'] ?? ''), 'DEF') !== 0));
        if (!$sheet && !$rec) continue;
        $used = bp_fuel_apply_manual($pdo, $sheet, $rec);
        foreach ($sheet as $i => &$sr) {
            if (!empty($sr['manual'])) continue;
            $sr['match'] = null;
            if ($sr['FuelType'] !== 'Diesel') continue;
            $best = null; $bd = 9e9;
            foreach ($rec as $j => $rr) {
                if (isset($used[$j]) || $rr['D'] !== $sr['D']) continue;
                $d = abs((float)$rr['Litres'] - (float)$sr['Litres']);
                if ($d <= 0.5 && $d < $bd) { $best = $j; $bd = $d; }
            }
            if ($best !== null) { $used[$best] = true; $sr['match'] = $best; }
        }
        unset($sr);
        bp_fuel_combine_splits($sheet, $rec, $used, 'D');
        foreach ($sheet as $i => &$sr) {   // DEF bought on a card also shows in the records: pair it so it is not counted as a missed purchase
            if ($sr['FuelType'] !== 'DEF' || !empty($sr['manual'])) continue;
            $best = null; $bd = 9e9;
            foreach ($rec as $j => $rr) {
                if (isset($used[$j]) || $rr['D'] !== $sr['D']) continue;
                $d = abs((float)$rr['Litres'] - (float)$sr['Litres']);
                if ($d <= 0.5 && $d < $bd) { $best = $j; $bd = $d; }
            }
            if ($best !== null) { $used[$best] = true; $sr['match'] = $best; }
        }
        unset($sr);
        $dIdx = []; bf_match_outside($sheet, $rec, $used, $dIdx);   // a mistyped date: match on litres alone
        $um = []; foreach ($sheet as $i => $sr) if (in_array($sr['FuelType'], ['Diesel', 'DEF'], true) && ($sr['match'] ?? null) === null) $um[$i] = $sr;
        if ($um) { $rated = bp_fuel_attach_rates($pdo, array_values($um), 'D', (string)$u); $um = array_values($rated); }
        foreach ($um as $sr) {   // on the pay sheet, no fuel record: priced at the Broker rate on its date (yard litres at Broker Yard, road litres at Broker Cardlock)
            $c = (isset($sr['YardRate']) || isset($sr['CardRate'])) ? (float)$sr['YardQty'] * (float)($sr['YardRate'] ?? 0) + (float)$sr['RoadQty'] * (float)($sr['CardRate'] ?? 0) : null;
            $pp = (string)($sr['PP'] ?? ''); if ($pp === '') foreach ($allEnds as $e) if ($e >= $sr['D']) { $pp = $e; break; }
            if ($pp === '') continue;
            $note = ''; if (!empty($sr['outside'])) { $ks = []; foreach ($sheet as $o) if ($o['D'] === $sr['D'] && abs((float)$o['Litres'] - (float)$sr['Litres']) < 0.005 && $o['FuelType'] === $sr['FuelType']) $ks[$o['PP']] = 1;   // the same line on other sheets of the unit
            $note = 'Date outside period' . (count($ks) > 1 ? ', same line on ' . count($ks) . ' sheets' : ''); }
            $add($u, $pp, 'r', (float)$sr['Litres'], $c, (string)$sr['D'], (string)($sr['Location'] ?? ''), (string)$sr['FuelType'], $note);
        }
        foreach ($sheet as $sr) {   // every pay-sheet line, for the full export
            $pp = (string)($sr['PP'] ?? ''); if ($pp === '') foreach ($allEnds as $e) if ($e >= $sr['D']) { $pp = $e; break; }
            $all[] = [$u, $pp, 'Pay sheet', (string)$sr['FuelType'], (string)$sr['D'], (string)($sr['Location'] ?? ''), round((float)$sr['Litres'], 2), null, (($sr['match'] ?? null) !== null || !empty($sr['manual'])) ? 'Matched' : 'No fuel record'];
        }
        foreach ($rec as $j => $rr) {   // every fuel-record purchase, for the full export
            $pp = ''; foreach ($allEnds as $e) if ($e >= $rr['D']) { $pp = $e; break; }
            $isD = strcasecmp((string)($rr['Prod'] ?? ''), 'DEF') === 0;
            $all[] = [$u, $pp, 'Fuel records', $isD ? 'DEF' : 'Diesel', (string)$rr['D'], (string)($rr['StdLoc'] ?? ''), round((float)$rr['Litres'], 2), (!$isD && $rr['BrokerCost'] !== null) ? round((float)$rr['BrokerCost'], 2) : null, isset($used[$j]) ? 'Matched' : 'Not on pay sheet'];
        }
        foreach ($rec as $j => $rr) {   // in the fuel records, not on the pay sheet: the pay period it falls in
            if (isset($used[$j])) continue;
            $pp = ''; foreach ($allEnds as $e) if ($e >= $rr['D']) { $pp = $e; break; }
            if ($pp === '' || $pp < $pLo || $pp > $pHi) continue;
            $isDef = strcasecmp((string)($rr['Prod'] ?? ''), 'DEF') === 0;   // DEF is not priced at the diesel Broker rate
            $add($u, $pp, 'p', (float)$rr['Litres'], (!$isDef && $rr['BrokerCost'] !== null) ? (float)$rr['BrokerCost'] : null, (string)$rr['D'], (string)($rr['StdLoc'] ?? ''), $isDef ? 'DEF' : 'Diesel');
        }
    }
    uasort($out, fn($a, $b) => [$b['pp'], (int)$a['unit'], $a['unit']] <=> [$a['pp'], (int)$b['unit'], $b['unit']]);
    return ['rows' => array_values($out), 'checked' => $checked, 'items' => $items, 'all' => $all];
}

$view = (($_GET['view'] ?? '') === 'missed') ? 'missed' : ''; $missed = null;
$incDef = (($_GET['def'] ?? '1') !== '0');   // include DEF in the missed summary and its export
$embed = ($view === '' && ($_GET['embed'] ?? '') === '1');   // the unit tile on the Units page: just one unit's pay sheet beside its fuel records, loaded in a frame so the list above does not move
$rowsAll = []; $loadedThrough = ''; $pend = false; $rangeMode = false; $rangeA = $rangeB = ''; $pLo = $pHi = $spanEnd = ''; $fy = $fm = 0; $periodsIn = []; $err = ''; $periods = []; $period = ''; $start = ''; $rows = []; $detail = null;
$unitF = trim((string)($_GET['unit'] ?? ''));
$coF = trim((string)($_GET['co'] ?? '')); $drF = trim((string)($_GET['dr'] ?? '')); $opt = ['u' => [], 'c' => [], 'd' => []];
$termF = trim((string)($_GET['tm'] ?? '')); $terms = [];
$DOM = "(SELECT TOP (1) va.Domicile FROM dbo.VehicleAssetInfo va WHERE va.Number = LTRIM(RTRIM(s.Unit)))";   // the unit's terminal (Domicile on Maintenance > Vehicle Assets)
$tolL = isset($_GET['tl']) && is_numeric($_GET['tl']) ? max(0, (float)$_GET['tl']) : 2.0;     // litres difference worth flagging
$tolD = isset($_GET['td']) && is_numeric($_GET['td']) ? max(0, (float)$_GET['td']) : 5.0;     // dollars difference worth flagging
$validDate = function ($v) { return (is_string($v) && preg_match('/^\d{4}-\d\d-\d\d$/', $v) && strtotime($v)) ? $v : ''; };

// the Broker rate for a purchase, as on the Broker Chargeback page: External (cardlock) locations at Broker Cardlock, everything else at Broker Yard
$RATE = "OUTER APPLY (SELECT " . bp_contract_fuel_sql($pdo, 'FUEL_YARD', 'fd.VehicleNumber', "(SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Broker Yard' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC)") . " AS BrokerYard,
                             " . bp_contract_fuel_sql($pdo, 'FUEL_ROAD', 'fd.VehicleNumber', "(SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Broker Cardlock' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC)") . " AS BrokerCardlock) pr";
[$FDSRC, $FDEXT, $FDONCARD] = bf_purchases($pdo);   // daily PetroPass / Stinson / Esso purchases are cardlock fuel even when the location is not in the Xref
$ISDEF = "UPPER(LTRIM(RTRIM(ISNULL(fd.ProductType, '')))) = 'DEF'";
$BCOST = "CASE WHEN {$ISDEF} THEN fd.Litres * pr.BrokerYard WHEN flx.SupplierType = 'External' OR {$FDEXT} = 1 THEN fd.Litres * pr.BrokerCardlock ELSE fd.Litres * pr.BrokerYard END";

try {
    $periods = $pdo->query("SELECT CONVERT(varchar(10), PayPeriodEnd, 23) AS P, MAX(CONVERT(varchar(10), PayDate, 23)) AS PayDate, COUNT(*) AS Units FROM dbo.BrokerPaySettlement GROUP BY PayPeriodEnd ORDER BY PayPeriodEnd DESC")->fetchAll();
    // Year / Month narrow the pay periods on offer; Pay period is one of them, or all of them (a blank pay period)
    $fy = (int)($_GET['y'] ?? 0); if ($fy < 2000 || $fy > 2100) $fy = 0;
    $fm = (int)($_GET['m'] ?? 0); if ($fm < 1 || $fm > 12) $fm = 0;
    $periodsIn = array_values(array_filter($periods, function ($x) use ($fy, $fm) { return (!$fy || (int)substr($x['P'], 0, 4) === $fy) && (!$fm || (int)substr($x['P'], 5, 2) === $fm); }));
    $period = $validDate((string)($_GET['period'] ?? ''));
    if ($period !== '' && !in_array($period, array_column($periods, 'P'), true)) $period = '';
    if (!isset($_GET['period']) && !$fy && !$fm && $periods) $period = $periods[0]['P'];   // nothing chosen: the latest pay period
    if ($period !== '') { $pLo = $pHi = $period; }
    elseif ($periodsIn) { $pLo = end($periodsIn)['P']; $pHi = $periodsIn[0]['P']; }   // all the periods in the year / month
    if ($pLo !== '') {
        // a pay period runs from the day after the previous period's end (14 days when there is none); the span starts at the earliest one's start
        $st = $pdo->prepare("SELECT CONVERT(varchar(10), DATEADD(day, 1, ISNULL((SELECT MAX(PayPeriodEnd) FROM dbo.BrokerPaySettlement WHERE PayPeriodEnd < CAST(:p1 AS date)), DATEADD(day, -14, CAST(:p2 AS date)))), 23)");
        $st->execute([':p1' => $pLo, ':p2' => $pLo]);
        $start = (string)$st->fetchColumn(); $spanEnd = $pHi;
        try { $st = $pdo->prepare("SELECT DISTINCT $DOM AS V FROM dbo.BrokerPaySettlement s WHERE s.PayPeriodEnd >= :lo AND s.PayPeriodEnd <= :hi AND $DOM IS NOT NULL"); $st->execute([':lo' => $pLo, ':hi' => $pHi]);
              $terms = array_map(fn($r) => (string)$r['V'], $st->fetchAll()); natcasesort($terms); $terms = array_values($terms); } catch (Throwable $e4) {}
    }
    if ($pLo !== '') {   // the Unit / Company / Driver lists: whatever is on the pay in the chosen periods
        foreach (['Unit' => 'u', 'CompanyName' => 'c', 'DriverName' => 'd'] as $col => $k) {
            try { $st = $pdo->prepare("SELECT DISTINCT LTRIM(RTRIM(s.$col)) AS V FROM dbo.BrokerPaySettlement s WHERE s.$col IS NOT NULL AND LTRIM(RTRIM(s.$col)) <> '' AND s.PayPeriodEnd >= :lo AND s.PayPeriodEnd <= :hi");
                  $st->execute([':lo' => $pLo, ':hi' => $pHi]); $vals = array_map(fn($r) => (string)$r['V'], $st->fetchAll()); natcasesort($vals); $opt[$k] = array_values($vals); } catch (Throwable $e6) {}
        }
    }
    if ($pLo !== '' && ($view === 'missed' || !$embed)) {
        try { $pdo->query("SELECT TOP (1) Domicile FROM dbo.VehicleAssetInfo")->fetchAll(); $DOMX = $DOM; } catch (Throwable $eD) { $DOMX = "CAST(NULL AS varchar(50))"; }
        $loadedThrough = ''; try { try { $loadedThrough = (string)$pdo->query("SELECT CONVERT(varchar(10), MAX(LoadedThrough), 23) FROM dbo.vFuelLoadedThrough")->fetchColumn(); } catch (Throwable $eL0) { $loadedThrough = (string)$pdo->query("SELECT CONVERT(varchar(10), MAX(PurchaseDate), 23) FROM dbo.FuelDetail")->fetchColumn(); } } catch (Throwable $eL) {}
        $pend = $loadedThrough !== '' && ($period !== '' ? $spanEnd > $loadedThrough : $start > $loadedThrough);   // the card file for these dates has not arrived (monthly, up to ~6 weeks late)
        $IC = bp_item_carried_sql($pdo);   // deduction lines marked carried forward (sql/237) are left out
        $NS = bp_fuel_note_sql($pdo);   // pay-sheet lines marked "note only" (sql/236) are left out
        $st = $pdo->prepare("
            SELECT t.Unit, MAX(t.CompanyName) AS CompanyName, MAX(t.DriverName) AS DriverName, MAX(t.Term) AS Term, SUM(t.SheetL) AS SheetL, SUM(t.SheetDefL) AS SheetDefL, SUM(t.SheetN) AS SheetN, SUM(t.FuelDed) AS FuelDed, SUM(t.DefDed) AS DefDed
            FROM (SELECT LTRIM(RTRIM(s.Unit)) AS Unit, s.CompanyName, s.DriverName, {$DOMX} AS Term,
                   ISNULL((SELECT SUM(f.Litres) FROM dbo.BrokerPayFuel f WHERE f.SettlementID = s.SettlementID AND f.FuelType = 'Diesel'{$NS}), 0) AS SheetL,
                   ISNULL((SELECT SUM(f.Litres) FROM dbo.BrokerPayFuel f WHERE f.SettlementID = s.SettlementID AND f.FuelType = 'DEF'{$NS}), 0) AS SheetDefL,
                   (SELECT COUNT(*) FROM dbo.BrokerPayFuel f WHERE f.SettlementID = s.SettlementID AND f.FuelType = 'Diesel'{$NS}) AS SheetN,
                   ISNULL((SELECT SUM(i.Amount) FROM dbo.BrokerPayItem i WHERE i.SettlementID = s.SettlementID AND i.ItemType = 'Deduction' AND i.Category = 'Fuel'{$IC}), 0) AS FuelDed,
                   ISNULL((SELECT SUM(i.Amount) FROM dbo.BrokerPayItem i WHERE i.SettlementID = s.SettlementID AND i.ItemType = 'Deduction' AND i.Category = 'DEF'{$IC}), 0) AS DefDed
                  FROM dbo.BrokerPaySettlement s WHERE s.PayPeriodEnd >= :lo AND s.PayPeriodEnd <= :hi) t
            GROUP BY t.Unit
            ORDER BY CASE WHEN ISNUMERIC(t.Unit) = 1 THEN CAST(t.Unit AS int) ELSE 99999 END, t.Unit");
        $par = [':lo' => $pLo, ':hi' => $pHi];
        $st->execute($par);
        $rows = $st->fetchAll();
        $rec = [];
        try {
            $st = $pdo->prepare("
                SELECT LTRIM(RTRIM(fd.VehicleNumber)) AS Unit, SUM(CASE WHEN {$ISDEF} THEN 0 ELSE 1 END) AS N, SUM(CASE WHEN {$ISDEF} THEN 0 ELSE fd.Litres END) AS Litres, SUM(CASE WHEN {$ISDEF} THEN 0 ELSE $BCOST END) AS BrokerCost,
                       SUM(CASE WHEN {$ISDEF} THEN fd.Litres ELSE 0 END) AS DefL, SUM(CASE WHEN {$ISDEF} THEN $BCOST ELSE 0 END) AS DefCost
                FROM {$FDSRC} fd
                LEFT JOIN dbo.FuelLocationXref flx ON flx.RawName = fd.Location
                $RATE
                WHERE fd.PurchaseDate >= :a AND fd.PurchaseDate <= :b
                  AND LTRIM(RTRIM(fd.VehicleNumber)) IN (SELECT LTRIM(RTRIM(Unit)) FROM dbo.BrokerPaySettlement WHERE PayPeriodEnd >= :lo AND PayPeriodEnd <= :hi)
                GROUP BY LTRIM(RTRIM(fd.VehicleNumber))");
            $st->execute([':a' => $start, ':b' => $spanEnd, ':lo' => $pLo, ':hi' => $pHi]);
            foreach ($st->fetchAll() as $r) $rec[$r['Unit']] = $r;
        } catch (Throwable $e2) { $err = 'The fuel purchase records could not be read: ' . safe_err($e2); }
        foreach ($rows as &$r) {
            $x = $rec[trim((string)$r['Unit'])] ?? null;
            $r['RecL'] = $x ? (float)$x['Litres'] : 0.0; $r['RecN'] = $x ? (int)$x['N'] : 0; $r['BrokerCost'] = $x ? (float)$x['BrokerCost'] : 0.0;
            $r['DiffL'] = (float)$r['SheetL'] - $r['RecL'];
            $r['DefRecL'] = $x ? (float)$x['DefL'] : 0.0; $r['DefCost'] = $x ? (float)$x['DefCost'] : 0.0;   // DEF records, priced at the Broker Yard rate
            $r['DiffD'] = (float)$r['FuelDed'] - $r['BrokerCost']; $r['DiffDef'] = (float)$r['DefDed'] - $r['DefCost'];
            $r['PayRate'] = (float)$r['SheetL'] > 0 ? (float)$r['FuelDed'] / (float)$r['SheetL'] : null;
            $r['BrokerRate'] = $r['RecL'] > 0 ? $r['BrokerCost'] / $r['RecL'] : null;
            if ($pend) { $r['Status'] = 'Records pending'; $r['DiffL'] = 0.0; $r['DiffD'] = 0.0; $r['DiffDef'] = 0.0; }
            elseif ((float)$r['SheetL'] == 0 && $r['RecL'] == 0 && (float)$r['FuelDed'] == 0) $r['Status'] = (abs($r['DiffDef']) > $tolD) ? 'Dollars differ' : ((float)$r['DefDed'] == 0 && $r['DefCost'] == 0 ? 'No fuel' : 'OK');
            elseif ($r['RecL'] == 0) $r['Status'] = 'No fuel records';
            elseif ((float)$r['SheetL'] == 0) $r['Status'] = 'Not on pay sheet';
            elseif (abs($r['DiffL']) > $tolL) $r['Status'] = 'Litres differ';
            elseif (abs($r['DiffD']) > $tolD || abs($r['DiffDef']) > $tolD) $r['Status'] = 'Dollars differ';   // diesel, and DEF deducted against DEF records at the Broker Yard rate
            else $r['Status'] = 'OK';
        }
        unset($r);
        $rowsAll = $rows;   // every unit in the periods: the Terminal / Company tile totals these, whatever is clicked
        $rows = array_values(array_filter($rows, fn($r) => ($termF === '' || trim((string)$r['Term']) === $termF) && ($coF === '' || trim((string)$r['CompanyName']) === $coF) && ($drF === '' || trim((string)$r['DriverName']) === $drF)));
        if ($view === 'missed') {
            if ($unitF !== '') $rows = array_values(array_filter($rows, fn($r) => trim((string)$r['Unit']) === $unitF));
            if (count($rows) > 250) { $err = 'That is ' . count($rows) . ' units: pick a pay period, or a terminal, company or driver, to narrow the missed summary.'; }
            else { try { $missed = bf_missed_summary($pdo, array_map(fn($r) => trim((string)$r['Unit']), $rows), $start, $spanEnd, array_column($periods, 'P'), $pLo, $pHi, $RATE, $BCOST, $incDef); } catch (Throwable $eM) { $err = 'The missed summary could not be built: ' . safe_err($eM); } }
        }
    } elseif ($pLo !== '' && $unitF !== '' && $embed) {
        // a unit can be looked at over any span (the pay period by default): From / To dates
        $okD = function ($v) use ($validDate) { $v = $validDate($v); return ($v !== '' && (int)substr($v, 0, 4) >= 2000 && (int)substr($v, 0, 4) <= 2100) ? $v : ''; };
        $rFrom = $okD((string)($_GET['from'] ?? '')); $rTo = $okD((string)($_GET['to'] ?? ''));
        if ($rFrom !== '' && $rTo !== '' && $rFrom <= $rTo && (strtotime($rTo) - strtotime($rFrom)) / 86400 <= 400) { $rangeMode = true; $rangeA = $rFrom; $rangeB = $rTo; }
        else { $rangeA = $start; $rangeB = $spanEnd; if ($period === '') $rangeMode = true; }   // all periods: the whole span
        $st = $pdo->prepare("SELECT TOP (1) SettlementID, Unit, CompanyName, DriverName FROM dbo.BrokerPaySettlement WHERE LTRIM(RTRIM(Unit)) = :u ORDER BY CASE WHEN PayPeriodEnd = CAST(:p AS date) THEN 0 ELSE 1 END, PayPeriodEnd DESC");
        $st->execute([':u' => trim($unitF), ':p' => $pHi]);
        $detail = $st->fetch() ?: null;
        $uNav = ['prev' => null, 'next' => null]; $dNav = ['prev' => null, 'next' => null, 'pos' => 0, 'n' => 0];
        if (!$detail) $err = 'That unit was not found on any broker pay.';
        else {
            try {   // the same unit's previous and next pay periods, and the other units paid in this pay period (for the arrows above the table)
                if ($period !== '') {
                    foreach (['prev' => ['<', 'DESC'], 'next' => ['>', 'ASC']] as $k => $d) {
                        $st = $pdo->prepare("SELECT TOP (1) CONVERT(varchar(10), PayPeriodEnd, 23) AS PE FROM dbo.BrokerPaySettlement WHERE LTRIM(RTRIM(Unit)) = :u AND PayPeriodEnd {$d[0]} CAST(:p AS date) ORDER BY PayPeriodEnd {$d[1]}");
                        $st->execute([':u' => trim($unitF), ':p' => $period]); $uNav[$k] = $st->fetchColumn() ?: null;
                    }
                    $sp = [':p' => $period]; if ($termF !== '') $sp[':t'] = $termF; if ($coF !== '') $sp[':c'] = $coF; if ($drF !== '') $sp[':d'] = $drF;   // the arrows step through the units of the clicked terminal / company only
                    $st = $pdo->prepare("SELECT LTRIM(RTRIM(s.Unit)) AS Unit, s.DriverName FROM dbo.BrokerPaySettlement s WHERE s.PayPeriodEnd = CAST(:p AS date)" . ($termF !== '' ? " AND $DOM = :t" : '') . ($coF !== '' ? " AND LTRIM(RTRIM(s.CompanyName)) = :c" : '') . ($drF !== '' ? " AND LTRIM(RTRIM(s.DriverName)) = :d" : '') . " ORDER BY CASE WHEN ISNUMERIC(s.Unit) = 1 THEN CAST(s.Unit AS int) ELSE 99999 END, s.Unit");
                    $st->execute($sp); $sib = $st->fetchAll();
                    foreach ($sib as $i => $x) if ($x['Unit'] === trim($unitF)) { $dNav = ['prev' => $sib[$i - 1] ?? null, 'next' => $sib[$i + 1] ?? null, 'pos' => $i + 1, 'n' => count($sib)]; break; }
                }
            } catch (Throwable $eN) {}
            // the sheet's own lines are the BrokerPayFuel rows of its settlement (a mistyped date cannot send one to the wrong page); only a From / To span you typed looks at dates
            $custom = ($rFrom !== '' && $rTo !== '' && $rFrom <= $rTo && (strtotime($rTo) - strtotime($rFrom)) / 86400 <= 400);
            $shW = $custom ? "f.PurchaseDate >= :a AND f.PurchaseDate <= :b" : "s.PayPeriodEnd >= :a AND s.PayPeriodEnd <= :b"; $shP = $custom ? [$rangeA, $rangeB] : [$pLo, $pHi];
            $st = $pdo->prepare("SELECT f.FuelID, f.FuelType, CONVERT(varchar(10), f.PurchaseDate, 23) AS D, f.Location, f.Vendor, f.YardQty, f.RoadQty, f.Litres, CONVERT(varchar(10), s.PayPeriodEnd, 23) AS PP, " . bf_ps_sql() . "
                                 FROM dbo.BrokerPayFuel f JOIN dbo.BrokerPaySettlement s ON s.SettlementID = f.SettlementID
                                 WHERE LTRIM(RTRIM(s.Unit)) = :u AND $shW" . bp_fuel_note_sql($pdo) . " ORDER BY f.PurchaseDate, f.FuelID");
            $st->execute([':u' => trim($unitF), ':a' => $shP[0], ':b' => $shP[1]]); $detail['sheet'] = $st->fetchAll(); bf_flag_outside($detail['sheet']);
            $detail['noted'] = [];   // lines marked "note only": shown below the table, not counted
            if (bp_fuel_note_sql($pdo) !== '') try {
                $st = $pdo->prepare("SELECT f.FuelID, f.FuelType, CONVERT(varchar(10), f.PurchaseDate, 23) AS D, f.Litres, CONVERT(varchar(10), s.PayPeriodEnd, 23) AS PP, n.Note, n.CreatedBy, CONVERT(varchar(10), n.CreatedAt, 23) AS At
                                     FROM dbo.BrokerPayFuelNote n JOIN dbo.BrokerPayFuel f ON f.FuelID = n.FuelID JOIN dbo.BrokerPaySettlement s ON s.SettlementID = f.SettlementID
                                     WHERE LTRIM(RTRIM(s.Unit)) = :u AND $shW ORDER BY f.PurchaseDate, f.FuelID");
                $st->execute([':u' => trim($unitF), ':a' => $shP[0], ':b' => $shP[1]]); $detail['noted'] = $st->fetchAll();
            } catch (Throwable $eNo) {}
            // the pay periods that overlap the span (a period ends on PayPeriodEnd and runs 14 days)
            $st = $pdo->prepare("SELECT CONVERT(varchar(10), s.PayPeriodEnd, 23) AS PP, i.ItemType, i.Item, i.Category, i.Amount, i.HST, i.Total
                                 FROM dbo.BrokerPayItem i JOIN dbo.BrokerPaySettlement s ON s.SettlementID = i.SettlementID
                                 WHERE LTRIM(RTRIM(s.Unit)) = :u AND i.Category IN ('Fuel', 'DEF')" . bp_item_carried_sql($pdo) . " AND s.PayPeriodEnd >= :a AND s.PayPeriodEnd <= DATEADD(day, 13, CAST(:b AS date))
                                 ORDER BY s.PayPeriodEnd, i.Category, i.Item");
            $st->execute([':u' => trim($unitF), ':a' => $rangeA, ':b' => $rangeB]); $detail['items'] = $st->fetchAll();
            $st = $pdo->prepare("
                SELECT fd.id AS RecID, fd.MovedFrom, CONVERT(varchar(10), fd.PurchaseDate, 23) AS D, fd.Location, ISNULL(NULLIF(LTRIM(RTRIM(flx.StandardName)), ''), fd.Location) AS StdLoc, CASE WHEN {$FDEXT} = 1 THEN 'External' ELSE flx.SupplierType END AS SupplierType, fd.Litres, fd.Invoice, {$FDONCARD} AS OnCard,
                       pr.BrokerYard, pr.BrokerCardlock, $BCOST AS BrokerCost, fd.ProductType AS Prod
                FROM {$FDSRC} fd LEFT JOIN dbo.FuelLocationXref flx ON flx.RawName = fd.Location $RATE
                WHERE LTRIM(RTRIM(fd.VehicleNumber)) = :u AND fd.PurchaseDate >= :a AND fd.PurchaseDate <= :b ORDER BY fd.PurchaseDate, fd.id");
            $st->execute([':u' => trim($unitF), ':a' => $rangeA, ':b' => $rangeB]);
            $detail['rec'] = $st->fetchAll();
            $moMoved = [];   // purchases moved off this unit (sql/279): listed under the table so they can be put back
            if (bp_fuel_move_ready($pdo)) { try {
                $st = $pdo->prepare("SELECT fd.id AS RecID, CONVERT(varchar(10), fd.PurchaseDate, 23) AS D, fd.Location, fd.Litres, mv.ToUnit, mv.MovedBy, CONVERT(varchar(10), mv.MovedAt, 23) AS MovedOn, mv.Note
                    FROM {$FDSRC} fd JOIN dbo.BrokerFuelUnitMove mv ON mv.RecID = fd.id AND UPPER(LTRIM(RTRIM(mv.ToUnit))) = UPPER(LTRIM(RTRIM(fd.VehicleNumber)))
                    WHERE UPPER(LTRIM(RTRIM(mv.FromUnit))) = UPPER(:u) AND UPPER(LTRIM(RTRIM(mv.ToUnit))) <> UPPER(:u2) AND fd.PurchaseDate >= :a AND fd.PurchaseDate <= :b ORDER BY fd.PurchaseDate, fd.id");
                $st->execute([':u' => trim($unitF), ':u2' => trim($unitF), ':a' => $rangeA, ':b' => $rangeB]); $moMoved = $st->fetchAll();
            } catch (Throwable $eM) { $moMoved = []; } }
            bp_fuel_moved_out($moMoved);
            $detail['tax'] = [];   // the unit's months: card-file litres against the fuel tax grid's litres (sql/13_BrokerFuelCheck_Views.sql)
            try { $st = $pdo->prepare("SELECT CONVERT(varchar(10), MonthStart, 23) AS M, DetailLitres, TaxLitres, DiffLitres, DiffPct, Flag, Status FROM dbo.vFuelDetailVsTax WHERE UPPER(LTRIM(RTRIM(UnitNumber))) = UPPER(:u) AND MonthStart >= DATEADD(day, 1 - DAY(CAST(:a AS date)), CAST(:a2 AS date)) AND MonthStart <= CAST(:b AS date) ORDER BY MonthStart");
                  $st->execute([':u' => trim($unitF), ':a' => $rangeA, ':a2' => $rangeA, ':b' => $rangeB]); $detail['tax'] = $st->fetchAll(); } catch (Throwable $eT) {}
            // pair each pay-sheet diesel purchase with a fuel record on the same day with about the same litres (within 0.5 L); the rest are one-sided
            $used = bp_fuel_apply_manual($pdo, $detail['sheet'], $detail['rec']);   // purchases merged by hand come first
            foreach ($detail['sheet'] as $i => &$sr) {
                if (!empty($sr['manual'])) continue;
                $sr['match'] = null;
                if ($sr['FuelType'] !== 'Diesel') continue;
                $best = null; $bd = 9e9;
                foreach ($detail['rec'] as $j => $rr) {
                    if (isset($used[$j]) || $rr['D'] !== $sr['D']) continue;
                    $d = abs((float)$rr['Litres'] - (float)$sr['Litres']);
                    if ($d <= 0.5 && $d < $bd) { $best = $j; $bd = $d; }
                }
                if ($best !== null) { $used[$best] = true; $sr['match'] = $best; }
            }
            unset($sr);
            bp_fuel_combine_splits($detail['sheet'], $detail['rec'], $used, 'D');   // one purchase split across same-day records (3.49 L + 568.63 L = 572.12 L)
            $defIdx = [];   // DEF bought on a card also shows in the fuel records: pair it by day and litres once the diesel has taken its own
            foreach ($detail['sheet'] as $i => &$sr) {
                if ($sr['FuelType'] !== 'DEF' || !empty($sr['manual'])) continue;
                $best = null; $bd = 9e9;
                foreach ($detail['rec'] as $j => $rr) {
                    if (isset($used[$j]) || $rr['D'] !== $sr['D']) continue;
                    $d = abs((float)$rr['Litres'] - (float)$sr['Litres']);
                    if ($d <= 0.5 && $d < $bd) { $best = $j; $bd = $d; }
                }
                if ($best !== null) { $used[$best] = true; $defIdx[$best] = true; $sr['match'] = $best; }
            }
            unset($sr);
            bp_fuel_match_undated($detail['sheet'], $detail['rec'], $used, $defIdx, 'D');   // a pay-sheet line keyed with no date is paired by litres
            // same litres to the hundredth but the date is a day or two out (the pay sheet is keyed the day after the card swipe, or the reverse): pair them rather than leave two orphans
            $dayOff = 0;
            foreach ($detail['sheet'] as $i => &$sr) {
                if (!empty($sr['manual']) || (isset($sr['match']) && $sr['match'] !== null) || !in_array($sr['FuelType'], ['Diesel', 'DEF'], true)) continue;
                $best = null; $bk = 9e9;
                foreach ($detail['rec'] as $j => $rr) {
                    if (isset($used[$j])) continue;
                    $dd = abs((strtotime($rr['D']) - strtotime($sr['D'])) / 86400); $lt = abs((float)$rr['Litres'] - (float)$sr['Litres']);
                    if ($dd >= 1 && $dd <= 2 && $lt <= 0.05 && $dd * 10 + $lt < $bk) { $best = $j; $bk = $dd * 10 + $lt; }
                }
                if ($best !== null) { $used[$best] = true; $sr['match'] = $best; $dayOff++; if ($sr['FuelType'] === 'DEF') $defIdx[$best] = true; }
            }
            unset($sr); $detail['dayoff'] = $dayOff;
            bf_match_outside($detail['sheet'], $detail['rec'], $used, $defIdx);   // a date keyed outside the pay period: still matched to a record on litres
            $detail['sheet'] = bp_fuel_attach_rates($pdo, $detail['sheet'], 'D', (string)$detail['Unit']);   // Broker Yard rate for DEF, and rates to price a purchase with no fuel record
            foreach ($detail['rec'] as $j => &$rr) { $rr['matched'] = isset($used[$j]); if (isset($defIdx[$j]) || strcasecmp((string)($rr['Prod'] ?? ''), 'DEF') === 0) $rr['def'] = true; }   // every DEF record is DEF, matched or not
            unset($rr);
        }
    }
} catch (Throwable $e) {
    $err = 'The broker pay or fuel tables could not be read -- has the broker pay import (Task 23) been set up, and SELECT granted to report_ro? ' . safe_err($e);
}

$breadcrumb = '<a href="' . BASE_URL . '/fuel/">Fuel Reporting</a> / ' . ($detail ? '<a href="' . BASE_URL . '/fuel/broker-pay-fuel.php?period=' . h($pHi) . '">Broker Pay Fuel Check</a> / Unit ' . h($detail['Unit']) : 'Broker Pay Fuel Check');
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/fuel-shell.php';
$self = BASE_URL . '/fuel/broker-pay-fuel.php';
if ($embed) echo '<style>.topbar, .pp-full{display:none !important} body{background:#fff !important} main.page{padding:0 8px 6px !important; max-width:none !important; margin:0 !important} .bf-body .bf-h{margin-top:4px !important} .bf-body select{border:1px solid var(--line,#cfd7e4) !important; border-radius:8px !important; padding:3px 8px !important; background:#fff !important; font:inherit; font-size:13px} .bf-body .fa-table tr.fa-one td{background:#eaf0f8 !important} .bf-body .fa-tools .btn,.bf-body .fa-tools button{border-radius:8px} .bf-hrow{position:sticky;top:0;z-index:6;background:#fff;padding-top:4px} .bf-body .fa-tools{position:sticky;top:var(--bfh,40px);z-index:5;background:#fff;padding:3px 0}</style>';
else {
    $ctl = '';
    if ($periods) {
        $yrs = array_values(array_unique(array_map(fn($x) => (int)substr($x['P'], 0, 4), $periods))); $mn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
        ob_start(); ?>
<form method="get" id="bfForm" class="dbx-ctl">
<?php if ($view === 'missed'): ?><input type="hidden" name="view" value="missed"><?php endif; ?>
<?php foreach (['tm' => $termF, 'co' => $coF, 'dr' => $drF, 'unit' => $unitF] as $hk => $hv): if ($hv !== ''): ?><input type="hidden" name="<?= $hk ?>" value="<?= h($hv) ?>"><?php endif; endforeach; ?>
<select class="month-select" name="y" data-reset="period" title="Pay period ending: year"><option value="">All years</option><?php foreach ($yrs as $y): ?><option value="<?= $y ?>"<?= $y === $fy ? ' selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select>
<select class="month-select" name="m" data-reset="period" title="Pay period ending: month"><option value="">All months</option><?php foreach ($mn as $i => $n): ?><option value="<?= $i + 1 ?>"<?= $i + 1 === $fm ? ' selected' : '' ?>><?= h($n) ?></option><?php endforeach; ?></select>
<select class="month-select" name="period" id="bfPeriod" title="Pay period ending"><option value="">All periods<?= ($fy || $fm) ? ' in range' : '' ?> (<?= count($periodsIn) ?>)</option><?php foreach ($periodsIn as $p): ?><option value="<?= h($p['P']) ?>"<?= $p['P'] === $period ? ' selected' : '' ?>><?= h(bf_date($p['P'])) ?> (paid <?= h(bf_date($p['PayDate'], false)) ?>, <?= (int)$p['Units'] ?> units)</option><?php endforeach; ?></select>
<?php if ($unitF !== '' && $view === ''): ?><input type="date" title="Look at this unit over any span of dates (up to about a year): from" class="date-input" name="from" id="bfFrom" value="<?= h($rangeMode ? $rangeA : '') ?>" min="2000-01-01" max="2100-12-31"><span class="dim">to</span><input type="date" class="date-input" name="to" id="bfTo" value="<?= h($rangeMode ? $rangeB : '') ?>" min="2000-01-01" max="2100-12-31"><?php endif; ?>
<label title="Flag a unit when the litres on the pay sheet and in the fuel records differ by more than this">Flag L <input type="number" class="text-input" style="width:52px" name="tl" value="<?= h($tolL) ?>" min="0" step="0.5"></label>
<label title="Flag a unit when the fuel deducted and the Broker-rate cost differ by more than this">Flag $ <input type="number" class="text-input" style="width:52px" name="td" value="<?= h($tolD) ?>" min="0" step="1"></label>
<?php if ($view === 'missed'): ?><input type="hidden" name="def" value="0"><label title="Include DEF purchases in the missed summary and the Excel export"><input type="checkbox" name="def" value="1"<?= $incDef ? ' checked' : '' ?>> DEF</label><?php endif; ?>
<?php if (isset($_GET['period']) || $fy || $fm || $termF !== '' || $unitF !== '' || $coF !== '' || $drF !== ''): ?><a href="<?= h($self) ?>" style="font-size:12px">Clear filters</a><?php endif; ?>
</form>
<?php   $ctl = ob_get_clean();
    }
    fuel_shell_start('fuel-broker-pay-fuel');
    $qs = $_GET; unset($qs['view'], $qs['unit'], $qs['from'], $qs['to'], $qs['embed']); $qsM = $qs + ['view' => 'missed']; if (!isset($qsM['period']) && $period !== '') $qsM['period'] = $period; $qsU = $qs; if ($period !== '' && !isset($qsU['period'])) $qsU['period'] = $period;
    $hdTabs = $periods ? '<div class="sd-tabs"><a href="' . h($self) . '?' . h(http_build_query($qsU)) . '"' . ($view === '' ? ' class="on"' : '') . '>Units</a><a href="' . h($self) . '?' . h(http_build_query($qsM)) . '"' . ($view === 'missed' ? ' class="on"' : '') . '>Missed summary</a></div>' : '';
    echo '<div class="dbx-head"><div class="dbx-ttl"><h2>Broker Pay Fuel Check <small>' . h(date('l, M j')) . '</small></h2>' . $hdTabs . ($loadedThrough !== '' ? '<span class="dim" style="font-size:12px;white-space:nowrap" title="Fuel records are loaded through this date: the latest purchase in any fuel feed (monthly card file, PetroPass, yard pump, Stinson)">Data to ' . h(bf_date($loadedThrough, false)) . '</span>' : '') . '</div><span style="flex:1"></span>' . $ctl . '</div>';
}
?>
<style>
/* fuel shell look: one white card holding the filters, tabs and the report; pills like the other fuel pages */
.bf-body { overflow: auto; }
.bf-body.bf-flex { display: flex; flex-direction: column; overflow: hidden; }
.bf-split { display: grid; grid-template-rows: minmax(0, 1fr) minmax(0, 1.25fr); gap: 6px; flex: 1 1 auto; min-height: 560px; }
.bf-top { display: grid; grid-template-columns: 600px minmax(0, 1fr) minmax(250px, 320px); gap: 6px; min-height: 0; }
.bf-split > .bf-top { min-height: 0; }
.bf-filt { display: flex; flex-direction: column; gap: 4px; }
.bf-filt .controls { margin: 0; gap: 6px 12px; }
.bf-filt .control-group { width: 100%; } .bf-filt .control-group-row { width: 100%; }
.bf-filt .control-group-row > select, .bf-filt .control-group-row > input.text-input { flex: 1 1 90px; min-width: 0; width: auto !important; }
.bf-filt .sd-tabs { margin: 0; }
.bf-filt .stat-bar { grid-template-columns: repeat(4, minmax(0, 1fr)) !important; margin: 2px 0 0 !important; }
.bf-filt .stat-bar .stat .v { font-size: 14px !important; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.bf-list #bfTable th:nth-child(2), .bf-list #bfTable td:nth-child(2), .bf-list #bfTable th:nth-child(n+7):nth-child(-n+9), .bf-list #bfTable td:nth-child(n+7):nth-child(-n+9),
.bf-list #bfTable th:nth-child(n+11):nth-child(-n+14), .bf-list #bfTable td:nth-child(n+11):nth-child(-n+14) { display: none; }   /* the condensed list: the rest is in the check tile below */
.dbx-head .sd-tabs, .bf-body .sd-tabs { display: flex; gap: 6px; margin: 0 0 6px; }
.dbx-head .sd-tabs a, .bf-body .sd-tabs a { padding: 3px 12px; border: 1px solid var(--line, #e1e6ef); border-radius: 999px; font-size: 12.5px; font-weight: 600; text-decoration: none; color: var(--ink-soft); background: #fff; }
.dbx-head .sd-tabs a.on, .bf-body .sd-tabs a.on { background: var(--accent, #2b5d8a); border-color: var(--accent, #2b5d8a); color: #fff; }
.bf-sh { height: 20px; line-height: 20px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--ink-soft); margin: 6px 0 2px; }
.bf-sum { overflow-x: hidden; }
.bf-sumt { width: 100%; }
.bf-ded { overflow: auto; padding-top: 0 !important; }
.bf-ded > .bf-sh { position: sticky; top: 0; z-index: 3; background: #fff; margin: 0; height: 22px; line-height: 22px; padding-top: 6px; box-sizing: content-box; }
.bf-ded .bf-dtot { position: sticky; top: 28px; z-index: 2; background: #fff; }
.bf-dtot { display: flex; justify-content: space-between; gap: 10px; font: inherit; font-weight: 700; padding: 3px 6px; border-bottom: 1px solid var(--line, #e1e6ef); } .bf-dtot b { font-family: var(--font-mono); }
#bfDedBody { font: inherit; color: var(--ink, inherit); }
.bf-list .table-scroll { width: 100%; } .bf-list #bfTable { width: 100%; }
.bf-sumt th, .bf-sumt td { padding: 3px 6px !important; }
.bf-sumt th:nth-child(2), .bf-sumt td:nth-child(2) { width: 46px; } .bf-sumt th:nth-child(3), .bf-sumt td:nth-child(3) { width: 74px; } .bf-sumt th:nth-child(4), .bf-sumt td:nth-child(4) { width: 90px; } .bf-sumt th:nth-child(5), .bf-sumt td:nth-child(5) { width: 42px; }
.bf-sumt td:first-child { overflow: hidden; text-overflow: ellipsis; } .bf-sumt tbody tr { cursor: pointer; } .bf-sumt tbody tr:hover td { background: rgba(42, 111, 176, .07); }
.bf-sumt tr.bf-allrow td { border-bottom: 1px solid var(--line, #e1e6ef); } .bf-sumt tr.bf-sel td, #bfTable tr.bf-sel td { background: #e4eefb; }
.bf-split:not(.bf-msplit) { grid-template-rows: auto minmax(0, 1fr); }
.bf-split:not(.bf-msplit) > .bf-top { height: var(--bftop, 260px); }
.bf-msplit { grid-template-rows: minmax(0, 1fr) minmax(0, 1fr); }
.dbx-head, .dbx-head * { white-space: nowrap; } .dbx-head .dbx-ttl { flex: none; } .dbx-head .dbx-ctl { gap: 6px; flex-wrap: nowrap; align-items: center; font-size: 12px; }
.dbx-head .dbx-ctl .month-select { max-width: 190px; } .dbx-head .dbx-ctl input.text-input { width: 46px !important; } .dbx-head .dbx-ctl .date-input { width: 122px; }
.dbx-head .dbx-ctl label { display: inline-flex; align-items: center; gap: 4px; }
.bf-hrow { display: flex; align-items: center; gap: 12px; margin: 0 0 6px; border-bottom: 1px solid var(--line, #e1e6ef); padding-bottom: 3px; }
.bf-hl { flex: 1 1 auto; min-width: 0; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
.bf-hl .bf-h { border: 0; margin: 0 !important; padding: 0; display: inline; }
.bf-hrow .bf-navs { margin: 0; flex: none; }
.bf-mbar { display: flex; gap: 16px; align-items: center; min-height: 26px; margin: 6px 0 6px; white-space: nowrap; font-size: 12px; }
.bf-mbar > * { flex: none; } .bf-mbar select { height: 24px !important; }
.bf-lbar select { flex: none; width: auto !important; min-width: 250px; } .bf-lbar .dim:last-child { margin-left: auto; }
.bf-xh { display: flex; align-items: center; justify-content: space-between; }
/* tile spacing, title and button size as on Fuel Transactions */
.bf-split { gap: 6px; } .bf-split .bf-tile { border-radius: 10px; padding: 6px 12px 8px; } .bf-split .bf-frame-tile { padding: 0; }
.bf-split .bf-xh, .bf-split .bf-xh2 { font: 700 13px/20px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; text-transform: none; letter-spacing: 0; color: var(--navy, #0e1a2e); margin: 0 0 4px; min-height: 26px; height: auto; gap: 8px; }
.bf-split .bf-xh2 { display: flex; align-items: center; } .bf-xbtn { margin-left: auto; flex: none; font: inherit; font-size: 11px; font-weight: 600; text-transform: none; letter-spacing: 0; padding: 1px 8px; border: 1px solid var(--line, #e1e6ef); border-radius: 6px; background: var(--panel, #fff); color: var(--accent, #2b5d8a); cursor: pointer; } .bf-xbtn:hover { background: #eef4fc; }
.bf-ded > .bf-sh.bf-xh { position: sticky; top: 0; z-index: 3; background: #fff; margin: 0; padding-top: 6px; height: 22px; min-height: 0; box-sizing: content-box; }
.bf-frame-tile { display: flex; flex-direction: column; } .bf-frame-tile > .bf-xh { padding: 6px 12px 0; margin: 0 0 4px; flex: none; } .bf-frame-tile iframe { flex: 1 1 auto; min-height: 0; height: auto; } .bf-frame-tile .bf-ph { flex: 1 1 auto; }
/* Expand: the tile fills the page, the others hide; Collapse brings them back */
.bf-split.bf-focus { grid-template-rows: minmax(0, 1fr) !important; } .bf-split.bf-focus .bf-tile:not(.bf-xl) { display: none !important; }
.bf-split.bf-focus > .bf-top { height: auto !important; grid-template-columns: minmax(0, 1fr) !important; } .bf-split.bf-focus-f > .bf-top { display: none !important; }
.bf-split.bf-focus .bf-list #bfTable th:nth-child(2), .bf-split.bf-focus .bf-list #bfTable td:nth-child(2), .bf-split.bf-focus .bf-list #bfTable th:nth-child(n+7):nth-child(-n+9), .bf-split.bf-focus .bf-list #bfTable td:nth-child(n+7):nth-child(-n+9),
.bf-split.bf-focus .bf-list #bfTable th:nth-child(n+11):nth-child(-n+14), .bf-split.bf-focus .bf-list #bfTable td:nth-child(n+11):nth-child(-n+14) { display: table-cell; }   /* expanded: the whole list, not the condensed one */
.bf-xp .fs-xb, #bfXls { padding: 1px 8px !important; }
#bfXls { font: inherit; font-size: 11px; font-weight: 600; border: 1px solid var(--line, #e1e6ef); border-radius: 6px; background: var(--panel, #fff); color: var(--accent, #2b5d8a); cursor: pointer; height: auto; } #bfXls:hover { background: #eef4fc; }
.bf-xp { display: inline-flex; } .bf-xp .fs-xb { font: inherit; font-size: 11px; font-weight: 600; text-transform: none; letter-spacing: 0; padding: 3px 10px; border: 1px solid var(--line, #e1e6ef); border-radius: 6px; background: var(--panel, #fff); color: var(--accent, #2b5d8a); cursor: pointer; } .bf-xp .fs-xb:hover { background: #eef4fc; }
.bf-miss thead th { position: sticky; top: 0; z-index: 3; }
.bf-miss thead tr.bf-total td { position: sticky; top: var(--bf-th, 27px); z-index: 2; background: #fff; border-top: 0; border-bottom: 0; box-shadow: inset 0 -2px 0 var(--ink); font-weight: 400; font-size: 12.5px; }   /* same locked total line as the PTO Rebate page */
.bf-tile .table-scroll { overflow: visible; }
.bf-lbar select { height: 20px; padding: 0 6px !important; font-size: 12px; text-transform: none; letter-spacing: 0; font-weight: 400; }
.bf-lbar .dim, .bf-lbar a { text-transform: none; letter-spacing: 0; font-weight: 400; }
.bf-tile { border: 1px solid var(--line, #e1e6ef); border-radius: 8px; padding: 4px 10px 8px; overflow: auto; min-height: 0; }
.bf-frame-tile { padding: 0; position: relative; overflow: hidden; }
.bf-frame-tile iframe { width: 100%; height: 100%; border: 0; display: block; background: #fff; }
.bf-ph { padding: 18px; color: var(--ink-soft); }
#bfTable tr.bf-sel td { background: #e4eefb; }
#bfTable tbody tr { cursor: pointer; }
.bf-body .controls { display: flex; flex-wrap: wrap; gap: 6px 16px; align-items: flex-end; margin: 0 0 6px; }
.bf-body .control-group { display: flex; flex-direction: column; align-items: flex-start; gap: 2px; padding: 0 !important; border: 0 !important; background: none !important; }
.bf-body .control-group-label { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--ink-soft); }
.bf-body .control-group-row { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
.bf-body .stat-bar { display: grid !important; grid-template-columns: repeat(auto-fit, minmax(110px, 1fr)); gap: 6px !important; background: none !important; border: 0 !important; margin: 4px 0 8px !important; padding: 0 !important; height: auto !important; min-height: 0 !important; }
.bf-body .stat-bar .stat { display: block !important; box-sizing: border-box !important; background: #fff !important; border: 1px solid var(--line, #e1e6ef) !important; border-top: 3px solid #cfd7e4 !important; border-radius: 8px !important; box-shadow: 0 1px 3px rgba(20, 40, 70, .08) !important; padding: 3px 8px 4px !important; min-width: 0 !important; height: auto !important; min-height: 0 !important; flex: none !important; }
.bf-body .stat-bar .stat .k { white-space: nowrap !important; font-size: 9.5px !important; letter-spacing: .03em !important; overflow: hidden; text-overflow: ellipsis; }
.bf-body .stat-bar .stat .v { font-size: 16px !important; font-family: inherit !important; }
.bf-body .bf-table thead th { background: #eef3f9; color: #44506a; }
.dim { color: var(--ink-soft); }
.bf-navs { display: flex; gap: 16px; align-items: center; margin: 0 0 8px; flex-wrap: wrap; }
.bf-nav { display: flex; gap: 4px; align-items: center; }
.bf-nav small { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--ink-soft); margin-right: 4px; white-space: nowrap; }
.bf-nav a, .bf-nav span { display: inline-flex; align-items: center; justify-content: center; width: 26px; height: 30px; font-size: 22px; line-height: 1; border: 1px solid var(--line); background: var(--paper); color: var(--ink); text-decoration: none; }
.bf-nav a:hover { border-color: var(--ink); } .bf-nav span { color: var(--ink-soft); opacity: .4; }
.bf-first { display: inline-flex; align-items: center; height: 24px; padding: 0 8px; margin-left: 6px; font-size: 12px; border: 1px solid var(--line); background: var(--paper); color: var(--ink); text-decoration: none; font-size: 13px; font-weight: 600; white-space: nowrap; }
.bf-first:hover { border-color: var(--ink); }
.bf-table th, .bf-table td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; }
.bf-table th { padding: 5px 8px; cursor: pointer; user-select: none; }
.bf-table th:hover { text-decoration: underline; }
.bf-table th.s-asc::after { content: " \25B2"; font-size: 9px; } .bf-table th.s-desc::after { content: " \25BC"; font-size: 9px; }
.bf-table td.num, .bf-table th.num { text-align: right; font-family: var(--font-mono); }
.bf-table td.bad { color: var(--fail); font-weight: 600; } .bf-table td.warn { color: var(--nodata); font-weight: 600; }
.bf-table tr.bf-total td { font-weight: 700; border-top: 2px solid var(--ink); }
.bf-table .pill { padding: 1px 8px 1px 6px; font-size: 12px; }
.bf-table thead th.g-sheet { box-shadow: inset 0 -3px 0 #3b78c8; } .bf-table thead th.g-rec { box-shadow: inset 0 -3px 0 #5b8f7b; } .bf-table thead th.g-usd { box-shadow: inset 0 -3px 0 #d6a028; }
.bf-link { color: var(--accent); font-weight: 600; text-decoration: none; }
.bf-h { font-size: 13px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--ink-soft); margin: 14px 0 4px; border-bottom: 1px solid var(--line); padding-bottom: 2px; }
.bf-two { display: flex; flex-wrap: wrap; gap: 8px 28px; align-items: flex-start; }
.bf-note { font-size: 12px; color: var(--ink-soft); margin: 6px 0 0; max-width: 950px; }
tr.bf-one td { background: rgba(214, 160, 40, .14); }
</style>

<?php if ($err !== ''): ?><p class="empty"><?= h($err) ?></p><?php endif; ?>

<div class="<?= $embed ? 'bf-body' : 'fx-card bf-body' . ' bf-flex' ?>">
<?php if ($periods && !$embed): ?>
<?php $qs = $_GET; unset($qs['view'], $qs['unit'], $qs['from'], $qs['to']); $qsM = $qs + ['view' => 'missed']; if (!isset($qsM['period']) && $period !== '') $qsM['period'] = $period; $qsU = $qs; if ($period !== '' && !isset($qsU['period'])) $qsU['period'] = $period; ?>
<?php $yrs = array_values(array_unique(array_map(fn($x) => (int)substr($x['P'], 0, 4), $periods))); $mn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']; ?>
<?php $bfTabs = '<div class="sd-tabs"><a href="' . h($self) . '?' . h(http_build_query($qsU)) . '"' . ($view === '' ? ' class="on"' : '') . '>Units</a><a href="' . h($self) . '?' . h(http_build_query($qsM)) . '"' . ($view === 'missed' ? ' class="on"' : '') . '>Missed summary</a></div>'; ?>
<?php if (false): ?>
<form method="get" id="bfForm"><div class="controls">
    <?php if ($view === 'missed'): ?><input type="hidden" name="view" value="missed"><?php endif; ?>
    <div class="control-group"><span class="control-group-label">Pay period ending</span><div class="control-group-row">
        <select class="month-select" name="y" data-reset="period"><option value="">All years</option><?php foreach ($yrs as $y): ?><option value="<?= $y ?>"<?= $y === $fy ? ' selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select> <select class="month-select" name="m" data-reset="period"><option value="">All months</option><?php foreach ($mn as $i => $n): ?><option value="<?= $i + 1 ?>"<?= $i + 1 === $fm ? ' selected' : '' ?>><?= h($n) ?></option><?php endforeach; ?></select> <select class="month-select" name="period" id="bfPeriod"><option value="">All periods<?= ($fy || $fm) ? ' in range' : '' ?> (<?= count($periodsIn) ?>)</option><?php foreach ($periodsIn as $p): ?><option value="<?= h($p['P']) ?>"<?= $p['P'] === $period ? ' selected' : '' ?>><?= h(bf_date($p['P'])) ?> (paid <?= h(bf_date($p['PayDate'], false)) ?>, <?= (int)$p['Units'] ?> units)</option><?php endforeach; ?></select>
    </div></div>
    <div class="control-group"><span class="control-group-label">Units</span><div class="control-group-row">
        <?php if ($terms): ?><select class="month-select" name="tm"><option value="">All terminals</option><?php foreach ($terms as $v): ?><option value="<?= h($v) ?>"<?= $v === $termF ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select><?php endif; ?>
        <select class="month-select" name="unit"><option value="">All units</option><?php foreach ($opt['u'] as $v): ?><option value="<?= h($v) ?>"<?= $v === $unitF ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select> <select class="month-select" name="co"><option value="">All companies</option><?php foreach ($opt['c'] as $v): ?><option value="<?= h($v) ?>"<?= $v === $coF ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select> <select class="month-select" name="dr"><option value="">All drivers</option><?php foreach ($opt['d'] as $v): ?><option value="<?= h($v) ?>"<?= $v === $drF ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select>
        <?php if (isset($_GET['period']) || $fy || $fm || $termF !== '' || $unitF !== '' || $coF !== '' || $drF !== ''): ?><a href="<?= h($self) ?>" style="align-self:center;font-size:12px">Clear filters</a><?php endif; ?>
    </div></div>
    <?php if ($unitF !== ''): ?>
    <div class="control-group"><span class="control-group-label" title="Look at this unit over any span of dates (up to about a year)">Dates</span><div class="control-group-row"><div class="date-range-box"><input type="date" class="date-input" name="from" id="bfFrom" value="<?= h($rangeMode ? $rangeA : '') ?>" min="2000-01-01" max="2100-12-31"><span class="date-range-sep">to</span><input type="date" class="date-input" name="to" id="bfTo" value="<?= h($rangeMode ? $rangeB : '') ?>" min="2000-01-01" max="2100-12-31"></div>
        <?php if ($rangeMode && $period !== ''): ?><a href="?period=<?= h($period) ?>&amp;unit=<?= urlencode($unitF) ?>&amp;tl=<?= h($tolL) ?>&amp;td=<?= h($tolD) ?>" style="align-self:center;font-size:12px">Back to the pay period</a><?php endif; ?></div></div>
    <?php endif; ?>
    <div class="control-group" title="Flag a unit when the litres on the pay sheet and in the fuel records differ by more than this"><span class="control-group-label">Flag litres over</span><div class="control-group-row"><input type="number" class="text-input" style="width:64px" name="tl" value="<?= h($tolL) ?>" min="0" step="0.5"></div></div>
    <div class="control-group" title="Flag a unit when the fuel deducted and the Broker-rate cost differ by more than this"><span class="control-group-label">Flag dollars over</span><div class="control-group-row"><input type="number" class="text-input" style="width:64px" name="td" value="<?= h($tolD) ?>" min="0" step="1"></div></div>
    <?php if ($view === 'missed' && $missed !== null): ?>
    <div class="control-group"><span class="control-group-label">Show</span><div class="control-group-row"><select id="bfSide" class="month-select"><option value="">Both: missed on pay and in fuel records</option><option value="p">Missed on pay only (in the fuel records, not on the pay sheet)</option><option value="r">Missed in fuel records only (on the pay sheet, no fuel record)</option></select> <button type="button" class="fs-xb" id="bfXls">Export to Excel</button></div></div>
    <?php elseif (false): ?>
    <div class="control-group"><span class="control-group-label">Show</span><div class="control-group-row"><select id="bfShow" class="month-select"><option value="">All units</option><option value="attn">Units to look at</option><option value="OK">OK</option><option value="miss">Missed (pay or fuel records)</option><option value="missPay">Missed on pay (in fuel records, not on pay sheet)</option><option value="missRec">Missed in fuel records (on pay sheet, no fuel records)</option></select><span class="dim" id="bfCount" style="align-self:center;font-size:12px"></span><?php if ($period !== ''): ?><a class="bf-first" href="<?= h($self) ?>?period=<?= urlencode($period) ?>&amp;unit=<?= urlencode(trim((string)$rows[0]['Unit'])) ?>" title="Open the first unit, then step through the units with the arrows">Open first unit &rsaquo;</a><?php endif; ?></div></div>
    <?php endif; ?>
    <?php if ($start !== ''): ?><span class="dim" style="align-self:center;font-size:12px">Fuel records from <?= h(bf_date($unitF !== '' && $rangeA !== '' ? $rangeA : $start)) ?> to <?= h(bf_date($unitF !== '' && $rangeB !== '' ? $rangeB : $spanEnd)) ?></span><?php endif; ?>
</div><noscript><button type="submit">Show</button></noscript></form>
<?php endif; ?>
<?php if ($loadedThrough !== '' && ($pend || $spanEnd > $loadedThrough)): $lt = bf_date($loadedThrough); ?><div class="bf-note" style="margin:0 0 6px"><?php if ($pend): ?><b>Fuel records are not loaded for these dates yet.</b> The monthly card file runs about six weeks behind; the latest purchase loaded is <?= h($lt) ?>. Units show "Records pending" rather than a difference.<?php elseif ($spanEnd > $loadedThrough): ?>Fuel records are loaded through <?= h($lt) ?>; purchases after that are not in them yet, so later differences may not be real.<?php else: ?>Fuel records loaded through <?= h($lt) ?>.<?php endif; ?></div><?php endif; ?>
<?php if (!$embed && $view === '' && $start !== '' && $spanEnd !== ''): $tm = bf_taxmatch($pdo, $start, $spanEnd); if ($tm['feedN'] || $tm['months']): ?>
<div class="bf-note" style="margin:0 0 6px"><b>Tax records:</b>
<?php if ($tm['months'] && !$tm['bad']): ?>the card file matches the fuel tax grid for all <?= (int)$tm['months'] ?> unit-month<?= $tm['months'] === 1 ? '' : 's' ?> in these dates.<?php elseif ($tm['bad']): ?><span style="color:var(--fail);font-weight:600"><?= count($tm['bad']) ?> unit-month<?= count($tm['bad']) === 1 ? '' : 's' ?> differ</span> from the fuel tax grid (<?= (int)$tm['months'] ?> checked).<?php else: ?>no unit-month in these dates has reached the fuel tax grid yet.<?php endif; ?>
<?php if ($tm['feedN']): ?> <?= (int)$tm['feedN'] ?> daily-feed purchase<?= $tm['feedN'] === 1 ? '' : 's' ?> (<?= h(number_format($tm['feedL'], 0)) ?> L) on <?= count($tm['feed']) ?> unit<?= count($tm['feed']) === 1 ? '' : 's' ?> are not on the card file yet; they are checked against the tax records once the card file arrives.<?php endif; ?>
<?php if ($tm['bad'] || $tm['feed']): ?><details style="margin-top:4px"><summary style="cursor:pointer">Show detail</summary>
<?php if ($tm['bad']): ?><table class="report-table bf-table" style="margin:4px 0;width:auto"><thead><tr><th>Unit</th><th>Month</th><th class="num">Card file L</th><th class="num">Tax grid L</th><th class="num">Diff L</th><th>Status</th></tr></thead><tbody>
<?php foreach ($tm['bad'] as $r): ?><tr><td><a href="?<?= h(http_build_query(array_merge($_GET, ['unit' => $r['U']]))) ?>"><?= h($r['U']) ?></a></td><td><?= h(date('M Y', strtotime($r['M']))) ?></td><td class="num"><?= h(number_format((float)$r['DetailLitres'], 0)) ?></td><td class="num"><?= h(number_format((float)$r['TaxLitres'], 0)) ?></td><td class="num"><?= h(number_format((float)$r['DiffLitres'], 0)) ?></td><td><?= h($r['Status'] ?? $r['Flag']) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
<?php if ($tm['feed']): ?><table class="report-table bf-table" style="margin:4px 0;width:auto"><thead><tr><th>Unit</th><th class="num">Purchases</th><th class="num">Litres</th><th>From</th><th>To</th></tr></thead><tbody>
<?php foreach ($tm['feed'] as $r): ?><tr><td><a href="?<?= h(http_build_query(array_merge($_GET, ['unit' => $r['U']]))) ?>"><?= h($r['U']) ?></a></td><td class="num"><?= (int)$r['N'] ?></td><td class="num"><?= h(number_format((float)$r['L'], 0)) ?></td><td><?= h(bf_date($r['D1'], false)) ?></td><td><?= h(bf_date($r['D2'])) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
</details><?php endif; ?></div><?php endif; endif; ?>
<?php endif; ?>

<?php if ($view === 'missed' && $missed !== null): $MR = $missed['rows'];
    $byU = []; $X = [];
    foreach ($MR as $r) { $u = $r['unit'];
        if (!isset($byU[$u])) $byU[$u] = ['unit' => $u, 'co' => $r['co'], 'dr' => $r['dr'], 'sp' => 0, 'sr' => 0, 'pn' => 0, 'pl' => 0, 'pc' => 0, 'rn' => 0, 'rl' => 0, 'rc' => 0];
        if ($r['co'] !== '') { $byU[$u]['co'] = $r['co']; $byU[$u]['dr'] = $r['dr']; }
        if ($r['pn']) $byU[$u]['sp']++; if ($r['rn']) $byU[$u]['sr']++;
        foreach (['pn', 'pl', 'pc', 'rn', 'rl', 'rc'] as $k) $byU[$u][$k] += $r[$k]; }
    uksort($byU, fn($a, $b) => [(int)$a, $a] <=> [(int)$b, $b]);
    foreach ($missed['items'] as $it) { $row = [$it['side'], $it['pp'], $it['d'], $it['loc'], round($it['l'], 2), $it['c'] === null ? null : round($it['c'], 2), $it['t'], $it['n'] ?? '']; $X['U' . $it['unit']][] = $row; $X['S' . $it['unit'] . '|' . $it['pp']][] = $row; }
    foreach ($X as &$xl) usort($xl, fn($a, $b) => [$b[1], $a[2]] <=> [$a[1], $b[2]]); unset($xl);
    $nNo = count(array_filter($MR, fn($r) => !$r['stmt']));
    $cellsOf = function (array $r): string { return '<td class="num c-p">' . ($r['pn'] ? (int)$r['pn'] : '') . '</td><td class="num c-p">' . h(bf_l($r['pl'], true)) . '</td><td class="num c-p">' . h(bf_money($r['pc'], true)) . '</td>'
        . '<td class="num c-r">' . ($r['rn'] ? (int)$r['rn'] : '') . '</td><td class="num c-r">' . h(bf_l($r['rl'], true)) . '</td><td class="num c-r">' . h(bf_money($r['rc'], true)) . '</td>'; };
    $dataOf = fn(array $r): string => ' data-pn="' . (int)$r['pn'] . '" data-pl="' . round($r['pl'], 4) . '" data-pc="' . round($r['pc'], 4) . '" data-rn="' . (int)$r['rn'] . '" data-rl="' . round($r['rl'], 4) . '" data-rc="' . round($r['rc'], 4) . '"'; ?>
<div class="bf-lbar bf-mbar"><select id="bfSide" class="month-select"><option value="">Both: missed on pay and in records</option><option value="p">Missed on pay only</option><option value="r">Missed in records only</option></select><button type="button" class="fs-xb" id="bfXls">Export to Excel</button><label class="dim" style="font-size:12px;display:inline-flex;align-items:center;gap:4px" title="Untick to leave the matched purchases out of the All transactions sheet"><input type="checkbox" id="bfXm" checked> Include matched in export</label><span class="dim" style="font-size:12px">Click a truck or a pay statement to see the missed purchases.</span></div>
<div class="stat-bar" id="bfMissCards">
    <div class="stat"><span class="k">Pay statements checked</span><span class="v"><?= (int)$missed['checked'] ?></span></div>
    <div class="stat"><span class="k">Statements with a miss</span><span class="v flag" id="bfcSt">0</span></div>
    <div class="stat"><span class="k">Trucks</span><span class="v" id="bfcTr">0</span></div>
    <div class="stat c-p"><span class="k">Missed on pay</span><span class="v" id="bfcP">0</span></div>
    <div class="stat c-p"><span class="k">Missed on pay, Broker cost</span><span class="v" id="bfcPC">$0.00</span></div>
    <div class="stat c-r"><span class="k">Missed in fuel records</span><span class="v" id="bfcR">0</span></div>
    <div class="stat c-r"><span class="k">Missed in records, pay-sheet cost</span><span class="v" id="bfcRC">$0.00</span></div>
    <div class="stat"><span class="k">Missed DEF (in the totals)</span><span class="v" id="bfcD"><?= $incDef ? '0' : 'Excluded' ?></span></div>
</div>
<?php if (!$MR): ?><p class="empty">Nothing missed either way for these pay periods.</p><?php else: ?>
<div class="bf-split bf-msplit"><div class="bf-tile">
<div class="bf-sh bf-xh">By truck<span class="bf-xp" data-t="bfMissUnit"><button type="button" class="fs-xb" data-a="open">Expand</button></span></div>
<div class="table-scroll"><table class="report-table bf-table bf-miss" id="bfMissUnit"><thead><tr>
    <th>Unit</th><th>Company</th><th>Driver</th><th class="num" title="Pay statements with a miss">Statements</th>
    <th class="num g-rec c-p">Missed on pay</th><th class="num g-rec c-p">Litres</th><th class="num g-rec c-p">Broker cost</th>
    <th class="num g-sheet c-r">Missed in records</th><th class="num g-sheet c-r">Litres</th><th class="num g-sheet c-r">Cost</th><th data-nosort></th></tr><tr class="bf-total bp-total"><td>Total</td><td></td><td></td><td class="num" data-tot="st"></td><td class="num c-p" data-tot="pn"></td><td class="num c-p" data-tot="pl"></td><td class="num c-p" data-tot="pc"></td><td class="num c-r" data-tot="rn"></td><td class="num c-r" data-tot="rl"></td><td class="num c-r" data-tot="rc"></td><td></td></tr></thead><tbody>
<?php foreach ($byU as $r): ?>
    <tr class="bf-x" data-key="U<?= h($r['unit']) ?>" data-sp="<?= (int)$r['sp'] ?>" data-sr="<?= (int)$r['sr'] ?>" data-st="<?= count(array_filter($MR, fn($m) => $m['unit'] === $r['unit'])) ?>"<?= $dataOf($r) ?>>
        <td><span class="bf-caret">&#9656;</span> <b><?= h($r['unit']) ?></b></td><td><?= h($r['co']) ?></td><td><?= h($r['dr']) ?></td><td class="num bf-stc"></td><?= $cellsOf($r) ?>
        <td><a class="bf-link" href="<?= h($self) ?>?<?= h(http_build_query(array_filter(['period' => $period, 'y' => $fy ?: '', 'm' => $fm ?: '', 'unit' => $r['unit']]))) ?>" title="Open this unit's pay sheet beside its fuel records">Unit page &rsaquo;</a></td></tr>
<?php endforeach; ?>
    
</tbody></table></div>
</div><div class="bf-tile">
<div class="bf-sh bf-xh">By pay statement<span class="bf-xp" data-t="bfMissStmt"><button type="button" class="fs-xb" data-a="open">Expand</button></span></div>
<div class="table-scroll"><table class="report-table bf-table bf-miss" id="bfMissStmt"><thead><tr>
    <th>Pay period ending</th><th>Unit</th><th>Company</th><th>Driver</th>
    <th class="num g-rec c-p" title="Purchases in the fuel records that are not on the pay sheet">Missed on pay</th><th class="num g-rec c-p">Litres</th><th class="num g-rec c-p">Broker cost</th>
    <th class="num g-sheet c-r" title="Purchases on the pay sheet with no fuel record">Missed in records</th><th class="num g-sheet c-r">Litres</th><th class="num g-sheet c-r" title="Pay sheet litres at the Broker rate on the date">Cost</th><th data-nosort></th></tr><tr class="bf-total bp-total"><td>Total</td><td></td><td></td><td></td><td class="num c-p" data-tot="pn"></td><td class="num c-p" data-tot="pl"></td><td class="num c-p" data-tot="pc"></td><td class="num c-r" data-tot="rn"></td><td class="num c-r" data-tot="rl"></td><td class="num c-r" data-tot="rc"></td><td></td></tr></thead><tbody>
<?php foreach ($MR as $r): ?>
    <tr class="bf-x" data-key="S<?= h($r['unit']) ?>|<?= h($r['pp']) ?>"<?= $dataOf($r) ?>><td data-v="<?= h($r['pp']) ?>"><span class="bf-caret">&#9656;</span> <?= h(bf_date($r['pp'])) ?></td><td><b><?= h($r['unit']) ?></b></td>
        <td><?= $r['stmt'] ? h($r['co']) : '<span class="dim">(no statement)</span>' ?></td><td><?= h($r['dr']) ?></td><?= $cellsOf($r) ?>
        <td><?php if ($r['stmt']): ?><a class="bf-link" href="<?= h($self) ?>?period=<?= h($r['pp']) ?>&amp;unit=<?= urlencode($r['unit']) ?>">Unit page &rsaquo;</a><?php endif; ?></td></tr>
<?php endforeach; ?>
    
</tbody></table></div>
</div></div>
<style>
.bf-miss thead th:not([data-nosort]) { cursor: pointer; user-select: none; } .bf-miss th.s-asc::after { content: ' \25B2'; font-size: 9px; } .bf-miss th.s-desc::after { content: ' \25BC'; font-size: 9px; }
.bf-miss tr.bf-x { cursor: pointer; } .bf-miss tr.bf-x:hover td { background: rgba(42, 111, 176, .07); }
.bf-caret { display: inline-block; width: 10px; color: var(--ink-soft); transition: transform .1s; } tr.bf-open .bf-caret { transform: rotate(90deg); }
.bf-miss tr.bf-xd > td { padding: 4px 8px 8px 34px; background: var(--paper); }
.bf-xd table { border-collapse: collapse; font-size: 13px; } .bf-xd th, .bf-xd td { padding: 2px 14px 2px 0; text-align: left; white-space: nowrap; border: 0; background: none; cursor: default; }
.bf-xd th { font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--ink-soft); } .bf-xd td.num, .bf-xd th.num { text-align: right; font-family: var(--font-mono); }
.bf-xd .t-p { color: #2d6a4f; font-weight: 600; } .bf-xd .t-r { color: #2a6fb0; font-weight: 600; }
.bf-side-p .c-r, .bf-side-r .c-p { display: none; }
</style>
<script src="<?= BASE_URL ?>/assets/vendor/xlsx.full.min.js"></script>
<script>
(function () {
  "use strict";
  var XA = <?= json_encode($missed['all'] ?? []) ?>, X = <?= json_encode($X) ?>, side = "", sel = document.getElementById("bfSide");
  function money(v) { return (v < 0 ? "-" : "") + "$" + Math.abs(v).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ","); }
  function num(v, d) { return v.toFixed(d).replace(/\B(?=(\d{3})+(?!\d))/g, ","); }
  function esc(v) { var d = document.createElement("div"); d.textContent = v == null ? "" : v; return d.innerHTML; }
  function f(r, k) { return parseFloat(r.getAttribute("data-" + k)) || 0; }
  function has(r) { return side === "p" ? f(r, "pn") > 0 : side === "r" ? f(r, "rn") > 0 : (f(r, "pn") + f(r, "rn")) > 0; }
  function closeAll(t) { Array.prototype.forEach.call(t.querySelectorAll("tr.bf-xd"), function (r) { r.parentNode.removeChild(r); }); Array.prototype.forEach.call(t.querySelectorAll("tr.bf-open"), function (r) { r.classList.remove("bf-open"); }); }
  var HD = ["Missing", "Pay period", "Date", "Location", "Litres", "Cost", "Cost / L"];
  function detail(r, col, dir) {
    var old = r.nextElementSibling && r.nextElementSibling.classList.contains("bf-xd") ? r.nextElementSibling : null;
    if (col === undefined) { col = old ? old._c : -1; dir = old ? old._d : 1; }
    var rows = (X[r.getAttribute("data-key")] || []).filter(function (i) { return !side || i[0] === side; }).slice();
    if (col >= 0) rows.sort(function (a, b) { var x = a[col], y = b[col], c;
      if (x == null || y == null) return x == y ? 0 : (x == null ? 1 : -1);
      c = (typeof x === "number") ? x - y : String(x).localeCompare(String(y)); return c * dir; });
    var tr = document.createElement("tr"); tr.className = "bf-xd"; tr._c = col; tr._d = dir; var td = document.createElement("td"); td.colSpan = r.children.length;
    td.innerHTML = "<table><thead><tr>" + HD.map(function (h, k) { return "<th data-c='" + k + "'" + (k > 3 ? " class='num'" : "") + " style='cursor:pointer;user-select:none' title='Click to sort'>" + h + (k === col ? (dir === 1 ? " \u25B2" : " \u25BC") : "") + "</th>"; }).join("") + "</tr></thead><tbody>" + rows.map(function (i) {
      return "<tr><td class='" + (i[0] === "p" ? "t-p" : "t-r") + "'>" + (i[0] === "p" ? "Not on the pay sheet" : (i[7] || "No fuel record")) + (i[6] === "DEF" ? " (DEF)" : "") + "</td><td>" + esc(i[1]) + "</td><td>" + esc(i[2]) + "</td><td>" + esc(i[3]) + "</td><td class='num'>" + num(i[4], 2) + "</td><td class='num'>" + (i[5] == null ? "" : money(i[5])) + "</td><td class='num'>" + (i[5] == null || !i[4] ? "" : "$" + (i[5] / i[4]).toFixed(4)) + "</td></tr>"; }).join("") + "</tbody></table>";
    tr.appendChild(td); if (old) old.parentNode.removeChild(old); r.parentNode.insertBefore(tr, r.nextElementSibling);
  }
  function apply() {
    side = sel.value; var sum = { pn: 0, pl: 0, pc: 0, rn: 0, rl: 0, rc: 0 }, stm = 0, trk = 0, dn = 0, dl = 0;
    document.getElementById("bfMissCards").className = "stat-bar bf-side-" + (side || "b");
    Array.prototype.forEach.call(document.querySelectorAll(".bf-miss"), function (t) {
      closeAll(t); t.className = t.className.replace(/ ?bf-side-\w/g, "") + (side ? " bf-side-" + side : "");
      var tot = { pn: 0, pl: 0, pc: 0, rn: 0, rl: 0, rc: 0, st: 0 }, n = 0;
      Array.prototype.forEach.call(t.tBodies[0].querySelectorAll("tr.bf-x"), function (r) {
        var show = has(r); r.hidden = !show; if (!show) return; n++;
        for (var k in sum) tot[k] += f(r, k);
        var st = side === "p" ? f(r, "sp") : side === "r" ? f(r, "sr") : f(r, "st"); tot.st += st; var c = r.querySelector(".bf-stc"); if (c) c.textContent = st;
      });
      Array.prototype.forEach.call(t.querySelectorAll("[data-tot]"), function (c) { var k = c.getAttribute("data-tot"); c.textContent = (k === "pc" || k === "rc") ? money(tot[k]) : k === "pl" || k === "rl" ? num(tot[k], 1) : tot[k]; });
      if (t.id === "bfMissStmt") { dn = 0; dl = 0; Array.prototype.forEach.call(t.tBodies[0].querySelectorAll("tr.bf-x"), function (r) { if (r.hidden) return; (X[r.getAttribute("data-key")] || []).forEach(function (i) { if (i[6] === "DEF" && (!side || i[0] === side)) { dn++; dl += i[4]; } }); }); }
      if (t.id === "bfMissStmt") { stm = n; for (var k in sum) sum[k] = tot[k]; } else trk = n;
    });
    var dd = document.getElementById("bfcD"); if (dd && dd.textContent !== "Excluded") dd.textContent = dn + " · " + num(dl, 1) + " L";
    document.getElementById("bfcSt").textContent = stm; document.getElementById("bfcTr").textContent = trk;
    document.getElementById("bfcP").textContent = sum.pn + " · " + num(sum.pl, 1) + " L"; document.getElementById("bfcPC").textContent = money(sum.pc);
    document.getElementById("bfcR").textContent = sum.rn + " · " + num(sum.rl, 1) + " L"; document.getElementById("bfcRC").textContent = money(sum.rc);
  }
  Array.prototype.forEach.call(document.querySelectorAll(".bf-miss"), function (t) {
    t.tBodies[0].addEventListener("click", function (e) {
      var hh = e.target.closest(".bf-xd th");
      if (hh) { var xr = hh.closest("tr.bf-xd"), k = parseInt(hh.getAttribute("data-c"), 10); detail(xr.previousElementSibling, k, xr._c === k ? -xr._d : (k > 3 ? -1 : 1)); return; }
      if (e.target.closest("a")) return; var r = e.target.closest("tr.bf-x"); if (!r) return;
      if (r.classList.contains("bf-open")) { r.classList.remove("bf-open"); if (r.nextElementSibling && r.nextElementSibling.classList.contains("bf-xd")) r.parentNode.removeChild(r.nextElementSibling); }
      else { r.classList.add("bf-open"); detail(r); }
    });
    Array.prototype.forEach.call(document.querySelectorAll(".bf-miss thead tr:first-child"), function (tr) { var h = tr.offsetHeight; if (h) tr.parentNode.parentNode.style.setProperty("--bf-th", h + "px"); });
    if (!window.__bfXp) { window.__bfXp = true;   // + All / - All: open or close every row in that tile
      document.addEventListener("click", function (e) { var b = e.target.closest ? e.target.closest(".bf-xp button") : null; if (!b) return;
        var tb = document.getElementById(b.parentNode.getAttribute("data-t")); if (!tb) return; closeAll(tb);
        var opening = b.getAttribute("data-a") === "open"; b.setAttribute("data-a", opening ? "close" : "open"); b.textContent = opening ? "Collapse" : "Expand";
        if (opening) Array.prototype.forEach.call(tb.tBodies[0].querySelectorAll("tr.bf-x"), function (r) { if (!r.hidden) { r.classList.add("bf-open"); detail(r); } }); });
    }
    var sc = -1, sd = 1;   // click a heading to sort; open rows close first
    function val(td) { if (!td) return null; var v = td.hasAttribute("data-v") ? td.getAttribute("data-v") : td.textContent.replace(/\u25B8/g, "").trim(); if (v === "") return null;
      if (/^-?\$?[\d,]*\.?\d+$/.test(v)) { var n = parseFloat(v.replace(/[$,]/g, "")); if (!isNaN(n)) return n; } return v.toLowerCase(); }
    t.tHead.addEventListener("click", function (e) {
      var th = e.target.closest("th"); if (!th || th.hasAttribute("data-nosort")) return; var idx = Array.prototype.indexOf.call(th.parentNode.children, th);
      sd = (sc === idx) ? -sd : (th.classList.contains('num') ? -1 : 1); sc = idx; closeAll(t);
      Array.prototype.forEach.call(th.parentNode.children, function (x) { x.classList.remove("s-asc", "s-desc"); }); th.classList.add(sd === 1 ? "s-asc" : "s-desc");
      var tb = t.tBodies[0], all = Array.prototype.slice.call(tb.children), tail = all.filter(function (r) { return r.classList.contains("bp-total"); });
      var keyed = all.filter(function (r) { return tail.indexOf(r) < 0; }).map(function (r, i) { return { r: r, i: i, v: val(r.children[idx]) }; });
      keyed.sort(function (a, b) { if (a.v === null || b.v === null) return a.v === b.v ? a.i - b.i : (a.v === null ? 1 : -1);
        var c = (typeof a.v === "number" && typeof b.v === "number") ? a.v - b.v : String(a.v).localeCompare(String(b.v), undefined, { numeric: true }); return c ? c * sd : a.i - b.i; });
      keyed.forEach(function (k) { tb.appendChild(k.r); }); tail.forEach(function (r) { tb.appendChild(r); });
    });
  });
  var xb = document.getElementById("bfXls");
  xb.addEventListener("click", function () {
    if (!window.XLSX) { alert("The Excel library did not load (the local copy at assets/vendor/xlsx.full.min.js is missing)."); return; }
    var wb = XLSX.utils.book_new(), lab = side === "p" ? "on pay only" : side === "r" ? "in records only" : "both";
    function sheet(id, name) {
      var t = document.getElementById(id), aoa = [], hs = [];
      Array.prototype.forEach.call(t.tHead.rows[0].cells, function (th, i) { hs.push(i); });
      var vis = hs.filter(function (i) { var th = t.tHead.rows[0].cells[i]; return th.hasAttribute("data-nosort") ? false : getComputedStyle(th).display !== "none"; });
      aoa.push(vis.map(function (i) { var th = t.tHead.rows[0].cells[i]; var g = th.className.indexOf("c-p") >= 0 ? "Missed on pay - " : th.className.indexOf("c-r") >= 0 ? "Missed in records - " : ""; var tx = th.textContent.trim(); return g ? g + (/^Missed in/.test(tx) || /^Missed on/.test(tx) ? "Count" : tx) : tx; }));
      var tr = t.tHead.rows[1]; if (tr) aoa.push(vis.map(function (i) { var v = tr.cells[i].textContent.trim(), n = parseFloat(v.replace(/[$,]/g, "")); return v !== "" && !isNaN(n) && /^-?\$?[\d,]*\.?\d+$/.test(v) ? n : v; }));
      Array.prototype.forEach.call(t.tBodies[0].rows, function (r) {
        if (r.hidden || r.classList.contains("bf-xd")) return;
        aoa.push(vis.map(function (i) { var td = r.cells[i], v = td.hasAttribute("data-v") ? td.getAttribute("data-v") : td.textContent.replace(/\u25B8/g, "").trim();
          if (/^-?\$?[\d,]*\.?\d+$/.test(v) && !(i === 0 && id === "bfMissUnit")) { var n = parseFloat(v.replace(/[$,]/g, "")); if (!isNaN(n)) return n; } return v; }));
      });
      for (var c = aoa[0].length - 1; c >= 1; c--) {   // add a cost / litre column after each cost column
        if (!/ - (Broker cost|Cost)$/.test(aoa[0][c])) continue;
        aoa.forEach(function (row, ri) { var l = row[c - 1], m = row[c];
          row.splice(c + 1, 0, ri === 0 ? aoa[0][c].replace(/(Broker cost|Cost)$/, "$1 / L") : (typeof l === "number" && typeof m === "number" && l ? Math.round(m / l * 10000) / 10000 : "")); });
      }
      XLSX.utils.book_append_sheet(wb, XLSX.utils.aoa_to_sheet(aoa), name);
    }
    sheet("bfMissUnit", "By truck"); sheet("bfMissStmt", "By pay statement");
    var det = [["Unit", "Pay period", "Missing", "Product", "Date", "Location", "Litres", "Cost", "Cost / L"]];
    Object.keys(X).filter(function (k) { return k.charAt(0) === "S"; }).forEach(function (k) {
      var u = k.slice(1).split("|")[0]; X[k].forEach(function (i) { if (side && i[0] !== side) return;
        det.push([u, i[1], i[0] === "p" ? "Not on the pay sheet" : (i[7] || "No fuel record"), i[6] || "Diesel", i[2], i[3], i[4], i[5], i[5] != null && i[4] ? Math.round(i[5] / i[4] * 10000) / 10000 : ""]); }); });
    XLSX.utils.book_append_sheet(wb, XLSX.utils.aoa_to_sheet(det), "Missed purchases");
    var all = [["Unit", "Pay period", "Source", "Product", "Date", "Location", "Litres", "Broker cost", "Status"]].concat(XA.filter(function (r) { var m = document.getElementById("bfXm"); return !m || m.checked || r[8] !== "Matched"; }));
    XLSX.utils.book_append_sheet(wb, XLSX.utils.aoa_to_sheet(all), "All transactions");
    XLSX.writeFile(wb, "broker-fuel-missed-" + lab.replace(/ /g, "-") + "-" + new Date().toISOString().slice(0, 10) + ".xlsx");
  });
  sel.addEventListener("change", apply); apply();
})();
</script>
<?php endif; ?>
<?php elseif ($detail): $sheet = $detail['sheet']; $rec = $detail['rec']; ?>
<style>.bf-moved { display: none !important; }</style>
<script>
(function () {   // the "Deducted on the pay" lines move up to their own tile on the page above; they are hidden here
  function rowsOf() { var tb = document.querySelector(".fa-table tbody"); if (!tb) return null; var all = Array.prototype.slice.call(tb.rows), hd = -1;
    all.forEach(function (r, i) { if (hd < 0 && /^Deducted on the pay/i.test(r.textContent.trim())) hd = i; }); if (hd < 0) return null; return { hd: all[hd], rows: all.slice(hd + 1) }; }
  function send() { var o = rowsOf(), out = []; if (!o) { try { parent.postMessage({ bfDed: [] }, location.origin); } catch (e) {} return; }
    o.hd.classList.add("bf-moved");
    o.rows.forEach(function (r) { r.classList.add("bf-moved"); if (r.hidden || r.style.display === "none") return;
      var t = Array.prototype.map.call(r.cells, function (c) { return c.textContent.replace(/\s+/g, " ").trim(); }).filter(function (x) { return x !== "" && x !== "Deducted"; });
      if (t.length >= 2) out.push([t[0], t.slice(1, -1).join(" "), t[t.length - 1]]); });
    try { parent.postMessage({ bfDed: out }, location.origin); } catch (e) {} }
  document.addEventListener("DOMContentLoaded", function () { send(); setTimeout(send, 400); });
  document.addEventListener("change", function () { setTimeout(send, 50); });
})();
</script>
<script>try { parent.postMessage({ bfUnit: <?= json_encode(trim((string)$detail['Unit'])) ?> }, location.origin); } catch (e) {}</script>
<?php ob_start(); if ($period !== '' && !$rangeMode): $unitUrl = function (string $pe, string $u) use ($self, $termF, $coF, $drF) { return $self . '?embed=1&period=' . urlencode($pe) . '&unit=' . urlencode($u) . ($termF !== '' ? '&tm=' . urlencode($termF) : '') . ($coF !== '' ? '&co=' . urlencode($coF) : '') . ($drF !== '' ? '&dr=' . urlencode($drF) : ''); }; ?>
<div class="bf-navs">
    <div class="bf-nav"><small title="Same unit, previous / next pay period">Period</small><?php foreach (['prev' => ['&lsaquo;', 'Previous pay period'], 'next' => ['&rsaquo;', 'Next pay period']] as $k => $lbl): $t = $uNav[$k]; ?>
        <?php if ($t): ?><a href="<?= h($unitUrl($t, (string)$detail['Unit'])) ?>" title="<?= h($lbl[1] . ': ' . bf_date($t)) ?>"><?= $lbl[0] ?></a><?php else: ?><span title="<?= h($lbl[1]) ?>: none"><?= $lbl[0] ?></span><?php endif; ?>
    <?php endforeach; ?></div>
    <?php if ($dNav['n'] > 1): ?><div class="bf-nav"><small title="Other units paid in this pay period"><?= (int)$dNav['pos'] ?> of <?= (int)$dNav['n'] ?> units</small><?php foreach (['prev' => ['&lsaquo;', 'Previous unit'], 'next' => ['&rsaquo;', 'Next unit']] as $k => $lbl): $t = $dNav[$k]; ?>
        <?php if ($t): ?><a href="<?= h($unitUrl($period, (string)$t['Unit'])) ?>" title="<?= h($lbl[1] . ': Unit ' . $t['Unit'] . ', ' . $t['DriverName']) ?>"><?= $lbl[0] ?></a><?php else: ?><span title="<?= h($lbl[1]) ?>: none"><?= $lbl[0] ?></span><?php endif; ?>
    <?php endforeach; ?></div><?php endif; ?>
</div>
<?php endif; ?><?php $bfNav = ob_get_clean(); ?>
<script>document.addEventListener('DOMContentLoaded', function () { var h = document.querySelector('.bf-hrow'); if (h) document.documentElement.style.setProperty('--bfh', h.offsetHeight + 'px'); });</script>
<div class="bf-hrow"><div class="bf-hl"><span class="bf-h" title="<?= h(($rangeMode ? 'Dates' : 'Pay period') . ': ' . bf_date($rangeA, false) . ' - ' . bf_date($rangeB)) ?>"><b style="color:var(--ink)"><?= h(trim((string)$detail['Unit'])) ?> &middot; <?= h($detail['DriverName']) ?></b> <span style="font-weight:400">&mdash; fuel and DEF, pay sheet beside fuel records</span></span><?php $nDaily = count(array_filter($detail['rec'], fn($x) => isset($x['OnCard']) && (int)$x['OnCard'] === 0));
    $txBad = array_values(array_filter($detail['tax'] ?? [], fn($tx) => !in_array(trim((string)($tx['Flag'] ?? '')), ['', '0', 'OK', 'No'], true))); $txN = count($detail['tax'] ?? []);
    $nOff = (int)($detail['dayoff'] ?? 0);
    if ($nDaily || $txN || $nOff): ?><span class="bf-note" style="margin:0 0 0 14px;max-width:none">
<?php if ($txN && !$txBad): ?>Card file matches the fuel tax grid (<?= $txN ?> month<?= $txN === 1 ? '' : 's' ?>).<?php elseif ($txBad): ?><span style="color:var(--fail);font-weight:600">Card file differs from the fuel tax grid:</span> <?php foreach ($txBad as $tx): ?><?= h(date('M Y', strtotime($tx['M']))) ?> <?= h(number_format((float)$tx['DetailLitres'], 0)) ?> L vs <?= h(number_format((float)$tx['TaxLitres'], 0)) ?> L<?= trim((string)($tx['Status'] ?? '')) !== '' ? ' (' . h($tx['Status']) . ')' : '' ?>; <?php endforeach; ?><?= $txN - count($txBad) ?> other month<?= $txN - count($txBad) === 1 ? '' : 's' ?> match.<?php endif; ?>
<?php if ($nOff): ?> <?= $txN ? '&middot; ' : '' ?><?= $nOff ?> purchase<?= $nOff === 1 ? '' : 's' ?> paired with a card record a day or two off in date (same litres).<?php endif; ?>
<?php if ($nDaily): ?> <?= $txN ? '&middot; ' : '' ?><?= (int)$nDaily ?> purchase<?= $nDaily === 1 ? '' : 's' ?> from the daily feeds, not on the card file yet; they are checked against the tax records when it arrives.<?php endif; ?></span><?php endif; ?></div><?= $bfNav ?></div>

<?php if (!$sheet && !$rec): ?><p class="dim">No fuel on the pay sheet or in the fuel records for these dates.</p><?php else: bp_fuel_aligned($sheet, $rec, $rangeMode, true, $detail['items'] ?: [], true, trim((string)$detail['Unit']), bp_fuel_merge_ready($pdo), true); endif; ?>
<?php if (!empty($detail['noted'])): ?>
<div class="bf-h">Marked note only (not counted)</div>
<p class="dim" style="margin:2px 0 4px;font-size:12px">These pay-sheet lines carried no deduction, so they are left out of the totals and the checks above.</p>
<div class="table-scroll"><table class="report-table bf-table"><thead><tr><th>Date</th><th>Type</th><th class="num">Litres</th><th>Pay period</th><th>Note</th><th>Marked by</th><th></th></tr></thead><tbody>
<?php foreach ($detail['noted'] as $nr): ?><tr><td><?= h(bf_date($nr['D'], false)) ?></td><td><?= h($nr['FuelType']) ?></td><td class="num"><?= h(bf_l($nr['Litres'])) ?></td><td><?= h(bf_date($nr['PP'], false)) ?></td><td style="white-space:normal"><?= h((string)$nr['Note']) ?></td><td><?= h((string)$nr['CreatedBy']) ?> <?= h(bf_date($nr['At'], false)) ?></td><td><button type="button" class="fa-unnote" data-fuel="<?= (int)$nr['FuelID'] ?>" style="font-size:11px;padding:1px 8px;cursor:pointer">Undo</button></td></tr><?php endforeach; ?>
</tbody></table></div>
<script>
document.addEventListener("click", function (e) {
  var b = e.target.closest ? e.target.closest(".fa-unnote") : null; if (!b) return;
  if (!window.confirm("Count this line again?")) return;
  b.disabled = true;
  fetch("match-save.php", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: "action=unnote&fuel_id=" + encodeURIComponent(b.getAttribute("data-fuel")) })
    .then(function (r) { return r.json(); }).then(function (j) { if (j && j.success) location.reload(); else { window.alert((j && j.error) || "Not saved"); b.disabled = false; } }).catch(function () { window.alert("Could not reach the server"); b.disabled = false; });
});
</script>
<?php endif; ?>

<?php elseif ($rows): $bfPick = ($unitF !== '' && in_array($unitF, array_map(fn($x) => trim((string)$x['Unit']), $rows), true)) ? $unitF : (count($rows) === 1 ? trim((string)$rows[0]['Unit']) : '');   // one unit left after a filter: open it
    $bfFrameSrc = $bfPick !== '' ? $self . '?' . http_build_query(['unit' => $bfPick] + array_diff_key($_GET, ['view' => 1, 'embed' => 1]) + ['embed' => 1]) : '';
    $T = ['SheetL' => 0, 'RecL' => 0, 'DiffL' => 0, 'FuelDed' => 0, 'BrokerCost' => 0, 'DiffD' => 0, 'SheetDefL' => 0, 'DefDed' => 0];
    foreach ($rows as $r) foreach ($T as $k => $_) $T[$k] += (float)$r[$k];
    $flagged = count(array_filter($rows, fn($r) => !in_array($r['Status'], ['OK', 'No fuel', 'Records pending'], true))); ?>
<div class="stat-bar" id="bfPills">
    <div class="stat"><span class="k">Units</span><span data-k="n" class="v"><?= count($rows) ?></span></div>
    <div class="stat"><span class="k">Litres, pay sheet</span><span data-k="sl" class="v"><?= h(bf_l($T['SheetL'])) ?></span></div>
    <div class="stat"><span class="k">Litres, fuel records</span><span data-k="rl" class="v"><?= h(bf_l($T['RecL'])) ?></span></div>
    <div class="stat"><span class="k">Litres difference</span><span data-k="dl" class="v<?= abs($T['DiffL']) > $tolL ? ' flag' : '' ?>"><?= h(bf_l($T['DiffL'])) ?></span></div>
    <div class="stat"><span class="k">Fuel deducted</span><span data-k="fd" class="v"><?= h(bf_money($T['FuelDed'])) ?></span></div>
    <div class="stat"><span class="k">Broker-rate cost</span><span data-k="bc" class="v"><?= h(bf_money($T['BrokerCost'])) ?></span></div>
    <div class="stat"><span class="k">Dollar difference</span><span data-k="dd" class="v<?= abs($T['DiffD']) > $tolD ? ' flag' : '' ?>"><?= h(bf_money($T['DiffD'])) ?></span></div>
    <div class="stat"><span class="k">Units to look at</span><span data-k="look" class="v<?= $flagged ? ' flag' : '' ?>"><?= $flagged ?></span></div>
</div>
<?php
    $lnk = function (array $set) use ($self) { $q = $_GET; unset($q['embed'], $q['view'], $q['unit'], $q['from'], $q['to']);   foreach ($set as $k => $v) { if ($v === '') unset($q[$k]); else { $q[$k] = $v; unset($q[$k === 'tm' ? 'co' : 'tm']); } }   /* one tile filter at a time: a terminal and a company often match no unit together */ return $self . '?' . http_build_query($q); };
    $grp = function (string $key) use ($rowsAll, $tolL, $tolD) { $g = [];
        foreach ($rowsAll as $r) { $k = trim((string)$r[$key]); if ($k === '') $k = '(none)';
            if (!isset($g[$k])) $g[$k] = ['n' => 0, 'sl' => 0.0, 'rl' => 0.0, 'dl' => 0.0, 'dd' => 0.0, 'look' => 0];
            $g[$k]['n']++; $g[$k]['sl'] += (float)$r['SheetL']; $g[$k]['rl'] += (float)$r['RecL']; $g[$k]['dl'] += (float)$r['DiffL']; $g[$k]['dd'] += (float)$r['DiffD'];
            if (!in_array($r['Status'], ['OK', 'No fuel', 'Records pending'], true)) $g[$k]['look']++; }
        uksort($g, fn($a, $b) => strnatcasecmp($a, $b)); return $g; };
    $sumTable = function (string $title, string $all, string $param, string $cur, array $g) use ($lnk, $T, $flagged, $rowsAll) {
        $o = '<div class="bf-sh">' . h($title) . '</div><table class="report-table bf-table bf-sumt"><thead><tr><th>' . h($title === 'By terminal' ? 'Terminal' : 'Company') . '</th><th class="num">Units</th><th class="num" title="Pay sheet litres less fuel record litres">L Diff</th><th class="num" title="Fuel deducted less the Broker-rate cost">$ Diff</th><th class="num" title="Units to look at">Look</th></tr></thead><tbody>';
        $o .= '<tr class="bf-allrow' . ($cur === '' ? ' bf-sel' : '') . '" data-href="' . h($lnk([$param => ''])) . '"><td><b>' . h($all) . '</b></td><td class="num">' . count($rowsAll) . '</td><td class="num">' . h(bf_l($T['DiffL'], true)) . '</td><td class="num">' . h(bf_money($T['DiffD'], true)) . '</td><td class="num' . ($flagged ? ' bad' : '') . '">' . (int)$flagged . '</td></tr>';
        foreach ($g as $k => $x) $o .= '<tr' . ($k === $cur ? ' class="bf-sel"' : '') . ' data-href="' . h($lnk([$param => $k === '(none)' ? '' : $k])) . '"><td title="' . h($k) . '">' . h($k) . '</td><td class="num">' . $x['n'] . '</td><td class="num">' . h(bf_l($x['dl'], true)) . '</td><td class="num">' . h(bf_money($x['dd'], true)) . '</td><td class="num' . ($x['look'] ? ' bad' : '') . '">' . ($x['look'] ?: '') . '</td></tr>';
        return $o . '</tbody></table>'; };
?>
<div class="bf-split"><div class="bf-top"><div class="bf-tile bf-sum">
<?= $sumTable('By terminal', 'All terminals', 'tm', $termF, $grp('Term')) ?>
<?= $sumTable('By company', 'All companies', 'co', $coF, $grp('CompanyName')) ?>
<?php if ($termF !== '' || $coF !== '' || $drF !== ''): ?><div class="dim" style="font-size:12px;margin-top:4px">Showing <?= count($rows) ?> of <?= count($rowsAll) ?> units. Click All to clear.</div><?php endif; ?>
</div><div class="bf-tile bf-list" id="bfListTile">
<div class="bf-sh bf-lbar">Units <select id="bfShow" class="month-select"><option value="">All units</option><option value="attn">Units to look at</option><option value="OK">OK</option><option value="miss">Missed (pay or fuel records)</option><option value="missPay">Missed on pay (in fuel records, not on pay sheet)</option><option value="missRec">Missed in fuel records (on pay sheet, no fuel records)</option></select><span class="dim" id="bfCount" style="font-size:12px"></span><?php if ($period !== ''): ?><a class="bf-first" href="<?= h($self) ?>?period=<?= urlencode($period) ?>&amp;unit=<?= urlencode(trim((string)$rows[0]['Unit'])) ?>" title="Open the first unit, then step through the units with the arrows">Open first unit &rsaquo;</a><?php endif; ?></div>
<div class="table-scroll">
<table class="report-table bf-table" id="bfTable"><thead><tr>
    <th>Unit</th><th>Company</th><th>Driver</th>
    <th class="num g-sheet" title="Diesel litres listed on the pay sheet">Pay Sheet L</th><th class="num g-rec" title="Litres in the fuel purchase records, same dates">Records L</th><th class="num g-rec">L Diff</th><th class="num" title="Purchases on the pay sheet / in the fuel records">Purch.</th>
    <th class="num g-sheet" title="Fuel deducted on the pay (before HST)">Deducted</th><th class="num g-rec" title="The records' litres at the Broker Yard / Cardlock rate">Broker Cost</th><th class="num g-usd">$ Diff</th>
    <th class="num g-sheet" title="Deducted divided by the pay sheet litres">Ded. $/L</th><th class="num g-rec" title="Broker cost divided by the record litres">Broker $/L</th>
    <th class="num" title="DEF litres on the pay sheet">DEF L</th><th class="num" title="DEF deducted on the pay">DEF Ded.</th><th>Check</th></tr></thead><tbody>
<?php foreach ($rows as $r): $cls = $r['Status']; ?>
    <tr data-sl="<?= round((float)$r['SheetL'], 4) ?>" data-rl="<?= round((float)$r['RecL'], 4) ?>" data-dl="<?= round((float)$r['DiffL'], 4) ?>" data-fd="<?= round((float)$r['FuelDed'], 4) ?>" data-bc="<?= round((float)$r['BrokerCost'], 4) ?>" data-dd="<?= round((float)$r['DiffD'], 4) ?>" data-look="<?= in_array($r['Status'], ['OK', 'No fuel', 'Records pending'], true) ? 0 : 1 ?>"<?= count($rows) > 1 && $bfPick !== '' && trim((string)$r['Unit']) === $bfPick ? ' class="bf-sel"' : '' ?> data-st="<?= h($cls === 'OK' || $cls === 'No fuel' || $cls === 'Records pending' ? 'OK' : 'attn') ?>" data-miss="<?= $cls === 'Not on pay sheet' ? 'pay' : ($cls === 'No fuel records' ? 'rec' : '') ?>">
        <td><a class="bf-link" href="<?= h($self) ?>?period=<?= h($period) ?>&y=<?= $fy ?: '' ?>&m=<?= $fm ?: '' ?>&unit=<?= urlencode($r['Unit']) ?>&tl=<?= h($tolL) ?>&td=<?= h($tolD) ?>"><?= h($r['Unit']) ?></a></td><td><?= h($r['CompanyName']) ?></td><td><?= h($r['DriverName']) ?></td>
        <td class="num"><?= h(bf_l($r['SheetL'], true)) ?></td><td class="num"><?= h(bf_l($r['RecL'], true)) ?></td>
        <td class="num <?= abs($r['DiffL']) > $tolL ? 'bad' : '' ?>"><?= h(bf_l($r['DiffL'], true)) ?></td><td class="num"><?= (int)$r['SheetN'] ?> / <?= (int)$r['RecN'] ?></td>
        <td class="num"><?= h(bf_money($r['FuelDed'], true)) ?></td><td class="num"><?= h(bf_money($r['BrokerCost'], true)) ?></td>
        <td class="num <?= abs($r['DiffD']) > $tolD ? 'bad' : '' ?>"><?= h(bf_money($r['DiffD'], true)) ?></td>
        <td class="num"><?= $r['PayRate'] !== null ? h(number_format($r['PayRate'], 4)) : '' ?></td><td class="num"><?= $r['BrokerRate'] !== null ? h(number_format($r['BrokerRate'], 4)) : '' ?></td>
        <td class="num"><?= h(bf_l($r['SheetDefL'], true)) ?></td><td class="num" title="<?= h('DEF records at the Broker Yard rate: ' . bf_money($r['DefCost']) . ' (' . bf_l($r['DefRecL']) . ' L)') ?>"><?= h(bf_money($r['DefDed'], true)) ?></td>
        <td><?= $cls === 'No fuel' ? '<span class="dim">No fuel</span>' : bf_pill($cls) ?></td></tr>
<?php endforeach; ?>
<?php if (count($rows) > 1): ?>
    <tr class="bf-total"><td>Total</td><td></td><td></td><td class="num"><?= h(bf_l($T['SheetL'])) ?></td><td class="num"><?= h(bf_l($T['RecL'])) ?></td><td class="num"><?= h(bf_l($T['DiffL'])) ?></td><td></td>
        <td class="num"><?= h(bf_money($T['FuelDed'])) ?></td><td class="num"><?= h(bf_money($T['BrokerCost'])) ?></td><td class="num"><?= h(bf_money($T['DiffD'])) ?></td><td></td><td></td>
        <td class="num"><?= h(bf_l($T['SheetDefL'], true)) ?></td><td class="num"><?= h(bf_money($T['DefDed'], true)) ?></td><td></td></tr>
<?php endif; ?>
</tbody></table></div>
</div>
<div class="bf-tile bf-ded"><div class="bf-sh">Deducted on the pay</div><div id="bfDedBody">Click a unit.</div></div></div>
<div class="bf-tile bf-frame-tile"><div class="bf-ph" id="bfPh"<?= $bfFrameSrc !== '' ? ' hidden' : '' ?>>Click a unit to see its pay sheet beside its fuel records.</div><iframe id="bfFrame" title="Unit pay sheet and fuel records"<?= $bfFrameSrc !== '' ? ' src="' . h($bfFrameSrc) . '"' : ' hidden' ?>></iframe></div>
</div>
<script>
(function () {   // Expand / Collapse on each tile: the tile fills the page, the others hide
  var split = document.querySelector(".bf-split:not(.bf-msplit)"); if (!split) return;
  var tiles = Array.prototype.slice.call(split.querySelectorAll(".bf-tile")), btns = [];
  tiles.forEach(function (t) {
    var h;
    if (t.classList.contains("bf-frame-tile")) { h = document.createElement("div"); h.className = "bf-sh bf-xh"; h.textContent = "Pay sheet and fuel records"; t.insertBefore(h, t.firstChild); }
    else { h = t.querySelector(".bf-sh"); if (!h) return; Array.prototype.forEach.call(t.querySelectorAll(".bf-sh"), function (x) { x.classList.add(x.classList.contains("bf-lbar") ? "bf-xh2" : "bf-xh"); }); }
    var b = document.createElement("button"); b.type = "button"; b.className = "bf-xbtn"; b.textContent = "Expand"; h.appendChild(b); btns.push(b);
    b.addEventListener("click", function () {
      var on = !t.classList.contains("bf-xl");
      tiles.forEach(function (o) { o.classList.remove("bf-xl"); }); btns.forEach(function (x) { x.textContent = "Expand"; });
      if (on) { t.classList.add("bf-xl"); b.textContent = "Collapse"; }
      split.classList.toggle("bf-focus", on); split.classList.toggle("bf-focus-f", on && t.classList.contains("bf-frame-tile"));
      try { window.dispatchEvent(new Event("resize")); } catch (e) { }
    });
  });
})();
</script>
<script>
(function () {   // the two top tiles are only as tall as the By terminal table: they end where the By company heading starts
  var sum = document.querySelector(".bf-sum"), top = document.querySelector(".bf-top"); if (!sum || !top) return;
  var heads = sum.querySelectorAll(".bf-sh"); if (heads.length < 2) return;
  function fit() { var h = heads[1].getBoundingClientRect().top - sum.getBoundingClientRect().top + sum.scrollTop - 4; top.style.setProperty("--bftop", Math.max(120, Math.round(h + 10)) + "px"); }
  fit(); window.addEventListener("load", fit); window.addEventListener("resize", fit);
})();
</script>
<script>
(function () {
  "use strict";
  var tb = document.querySelector("#bfTable tbody"), rows = Array.prototype.slice.call(tb.children).filter(function (r) { return !r.classList.contains("bf-total"); });
  var sel = document.getElementById("bfShow"), cnt = document.getElementById("bfCount");
  function apply() { var n = 0; rows.forEach(function (r) { var st = r.getAttribute("data-st"), ms = r.getAttribute("data-miss"), v = sel.value, h = false;
      if (v === "attn") h = st !== "attn"; else if (v === "OK") h = st !== "OK"; else if (v === "miss") h = ms === ""; else if (v === "missPay") h = ms !== "pay"; else if (v === "missRec") h = ms !== "rec";
      r.hidden = h; if (!h) n++; }); cnt.textContent = n + " of " + rows.length + " units"; }
  sel.addEventListener("change", apply); apply();
})();
</script>
<?php elseif ($err === ''): ?><p class="empty"><?= $rowsAll ? 'No units match these filters. <a href="' . h($self) . '">Clear filters</a>' : 'No broker pay has been imported yet.' ?></p><?php endif; ?>

<script>
(function () {
  "use strict";
  var f = document.getElementById("bfForm");
  if (f) { var t = null;
    function okYear(v) { return /^\d{4}-\d\d-\d\d$/.test(v) && +v.slice(0, 4) >= 2000 && +v.slice(0, 4) <= 2100; }
    Array.prototype.forEach.call(f.querySelectorAll("select, input"), function (e) { e.addEventListener("change", function () {
      if (!e.name) return;
      if (e.type === "date") { var a = f.elements["from"].value, b = f.elements["to"].value; if (!(okYear(a) && okYear(b)) && !(a === "" && b === "")) return; }   // wait for a full, sensible date
      if (e.getAttribute("data-reset") && f.elements["period"]) { f.elements["period"].value = ""; if (f.elements["from"]) { f.elements["from"].value = ""; f.elements["to"].value = ""; } }
      if (e.name === "period" && f.elements["from"]) { f.elements["from"].value = ""; f.elements["to"].value = ""; }   // a new pay period starts from its own dates
      clearTimeout(t); t = setTimeout(function () { f.submit(); }, 150); }); }); }
  document.addEventListener("click", function (e) { var r = e.target.closest ? e.target.closest("tr[data-href]") : null; if (r) location.href = r.getAttribute("data-href"); });
  var frame = document.getElementById("bfFrame"), ph = document.getElementById("bfPh");
  var pills = document.getElementById("bfPills"), pill0 = null, TL = <?= json_encode((float)$tolL) ?>, TD = <?= json_encode((float)$tolD) ?>;
  function fL(n) { return n.toFixed(1).replace(/\B(?=(\d{3})+(?!\d))/g, ","); } function fM(n) { return (n < 0 ? "-" : "") + "$" + Math.abs(n).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ","); }
  function setPill(k, txt, flag) { var e = pills.querySelector('[data-k="' + k + '"]'); if (!e) return; e.textContent = txt; e.classList.toggle("flag", !!flag); }
  function pillsFor(row) { if (!pills) return; if (!pill0) { pill0 = {}; Array.prototype.forEach.call(pills.querySelectorAll("[data-k]"), function (e) { pill0[e.getAttribute("data-k")] = [e.textContent, e.classList.contains("flag")]; }); }
    if (!row) { for (var k in pill0) setPill(k, pill0[k][0], pill0[k][1]); return; }
    var g = function (n) { return parseFloat(row.getAttribute("data-" + n)) || 0; };
    setPill("n", "1", false); setPill("sl", fL(g("sl")), false); setPill("rl", fL(g("rl")), false); setPill("dl", fL(g("dl")), Math.abs(g("dl")) > TL);
    setPill("fd", fM(g("fd")), false); setPill("bc", fM(g("bc")), false); setPill("dd", fM(g("dd")), Math.abs(g("dd")) > TD); setPill("look", String(g("look")), g("look") > 0); }
  function pick(unit) { var tbl = document.getElementById("bfTable"); if (!tbl) return;
    var many = tbl.querySelectorAll("tbody a.bf-link").length > 1;   // a single listed unit needs no highlight
    Array.prototype.forEach.call(tbl.tBodies[0].rows, function (r) { var a = r.querySelector("a.bf-link"); var on = !!a && a.textContent.trim() === unit; r.classList.toggle("bf-sel", many && on); if (on) pillsFor(r); });
    if (f && f.elements["unit"]) f.elements["unit"].value = unit; }
  if (frame) {
    document.addEventListener("click", function (e) {
      var a = e.target.closest ? e.target.closest("#bfTable a.bf-link") : null, tr = e.target.closest ? e.target.closest("#bfTable tbody tr") : null;
      if (!a && tr) a = tr.querySelector("a.bf-link"); if (!a || (e.target.closest && e.target.closest("#bfTable a") && e.target.closest("#bfTable a") !== a)) return;
      e.preventDefault(); var u = a.getAttribute("href"); frame.src = u + (u.indexOf("?") < 0 ? "?" : "&") + "embed=1"; frame.hidden = false; if (ph) ph.hidden = true;
      pick(a.textContent.trim()); try { history.replaceState(null, "", u); } catch (x) {}
    });
    window.addEventListener("message", function (e) { if (e.origin !== location.origin || !e.data) return; if (e.data.bfUnit) pick(String(e.data.bfUnit)); if (e.data.bfDed) drawDed(e.data.bfDed); });
    function esc(v) { var d = document.createElement("div"); d.textContent = v; return d.innerHTML; }
    function drawDed(rows) { var b = document.getElementById("bfDedBody"); if (!b) return;
      if (!rows.length) { b.innerHTML = "No deductions on the pay for this unit."; return; }
      var lines = [], totals = [], sum = 0, fmt = function (n) { return (n < 0 ? "-" : "") + "$" + Math.abs(n).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ","); };
      rows.forEach(function (r) { if (/total/i.test(r[0] + " " + r[1])) totals.push(r); else { lines.push(r); var n = parseFloat(String(r[2]).replace(/[^0-9.\-]/g, "")); if (!isNaN(n)) sum += n; } });
      var top = totals.length ? totals.map(function (r) { return '<div class="bf-dtot"><span>' + esc((r[0] + " " + r[1]).trim()) + "</span><b>" + esc(r[2]) + "</b></div>"; }).join("") : '<div class="bf-dtot"><span>Deducted total</span><b>' + fmt(sum) + "</b></div>";
      b.innerHTML = top + '<table class="report-table bf-table bf-sumt"><tbody>' + lines.map(function (r) { return "<tr><td>" + esc(r[0]) + "</td><td>" + esc(r[1]) + '</td><td class="num">' + esc(r[2]) + "</td></tr>"; }).join("") + "</tbody></table>"; }
  }
  var table = document.getElementById("bfTable"); if (!table) return;
  var sc = -1, sd = 1;
  function val(td) { if (!td) return null; var v = td.hasAttribute("data-v") ? td.getAttribute("data-v") : td.textContent.trim(); if (v === "") return null;
    if (/^-?\$?[\d,]*\.?\d+$/.test(v)) { var n = parseFloat(v.replace(/[$,]/g, "")); if (!isNaN(n)) return n; } return v.toLowerCase(); }
  table.tHead.addEventListener("click", function (e) {
    var th = e.target.closest("th"); if (!th) return; var idx = Array.prototype.indexOf.call(th.parentNode.children, th);
    sd = (sc === idx) ? -sd : 1; sc = idx;
    Array.prototype.forEach.call(th.parentNode.children, function (x) { x.classList.remove("s-asc", "s-desc"); }); th.classList.add(sd === 1 ? "s-asc" : "s-desc");
    var tb = table.tBodies[0], all = Array.prototype.slice.call(tb.children), tail = all.filter(function (r) { return r.classList.contains("bf-total"); });
    var keyed = all.filter(function (r) { return tail.indexOf(r) < 0; }).map(function (r, i) { return { r: r, i: i, v: val(r.children[idx]) }; });
    keyed.sort(function (a, b) { if (a.v === null || b.v === null) return a.v === b.v ? a.i - b.i : (a.v === null ? 1 : -1);
      var c = (typeof a.v === "number" && typeof b.v === "number") ? a.v - b.v : String(a.v).localeCompare(String(b.v), undefined, { numeric: true }); return c ? c * sd : a.i - b.i; });
    keyed.forEach(function (k) { tb.appendChild(k.r); }); tail.forEach(function (r) { tb.appendChild(r); });
  });
})();
</script>
</div>
<?php if (!$embed) fuel_shell_end(); ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
