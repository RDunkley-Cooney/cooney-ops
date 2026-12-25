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
$periods = []; $period = ''; $rows = []; $set = null; $items = []; $carryReady = false; $carriedTot = 0.0; $fuel = []; $lines = []; $accOf = []; $review = []; $flag = []; $dupAt = [];
$statusF = trim((string)($_GET['status'] ?? ''));
$stF = in_array($_GET['st'] ?? '', ['review', 'ok', 'correct'], true) ? $_GET['st'] : '';   // Pay period tab Status filter: needs review / no issues / marked correct
$qF = trim((string)($_GET['q'] ?? ''));   // Pay period tab search: unit, company, driver
$opt = ['u' => [], 'c' => [], 'd' => []]; $fchk = null; $nav = ['prev' => null, 'next' => null]; $dnav = ['prev' => null, 'next' => null, 'pos' => 0, 'n' => 0]; $fuelFlag = []; $periodsIn = $periods; $fy = $fm = 0; $ft = $fu = $fc = $fd = '';
$revPeriod = trim((string)($_GET['rp'] ?? ''));
$canCmp = user_can_access_page('payroll-broker-repeats');   // tick pay sheets and compare them (compare.php): mark correct, delete, restore
$showDel = !empty($_GET['sd']); $repConf = []; $nDelRows = 0;   // Show deleted: sheets removed from this list are added back as grey rows (from the Task 23 log)
$revTerm = trim((string)($_GET['tm'] ?? '')); $terms = [];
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
                    FuelYardLitres, FuelRoadLitres, DEFLitres, FuelPricePerLitre, PaymentLines, PaymentLinesTotal, SourceFile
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
        // the choices in the lists: only what exists in the chosen year / month
        $sc = ''; $sp = [];
        if ($fy) { $sc .= " AND YEAR(PayPeriodEnd) = :y"; $sp[':y'] = $fy; }
        if ($fm) { $sc .= " AND MONTH(PayPeriodEnd) = :m"; $sp[':m'] = $fm; }
        $periodsIn = array_values(array_filter($periods, function ($x) use ($fy, $fm) { return (!$fy || (int)substr($x['P'], 0, 4) === $fy) && (!$fm || (int)substr($x['P'], 5, 2) === $fm); }));
        foreach (['Unit' => 'u', 'CompanyName' => 'c', 'DriverName' => 'd'] as $col => $k) {
            $st = $pdo->prepare("SELECT DISTINCT LTRIM(RTRIM($col)) AS V FROM dbo.BrokerPaySettlement WHERE $col IS NOT NULL AND LTRIM(RTRIM($col)) <> ''$sc");
            $st->execute($sp); $vals = array_map(fn($r) => (string)$r['V'], $st->fetchAll());
            natcasesort($vals); $opt[$k] = array_values($vals);
        }
        try { $st = $pdo->prepare("SELECT DISTINCT " . sprintf($DOM, 's.Unit') . " AS V FROM dbo.BrokerPaySettlement s WHERE " . sprintf($DOM, 's.Unit') . " IS NOT NULL" . str_replace(['PayPeriodEnd'], ['s.PayPeriodEnd'], $sc)); $st->execute($sp);
              $vals = array_map(fn($r) => (string)$r['V'], $st->fetchAll()); natcasesort($vals); $terms = array_values($vals); } catch (Throwable $e4) {}
        $w = ''; $par = [];
        if ($period !== '') { $w .= " AND PayPeriodEnd = :p"; $par[':p'] = $period; } else { $w = $sc; $par = $sp; }
        if ($ft !== '') { $w .= " AND " . sprintf($DOM, 's.Unit') . " = :t"; $par[':t'] = $ft; }
        if ($fu !== '') { $w .= " AND LTRIM(RTRIM(Unit)) = :u"; $par[':u'] = $fu; }
        if ($fc !== '') { $w .= " AND LTRIM(RTRIM(CompanyName)) = :c"; $par[':c'] = $fc; }
        if ($fd !== '') { $w .= " AND LTRIM(RTRIM(DriverName)) = :d"; $par[':d'] = $fd; }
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
payroll_shell_head('Broker Pay');
echo '<div class="fx-card">';
$self = BASE_URL . '/payroll/brokers/';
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
#reportHeader { position: relative; box-sizing: border-box; padding: 12px 20px; background: #12233d; color: #f2ede1; border-bottom: 3px solid #e8964a; font-family: 'Helvetica Neue', Arial, sans-serif; }
#reportHeader .controls { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 10px; }
#reportHeader .control-group { display: flex; flex-direction: column; align-items: center; gap: 5px; padding: 6px 10px; border: 1px solid #33507a; border-radius: 8px; background: rgba(28,52,87,.35); }
#reportHeader .control-group-label { font-size: 9px; text-transform: uppercase; letter-spacing: .07em; color: #9aa5bb; white-space: nowrap; text-align: center; }
#reportHeader .control-group-row { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; justify-content: center; }
#reportHeader .unit-select { background: #1c3457; color: #d8dee8; border: 1px solid #33507a; border-radius: 6px; padding: 6px 10px; height: auto; font: 11.5px 'Helvetica Neue', Arial, sans-serif; cursor: pointer; max-width: 200px; }
#reportHeader .text-input { background: #0e1a2e; color: #f2ede1; border: 1px solid #33507a; border-radius: 5px; padding: 5px 8px; height: auto; font: 11.5px 'Helvetica Neue', Arial, sans-serif; min-width: 150px; }
#reportHeader a, #reportHeader .dim { color: inherit; align-self: center; font-size: 12px; }
#reportHeader .bp-nav a, #reportHeader .bp-nav span { color: inherit; }
#reportHeader label.bp-chk { display: flex; align-items: center; gap: 6px; font-size: 11.5px; }
#reportHeader button { font: 11.5px 'Helvetica Neue', Arial, sans-serif; padding: 5px 12px; cursor: pointer; }
#reportHeader .btn-sm { font: 11.5px 'Helvetica Neue', Arial, sans-serif; padding: 6px 10px; cursor: pointer; }
/* one-row controls in the filter boxes are 24px high, so a box is 49, 76 or 103px (UI standard) */
#reportHeader .bp-first { height: 24px; align-self: center; font-size: 12px; padding: 0 10px; box-sizing: border-box; }
#reportHeader .bp-nav a, #reportHeader .bp-nav span { height: 24px; width: 24px; font-size: 18px; box-sizing: border-box; }
#reportHeader .bp-step { align-self: center; }
#reportHeader label.bp-chk { height: 24px; box-sizing: border-box; }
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
.bp-strip { display: flex; flex-wrap: wrap; align-items: stretch; gap: 4px 20px; background: var(--panel); border: 1px solid var(--line); padding: 6px 12px; margin: 0 0 8px; position: sticky; top: 44px; z-index: 20; box-shadow: 0 2px 4px rgba(0,0,0,.06); }
@media (max-width: 1700px) { .bp-strip { gap: 4px 9px; padding: 6px 8px; } .bp-strip .bp-sep { padding-left: 9px; } .bp-strip .bp-who, .bp-strip .bp-nav { padding-right: 10px; } }
body:has(.bp-strip) .topbar, body:has(.bp-fill) .topbar { position: sticky; top: 0; z-index: 30; }
.bp-strip > div { display: flex; flex-direction: column; justify-content: center; align-items: flex-start; min-width: 0; padding: 0; }
.bp-strip b { display: block; font-size: 9px; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: var(--ink-soft); white-space: nowrap; line-height: 1.2; }
.bp-strip span { font-size: 13px; font-weight: 600; font-variant-numeric: tabular-nums; white-space: nowrap; line-height: 1.3; }
.bp-strip .bp-who { flex-direction: row; align-items: center; gap: 8px; padding-right: 16px; border-right: 1px solid var(--line); }
.bp-strip .bp-who span { font-size: 18px; font-weight: 700; } .bp-strip .bp-who em { font-style: normal; font-size: 12px; font-weight: 600; color: var(--ink-soft); }
.bp-strip .bp-nav { flex-direction: row; gap: 4px; align-items: center; justify-content: flex-start; padding-right: 16px; border-right: 1px solid var(--line); }
.bp-nav a, .bp-nav span { display: inline-flex; align-items: center; justify-content: center; width: 26px; height: 30px; font-size: 22px; line-height: 1; border: 1px solid var(--line); background: var(--paper); color: var(--ink); text-decoration: none; }
.bp-step { display: flex; gap: 4px; align-self: flex-end; }
.bp-nav small { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--ink-soft); margin-right: 4px; white-space: nowrap; }
.bp-first { align-self: flex-end; height: 30px; display: inline-flex; align-items: center; padding: 0 10px; border: 1px solid var(--line); background: var(--paper); color: var(--ink); text-decoration: none; font-size: 13px; font-weight: 600; white-space: nowrap; }
.bp-first:hover { border-color: var(--ink); }
.bp-nav a:hover { border-color: var(--ink); } .bp-nav span { color: var(--ink-soft); opacity: .4; }
.bp-strip .bp-sep { border-left: 1px solid var(--line); padding-left: 17px; }
.bp-strip .bp-net span { font-weight: 800; } .bp-strip .bp-net.neg span { color: var(--fail); }
#bpFuel { width: auto; min-width: 760px; }
.bp-two.bp-fuel2 { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); }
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
.bp-strip > .bp-ok { flex-direction: row; align-items: center; gap: 8px; margin-left: auto; white-space: nowrap; font-size: 12px; }
.bp-ok button, .bp-ok input { font: inherit; font-size: 12px; height: 26px; box-sizing: border-box; padding: 0 10px; }
.bp-ok input { width: 200px; padding: 0 8px; } .bp-ok [hidden] { display: none !important; } .bp-ok #bpOkForm { display: inline-flex; gap: 6px; align-items: center; }
.bp-ok .pill { font-size: 11px; }
.bp-note { font-size: 12px; color: var(--ink-soft); margin: 6px 0 0; max-width: 900px; }
</style>
<div class="pp-full"></div>

