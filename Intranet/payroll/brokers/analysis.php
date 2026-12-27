<?php
// Payroll > Broker Pay Analysis: totals and trends across the broker (owner-operator) pay periods.
// Four tiles on one screen (as on Driver Pay Analysis): Pay periods (with the chart), Units, Customers (pay against TMW revenue) and Deductions. Expand opens one with all its columns.
// ?tab=charges: Charge checks, the second view. The old tab links (period, unit, customer, deduct) open the tiles. Read only (report_ro).
// Tables: dbo.BrokerPaySettlement, BrokerPayItem, BrokerPayFuel, view dbo.vBrokerPayLineCheck; accessorials from dbo.OrderAccessorials.
$pageTitle = 'Broker Pay Analysis';
ini_set('max_execution_time', 120);
require __DIR__ . '/../../includes/functions.php';
require_page_access('payroll-broker-analysis');
require __DIR__ . '/lib.php';
$pdo = get_pdo();

$tab = ($_GET['tab'] ?? '') === 'charges' ? 'charges' : 'all';
$validDate = function ($v) { return (is_string($v) && preg_match('/^\d{4}-\d\d-\d\d$/', $v) && strtotime($v)) ? $v : ''; };
$err = ''; $from = $validDate($_GET['from'] ?? ''); $to = $validDate($_GET['to'] ?? '');
$fy = isset($_GET['y']) ? (int)$_GET['y'] : (($from === '' && $to === '') ? (int)date('Y') : 0); $fm = (int)($_GET['m'] ?? 0); $fp = $validDate($_GET['period'] ?? '');   // Year, Month and one Pay period narrow the range (the old From / To links still work)
$allP = []; try { $allP = $pdo->query("SELECT CONVERT(varchar(10), PayPeriodEnd, 23) AS P FROM dbo.BrokerPaySettlement GROUP BY PayPeriodEnd ORDER BY PayPeriodEnd DESC")->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $eP) { $err = 'The broker pay tables could not be read: ' . safe_err($eP); }
$periodsIn = array_values(array_filter($allP, fn($d) => (!$fy || (int)substr($d, 0, 4) === $fy) && (!$fm || (int)substr($d, 5, 2) === $fm)));
if (!isset($_GET['y']) && $fy && !$periodsIn) { $fy = 0; $periodsIn = array_values(array_filter($allP, fn($d) => !$fm || (int)substr($d, 5, 2) === $fm)); }   // nothing paid yet this year: show every year
if ($fp !== '' && !in_array($fp, $periodsIn, true)) $fp = '';
if ($fp !== '') { $from = $fp; $to = $fp; }
elseif ($fy || $fm) { if ($periodsIn) { $from = end($periodsIn); $to = $periodsIn[0]; } else { $from = '1900-01-01'; $to = '1900-01-02'; } }
$chk = null; $chkErr = '';
$cdef = bp_charge_defaults(); $cre = []; foreach ($cdef as $k => $d) $cre[$k] = trim((string)($_GET['re_' . $k] ?? '')) !== '' ? trim((string)$_GET['re_' . $k]) : $d;
$cexp = []; foreach (['union' => 'ex_union', 'ins' => 'ex_ins', 'oo' => 'ex_oo'] as $k => $q) { $v = str_replace([',', '$', '%', ' '], '', (string)($_GET[$q] ?? '')); $cexp[$k] = is_numeric($v) ? (float)$v : null; }
$cbase = (($_GET['base'] ?? '') === 'CementGross') ? 'CementGross' : 'TotalEarnings'; $cshow = (($_GET['show'] ?? '') === 'all') ? 'all' : 'exc';
$byP = $byU = $byC = $byD = $cats = []; $reviewBy = []; $custErr = '';
$RANGE = " WHERE 1 = 1" . ($from !== '' ? " AND s.PayPeriodEnd >= CAST(:f AS date)" : '') . ($to !== '' ? " AND s.PayPeriodEnd <= CAST(:t AS date)" : '');
$bind = []; if ($from !== '') $bind[':f'] = $from; if ($to !== '') $bind[':t'] = $to;
$run = function (string $sql) use ($pdo, $bind) { $st = $pdo->prepare($sql); $st->execute($bind); return $st->fetchAll(); };

