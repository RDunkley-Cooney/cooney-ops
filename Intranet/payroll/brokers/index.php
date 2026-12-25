<?php
// Payroll > Broker Pay (owner-operator settlements from the CBS Owner Operator pay workbook, Task 23).
// Tabs: Pay period (one row per unit), Lines to review (payment lines that do not check against TMW). ?id=<SettlementID>: one unit's settlement.
// Read only (report_ro). Tables: dbo.BrokerPaySettlement, BrokerPayLine, BrokerPayItem, BrokerPayFuel, view dbo.vBrokerPayLineCheck.
$pageTitle = 'Broker Pay';
ini_set('max_execution_time', 120);
require __DIR__ . '/../../includes/functions.php';
require_page_access('payroll-brokers');
require __DIR__ . '/lib.php';
require_once __DIR__ . '/../../includes/broker-contract.php';
$pdo = get_pdo(); $con = [];   // pay sheets checked against the union contract, by SettlementID

$err = '';
$id = (int)($_GET['id'] ?? 0);
$tab = in_array($_GET['tab'] ?? '', ['review', 'deleted'], true) ? $_GET['tab'] : 'period';
$periods = []; $period = ''; $rows = []; $set = null; $items = []; $carryReady = false; $carriedTot = 0.0; $fuel = []; $lines = []; $accOf = []; $milesOf = []; $review = []; $flag = []; $dupAt = [];
$statusF = trim((string)($_GET['status'] ?? ''));
$stF = trim((string)($_GET['st'] ?? ''));   // Pay period tab Status filter: review, correct, contract or one status
$qF = trim((string)($_GET['q'] ?? ''));   // Pay period tab search: unit, company, driver
$opt = ['u' => [], 'c' => [], 'd' => []]; $fchk = null; $nav = ['prev' => null, 'next' => null]; $dnav = ['prev' => null, 'next' => null, 'pos' => 0, 'n' => 0]; $fuelFlag = []; $periodsIn = $periods; $fy = $fm = 0; $ft = $fu = $fc = $fd = '';
$revPeriod = trim((string)($_GET['rp'] ?? ''));
$canCmp = user_can_access_page('payroll-broker-repeats');   // tick pay sheets and compare them (compare.php): mark correct, delete, restore
$showDel = !empty($_GET['sd']); $repConf = []; $nDelRows = 0;   // Show deleted: sheets removed from this list are added back as grey rows (from the Task 23 log)
$revTerm = trim((string)($_GET['tm'] ?? '')); $terms = []; $termOf = []; $pick = ['tm' => '', 'co' => '', 'q' => ''];
$hasConf = false;   // dbo.BrokerPayLineConfirm (sql/98): lines a person confirmed as correctly paid more than once; without it the page behaves as before
try { $hasConf = (bool)$pdo->query("SELECT OBJECT_ID('dbo.BrokerPayLineConfirm', 'U')")->fetchColumn(); } catch (Throwable $eC) {}
$CF_COLS = $hasConf ? ", cf.ConfirmID, cf.ConfirmedBy, CONVERT(varchar(16), cf.ConfirmedAt, 120) AS ConfirmedAt, cf.Note AS ConfirmNote, v.[Check Status] AS RawStatus" : ", NULL AS ConfirmID, NULL AS ConfirmedBy, NULL AS ConfirmedAt, NULL AS ConfirmNote, v.[Check Status] AS RawStatus";
$CF_JOIN = $hasConf ? " LEFT JOIN dbo.BrokerPayLineConfirm cf ON cf.PayPeriodEnd = v.[Pay Period End] AND cf.Unit = LTRIM(RTRIM(v.Unit)) AND cf.LineNum = v.[Line] AND cf.OrderNumber = LTRIM(RTRIM(CAST(v.[Order Number] AS varchar(30)))) AND v.[Check Status] = 'Paid more than once'" : "";
$CF_STATUS = $hasConf ? "CASE WHEN cf.ConfirmID IS NOT NULL THEN 'OK' ELSE v.[Check Status] END" : "v.[Check Status]";   // the Check shown: a confirmed line reads OK
$DOM = "(SELECT TOP (1) va.Domicile FROM dbo.VehicleAssetInfo va WHERE va.Number = LTRIM(RTRIM(%s)))";   // the unit's terminal: Domicile on Maintenance > Vehicle Assets
$validDate = function ($v) { return (is_string($v) && preg_match('/^\d{4}-\d\d-\d\d$/', $v) && strtotime($v)) ? $v : ''; };