<?php if ($err !== ''): ?><p class="empty"><?= h($err) ?></p><?php endif; ?>

<?php if ($set): $net = (float)$set['NetPay']; ?>
<div class="bp-strip" id="bpStrip">
    <div class="bp-nav" aria-label="Same unit, other pay period"><small title="Same unit, previous / next pay period">Period</small><?php foreach (['prev' => ['&lsaquo;', 'Previous pay period'], 'next' => ['&rsaquo;', 'Next pay period']] as $k => $lbl): $t = $nav[$k]; ?>
        <?php if ($t): ?><a href="<?= h($self) ?>?id=<?= (int)$t['SettlementID'] ?>" id="bpNav<?= $k ?>" title="<?= h($lbl[1]) ?>: <?= h(date('M j, Y', strtotime($t['PE']))) ?>"><?= $lbl[0] ?></a><?php else: ?><span title="<?= h($lbl[1]) ?>: none" aria-disabled="true"><?= $lbl[0] ?></span><?php endif; ?>
    <?php endforeach; ?></div>
    <?php if ($dnav['n'] > 1): ?><div class="bp-nav" aria-label="Other drivers, same pay period"><small title="Other drivers paid in this pay period"><?= (int)$dnav['pos'] ?> of <?= (int)$dnav['n'] ?> drivers</small><?php foreach (['prev' => ['&lsaquo;', 'Previous driver'], 'next' => ['&rsaquo;', 'Next driver']] as $k => $lbl): $t = $dnav[$k]; ?>
        <?php if ($t): ?><a href="<?= h($self) ?>?id=<?= (int)$t['SettlementID'] ?>" id="bpDrv<?= $k ?>" title="<?= h($lbl[1]) ?>: Unit <?= h(trim((string)$t['Unit'])) ?>, <?= h($t['DriverName']) ?>"><?= $lbl[0] ?></a><?php else: ?><span title="<?= h($lbl[1]) ?>: none" aria-disabled="true"><?= $lbl[0] ?></span><?php endif; ?>
    <?php endforeach; ?></div><?php endif; ?>
    <div class="bp-who"><span>Unit <?= h($set['Unit']) ?></span><em><?= h($set['CompanyName']) ?></em></div>
    <div><b>Driver</b><span><?= h($set['DriverName']) ?></span></div>
    <div><b>Workbook</b><span style="font-weight:400"><?= bp_workbook_html($set['SourceFile'] ?? '') ?></span></div>
    <div><b>Pay period / paid</b><span><?= h(date('M j', strtotime(!empty($fchk['start']) ? $fchk['start'] : $set['PayPeriodEnd'] . ' -14 days'))) ?> - <?= h(date('M j, Y', strtotime($set['PayPeriodEnd']))) ?> <span style="font-weight:400;color:var(--ink-soft)">/ <?= h(date('M j', strtotime($set['PayDate']))) ?></span></span></div>
    <div class="bp-sep"><b>Earnings</b><span><?= h(bp_money($set['TotalEarnings'])) ?></span></div>
    <div><b>Deductions</b><span<?= $carriedTot != 0.0 ? ' title="' . h('Without ' . bp_money($carriedTot) . ' carried forward to the next pay') . '"' : '' ?>><?= h(bp_money($set['Deductions'])) ?></span></div>
    <div class="bp-net<?= $net < 0 ? ' neg' : '' ?>"><b>Net pay</b><span><?= h(bp_money($net)) ?></span></div>
    <div><b>Holdback</b><span><?= h(bp_money($set['HoldbackBalance'])) ?></span></div>
    <div><b>Loads</b><span><?= (int)$set['PaymentLines'] ?></span></div>
    <div class="bp-sep"><b>Fuel yard L</b><span><?= h(number_format((float)$set['FuelYardLitres'], 1)) ?></span></div>
    <div><b>Fuel road L</b><span><?= h(number_format((float)$set['FuelRoadLitres'], 1)) ?></span></div>
    <div><b>DEF L</b><span><?= h(number_format((float)$set['DEFLitres'], 1)) ?></span></div>
    <div><b>Fuel $/L</b><span><?= $set['FuelPricePerLitre'] !== null ? h(number_format((float)$set['FuelPricePerLitre'], 4)) : '-' ?></span></div>