$self = BASE_URL . '/payroll/brokers/analysis.php';
$qs = function (array $x = []) use ($tab, $fy, $fm, $fp) { $q = array_merge(['tab' => $tab === 'charges' ? $tab : '', 'y' => $fy ?: (isset($_GET['y']) ? 'all' : ''), 'm' => $fm ?: '', 'period' => $fp], $x); return http_build_query(array_filter($q, fn($v) => $v !== '')); };
$breadcrumb = '<a href="' . BASE_URL . '/payroll/">Payroll</a> / <a href="' . BASE_URL . '/payroll/brokers/">Broker Pay</a> / Analysis';
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/payroll-shell.php';
payroll_shell_start('payroll-broker-analysis');
$sum = function (array $rows, string $k) { $t = 0.0; foreach ($rows as $r) $t += (float)$r[$k]; return $t; };
$div = fn($a, $b) => $b ? $a / $b : null;
$pct = fn($v) => $v === null ? '' : number_format($v * 100, 1) . '%';
$m = fn($v) => $v === null ? '' : bp_money($v);
$yrs = array_values(array_unique(array_map(fn($d) => (int)substr($d, 0, 4), $allP))); $mn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
$pi = array_search($fp, $periodsIn, true);
$stepU = function (?string $to) use ($self, $tab, $fy, $fm) { if ($to === null) return null; $q = ['tab' => $tab === 'charges' ? $tab : '', 'period' => $to]; $q['y'] = $fy ? (int)substr($to, 0, 4) : 'all'; if ($fm && (int)substr($to, 5, 2) === $fm) $q['m'] = $fm; return $self . '?' . http_build_query(array_filter($q, fn($v) => $v !== '')); };
$ctl = '';
if ($allP) {
ob_start(); ?>
<span class="an-view"><?php foreach (['all' => 'Overview', 'charges' => 'Charge checks'] as $k => $lab): ?><a href="<?= h($self . '?' . $qs(['tab' => $k === 'all' ? '' : $k])) ?>"<?= $tab === $k ? ' class="on"' : '' ?>><?= h($lab) ?></a><?php endforeach; ?></span>
<form method="get" id="anForm" class="dbx-ctl">
    <?php if ($tab === 'charges'): ?><input type="hidden" name="tab" value="charges"><?php endif; ?>
    <select class="month-select" name="y" data-reset="period" title="Year"><option value="all">All years</option><?php foreach ($yrs as $y): ?><option value="<?= $y ?>"<?= $y === $fy ? ' selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select>
    <select class="month-select" name="m" data-reset="period" title="Month"><option value="">All months</option><?php foreach ($mn as $i => $nm): ?><option value="<?= $i + 1 ?>"<?= $fm === $i + 1 ? ' selected' : '' ?>><?= h($nm) ?></option><?php endforeach; ?></select>
    <select class="month-select" name="period" title="Pay period"><option value="">All periods<?= ($fy || $fm) ? ' in range' : '' ?></option><?php foreach ($periodsIn as $p): ?><option value="<?= h($p) ?>"<?= $p === $fp ? ' selected' : '' ?>><?= h(bp_date($p)) ?></option><?php endforeach; ?></select>
    <span class="bp-nav bp-step" aria-label="Pay period"><?php foreach ([['&lsaquo;', 'Previous pay period', $pi !== false ? ($periodsIn[$pi + 1] ?? null) : null], ['&rsaquo;', 'Next pay period', $pi !== false && $pi > 0 ? $periodsIn[$pi - 1] : null]] as [$sym, $ttl, $to2]): $u = $stepU($to2); ?><?php if ($u): ?><a href="<?= h($u) ?>" title="<?= h($ttl . ': ' . bp_date($to2)) ?>" aria-label="<?= h($ttl) ?>"><?= $sym ?></a><?php else: ?><span title="<?= h($pi === false ? 'Choose a pay period first' : 'No ' . strtolower($ttl)) ?>"><?= $sym ?></span><?php endif; ?><?php endforeach; ?></span>
    <?php if ($fy || $fm || $fp !== '' || $from !== '' || $to !== ''): ?><a class="fs-xb" href="<?= h($self . '?' . ($tab === 'charges' ? 'tab=charges&' : '') . 'y=all') ?>">Clear filters</a><?php endif; ?>
    <noscript><button type="submit">Show</button></noscript>
</form>
<?php $ctl = ob_get_clean(); }
payroll_shell_head('Broker Pay Analysis', $ctl);
?>
<style>
.dim { color: var(--ink-soft); }
#anStats{display:grid !important; grid-template-columns:repeat(auto-fit,minmax(98px,1fr)); gap:6px !important; background:none !important; border:0 !important; margin:0 !important; padding:0 !important; height:auto !important; min-height:0 !important;}
#anStats .stat{display:block !important; box-sizing:border-box !important; background:#fff !important; border:1px solid var(--line,#e1e6ef) !important; border-top:3px solid #cfd7e4 !important; border-radius:8px !important; box-shadow:0 1px 3px rgba(20,40,70,.08) !important; padding:3px 8px 4px !important; min-width:0 !important; height:auto !important; min-height:0 !important; flex:none !important;}
#anStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; overflow:hidden; text-overflow:ellipsis;} #anStats .stat .v{font-size:16px !important; font-family:inherit !important;} #anStats .stat .v.flag{color:#b23a2e;}
.an-grid { --an-h: max(340px, calc((100vh - 250px) / 2)); display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 10px; align-items: start; }
@media (max-width: 1100px) { .an-grid { grid-template-columns: minmax(0, 1fr); } }
.an-grid > .fx-card { flex: none !important; min-width: 0; display: flex; flex-direction: column; padding: 8px 10px; height: var(--an-h); box-sizing: border-box; overflow: hidden; }
.an-grid.has-open > .fx-card:not(.open) { display: none; }
.an-grid > .fx-card.open { grid-column: 1 / -1; height: max(420px, calc(100vh - 250px)); }
.fx-fit > .an-grid { flex: 1 1 0; min-height: 0; margin-bottom: 3px; grid-template-rows: minmax(0, 1fr) minmax(0, 1fr); align-items: stretch; }   /* the four tiles share the room down to the bottom of the menu */
.fx-fit > .an-grid > .fx-card, .fx-fit > .an-grid > .fx-card.open { height: auto; min-height: 0; }
.fx-fit > .an-grid.has-open { grid-template-rows: minmax(0, 1fr); }
.an-h { display: flex; align-items: center; justify-content: space-between; gap: 8px; font: 700 13px/20px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: var(--navy, #0e1a2e); min-height: 26px; margin: 0 0 4px; }
.an-h small { font-weight: 400; color: #5b6b7f; font-size: 11px; margin-left: 6px; }
.fs-xb { font: inherit; font-size: 11px; font-weight: 600; padding: 1px 8px; border: 1px solid var(--line, #e1e6ef); border-radius: 6px; background: var(--panel, #fff); color: var(--accent, #2b5d8a); cursor: pointer; } .fs-xb:hover { background: #eef4fc; }
.an-sc { overflow: auto; flex: 1 1 auto; min-height: 0; }
.an-sc thead th { position: sticky; top: 0; z-index: 1; }
.bp-table { width: 100%; }
.bp-table th, .bp-table td { white-space: nowrap; padding: 3px 6px; line-height: 1.25; font-size: 12px; }
.bp-table th { padding: 5px 6px; cursor: pointer; user-select: none; }
.bp-table th:hover { text-decoration: underline; }
.bp-table th.s-asc::after { content: " \25B2"; font-size: 9px; } .bp-table th.s-desc::after { content: " \25BC"; font-size: 9px; }
.bp-table td.num, .bp-table th.num { text-align: right; font-family: var(--font-mono); }
.bp-table td.bad { color: var(--fail); font-weight: 600; }
.bp-table thead tr.bp-total td { position: sticky; top: var(--an-th, 27px); z-index: 1; background: #fff; box-shadow: inset 0 -2px 0 var(--ink); font-weight: 700; border: 0; }
.bp-link { color: var(--accent); font-weight: 600; text-decoration: none; }
.bp-nav { display: inline-flex; gap: 4px; align-items: center; }
.bp-nav a, .bp-nav span { display: inline-flex; align-items: center; justify-content: center; width: 24px; height: 24px; box-sizing: border-box; font-size: 18px; line-height: 1; border: 1px solid #b8c4d4; background: #fff; color: #1d2b3a; text-decoration: none; border-radius: 5px; } .bp-nav span { opacity: .4; }
.an-chart { margin: 8px 0 0; flex: none; }
.an-chart h2 { font-size: 12px; margin: 0 0 2px; padding: 0; border: 0; font-weight: 600; cursor: pointer; user-select: none; }
.an-cc { display: inline-block; width: 14px; transition: transform .12s; } .an-chart.shut .an-cc { transform: rotate(-90deg); } .an-chart.shut > :not(h2) { display: none; }
.an-chart svg { width: 100%; height: auto; display: block; }
.an-chart .gl { stroke: var(--line); stroke-width: 1; } .an-chart .ax { fill: var(--ink-soft); font-size: 11px; }
.an-chart .b1 { fill: var(--accent); } .an-chart .b2 { fill: var(--ink); opacity: .35; } .an-chart rect:hover { opacity: .75; }
.an-key { font-size: 12px; color: var(--ink-soft); margin: 0 0 4px; } .an-key i { display: inline-block; width: 10px; height: 10px; margin: 0 4px 0 10px; vertical-align: -1px; } .an-key i:first-child { margin-left: 0; }
.an-grid > .fx-card:not(.open) .x { display: none; }   /* the less used columns: only when the tile is expanded */
.an-tree tr.an-has { cursor: pointer; } .an-tree tr.an-has:hover td { background: #f1f5fb; } .an-tree tr.an-cat td { border-top: 1px solid var(--line); } .an-tree tr.an-item td { color: var(--ink-soft); } .an-tree th { cursor: default; } .an-tree th:hover { text-decoration: none; }
.an-caret { display: inline-block; width: 16px; font-size: 11px; transition: transform .1s; } .an-tree tr.open .an-caret { transform: rotate(90deg); }
@media (max-width: 1700px) { .an-grid > .fx-card:not(.open) #anU tr > :nth-child(8), .an-grid > .fx-card:not(.open) #anU tr > :nth-child(11) { display: none; } }   /* Share and Avg/period: a narrower window shows them on Expand */
.dbx-ctl { align-items: center; } .dbx-ctl a.fs-xb { display: inline-flex; align-items: center; height: 24px; text-decoration: none; white-space: nowrap; }
.an-view { display: inline-flex; border: 1px solid var(--line, #e1e6ef); border-radius: 6px; overflow: hidden; flex: none; } .an-view a { font-size: 12px; font-weight: 600; padding: 4px 10px; color: var(--accent, #2b5d8a); text-decoration: none; white-space: nowrap; } .an-view a.on { background: var(--accent, #2b5d8a); color: #fff; }
.fx-stack > .an-rules { flex: none !important; padding: 6px 10px !important; overflow: visible !important; display: flex; flex-wrap: wrap; gap: 6px 14px; align-items: flex-end; } .an-rules label { display: flex; flex-direction: column; gap: 2px; font-size: 11px; color: var(--ink-soft); } .an-rules label span { display: flex; gap: 4px; }
.an-rules input, .an-rules select { font: inherit; font-size: 12px; padding: 3px 6px; height: 26px; box-sizing: border-box; border: 1px solid var(--line, #e1e6ef); border-radius: 5px; color: var(--ink); background: #fff; } .an-rules .fs-xb { height: 26px; }
.an-grid.an-two { grid-template-columns: minmax(0, 1fr); } .fx-fit > .an-grid.an-two { grid-template-rows: minmax(0, 2fr) minmax(0, 3fr); } .fx-fit > .an-grid.an-two.has-open { grid-template-rows: minmax(0, 1fr); }   /* charge checks: By unit above, the list below, both the full width */
.an-grid > .fx-card:not(.open) .an-nm { max-width: 150px; overflow: hidden; text-overflow: ellipsis; }
</style>
<?php
fuel_shell_loading();   // the title row and a Loading pill show while the queries below run
try {
    if ($tab === 'all') {
        $byP = $run("SELECT CONVERT(varchar(10), s.PayPeriodEnd, 23) AS P, COUNT(*) AS Units, SUM(s.PaymentLines) AS Loads, SUM(s.CementGross) AS Gross, SUM(s.HourlyPay) AS Hourly, SUM(s.BonusPay) AS Bonus,
                            SUM(s.WeekendPay) AS Weekend, SUM(s.TotalEarnings) AS Earnings, SUM(s.Deductions) AS Deductions, SUM(s.NetPay) AS Net,
                            SUM(ISNULL(s.FuelYardLitres,0) + ISNULL(s.FuelRoadLitres,0)) AS FuelL, SUM(ISNULL(s.DEFLitres,0)) AS DefL
                     FROM dbo.BrokerPaySettlement s $RANGE GROUP BY s.PayPeriodEnd ORDER BY s.PayPeriodEnd");
    }
    if ($tab === 'all') {
        $byU = $run("SELECT LTRIM(RTRIM(s.Unit)) AS Unit, MAX(s.DriverName) AS Driver, MAX(s.CompanyName) AS Company, COUNT(*) AS Periods, SUM(s.PaymentLines) AS Loads, SUM(s.CementGross) AS Gross,
                            SUM(s.TotalEarnings) AS Earnings, SUM(s.Deductions) AS Deductions, SUM(s.NetPay) AS Net, SUM(ISNULL(s.FuelYardLitres,0) + ISNULL(s.FuelRoadLitres,0)) AS FuelL
                     FROM dbo.BrokerPaySettlement s $RANGE GROUP BY LTRIM(RTRIM(s.Unit))");
    }
    if ($tab === 'all') {   // the payment lines against TMW, read once: customers, and the lines that did not check out per pay period (a confirmed duplicate still counts: this is the raw view status)
        try {
            $lines = $run("SELECT CONVERT(varchar(10), s.PayPeriodEnd, 23) AS P, v.[Check Status] AS St, v.[In TMW] AS InT, LTRIM(RTRIM(ISNULL(v.[TMW Bill To], ''))) AS BillTo, LTRIM(RTRIM(CAST(v.[Order Number] AS varchar(30)))) AS O, ISNULL(v.Gross, 0) AS Gross, ISNULL(v.Total, 0) AS Total,
                                  v.[TMW Line Haul] AS LH, v.[TMW Fuel Surcharge] AS FSC
                           FROM dbo.vBrokerPayLineCheck v JOIN dbo.BrokerPaySettlement s ON s.SettlementID = v.SettlementID $RANGE");
            foreach ($lines as $l) if ($l['St'] !== null && !in_array(trim((string)$l['St']), ['OK', 'No order'], true)) $reviewBy[$l['P']] = ($reviewBy[$l['P']] ?? 0) + 1;
            $lines = array_values(array_filter($lines, fn($l) => (int)$l['InT'] === 1));
            $acc = bp_accessorials($pdo, array_column($lines, 'O'));
            foreach ($lines as $l) {
                if (!bp_real_order($l['O'])) continue;
                $k = $l['BillTo'] !== '' ? $l['BillTo'] : '(no customer)';
                $rev = bp_tmw_revenue($l['LH'], $l['FSC'], (float)($acc[$l['O']] ?? 0));
                $byC[$k] ??= ['BillTo' => $k, 'Orders' => [], 'Lines' => 0, 'Gross' => 0.0, 'Total' => 0.0, 'Rev' => 0.0, 'GrossRev' => 0.0];
                $byC[$k]['Orders'][$l['O']] = 1; $byC[$k]['Lines']++; $byC[$k]['Gross'] += (float)$l['Gross']; $byC[$k]['Total'] += (float)$l['Total'];
                if ($rev !== null && $rev > 0) { $byC[$k]['Rev'] += $rev; $byC[$k]['GrossRev'] += (float)$l['Gross']; }
            }
            foreach ($byC as &$c) $c['Orders'] = count($c['Orders']); unset($c);
            usort($byC, fn($a, $b) => $b['Gross'] <=> $a['Gross']);
        } catch (Throwable $e2) { $byC = []; if (!$reviewBy) $reviewBy = null; $custErr = 'The payment line check view could not be read: ' . safe_err($e2); }
    }
    if ($tab === 'charges') {
        $sets = $run("SELECT s.SettlementID, CONVERT(varchar(10), s.PayPeriodEnd, 23) AS P, LTRIM(RTRIM(s.Unit)) AS Unit, s.DriverName, ISNULL(s.TotalEarnings, 0) AS TotalEarnings, ISNULL(s.CementGross, 0) AS CementGross FROM dbo.BrokerPaySettlement s $RANGE ORDER BY s.PayPeriodEnd, s.Unit");
        $itm = $run("SELECT i.SettlementID, ISNULL(i.Category, '') AS Category, LTRIM(RTRIM(ISNULL(i.Item, ''))) AS Item, ISNULL(i.Amount, 0) AS Amount FROM dbo.BrokerPayItem i JOIN dbo.BrokerPaySettlement s ON s.SettlementID = i.SettlementID $RANGE AND i.ItemType = 'Deduction'");
        $chk = bp_charge_checks($sets, $itm, ['re' => $cre, 'exp' => $cexp, 'base' => $cbase]);
    }
    if ($tab === 'all') {
        $rowsD = $run("SELECT i.SettlementID, ISNULL(i.Category, '') AS Category, LTRIM(RTRIM(ISNULL(i.Item, ''))) AS Item, i.Amount, i.HST, i.Total
                     FROM dbo.BrokerPayItem i JOIN dbo.BrokerPaySettlement s ON s.SettlementID = i.SettlementID $RANGE AND i.ItemType = 'Deduction'");
        // the pay sheets are keyed by hand, so one deduction turns up under many spellings ("90 Days Insp", "90 day Inspec", "PM Insp"): group them under one name
        $spell = []; $catSets = [];
        foreach ($rowsD as $r) {
            $key = bp_item_key($r['Category'], $r['Item']);
            $byD[$key] ??= ['Category' => trim($r['Category']), 'Item' => '', 'N' => 0, 'Sets' => [], 'Amount' => 0.0, 'HST' => 0.0, 'Total' => 0.0];
            $byD[$key]['N']++; $byD[$key]['Sets'][$r['SettlementID']] = 1; $byD[$key]['Amount'] += (float)$r['Amount']; $byD[$key]['HST'] += (float)$r['HST']; $byD[$key]['Total'] += (float)$r['Total'];
            $catSets[strtolower(trim($r['Category']))][$r['SettlementID']] = 1;
            $spell[$key][$r['Item']] = ($spell[$key][$r['Item']] ?? 0) + 1;
        }
        foreach ($byD as $k => &$g) {
            arsort($spell[$k]); $names = array_keys($spell[$k]);
            $g['Item'] = bp_item_label($g['Category'], $names[0]); $g['Units'] = count($g['Sets']); $g['Variants'] = $names; unset($g['Sets']);
        } unset($g);
        $byD = array_values($byD); usort($byD, fn($a, $b) => $b['Total'] <=> $a['Total']);
        $cats = [];   // one line per category, with its items to expand
        foreach ($byD as $g) {
            $ck = strtolower($g['Category']);
            $cats[$ck] ??= ['Category' => $g['Category'] !== '' ? $g['Category'] : '(no category)', 'N' => 0, 'Units' => count($catSets[$ck] ?? []), 'Amount' => 0.0, 'HST' => 0.0, 'Total' => 0.0, 'Items' => []];
            foreach (['N', 'Amount', 'HST', 'Total'] as $f) $cats[$ck][$f] += $g[$f];
            $cats[$ck]['Items'][] = $g;
        }
        $cats = array_values($cats); usort($cats, fn($a, $b) => $b['Total'] <=> $a['Total']);
    }
} catch (Throwable $e) {
    $err = 'The broker pay tables could not be read -- has the broker pay import (Task 23) been set up, and SELECT granted to report_ro? ' . safe_err($e);
}
fuel_shell_loaded();
?>
<?php if ($err): ?><div class="fx-card"><p class="bad"><?= h($err) ?></p></div><?php elseif (!$allP): ?><div class="fx-card"><p class="dim">No pay periods have been imported yet.</p></div><?php else:
    $stat = function (array $items): void { echo '<div class="stat-bar" id="anStats">'; foreach ($items as $x) echo '<div class="stat"' . (!empty($x[2]) ? ' title="' . h($x[2]) . '"' : '') . '><span class="k">' . h($x[0]) . '</span><span class="v' . (!empty($x[3]) ? ' flag' : '') . '">' . h((string)$x[1]) . '</span></div>'; echo '</div>'; };
?>
<?php if ($tab === 'all'): ?>
<?php
    $n = count($byP); $tE = $sum($byP, 'Earnings'); $tD = $sum($byP, 'Deductions'); $tN = $sum($byP, 'Net'); $tL = $sum($byP, 'Loads'); $tU = $sum($byP, 'Units'); $rvN = $reviewBy ? array_sum($reviewBy) : 0;
    $best = $byP[0] ?? null; foreach ($byP as $r) if ((float)$r['Earnings'] > (float)$best['Earnings']) $best = $r;
    usort($byU, fn($a, $b) => (float)$b['Earnings'] <=> (float)$a['Earnings']); $cR = $sum($byC, 'Rev'); $cGR = $sum($byC, 'GrossRev');
    $stat([['Pay periods', $n], ['Units paid', count($byU)], ['Loads', number_format($tL)], ['Total earnings', bp_money($tE)], ['Deductions', bp_money($tD)], ['Net pay', bp_money($tN)], ['Avg per unit', $m($div($tE, $tU)), 'Total earnings divided by units paid, per pay period'], ['Avg per load', $m($div($tE, $tL))],
        ['TMW revenue', $custErr ? '' : bp_money($cR), 'Line haul, fuel surcharge and accessorials of the orders paid'], ['Pay % of rev', $pct($div($cGR, $cR)), 'Gross paid divided by TMW revenue'], ['To review', $reviewBy === null ? '' : number_format($rvN), 'Payment lines not OK against TMW (not in TMW, paid twice or on another tractor)', $rvN > 0]]); ?>
<div class="an-grid">
<div class="fx-card"><div class="an-h"><span>Pay periods <small><?= $n ?> in range<?= $best && $n > 1 ? ' &middot; highest ' . h(bp_date($best['P'])) . ', ' . h(bp_money($best['Earnings'])) : '' ?></small></span><button type="button" class="fs-xb an-xb">Expand</button></div>
<?php if (!$byP): ?><p class="dim">No pay periods in that range.</p><?php else: ?>
<div class="an-sc"><table class="report-table bp-table" id="anP"><thead><tr>
    <th>Pay period ending</th><th class="num">Units</th><th class="num">Loads</th><th class="x num">Gross</th><th class="x num">Hourly</th><th class="x num">Bonus</th><th class="x num">Weekend</th><th class="num">Earnings</th><th class="num">Deductions</th><th class="num">Net pay</th>
    <th class="num" title="Total earnings divided by units paid">Avg/unit</th><th class="x num" title="Total earnings divided by payment lines">Avg per load</th><th class="x num" title="Deductions as a share of earnings">Deduct %</th><th class="x num">Fuel L</th><th class="x num">DEF L</th><?php if ($reviewBy !== null): ?><th class="num" title="Payment lines not OK against TMW (not in TMW, paid twice or on another tractor)">Review</th><?php endif; ?></tr>
<tr class="bp-total"><td>Total</td><td class="num"><?= (int)$tU ?></td><td class="num"><?= (int)$tL ?></td><td class="x num"><?= h(bp_money($sum($byP, 'Gross'))) ?></td><td class="x num"><?= h(bp_money($sum($byP, 'Hourly'), true)) ?></td><td class="x num"><?= h(bp_money($sum($byP, 'Bonus'), true)) ?></td><td class="x num"><?= h(bp_money($sum($byP, 'Weekend'), true)) ?></td>
        <td class="num"><?= h(bp_money($tE)) ?></td><td class="num"><?= h(bp_money($tD)) ?></td><td class="num"><?= h(bp_money($tN)) ?></td><td class="num"><?= h($m($div($tE, $tU))) ?></td><td class="x num"><?= h($m($div($tE, $tL))) ?></td><td class="x num"><?= h($pct($div($tD, $tE))) ?></td>
        <td class="x num"><?= h(number_format($sum($byP, 'FuelL'))) ?></td><td class="x num"><?= h(number_format($sum($byP, 'DefL'))) ?></td><?php if ($reviewBy !== null): ?><td class="num"><?= array_sum($reviewBy) ?: '' ?></td><?php endif; ?></tr></thead><tbody>
<?php foreach (array_reverse($byP) as $r): ?>
    <tr><td data-v="<?= h($r['P']) ?>"><a class="bp-link" href="<?= h(BASE_URL) ?>/payroll/brokers/?period=<?= h($r['P']) ?>"><?= h(bp_date($r['P'])) ?></a></td><td class="num"><?= (int)$r['Units'] ?></td><td class="num"><?= (int)$r['Loads'] ?></td>
        <td class="x num"><?= h(bp_money($r['Gross'])) ?></td><td class="x num"><?= h(bp_money($r['Hourly'], true)) ?></td><td class="x num"><?= h(bp_money($r['Bonus'], true)) ?></td><td class="x num"><?= h(bp_money($r['Weekend'], true)) ?></td>
        <td class="num"><?= h(bp_money($r['Earnings'])) ?></td><td class="num"><?= h(bp_money($r['Deductions'])) ?></td><td class="num"><?= h(bp_money($r['Net'])) ?></td>
        <td class="num"><?= h($m($div((float)$r['Earnings'], (int)$r['Units']))) ?></td><td class="x num"><?= h($m($div((float)$r['Earnings'], (int)$r['Loads']))) ?></td><td class="x num"><?= h($pct($div((float)$r['Deductions'], (float)$r['Earnings']))) ?></td>
        <td class="x num"><?= h(number_format((float)$r['FuelL'])) ?></td><td class="x num"><?= h(number_format((float)$r['DefL'])) ?></td>
<?php if ($reviewBy !== null): $rv = $reviewBy[$r['P']] ?? 0; ?><td class="num<?= $rv ? ' bad' : '' ?>"><?= $rv ?: '' ?></td><?php endif; ?></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php   // bar chart: earnings and net pay per pay period (one hue for earnings, a neutral for net; hover a bar for the figures)
    $W = 1400; $H = 130; $L = 64; $B = 26; $T = 8; $mx = 0; foreach ($byP as $r) $mx = max($mx, (float)$r['Earnings'], (float)$r['Net']);
    $mx = $mx > 0 ? $mx : 1; $mag = pow(10, floor(log10($mx))); $step = $mag; foreach ([1, 2, 2.5, 5, 10] as $f) { if ($mx / ($f * $mag) <= 5) { $step = $f * $mag; break; } } $top = ceil($mx / $step) * $step;
    $slot = ($W - $L - 8) / $n; $bw = max(2, min(22, $slot / 2 - 2)); $ph = $H - $B - $T; ?>
<div class="an-chart" id="anChart"><h2 id="anChartH" title="Click to shrink or expand the chart"><span class="an-cc" aria-hidden="true">&#9662;</span> Earnings and net pay by pay period</h2>
<div class="an-key"><i style="background:var(--accent)"></i>Earnings<i style="background:var(--ink);opacity:.35"></i>Net pay</div>
<svg viewBox="0 0 <?= $W ?> <?= $H ?>" role="img" aria-label="Earnings and net pay by pay period">
<?php for ($g = 0; $g <= $top + 0.001; $g += $step): $y = $T + $ph - $ph * $g / $top; ?>
    <line class="gl" x1="<?= $L ?>" x2="<?= $W ?>" y1="<?= round($y, 1) ?>" y2="<?= round($y, 1) ?>"/><text class="ax" x="<?= $L - 6 ?>" y="<?= round($y + 4, 1) ?>" text-anchor="end">$<?= h(number_format($g)) ?></text>
<?php endfor; foreach ($byP as $i => $r): $x = $L + $slot * $i + ($slot - 2 * $bw - 2) / 2; $he = $ph * max(0, (float)$r['Earnings']) / $top; $hn = $ph * max(0, (float)$r['Net']) / $top; ?>
    <rect class="b1" x="<?= round($x, 1) ?>" y="<?= round($T + $ph - $he, 1) ?>" width="<?= round($bw, 1) ?>" height="<?= round($he, 1) ?>" rx="2"><title><?= h(bp_date($r['P']) . ': earnings ' . bp_money($r['Earnings']) . ', net ' . bp_money($r['Net']) . ', ' . (int)$r['Units'] . ' units') ?></title></rect>
    <rect class="b2" x="<?= round($x + $bw + 2, 1) ?>" y="<?= round($T + $ph - $hn, 1) ?>" width="<?= round($bw, 1) ?>" height="<?= round($hn, 1) ?>" rx="2"><title><?= h(bp_date($r['P']) . ': net ' . bp_money($r['Net'])) ?></title></rect>
<?php if ($n <= 14 || $i % max(1, (int)ceil($n / 14)) === 0): ?><text class="ax" x="<?= round($x + $bw + 1, 1) ?>" y="<?= $H - 8 ?>" text-anchor="middle"><?= h(date('M j', strtotime($r['P']))) ?></text><?php endif; ?>
<?php endforeach; ?>
</svg></div>
<?php endif; ?></div>
<div class="fx-card"><div class="an-h"><span>Units <small><?= count($byU) ?> paid<?= $byU ? ' &middot; top ' . h($byU[0]['Unit']) . ', ' . h(bp_money($byU[0]['Earnings'])) : '' ?></small></span><button type="button" class="fs-xb an-xb">Expand</button></div>
<?php if (!$byU): ?><p class="dim">No pay in that range.</p><?php else: $tE = $sum($byU, 'Earnings'); $tD = $sum($byU, 'Deductions'); $tN = $sum($byU, 'Net'); $tL = $sum($byU, 'Loads'); $tG = $sum($byU, 'Gross'); $tPer = $sum($byU, 'Periods'); ?>
<div class="an-sc"><table class="report-table bp-table" id="anU"><thead><tr>
    <th>Unit</th><th>Driver</th><th class="x">Company</th><th class="num">Periods</th><th class="num">Loads</th><th class="x num">Gross</th><th class="num">Earnings</th><th class="num" title="Share of all earnings in the range">Share</th><th class="num">Deductions</th><th class="num">Net pay</th>
    <th class="num" title="Earnings per pay period the unit was paid in">Avg/period</th><th class="x num">Avg per load</th><th class="x num">Loads per period</th><th class="x num">Fuel L</th></tr>
<tr class="bp-total"><td>Total</td><td></td><td class="x"></td><td class="num"><?= (int)$tPer ?></td><td class="num"><?= (int)$tL ?></td><td class="x num"><?= h(bp_money($tG)) ?></td><td class="num"><?= h(bp_money($tE)) ?></td><td class="num">100.0%</td><td class="num"><?= h(bp_money($tD)) ?></td><td class="num"><?= h(bp_money($tN)) ?></td><td class="num"><?= h($m($div($tE, $tPer))) ?></td><td class="x num"><?= h($m($div($tE, $tL))) ?></td><td class="x num"><?= h(number_format($div($tL, $tPer) ?? 0, 1)) ?></td><td class="x num"><?= h(number_format($sum($byU, 'FuelL'))) ?></td></tr></thead><tbody>
<?php foreach ($byU as $r): ?>
    <tr><td><b><?= h($r['Unit']) ?></b></td><td class="an-nm" title="<?= h($r['Driver']) ?>"><?= h($r['Driver']) ?></td><td class="x"><?= h($r['Company']) ?></td><td class="num"><?= (int)$r['Periods'] ?></td><td class="num"><?= (int)$r['Loads'] ?></td><td class="x num"><?= h(bp_money($r['Gross'])) ?></td>
        <td class="num"><?= h(bp_money($r['Earnings'])) ?></td><td class="num"><?= h($pct($div((float)$r['Earnings'], $tE))) ?></td><td class="num"><?= h(bp_money($r['Deductions'])) ?></td><td class="num"><?= h(bp_money($r['Net'])) ?></td>
        <td class="num"><?= h($m($div((float)$r['Earnings'], (int)$r['Periods']))) ?></td><td class="x num"><?= h($m($div((float)$r['Earnings'], (int)$r['Loads']))) ?></td><td class="x num"><?= h(number_format($div((float)$r['Loads'], (int)$r['Periods']) ?? 0, 1)) ?></td><td class="x num"><?= h(number_format((float)$r['FuelL'])) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?></div>
<div class="fx-card"><div class="an-h"><span>Customers <small><?= count($byC) ?> &middot; pay against TMW revenue</small></span><button type="button" class="fs-xb an-xb">Expand</button></div>
<?php if ($custErr): ?><p class="bad"><?= h($custErr) ?></p><?php elseif (!$byC): ?><p class="dim">No payment lines matched to TMW orders in that range.</p><?php else: $tO = $sum($byC, 'Orders'); $tG = $sum($byC, 'Gross'); $tR = $cR; $tGR = $cGR; $tT = $sum($byC, 'Total'); ?>
<div class="an-sc"><table class="report-table bp-table" id="anC"><thead><tr>
    <th title="TMW Bill To">Customer</th><th class="num">Orders</th><th class="x num">Lines</th><th class="num">Gross paid</th><th class="x num">Total paid</th><th class="num">TMW revenue</th><th class="num">Pay % of Rev</th><th class="num" title="TMW revenue less gross paid">Revenue less pay</th><th class="x num">Avg gross per order</th></tr>
<tr class="bp-total"><td>Total</td><td class="num"><?= (int)$tO ?></td><td class="x num"><?= (int)$sum($byC, 'Lines') ?></td><td class="num"><?= h(bp_money($tG)) ?></td><td class="x num"><?= h(bp_money($tT)) ?></td><td class="num"><?= h(bp_money($tR)) ?></td><td class="num"><?= h($pct($div($tGR, $tR))) ?></td><td class="num"><?= h(bp_money($tR - $tGR)) ?></td><td class="x num"><?= h($m($div($tG, $tO))) ?></td></tr></thead><tbody>
<?php foreach ($byC as $r): $p = $div($r['GrossRev'], $r['Rev']); ?>
    <tr><td><?= h($r['BillTo']) ?></td><td class="num"><?= (int)$r['Orders'] ?></td><td class="x num"><?= (int)$r['Lines'] ?></td><td class="num"><?= h(bp_money($r['Gross'])) ?></td><td class="x num"><?= h(bp_money($r['Total'])) ?></td>
        <td class="num"><?= h($m($r['Rev'] > 0 ? $r['Rev'] : null)) ?></td><td class="num" data-v="<?= $p !== null ? round($p * 100, 2) : '' ?>"><?= h($pct($p)) ?></td><td class="num"><?= h($m($r['Rev'] > 0 ? $r['Rev'] - $r['GrossRev'] : null)) ?></td><td class="x num"><?= h($m($div($r['Gross'], $r['Orders']))) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?></div>
<div class="fx-card"><div class="an-h"><span>Deductions <small><?= count($cats) ?> categories &middot; click one to see its items</small></span><?php if ($byD): ?><button type="button" class="fs-xb" id="anAll" style="margin-left:auto">Show all items</button><?php endif; ?><button type="button" class="fs-xb an-xb">Expand</button></div>
<?php if (!$byD): ?><p class="dim">No deductions in that range.</p><?php else: $tA = $sum($byD, 'Amount'); $tH = $sum($byD, 'HST'); $tT = $sum($byD, 'Total'); ?>
<div class="an-sc"><table class="report-table bp-table an-tree" id="anD"><thead><tr>
    <th>Category / item</th><th class="num">Times</th><th class="num">Units</th><th class="num">Amount</th><th class="num">HST</th><th class="num">Total</th><th class="num" title="Share of all deductions">Share</th><th class="num">Avg each</th></tr>
<tr class="bp-total"><td>Total</td><td class="num"><?= (int)$sum($byD, 'N') ?></td><td></td><td class="num"><?= h(bp_money($tA)) ?></td><td class="num"><?= h(bp_money($tH, true)) ?></td><td class="num"><?= h(bp_money($tT)) ?></td><td class="num">100.0%</td><td></td></tr></thead><tbody>
<?php foreach ($cats as $ci => $c): $many = count($c['Items']) > 1; ?>
    <tr class="an-cat<?= $many ? ' an-has' : '' ?>" data-c="<?= $ci ?>"><td><?= $many ? '<span class="an-caret">&#9656;</span>' : '<span class="an-caret" style="visibility:hidden">&#9656;</span>' ?><b><?= h($c['Category']) ?></b><?= $many ? ' <span class="dim">(' . count($c['Items']) . ' items)</span>' : '' ?></td><td class="num"><?= (int)$c['N'] ?></td><td class="num"><?= (int)$c['Units'] ?></td><td class="num"><?= h(bp_money($c['Amount'])) ?></td><td class="num"><?= h(bp_money($c['HST'], true)) ?></td><td class="num"><b><?= h(bp_money($c['Total'])) ?></b></td><td class="num"><?= h($pct($div($c['Total'], $tT))) ?></td><td class="num"><?= h($m($div($c['Total'], $c['N']))) ?></td></tr>
<?php if ($many) foreach ($c['Items'] as $r): ?>
    <tr class="an-item" data-c="<?= $ci ?>" hidden><td style="padding-left:30px"<?= count($r['Variants']) > 1 ? ' title="' . h('Keyed as: ' . implode('; ', $r['Variants'])) . '"' : '' ?>><?= h($r['Item']) ?><?= count($r['Variants']) > 1 ? ' <span class="dim">(' . count($r['Variants']) . ' spellings)</span>' : '' ?></td><td class="num"><?= (int)$r['N'] ?></td><td class="num"><?= (int)$r['Units'] ?></td><td class="num"><?= h(bp_money($r['Amount'])) ?></td><td class="num"><?= h(bp_money($r['HST'], true)) ?></td><td class="num"><?= h(bp_money($r['Total'])) ?></td><td class="num"><?= h($pct($div((float)$r['Total'], $tT))) ?></td><td class="num"><?= h($m($div((float)$r['Total'], (int)$r['N']))) ?></td></tr>
<?php endforeach; endforeach; ?>
</tbody></table></div>
<script>
(function () {
  var t = document.getElementById("anD"); if (!t) return;
  function set(c, open) { var cat = t.querySelector('tr.an-cat[data-c="' + c + '"]'); if (!cat) return; cat.classList.toggle("open", open);
    Array.prototype.forEach.call(t.querySelectorAll('tr.an-item[data-c="' + c + '"]'), function (r) { r.hidden = !open; }); }
  t.addEventListener("click", function (e) { var r = e.target.closest("tr.an-has"); if (!r) return; set(r.getAttribute("data-c"), !r.classList.contains("open")); });
  var all = document.getElementById("anAll"), open = false;
  all.addEventListener("click", function (e) { e.preventDefault(); open = !open; all.textContent = open ? "Hide all items" : "Show all items";
    Array.prototype.forEach.call(t.querySelectorAll("tr.an-has"), function (r) { set(r.getAttribute("data-c"), open); }); });
})();
</script>
<?php endif; ?></div>
</div>

<?php else: $K = ['union' => 'Union dues', 'ins' => 'Insurance', 'oo' => 'O/O insurance']; /* ---- charge checks ---- */ ?>
<?php if (!$chk || !$chk['rows']): ?><div class="fx-card"><p class="dim">No pay sheets in that range.</p></div><?php else:
    $nR = count($chk['rows']); $bad = array_values(array_filter($chk['rows'], fn($r) => $r['Issues'] > 0)); $show = $cshow === 'all' ? $chk['rows'] : $bad;
    $uf = function ($k, $v) { return $v === null ? 'not found' : ($k === 'ins' ? rtrim(rtrim(number_format($v, 2), '0'), '.') . '%' : bp_money($v)); };
    $its = [['Pay sheets checked', $nR], ['With an exception', count($bad), '', count($bad) > 0]];
    foreach ($K as $k => $lab) {
        $nb = 0; foreach ($chk['rows'] as $r) if ($r['c'][$k]['Status'] !== '') $nb++;
        $mt = $chk['matched'][$k] ? 'Matched deductions: ' . implode('; ', array_slice($chk['matched'][$k], 0, 12)) . (count($chk['matched'][$k]) > 12 ? ' ...' : '') : 'No deduction matched the words: change them to match how the pay sheet names it';
        $its[] = [$lab . ' expected', $chk['matched'][$k] ? $uf($k, $chk['usual'][$k]) : 'nothing matched', $mt, !$chk['matched'][$k]]; $its[] = [$lab . ' flagged', $nb, $mt, $nb > 0];
    }
    $stat($its); ?>
<div class="fx-card an-rules">
<?php foreach ($K as $k => $lab): ?>
    <label><?= h($lab) ?><span><input form="anForm" type="text" name="re_<?= $k ?>" value="<?= h($cre[$k] === $cdef[$k] ? '' : $cre[$k]) ?>" placeholder="<?= h($cdef[$k]) ?>" title="Words to match in the deduction name" size="20" autocomplete="off"><input form="anForm" type="text" name="ex_<?= $k ?>" value="<?= $cexp[$k] !== null ? h($cexp[$k]) : '' ?>" placeholder="<?= $chk['usual'][$k] !== null && $cexp[$k] === null ? h(rtrim(rtrim(number_format($chk['usual'][$k], 2), '0'), '.')) . ' usual' : 'usual' ?>" title="<?= $k === 'ins' ? 'Expected percent' : 'Expected dollars' ?>" size="10" autocomplete="off"></span></label>
<?php endforeach; ?>
    <label>Percent of<select form="anForm" name="base"><option value="TotalEarnings"<?= $cbase === 'TotalEarnings' ? ' selected' : '' ?>>Total earnings</option><option value="CementGross"<?= $cbase === 'CementGross' ? ' selected' : '' ?>>Gross (loads)</option></select></label>
    <label>Show<select form="anForm" name="show"><option value="exc"<?= $cshow === 'exc' ? ' selected' : '' ?>>Exceptions only</option><option value="all"<?= $cshow === 'all' ? ' selected' : '' ?>>Every pay sheet</option></select></label>
    <button form="anForm" type="submit" class="fs-xb">Check</button>
</div>
<div class="an-grid an-two">
<div class="fx-card"><div class="an-h"><span>By unit <small><?= count($chk['units']) ?> units</small></span><button type="button" class="fs-xb an-xb">Expand</button></div>
<div class="an-sc"><table class="report-table bp-table" id="anCU"><thead><tr><th>Unit</th><th>Driver</th><th class="num">Sheets</th>
<?php foreach ($K as $lab): ?><th class="num" title="Pay sheets charged <?= h($lab) ?>"><?= h($lab) ?></th><th class="num" title="<?= h($lab) ?>: pay sheets flagged">Flagged</th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($chk['units'] as $u): ?>
    <tr><td><b><?= h($u['Unit']) ?></b></td><td><?= h($u['Driver']) ?></td><td class="num"><?= (int)$u['Periods'] ?></td>
<?php foreach ($K as $k => $lab): $x = $u['k'][$k]; ?><td class="num"><?= (int)$x['n'] ?></td><td class="num<?= $x['bad'] ? ' bad' : '' ?>"><?= $x['bad'] ?: '' ?></td><?php endforeach; ?></tr>
<?php endforeach; ?>
</tbody></table></div>
</div>
<div class="fx-card"><div class="an-h"><span><?= $cshow === 'all' ? 'Every pay sheet' : 'Exceptions' ?> <small><?= count($show) ?></small></span><button type="button" class="fs-xb an-xb">Expand</button></div>
<?php if (!$show): ?><p class="dim">Nothing to flag: every charge is at the expected amount.</p><?php else: ?>
<div class="an-sc"><table class="report-table bp-table" id="anCX"><thead><tr><th>Pay period ending</th><th>Unit</th><th>Driver</th><th class="num">Earnings</th>
<?php foreach ($K as $k => $lab): ?><th class="num"><?= h($lab) ?></th><?php if ($k === 'ins'): ?><th class="num">Rate</th><?php endif; ?><th title="<?= h($lab) ?> check">Check</th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($show as $r): ?>
    <tr><td data-v="<?= h($r['P']) ?>"><?= h(bp_date($r['P'])) ?></td><td><b><?= h($r['Unit']) ?></b></td><td><?= h($r['Driver']) ?></td><td class="num"><?= h(bp_money($r['Earnings'])) ?></td>
<?php foreach ($K as $k => $lab): $c = $r['c'][$k]; ?>
        <td class="num"><?= $c['N'] ? h(bp_money($c['Amt'])) : '' ?></td><?php if ($k === 'ins'): ?><td class="num"><?= $c['Pct'] !== null ? h(number_format($c['Pct'], 2)) . '%' : '' ?></td><?php endif; ?>
        <td<?= $c['Status'] !== '' ? ' class="bad"' : ' class="dim"' ?>><?= $c['Status'] !== '' ? h($c['Status']) . ($c['Diff'] !== null ? h(' (' . ($c['Diff'] > 0 ? '+' : '-') . bp_money(abs($c['Diff'])) . ')') : '') : ($c['Exp'] !== null ? 'OK' : '') ?></td>
<?php endforeach; ?></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?></div>
</div>
<?php endif; ?>
<?php endif; ?>
<script>(function () { var f = document.getElementById("anForm"); if (!f) return; Array.prototype.forEach.call(f.elements, function (s) { if (s.tagName !== "SELECT") return; s.addEventListener("change", function () { if (s.getAttribute("data-reset")) { var pp = f.elements["period"]; if (pp) pp.value = ""; } f.submit(); }); }); })();</script>
<script>
(function () {   // the chart's heading shrinks / expands it (remembered)
  var c = document.getElementById("anChart"), h = document.getElementById("anChartH"); if (!c || !h) return;
  try { if (localStorage.getItem("anChartShut") === "1") c.classList.add("shut"); } catch (e) { }
  h.addEventListener("click", function () { var on = c.classList.toggle("shut"); try { localStorage.setItem("anChartShut", on ? "1" : "0"); } catch (e) { } });
})();
</script>
<script>
Array.prototype.forEach.call(document.querySelectorAll(".an-sc table"), function (t) { var th = t.querySelector("thead th"); if (th) t.style.setProperty("--an-th", th.offsetHeight + "px"); });
Array.prototype.forEach.call(document.querySelectorAll(".an-xb"), function (b) { b.addEventListener("click", function () { var c = b.closest(".fx-card"), on = c.classList.toggle("open"); b.textContent = on ? "Collapse" : "Expand"; c.parentNode.classList.toggle("has-open", on); }); });
</script>
<?php bp_sort_js(['anP', 'anU', 'anC', 'anCU', 'anCX']); ?>
<?php endif; ?>
<?php payroll_shell_end(); ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