try {
    $periods = $pdo->query("SELECT CONVERT(varchar(10), PayPeriodEnd, 23) AS P, MAX(CONVERT(varchar(10), PayDate, 23)) AS PayDate, COUNT(*) AS Units
                            FROM dbo.BrokerPaySettlement GROUP BY PayPeriodEnd ORDER BY PayPeriodEnd DESC")->fetchAll();
    if ($id > 0) {
        $st = $pdo->prepare("SELECT SettlementID, CONVERT(varchar(10), PayPeriodEnd, 23) AS PayPeriodEnd, CONVERT(varchar(10), PayDate, 23) AS PayDate, Unit, CompanyName, DriverName, EmpID, BusinessNumber,
                    MilesLoadedPay, MilesEmptyPay, CementGross, HourlyPay, BonusPay, WeekendPay, OtherEarnings, TotalEarnings, Deductions, DeductionsHST, NetPay, HoldbackBalance,
                    FuelYardLitres, FuelRoadLitres, DEFLitres, FuelPricePerLitre, FuelYardPrice, FuelRoadPrice, PaymentLines, PaymentLinesTotal, SourceFile
                    FROM dbo.BrokerPaySettlement WHERE SettlementID = :i");
        $st->execute([':i' => $id]);
        $set = $st->fetch() ?: null;
        if (!$set) { $err = 'That settlement was not found.'; }
        else {
            $dnav = ['prev' => null, 'next' => null, 'pos' => 0, 'n' => 0];
            try {   // the other drivers paid in the same pay period, in the order the list shows them, for the driver arrows in the strip
                $st = $pdo->prepare("SELECT SettlementID, Unit, DriverName FROM dbo.BrokerPaySettlement WHERE PayPeriodEnd = CAST(:p AS date) ORDER BY CASE WHEN ISNUMERIC(Unit) = 1 THEN CAST(Unit AS int) ELSE 99999 END, Unit, SettlementID");
                $st->execute([':p' => $set['PayPeriodEnd']]); $sib = $st->fetchAll();
                foreach ($sib as $i => $x) if ((int)$x['SettlementID'] === (int)$set['SettlementID']) { $dnav = ['prev' => $sib[$i - 1] ?? null, 'next' => $sib[$i + 1] ?? null, 'pos' => $i + 1, 'n' => count($sib)]; break; }
            } catch (Throwable $e7) {}
            try {   // the same unit's previous and next pay periods, for the arrows in the strip
                foreach (['prev' => ['<', 'DESC'], 'next' => ['>', 'ASC']] as $k => $d) {
                    $st = $pdo->prepare("SELECT TOP (1) SettlementID, CONVERT(varchar(10), PayPeriodEnd, 23) AS PE FROM dbo.BrokerPaySettlement WHERE LTRIM(RTRIM(Unit)) = :u AND PayPeriodEnd {$d[0]} CAST(:p AS date) ORDER BY PayPeriodEnd {$d[1]}");
                    $st->execute([':u' => trim((string)$set['Unit']), ':p' => $set['PayPeriodEnd']]); $nav[$k] = $st->fetch() ?: null;
                }
            } catch (Throwable $e7) {}
            $st = $pdo->prepare("SELECT ItemID, ItemType, Item, Category, Amount, HST, Total FROM dbo.BrokerPayItem WHERE SettlementID = :i ORDER BY ItemType DESC, Category, Item");
            $st->execute([':i' => $id]); $items = $st->fetchAll();
            try {   // deduction lines marked "carried forward" (sql/237): only a note to take the amount on the next pay. Struck through, out of Deductions, back into Net pay
                $cs = $pdo->prepare("SELECT ItemID, Note, CreatedBy, CONVERT(varchar(10), CreatedAt, 23) AS At FROM dbo.BrokerPayItemCarried WHERE SettlementID = :i"); $cs->execute([':i' => $id]);
                $carriedBy = []; foreach ($cs->fetchAll() as $c) $carriedBy[(int)$c['ItemID']] = $c; $carryReady = true;
                foreach ($items as $k => $it) if (isset($carriedBy[(int)$it['ItemID']])) { $items[$k]['Carried'] = $carriedBy[(int)$it['ItemID']]; $carriedTot += (float)$it['Total']; }
                if ($carriedTot != 0.0) { $set['Deductions'] = (float)$set['Deductions'] - $carriedTot; $set['NetPay'] = (float)$set['NetPay'] + $carriedTot; }
            } catch (Throwable $eCf) {}
            $st = $pdo->prepare("SELECT FuelID, FuelType, CONVERT(varchar(10), PurchaseDate, 23) AS PurchaseDate, Location, YardQty, RoadQty, Litres, Vendor FROM dbo.BrokerPayFuel WHERE SettlementID = :i" . bp_fuel_note_sql($pdo, 'BrokerPayFuel') . " ORDER BY PurchaseDate, FuelID");
            $st->execute([':i' => $id]); $fuel = $st->fetchAll();
            if (user_can_access_page('fuel-broker-pay-fuel')) {   // the fuel records for the same dates, shown beside the pay sheet fuel
                try { $fchk = bp_fuel_check($pdo, (string)$set['Unit'], (string)$set['PayPeriodEnd'], $fuel); $fuel = $fchk['sheet']; }
                catch (Throwable $e3) { $fchk = ['error' => safe_err($e3)]; }
            }
            $st = $pdo->prepare("SELECT v.LineID, [Line] AS LineNum, [Order Number] AS OrderNumber, CONVERT(varchar(19), [Order Date], 120) AS OrderDate, [Shipper City] AS ShipCity, [Consignee City] AS ConsCity, v.Tractor, v.Trailer,
                    v.Gross, v.Hourly, v.Bonus, v.Weekend, v.Total, v.Note, [In TMW] AS InTmw, [TMW Bill To] AS BillTo, CONVERT(varchar(10), [TMW Delivery Date], 23) AS TmwDate, [TMW Line Haul] AS TmwLH, [TMW Fuel Surcharge] AS TmwFsc,
                    [TMW Delivery Tractor] AS TmwTractor, [TMW Delivery Driver] AS TmwDriver, [Tractor Match] AS TractorMatch, [Times Paid] AS TimesPaid, [Pay % Of Line Haul] AS PayPct, " . $CF_STATUS . " AS CheckStatus" . $CF_COLS . "
                    FROM dbo.vBrokerPayLineCheck v" . $CF_JOIN . " WHERE v.SettlementID = :i ORDER BY v.[Line]");
            $st->execute([':i' => $id]); $lines = $st->fetchAll();
            try { $con = broker_contract_checks($pdo, (string)$set['PayPeriodEnd'], (string)$set['PayPeriodEnd'], $id) ?? []; } catch (Throwable $eCn) { error_log('broker contract check: ' . $eCn->getMessage()); }
            $accOf = bp_accessorials($pdo, array_column($lines, 'OrderNumber'));   // accessorials per order, for the TMW revenue
            $milesOf = bp_order_miles($pdo, array_column($lines, 'OrderNumber'));   // TMW miles and tonnes per order
            try { $dupO = array_column(array_filter($lines, fn($l) => (int)$l['TimesPaid'] > 1), 'OrderNumber'); if ($dupO) $dupAt = bp_paid_elsewhere($pdo, $dupO); } catch (Throwable $e6) {}   // where else an order paid more than once was paid
        }
    } elseif ($tab === 'review') {
        $q = "SELECT v.LineID, v.SettlementID, CONVERT(varchar(10), [Pay Period End], 23) AS PayPeriodEnd, v.Unit, [Company] AS Company, [Driver] AS Driver, [Order Number] AS OrderNumber, CONVERT(varchar(19), [Order Date], 120) AS OrderDate,
                     v.Tractor, v.Gross, v.Total, v.Note, [TMW Delivery Tractor] AS TmwTractor, [Times Paid] AS TimesPaid, " . $CF_STATUS . " AS CheckStatus" . $CF_COLS . "
              FROM dbo.vBrokerPayLineCheck v" . $CF_JOIN . " WHERE " . ($statusF === 'Confirmed OK' && $hasConf ? "cf.ConfirmID IS NOT NULL" : $CF_STATUS . " <> 'OK'");
        $par = [];
        if ($validDate($revPeriod) !== '') { $q .= " AND [Pay Period End] = :p"; $par[':p'] = $revPeriod; }
        if ($statusF !== '' && $statusF !== 'Confirmed OK') { $q .= " AND " . $CF_STATUS . " = :s"; $par[':s'] = $statusF; }
        if ($revTerm !== '') { $q .= " AND " . sprintf($DOM, 'v.[Unit]') . " = :t"; $par[':t'] = $revTerm; }
        try { $terms = array_map(fn($r) => (string)$r['V'], $pdo->query("SELECT DISTINCT " . sprintf($DOM, 's.Unit') . " AS V FROM dbo.BrokerPaySettlement s WHERE " . sprintf($DOM, 's.Unit') . " IS NOT NULL")->fetchAll()); natcasesort($terms); $terms = array_values($terms); } catch (Throwable $e4) {}
        $q .= " ORDER BY v.[Pay Period End] DESC, v.Unit, v.[Line]";
        $st = $pdo->prepare($q); $st->execute($par); $review = $st->fetchAll();
        try { $dupO = array_column(array_filter($review, fn($l) => (int)$l['TimesPaid'] > 1), 'OrderNumber'); if ($dupO) $dupAt = bp_paid_elsewhere($pdo, $dupO); } catch (Throwable $e6) {}
    } else {
        $fy = (int)($_GET['y'] ?? 0); if ($fy < 2000 || $fy > 2100) $fy = 0;
        $fm = (int)($_GET['m'] ?? 0); if ($fm < 1 || $fm > 12) $fm = 0;
        $ft = trim((string)($_GET['tm'] ?? '')); $fu = trim((string)($_GET['unit'] ?? '')); $fc = trim((string)($_GET['co'] ?? '')); $fd = trim((string)($_GET['dr'] ?? ''));
        $period = $validDate((string)($_GET['period'] ?? ''));
        // no filter chosen at all: the latest pay period; a blank pay period with other filters means every period they match
        if (!isset($_GET['period']) && !$fy && !$fm && $fu === '' && $fc === '' && $fd === '' && $ft === '' && $periods) $period = $periods[0]['P'];
        $pick = ['tm' => $ft, 'co' => $fc, 'q' => $qF !== '' ? $qF : ($fu !== '' ? $fu : $fd)]; $ft = $fu = $fc = $fd = '';   // Terminal, Company, Status and Search narrow the list on the page itself (as on Driver Pay); old links with unit= or dr= fill the search box
        $sc = ''; $sp = [];
        if ($fy) { $sc .= " AND YEAR(PayPeriodEnd) = :y"; $sp[':y'] = $fy; }
        if ($fm) { $sc .= " AND MONTH(PayPeriodEnd) = :m"; $sp[':m'] = $fm; }
        $periodsIn = array_values(array_filter($periods, function ($x) use ($fy, $fm) { return (!$fy || (int)substr($x['P'], 0, 4) === $fy) && (!$fm || (int)substr($x['P'], 5, 2) === $fm); }));
        try { foreach ($pdo->query("SELECT LTRIM(RTRIM(Number)) AS N, LTRIM(RTRIM(Domicile)) AS D FROM dbo.VehicleAssetInfo WHERE Domicile IS NOT NULL")->fetchAll() as $r) $termOf[(string)$r['N']] = (string)$r['D']; } catch (Throwable $e4) {}
        $w = ''; $par = [];
        if ($period !== '') { $w .= " AND PayPeriodEnd = :p"; $par[':p'] = $period; } else { $w = $sc; $par = $sp; }
        $st = $pdo->prepare("SELECT SettlementID, CONVERT(varchar(10), PayPeriodEnd, 23) AS PayPeriodEnd, Unit, CompanyName, DriverName, PaymentLines, MilesLoadedPay, MilesEmptyPay, CementGross, HourlyPay, BonusPay, WeekendPay, OtherEarnings, TotalEarnings,
                                    Deductions, NetPay, HoldbackBalance
                             FROM dbo.BrokerPaySettlement s WHERE 1 = 1$w ORDER BY PayPeriodEnd DESC, CASE WHEN ISNUMERIC(Unit) = 1 THEN CAST(Unit AS int) ELSE 99999 END, Unit");
        $st->execute($par); $rows = $st->fetchAll();
        try { $ct = bp_item_carried_totals($pdo); if ($ct) foreach ($rows as $i => $r) { $c = $ct[(int)$r['SettlementID']] ?? 0.0; if ($c != 0.0) { $rows[$i]['Deductions'] = (float)$r['Deductions'] - $c; $rows[$i]['NetPay'] = (float)$r['NetPay'] + $c; $rows[$i]['CarriedFwd'] = $c; } } } catch (Throwable $eCt) {}   // deductions marked carried forward (sql/237) are not this pay's
        try { foreach ($pdo->query("SELECT CONVERT(varchar(10), PayPeriodEnd, 23) AS PP, LTRIM(RTRIM(Unit)) AS U, Note, ConfirmedBy, CONVERT(varchar(16), ConfirmedAt, 120) AS At FROM dbo.BrokerPayRepeatConfirm")->fetchAll() as $r) $repConf[$r['PP'] . '|' . $r['U']] = $r; } catch (Throwable $eRc) {}   // marked correct on Pay Repeats to Review (sql/105)
        if ($showDel) {   // deleted sheets (sql/106) come back as grey rows; the sheets deleted before that (only in the Task 23 log) are listed too when nothing else holds them
            try {
                $have = []; foreach ($rows as $r) $have[$r['PayPeriodEnd'] . '|' . trim((string)$r['Unit'])] = true;
                try {
                    $st = $pdo->prepare("SELECT SettlementID, CONVERT(varchar(10), PayPeriodEnd, 23) AS PayPeriodEnd, Unit, CompanyName, DriverName, PaymentLines, MilesLoadedPay, MilesEmptyPay, CementGross, HourlyPay, BonusPay, WeekendPay, OtherEarnings, TotalEarnings,
                                                Deductions, NetPay, HoldbackBalance, CONVERT(varchar(16), DeletedAt, 120) AS DeletedAt, DeletedBy, DeleteReason
                                         FROM dbo.BrokerPaySettlementDeleted s WHERE 1 = 1$w");
                    $st->execute($par);
                    foreach ($st->fetchAll() as $r) { $r['Deleted'] = ['At' => $r['DeletedAt'], 'By' => $r['DeletedBy'], 'Reason' => $r['DeleteReason']]; $rows[] = $r; $have[$r['PayPeriodEnd'] . '|' . trim((string)$r['Unit'])] = true; $nDelRows++; }
                } catch (Throwable $eAr) {}   // the ...Deleted tables exist only after sql/106
                if ($fc === '' && $ft === '') foreach (bp_deleted_sheets($pdo, 1000) as $d) {
                    if (isset($d['Raw']) || isset($have[$d['PP'] . '|' . $d['Unit']])) continue;
                    if ($period !== '' && $d['PP'] !== $period) continue;
                    if ($fy && (int)substr($d['PP'], 0, 4) !== $fy) continue;
                    if ($fm && (int)substr($d['PP'], 5, 2) !== $fm) continue;
                    if ($fu !== '' && $d['Unit'] !== $fu) continue;
                    if ($fd !== '' && strcasecmp(trim($d['Driver']), $fd) !== 0) continue;
                    $have[$d['PP'] . '|' . $d['Unit']] = true;
                    $rows[] = ['SettlementID' => 0, 'PayPeriodEnd' => $d['PP'], 'Unit' => $d['Unit'], 'CompanyName' => '', 'DriverName' => $d['Driver'], 'PaymentLines' => 0, 'MilesLoadedPay' => 0, 'MilesEmptyPay' => 0, 'CementGross' => 0, 'HourlyPay' => 0, 'BonusPay' => 0, 'WeekendPay' => 0,
                               'OtherEarnings' => 0, 'TotalEarnings' => 0, 'Deductions' => 0, 'NetPay' => $d['Net'], 'HoldbackBalance' => 0, 'Deleted' => ['At' => $d['At'], 'By' => $d['By'], 'Reason' => $d['Reason'], 'Legacy' => true]]; $nDelRows++;
                }
                usort($rows, fn($x, $y) => [$y['PayPeriodEnd'], is_numeric($x['Unit']) ? (int)$x['Unit'] : 99999, (string)$x['Unit'], !empty($x['Deleted']) ? 1 : 0] <=> [$x['PayPeriodEnd'], is_numeric($y['Unit']) ? (int)$y['Unit'] : 99999, (string)$y['Unit'], !empty($y['Deleted']) ? 1 : 0]);
            } catch (Throwable $eDl) { $err = 'The deleted pay sheets could not be read (report_ro needs SELECT on dbo.TaskExecutionLog and the ...Deleted tables): ' . safe_err($eDl); }
        }
        if ($rows) {
            try {   // payment lines that do not check against TMW, per settlement
                $lo = min(array_column($rows, 'PayPeriodEnd')); $hi = max(array_column($rows, 'PayPeriodEnd'));
                $st = $pdo->prepare("SELECT v.SettlementID, COUNT(*) AS N FROM dbo.vBrokerPayLineCheck v" . $CF_JOIN . " WHERE v.[Pay Period End] >= :a AND v.[Pay Period End] <= :b AND " . $CF_STATUS . " NOT IN ('OK', 'No order') GROUP BY v.SettlementID");
                $st->execute([':a' => $lo, ':b' => $hi]);
                foreach ($st->fetchAll() as $r) $flag[(int)$r['SettlementID']] = (int)$r['N'];
            } catch (Throwable $e2) {}
            try { $con = broker_contract_checks($pdo, $lo, $hi) ?? []; } catch (Throwable $eCn) { error_log('broker contract check: ' . $eCn->getMessage()); }
            if (user_can_access_page('fuel-broker-pay-fuel')) {   // fuel bought but not on the pay sheet (or the other way round)
                try { foreach (array_unique(array_column($rows, 'PayPeriodEnd')) as $pe) $fuelFlag += bp_fuel_flags($pdo, $pe); } catch (Throwable $e5) {}
            }
        }
    }
} catch (Throwable $e) {
    $err = 'The broker pay tables could not be read -- has the broker pay import (Task 23) been set up, and SELECT granted to report_ro? ' . safe_err($e);
}

// Deleted tab: sheets deleted with Compare pay sheets (moved to the ...Deleted tables, sql/106; they can be restored), then the ones deleted before that, which only the Task 23 log remembers.
$deleted = [];
if ($tab === 'deleted') {
    try {
        $have = [];
        try {
            foreach ($pdo->query("SELECT SettlementID, CONVERT(varchar(10), PayPeriodEnd, 23) AS PP, LTRIM(RTRIM(Unit)) AS Unit, DriverName, NetPay, PaymentLines, SourceFile, CONVERT(varchar(16), DeletedAt, 120) AS DeletedAt, DeletedBy, DeleteReason
                                  FROM dbo.BrokerPaySettlementDeleted ORDER BY DeletedAt DESC, SettlementID DESC")->fetchAll() as $r) {
                $deleted[] = ['At' => $r['DeletedAt'], 'ID' => (int)$r['SettlementID'], 'Unit' => $r['Unit'], 'PP' => $r['PP'], 'Driver' => $r['DriverName'], 'Net' => (float)$r['NetPay'], 'Lines' => $r['PaymentLines'], 'File' => $r['SourceFile'], 'By' => $r['DeletedBy'], 'Reason' => $r['DeleteReason'], 'Restorable' => true];
                $have[$r['PP'] . '|' . $r['Unit']] = true;
            }
        } catch (Throwable $eAr) {}
        foreach ($pdo->query("SELECT CONVERT(varchar(10), PayPeriodEnd, 23) AS PP, LTRIM(RTRIM(Unit)) AS Unit FROM dbo.BrokerPaySettlement")->fetchAll() as $r) $have[$r['PP'] . '|' . $r['Unit']] = true;
        foreach (bp_deleted_sheets($pdo, 500) as $d) { if (!isset($d['Raw']) && isset($have[$d['PP'] . '|' . $d['Unit']])) continue; $deleted[] = $d; }   // deleted before sql/106, and not back in the pay data since
    } catch (Throwable $eD) { $err = 'The deleted pay sheets could not be read (report_ro needs SELECT on dbo.TaskExecutionLog): ' . safe_err($eD); }
}

$breadcrumb = '<a href="' . BASE_URL . '/payroll/">Payroll</a> / ' . ($set ? '<a href="' . BASE_URL . '/payroll/brokers/?period=' . h($set['PayPeriodEnd']) . '">Broker Pay</a> / Unit ' . h($set['Unit']) : 'Broker Pay');
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/payroll-shell.php';
payroll_shell_start('payroll-brokers');
$self = BASE_URL . '/payroll/brokers/'; $ctl = '';
if (!$set && $tab !== 'deleted') { ob_start(); if ($tab === 'period') {   // the filters sit in the page header, as on Driver Pay
    $yrs = array_values(array_unique(array_map(fn($x) => (int)substr($x['P'], 0, 4), $periods))); $mn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    $keys = array_values(array_column($periods, 'P')); $pi = array_search($period, $keys, true); ?>
<div class="dbx-ctl dp-ctl" id="bpCtl">
<select id="fY" class="month-select" title="Year"><option value="">All years</option><?php foreach ($yrs as $y): ?><option value="<?= $y ?>"<?= $y === $fy ? ' selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select>
<select id="fM" class="month-select" title="Month"><option value="">All months</option><?php foreach ($mn as $i => $n): ?><option value="<?= $i + 1 ?>"<?= $i + 1 === $fm ? ' selected' : '' ?>><?= h($n) ?></option><?php endforeach; ?></select>
<select id="fP" class="month-select" title="Pay period"><option value="">All periods<?= ($fy || $fm) ? ' in range' : '' ?></option><?php foreach ($periodsIn as $p): ?><option value="<?= h($p['P']) ?>"<?= $p['P'] === $period ? ' selected' : '' ?>><?= h($p['P']) ?> (paid <?= h($p['PayDate']) ?>)</option><?php endforeach; ?></select>
<?php foreach ([['&lsaquo;', 'Previous pay period', $pi !== false ? ($keys[$pi + 1] ?? '') : ''], ['&rsaquo;', 'Next pay period', $pi ? $keys[$pi - 1] : '']] as [$sym, $ttl, $to]): ?><button type="button" class="bp-pp" data-p="<?= h($to) ?>"<?= $to === '' ? ' disabled' : '' ?> title="<?= h($to !== '' ? $ttl . ': ' . bp_date($to) : ($pi === false ? 'Choose a pay period first' : 'No ' . strtolower($ttl))) ?>" aria-label="<?= h($ttl) ?>"><?= $sym ?></button><?php endforeach; ?>
<span hidden><select id="fTm"><option value="">All</option></select><select id="fCo"><option value="">All</option></select><select id="fSt"><option value="">All</option></select></span>   <?php /* chosen in the summary tiles */ ?>
<input type="text" id="fQ" class="text-input" style="width:140px" title="Search" placeholder="unit, company, driver" value="<?= h($pick['q']) ?>">
</div>
<?php } else { ?>
<form method="get" id="bpForm" class="dbx-ctl dp-ctl"><input type="hidden" name="tab" value="review">
<select class="month-select" name="rp" title="Pay period"><option value="">All periods</option><?php foreach ($periods as $p): ?><option value="<?= h($p['P']) ?>"<?= $p['P'] === $revPeriod ? ' selected' : '' ?>><?= h($p['P']) ?></option><?php endforeach; ?></select>
<?php if ($terms): ?><select class="month-select" name="tm" title="Terminal"><option value="">All terminals</option><?php foreach ($terms as $v): ?><option value="<?= h($v) ?>"<?= $v === $revTerm ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select><?php endif; ?>
<select class="month-select" name="status" title="Status"><option value="">All to review</option><?php foreach (array_merge(['Not in TMW', 'Paid more than once', 'Different tractor', 'No order'], $hasConf ? ['Confirmed OK'] : []) as $v): ?><option value="<?= h($v) ?>"<?= $v === $statusF ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select>
<input type="text" id="fQ" class="text-input" style="width:140px" title="Search" placeholder="unit, driver, order"><noscript><button type="submit">Show</button></noscript>
</form>
<?php } $ctl = ob_get_clean(); }
if ($set) { ob_start(); ?>
<div class="bp-top"><!-- the arrows and Mark correct use the empty side of the page header -->
    <div class="bp-nav" aria-label="Same unit, other pay period"><small title="Same unit, previous / next pay period">Period</small><?php foreach (['prev' => ['&lsaquo;', 'Previous pay period'], 'next' => ['&rsaquo;', 'Next pay period']] as $k => $lbl): $t = $nav[$k]; ?>
        <?php if ($t): ?><a href="<?= h($self) ?>?id=<?= (int)$t['SettlementID'] ?>" id="bpNav<?= $k ?>" title="<?= h($lbl[1]) ?>: <?= h(date('M j, Y', strtotime($t['PE']))) ?>"><?= $lbl[0] ?></a><?php else: ?><span title="<?= h($lbl[1]) ?>: none" aria-disabled="true"><?= $lbl[0] ?></span><?php endif; ?>
    <?php endforeach; ?></div>
    <?php if ($dnav['n'] > 1): ?><div class="bp-nav" aria-label="Other drivers, same pay period"><small title="Other drivers paid in this pay period"><?= (int)$dnav['pos'] ?> of <?= (int)$dnav['n'] ?> drivers</small><?php foreach (['prev' => ['&lsaquo;', 'Previous driver'], 'next' => ['&rsaquo;', 'Next driver']] as $k => $lbl): $t = $dnav[$k]; ?>
        <?php if ($t): ?><a href="<?= h($self) ?>?id=<?= (int)$t['SettlementID'] ?>" id="bpDrv<?= $k ?>" title="<?= h($lbl[1]) ?>: Unit <?= h(trim((string)$t['Unit'])) ?>, <?= h($t['DriverName']) ?>"><?= $lbl[0] ?></a><?php else: ?><span title="<?= h($lbl[1]) ?>: none" aria-disabled="true"><?= $lbl[0] ?></span><?php endif; ?>
    <?php endforeach; ?></div><?php endif; ?>
<?php if ($canCmp): $okCf = null; $okReady = false;   // mark this pay sheet correct (the same mark as on Compare Pay Sheets; it also confirms the sheet's duplicate order lines)
    try { $st = $pdo->prepare("SELECT Note, ConfirmedBy, CONVERT(varchar(16), ConfirmedAt, 120) AS At FROM dbo.BrokerPayRepeatConfirm WHERE PayPeriodEnd = CAST(:p AS date) AND LTRIM(RTRIM(Unit)) = :u"); $st->execute([':p' => $set['PayPeriodEnd'], ':u' => trim((string)$set['Unit'])]); $okCf = $st->fetch() ?: null; $okReady = true; } catch (Throwable $eOk) {} ?>
<div class="bp-ok" id="bpOk">
<?php if ($okCf): ?><span class="pill pill-success" title="<?= h(($okCf['Note'] ?? '') . ' - ' . $okCf['ConfirmedBy'] . ', ' . $okCf['At']) ?>"><span class="pill-dot" aria-hidden="true"></span>Correct</span><button type="button" id="bpOkUndo" title="Put this pay sheet back on the list to review">Undo</button>
<?php elseif ($okReady): ?><button type="button" id="bpOkOpen" title="Mark this pay sheet, and its duplicate order lines, as correct">Mark correct</button><span id="bpOkForm" hidden><input type="text" id="bpOkNote" maxlength="200" placeholder="Why it is correct"><button type="button" id="bpOkMark" disabled>Save</button><button type="button" id="bpOkCancel">Cancel</button></span>
<?php else: ?><span class="dim" title="Marking a pay sheet correct needs sql/105">Correct: needs sql/105</span><?php endif; ?>
<a class="bp-link" href="<?= h($self) ?>compare.php?ids=<?= (int)$set['SettlementID'] ?>" title="Compare this pay sheet with others, mark correct or delete">Compare &rsaquo;</a><span class="dim" id="bpOkMsg"></span></div>
<script>
(function () {
  var id = <?= (int)$set['SettlementID'] ?>, note = document.getElementById("bpOkNote"), mark = document.getElementById("bpOkMark"), undo = document.getElementById("bpOkUndo"), msg = document.getElementById("bpOkMsg");
  function post(body) {
    msg.textContent = "Saving\u2026";
    fetch("repeat-confirm.php", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: body })
      .then(function (r) { return r.json(); }).then(function (j) { if (j.success) location.reload(); else msg.textContent = j.error || "Not saved"; }).catch(function () { msg.textContent = "Could not reach the server"; });
  }
  var open = document.getElementById("bpOkOpen"), form = document.getElementById("bpOkForm"), cancel = document.getElementById("bpOkCancel");
  if (open) open.addEventListener("click", function () { open.hidden = true; form.hidden = false; note.focus(); });
  if (cancel) cancel.addEventListener("click", function () { form.hidden = true; open.hidden = false; note.value = ""; mark.disabled = true; });
  if (note) { note.addEventListener("input", function () { mark.disabled = note.value.trim() === ""; }); note.addEventListener("keydown", function (e) { if (e.key === "Enter" && !mark.disabled) mark.click(); }); }
  if (mark) mark.addEventListener("click", function () { post("action=confirm&id=" + id + "&note=" + encodeURIComponent(note.value.trim())); });
  if (undo) undo.addEventListener("click", function () { if (window.confirm("Put this pay sheet back on the list to review? Lines confirmed with it are taken back too.")) post("action=undo&id=" + id); });
})();
</script>
<?php endif; ?>
</div>
<?php $ctl = ob_get_clean(); }
payroll_shell_head('Broker Pay', $ctl);
if ($set) echo '<div class="fx-card">';
?>
<style>
.page { max-width: none; }
.bp-del td { color: var(--ink-soft); background: rgba(128,128,128,.10); }
.bp-del td.bad, .bp-table .bp-del td.bad { color: var(--ink-soft) !important; }
.dim { color: var(--ink-soft); }
.sd-bar { display: flex; flex-wrap: wrap; gap: 8px 14px; align-items: flex-end; margin: 0 0 8px; font-size: 13px; }
.sd-bar label { display: flex; flex-direction: column; gap: 2px; font-size: 11px; color: var(--ink-soft); }
.sd-bar select, .sd-bar input { font: inherit; font-size: 13px; padding: 4px 8px; height: 30px; box-sizing: border-box; color: var(--ink); }
/* Filter band and counts bar: the shared report look (navy header band, labelled control groups, stat bar), so the colour themes (includes/theme.php) restyle them like Driver Pay Check */
/* one-row controls in the filter boxes are 24px high, so a box is 49, 76 or 103px (UI standard) */
.stat-bar { display: flex; flex-wrap: wrap; background: #efece2; border-bottom: 1px solid #dfe4ec; margin: 0 0 10px; font-family: 'Helvetica Neue', Arial, sans-serif; }
.stat-bar .stat { padding: 6px 16px; border-right: 1px solid #dfe4ec; min-width: 96px; }
.stat-bar .k { display: block; font-size: 9px; text-transform: uppercase; letter-spacing: .05em; color: #6b7686; white-space: nowrap; }
.stat-bar .v { display: block; font-size: 15px; font-weight: 700; color: #12233d; font-family: 'Iowan Old Style', Georgia, serif; white-space: nowrap; }
.stat-bar .v.flag { color: #c1443f; }
.sd-tabs { display: flex; gap: 4px; margin: 0 0 8px; border-bottom: 1px solid var(--line); }
.sd-tabs a { font-size: 14px; font-weight: 600; padding: 5px 14px; border: 1px solid transparent; border-bottom: none; color: var(--ink-soft); text-decoration: none; margin-bottom: -1px; }
.sd-tabs a.on { background: var(--panel); border-color: var(--line); color: var(--ink); }
.sd-cards { display: flex; flex-wrap: wrap; gap: 4px 26px; margin: 0 0 10px; }
.sd-cards b { display: block; font-size: 10px; font-weight: 600; color: var(--ink-soft); text-transform: uppercase; letter-spacing: .04em; }
.sd-cards span { font-size: 16px; font-weight: 600; font-variant-numeric: tabular-nums; }
.bp-table th, .bp-table td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; }
.bp-table th { padding: 5px 8px; cursor: pointer; user-select: none; }
.bp-table th:hover { text-decoration: underline; }
.bp-table th.s-asc::after { content: " \25B2"; font-size: 9px; } .bp-table th.s-desc::after { content: " \25BC"; font-size: 9px; }
.bp-table td.num, .bp-table th.num { text-align: right; font-family: var(--font-mono); }
.bp-table td.bad { color: var(--fail); font-weight: 600; }
.bp-table td.warn { color: var(--nodata); font-weight: 600; }
.bp-fill { overflow: auto; max-height: calc(100vh - 150px); border-bottom: 1px solid var(--line); }
.bp-fill thead th { position: sticky; top: 0; z-index: 3; background: var(--paper); box-shadow: 0 1px 0 var(--ink); }
.bp-fill thead tr.bp-tot-h th { top: 30px; font-weight: 700; border-top: 2px solid var(--ink); cursor: default; text-transform: none; letter-spacing: 0; font-size: 14px; color: var(--ink); }
.bp-fill thead tr.bp-tot-h th:hover { text-decoration: none; }
.bp-table thead tr.bp-tot-h th.bad { color: var(--fail); }
.bp-table tr.bp-total td { font-weight: 700; border-top: 2px solid var(--ink); }
.bp-table .pill { padding: 1px 8px 1px 6px; font-size: 12px; }
.bp-link { color: var(--accent); font-weight: 600; text-decoration: none; }
.bp-strip { display: flex; flex-wrap: wrap; align-items: stretch; gap: 4px 11px; background: var(--panel); border: 1px solid var(--line); padding: 6px 12px; margin: 0 0 8px; position: sticky; top: 44px; z-index: 20; box-shadow: 0 2px 4px rgba(0,0,0,.06); }
.fx-fit .bp-strip { top: 0 !important; }   /* the card scrolls, not the page: 44px left a gap and covered the headings below */
@media (max-width: 1700px) { .bp-strip { gap: 4px 9px; padding: 6px 8px; } .bp-strip .bp-sep { padding-left: 9px; } .bp-strip .bp-who { padding-right: 10px; } }
body:has(.bp-strip) .topbar, body:has(.bp-fill) .topbar { position: sticky; top: 0; z-index: 30; }
.bp-strip > div { display: flex; flex-direction: column; justify-content: center; align-items: flex-start; min-width: 0; padding: 0; }
.bp-strip b { display: block; font-size: 9px; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: var(--ink-soft); white-space: nowrap; line-height: 1.2; }
.bp-strip span { font-size: 13px; font-weight: 600; font-variant-numeric: tabular-nums; white-space: nowrap; line-height: 1.3; }
.bp-strip .bp-who { flex-direction: row; align-items: center; gap: 8px; padding-right: 16px; border-right: 1px solid var(--line); }
.bp-strip .bp-who span { font-size: 18px; font-weight: 700; } .bp-strip .bp-who em { font-style: normal; font-size: 12px; font-weight: 600; color: var(--ink-soft); }
.bp-nav a, .bp-nav span { display: inline-flex; align-items: center; justify-content: center; width: 26px; height: 30px; font-size: 22px; line-height: 1; border: 1px solid var(--line); background: var(--paper); color: var(--ink); text-decoration: none; }
.bp-step { display: flex; gap: 4px; align-self: flex-end; }
.bp-nav small { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--ink-soft); margin-right: 4px; white-space: nowrap; }
.bp-first { align-self: flex-end; height: 30px; display: inline-flex; align-items: center; padding: 0 10px; border: 1px solid var(--line); background: var(--paper); color: var(--ink); text-decoration: none; font-size: 13px; font-weight: 600; white-space: nowrap; }
.bp-first:hover { border-color: var(--ink); }
.bp-nav a:hover { border-color: var(--ink); } .bp-nav span { color: var(--ink-soft); opacity: .4; }
.bp-strip .bp-sep { border-left: 1px solid var(--line); padding-left: 11px; }
.bp-strip .bp-net span { font-weight: 800; } .bp-strip .bp-net.neg span { color: var(--fail); }
#bpFuel { width: auto; min-width: 760px; }
.bp-two.bp-fuel2 { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); }
.bp-two.bp-top3 { grid-template-columns: minmax(0, 1fr) minmax(0, .5fr) minmax(0, 1.65fr); gap: 4px 22px; }   /* deductions, earnings and the contract check share one row */
.bp-top3 .bp-table th, .bp-top3 .bp-table td { padding-left: 6px; padding-right: 6px; }
@media (max-width: 1100px) { .bp-two.bp-top3 { grid-template-columns: minmax(0, 1fr); } }
.bp-h label { text-transform: none; letter-spacing: 0; font-weight: 400; margin-left: 14px; cursor: pointer; } .bp-h label input { margin: 0 4px 0 0; vertical-align: -1px; }
#bpLines th, #bpLines td { padding-left: 4px; padding-right: 4px; } #bpLines td.bp-cut { max-width: 125px; overflow: hidden; text-overflow: ellipsis; } #bpLines td.bp-cut.bp-nt { max-width: 165px; }
.bp-table.bp-only tbody tr:not(.bp-look) { display: none; }
.bp-fuel2 > div { overflow-x: auto; }
.bp-fuel2 #bpFuel { width: 100%; min-width: 0; }
.bp-table td.bp-else { color: #2a6fb0; font-weight: 600; }
.bp-table tr.bp-one td { background: rgba(214, 160, 40, .14); }
.bp-fuelsum { font-size: 13px; margin: 6px 0 0; } .bp-fuelsum .bad { color: var(--fail); font-weight: 600; } .bp-fuelsum .dim { color: var(--ink-soft); }
.bp-h { cursor: pointer; user-select: none; font-size: 13px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--ink-soft); margin: 14px 0 4px; border-bottom: 1px solid var(--line); padding-bottom: 2px; }
.bp-two { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 4px 28px; align-items: start; }
.bp-two .bp-table { width: 100%; }
@media (max-width: 1100px) { .bp-two { grid-template-columns: minmax(0, 1fr); } }
.bp-h::before { content: '\25BE'; display: inline-block; width: 14px; font-size: 12px; transition: transform .12s; }
.bp-h.shut::before { transform: rotate(-90deg); }
.bp-h:hover { color: var(--ink); }
.bp-table td.bp-red { background: #f5b8b2; color: #7a0f08; font-weight: 700; }
.bp-hide { display: none !important; }
.bp-top { display: flex; align-items: center; gap: 14px; flex: 1000 1 auto; min-width: 0; margin-left: 2px; } .bp-top .bp-ok { display: flex; align-items: center; gap: 8px; margin-left: auto; white-space: nowrap; font-size: 12px; }
.bp-top .bp-nav { display: flex; gap: 4px; align-items: center; padding-left: 14px; border-left: 1px solid var(--line); }
.bp-table th.bp-cfc, .bp-table td.bp-cfc { padding-left: 2px; padding-right: 2px; text-align: center; width: 44px; }
.bp-ok button, .bp-ok input { font: inherit; font-size: 12px; height: 26px; box-sizing: border-box; padding: 0 10px; }
.bp-ok input { width: 200px; padding: 0 8px; } .bp-ok [hidden] { display: none !important; } .bp-ok #bpOkForm { display: inline-flex; gap: 6px; align-items: center; }
.bp-ok .pill { font-size: 11px; }
.bp-note { font-size: 12px; color: var(--ink-soft); margin: 6px 0 0; max-width: 900px; }
/* the pills look as on Driver Pay: soft colour, no dot */
.dc-main .pill { display: inline-block; font-size: 11px; font-weight: 600; line-height: 1.25; padding: 1px 10px; border-radius: 10px; border: 0; white-space: nowrap; background: #e6e8ec; color: #5b6472; } .dc-main .pill .pill-dot { display: none; }
.dc-main .pill-success { background: #dcefe3; color: #1f6b3a; } .dc-main .pill-failed { background: #fbe3e1; color: #a3231d; } .dc-main .pill-nodata { background: #fdf0d5; color: #8a5a00; }
</style>
<?php if (!$set): ?>
<style>
  /* the Driver Pay layout (payroll/driver-pay/index.php): filters in the page header, cards, three summary tiles, then the list */
  .dbx-head .dbx-ctl{flex-wrap:nowrap; gap:5px; min-width:0; align-items:center; margin:0;} .dbx-head .dbx-ctl > *{min-width:0; flex:0 1 auto; max-width:128px; font-size:12px !important;} .dbx-head .dbx-ctl select, .dbx-head .dbx-ctl input{height:26px !important; box-sizing:border-box !important; padding:2px 4px !important;}
  .dbx-head .dbx-ctl input#fQ{background:#fff !important; color:var(--ink,#1b2430) !important; border:1px solid #c9d1de !important; border-radius:6px !important; font:inherit; font-size:12px !important; padding:2px 8px !important; width:140px;} .dbx-head .dbx-ctl input#fQ::placeholder{color:#8a93a3;}
  .bp-pp{flex:none !important; width:26px; height:26px; padding:0; border:1px solid #c9d1de; border-radius:6px; background:#fff; color:var(--accent,#2b5d8a); font-size:17px !important; line-height:1; cursor:pointer;} .bp-pp:hover:not(:disabled){background:#eef4fc;} .bp-pp:disabled{opacity:.4; cursor:default;}
  #stats{display:grid !important; grid-template-columns:repeat(auto-fit,minmax(110px,1fr)); gap:6px !important; background:none !important; border:0 !important; margin:0 !important; padding:0 !important; height:auto !important; min-height:0 !important;}
  #stats .stat{display:block !important; box-sizing:border-box !important; background:#fff !important; border:1px solid var(--line,#e1e6ef) !important; border-top:3px solid #cfd7e4 !important; border-radius:8px !important; box-shadow:0 1px 3px rgba(20,40,70,.08) !important; padding:3px 8px 4px !important; min-width:0 !important; height:auto !important; min-height:0 !important; flex:none !important;}
  #stats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; overflow:hidden; text-overflow:ellipsis;} #stats .stat .v{font-size:16px !important; font-family:inherit !important;} #stats .stat .v.flag{color:#b23a2e;}
  .dp-tiles{display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:6px; flex:none;} .dp-tiles > .fx-card{flex:none !important;} .dp-sumcard{padding:2px 12px 8px !important; height:210px; overflow:auto !important; min-height:0;} .dp-sumcard thead th{position:sticky; top:0; z-index:2;}
  .dp-sh{height:20px; line-height:20px; font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:var(--ink-soft); margin:6px 0 2px;} .dp-sum{width:100%;} .dp-sum td:first-child{max-width:150px; overflow:hidden; text-overflow:ellipsis;} .dp-sum tr.dp-all td{border-bottom:1px solid var(--line,#e1e6ef); font-weight:700;}
  .dp-sum th,.dp-sum td{padding:2px 8px; font-size:12.5px; white-space:nowrap; text-align:left;} .dp-sum th{cursor:pointer; user-select:none;} .dp-sum td.n,.dp-sum th.n{text-align:right; font-variant-numeric:tabular-nums;} .dp-sum td.bad{color:#b3261e; font-weight:700;} .dp-sum tbody tr{cursor:pointer;} .dp-sum tbody tr:hover td{background:#f1f5fb;} .dp-sum tbody tr.on td{background:#e4eefb; font-weight:700;}
  .dp-sum th.sorted::after{content:' \25B2'; font-size:9px;} .dp-sum th.sorted.desc::after{content:' \25BC';}
  .dp-main{padding:0 !important; overflow:auto !important; min-height:0;} .dp-main .table-wrap{padding:0 12px 12px;} .dp-main thead th{position:sticky; top:0; z-index:2;} .dp-main .bp-note{padding:0 12px 10px; margin:0;}
  .dp-bar{display:flex; align-items:center; flex-wrap:wrap; gap:4px 8px; font-size:13px; line-height:20px; color:var(--navy,#0e1a2e); min-height:26px; padding:6px 12px 0; margin:0 0 4px;} .dp-bar .dim{font-size:12px; color:var(--ink-soft);} .dp-bar .sd-tabs{margin:0; border:0; gap:2px;} .dp-bar .sd-tabs a{font-size:13px; padding:2px 10px; border:0; border-radius:6px; margin:0;} .dp-bar .sd-tabs a.on{background:#e4eefb; color:var(--navy,#0e1a2e);}
  .dp-bar .sp1{flex:1;} .dp-bar label{display:flex; align-items:center; gap:4px; font-size:12px;} .dp-bar label input{margin:0;}
  .fs-xb{font:inherit; font-size:11px; font-weight:600; padding:1px 8px; border:1px solid var(--line,#e1e6ef); border-radius:6px; background:var(--panel,#fff); color:var(--accent,#2b5d8a); cursor:pointer; text-decoration:none;} .fs-xb:hover:not(:disabled){background:#eef4fc;} .fs-xb:disabled{opacity:.5; cursor:default;}
  .dp-main table{width:100%;} .dp-main th, .dp-main td{padding:3px 7px !important; line-height:1.25; vertical-align:middle;} .dp-main th{padding:5px 7px !important; text-align:left;} .dp-main th.num, .dp-main td.num{font-family:inherit !important; font-size:inherit; text-align:right; font-variant-numeric:tabular-nums; white-space:nowrap;} .dp-main input.cpPick{margin:0; vertical-align:middle;}
  #bpPeriodTable td{white-space:nowrap;} #bpPeriodTable .pc-p{font-size:11px; line-height:1.25; padding:1px 10px;} #bpPeriodTable td.tr{max-width:165px; overflow:hidden; text-overflow:ellipsis;} #bpPeriodTable .muted{color:#7a8594; font-size:12px;} #bpPeriodTable td a.st{text-decoration:none;}
  @media (max-width: 1100px) { .dp-tiles{grid-template-columns:minmax(0,1fr);} .dbx-head .dbx-ctl{flex-wrap:wrap;} }
</style>
<?php endif; ?>
<?php if ($set): ?><div class="pp-full"></div><?php endif; ?>

<?php if ($err !== ''): ?><?= $set ? '<p class="empty">' . h($err) . '</p>' : '<div class="load-error" style="flex:none">' . h($err) . '</div>' ?><?php endif; ?>

<?php if ($set): $net = (float)$set['NetPay']; ?>
<div class="bp-strip" id="bpStrip">
    <div class="bp-who"><span>Unit <?= h($set['Unit']) ?></span><em><?= h($set['CompanyName']) ?></em></div>
    <div><b>Driver</b><span><?= h($set['DriverName']) ?></span></div>
    <div><b>Workbook</b><span style="font-weight:400"><?= bp_workbook_html($set['SourceFile'] ?? '', true) ?></span></div>
    <div><b>Pay period / paid</b><span><?= h(date('M j', strtotime(!empty($fchk['start']) ? $fchk['start'] : $set['PayPeriodEnd'] . ' -14 days'))) ?> - <?= h(date('M j, Y', strtotime($set['PayPeriodEnd']))) ?> <span style="font-weight:400;color:var(--ink-soft)">/ <?= h(date('M j', strtotime($set['PayDate']))) ?></span></span></div>
    <div class="bp-sep"><b>Earnings</b><span><?= h(bp_money($set['TotalEarnings'])) ?></span></div>
    <div><b>Deductions</b><span<?= $carriedTot != 0.0 ? ' title="' . h('Without ' . bp_money($carriedTot) . ' carried forward to the next pay') . '"' : '' ?>><?= h(bp_money($set['Deductions'])) ?></span></div>
    <div class="bp-net<?= $net < 0 ? ' neg' : '' ?>"><b>Net pay</b><span><?= h(bp_money($net)) ?></span></div>
    <div><b>Holdback</b><span><?= h(bp_money($set['HoldbackBalance'])) ?></span></div>
    <div><b>Loads</b><span><?= (int)$set['PaymentLines'] ?></span></div>
<?php $defAmt = 0.0; foreach ($items as $it) if ($it['ItemType'] === 'Deduction' && $it['Category'] === 'DEF' && empty($it['Carried'])) $defAmt += (float)$it['Amount']; ?>
</div>
<script>
(function () { var t = document.querySelector(".topbar"), s = document.getElementById("bpStrip"); if (t && s) { var f = function () { s.style.top = t.offsetHeight + "px"; }; f(); window.addEventListener("resize", f); } })();
</script>

<?php $fuelHtml = '';   // the fuel table is drawn first so the Deductions above it can show the same red for fuel that does not agree
if ($fchk && empty($fchk['error'])) { ob_start(); bp_fuel_aligned($fuel, $fchk['rec'], false, false, array_values(array_filter($items, fn($it) => $it['ItemType'] === 'Deduction' && in_array($it['Category'], ['Fuel', 'DEF'], true) && empty($it['Carried']))), false, '', false, user_can_access_page('fuel-broker-pay-fuel')); $fuelHtml = ob_get_clean(); }
$vd = bp_fuel_verdict();
$fuelRates = []; foreach (['yard' => $set['FuelYardPrice'], 'road' => $set['FuelRoadPrice'] ?? $set['FuelPricePerLitre'], 'DEF' => ((float)$set['DEFLitres'] > 0 && $defAmt > 0) ? $defAmt / (float)$set['DEFLitres'] : null] as $k => $v) if ($v !== null) $fuelRates[] = $k . ' $' . number_format((float)$v, 4);
$fuelRates = $fuelRates ? ' <span class="dim" style="text-transform:none;letter-spacing:0;font-weight:400" title="Prices per litre on the pay sheet. DEF is the DEF deducted (before HST) divided by the DEF litres">(pay sheet, per litre: ' . h(implode(', ', $fuelRates)) . ')</span>' : ''; ?>
<?php $bpItems = function (string $ty, string $label) use ($items, $vd, $canCmp, $carryReady) { $cf = $ty === 'Deduction' && $canCmp && $carryReady; $sub = array_values(array_filter($items, fn($r) => $r['ItemType'] === $ty && (abs((float)$r['Amount']) >= 0.005 || abs((float)$r['HST']) >= 0.005 || abs((float)$r['Total']) >= 0.005))); ?>
<div class="bp-h" data-grp="ed"><?= h($label) ?></div>
<?php if (!$sub): ?><p class="dim" style="margin:2px 0">None.</p><?php else: $ta = $th = $tt = 0.0; ?>
<table class="report-table bp-table"><thead><tr><th data-nosort>Item</th><?php if ($cf): ?><th class="bp-cfc" data-nosort title="Carried forward: the deduction was only a note to take it on the next pay">CF</th><?php endif; ?><th data-nosort>Category</th><th class="num" data-nosort>Amount</th><th class="num" data-nosort>HST</th><th class="num" data-nosort>Total</th></tr></thead><tbody>
<?php $cfA = $cfT = 0.0; foreach ($sub as $r): $isC = !empty($r['Carried']); if ($isC) { $cfA += (float)$r['Amount']; $cfT += (float)$r['Total']; } else { $ta += (float)$r['Amount']; $th += (float)$r['HST']; $tt += (float)$r['Total']; }
    $rd = ($ty === 'Deduction' && !$isC && (($r['Category'] === 'Fuel' && $vd['fuelBad']) || ($r['Category'] === 'DEF' && $vd['defBad']))) ? ' bp-red' : ''; ?>
    <tr<?= $isC ? ' class="bp-carried"' : '' ?>><td><?= h($r['Item']) ?><?php if ($isC): ?> <span class="pill pill-nodata" title="<?= h(trim((string)($r['Carried']['Note'] ?? '') . ' - ' . $r['Carried']['CreatedBy'] . ', ' . $r['Carried']['At'], ' -')) ?>"><span class="pill-dot" aria-hidden="true"></span>Carried forward</span><?php endif; ?></td><?php if ($cf): ?><td class="bp-cfc"><?php if ($isC): ?><button type="button" class="bp-cf-undo" data-item="<?= (int)$r['ItemID'] ?>">Undo</button><?php elseif (!empty($r['ItemID'])): ?><button type="button" class="bp-cf" data-item="<?= (int)$r['ItemID'] ?>" title="Carried forward: this deduction was only a note to take it on the next pay (nothing was deducted on this one)">CF</button><?php endif; ?></td><?php endif; ?><td class="dim"><?= h($r['Category']) ?></td><td class="num<?= $rd ?>"><?= h(bp_money($r['Amount'])) ?></td><td class="num"><?= h(bp_money($r['HST'], true)) ?></td><td class="num<?= $rd ?>"><?= h(bp_money($r['Total'])) ?></td></tr>
<?php endforeach; ?>
    <tr class="bp-total"><td>Total</td><?php if ($cf): ?><td></td><?php endif; ?><td></td><td class="num"><?= h(bp_money($ta)) ?></td><td class="num"><?= h(bp_money($th, true)) ?></td><td class="num"><?= h(bp_money($tt)) ?></td></tr>
<?php if ($cfT != 0.0): ?>    <tr class="bp-carried"><td colspan="<?= $cf ? 5 : 4 ?>" style="text-decoration:none">Carried forward to the next pay (not counted above)</td><td class="num" style="text-decoration:none"><?= h(bp_money($cfT)) ?></td></tr><?php endif; ?>
</tbody></table>
<?php endif; ?>
<?php }; ?>
<style>.bp-carried td { color: var(--ink-soft); text-decoration: line-through; } .bp-carried .pill, .bp-carried button { text-decoration: none; } .bp-cf, .bp-cf-undo { font-size: 10px; padding: 0 5px; cursor: pointer; margin: 0; }</style>
<?php $conU = $con[$id] ?? null; echo bc_css(); ?>
<div class="bp-two bp-fuel2<?= $conU ? ' bp-top3' : '' ?>">
<div>
<?php $bpItems('Deduction', 'Deductions'); ?>
<?php if ($canCmp && $carryReady): ?>
<script>
(function () {   // a deduction that was only a note to take the amount on the next pay: Carried forward leaves it out of Deductions and adds it back to Net pay; Undo takes it back
  function post(body, b) { b.disabled = true;
    fetch("<?= h(BASE_URL) ?>/payroll/brokers/item-carry.php", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: body })
      .then(function (r) { return r.json(); }).then(function (j) { if (j && j.success) location.reload(); else { window.alert((j && j.error) || "Not saved"); b.disabled = false; } }).catch(function () { window.alert("Could not reach the server"); b.disabled = false; }); }
  document.addEventListener("click", function (e) {
    var b = e.target.closest ? e.target.closest(".bp-cf, .bp-cf-undo") : null; if (!b) return;
    var id = encodeURIComponent(b.getAttribute("data-item"));
    if (b.classList.contains("bp-cf")) { var n = window.prompt("This deduction was only a note to take the amount on the next pay (nothing was deducted on this one). It is left out of Deductions and added back to Net pay.\n\nNote (for example: carried to the Oct 24 pay):", ""); if (n === null) return; post("action=carry&item_id=" + id + "&note=" + encodeURIComponent(n), b); }
    else if (window.confirm("Count this deduction on this pay again?")) post("action=uncarry&item_id=" + id, b);
  });
})();
</script>
<?php endif; ?>
</div>
<div>
<div class="bp-h" data-grp="ed">Earnings</div>
<table class="report-table bp-table"><thead><tr><th data-nosort>Item</th><th class="num" data-nosort>Amount</th></tr></thead><tbody>
<?php if (abs((float)$set['CementGross']) >= 0.005): ?>    <tr><td>Cement (revenue share)</td><td class="num"><?= h(bp_money($set['CementGross'])) ?></td></tr><?php endif; ?>
<?php if (abs((float)$set['HourlyPay']) >= 0.005): ?>    <tr><td>Hourly</td><td class="num"><?= h(bp_money($set['HourlyPay'])) ?></td></tr><?php endif; ?>
<?php if (abs((float)$set['BonusPay']) >= 0.005): ?>    <tr><td>Bonus</td><td class="num"><?= h(bp_money($set['BonusPay'])) ?></td></tr><?php endif; ?>
<?php if (abs((float)$set['WeekendPay']) >= 0.005): ?>    <tr><td>Weekend</td><td class="num"><?= h(bp_money($set['WeekendPay'])) ?></td></tr><?php endif; ?>
<?php $earnItems = array_values(array_filter($items, fn($r) => $r['ItemType'] === 'Earning' && (abs((float)$r['Total']) >= 0.005 || abs((float)$r['Amount']) >= 0.005)));
if ($earnItems): foreach ($earnItems as $r): ?>    <tr><td><?= h($r['Item']) ?></td><td class="num"><?= h(bp_money($r['Total'])) ?></td></tr>
<?php endforeach; elseif (abs((float)$set['OtherEarnings']) >= 0.005): ?>    <tr><td>Other</td><td class="num"><?= h(bp_money($set['OtherEarnings'])) ?></td></tr><?php endif; ?>
    <tr class="bp-total"><td>Total</td><td class="num"><?= h(bp_money($set['TotalEarnings'])) ?></td></tr>
</tbody></table>
</div>
<?php if ($conU): ?><div><?php bc_section($conU); ?></div><?php endif; ?>
</div>

<?php if ($fuel || ($fchk && empty($fchk['error']) && $fchk['rec'])): $hasChk = $fchk && empty($fchk['error']);
    $dedFuel = 0.0; foreach ($items as $it) if ($it['ItemType'] === 'Deduction' && $it['Category'] === 'Fuel') $dedFuel += (float)$it['Amount'];
    $shL = 0.0; foreach ($fuel as $r) if ($r['FuelType'] === 'Diesel') $shL += (float)$r['Litres'];
    $rcL = 0.0; $rcC = 0.0; if ($hasChk) foreach ($fchk['rec'] as $r) if (empty($r['def'])) { $rcL += (float)$r['Litres']; $rcC += (float)$r['BrokerCost']; } ?>
<?php if ($hasChk):   // every purchase matched, litres and dollars agree: the section starts closed and its heading gives the result
    $dL = $shL - $rcL; $dD = $dedFuel - $rcC; $fuelOk = abs($dL) <= 0.5 && abs($dD) <= 0.5 && !$vd['fuelBad'] && !$vd['defBad']; $nOne = 0;
    foreach ($fuel as $r) if ($r['FuelType'] === 'Diesel' && ($r['match'] ?? null) === null) $nOne++;
    foreach ($fchk['rec'] as $r) if (empty($r['matched'])) $nOne++;
    if ($nOne) $fuelOk = false; ?>
<div class="bp-h"<?= $fuelOk ? ' data-auto="1"' : '' ?>>Fuel and DEF purchases, <?= h(date('M j', strtotime($fchk['start']))) ?> - <?= h(date('M j', strtotime($set['PayPeriodEnd']))) ?><?= $fuelRates ?> <a href="<?= h(BASE_URL) ?>/fuel/broker-pay-fuel.php?period=<?= h($set['PayPeriodEnd']) ?>&amp;unit=<?= urlencode((string)$set['Unit']) ?>" style="text-transform:none;letter-spacing:0;font-weight:600;margin-left:10px">Fuel check &rarr;</a><?php if ($fuelOk): ?><span class="pc-p pc-ok" style="letter-spacing:0;text-transform:none;margin-left:12px" title="Every purchase is in the fuel records, and the litres and dollars agree. Click the heading to see them">All matched: <?= h(number_format($shL, 1)) ?> L, <?= h(bp_money($dedFuel)) ?></span><?php endif; ?></div>
<?= $fuelHtml ?>
<?php if (round($dL, 1) != 0 || round($dD, 2) != 0): ?>
<p class="bp-fuelsum">Litres: pay sheet <b><?= h(number_format($shL, 1)) ?></b> vs records <b><?= h(number_format($rcL, 1)) ?></b> <span class="<?= abs($dL) > 2 ? 'bad' : 'dim' ?>">(<?= h(($dL < 0 ? '-' : '+') . number_format(abs($dL), 1)) ?> L)</span>
    &nbsp;&middot;&nbsp; Dollars: deducted <b><?= h(bp_money($dedFuel)) ?></b> vs Broker rate <b><?= h(bp_money($rcC)) ?></b> <span class="<?= abs($dD) > 5 ? 'bad' : 'dim' ?>">(<?= h(($dD < 0 ? '-' : '+') . bp_money(abs($dD))) ?>)</span>
<?php if ($dD < -0.5 && $dL < -0.5): ?><br><span class="dim">The deductions add up to the pay sheet fuel. They are short <b><?= h(bp_money(abs($dD))) ?></b> (<?= h(number_format(abs($dL), 1)) ?> L) because fuel purchased in this period is not on the pay sheet.</span><?php endif; ?></p>
<?php endif; ?>
<?php else: ?>
<div class="bp-h">Fuel and DEF purchases<?= $fuelRates ?></div>
<table class="report-table bp-table" id="bpFuel"><thead><tr><th>Type</th><th>Date</th><th>Location</th><th>Vendor</th><th class="num">Yard</th><th class="num">Road</th><th class="num">Litres</th></tr></thead><tbody>
<?php foreach ($fuel as $r): ?>
    <tr><td><?= h($r['FuelType']) ?></td><td data-v="<?= h($r['PurchaseDate']) ?>"><?= h(bp_date($r['PurchaseDate'])) ?></td><td><?= h($r['Location']) ?></td><td><?= h($r['Vendor']) ?></td>
        <td class="num"><?= h(number_format((float)$r['YardQty'], 2)) ?></td><td class="num"><?= h(number_format((float)$r['RoadQty'], 2)) ?></td><td class="num"><?= h(number_format((float)$r['Litres'], 2)) ?></td></tr>
<?php endforeach; ?>
<?php foreach (['Diesel', 'DEF'] as $ft): $ty = $tr = $tl = 0.0; $n = 0; foreach ($fuel as $r) if ($r['FuelType'] === $ft) { $n++; $ty += (float)$r['YardQty']; $tr += (float)$r['RoadQty']; $tl += (float)$r['Litres']; }
    if (!$n) continue; ?>
    <tr class="bp-total"><td colspan="4"><?= h($ft) ?> total</td><td class="num"><?= h(number_format($ty, 2)) ?></td><td class="num"><?= h(number_format($tr, 2)) ?></td><td class="num"><?= h(number_format($tl, 2)) ?></td></tr>
<?php endforeach; ?>
</tbody></table>
<?php endif; ?>
<?php endif; ?>
<?php if ($fchk && !empty($fchk['error'])): ?><p class="dim">The fuel records could not be read: <?= h($fchk['error']) ?></p><?php endif; ?>

<div class="bp-h">Payment lines checked against TMW <span class="dim" style="text-transform:none;letter-spacing:0;font-weight:400">(<?= count($lines) ?> lines, <?= h(bp_money($set['PaymentLinesTotal'])) ?>)</span><label id="bpLookL" hidden><input type="checkbox" id="bpLook">Only lines to look at (<span id="bpLookN"></span>)</label></div>
<?php if (!$lines): ?><p class="dim">No payment lines on this settlement.</p><?php else: ?>
<?php
$tG = $tH = $tB = $tW = $tT = $tRev = $tGRev = $tMi = $tTon = 0.0;
foreach ($lines as $r0) {
    $tG += (float)$r0['Gross']; $tH += (float)$r0['Hourly']; $tB += (float)$r0['Bonus']; $tW += (float)$r0['Weekend']; $tT += (float)$r0['Total'];
    $t0 = bp_tmw_revenue($r0['TmwLH'], $r0['TmwFsc'], (float)($accOf[trim((string)$r0['OrderNumber'])] ?? 0));
    $mi0 = $milesOf[trim((string)$r0['OrderNumber'])] ?? null; $tMi += (float)($mi0['mi'] ?? 0); $tTon += (float)($mi0['t'] ?? 0);
    if ($t0 !== null && $t0 > 0) { $tRev += $t0; $tGRev += (float)$r0['Gross']; }
}
$cLoad = []; foreach ($conU['loads'] ?? [] as $f) $cLoad[$f['key']] = $f; $cMatch = $conU['match'] ?? []; $sC = (bool)($cLoad || $cMatch);   // the contract check of each load, by order and gross
$sTr = $sTt = $sAl = $sNo = false;   // a column shows only when it says something: hourly, bonus and weekend pay, a tractor that is not this unit, a line paid elsewhere, a note
foreach ($lines as $k => $r0) {
    $ln = trim((string)$r0['OrderNumber']) . '|' . number_format((float)$r0['Gross'], 2, '.', ''); $lines[$k]['Key'] = $ln; $lines[$k]['Look'] = (isset($cLoad[$ln]) || (string)$r0['CheckStatus'] !== 'OK');
    if (trim((string)$r0['Tractor']) !== trim((string)$set['Unit'])) $sTr = true;
    if ($r0['InTmw'] && !(int)$r0['TractorMatch']) $sTt = true;
    if ((int)$r0['TimesPaid'] > 1 && bp_real_order($r0['OrderNumber'])) $sAl = true;
    if (trim((string)$r0['Note']) !== '' || !empty($r0['ConfirmID'])) $sNo = true;
}
$any = function (string $c) use ($lines): bool { foreach ($lines as $x) if (abs((float)$x[$c]) >= 0.005) return true; return false; };
$sH = $any('Hourly'); $sB = $any('Bonus'); $sW = $any('Weekend'); $sT = false; foreach ($lines as $x) if (abs((float)$x['Total'] - (float)$x['Gross']) >= 0.005) $sT = true;
$tDiff = ($set['PaymentLinesTotal'] !== null && $set['PaymentLinesTotal'] !== '') ? round($tT - (float)$set['PaymentLinesTotal'], 2) : 0.0;
?>
<div class="table-scroll bp-fill"><table class="report-table bp-table" id="bpLines"><thead><tr>
    <th class="num">#</th><th>Order</th><th>Date</th><th>Time</th><th>From</th><th>To</th><?php if ($sTr): ?><th>Tractor</th><?php endif; ?><th>Trailer</th>
    <th class="num" title="Billed miles on the order in TMW. The truck's trip miles show beside it when they differ">TMW Miles</th><th class="num" title="Total weight on the order in TMW">TMW Tonnes</th>
    <th class="num">Gross</th><?php if ($sC): ?><th class="num" title="What the contract pays: tonnes (the minimum at least) x the rate for the miles">Contract</th><th class="num" title="Gross less the contract">Difference</th><th>Contract Check</th><?php endif; ?><?php if ($sH): ?><th class="num">Hourly</th><?php endif; ?><?php if ($sB): ?><th class="num">Bonus</th><?php endif; ?><?php if ($sW): ?><th class="num">Weekend</th><?php endif; ?><?php if ($sT || $tDiff != 0.0): ?><th class="num">Total</th><?php endif; ?>
    <th>TMW Bill To</th><th>TMW Delivered</th><th class="num"><span title="TMW revenue: line haul + fuel surcharge + accessorials">TMW Revenue</span></th><th class="num" title="Gross paid divided by the order's TMW revenue (line haul + fuel surcharge + accessorials)">Pay % of Rev</th><?php if ($sTt): ?><th>TMW Tractor</th><?php endif; ?><th>Check</th><?php if ($sAl): ?><th title="Where else this order was paid">Also paid on</th><?php endif; ?><?php if ($sNo || $tDiff != 0.0): ?><th>Note</th><?php endif; ?></tr>
    <tr class="bp-tot-h"><th data-nosort colspan="<?= $sTr ? 8 : 7 ?>">Total (<?= count($lines) ?> lines)</th>
    <th class="num" data-nosort><?= $tMi > 0 ? number_format($tMi) : '' ?></th><th class="num" data-nosort><?= $tTon > 0 ? number_format($tTon, 2) : '' ?></th>
    <th class="num" data-nosort><?= h(bp_money($tG)) ?></th><?php if ($sC): $tOff = array_sum(array_map(fn($f) => (float)$f['off'], $cLoad)); ?><th data-nosort></th><th class="num" data-nosort><?= abs($tOff) >= 0.005 ? h(bp_money($tOff)) : '' ?></th><th data-nosort></th><?php endif; ?><?php if ($sH): ?><th class="num" data-nosort><?= h(bp_money($tH)) ?></th><?php endif; ?><?php if ($sB): ?><th class="num" data-nosort><?= h(bp_money($tB)) ?></th><?php endif; ?><?php if ($sW): ?><th class="num" data-nosort><?= h(bp_money($tW)) ?></th><?php endif; ?>
    <?php if ($sT || $tDiff != 0.0): ?><th class="num<?= $tDiff != 0.0 ? ' bad' : '' ?>" data-nosort><?= h(bp_money($tT)) ?></th><?php endif; ?>
    <th data-nosort colspan="2"></th><th class="num" data-nosort><?= $tRev > 0 ? h(bp_money($tRev)) : '' ?></th><th class="num" data-nosort><?= $tRev > 0 ? h(number_format($tGRev / $tRev * 100, 1)) . '%' : '' ?></th>
    <th data-nosort colspan="<?= 1 + ($sTt ? 1 : 0) + ($sAl ? 1 : 0) ?>"></th><?php if ($sNo || $tDiff != 0.0): ?><th data-nosort class="<?= $tDiff != 0.0 ? 'bad' : '' ?>" style="white-space:normal"><?= $tDiff != 0.0 ? h('Lines add to ' . bp_money($tT) . ', the pay sheet says ' . bp_money($set['PaymentLinesTotal']) . ' (' . ($tDiff > 0 ? '+' : '') . number_format($tDiff, 2) . ')') : '' ?></th><?php endif; ?></tr></thead><tbody>
<?php foreach ($lines as $r): ?>
    <tr<?= $r['Look'] ? ' class="bp-look"' : '' ?>><td class="num"><?= h($r['LineNum']) ?></td><td><?= h($r['OrderNumber']) ?></td>
        <td data-v="<?= h(substr((string)$r['OrderDate'], 0, 10)) ?>"><?= h(bp_date($r['OrderDate'], false)) ?></td><td><?= h(bp_time($r['OrderDate'])) ?></td>
        <td><?= h($r['ShipCity']) ?></td><td><?= h($r['ConsCity']) ?></td><?php if ($sTr): ?><td><?= h($r['Tractor']) ?></td><?php endif; ?><td><?= h($r['Trailer']) ?></td><?php $mt = $milesOf[trim((string)$r['OrderNumber'])] ?? null; $mi = $mt['mi'] ?? null; $trip = $mt['trip'] ?? null; $td = $mi !== null && $trip !== null && $trip > 0 && abs($trip - $mi) >= 1; ?>
        <td class="num" data-v="<?= $mi !== null ? $mi : '' ?>"<?= $td ? ' title="' . h(number_format($mi) . ' billed miles, ' . number_format($trip) . ' miles on the truck\'s trip in TMW') . '"' : '' ?>><?= $td ? '<span class="dim">(trip ' . number_format($trip) . ')</span> ' : '' ?><?= $mi !== null ? number_format($mi) : '' ?></td><td class="num"><?= ($mt['t'] ?? 0) > 0 ? number_format($mt['t'], 2) : '' ?></td>
        <td class="num"><?= h(bp_money($r['Gross'], true)) ?></td><?php if ($sC): $ln = $r['Key']; $f = $cLoad[$ln] ?? null; $due = $f ? $f['due'] : ($cMatch[$ln] ?? null); ?><td class="num"<?= $f && $f['rate'] !== null ? ' title="' . h('Contract rate ' . pc_r($f['rate']) . ' a tonne') . '"' : '' ?>><?= $due !== null ? h(bp_money($due)) : '' ?></td><td class="num<?= $f && $f['res'] === 'below' ? ' bad' : '' ?>"><?= $f && $f['off'] !== null ? h(bp_money($f['off'])) : '' ?></td><td data-v="<?= $f ? h(array_search($f['res'], ['below', 'check', 'above'], true) . $f['why']) : ($due !== null ? '9' : '') ?>"><?php if ($f): ?><span class="pc-p pc-<?= h($f['res']) ?>" title="<?= h(PC_LABEL[$f['res']] . ($f['note'] !== '' ? ': ' . $f['note'] : '')) ?>"><?= h(ucfirst($f['why'])) ?></span><?php elseif ($due !== null): ?><span class="pc-p pc-ok">OK</span><?php endif; ?></td><?php endif; ?><?php if ($sH): ?><td class="num"><?= h(bp_money($r['Hourly'], true)) ?></td><?php endif; ?><?php if ($sB): ?><td class="num"><?= h(bp_money($r['Bonus'], true)) ?></td><?php endif; ?><?php if ($sW): ?><td class="num"><?= h(bp_money($r['Weekend'], true)) ?></td><?php endif; ?><?php if ($sT || $tDiff != 0.0): ?><td class="num"><?= h(bp_money($r['Total'])) ?></td><?php endif; ?>
        <td class="bp-cut" title="<?= h($r['BillTo']) ?>"><?= h($r['BillTo']) ?></td><td data-v="<?= h($r['TmwDate']) ?>"><?= h(bp_date($r['TmwDate'], false)) ?></td><?php $acc = (float)($accOf[trim((string)$r['OrderNumber'])] ?? 0); $tr = bp_tmw_revenue($r['TmwLH'], $r['TmwFsc'], $acc); $rev = ($tr !== null && $tr > 0) ? $tr : null; ?>
        <td class="num" data-v="<?= $tr !== null ? round($tr, 2) : '' ?>"<?= $tr !== null ? ' title="' . h('Line haul ' . bp_money($r['TmwLH']) . ' + fuel surcharge ' . bp_money($r['TmwFsc']) . ' + accessorials ' . bp_money($acc)) . '"' : '' ?>><?= $tr !== null ? h(bp_money($tr)) : '' ?></td>
        <td class="num" data-v="<?= $rev ? round((float)$r['Gross'] / $rev * 100, 2) : '' ?>"><?= $rev ? h(number_format((float)$r['Gross'] / $rev * 100, 1)) . '%' : '' ?></td>
        <?php if ($sTt): ?><td class="<?= $r['InTmw'] && !(int)$r['TractorMatch'] ? 'bad' : '' ?>"><?= h($r['TmwTractor']) ?></td><?php endif; ?>
        <td><?= bp_check_cell($r, $hasConf) ?></td><?php if ($sAl): ?><td style="white-space:nowrap"><?= ((int)$r['TimesPaid'] > 1 && bp_real_order($r['OrderNumber'])) ? bp_paid_elsewhere_html($dupAt[trim((string)$r['OrderNumber'])] ?? [], $self, $r['LineID']) : '' ?></td><?php endif; ?><?php if ($sNo || $tDiff != 0.0): ?><td class="dim<?= empty($r['ConfirmID']) ? ' bp-cut bp-nt" title="' . h($r['Note']) . '"' : '" style="white-space:normal;min-width:160px"' ?>><?= h($r['Note']) ?><?= bp_confirm_note($r) ?></td><?php endif; ?></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
<script>
(function () {   // every section heading shrinks / expands what is under it (up to the next heading in the same place); the choice is remembered
  "use strict";
  var KEY = "bpShut", shut = {};
  try { shut = JSON.parse(localStorage.getItem(KEY) || "{}") || {}; } catch (e) { shut = {}; }
  function name(h) { var t = (h.firstChild && h.firstChild.nodeType === 3 ? h.firstChild.nodeValue : h.textContent) || ""; return t.split(/[,(]/)[0].trim(); }
  function body(h) { var out = [], n = h.nextElementSibling; while (n && !n.classList.contains("bp-h")) { if (n.tagName !== "SCRIPT" && n.tagName !== "STYLE") out.push(n); n = n.nextElementSibling; } return out; }
  function apply(h) { var on = h.classList.contains("shut"); body(h).forEach(function (n) { n.classList.toggle("bp-hide", on); }); }
  Array.prototype.forEach.call(document.querySelectorAll(".bp-h"), function (h) {
    var k = h.getAttribute("data-grp") || name(h); h.setAttribute("title", "Click to shrink or expand");
    if (shut[k] || (h.hasAttribute("data-auto") && shut[k] !== 0)) h.classList.add("shut"); apply(h);
    h.addEventListener("click", function (e) {
      if (e.target.closest("a, label")) return;
      var on = !h.classList.contains("shut");
      Array.prototype.forEach.call(document.querySelectorAll(".bp-h"), function (g) { if ((g.getAttribute("data-grp") || name(g)) === k) { g.classList.toggle("shut", on); apply(g); } });
      if (h.hasAttribute("data-auto")) { if (on) delete shut[k]; else shut[k] = 0; } else if (on) shut[k] = 1; else delete shut[k];   // 0: keep a section open that would start closed
      try { localStorage.setItem(KEY, JSON.stringify(shut)); } catch (x) {}
    });
  });
})();
</script>
<?php if ($hasConf && $lines) bp_confirm_dialog(); bp_sort_js(['bpFuel', 'bpLines', 'bpContract']); ?>
<script>
(function () { var t = document.getElementById("bpLines"); if (!t) return; var hd = t.tHead;   // pin the totals row under the heading row whatever its height
  function f() { var y = 0; Array.prototype.forEach.call(hd.rows, function (r) { Array.prototype.forEach.call(r.children, function (c) { c.style.top = y + "px"; }); y += r.offsetHeight; }); }
  f(); window.addEventListener("resize", f); if (document.fonts && document.fonts.ready) document.fonts.ready.then(f); })();
(function () {   // the payment lines take the room left on the screen, so the page itself does not scroll; with too little room left the page scrolls as before
  var t = document.getElementById("bpLines"), w = t && t.closest(".bp-fill"), c = document.querySelector(".fx-stack.fx-fit > .fx-card") || (w && w.closest(".fx-card")); if (!w || !c) return;
  function fit() { w.style.maxHeight = ""; if (window.innerWidth < 1100) return;
    var pad = parseFloat(getComputedStyle(c).paddingBottom) || 0, room = c.clientHeight - pad - 2 - (w.getBoundingClientRect().top - c.getBoundingClientRect().top + c.scrollTop);
    if (room >= 200) w.style.maxHeight = Math.floor(room) + "px"; }
  fit(); window.addEventListener("resize", function () { setTimeout(fit, 0); }); window.addEventListener("load", function () { setTimeout(fit, 0); });
  document.addEventListener("click", function (e) { if (e.target.closest && e.target.closest(".bp-h")) setTimeout(fit, 0); });
  var n = t.querySelectorAll("tr.bp-look").length, l = document.getElementById("bpLookL"), k = document.getElementById("bpLook");
  if (n && n < t.tBodies[0].rows.length) { l.hidden = false; document.getElementById("bpLookN").textContent = n; k.checked = false; k.addEventListener("change", function () { t.classList.toggle("bp-only", k.checked); fit(); }); }
})();
</script>


<?php else: /* ---- list views ---- */ ?>
<?php ob_start(); ?>
<div class="sd-tabs"><a href="<?= h($self) ?>?tab=period"<?= $tab === 'period' ? ' class="on"' : '' ?>>Pay period</a><a href="<?= h($self) ?>?tab=review"<?= $tab === 'review' ? ' class="on"' : '' ?>>Lines to review</a><a href="<?= h($self) ?>?tab=deleted"<?= $tab === 'deleted' ? ' class="on"' : '' ?>>Deleted</a></div>
<?php $bpTabs = ob_get_clean(); ?>

<?php if ($tab === 'deleted'): ?>
<div class="fx-card dp-main"><div class="dp-bar"><?= $bpTabs ?><span class="dim"><?= count($deleted) ?> shown</span></div>
<p class="dim" style="margin:0 0 8px;padding:0 12px">Pay sheets that were deleted. They are out of the pay period list, Lines to review, the fuel check and every total. Click View / restore to see one or put it back. Sheets deleted before restore was possible show only what the Task 23 log kept and cannot be restored here; re-import their workbook instead.</p>
<?php if (!$deleted && $err === ''): ?><p class="empty">No pay sheets have been deleted.</p><?php else: ?>
<div class="table-wrap"><table class="report-table bp-table" id="bpDeleted"><thead><tr><th>Deleted</th><th>Unit</th><th>Pay period end</th><th>Driver</th><th class="num">Net pay</th><th class="num">Lines</th><th>By</th><th>Reason</th><th>File</th><th></th></tr></thead><tbody>
<?php foreach ($deleted as $d): if (isset($d['Raw'])): ?><tr><td><?= h($d['At']) ?></td><td colspan="9"><?= h($d['Raw']) ?></td></tr><?php else: ?>
<tr><td><?= h($d['At']) ?></td><td><?= h($d['Unit']) ?></td><td data-v="<?= h($d['PP']) ?>"><?= h(date('M j, Y', strtotime($d['PP']))) ?></td><td><?= h($d['Driver']) ?></td><td class="num" data-v="<?= h($d['Net']) ?>"><?= h(bp_money($d['Net'])) ?></td><td class="num"><?= h($d['Lines']) ?></td><td><?= h($d['By']) ?></td><td><?= h($d['Reason']) ?></td><td class="dim"><?= h($d['File']) ?></td><td><?php if (!empty($d['Restorable'])): ?><a class="bp-link" href="<?= h($self) ?>compare.php?ids=<?= (int)$d['ID'] ?>">View / restore &rsaquo;</a><?php endif; ?></td></tr>
<?php endif; endforeach; ?></tbody></table></div>
<?php bp_sort_js(['bpDeleted']); endif; ?>
</div>
<?php elseif ($tab === 'period'): ?>
<?php
    foreach ($rows as &$r) {   // one status each: what on the sheet needs a look
        $sid = (int)$r['SettlementID']; $dl = $r['Deleted'] ?? null; $fl = $flag[$sid] ?? 0; $ff = $fuelFlag[$sid] ?? null; $fk = $ff ? ($ff['kind'] === 'missing' ? 'Fuel missing' : 'Fuel not in records') : '';
        $r['St'] = $dl ? 'Deleted' : ($fl && $ff ? 'Lines and fuel' : ($fl ? 'Lines to review' : ($fk ?: 'OK'))); $r['StMore'] = $dl ? '' : trim(($fl ? $fl . ' line' . ($fl === 1 ? '' : 's') : '') . ($fl && $ff ? ', ' . strtolower($fk) : ''));
        $r['Term'] = $termOf[trim((string)$r['Unit'])] ?? '';
    } unset($r);
    $multi = count(array_unique(array_column($rows, 'PayPeriodEnd'))) > 1;
    $js = array_map(function ($r) use ($con, $repConf) { $sid = (int)$r['SettlementID']; $n = $con[$sid]['n'] ?? []; $dl = !empty($r['Deleted']);
        return ['term' => $r['Term'], 'co' => trim((string)$r['CompanyName']), 'st' => $r['St'], 'ok' => !$dl && isset($repConf[$r['PayPeriodEnd'] . '|' . trim((string)$r['Unit'])]) ? 1 : 0, 'con' => $dl ? 0 : ($n['below'] ?? 0) + ($n['check'] ?? 0) + ($n['above'] ?? 0), 'del' => $dl ? 1 : 0, 'id' => $sid,
            'q' => strtolower(trim((string)$r['Unit']) . ' ' . $r['CompanyName'] . ' ' . $r['DriverName']),
            'a' => array_map('floatval', [$r['PaymentLines'], $r['CementGross'], $r['HourlyPay'], $r['BonusPay'], $r['WeekendPay'], $r['OtherEarnings'], $r['TotalEarnings'], $r['Deductions'], $r['NetPay'], $r['HoldbackBalance']])]; }, $rows); ?>
<div class="stat-bar" id="stats"></div>
<div class="dp-tiles">
<?php foreach (['Tm' => ['By terminal', 'Terminal'], 'Co' => ['By company', 'Company'], 'St' => ['By status', 'Status']] as $tk => [$tl, $th]): ?><div class="fx-card dp-sumcard"><div class="dp-sh"><?= h($tl) ?></div><table class="report-table dp-sum" id="dps<?= $tk ?>"><thead><tr><th><?= h($th) ?></th><th class="n">Units</th><th class="n" title="Total earnings">Earnings</th><th class="n">Deductions</th><th class="n">Net pay</th><th class="n" title="Pay sheets to look at: payment lines or fuel that do not check">Look</th></tr></thead><tbody></tbody></table></div><?php endforeach; ?>
</div>
<div class="fx-card dp-main"><div class="dp-bar"><?= $bpTabs ?><span class="dim" id="dpCount"></span><span class="sp1"></span>
    <label title="Also list the pay sheets that were deleted, in grey"><input type="checkbox" id="fSd"<?= $showDel ? ' checked' : '' ?>> Show deleted</label>
    <?php if ($canCmp): ?><button type="button" class="fs-xb" id="cpGo" disabled title="Tick up to four pay sheets in the list, then compare them side by side to mark them correct or delete them">Compare selected</button><?php endif; ?>
    <a class="fs-xb" id="bpFirst" href="#" title="Open the first driver in this list, then step through the drivers with the arrows">Open first driver</a><button type="button" class="fs-xb" id="bpClear" hidden>Clear filters</button></div>
<div class="table-wrap">
<?php if (!$rows): ?><div class="empty-state"><?= $periods ? 'No broker pay matches those filters.' : 'No broker pay has been imported yet.' ?></div><?php endif; ?>
<table class="report-table bp-table" id="bpPeriodTable"<?= $rows ? '' : ' hidden' ?>><thead><tr>
    <?php if ($canCmp): ?><th data-nosort title="Tick up to four pay sheets, then click Compare selected"></th><?php endif; ?><?php if ($multi): ?><th>Pay period</th><?php endif; ?><th>Unit</th><th>Company</th><th>Driver</th><th>Terminal</th><th class="num">Loads</th><th class="num" title="Revenue share on the loads">Cement</th><th class="num">Hourly</th><th class="num">Bonus</th><th class="num">Weekend</th><th class="num">Other</th>
    <th class="num">Total Earnings</th><th class="num">Deductions</th><th class="num">Net Pay</th><th class="num">Holdback</th><th title="What needs a look: payment lines that are not in TMW, paid twice or on a different tractor, and fuel bought but not on the pay sheet">Status</th><?php if ($con): ?><th title="Pay against the union contract, for the locals we hold one for. Open the unit to see each rule">Contract</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($rows as $ix => $r): $n = (float)$r['NetPay']; $dl = $r['Deleted'] ?? null; $rc = $dl ? null : ($repConf[$r['PayPeriodEnd'] . '|' . trim((string)$r['Unit'])] ?? null); ?>
    <tr data-i="<?= $ix ?>"<?= $dl ? ' class="bp-del" title="Deleted ' . h($dl['At']) . ' by ' . h($dl['By']) . ': ' . h($dl['Reason']) . '"' : '' ?>><?php if ($canCmp): ?><td><?php if ((int)$r['SettlementID'] > 0): ?><input type="checkbox" class="cpPick" value="<?= (int)$r['SettlementID'] ?>" aria-label="Compare unit <?= h($r['Unit']) ?>, <?= h(bp_date($r['PayPeriodEnd'])) ?>"><?php endif; ?></td><?php endif; ?><?php if ($multi): ?><td data-v="<?= h($r['PayPeriodEnd']) ?>"><?= h(bp_date($r['PayPeriodEnd'])) ?></td><?php endif; ?><td><?php if ($dl && (int)$r['SettlementID'] > 0): ?><a class="bp-link" href="<?= h($self) ?>compare.php?ids=<?= (int)$r['SettlementID'] ?>" title="View or restore this deleted pay sheet"><?= h($r['Unit']) ?></a><?php elseif ($dl): ?><?= h($r['Unit']) ?><?php else: ?><a class="bp-link" href="<?= h($self) ?>?id=<?= (int)$r['SettlementID'] ?>"><?= h($r['Unit']) ?></a><?php endif; ?></td><td class="tr" title="<?= h($r['CompanyName']) ?>"><?= h($r['CompanyName']) ?></td><td class="tr" title="<?= h($r['DriverName']) ?>"><?= h($r['DriverName']) ?></td>
        <td><?= h($r['Term']) ?></td><td class="num"><?= (int)$r['PaymentLines'] ?></td>
        <td class="num"><?= h(bp_money($r['CementGross'], true)) ?></td>
        <td class="num"><?= h(bp_money($r['HourlyPay'], true)) ?></td><td class="num"><?= h(bp_money($r['BonusPay'], true)) ?></td><td class="num"><?= h(bp_money($r['WeekendPay'], true)) ?></td><td class="num"><?= h(bp_money($r['OtherEarnings'], true)) ?></td>
        <td class="num"><?= ($dl && !empty($dl['Legacy'])) ? '' : h(bp_money($r['TotalEarnings'])) ?></td><td class="num"<?= !empty($r['CarriedFwd']) ? ' title="' . h('Without ' . bp_money($r['CarriedFwd']) . ' carried forward to the next pay') . '"' : '' ?>><?= ($dl && !empty($dl['Legacy'])) ? '' : h(bp_money($r['Deductions'])) ?></td>
        <td class="num <?= $n < 0 ? 'bad' : '' ?>" title="<?= $n < 0 ? 'Negative: deductions with no loads to cover them' : '' ?>"><?= h(bp_money($n)) ?></td><td class="num"><?= h(bp_money($r['HoldbackBalance'], true)) ?></td>
        <?php $ff = $fuelFlag[(int)$r['SettlementID']] ?? null; $sc = $r['St'] === 'OK' ? 'success' : ($r['St'] === 'Deleted' ? 'unknown' : 'failed'); $sp = '<span class="pill pill-' . $sc . '">' . h($r['St']) . '</span>'; ?>
        <td data-v="<?= h($r['St']) ?>"<?= $dl ? ' title="' . h('Deleted ' . $dl['At'] . ' by ' . $dl['By'] . ': ' . $dl['Reason']) . '"' : ($ff ? ' title="' . h('Pay sheet diesel ' . number_format($ff['sheet'], 1) . ' L, fuel records ' . number_format($ff['rec'], 1) . ' L') . '"' : '') ?>><?= $dl || $r['St'] === 'OK' ? $sp : '<a class="st" href="' . h($self) . '?id=' . (int)$r['SettlementID'] . '">' . $sp . '</a>' ?><?= $r['StMore'] !== '' ? ' <span class="muted">(' . h($r['StMore']) . ')</span>' : '' ?><?php if ($rc): ?> <span class="pill pill-success" title="<?= h(($rc['Note'] ?? '') . ' - ' . $rc['ConfirmedBy'] . ', ' . $rc['At']) ?>">Marked correct</span><?php endif; ?></td>
        <?php if ($con): [$cp, $cv] = bc_pill($dl ? null : ($con[(int)$r['SettlementID']] ?? null), $self . '?id=' . (int)$r['SettlementID'] . '#contract'); ?><td data-v="<?= $cv ?>"><?= $cp ?></td><?php endif; ?></tr>
<?php endforeach; ?>
    <tr class="bp-total" id="bpTot"><?php if ($canCmp): ?><td></td><?php endif; ?><td>Total</td><?php if ($multi): ?><td></td><?php endif; ?><td></td><td></td><td></td><?php for ($k = 0; $k < 10; $k++): ?><td class="num"></td><?php endfor; ?><td></td><?php if ($con): ?><td></td><?php endif; ?></tr>
</tbody></table>
<div class="empty-state" id="empty" hidden>No pay sheets match.</div>
</div></div>
<?php if ($con) echo bc_css(); bp_sort_js(['bpPeriodTable']); ?>
<script>
(function () {   // Terminal, Company, Status and Search narrow the list on the page; the tiles, cards and totals follow (as on Driver Pay)
  "use strict";
  var ALL = <?= json_encode($js, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>, INIT = <?= json_encode(['Tm' => $pick['tm'], 'Co' => $pick['co'], 'St' => $stF], JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG) ?>, CON = <?= $con ? 'true' : 'false' ?>, SELF = <?= json_encode($self) ?>;
  var $ = function (id) { return document.getElementById(id); }, F = { Tm: 'term', Co: 'co', St: 'st' }, cur = {}, sumSort = {}, tb = $('bpPeriodTable').tBodies[0], rows = [].slice.call(tb.querySelectorAll('tr[data-i]'));
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  function money(v) { return (v < 0 ? '-$' : '$') + Math.abs(v).toLocaleString('en-CA', {minimumFractionDigits: 2, maximumFractionDigits: 2}); }
  function dol(v) { return (Math.round(v) < 0 ? '-$' : '$') + Math.abs(Math.round(v)).toLocaleString('en-CA'); }   // whole dollars: the tiles are narrow
  function rev(r) { return !r.del && r.st !== 'OK'; }
  var SPEC = { review: rev, correct: function (r) { return !!r.ok; }, contract: function (r) { return r.con > 0; } }, NONE = '(none)';
  function val(r, k) { return r[F[k]] || NONE; }
  Object.keys(F).forEach(function (k) { var v = INIT[k]; cur[k] = v && ((k === 'St' && SPEC[v]) || ALL.some(function (r) { return val(r, k) === v; })) ? v : ''; });
  if (INIT.St === 'ok') cur.St = 'OK';
  function passes(r, skip) {
    var q = $('fQ').value.trim().toLowerCase();
    for (var k in F) if (k !== skip && cur[k] && !(k === 'St' && SPEC[cur[k]] ? SPEC[cur[k]](r) : val(r, k) === cur[k])) return false;
    return !q || r.q.indexOf(q) >= 0;
  }
  function link(p) { var q = ['tab=period']; if ($('fY').value) q.push('y=' + $('fY').value); if ($('fM').value) q.push('m=' + $('fM').value); if (p !== null) q.push('period=' + p); if ($('fSd').checked) q.push('sd=1');
    [['tm', cur.Tm], ['co', cur.Co], ['st', cur.St], ['q', $('fQ').value.trim()]].forEach(function (x) { if (x[1]) q.push(x[0] + '=' + encodeURIComponent(x[1])); }); return SELF + '?' + q.join('&'); }
  function sum(o, r) { if (r.del) return; o.n++; o.e += r.a[6]; o.d += r.a[7]; o.p += r.a[8]; if (rev(r)) o.look++; }
  function zero() { return { n: 0, e: 0, d: 0, p: 0, look: 0 }; }
  var SK = ['', 'n', 'e', 'd', 'p', 'look'];
  function tiles() {   // each tile counts what passes every filter except its own; click a row to filter by it, again (or All) to clear
    Object.keys(F).forEach(function (k) {
      var g = {}, tot = zero(), ss = sumSort[k], tab = $('dps' + k);
      ALL.forEach(function (r) { if (!passes(r, k)) return; var v = val(r, k); sum(g[v] || (g[v] = zero()), r); sum(tot, r); if (r.del) g[v].del = (g[v].del || 0) + 1; });
      var keys = Object.keys(g).sort(function (a, b) { return ss ? (ss[0] ? g[a][SK[ss[0]]] - g[b][SK[ss[0]]] : a.localeCompare(b)) * ss[1] || a.localeCompare(b) : g[b].n - g[a].n || a.localeCompare(b, undefined, { numeric: true }); });
      [].forEach.call(tab.tHead.rows[0].cells, function (th, i) { th.classList.toggle('sorted', !!ss && ss[0] === i); th.classList.toggle('desc', !!ss && ss[0] === i && ss[1] < 0); });
      function line(t, o, v, cls) { return '<tr data-v="' + esc(v) + '" class="' + (cur[k] === v ? 'on ' : '') + (cls || '') + '"><td title="' + esc(t) + '">' + esc(t) + '</td><td class="n">' + (o.n || o.del || 0) + '</td><td class="n">' + dol(o.e) + '</td><td class="n">' + dol(o.d) + '</td><td class="n' + (o.p < 0 ? ' bad' : '') + '">' + dol(o.p) + '</td><td class="n' + (o.look ? ' bad' : '') + '">' + (o.look || '') + '</td></tr>'; }
      var h = line({ Tm: 'All terminals', Co: 'All companies', St: 'All statuses' }[k], tot, '', 'dp-all');
      if (k === 'St') [['Needs review', 'review'], ['Marked correct', 'correct']].concat(CON ? [['Contract check', 'contract']] : []).forEach(function (x) { var o = zero(); ALL.forEach(function (r) { if (passes(r, k) && SPEC[x[1]](r)) sum(o, r); }); h += line(x[0], o, x[1], 'dp-all'); });
      keys.forEach(function (v) { h += line(v, g[v], v); }); tab.tBodies[0].innerHTML = h;
    });
  }
  function render() {
    var T = [0, 0, 0, 0, 0, 0, 0, 0, 0, 0], n = 0, ok = 0, rv = 0, mc = 0, neg = 0, shown = 0, first = 0;
    [].forEach.call(tb.querySelectorAll('tr[data-i]'), function (tr) { var r = ALL[+tr.getAttribute('data-i')], on = passes(r); tr.hidden = !on; if (!on) return; shown++; if (r.del) return; if (!first) first = r.id;
      n++; if (rev(r)) rv++; else ok++; if (r.ok) mc++; if (r.a[8] < 0) neg++; r.a.forEach(function (v, i) { T[i] += v; }); });
    var tot = $('bpTot'), c = tot.querySelectorAll('td.num'); T.forEach(function (v, i) { c[i].textContent = i ? (Math.abs(v) < 0.005 ? '' : money(v)) : v; }); tot.hidden = !shown;
    function st(k, v, f) { return '<div class="stat"><span class="k">' + k + '</span><span class="v' + (f ? ' flag' : '') + '">' + v + '</span></div>'; }
    $('stats').innerHTML = st(<?= json_encode($multi ? 'Pay sheets' : 'Units') ?>, n) + st('OK', ok) + st('Marked correct', mc) + st('To review', rv, rv) + st('Loads', T[0]) + st('Total earnings', money(T[6])) + st('Deductions', money(T[7])) + st('Net pay', money(T[8])) + st('Negative net pay', neg, neg);
    $('dpCount').textContent = shown + ' shown'; $('empty').hidden = !!shown || !ALL.length; $('bpFirst').hidden = !first; $('bpFirst').href = SELF + '?id=' + first;
    $('bpClear').hidden = !(cur.Tm || cur.Co || cur.St || $('fQ').value); tiles();
    try { history.replaceState(null, '', link($('fP').value)); } catch (x) {}   // so Back from a unit's page comes back to the same list
  }
  Object.keys(F).forEach(function (k) {
    $('dps' + k).tBodies[0].addEventListener('click', function (e) { var tr = e.target.closest('tr[data-v]'); if (!tr) return; var v = tr.getAttribute('data-v'); if (v === '') cur = { Tm: '', Co: '', St: '' }; else cur[k] = cur[k] === v ? '' : v; render(); });   // an All row lists everything again
    [].forEach.call($('dps' + k).tHead.rows[0].cells, function (th, i) { th.addEventListener('click', function () { var s = sumSort[k]; sumSort[k] = s && s[0] === i ? [i, -s[1]] : [i, i ? -1 : 1]; tiles(); }); });
  });
  $('fQ').addEventListener('input', render); $('fY').addEventListener('change', function () { location.href = link($('fY').value || $('fM').value ? '' : null); }); $('fM').addEventListener('change', function () { location.href = link($('fY').value || $('fM').value ? '' : null); });
  $('fP').addEventListener('change', function () { location.href = link(this.value); }); $('fSd').addEventListener('change', function () { location.href = link($('fP').value); });
  [].forEach.call(document.querySelectorAll('.bp-pp'), function (b) { b.addEventListener('click', function () { var p = b.getAttribute('data-p'); if ($('fY').value && p.slice(0, 4) !== $('fY').value) $('fY').value = ''; if ($('fM').value && +p.slice(5, 7) !== +$('fM').value) $('fM').value = ''; location.href = link(p); }); });   // a year or month only carries over while the new period is inside it
  $('bpClear').addEventListener('click', function () { cur = { Tm: '', Co: '', St: '' }; $('fQ').value = ''; render(); });
  var go = $('cpGo'), picks = [].slice.call(document.querySelectorAll('input.cpPick'));
  if (go) { var sync = function () { var on = picks.filter(function (c) { return c.checked; }); go.disabled = !on.length; go.textContent = on.length ? 'Compare selected (' + on.length + ')' : 'Compare selected';
      picks.forEach(function (c) { c.disabled = !c.checked && on.length >= 4; }); };   // four at most: the page shows them side by side
    picks.forEach(function (c) { c.addEventListener('change', sync); });
    go.addEventListener('click', function () { var ids = picks.filter(function (c) { return c.checked; }).map(function (c) { return c.value; }); if (ids.length) location.href = 'compare.php?ids=' + ids.join(','); }); sync(); }
  render();
})();
</script>

<?php else: /* review tab */ ?>
<div class="fx-card dp-main"><div class="dp-bar"><?= $bpTabs ?><span class="dim" id="bpCount"></span></div>
<?php if (!$review && $err === ''): ?><p class="empty">Nothing to review: every payment line checks against TMW.</p><?php else: ?>
<div class="table-wrap">
<table class="report-table bp-table" id="bpReview"><thead><tr>
    <th>Pay period</th><th>Unit</th><th>Company</th><th>Driver</th><th>Order</th><th>Date</th><th>Time</th><th>Tractor</th><th>TMW Tractor</th><th class="num">Gross</th><th class="num">Total</th><th class="num" title="Times this order is paid across all pay periods">Times paid</th><th>Check</th><th title="Where else this order was paid">Also paid on</th><th>Note</th></tr></thead><tbody>
<?php foreach ($review as $r): ?>
    <tr data-q="<?= h(strtolower($r['Unit'] . ' ' . $r['Driver'] . ' ' . $r['Company'] . ' ' . $r['OrderNumber'])) ?>">
        <td data-v="<?= h($r['PayPeriodEnd']) ?>"><?= h(bp_date($r['PayPeriodEnd'])) ?></td>
        <td><a class="bp-link" href="<?= h($self) ?>?id=<?= (int)$r['SettlementID'] ?>"><?= h($r['Unit']) ?></a></td><td><?= h($r['Company']) ?></td><td><?= h($r['Driver']) ?></td>
        <td><?= h($r['OrderNumber']) ?></td><td data-v="<?= h(substr((string)$r['OrderDate'], 0, 10)) ?>"><?= h(bp_date($r['OrderDate'], false)) ?></td><td><?= h(bp_time($r['OrderDate'])) ?></td>
        <td><?= h($r['Tractor']) ?></td><td><?= h($r['TmwTractor']) ?></td><td class="num"><?= h(bp_money($r['Gross'], true)) ?></td><td class="num"><?= h(bp_money($r['Total'])) ?></td>
        <td class="num <?= ((int)$r['TimesPaid'] > 1 && bp_real_order($r['OrderNumber'])) ? 'bad' : '' ?>"><?= $r['TimesPaid'] !== null ? (int)$r['TimesPaid'] : '' ?></td>
        <td><?= bp_check_cell($r, $hasConf) ?></td><td style="white-space:nowrap"><?= ((int)$r['TimesPaid'] > 1 && bp_real_order($r['OrderNumber'])) ? bp_paid_elsewhere_html($dupAt[trim((string)$r['OrderNumber'])] ?? [], $self, $r['LineID']) : '' ?></td><td class="dim" style="white-space:normal;min-width:240px"><?= h($r['Note']) ?><?= bp_confirm_note($r) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<p class="bp-note">Payment lines that do not check against TMW. No order lines are extra pay with no order number (such as hours missed on an earlier pay). An order delivered after its pay period was processed can show Not in TMW until it completes.</p>
<?php if ($hasConf) bp_confirm_dialog(); bp_sort_js(['bpReview']); endif; ?>
<script>
(function () {
  var f = document.getElementById("bpForm"); if (!f) return;
  Array.prototype.forEach.call(f.querySelectorAll("select"), function (s) { s.addEventListener("change", function () { f.submit(); }); });
  var q = document.getElementById("fQ"), cnt = document.getElementById("bpCount"), tb = document.querySelector("#bpReview tbody");
  if (q && tb) { var rs = Array.prototype.slice.call(tb.children);
    function go() { var v = q.value.trim().toLowerCase(), n = 0; rs.forEach(function (r) { var h = v && r.getAttribute("data-q").indexOf(v) < 0; r.hidden = h; if (!h) n++; }); cnt.textContent = n + " of " + rs.length + " lines"; }
    q.addEventListener("input", go); go(); }
})();
</script>
</div>
<?php endif; endif; ?>
<?php if ($set) echo '</div>'; payroll_shell_end(); ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