<?php $defAmt = 0.0; foreach ($items as $it) if ($it['ItemType'] === 'Deduction' && $it['Category'] === 'DEF' && empty($it['Carried'])) $defAmt += (float)$it['Amount']; ?>
    <div><b>DEF $/L</b><span title="DEF deducted (before HST) divided by the DEF litres"><?= ((float)$set['DEFLitres'] > 0 && $defAmt > 0) ? h(number_format($defAmt / (float)$set['DEFLitres'], 4)) : '-' ?></span></div>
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
<script>
(function () { var t = document.querySelector(".topbar"), s = document.getElementById("bpStrip"); if (t && s) { var f = function () { s.style.top = t.offsetHeight + "px"; }; f(); window.addEventListener("resize", f); } })();
</script>

<?php $fuelHtml = '';   // the fuel table is drawn first so the Deductions above it can show the same red for fuel that does not agree
if ($fchk && empty($fchk['error'])) { ob_start(); bp_fuel_aligned($fuel, $fchk['rec'], false, false, array_values(array_filter($items, fn($it) => $it['ItemType'] === 'Deduction' && in_array($it['Category'], ['Fuel', 'DEF'], true) && empty($it['Carried']))), false, '', false, user_can_access_page('fuel-broker-pay-fuel')); $fuelHtml = ob_get_clean(); }
$vd = bp_fuel_verdict(); ?>
<?php $bpItems = function (string $ty, string $label) use ($items, $vd, $canCmp, $carryReady) { $sub = array_values(array_filter($items, fn($r) => $r['ItemType'] === $ty && (abs((float)$r['Amount']) >= 0.005 || abs((float)$r['HST']) >= 0.005 || abs((float)$r['Total']) >= 0.005))); ?>
<div class="bp-h" data-grp="ed"><?= h($label) ?></div>
<?php if (!$sub): ?><p class="dim" style="margin:2px 0">None.</p><?php else: $ta = $th = $tt = 0.0; ?>
<table class="report-table bp-table"><thead><tr><th data-nosort>Item</th><th data-nosort>Category</th><th class="num" data-nosort>Amount</th><th class="num" data-nosort>HST</th><th class="num" data-nosort>Total</th></tr></thead><tbody>
<?php $cfA = $cfT = 0.0; foreach ($sub as $r): $isC = !empty($r['Carried']); if ($isC) { $cfA += (float)$r['Amount']; $cfT += (float)$r['Total']; } else { $ta += (float)$r['Amount']; $th += (float)$r['HST']; $tt += (float)$r['Total']; }
    $rd = ($ty === 'Deduction' && !$isC && (($r['Category'] === 'Fuel' && $vd['fuelBad']) || ($r['Category'] === 'DEF' && $vd['defBad']))) ? ' bp-red' : ''; ?>
    <tr<?= $isC ? ' class="bp-carried"' : '' ?>><td><?= h($r['Item']) ?><?php if ($isC): ?> <span class="pill pill-nodata" title="<?= h(trim((string)($r['Carried']['Note'] ?? '') . ' - ' . $r['Carried']['CreatedBy'] . ', ' . $r['Carried']['At'], ' -')) ?>"><span class="pill-dot" aria-hidden="true"></span>Carried forward</span><?php if ($canCmp): ?> <button type="button" class="bp-cf-undo" data-item="<?= (int)$r['ItemID'] ?>">Undo</button><?php endif; ?><?php elseif ($ty === 'Deduction' && $canCmp && $carryReady && !empty($r['ItemID'])): ?> <button type="button" class="bp-cf" data-item="<?= (int)$r['ItemID'] ?>" title="This deduction was only a note to take it on the next pay (nothing was deducted on this one)">Carried forward</button><?php endif; ?></td><td class="dim"><?= h($r['Category']) ?></td><td class="num<?= $rd ?>"><?= h(bp_money($r['Amount'])) ?></td><td class="num"><?= h(bp_money($r['HST'], true)) ?></td><td class="num<?= $rd ?>"><?= h(bp_money($r['Total'])) ?></td></tr>
<?php endforeach; ?>
    <tr class="bp-total"><td>Total</td><td></td><td class="num"><?= h(bp_money($ta)) ?></td><td class="num"><?= h(bp_money($th, true)) ?></td><td class="num"><?= h(bp_money($tt)) ?></td></tr>
<?php if ($cfT != 0.0): ?>    <tr class="bp-carried"><td colspan="4" style="text-decoration:none">Carried forward to the next pay (not counted above)</td><td class="num" style="text-decoration:none"><?= h(bp_money($cfT)) ?></td></tr><?php endif; ?>
</tbody></table>
<?php endif; ?>
<?php }; ?>
<style>.bp-carried td { color: var(--ink-soft); text-decoration: line-through; } .bp-carried .pill, .bp-carried button { text-decoration: none; } .bp-cf, .bp-cf-undo { font-size: 10px; padding: 0 5px; cursor: pointer; margin-left: 4px; }</style>
<div class="bp-two bp-fuel2">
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
</div>

