<?php
// Driver / Truck Utilization > Service Driver Revenue vs Cost.
// Cost: what the contractor invoiced for each shift (dbo.ServiceDriverInvoice x the saved shift check dbo.ServiceDriverShiftCheckSnap).
// Revenue: customer orders (dbo.OrdersReporting) credited to the service driver by delivery date (or pickup date), matched on the
// Service Driver ID Map's TMW driver ID. Read only (report_ro); invoices not yet checked are calculated with the usual procedure.
$pageTitle = 'Service Driver Revenue vs Cost';
ini_set('max_execution_time', 180);
require __DIR__ . '/../../includes/functions.php';
require_page_access('utilization-service-revenue');
require __DIR__ . '/lib.php';
$pdo = get_pdo();

$err = ''; $note = '';
$today = date('Y-m-d');
$validDate = function ($v, $def) { return (is_string($v) && preg_match('/^\d{4}-\d\d-\d\d$/', $v) && strtotime($v) && (int)substr($v, 0, 4) >= 2000 && (int)substr($v, 0, 4) <= 2100) ? $v : $def; };
// Periods come from the invoices: one invoice's period, a month (as on the invoice list), or custom dates. Default: the latest invoice.
$invList = [];
try { $invList = $pdo->query("SELECT InvoiceID, Vendor, VendorName, InvoiceNumber, CONVERT(varchar(10), PeriodStart, 23) AS PeriodStart, CONVERT(varchar(10), PeriodEnd, 23) AS PeriodEnd FROM dbo.ServiceDriverInvoice WHERE PeriodStart IS NOT NULL AND PeriodEnd IS NOT NULL ORDER BY PeriodEnd DESC, InvoiceID DESC")->fetchAll(); } catch (Throwable $e) {}
$months = [];
foreach ($invList as $r) for ($m = strtotime(substr($r['PeriodStart'], 0, 7) . '-01'); $m <= strtotime($r['PeriodEnd']); $m = strtotime('+1 month', $m)) $months[date('Y-m', $m)] = date('M Y', $m);
krsort($months);
$invF = (int)($_GET['inv'] ?? 0); $monthF = preg_match('/^\d{4}-\d\d$/', (string)($_GET['month'] ?? '')) ? $_GET['month'] : '';
$haveDates = isset($_GET['from']) || isset($_GET['to']);
if ($invF === 0 && $monthF === '' && !$haveDates && $invList) $invF = (int)$invList[0]['InvoiceID'];   // opens on the latest invoice
$from = $validDate($_GET['from'] ?? '', date('Y-m-d', strtotime('-90 days')));
$to   = $validDate($_GET['to'] ?? '', $today);
if ($invF > 0) { foreach ($invList as $r) if ((int)$r['InvoiceID'] === $invF) { $from = $r['PeriodStart']; $to = $r['PeriodEnd']; $monthF = ''; } }
elseif ($monthF !== '') { $from = $monthF . '-01'; $to = date('Y-m-t', strtotime($from)); }
if ($from > $to) { $t = $from; $from = $to; $to = $t; }

$vendorF = trim((string)($_GET['vendor'] ?? ''));
$driverF = trim((string)($_GET['driver'] ?? ''));
// Driver list: only drivers with a shift in the selected dates (and vendor); a driver chosen for another period is dropped.
$drivers = [];
try {
    $dq = $pdo->prepare("SELECT DISTINCT [Driver] FROM dbo.ServiceDriverShiftCheckSnap WHERE [Driver] IS NOT NULL AND [Work Date] BETWEEN :a AND :b" . ($vendorF !== '' ? " AND Vendor = :v" : "") . " ORDER BY [Driver]");
    $dq->execute($vendorF !== '' ? [':a' => $from, ':b' => $to, ':v' => $vendorF] : [':a' => $from, ':b' => $to]);
    foreach ($dq->fetchAll() as $r) $drivers[] = $r['Driver'];
} catch (Throwable $e) {}
if ($driverF !== '' && !in_array($driverF, $drivers, true)) $driverF = '';
$credit  = in_array($_GET['credit'] ?? '', ['pickup', 'delivery'], true) ? $_GET['credit'] : 'split';   // split: an order's revenue goes whole to a driver who did both ends, else half to each driver
$basis   = (($_GET['basis'] ?? '') === 'rate') ? 'rate' : 'amount';   // amount: the invoice Amount shared out by hours; rate: hours x hourly rate only