<?php if (isset($con[$id])) { echo bc_css(); bc_section($con[$id]); } ?>
<?php if ($fuel || ($fchk && empty($fchk['error']) && $fchk['rec'])): $hasChk = $fchk && empty($fchk['error']);
    $dedFuel = 0.0; foreach ($items as $it) if ($it['ItemType'] === 'Deduction' && $it['Category'] === 'Fuel') $dedFuel += (float)$it['Amount'];
    $shL = 0.0; foreach ($fuel as $r) if ($r['FuelType'] === 'Diesel') $shL += (float)$r['Litres'];
    $rcL = 0.0; $rcC = 0.0; if ($hasChk) foreach ($fchk['rec'] as $r) if (empty($r['def'])) { $rcL += (float)$r['Litres']; $rcC += (float)$r['BrokerCost']; } ?>
<?php if ($hasChk): ?>
<div class="bp-h">Fuel and DEF purchases, <?= h(date('M j', strtotime($fchk['start']))) ?> - <?= h(date('M j', strtotime($set['PayPeriodEnd']))) ?> <a href="<?= h(BASE_URL) ?>/fuel/broker-pay-fuel.php?period=<?= h($set['PayPeriodEnd']) ?>&amp;unit=<?= urlencode((string)$set['Unit']) ?>" style="text-transform:none;letter-spacing:0;font-weight:600;margin-left:10px">Fuel check &rarr;</a></div>
<?= $fuelHtml ?>
<?php $dL = $shL - $rcL; $dD = $dedFuel - $rcC; ?>
<?php if (round($dL, 1) != 0 || round($dD, 2) != 0): ?>
<p class="bp-fuelsum">Litres: pay sheet <b><?= h(number_format($shL, 1)) ?></b> vs records <b><?= h(number_format($rcL, 1)) ?></b> <span class="<?= abs($dL) > 2 ? 'bad' : 'dim' ?>">(<?= h(($dL < 0 ? '-' : '+') . number_format(abs($dL), 1)) ?> L)</span>
    &nbsp;&middot;&nbsp; Dollars: deducted <b><?= h(bp_money($dedFuel)) ?></b> vs Broker rate <b><?= h(bp_money($rcC)) ?></b> <span class="<?= abs($dD) > 5 ? 'bad' : 'dim' ?>">(<?= h(($dD < 0 ? '-' : '+') . bp_money(abs($dD))) ?>)</span>
<?php if ($dD < -0.5 && $dL < -0.5): ?><br><span class="dim">The deductions add up to the pay sheet fuel. They are short <b><?= h(bp_money(abs($dD))) ?></b> (<?= h(number_format(abs($dL), 1)) ?> L) because fuel purchased in this period is not on the pay sheet.</span><?php endif; ?></p>
<?php endif; ?>
<?php else: ?>
<div class="bp-h">Fuel and DEF purchases</div>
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

<div class="bp-h">Payment lines checked against TMW <span class="dim" style="text-transform:none;letter-spacing:0;font-weight:400">(<?= count($lines) ?> lines, <?= h(bp_money($set['PaymentLinesTotal'])) ?>)</span></div>
<?php if (!$lines): ?><p class="dim">No payment lines on this settlement.</p><?php else: ?>
<?php
$tG = $tH = $tB = $tW = $tT = $tRev = $tGRev = 0.0;
foreach ($lines as $r0) {
    $tG += (float)$r0['Gross']; $tH += (float)$r0['Hourly']; $tB += (float)$r0['Bonus']; $tW += (float)$r0['Weekend']; $tT += (float)$r0['Total'];
    $t0 = bp_tmw_revenue($r0['TmwLH'], $r0['TmwFsc'], (float)($accOf[trim((string)$r0['OrderNumber'])] ?? 0));
    if ($t0 !== null && $t0 > 0) { $tRev += $t0; $tGRev += (float)$r0['Gross']; }
}
$tDiff = ($set['PaymentLinesTotal'] !== null && $set['PaymentLinesTotal'] !== '') ? round($tT - (float)$set['PaymentLinesTotal'], 2) : 0.0;
?>
<div class="table-scroll bp-fill"><table class="report-table bp-table" id="bpLines"><thead><tr>
    <th class="num">#</th><th>Order</th><th>Date</th><th>Time</th><th>From</th><th>To</th><th>Tractor</th><th>Trailer</th>
    <th class="num">Gross</th><th class="num">Hourly</th><th class="num">Bonus</th><th class="num">Weekend</th><th class="num">Total</th>
    <th>TMW Bill To</th><th>TMW Delivered</th><th class="num"><span title="TMW revenue: line haul + fuel surcharge + accessorials">TMW Revenue</span></th><th class="num" title="Gross paid divided by the order's TMW revenue (line haul + fuel surcharge + accessorials)">Pay % of Rev</th><th>TMW Tractor</th><th>Check</th><th title="Where else this order was paid">Also paid on</th><th>Note</th></tr>
    <tr class="bp-tot-h"><th data-nosort colspan="8">Total (<?= count($lines) ?> lines)</th>
    <th class="num" data-nosort><?= h(bp_money($tG)) ?></th><th class="num" data-nosort><?= h(bp_money($tH)) ?></th><th class="num" data-nosort><?= h(bp_money($tB)) ?></th><th class="num" data-nosort><?= h(bp_money($tW)) ?></th>
    <th class="num<?= $tDiff != 0.0 ? ' bad' : '' ?>" data-nosort><?= h(bp_money($tT)) ?></th>
    <th data-nosort colspan="2"></th><th class="num" data-nosort><?= $tRev > 0 ? h(bp_money($tRev)) : '' ?></th><th class="num" data-nosort><?= $tRev > 0 ? h(number_format($tGRev / $tRev * 100, 1)) . '%' : '' ?></th>
    <th data-nosort colspan="3"></th><th data-nosort class="<?= $tDiff != 0.0 ? 'bad' : '' ?>" style="white-space:normal"><?= $tDiff != 0.0 ? h('Lines add to ' . bp_money($tT) . ', the pay sheet says ' . bp_money($set['PaymentLinesTotal']) . ' (' . ($tDiff > 0 ? '+' : '') . number_format($tDiff, 2) . ')') : '' ?></th></tr></thead><tbody>