$shifts = []; $unchecked = []; $invTot = []; $rev = []; $unmatched = []; $revCol = 'Total Revenue Tax Out'; $calcMsg = '';
try {
    // invoices with shifts in the date range that have no saved check yet
    $unchecked = $pdo->prepare("
        SELECT i.InvoiceID, i.InvoiceNumber, i.Vendor
        FROM dbo.ServiceDriverInvoice i
        WHERE i.PeriodEnd >= :a AND i.PeriodStart <= :b
          AND NOT EXISTS (SELECT 1 FROM dbo.ServiceDriverShiftCheckSnap s WHERE s.Vendor = i.Vendor AND s.InvoiceNumber = i.InvoiceNumber)
        ORDER BY i.PeriodStart");
    $unchecked->execute([':a' => $from, ':b' => $to]);
    $unchecked = $unchecked->fetchAll();
    if (isset($_GET['calc']) && $unchecked) {   // calculate a few at a time; each one can take a while
        $fuel = get_pdo_fuel(); $n = 0;
        foreach (array_slice($unchecked, 0, 4) as $u) { $fuel->exec("EXEC dbo.RefreshServiceDriverShiftCheck @InvoiceID = " . (int)$u['InvoiceID']); $n++; }
        $calcMsg = "Calculated $n invoice" . ($n === 1 ? '' : 's') . '.';
        $unchecked = array_slice($unchecked, $n);
    }

    $legs = ", s.[Leg Loaded Mi] AS LegLoaded, s.[Leg Empty Mi] AS LegEmpty, s.[Leg Count] AS LegCount";
    $sql = function ($lg) {
        return "SELECT s.ShiftID, CONVERT(varchar(10), s.[Work Date], 23) AS WorkDate, s.[Driver] AS Driver, s.[Full Name] AS FullName, s.[TMW Driver ID] AS TmwId,
                       s.Overnight, s.Hours, s.[Check Status] AS CheckStatus, s.Vendor, s.InvoiceNumber, i.InvoiceID, i.VendorName, i.HourlyRate, i.Amount,
                       CONVERT(varchar(10), i.PeriodEnd, 23) AS PeriodEnd $lg
                FROM dbo.ServiceDriverShiftCheckSnap s
                JOIN dbo.ServiceDriverInvoice i ON i.Vendor = s.Vendor AND i.InvoiceNumber = s.InvoiceNumber
                WHERE EXISTS (SELECT 1 FROM dbo.ServiceDriverShiftCheckSnap x WHERE x.Vendor = s.Vendor AND x.InvoiceNumber = s.InvoiceNumber AND x.[Work Date] BETWEEN :a AND :b)
                ORDER BY s.[Work Date], s.[Driver]";
    };
    try {
        $st = $pdo->prepare($sql($legs));
        $st->execute([':a' => $from, ':b' => $to]);
    } catch (Throwable $e) {   // saved copy made before the legs columns (re-run sql/90)
        $st = $pdo->prepare($sql(", CAST(NULL AS int) AS LegLoaded, CAST(NULL AS int) AS LegEmpty, CAST(NULL AS int) AS LegCount"));
        $st->execute([':a' => $from, ':b' => $to]);
    }
    $all = $st->fetchAll();

    // hours per invoice (every shift on it, so the Amount is shared out fully even when only part of the invoice is in the date range)
    foreach ($all as $r) {
        $k = $r['Vendor'] . '|' . $r['InvoiceNumber'];
        $invTot[$k] = ($invTot[$k] ?? 0.0) + (float)$r['Hours'];
    }
    foreach ($all as $r) {
        if ($r['WorkDate'] < $from || $r['WorkDate'] > $to) continue;
        if ($vendorF !== '' && $r['Vendor'] !== $vendorF) continue;
        if ($driverF !== '' && $r['Driver'] !== $driverF) continue;
        $k = $r['Vendor'] . '|' . $r['InvoiceNumber'];
        $h = (float)$r['Hours'];
        $direct = $h * (float)$r['HourlyRate'];
        $alloc = $invTot[$k] > 0 ? (float)$r['Amount'] * $h / $invTot[$k] : $direct;
        $r['Direct'] = $direct; $r['Cost'] = $basis === 'rate' ? $direct : $alloc;
        $r['Rev'] = 0.0; $r['LH'] = 0.0; $r['Fsc'] = 0.0; $r['Acc'] = 0.0; $r['Orders'] = 0; $r['Mi'] = 0.0; $r['Wt'] = 0.0;
        foreach (['b', 'd', 'p'] as $c) { $r['n' . $c] = 0; $r['r' . $c] = 0.0; }   // orders and revenue by what the driver did: both ends, delivery only, pickup only
        $shifts[] = $r;
    }

    // order revenue for the mapped drivers in the range (a day later too, for shifts that run past midnight)
    if ($shifts) {
        // there is no pickup "date only" column: the pickup date is the day the driver arrived at the pickup
        $pd = 'CAST(ISNULL([Pickup Arrival], [Pickup Departure]) AS date)';
        $hasTot = (bool)$pdo->query("SELECT COL_LENGTH('dbo.OrdersReporting', 'Total Revenue Tax Out')")->fetchColumn();
        $revExpr = $hasTot ? 'ISNULL([Total Revenue Tax Out], 0)' : 'ISNULL([Line Haul Revenue], 0) + ISNULL([Fuel Surcharge], 0)';
        if (!$hasTot) $revCol = 'Line Haul Revenue + Fuel Surcharge';
        $b2 = date('Y-m-d', strtotime($to . ' +1 day'));
        $map = "(SELECT TMWDriverID FROM dbo.ServiceDriverMap WHERE TMWDriverID IS NOT NULL AND TMWDriverID <> '')";
        $cols = "$revExpr AS Rev, ISNULL([Line Haul Revenue], 0) AS LH, ISNULL([Fuel Surcharge], 0) AS Fsc, ISNULL([Billed Miles], 0) AS Mi, ISNULL([Total Weight], 0) AS Wt";
        // One row per order per driver role. Delivery side: the delivery driver, on the delivery date ('b' when the same driver also picked it up).
        // Pickup side: the pickup driver when someone else delivered it. Revenue weight depends on who is credited.
        $wD = $credit === 'pickup' ? "CASE WHEN [Pickup DriverID] = [Delivery DriverID] THEN 1 ELSE 0 END" : ($credit === 'split' ? "CASE WHEN [Pickup DriverID] = [Delivery DriverID] THEN 1 ELSE 0.5 END" : "1");
        $wP = $credit === 'pickup' ? "1" : ($credit === 'split' ? "0.5" : "0");
        $st = $pdo->prepare("
            SELECT DriverID, CONVERT(varchar(10), D, 23) AS D, Cat, COUNT(*) AS Orders, SUM(Rev * W) AS Rev, SUM(LH * W) AS LH, SUM(Fsc * W) AS Fsc, SUM(Mi) AS Mi, SUM(Wt * W) AS Wt
            FROM (SELECT [Delivery DriverID] AS DriverID, [Delivery Date Only] AS D, CASE WHEN [Pickup DriverID] = [Delivery DriverID] THEN 'b' ELSE 'd' END AS Cat, $wD AS W, $cols
                  FROM dbo.OrdersReporting WHERE [Order Status] = 'CMP' AND [Delivery DriverID] IN $map
                  UNION ALL
                  SELECT [Pickup DriverID], $pd, 'p', $wP, $cols
                  FROM dbo.OrdersReporting WHERE [Order Status] = 'CMP' AND [Pickup DriverID] IN $map AND ISNULL([Delivery DriverID], '') <> [Pickup DriverID]) x
            WHERE D BETWEEN :a AND :b
            GROUP BY DriverID, D, Cat");
        $st->execute([':a' => $from, ':b' => $b2]);
        $rev = $st->fetchAll();
    }
} catch (Throwable $e) {
    $err = 'The service driver or order tables could not be read -- ' . safe_err($e);
}

// ---- match revenue to shifts: same driver and date; a shift that runs past midnight also takes the next day when that day has no shift of its own
$byKey = []; $nightKey = [];
foreach ($shifts as $i => $s) {
    if ($s['TmwId'] === null || $s['TmwId'] === '') continue;
    $byKey[$s['TmwId'] . '|' . $s['WorkDate']] ??= $i;
    if ((int)$s['Overnight'] === 1 || $s['Overnight'] === true) $nightKey[$s['TmwId'] . '|' . date('Y-m-d', strtotime($s['WorkDate'] . ' +1 day'))] ??= $i;
}
$unmatchedRev = 0.0; $unmatchedOrders = 0; $unmatchedRows = [];
foreach ($rev as $r) {
    $k = $r['DriverID'] . '|' . $r['D'];
    $i = $byKey[$k] ?? ($nightKey[$k] ?? null);
    if ($i === null) {
        if ($r['D'] >= $from && $r['D'] <= $to) { $unmatchedRev += (float)$r['Rev']; $unmatchedOrders += (int)$r['Orders']; $unmatchedRows[] = $r; }
        continue;
    }
    $shifts[$i]['Rev'] += (float)$r['Rev']; $shifts[$i]['LH'] += (float)$r['LH']; $shifts[$i]['Fsc'] += (float)$r['Fsc'];
    $shifts[$i]['Orders'] += (int)$r['Orders']; $shifts[$i]['Mi'] += (float)$r['Mi']; $shifts[$i]['Wt'] += (float)$r['Wt'];
    $shifts[$i]['n' . $r['Cat']] += (int)$r['Orders']; $shifts[$i]['r' . $r['Cat']] += (float)$r['Rev'];
}

// ---- roll up
$mk = function () { return ['shifts' => 0, 'hours' => 0.0, 'cost' => 0.0, 'rev' => 0.0, 'orders' => 0, 'mi' => 0.0, 'wt' => 0.0, 'loaded' => 0.0, 'empty' => 0.0, 'loss' => 0, 'idle' => 0, 'nb' => 0, 'nd' => 0, 'np' => 0, 'rb' => 0.0, 'rd' => 0.0, 'rp' => 0.0, 'trailer' => 0]; };
$add = function (array &$a, array $s) {
    $a['shifts']++; $a['hours'] += (float)$s['Hours']; $a['cost'] += $s['Cost']; $a['rev'] += $s['Rev']; $a['orders'] += $s['Orders']; $a['mi'] += $s['Mi']; $a['wt'] += $s['Wt'];
    $a['loaded'] += (float)$s['LegLoaded']; $a['empty'] += (float)$s['LegEmpty'];
    if ($s['Rev'] < $s['Cost']) $a['loss']++;
    if ($s['Orders'] === 0) $a['idle']++;
    foreach (['b', 'd', 'p'] as $c) { $a['n' . $c] += $s['n' . $c]; $a['r' . $c] += $s['r' . $c]; }
    if ($s['Orders'] === 0 && ((int)$s['LegCount'] > 0 || (float)$s['LegLoaded'] + (float)$s['LegEmpty'] > 0)) $a['trailer']++;   // legs but no order: moving a trailer
};
$tot = $mk(); $byDriver = []; $byWeek = []; $byInv = []; $vendors = [];
foreach ($shifts as $s) {
    $add($tot, $s);
    $d = $s['Driver']; $byDriver[$d] ??= $mk() + ['name' => $d, 'full' => (string)$s['FullName'], 'vendor' => (string)($s['VendorName'] ?: $s['Vendor'])]; $add($byDriver[$d], $s);
    $wk = date('Y-m-d', strtotime($s['WorkDate'] . ' -' . ((int)date('N', strtotime($s['WorkDate'])) - 1) . ' days'));   // Monday
    $byWeek[$wk] ??= $mk(); $add($byWeek[$wk], $s);
    $ik = $s['Vendor'] . '|' . $s['InvoiceNumber']; $byInv[$ik] ??= $mk() + ['num' => $s['InvoiceNumber'], 'id' => $s['InvoiceID'], 'vendor' => (string)($s['VendorName'] ?: $s['Vendor']), 'pe' => $s['PeriodEnd']]; $add($byInv[$ik], $s);
}
ksort($byDriver); ksort($byWeek);
// filter lists come from everything checked, not only the current selection
try {
    foreach ($pdo->query("SELECT DISTINCT s.Vendor, i.VendorName FROM dbo.ServiceDriverShiftCheckSnap s JOIN dbo.ServiceDriverInvoice i ON i.Vendor = s.Vendor AND i.InvoiceNumber = s.InvoiceNumber")->fetchAll() as $r) $vendors[$r['Vendor']] = $r['VendorName'] ?: $r['Vendor'];
} catch (Throwable $e) {}
asort($vendors);

$margin = $tot['rev'] - $tot['cost'];
$pct = $tot['rev'] > 0 ? $margin / $tot['rev'] * 100 : null;
$f = function ($v) { return $v === null ? '' : ((float)$v < 0 ? '-' : '') . '$' . number_format(abs((float)$v), 2); };
$f0 = function ($v) { return '$' . number_format((float)$v, 0); };
$ratio = function ($a, $b, $d = 2) { return $b > 0 ? '$' . number_format($a / $b, $d) : ''; };
$mcls = function ($m) { return $m < -0.005 ? 'bad' : ''; };
$pcts = function ($r, $c) { return $r > 0 ? number_format(($r - $c) / $r * 100, 1) . '%' : ''; };

/** One summary table (driver / week / invoice) from a rolled-up array. */
$sumRow = function (string $label, array $a, string $extraTd = '', ?string $dv = null) use ($f, $ratio, $mcls, $pcts) {
    $m = $a['rev'] - $a['cost'];
    return '<tr><td' . ($dv !== null ? ' data-v="' . h($dv) . '"' : '') . '>' . $label . '</td>' . $extraTd
        . '<td class="num">' . $a['shifts'] . '</td><td class="num">' . h(sd_hm($a['hours'])) . '</td><td class="num">' . $a['orders'] . '</td>'
        . '<td class="num">' . $f($a['cost']) . '</td><td class="num">' . $f($a['rev']) . '</td>'
        . '<td class="num ' . $mcls($m) . '">' . $f($m) . '</td><td class="num ' . $mcls($m) . '">' . $pcts($a['rev'], $a['cost']) . '</td>'
        . '<td class="num">' . $ratio($a['cost'], $a['hours']) . '</td><td class="num">' . $ratio($a['rev'], $a['hours']) . '</td>'
        . '<td class="num">' . $ratio($a['rev'], $a['loaded'] + $a['empty']) . '</td><td class="num">' . $ratio($a['rev'], $a['wt']) . '</td>'
        . '<td class="num ' . ($a['loss'] > 0 ? 'warn' : '') . '">' . $a['loss'] . '</td><td class="num ' . ($a['idle'] > 0 ? 'warn' : '') . '">' . $a['idle'] . '</td></tr>';
};
$sumHead = function (string $first, string $extra = '') {
    return '<thead><tr><th>' . $first . '</th>' . $extra . '<th class="num">Shifts</th><th class="num">Billed Hrs</th><th class="num">Orders</th><th class="num" title="What the contractor charged for these shifts, before HST">Cost</th>'
        . '<th class="num" title="Order revenue credited to the driver (see the note under the table)">Revenue</th><th class="num">Margin</th><th class="num">Margin %</th>'
        . '<th class="num" title="Cost per billed hour">Cost / Hr</th><th class="num" title="Revenue per billed hour">Rev / Hr</th>'
        . '<th class="num" title="Revenue per TMW leg mile (loaded + empty)">Rev / Mile</th>'
        . '<th class="num" title="Revenue per metric tonne (MT) of order weight the driver handled">Rev / MT</th>'
        . '<th class="num" title="Shifts where revenue is less than cost">Loss shifts</th><th class="num" title="Shifts billed with no order credited to the driver">No orders</th></tr></thead>';
};

$breadcrumb = '<a href="' . BASE_URL . '/payables/">Payables</a> / Service Driver Revenue vs Cost';
require __DIR__ . '/../../includes/header.php';
$qs = function (array $o = []) use ($from, $to, $invF, $monthF, $vendorF, $driverF, $credit, $basis) {
    return '?' . http_build_query(array_merge(['inv' => $invF ?: '', 'month' => $monthF, 'from' => $from, 'to' => $to, 'vendor' => $vendorF, 'driver' => $driverF, 'credit' => $credit, 'basis' => $basis], $o));
};
?>
<style>
.topbar { background: #17212B; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; } .topbar .breadcrumb a { text-decoration: none; } .topbar .breadcrumb a:hover { text-decoration: underline; }
.page { max-width: none; }
.dim { color: var(--ink-soft); }
.sd-cards { display: flex; flex-wrap: wrap; gap: 4px 26px; margin: 0 0 10px; }
.sd-cards div { min-width: 90px; }
.sd-cards b { display: block; font-size: 10px; font-weight: 600; color: var(--ink-soft); text-transform: uppercase; letter-spacing: .04em; }
.sd-cards span { font-size: 16px; font-weight: 600; font-variant-numeric: tabular-nums; }
.sd-cards span.bad { color: var(--fail); }
.sd-bar { display: flex; flex-wrap: wrap; gap: 8px 12px; align-items: center; margin: 0 0 8px; font-size: 13px; }
.sd-bar select, .sd-bar input { font: inherit; font-size: 13px; padding: 5px 8px; }
.rv-sec { margin: 0 0 6px; }
.rv-sh { display: flex; align-items: center; gap: 6px; width: 100%; font: inherit; font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--ink-soft); background: none; border: 0; border-bottom: 1px solid var(--line); padding: 3px 0; margin: 0 0 6px; cursor: pointer; text-align: left; }
.rv-sh:hover { color: var(--ink); }
.rv-sh .rv-ch { display: inline-block; transition: transform .15s; }
.rv-sh .rv-sub { font-weight: 400; text-transform: none; letter-spacing: 0; display: none; }
.rv-sec.shut .rv-body { display: none; }
.rv-sec.shut .rv-ch { transform: rotate(-90deg); }
.rv-sec.shut .rv-sub { display: inline; }
.rv-filters { display: flex; flex-wrap: wrap; gap: 8px 28px; align-items: flex-end; margin: 0 0 10px; padding: 8px 12px; background: var(--panel); border: 1px solid var(--line); }
.rv-grp { display: flex; flex-wrap: wrap; gap: 6px 12px; align-items: flex-end; position: relative; padding-top: 14px; }
.rv-gl { position: absolute; top: 0; left: 0; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--ink-soft); }
.rv-filters label { display: flex; flex-direction: column; gap: 2px; font-size: 11px; color: var(--ink-soft); }
.rv-filters select, .rv-filters input { box-sizing: border-box; height: 30px; font: inherit; font-size: 13px; padding: 4px 8px; color: var(--ink); min-width: 0; }
.rv-filters select { width: 150px; } .rv-filters select#rvInv { width: 250px; } .rv-filters input[type=date] { width: 138px; }
.rv-go { height: 30px; font: inherit; font-size: 13px; font-weight: 600; padding: 5px 18px; cursor: pointer; }
.sd-tabs { display: flex; gap: 4px; margin: 0 0 8px; border-bottom: 1px solid var(--line); }
.sd-tabs button { font: inherit; font-size: 14px; font-weight: 600; padding: 5px 14px; background: none; border: 1px solid transparent; border-bottom: none; color: var(--ink-soft); cursor: pointer; margin-bottom: -1px; }
.sd-tabs button.on { background: var(--panel); border-color: var(--line); color: var(--ink); }
.sd-table th, .sd-table td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; }
.sd-table th { padding: 5px 8px; cursor: pointer; user-select: none; }
.sd-table th:hover { text-decoration: underline; }
.sd-table th.s-asc::after { content: " \25B2"; font-size: 9px; }
.sd-table th.s-desc::after { content: " \25BC"; font-size: 9px; }
.sd-table td.num, .sd-table th.num { text-align: right; font-family: var(--font-mono); }
.sd-table td.bad { color: var(--fail); font-weight: 600; }
.sd-table td.warn { color: var(--nodata); font-weight: 600; }
.tl { position: relative; margin: 2px 0 10px; max-width: 1100px; }
.tl-axis { position: relative; height: 16px; margin-left: 130px; font-size: 10.5px; color: var(--ink-soft); }
.tl-axis span { position: absolute; transform: translateX(-50%); white-space: nowrap; }
.tl-row { display: flex; align-items: center; height: 26px; }
.tl-name { width: 130px; flex: none; font-size: 12px; font-weight: 600; line-height: 1.1; }
.tl-name .dim { font-weight: 400; font-size: 10.5px; display: block; }
.tl-track { position: relative; flex: 1; height: 20px; }
.tl-bar { position: absolute; top: 0; height: 20px; border-radius: 3px; opacity: .85; }
.tl-bar.bill { background: #3b78c8; } .tl-bar.ord { background: #7b5ea7; } .tl-bar.gps { background: #5b8f7b; } .tl-bar.mov { background: #2e8b57; } .tl-bar.legL { background: #7b5ea7; } .tl-bar.legE { background: #9aa5b1; }
.sg-legs { margin: 0 0 8px; max-width: 1100px; max-height: 150px; overflow: auto; border: 1px solid var(--line); }
.sg-table tr.sg-empty td { color: var(--ink-soft); }
.tl-bar.out { background: #d6a028; }
.tl-lab { z-index: 2; position: absolute; top: 3px; padding: 0 5px; font-size: 11.5px; font-weight: 600; white-space: nowrap; color: #fff; text-shadow: 0 0 3px rgba(0,0,0,.6); }
.tl-lab.r { text-align: right; }
.tl-bar.trip { background: repeating-linear-gradient(45deg, rgba(255,255,255,.5) 0 4px, rgba(0,0,0,.32) 4px 8px); opacity: 1; border-radius: 0; display: flex; align-items: center; justify-content: center; overflow: hidden; }
.tl-bar.trip span { font-size: 11px; font-weight: 700; color: #fff; background: rgba(0,0,0,.55); padding: 0 4px; border-radius: 2px; white-space: nowrap; }
.tl-note { font-size: 11px; color: var(--ink-soft); margin: 2px 0 0 130px; }
.tl-lab.dk { color: var(--ink); text-shadow: none; font-weight: 600; }
.tl-grid { position: absolute; top: 16px; bottom: 0; width: 1px; background: var(--line); opacity: .6; pointer-events: none; }
.tl-edge { position: absolute; top: 16px; bottom: 0; width: 0; border-left: 2px dashed #3b78c8; pointer-events: none; }
.sd-table tr.sd-open > td { background: rgba(60, 120, 200, .10); }
.sd-table tr.sd-detail > td { padding: 6px 10px 10px 24px; white-space: normal; background: var(--panel); border-bottom: 2px solid var(--line); }
.sg-head { display: flex; justify-content: space-between; align-items: center; font-size: 12.5px; margin: 0 0 4px; position: sticky; left: 0; }
.sg-wrap { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-start; }
.sg-map { flex: 1 1 380px; min-width: 340px; height: 262px; border: 1px solid var(--line); background: #e8ecef; }
.sg-dot { display: inline-block; width: 9px; height: 9px; border-radius: 50%; margin-right: 6px; vertical-align: 0; border: 1px solid #fff; box-shadow: 0 0 0 1px rgba(0,0,0,.25); }
.sg-dot.trip { background: repeating-linear-gradient(45deg, #fff 0 2px, #6b7280 2px 4px); }
.sg-cov { white-space: nowrap; }
.sg-cov .sg-dot { margin-right: 3px; }
.sg-table tr.sg-row { cursor: pointer; }
.sg-table tr.sg-row:hover td { background: rgba(60, 120, 200, .14); }
.sg-map-btn { font-size: 12.5px; font-weight: 600; padding: 2px 12px; border: 1px solid var(--line); border-radius: 4px; text-decoration: none; background: var(--panel); }
.sg-scroll { max-height: 260px; overflow: auto; border: 1px solid var(--line); flex: 0 1 auto; max-width: 100%; }
.sg-table { width: 100%; }
.sg-table th { position: sticky; top: 0; background: var(--panel); z-index: 1; }
.sg-table th, .sg-table td { padding: 2px 8px; line-height: 1.2; white-space: nowrap; font-size: 12px; }
.sg-table td.num, .sg-table th.num { text-align: right; }
.sg-table td.bad { color: var(--fail); font-weight: 600; }
.sg-table tr.sg-out td { background: rgba(214, 160, 40, .16); }
.sd-table tr.sd-total td { font-weight: 700; border-top: 2px solid var(--ink); }
.sd-link-a { color: var(--accent); font-weight: 600; text-decoration: none; }
.sd-note { font-size: 12px; color: var(--ink-soft); margin: 8px 0 0; max-width: 1000px; }
.sd-warn { font-size: 12.5px; margin: 0 0 8px; padding: 4px 10px; border-left: 3px solid var(--nodata); background: var(--nodata-soft, rgba(214,160,40,.12)); }
.rv-chart { margin: 0 0 12px; max-width: 1100px; }
.rv-chart svg { width: 100%; height: auto; display: block; }
.rv-leg { font-size: 12px; color: var(--ink-soft); display: flex; gap: 14px; margin: 0 0 2px; }
.rv-leg i { display: inline-block; width: 10px; height: 10px; margin-right: 5px; vertical-align: -1px; }
[hidden] { display: none !important; }
</style>

<?php if ($err !== ''): ?><p class="empty"><?= h($err) ?></p><?php endif; ?>
<?php if ($calcMsg !== ''): ?><p class="sd-note"><?= h($calcMsg) ?></p><?php endif; ?>

<section class="rv-sec" data-sec="filters"><button type="button" class="rv-sh" aria-expanded="true"><span class="rv-ch">&#9662;</span> Filters <span class="dim rv-sub"><?= h(sd_date($from, false) . ' - ' . sd_date($to)) ?></span></button><div class="rv-body">
<form method="get" class="rv-filters" id="rvForm">
  <div class="rv-grp"><span class="rv-gl">When</span>
    <label>Month <select name="month" id="rvMonth"><option value="">Any</option><?php foreach ($months as $mk2 => $mn): ?><option value="<?= h($mk2) ?>"<?= $monthF === $mk2 ? ' selected' : '' ?>><?= h($mn) ?></option><?php endforeach; ?></select></label>
    <label>Invoice <select name="inv" id="rvInv"><option value="">All in range</option><?php foreach ($invList as $r): if ($monthF !== '' && substr($r['PeriodEnd'], 0, 7) < $monthF && substr($r['PeriodStart'], 0, 7) < $monthF) continue; ?><option value="<?= (int)$r['InvoiceID'] ?>"<?= $invF === (int)$r['InvoiceID'] ? ' selected' : '' ?>><?= h($r['InvoiceNumber'] . ' - ' . sd_date($r['PeriodStart'], false) . ' to ' . sd_date($r['PeriodEnd'], false) . (count($vendors) > 1 ? ' (' . ($r['VendorName'] ?: $r['Vendor']) . ')' : '')) ?></option><?php endforeach; ?></select></label>
    <label>From <input type="date" name="from" value="<?= h($from) ?>"></label>
    <label>To <input type="date" name="to" value="<?= h($to) ?>"></label>
  </div>
  <div class="rv-grp"><span class="rv-gl">Who and how</span>
    <label>Vendor <select name="vendor"><option value="">All</option><?php foreach ($vendors as $k => $nm): ?><option value="<?= h($k) ?>"<?= $k === $vendorF ? ' selected' : '' ?>><?= h($nm) ?></option><?php endforeach; ?></select></label>
    <label>Driver <select name="driver"><option value="">All</option><?php foreach ($drivers as $dn): ?><option value="<?= h($dn) ?>"<?= $dn === $driverF ? ' selected' : '' ?>><?= h($dn) ?></option><?php endforeach; ?></select></label>
    <label title="Which driver an order's revenue is credited to">Revenue to <select name="credit"><option value="split"<?= $credit === 'split' ? ' selected' : '' ?>>Both drivers (split)</option><option value="delivery"<?= $credit === 'delivery' ? ' selected' : '' ?>>Delivery driver</option><option value="pickup"<?= $credit === 'pickup' ? ' selected' : '' ?>>Pickup driver</option></select></label>
    <label title="Invoice Amount shared out over the invoice's shifts by hours, or just billed hours x hourly rate">Cost <select name="basis"><option value="amount"<?= $basis === 'amount' ? ' selected' : '' ?>>Invoice amount</option><option value="rate"<?= $basis === 'rate' ? ' selected' : '' ?>>Hours &times; rate</option></select></label>
    <noscript><button type="submit" class="rv-go">Show</button></noscript>
  </div>
</form>
</div></section>

<?php if ($unchecked): ?>
<p class="sd-warn"><?= count($unchecked) ?> invoice<?= count($unchecked) === 1 ? ' in this range has' : 's in this range have' ?> not been checked yet, so <?= count($unchecked) === 1 ? 'its shifts are' : 'their shifts are' ?> missing below.
    <a class="sd-link-a" href="<?= h($qs(['calc' => 1])) ?>">Calculate <?= min(4, count($unchecked)) ?> now</a> <span class="dim">(each takes a little while)</span></p>
<?php endif; ?>

<?php if (!$shifts && $err === ''): ?><p class="empty">No checked service driver shifts between <?= h(sd_date($from)) ?> and <?= h(sd_date($to)) ?>.</p><?php endif; ?>

<?php if ($shifts): ?>
<section class="rv-sec" data-sec="summary"><button type="button" class="rv-sh" aria-expanded="true"><span class="rv-ch">&#9662;</span> Summary <span class="dim rv-sub"><?= h($f($tot['rev'])) ?> revenue, <?= h($f($tot['cost'])) ?> cost</span></button><div class="rv-body">
<div class="sd-cards">
    <div><b>Cost</b><span><?= h($f($tot['cost'])) ?></span></div>
    <div><b>Revenue</b><span><?= h($f($tot['rev'])) ?></span></div>
    <div><b>Margin</b><span class="<?= $mcls($margin) ?>"><?= h($f($margin)) ?></span></div>
    <div><b>Margin %</b><span class="<?= $mcls($margin) ?>"><?= $pct === null ? '-' : h(number_format($pct, 1)) . '%' ?></span></div>
    <div><b>Revenue / Hr</b><span><?= h($ratio($tot['rev'], $tot['hours']) ?: '-') ?></span></div>
    <div><b>Cost / Hr</b><span><?= h($ratio($tot['cost'], $tot['hours']) ?: '-') ?></span></div>
    <div><b>Rev / Mile</b><span><?= h($ratio($tot['rev'], $tot['loaded'] + $tot['empty']) ?: '-') ?></span></div>
    <div><b>Rev / MT</b><span><?= h($ratio($tot['rev'], $tot['wt']) ?: '-') ?></span></div>
    <div><b>Shifts</b><span><?= $tot['shifts'] ?></span></div>
    <div><b>Billed Hours</b><span><?= h(sd_hm($tot['hours'])) ?></span></div>
    <div><b>Orders</b><span><?= $tot['orders'] ?></span></div>
    <div><b>Loss shifts</b><span class="<?= $tot['loss'] ? 'bad' : '' ?>"><?= $tot['loss'] ?></span></div>
    <div><b>No-order shifts</b><span><?= $tot['idle'] ?></span></div>
</div>

</div></section>
<?php
// weekly: one bar for each kind of work (both ends / delivery only / pickup only), then a total bar: revenue with the cost overlaid on it
$wkMax = 1.0; foreach ($byWeek as $a) $wkMax = max($wkMax, $a['rev'], $a['cost'], $a['rb'], $a['rd'], $a['rp']);
$nW = count($byWeek); $cw = 1000; $ch = 170; $padL = 52; $padB = 22; $slot = $nW ? ($cw - $padL) / $nW : 0;
$bw = max(4, min(22, ($slot - 14) / 4.6));   // four bars per week; the total bar is a little wider
$bars = ['rb' => '#1f6f4a', 'rd' => '#3b78c8', 'rp' => '#d6a028'];
$scale = $ch - 8;
?>
<section class="rv-sec" data-sec="chart"><button type="button" class="rv-sh" aria-expanded="true"><span class="rv-ch">&#9662;</span> Weekly chart</button><div class="rv-body">
<div class="rv-chart">
<div class="rv-leg">
    <span><i style="background:#1f6f4a"></i>Pickup + delivery <b><?= $tot['nb'] ?></b> orders</span>
    <span><i style="background:#3b78c8"></i>Delivery only <b><?= $tot['nd'] ?></b></span>
    <span><i style="background:#d6a028"></i>Pickup only <b><?= $tot['np'] ?></b></span>
    <span><i style="background:#9aa5b1"></i>Total revenue</span><span><i style="background:#c0503a"></i>Total cost (overlaid)</span>
    <span><i style="background:repeating-linear-gradient(45deg,#fff 0 2px,#8a94a3 2px 4px);border:1px solid #8a94a3"></i>Trailer moves only (no order) <b><?= $tot['trailer'] ?></b> shifts</span>
    <span>by week starting Monday</span></div>
<svg viewBox="0 0 <?= $cw ?> <?= $ch + $padB ?>" role="img" aria-label="Weekly revenue by type of work, and total revenue against cost">
<?php foreach ([0, .5, 1] as $g): $gy = $ch - $g * $scale; ?>
    <line x1="<?= $padL ?>" x2="<?= $cw ?>" y1="<?= $gy ?>" y2="<?= $gy ?>" stroke="currentColor" stroke-opacity=".15"/>
    <text x="<?= $padL - 6 ?>" y="<?= $gy + 4 ?>" text-anchor="end" font-size="11" fill="currentColor" fill-opacity=".65"><?= h($f0($wkMax * $g)) ?></text>
<?php endforeach; $i = 0; foreach ($byWeek as $wk => $a):
    $tw = $bw * 1.6; $gw = 3 * $bw + 3 * 2 + $tw + 8;   // group width: three bars, gaps, a wider total bar
    $x0 = $padL + $i * $slot + ($slot - $gw) / 2; $i++; $x = $x0; ?>
    <g><title><?= h('Week of ' . sd_date($wk) . ': cost ' . $f($a['cost']) . ', revenue ' . $f($a['rev']) . ' (pickup + delivery ' . $f($a['rb']) . ' / ' . $a['nb'] . ' orders, delivery only ' . $f($a['rd']) . ' / ' . $a['nd'] . ', pickup only ' . $f($a['rp']) . ' / ' . $a['np'] . '), trailer-move shifts ' . $a['trailer'] . ', margin ' . $f($a['rev'] - $a['cost'])) ?></title>
    <?php foreach ($bars as $k => $col): $hh = $a[$k] / $wkMax * $scale; ?>
    <rect x="<?= $x ?>" y="<?= $ch - $hh ?>" width="<?= $bw ?>" height="<?= $hh ?>" rx="3" fill="<?= $col ?>"/>
    <?php $x += $bw + 2; endforeach; $x += 6;
    $hr = $a['rev'] / $wkMax * $scale; $hc = $a['cost'] / $wkMax * $scale; ?>
    <rect x="<?= $x ?>" y="<?= $ch - $hr ?>" width="<?= $tw ?>" height="<?= $hr ?>" rx="3" fill="#9aa5b1"/>
    <rect x="<?= $x + $tw * .2 ?>" y="<?= $ch - $hc ?>" width="<?= $tw * .6 ?>" height="<?= $hc ?>" rx="2" fill="#c0503a" stroke="var(--panel, #fff)" stroke-width="1.5"/>
    <rect x="<?= $x0 - 4 ?>" y="0" width="<?= $gw + 8 ?>" height="<?= $ch ?>" fill="transparent"/>
    <?php if ($nW <= 16 || $i % ceil($nW / 16) === 1): ?><text x="<?= $x0 + $gw / 2 ?>" y="<?= $ch + 15 ?>" text-anchor="middle" font-size="10.5" fill="currentColor" fill-opacity=".7"><?= h(date('M j', strtotime($wk))) ?></text><?php endif; ?></g>
<?php endforeach; ?>
</svg>
</div></div></section>

<div class="sd-tabs" id="rvTabs">
    <button type="button" class="on" data-t="drv">By driver</button><button type="button" data-t="wk">By week</button><button type="button" data-t="inv">By invoice</button><button type="button" data-t="sh">Shifts</button>
</div>

<div id="t-drv" class="table-scroll table-fill" data-fit-below><table class="report-table sd-table" id="tDrv">
<?= $sumHead('Driver', '<th>Vendor</th>') ?>
<tbody>
<?php foreach ($byDriver as $a): echo $sumRow('<a class="sd-link-a" href="' . h($qs(['driver' => $a['name']])) . '" title="' . h($a['full']) . '">' . h($a['name']) . '</a>', $a, '<td>' . h($a['vendor']) . '</td>', $a['name']); endforeach;
echo $sumRow('Total', $tot, '<td></td>', '').''; ?>
</tbody></table></div>

<div id="t-wk" class="table-scroll table-fill" data-fit-below hidden><table class="report-table sd-table" id="tWk">
<?= $sumHead('Week of') ?>
<tbody>
<?php foreach (array_reverse($byWeek, true) as $wk => $a) echo $sumRow(h(sd_date($wk)), $a, '', $wk); ?>
</tbody></table></div>

<div id="t-inv" class="table-scroll table-fill" data-fit-below hidden><table class="report-table sd-table" id="tInv">
<?= $sumHead('Invoice #', '<th>Vendor</th><th>Period ends</th>') ?>
<tbody>
<?php foreach ($byInv as $a) echo $sumRow('<a class="sd-link-a" href="invoices.php?id=' . (int)$a['id'] . '">' . h($a['num']) . '</a>', $a, '<td>' . h($a['vendor']) . '</td><td data-v="' . h($a['pe']) . '">' . h(sd_date($a['pe'])) . '</td>', $a['num']); ?>
</tbody></table></div>

<div id="t-sh" class="table-scroll table-fill" data-fit-below hidden><table class="report-table sd-table" id="tSh">
<thead><tr><th>Date</th><th>Driver</th><th>Invoice #</th><th class="num">Billed Hrs</th><th class="num">Orders</th><th title="What the driver did on the orders: P+D = both ends, D = delivery only, P = pickup only; Trailer = legs but no order">Work</th><th class="num">Order Mi</th><th class="num" title="Order weight in metric tonnes (shared like the revenue)">MT</th><th class="num" title="TMW legs loaded miles">Loaded Mi</th><th class="num">Empty Mi</th>
<th class="num">Cost</th><th class="num">Revenue</th><th class="num">Margin</th><th class="num">Rev / Hr</th><th class="num" title="Revenue per TMW leg mile (loaded + empty)">Rev / Mile</th><th class="num" title="Revenue per metric tonne of order weight">Rev / MT</th><th>Check</th></tr></thead>
<tbody>
<?php foreach ($shifts as $s): $m = $s['Rev'] - $s['Cost']; $mi = (float)$s['LegLoaded'] + (float)$s['LegEmpty']; ?>
<tr><td data-v="<?= h($s['WorkDate']) ?>"><?= h(sd_date($s['WorkDate'])) ?></td>
    <td><a class="sd-link-a" href="gps.php?shift=<?= (int)$s['ShiftID'] ?>" data-shift="<?= (int)$s['ShiftID'] ?>" title="Show this driver's GPS records and map for the day"><?= h($s['Driver']) ?></a></td>
    <td><a class="sd-link-a" href="invoices.php?id=<?= (int)$s['InvoiceID'] ?>" title="Open this invoice's shift check"><?= h($s['InvoiceNumber']) ?></a></td>
    <td class="num"><?= h(sd_hm($s['Hours'])) ?></td>
    <td class="num <?= $s['Orders'] === 0 ? 'warn' : '' ?>"><?= $s['Orders'] ?></td>
    <td class="dim"><?= h(trim(($s['nb'] ? 'P+D ' . $s['nb'] . '  ' : '') . ($s['nd'] ? 'D ' . $s['nd'] . '  ' : '') . ($s['np'] ? 'P ' . $s['np'] : '')) ?: (((int)$s['LegCount'] > 0 || (float)$s['LegLoaded'] + (float)$s['LegEmpty'] > 0) ? 'Trailer only' : '')) ?></td>
    <td class="num"><?= $s['Mi'] > 0 ? number_format($s['Mi']) : '' ?></td>
    <td class="num"><?= $s['Wt'] > 0 ? number_format($s['Wt'], 1) : '' ?></td>
    <td class="num"><?= $s['LegLoaded'] !== null ? number_format((float)$s['LegLoaded']) : '' ?></td>
    <td class="num"><?= $s['LegEmpty'] !== null ? number_format((float)$s['LegEmpty']) : '' ?></td>
    <td class="num"><?= h($f($s['Cost'])) ?></td>
    <td class="num"><?= h($f($s['Rev'])) ?></td>
    <td class="num <?= $mcls($m) ?>"><?= h($f($m)) ?></td>
    <td class="num"><?= h($ratio($s['Rev'], (float)$s['Hours'])) ?></td>
    <td class="num"><?= h($ratio($s['Rev'], $mi)) ?></td>
    <td class="num"><?= h($ratio($s['Rev'], $s['Wt'])) ?></td>
    <td><?= sd_status_pill($s['CheckStatus']) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>

<?php if ($unmatchedOrders > 0): ?>
<p class="sd-note"><b><?= $unmatchedOrders ?> order<?= $unmatchedOrders === 1 ? '' : 's' ?> (<?= h($f($unmatchedRev)) ?>)</b> were handled by a mapped service driver on a day with no billed shift, so they are not in the totals<?= ($vendorF !== '' || $driverF !== '') ? ' (this includes drivers filtered out above)' : '' ?>.</p>
<?php endif; ?>
<?php endif; ?>

<link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.css" />
<script src="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js"></script>
<script>
(function () {
  "use strict";
  var tbl = document.getElementById("tSh"); if (!tbl) return;
  var body = tbl.tBodies[0];
  // The route map beside a shift's GPS records: first record green, last red, in-shift blue, outside the billed hours amber. Click a row to find it.
  function initMap(scope) {
    var el = scope.querySelector(".sg-map");
    if (!el || typeof L === "undefined") { if (el) el.textContent = "The map could not be loaded."; return; }
    var P = JSON.parse(el.getAttribute("data-pts") || "[]"), map = L.map(el), mk = {}, all = [], prev = null, fi = -1, li = -1;
    L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", { subdomains: "abc", attribution: "&copy; OpenStreetMap", maxZoom: 19 }).addTo(map);
    P.forEach(function (p, i) {
      if (p.la === null) return;
      var ll = [p.la, p.lo]; all.push(ll); if (fi < 0) fi = i; li = i;
      if (prev) L.polyline([prev.ll, ll], { color: p["in"] && prev["in"] ? "#3b78c8" : "#d6a028", weight: 3, opacity: .85 }).addTo(map);
      prev = { ll: ll, "in": p["in"] };
    });
    P.forEach(function (p, i) {
      if (p.la === null) return;
      var end = i === fi || i === li, col = i === fi ? "#2e8b57" : (i === li ? "#b23a2e" : (p["in"] ? "#3b78c8" : "#d6a028"));
      var m = L.circleMarker([p.la, p.lo], { radius: end ? 7 : (p.mv ? 4 : 3), color: "#fff", weight: 1, fillColor: col, fillOpacity: 1 }).addTo(map);
      m.bindPopup("<b>" + p.t + "</b><br>" + (p.mv ? "Moving" : "Stopped") + (p.l ? "<br>" + p.l.replace(/&/g, "&amp;").replace(/</g, "&lt;") : ""));
      mk[i] = m;
    });
    if (all.length) map.fitBounds(all, { padding: [16, 16], maxZoom: 15 });
    scope.querySelector(".sg-scroll .sg-table tbody").addEventListener("click", function (e) {
      var tr = e.target.closest("tr"); if (!tr) return; var m = mk[tr.getAttribute("data-i")];
      if (m) { map.setView(m.getLatLng(), Math.max(map.getZoom(), 13)); m.openPopup(); }
    });
    setTimeout(function () { map.invalidateSize(); if (all.length) map.fitBounds(all, { padding: [16, 16], maxZoom: 15 }); }, 50);
  }
  window.rvCloseDetails = function () { body.querySelectorAll("tr.sd-detail").forEach(function (d) { d.remove(); }); body.querySelectorAll("tr.sd-open").forEach(function (t) { t.classList.remove("sd-open"); }); };
  // Click a driver: open that day's timeline, TMW legs, GPS records and route map under the row (click again to close).
  body.addEventListener("click", function (e) {
    var a = e.target.closest("a[data-shift]");
    if (!a) return;
    e.preventDefault();
    var tr = a.closest("tr"), nx = tr.nextElementSibling;
    if (nx && nx.classList.contains("sd-detail")) { nx.remove(); tr.classList.remove("sd-open"); window.dispatchEvent(new Event("resize")); return; }
    var d = document.createElement("tr"), td = document.createElement("td");
    d.className = "sd-detail"; td.colSpan = tr.children.length; td.textContent = "Loading GPS records..."; d.appendChild(td);
    tr.parentNode.insertBefore(d, tr.nextSibling); tr.classList.add("sd-open");
    fetch("gps-rows.php?shift=" + encodeURIComponent(a.getAttribute("data-shift")) + "&_=" + Date.now(), { credentials: "same-origin", cache: "no-store" })
      .then(function (r) { if (!r.ok) throw new Error(r.status); return r.text(); })
      .then(function (h) { td.innerHTML = h; initMap(td); window.dispatchEvent(new Event("resize")); })
      .catch(function () { td.textContent = "The GPS records could not be loaded."; });
  });
})();
</script>
<script>
(function () {
  "use strict";
  function sortable(table) {
    var sc = -1, sd = 1;
    function val(td) {
      if (!td) return null;
      var v = td.hasAttribute("data-v") ? td.getAttribute("data-v") : td.textContent.trim();
      if (v === "") return null; var m;
      if ((m = /^([+-]?)(\d+):(\d\d)$/.exec(v))) return (m[1] === "-" ? -1 : 1) * (parseInt(m[2], 10) * 60 + parseInt(m[3], 10));
      if ((m = /^[+\-$\d(]?-?\$?-?[\d,]*\.?\d+%?/.exec(v)) && /^[+\-$\d]/.test(v) && !/^\d{4}-\d\d-\d\d/.test(v)) { var n = parseFloat(m[0].replace(/[$,+%]/g, "")); if (!isNaN(n)) return n; }
      return v.toLowerCase();
    }
    table.tHead.addEventListener("click", function (e) {
      var th = e.target.closest("th"); if (!th) return;
      var idx = Array.prototype.indexOf.call(th.parentNode.children, th);
      sd = (sc === idx) ? -sd : 1; sc = idx;
      Array.prototype.forEach.call(th.parentNode.children, function (t) { t.classList.remove("s-asc", "s-desc"); });
      th.classList.add(sd === 1 ? "s-asc" : "s-desc");
      if (window.rvCloseDetails) window.rvCloseDetails();
      var tb = table.tBodies[0], all = Array.prototype.slice.call(tb.children);
      var tail = all.filter(function (r) { return r.querySelector("td") && r.querySelector("td").textContent.trim() === "Total"; });
      var rs = all.filter(function (r) { return tail.indexOf(r) < 0; });
      var keyed = rs.map(function (r, i) { return { r: r, i: i, v: val(r.children[idx]) }; });
      keyed.sort(function (a, b) {
        if (a.v === null || b.v === null) return a.v === b.v ? a.i - b.i : (a.v === null ? 1 : -1);
        var c = (typeof a.v === "number" && typeof b.v === "number") ? a.v - b.v : String(a.v).localeCompare(String(b.v), undefined, { numeric: true });
        return c ? c * sd : a.i - b.i;
      });
      keyed.forEach(function (k) { tb.appendChild(k.r); });
      tail.forEach(function (r) { tb.appendChild(r); });
    });
  }
  ["tDrv", "tWk", "tInv", "tSh"].forEach(function (id) { var t = document.getElementById(id); if (t) sortable(t); });
  // Shrink / expand a section (Filters, Summary, Chart); remembered on this browser.
  var shut = {}; try { shut = JSON.parse(localStorage.getItem("rvShut") || "{}") || {}; } catch (x) {}
  Array.prototype.forEach.call(document.querySelectorAll(".rv-sec"), function (sec) {
    var k = sec.getAttribute("data-sec"), b = sec.querySelector(".rv-sh");
    function set(v) { sec.classList.toggle("shut", v); b.setAttribute("aria-expanded", v ? "false" : "true"); }
    set(!!shut[k]);
    b.addEventListener("click", function () {
      var v = !sec.classList.contains("shut"); set(v); shut[k] = v;
      try { localStorage.setItem("rvShut", JSON.stringify(shut)); } catch (x) {}
      window.dispatchEvent(new Event("resize"));   // the tables below refit to the space
    });
  });
  var tabs = document.getElementById("rvTabs");
  if (tabs) tabs.addEventListener("click", function (e) {
    var b = e.target.closest("button"); if (!b) return;
    Array.prototype.forEach.call(tabs.children, function (x) { x.classList.toggle("on", x === b); });
    ["drv", "wk", "inv", "sh"].forEach(function (k) { var p = document.getElementById("t-" + k); if (p) p.hidden = (k !== b.getAttribute("data-t")); });
    window.dispatchEvent(new Event("resize"));
    try { sessionStorage.setItem("rvTab", b.getAttribute("data-t")); } catch (x) {}
  });
  var fm = document.getElementById("rvForm"), mo = document.getElementById("rvMonth"), iv = document.getElementById("rvInv"), tm = null;
  function go() { clearTimeout(tm); tm = setTimeout(function () { fm.submit(); }, 150); }
  function okDate(v) { var m = /^(\d{4})-\d\d-\d\d$/.exec(v); return !!m && +m[1] >= 2000 && +m[1] <= 2100; }   // the browser reports a date while the year is still being typed
  if (fm) {
    mo.addEventListener("change", function () { iv.value = ""; if (!mo.value) { fm.from.value = ""; fm.to.value = ""; } go(); });
    iv.addEventListener("change", function () { mo.value = ""; if (!iv.value) { fm.from.value = ""; fm.to.value = ""; } go(); });
    ["from", "to"].forEach(function (n) { fm[n].addEventListener("change", function () { mo.value = ""; iv.value = ""; if (okDate(fm.from.value) && okDate(fm.to.value)) go(); }); });
    ["vendor", "driver", "credit", "basis"].forEach(function (n) { fm[n].addEventListener("change", go); });
  }
  try { var s = sessionStorage.getItem("rvTab"); if (s && tabs) { var bb = tabs.querySelector('[data-t="' + s + '"]'); if (bb) bb.click(); } } catch (x) {}
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