<?php foreach ($lines as $r): ?>
    <tr><td class="num"><?= h($r['LineNum']) ?></td><td><?= h($r['OrderNumber']) ?></td>
        <td data-v="<?= h(substr((string)$r['OrderDate'], 0, 10)) ?>"><?= h(bp_date($r['OrderDate'], false)) ?></td><td><?= h(bp_time($r['OrderDate'])) ?></td>
        <td><?= h($r['ShipCity']) ?></td><td><?= h($r['ConsCity']) ?></td><td><?= h($r['Tractor']) ?></td><td><?= h($r['Trailer']) ?></td>
        <td class="num"><?= h(bp_money($r['Gross'], true)) ?></td><td class="num"><?= h(bp_money($r['Hourly'], true)) ?></td><td class="num"><?= h(bp_money($r['Bonus'], true)) ?></td><td class="num"><?= h(bp_money($r['Weekend'], true)) ?></td><td class="num"><?= h(bp_money($r['Total'])) ?></td>
        <td><?= h($r['BillTo']) ?></td><td data-v="<?= h($r['TmwDate']) ?>"><?= h(bp_date($r['TmwDate'], false)) ?></td><?php $acc = (float)($accOf[trim((string)$r['OrderNumber'])] ?? 0); $tr = bp_tmw_revenue($r['TmwLH'], $r['TmwFsc'], $acc); $rev = ($tr !== null && $tr > 0) ? $tr : null; ?>
        <td class="num" data-v="<?= $tr !== null ? round($tr, 2) : '' ?>"<?= $tr !== null ? ' title="' . h('Line haul ' . bp_money($r['TmwLH']) . ' + fuel surcharge ' . bp_money($r['TmwFsc']) . ' + accessorials ' . bp_money($acc)) . '"' : '' ?>><?= $tr !== null ? h(bp_money($tr)) : '' ?></td>
        <td class="num" data-v="<?= $rev ? round((float)$r['Gross'] / $rev * 100, 2) : '' ?>"><?= $rev ? h(number_format((float)$r['Gross'] / $rev * 100, 1)) . '%' : '' ?></td>
        <td class="<?= $r['InTmw'] && !(int)$r['TractorMatch'] ? 'bad' : '' ?>"><?= h($r['TmwTractor']) ?></td>
        <td><?= bp_check_cell($r, $hasConf) ?></td><td style="white-space:nowrap"><?= ((int)$r['TimesPaid'] > 1 && bp_real_order($r['OrderNumber'])) ? bp_paid_elsewhere_html($dupAt[trim((string)$r['OrderNumber'])] ?? [], $self, $r['LineID']) : '' ?></td><td class="dim" style="white-space:normal;min-width:240px"><?= h($r['Note']) ?><?= bp_confirm_note($r) ?></td></tr>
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
    if (shut[k]) h.classList.add("shut"); apply(h);
    h.addEventListener("click", function (e) {
      if (e.target.closest("a")) return;
      var on = !h.classList.contains("shut");
      Array.prototype.forEach.call(document.querySelectorAll(".bp-h"), function (g) { if ((g.getAttribute("data-grp") || name(g)) === k) { g.classList.toggle("shut", on); apply(g); } });
      if (on) shut[k] = 1; else delete shut[k];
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
</script>


<?php else: /* ---- list views ---- */ ?>
<?php ob_start(); ?>
<div class="sd-tabs"><a href="<?= h($self) ?>?tab=period"<?= $tab === 'period' ? ' class="on"' : '' ?>>Pay period</a><a href="<?= h($self) ?>?tab=review"<?= $tab === 'review' ? ' class="on"' : '' ?>>Lines to review</a><a href="<?= h($self) ?>?tab=deleted"<?= $tab === 'deleted' ? ' class="on"' : '' ?>>Deleted</a><?php if (user_can_access_page('payroll-broker-repeats')): ?><a href="<?= h($self) ?>repeats.php" style="margin-left:auto">Pay repeats &rsaquo;</a><?php endif; ?><?php if (user_can_access_page('payroll-broker-analysis')): ?><a href="<?= h($self) ?>analysis.php"<?= user_can_access_page('payroll-broker-repeats') ? '' : ' style="margin-left:auto"' ?>>Analysis &rsaquo;</a><?php endif; ?></div>
<?php $bpTabs = ob_get_clean(); if ($tab === 'deleted') echo $bpTabs; ?>

<?php if ($tab === 'deleted'): ?>
<p class="dim" style="margin:0 0 8px">Pay sheets that were deleted. They are out of the pay period list, Lines to review, the fuel check and every total. Click View / restore to see one or put it back. Sheets deleted before restore was possible show only what the Task 23 log kept and cannot be restored here; re-import their workbook instead.</p>
<?php if (!$deleted && $err === ''): ?><p class="empty">No pay sheets have been deleted.</p><?php else: ?>
<div class="table-wrap"><table class="data" id="bpDeleted"><thead><tr><th>Deleted</th><th>Unit</th><th>Pay period end</th><th>Driver</th><th class="num">Net pay</th><th class="num">Lines</th><th>By</th><th>Reason</th><th>File</th><th></th></tr></thead><tbody>
<?php foreach ($deleted as $d): if (isset($d['Raw'])): ?><tr><td><?= h($d['At']) ?></td><td colspan="9"><?= h($d['Raw']) ?></td></tr><?php else: ?>
<tr><td><?= h($d['At']) ?></td><td><?= h($d['Unit']) ?></td><td data-v="<?= h($d['PP']) ?>"><?= h(date('M j, Y', strtotime($d['PP']))) ?></td><td><?= h($d['Driver']) ?></td><td class="num" data-v="<?= h($d['Net']) ?>"><?= h(bp_money($d['Net'])) ?></td><td class="num"><?= h($d['Lines']) ?></td><td><?= h($d['By']) ?></td><td><?= h($d['Reason']) ?></td><td class="dim"><?= h($d['File']) ?></td><td><?php if (!empty($d['Restorable'])): ?><a class="bp-link" href="<?= h($self) ?>compare.php?ids=<?= (int)$d['ID'] ?>">View / restore &rsaquo;</a><?php endif; ?></td></tr>
<?php endif; endforeach; ?></tbody></table></div>
<?php bp_sort_js(['bpDeleted']); endif; ?>
<?php elseif ($tab === 'period'): ?>
<form method="get" id="bpForm">
<header id="reportHeader"><div class="controls">
    <input type="hidden" name="tab" value="period">
    <?php $yrs = array_values(array_unique(array_map(fn($x) => (int)substr($x['P'], 0, 4), $periods))); $mn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']; ?>
    <?php $stepKeys = array_values(array_column($periods, 'P')); $pi = array_search($period, $stepKeys, true);
    $stepUrl = function (?string $to) use ($self, $fy, $fm, $ft, $fu, $fc, $fd) { if ($to === null) return null;
        $q = ['tab' => 'period', 'period' => $to]; if ($fy && (int)substr($to, 0, 4) === $fy) $q['y'] = $fy; if ($fm && (int)substr($to, 5, 2) === $fm) $q['m'] = $fm;   // a year or month filter only carries over while the new period is still inside it
        foreach (['tm' => $ft, 'unit' => $fu, 'co' => $fc, 'dr' => $fd] as $k => $v) if ($v !== '') $q[$k] = $v; return $self . '?' . http_build_query($q); }; ?>
    <div class="control-group"><span class="control-group-label">Pay period</span>
        <div class="control-group-row"><select class="unit-select" name="y" data-reset="period"><option value="">All years</option><?php foreach ($yrs as $y): ?><option value="<?= $y ?>"<?= $y === $fy ? ' selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select><select class="unit-select" name="m" data-reset="period"><option value="">All months</option><?php foreach ($mn as $i => $n): ?><option value="<?= $i + 1 ?>"<?= $i + 1 === $fm ? ' selected' : '' ?>><?= h($n) ?></option><?php endforeach; ?></select></div>
        <div class="control-group-row"><select class="unit-select" name="period" id="bpPeriod"><option value="">All periods<?= ($fy || $fm) ? ' in range' : '' ?></option><?php foreach ($periodsIn as $p): ?><option value="<?= h($p['P']) ?>"<?= $p['P'] === $period ? ' selected' : '' ?>><?= h(bp_date($p['P'])) ?> (paid <?= h(bp_date($p['PayDate'], false)) ?>, <?= (int)$p['Units'] ?> units)</option><?php endforeach; ?></select>
        <div class="bp-nav bp-step" aria-label="Pay period"><?php foreach ([['&lsaquo;', 'Previous pay period', $pi !== false ? ($stepKeys[$pi + 1] ?? null) : null], ['&rsaquo;', 'Next pay period', $pi !== false && $pi > 0 ? $stepKeys[$pi - 1] : null]] as [$sym, $ttl, $to]): $u = $stepUrl($to); ?>
        <?php if ($u): ?><a href="<?= h($u) ?>" title="<?= h($ttl . ': ' . bp_date($to)) ?>" aria-label="<?= h($ttl) ?>"><?= $sym ?></a><?php else: ?><span title="<?= h($pi === false ? 'Choose a pay period first' : 'No ' . strtolower($ttl)) ?>"><?= $sym ?></span><?php endif; ?>
    <?php endforeach; ?></div></div></div>
    <div class="control-group"><span class="control-group-label">Who</span>
        <div class="control-group-row"><?php if ($terms): ?><select class="unit-select" name="tm"><option value="">All terminals</option><?php foreach ($terms as $v): ?><option value="<?= h($v) ?>"<?= $v === $ft ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select><?php endif; ?><select class="unit-select" name="unit"><option value="">All units</option><?php foreach ($opt['u'] as $v): ?><option value="<?= h($v) ?>"<?= $v === $fu ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></div>
        <div class="control-group-row"><select class="unit-select" name="co"><option value="">All companies</option><?php foreach ($opt['c'] as $v): ?><option value="<?= h($v) ?>"<?= $v === $fc ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select><select class="unit-select" name="dr"><option value="">All drivers</option><?php foreach ($opt['d'] as $v): ?><option value="<?= h($v) ?>"<?= $v === $fd ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></div>
        <div class="control-group-row"><input type="search" class="text-input" name="q" value="<?= h($qF) ?>" placeholder="unit, company, driver"></div></div>
    <div class="control-group"><span class="control-group-label">Show</span>
        <div class="control-group-row"><select class="unit-select" name="st"><option value="">All</option><option value="review"<?= $stF === 'review' ? ' selected' : '' ?>>To review</option><option value="ok"<?= $stF === 'ok' ? ' selected' : '' ?>>No issues</option><option value="correct"<?= $stF === 'correct' ? ' selected' : '' ?>>Marked correct</option></select></div>
        <div class="control-group-row"><label class="bp-chk"><input type="checkbox" name="sd" value="1"<?= $showDel ? ' checked' : '' ?>> Show deleted</label></div></div>
    <?php if ($rows || $canCmp || $period === '' || $fy || $fm || $fu !== '' || $fc !== '' || $fd !== '' || $ft !== '' || $showDel || $stF !== '' || $qF !== ''): ?><div class="control-group"><span class="control-group-label">Actions</span>
        <?php if ($rows): ?><div class="control-group-row"><a class="bp-first" href="<?= h($self) ?>?id=<?= (int)$rows[0]['SettlementID'] ?>" title="Open the first driver in this list, then step through the drivers with the arrows">Open first driver &rsaquo;</a></div><?php endif; ?>
        <?php if ($canCmp): ?><div class="control-group-row"><button type="button" id="cpGo" disabled title="Tick up to four pay sheets in the list, then compare them side by side to mark them correct or delete them">Compare selected</button></div><?php endif; ?>
        <?php if ($period === '' || $fy || $fm || $fu !== '' || $fc !== '' || $fd !== '' || $ft !== '' || $showDel || $stF !== '' || $qF !== ''): ?><div class="control-group-row"><button type="button" class="small-btn" onclick="location.href='<?= h($self) ?>?tab=period'">Clear filters</button></div><?php endif; ?></div><?php endif; ?>
    <noscript><button type="submit">Show</button></noscript>
</div></header>
</form>
<?= $bpTabs ?>
<?php if ($stF !== '' || $qF !== '') {   // Status and Search narrow the rows (and so the counts and totals below)
    $rows = array_values(array_filter($rows, function ($r) use ($stF, $qF, $flag, $fuelFlag, $repConf) {
        $dl = $r['Deleted'] ?? null; $sid = (int)$r['SettlementID'];
        $rc = $dl ? null : ($repConf[$r['PayPeriodEnd'] . '|' . trim((string)$r['Unit'])] ?? null);
        $rev = !$dl && (($flag[$sid] ?? 0) || ($fuelFlag[$sid] ?? null));
        if ($stF === 'review' && !$rev) return false;
        if ($stF === 'correct' && !$rc) return false;
        if ($stF === 'ok' && ($dl || $rev || $rc)) return false;
        return $qF === '' || stripos(trim((string)$r['Unit']) . ' ' . ($r['Company'] ?? '') . ' ' . ($r['CompanyName'] ?? '') . ' ' . ($r['Driver'] ?? '') . ' ' . ($r['DriverName'] ?? ''), $qF) !== false;
    }));
} ?>
<?php if (!$rows && $err === ''): ?><p class="empty"><?= $periods ? 'No broker pay matches those filters.' : 'No broker pay has been imported yet.' ?></p><?php else:
    $T = ['PaymentLines' => 0, 'MilesLoadedPay' => 0, 'MilesEmptyPay' => 0, 'CementGross' => 0, 'HourlyPay' => 0, 'BonusPay' => 0, 'WeekendPay' => 0, 'OtherEarnings' => 0, 'TotalEarnings' => 0, 'Deductions' => 0, 'NetPay' => 0, 'HoldbackBalance' => 0];
    $live = array_values(array_filter($rows, fn($r) => empty($r['Deleted'])));   // deleted sheets are listed for reference only; they are not in the cards or totals
    foreach ($live as $r) foreach ($T as $k => $_) $T[$k] += (float)$r[$k];
    $negN = count(array_filter($live, fn($r) => (float)$r['NetPay'] < 0));
    $multi = count(array_unique(array_column($rows, 'PayPeriodEnd'))) > 1; ?>
<div class="stat-bar">
    <div class="stat"><span class="k">Units</span><span class="v"><?= count($live) ?></span></div><div class="stat"><span class="k">Loads</span><span class="v"><?= (int)$T['PaymentLines'] ?></span></div>
    <div class="stat"><span class="k">Total earnings</span><span class="v"><?= h(bp_money($T['TotalEarnings'])) ?></span></div><div class="stat"><span class="k">Deductions</span><span class="v"><?= h(bp_money($T['Deductions'])) ?></span></div>
    <div class="stat"><span class="k">Net pay</span><span class="v"><?= h(bp_money($T['NetPay'])) ?></span></div>
    <div class="stat"><span class="k">Negative net pay</span><span class="v<?= $negN ? ' flag' : '' ?>"><?= $negN ?> units</span></div>
</div>
<div class="table-scroll table-fill" data-fit-below>
<table class="report-table bp-table" id="bpPeriodTable"><thead><tr>
    <?php if ($canCmp): ?><th data-nosort title="Tick up to four pay sheets, then click Compare selected"></th><?php endif; ?><?php if ($multi): ?><th>Pay period</th><?php endif; ?><th>Unit</th><th>Company</th><th>Driver</th><th class="num">Loads</th><th class="num" title="Revenue share on the loads">Cement</th><th class="num">Hourly</th><th class="num">Bonus</th><th class="num">Weekend</th><th class="num">Other</th>
    <th class="num">Total Earnings</th><th class="num">Deductions</th><th class="num">Net Pay</th><th class="num">Holdback</th><th title="Payment lines that are not in TMW, paid twice or on a different tractor, and fuel bought but not on the pay sheet">To review</th><?php if ($con): ?><th title="Pay against the union contract, for the locals we hold one for. Open the unit to see each rule">Contract</th><?php endif; ?><th title="Correct: marked correct on Pay Repeats to Review. Deleted: removed from the pay data (Show deleted)">Status</th></tr></thead><tbody>
<?php foreach ($rows as $r): $n = (float)$r['NetPay']; $fl = $flag[(int)$r['SettlementID']] ?? 0; $dl = $r['Deleted'] ?? null; $rc = $dl ? null : ($repConf[$r['PayPeriodEnd'] . '|' . trim((string)$r['Unit'])] ?? null); ?>
    <tr<?= $dl ? ' class="bp-del" title="Deleted ' . h($dl['At']) . ' by ' . h($dl['By']) . ': ' . h($dl['Reason']) . '"' : '' ?>><?php if ($canCmp): ?><td><?php if ((int)$r['SettlementID'] > 0): ?><input type="checkbox" class="cpPick" value="<?= (int)$r['SettlementID'] ?>" aria-label="Compare unit <?= h($r['Unit']) ?>, <?= h(bp_date($r['PayPeriodEnd'])) ?>"><?php endif; ?></td><?php endif; ?><?php if ($multi): ?><td data-v="<?= h($r['PayPeriodEnd']) ?>"><?= h(bp_date($r['PayPeriodEnd'])) ?></td><?php endif; ?><td><?php if ($dl && (int)$r['SettlementID'] > 0): ?><a class="bp-link" href="<?= h($self) ?>compare.php?ids=<?= (int)$r['SettlementID'] ?>" title="View or restore this deleted pay sheet"><?= h($r['Unit']) ?></a><?php elseif ($dl): ?><?= h($r['Unit']) ?><?php else: ?><a class="bp-link" href="<?= h($self) ?>?id=<?= (int)$r['SettlementID'] ?>"><?= h($r['Unit']) ?></a><?php endif; ?></td><td><?= h($r['CompanyName']) ?></td><td><?= h($r['DriverName']) ?></td>
        <td class="num"><?= (int)$r['PaymentLines'] ?></td>
        <td class="num"><?= h(bp_money($r['CementGross'], true)) ?></td>
        <td class="num"><?= h(bp_money($r['HourlyPay'], true)) ?></td><td class="num"><?= h(bp_money($r['BonusPay'], true)) ?></td><td class="num"><?= h(bp_money($r['WeekendPay'], true)) ?></td><td class="num"><?= h(bp_money($r['OtherEarnings'], true)) ?></td>
        <td class="num"><?= ($dl && !empty($dl['Legacy'])) ? '' : h(bp_money($r['TotalEarnings'])) ?></td><td class="num"<?= !empty($r['CarriedFwd']) ? ' title="' . h('Without ' . bp_money($r['CarriedFwd']) . ' carried forward to the next pay') . '"' : '' ?>><?= ($dl && !empty($dl['Legacy'])) ? '' : h(bp_money($r['Deductions'])) ?></td>
        <td class="num <?= $n < 0 ? 'bad' : '' ?>" title="<?= $n < 0 ? 'Negative: deductions with no loads to cover them' : '' ?>"><?= h(bp_money($n)) ?></td><td class="num"><?= h(bp_money($r['HoldbackBalance'], true)) ?></td>
        <?php $ff = $fuelFlag[(int)$r['SettlementID']] ?? null; ?>
        <td class="<?= ($fl || $ff) ? 'warn' : 'dim' ?>" data-v="<?= $fl + ($ff ? 0.5 : 0) ?>"><?= $fl ? '<a class="bp-link" href="' . h($self) . '?id=' . (int)$r['SettlementID'] . '" style="color:inherit">' . $fl . ' line' . ($fl === 1 ? '' : 's') . '</a>' : '' ?><?php if ($ff): ?><?= $fl ? ' &middot; ' : '' ?><a class="bp-link" style="color:inherit" href="<?= h($self) ?>?id=<?= (int)$r['SettlementID'] ?>" title="Pay sheet diesel <?= h(number_format($ff['sheet'], 1)) ?> L, fuel records <?= h(number_format($ff['rec'], 1)) ?> L"><?= $ff['kind'] === 'missing' ? 'Fuel missing' : 'Fuel not in records' ?></a><?php endif; ?></td>
        <?php if ($con): [$cp, $cv] = bc_pill($dl ? null : ($con[(int)$r['SettlementID']] ?? null), $self . '?id=' . (int)$r['SettlementID'] . '#contract'); ?><td data-v="<?= $cv ?>"><?= $cp ?></td><?php endif; ?>
        <td data-v="<?= $dl ? 'Deleted' : ($rc ? 'Correct' : '') ?>"><?php if ($dl): ?><span class="pill pill-failed" title="Deleted <?= h($dl['At']) ?> by <?= h($dl['By']) ?>: <?= h($dl['Reason']) ?>"><span class="pill-dot" aria-hidden="true"></span>Deleted</span><?php elseif ($rc): ?><span class="pill pill-success" title="<?= h(($rc['Note'] ?? '') . ' - ' . $rc['ConfirmedBy'] . ', ' . $rc['At']) ?>"><span class="pill-dot" aria-hidden="true"></span>Correct</span><?php endif; ?></td></tr>
<?php endforeach; ?>
    <tr class="bp-total"><?php if ($canCmp): ?><td></td><?php endif; ?><td>Total</td><?php if ($multi): ?><td></td><?php endif; ?><td></td><td></td><td class="num"><?= (int)$T['PaymentLines'] ?></td>
        <?php foreach (['CementGross', 'HourlyPay', 'BonusPay', 'WeekendPay', 'OtherEarnings', 'TotalEarnings', 'Deductions', 'NetPay', 'HoldbackBalance'] as $k): ?><td class="num"><?= h(bp_money($T[$k], true)) ?></td><?php endforeach; ?><td></td><?php if ($con): ?><td></td><?php endif; ?><td></td></tr>
</tbody></table></div>
<?php if ($con) echo bc_css(); bp_sort_js(['bpPeriodTable']); endif; ?>
<script>
(function () {
  var f = document.getElementById("bpForm"); if (!f) return;
  Array.prototype.forEach.call(f.querySelectorAll("select"), function (s) { s.addEventListener("change", function () {
    if (s.getAttribute("data-reset")) { var p = f.elements["period"]; if (p) p.value = ""; }   // a new year or month starts again from every period in it
    f.submit(); }); });
  var go = document.getElementById("cpGo"), picks = Array.prototype.slice.call(document.querySelectorAll("input.cpPick"));
  if (go) { var sync = function () { var on = picks.filter(function (c) { return c.checked; }); go.disabled = !on.length; go.textContent = on.length ? "Compare selected (" + on.length + ")" : "Compare selected";
      picks.forEach(function (c) { c.disabled = !c.checked && on.length >= 4; }); };   // four at most: the page shows them side by side
    picks.forEach(function (c) { c.addEventListener("change", sync); });
    go.addEventListener("click", function () { var ids = picks.filter(function (c) { return c.checked; }).map(function (c) { return c.value; }); if (ids.length) location.href = "compare.php?ids=" + ids.join(","); }); sync(); }
  var qs = f.querySelector("input[name=q]"); if (qs) qs.addEventListener("change", function () { f.submit(); });
  var sd = f.querySelector("input[name=sd]"); if (sd) sd.addEventListener("change", function () { f.submit(); });
})();
</script>

<?php else: /* review tab */ ?>
<form method="get" id="bpForm">
<header id="reportHeader"><div class="controls">
    <input type="hidden" name="tab" value="review">
    <div class="control-group"><span class="control-group-label">Pay period</span><div class="control-group-row"><select class="unit-select" name="rp"><option value="">All periods</option><?php foreach ($periods as $p): ?><option value="<?= h($p['P']) ?>"<?= $p['P'] === $revPeriod ? ' selected' : '' ?>><?= h(bp_date($p['P'])) ?></option><?php endforeach; ?></select></div></div>
    <?php if ($terms): ?><div class="control-group"><span class="control-group-label">Terminal</span><div class="control-group-row"><select class="unit-select" name="tm"><option value="">All terminals</option><?php foreach ($terms as $v): ?><option value="<?= h($v) ?>"<?= $v === $revTerm ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></div></div><?php endif; ?>
    <div class="control-group"><span class="control-group-label">Status</span><div class="control-group-row"><select class="unit-select" name="status"><option value="">All to review</option><?php foreach (array_merge(['Not in TMW', 'Paid more than once', 'Different tractor', 'No order'], $hasConf ? ['Confirmed OK'] : []) as $s): ?><option value="<?= h($s) ?>"<?= $s === $statusF ? ' selected' : '' ?>><?= h($s) ?></option><?php endforeach; ?></select></div></div>
    <div class="control-group"><span class="control-group-label">Find</span><div class="control-group-row"><input type="search" class="text-input" id="bpFind" placeholder="Unit, driver, order..."></div></div>
    <span class="dim" id="bpCount" style="align-self:center"></span>
    <noscript><button type="submit">Show</button></noscript>
</div></header>
</form>
<?= $bpTabs ?>
<?php if (!$review && $err === ''): ?><p class="empty">Nothing to review: every payment line checks against TMW.</p><?php else: ?>
<div class="table-scroll table-fill" data-fit-below>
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
  var q = document.getElementById("bpFind"), cnt = document.getElementById("bpCount"), tb = document.querySelector("#bpReview tbody");
  if (q && tb) { var rs = Array.prototype.slice.call(tb.children);
    function go() { var v = q.value.trim().toLowerCase(), n = 0; rs.forEach(function (r) { var h = v && r.getAttribute("data-q").indexOf(v) < 0; r.hidden = h; if (!h) n++; }); cnt.textContent = n + " of " + rs.length + " lines"; }
    q.addEventListener("input", go); go(); }
})();
</script>
<?php endif; endif; ?>
<?php echo '</div>'; payroll_shell_end(); ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
