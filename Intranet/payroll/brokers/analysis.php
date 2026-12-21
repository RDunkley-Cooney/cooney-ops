<?php
// Payroll > Broker Pay Analysis: totals and trends across the broker (owner-operator) pay periods.
// Tabs: Pay periods (trend + chart), Units, Customers (pay against TMW revenue), Deductions. Read only (report_ro).
// Tables: dbo.BrokerPaySettlement, BrokerPayItem, BrokerPayFuel, view dbo.vBrokerPayLineCheck; accessorials from dbo.OrderAccessorials.
$pageTitle = 'Broker Pay Analysis';
ini_set('max_execution_time', 120);
require __DIR__ . '/../../includes/functions.php';
require_page_access('payroll-broker-analysis');
require __DIR__ . '/lib.php';
$pdo = get_pdo();

$tabs = ['period' => 'Pay periods', 'unit' => 'Units', 'customer' => 'Customers', 'deduct' => 'Deductions', 'charges' => 'Charge checks'];
$tab = array_key_exists($_GET['tab'] ?? '', $tabs) ? $_GET['tab'] : 'period';
$validDate = function ($v) { return (is_string($v) && preg_match('/^\d{4}-\d\d-\d\d$/', $v) && strtotime($v)) ? $v : ''; };
$err = ''; $periods = []; $from = $validDate($_GET['from'] ?? ''); $to = $validDate($_GET['to'] ?? '');
$fy = isset($_GET['y']) ? (int)$_GET['y'] : (($from === '' && $to === '') ? (int)date('Y') : 0); $fm = (int)($_GET['m'] ?? 0); $fp = $validDate($_GET['period'] ?? '');   // Year, Month and one Pay period narrow the range (the old From / To links still work)
$allP = []; try { $allP = $pdo->query("SELECT CONVERT(varchar(10), PayPeriodEnd, 23) AS P FROM dbo.BrokerPaySettlement GROUP BY PayPeriodEnd ORDER BY PayPeriodEnd DESC")->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $eP) { }
$periodsIn = array_values(array_filter($allP, fn($d) => (!$fy || (int)substr($d, 0, 4) === $fy) && (!$fm || (int)substr($d, 5, 2) === $fm)));
if (!isset($_GET['y']) && $fy && !$periodsIn) { $fy = 0; $periodsIn = array_values(array_filter($allP, fn($d) => !$fm || (int)substr($d, 5, 2) === $fm)); }   // nothing paid yet this year: show every year
if ($fp !== '' && !in_array($fp, $periodsIn, true)) $fp = '';
if ($fp !== '') { $from = $fp; $to = $fp; }
elseif ($fy || $fm) { if ($periodsIn) { $from = end($periodsIn); $to = $periodsIn[0]; } else { $from = '1900-01-01'; $to = '1900-01-02'; } }
$chk = null; $chkErr = '';
$cdef = bp_charge_defaults(); $cre = []; foreach ($cdef as $k => $d) $cre[$k] = trim((string)($_GET['re_' . $k] ?? '')) !== '' ? trim((string)$_GET['re_' . $k]) : $d;
$cexp = []; foreach (['union' => 'ex_union', 'ins' => 'ex_ins', 'oo' => 'ex_oo'] as $k => $q) { $v = str_replace([',', '$', '%', ' '], '', (string)($_GET[$q] ?? '')); $cexp[$k] = is_numeric($v) ? (float)$v : null; }
$cbase = (($_GET['base'] ?? '') === 'CementGross') ? 'CementGross' : 'TotalEarnings'; $cshow = (($_GET['show'] ?? '') === 'all') ? 'all' : 'exc';
$byP = $byU = $byC = $byD = []; $reviewBy = []; $custErr = '';
$RANGE = " WHERE 1 = 1" . ($from !== '' ? " AND s.PayPeriodEnd >= CAST(:f AS date)" : '') . ($to !== '' ? " AND s.PayPeriodEnd <= CAST(:t AS date)" : '');
$bind = []; if ($from !== '') $bind[':f'] = $from; if ($to !== '') $bind[':t'] = $to;
$run = function (string $sql) use ($pdo, $bind) { $st = $pdo->prepare($sql); $st->execute($bind); return $st->fetchAll(); };

try {
    $periods = $pdo->query("SELECT CONVERT(varchar(10), PayPeriodEnd, 23) AS P FROM dbo.BrokerPaySettlement GROUP BY PayPeriodEnd ORDER BY PayPeriodEnd DESC")->fetchAll(PDO::FETCH_COLUMN);
    if ($tab === 'period' || $tab === 'unit') {
        $byP = $run("SELECT CONVERT(varchar(10), s.PayPeriodEnd, 23) AS P, COUNT(*) AS Units, SUM(s.PaymentLines) AS Loads, SUM(s.CementGross) AS Gross, SUM(s.HourlyPay) AS Hourly, SUM(s.BonusPay) AS Bonus,
                            SUM(s.WeekendPay) AS Weekend, SUM(s.TotalEarnings) AS Earnings, SUM(s.Deductions) AS Deductions, SUM(s.NetPay) AS Net,
                            SUM(ISNULL(s.FuelYardLitres,0) + ISNULL(s.FuelRoadLitres,0)) AS FuelL, SUM(ISNULL(s.DEFLitres,0)) AS DefL
                     FROM dbo.BrokerPaySettlement s $RANGE GROUP BY s.PayPeriodEnd ORDER BY s.PayPeriodEnd");
    }
    if ($tab === 'period') {
        try {   // payment lines that did not check out against TMW, per pay period (a confirmed duplicate still counts here: this is the raw view status)
            foreach ($run("SELECT CONVERT(varchar(10), s.PayPeriodEnd, 23) AS P, COUNT(*) AS N FROM dbo.vBrokerPayLineCheck v JOIN dbo.BrokerPaySettlement s ON s.SettlementID = v.SettlementID $RANGE AND v.[Check Status] NOT IN ('OK', 'No order') GROUP BY s.PayPeriodEnd") as $r) $reviewBy[$r['P']] = (int)$r['N'];
        } catch (Throwable $e1) { $reviewBy = null; }
    }
    if ($tab === 'unit') {
        $byU = $run("SELECT LTRIM(RTRIM(s.Unit)) AS Unit, MAX(s.DriverName) AS Driver, MAX(s.CompanyName) AS Company, COUNT(*) AS Periods, SUM(s.PaymentLines) AS Loads, SUM(s.CementGross) AS Gross,
                            SUM(s.TotalEarnings) AS Earnings, SUM(s.Deductions) AS Deductions, SUM(s.NetPay) AS Net, SUM(ISNULL(s.FuelYardLitres,0) + ISNULL(s.FuelRoadLitres,0)) AS FuelL
                     FROM dbo.BrokerPaySettlement s $RANGE GROUP BY LTRIM(RTRIM(s.Unit))");
    }
    if ($tab === 'customer') {
        try {
            $lines = $run("SELECT LTRIM(RTRIM(ISNULL(v.[TMW Bill To], ''))) AS BillTo, LTRIM(RTRIM(CAST(v.[Order Number] AS varchar(30)))) AS O, ISNULL(v.Gross, 0) AS Gross, ISNULL(v.Total, 0) AS Total,
                                  v.[TMW Line Haul] AS LH, v.[TMW Fuel Surcharge] AS FSC
                           FROM dbo.vBrokerPayLineCheck v JOIN dbo.BrokerPaySettlement s ON s.SettlementID = v.SettlementID $RANGE AND v.[In TMW] = 1");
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
        } catch (Throwable $e2) { $custErr = 'The payment line check view could not be read: ' . safe_err($e2); }
    }
    if ($tab === 'charges') {
        $sets = $run("SELECT s.SettlementID, CONVERT(varchar(10), s.PayPeriodEnd, 23) AS P, LTRIM(RTRIM(s.Unit)) AS Unit, s.DriverName, ISNULL(s.TotalEarnings, 0) AS TotalEarnings, ISNULL(s.CementGross, 0) AS CementGross FROM dbo.BrokerPaySettlement s $RANGE ORDER BY s.PayPeriodEnd, s.Unit");
        $itm = $run("SELECT i.SettlementID, ISNULL(i.Category, '') AS Category, LTRIM(RTRIM(ISNULL(i.Item, ''))) AS Item, ISNULL(i.Amount, 0) AS Amount FROM dbo.BrokerPayItem i JOIN dbo.BrokerPaySettlement s ON s.SettlementID = i.SettlementID $RANGE AND i.ItemType = 'Deduction'");
        $chk = bp_charge_checks($sets, $itm, ['re' => $cre, 'exp' => $cexp, 'base' => $cbase]);
    }
    if ($tab === 'deduct') {
        $rowsD = $run("SELECT i.SettlementID, ISNULL(i.Category, '') AS Category, LTRIM(RTRIM(ISNULL(i.Item, ''))) AS Item, i.Amount, i.HST, i.Total
                     FROM dbo.BrokerPayItem i JOIN dbo.BrokerPaySettlement s ON s.SettlementID = i.SettlementID $RANGE AND i.ItemType = 'Deduction'");
        // the pay sheets are keyed by hand, so one deduction turns up under many spellings ("90 Days Insp", "90 day Inspec", "PM Insp"): group them under one name
        $byD = []; $spell = []; $catSets = [];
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
$self = BASE_URL . '/payroll/brokers/analysis.php';
$qs = function (array $x = []) use ($tab, $fy, $fm, $fp) { $q = array_merge(['tab' => $tab, 'y' => $fy ?: (isset($_GET['y']) ? 'all' : ''), 'm' => $fm ?: '', 'period' => $fp], $x); return http_build_query(array_filter($q, fn($v) => $v !== '')); };
$breadcrumb = '<a href="' . BASE_URL . '/payroll/">Payroll</a> / <a href="' . BASE_URL . '/payroll/brokers/">Broker Pay</a> / Analysis';
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/payroll-shell.php';
payroll_shell_start('payroll-broker-analysis');
payroll_shell_head('Broker Pay Analysis');
echo '<div class="fx-card">';
$sum = function (array $rows, string $k) { $t = 0.0; foreach ($rows as $r) $t += (float)$r[$k]; return $t; };
$div = fn($a, $b) => $b ? $a / $b : null;
$pct = fn($v) => $v === null ? '' : number_format($v * 100, 1) . '%';
$m = fn($v) => $v === null ? '' : bp_money($v);
?>
<style>
.page { max-width: none; }
.dim { color: var(--ink-soft); }
.sd-bar { display: flex; flex-wrap: wrap; gap: 8px 14px; align-items: flex-end; margin: 0 0 8px; font-size: 13px; }
.sd-bar label { display: flex; flex-direction: column; gap: 2px; font-size: 11px; color: var(--ink-soft); }
.sd-bar select { font: inherit; font-size: 13px; padding: 4px 8px; height: 30px; box-sizing: border-box; color: var(--ink); }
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
.bp-table tr.bp-total td { font-weight: 700; border-top: 2px solid var(--ink); font-size: 14px; }
.bp-link { color: var(--accent); font-weight: 600; text-decoration: none; }
.bp-fill { overflow: auto; max-height: calc(100vh - 150px); border-bottom: 1px solid var(--line); }
.bp-fill thead th { position: sticky; top: 0; z-index: 3; background: var(--paper); box-shadow: 0 1px 0 var(--ink); }
.bp-fill-s { max-height: 38vh; }
body:has(.bp-fill) .topbar { position: sticky; top: 0; z-index: 30; }
.bp-step { display: flex; gap: 4px; align-self: center; }
.bp-nav a, .bp-nav span { display: inline-flex; align-items: center; justify-content: center; width: 24px; height: 24px; box-sizing: border-box; font-size: 18px; line-height: 1; border: 1px solid #b8c4d4; background: #fff; color: #1d2b3a; text-decoration: none; border-radius: 5px; } .bp-nav span { opacity: .4; }
.an-chart { margin: 0 0 12px; max-width: 1400px; }
.an-chart h2 { font-size: 13px; margin: 0 0 4px; padding: 0; border: 0; font-weight: 600; cursor: pointer; user-select: none; }
.an-cc { display: inline-block; width: 14px; transition: transform .12s; } .an-chart.shut .an-cc { transform: rotate(-90deg); } .an-chart.shut > :not(h2) { display: none; }
.an-chart svg { width: 100%; height: auto; display: block; }
.an-chart .gl { stroke: var(--line); stroke-width: 1; } .an-chart .ax { fill: var(--ink-soft); font-size: 11px; }
.an-chart .b1 { fill: var(--accent); } .an-chart .b2 { fill: var(--ink); opacity: .35; } .an-chart rect:hover { opacity: .75; }
.an-tree tr.an-has { cursor: pointer; } .an-tree tr.an-has:hover td { background: var(--panel); } .an-tree tr.an-cat td { border-top: 1px solid var(--line); } .an-tree tr.an-item td { color: var(--ink-soft); }
.an-caret { display: inline-block; width: 16px; font-size: 11px; transition: transform .1s; } .an-tree tr.open .an-caret { transform: rotate(90deg); }
.sd-cards span.bad { color: var(--fail); } .an-rules input { font: inherit; font-size: 13px; padding: 4px 8px; height: 30px; box-sizing: border-box; }
.an-key { font-size: 12px; color: var(--ink-soft); margin: 0 0 4px; } .an-key i { display: inline-block; width: 10px; height: 10px; margin: 0 4px 0 10px; vertical-align: -1px; } .an-key i:first-child { margin-left: 0; }
</style>
<div class="pp-full"></div>
<?php ob_start(); ?>
<div class="sd-tabs"><?php foreach ($tabs as $k => $lab): ?><a href="<?= h($self . '?' . $qs(['tab' => $k])) ?>"<?= $tab === $k ? ' class="on"' : '' ?>><?= h($lab) ?></a><?php endforeach; ?></div>
<?php $anTabs = ob_get_clean(); ?>
<?php if ($err): ?><p class="bad"><?= h($err) ?></p><?php elseif (!$periods): ?><p class="dim">No pay periods have been imported yet.</p><?php else: ?>
<form method="get" id="anForm"><header class="ui-filters"><button type="button" class="filters-toggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button><div class="controls">
    <input type="hidden" name="tab" value="<?= h($tab) ?>">
    <?php $yrs = array_values(array_unique(array_map(fn($d) => (int)substr($d, 0, 4), $allP))); $mn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    $pi = array_search($fp, $periodsIn, true);
    $stepU = function (?string $to) use ($self, $tab, $fy, $fm) { if ($to === null) return null; $q = ['tab' => $tab, 'period' => $to]; $q['y'] = $fy ? (int)substr($to, 0, 4) : 'all'; if ($fm && (int)substr($to, 5, 2) === $fm) $q['m'] = $fm; return $self . '?' . http_build_query($q); }; ?>
    <div class="control-group"><span class="control-group-label">Pay period</span>
        <div class="control-group-row"><select class="unit-select" name="y" data-reset="period"><option value="all">All years</option><?php foreach ($yrs as $y): ?><option value="<?= $y ?>"<?= $y === $fy ? ' selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select><select class="unit-select" name="m" data-reset="period"><option value="">All months</option><?php foreach ($mn as $i => $n): ?><option value="<?= $i + 1 ?>"<?= $i + 1 === $fm ? ' selected' : '' ?>><?= h($n) ?></option><?php endforeach; ?></select></div>
        <div class="control-group-row"><select class="unit-select" name="period"><option value="">All periods<?= ($fy || $fm) ? ' in range' : '' ?></option><?php foreach ($periodsIn as $p): ?><option value="<?= h($p) ?>"<?= $p === $fp ? ' selected' : '' ?>><?= h(bp_date($p)) ?></option><?php endforeach; ?></select>
            <div class="bp-nav bp-step" aria-label="Pay period"><?php foreach ([['&lsaquo;', 'Previous pay period', $pi !== false ? ($periodsIn[$pi + 1] ?? null) : null], ['&rsaquo;', 'Next pay period', $pi !== false && $pi > 0 ? $periodsIn[$pi - 1] : null]] as [$sym, $ttl, $to2]): $u = $stepU($to2); ?>
                <?php if ($u): ?><a href="<?= h($u) ?>" title="<?= h($ttl . ': ' . bp_date($to2)) ?>" aria-label="<?= h($ttl) ?>"><?= $sym ?></a><?php else: ?><span title="<?= h($pi === false ? 'Choose a pay period first' : 'No ' . strtolower($ttl)) ?>"><?= $sym ?></span><?php endif; ?>
            <?php endforeach; ?></div></div></div>
    <?php if ($fy || $fm || $fp !== '' || ($from !== '' && !$fy && !$fm && $fp === '') || ($to !== '' && !$fy && !$fm && $fp === '')): ?><div class="control-group"><span class="control-group-label">Reset</span><div class="control-group-row"><button type="button" class="small-btn" onclick="location.href='<?= h($self . '?tab=' . $tab . '&y=all') ?>'">All pay periods</button></div></div><?php endif; ?>
    <?php if ($tab === 'charges' && $chk): foreach (['union' => 'Union dues', 'ins' => 'Insurance', 'oo' => 'O/O insurance'] as $k => $lab): ?>
    <div class="control-group"><span class="control-group-label"><?= h($lab) ?></span>
        <div class="control-group-row"><input class="text-input" type="text" name="re_<?= $k ?>" value="<?= h($cre[$k] === $cdef[$k] ? '' : $cre[$k]) ?>" placeholder="<?= h($cdef[$k]) ?>" title="Words to match in the deduction name" size="22" autocomplete="off"></div>
        <div class="control-group-row"><input class="text-input" type="text" name="ex_<?= $k ?>" value="<?= $cexp[$k] !== null ? h($cexp[$k]) : '' ?>" placeholder="<?= $chk['usual'][$k] !== null && $cexp[$k] === null ? h(rtrim(rtrim(number_format($chk['usual'][$k], 2), '0'), '.')) . ' usual' : 'usual' ?>" title="<?= $k === 'ins' ? 'Expected percent' : 'Expected dollars' ?>" size="22" autocomplete="off"></div></div>
    <?php endforeach; ?>
    <div class="control-group"><span class="control-group-label">Percent of</span><div class="control-group-row"><select class="unit-select" name="base"><option value="TotalEarnings"<?= $cbase === 'TotalEarnings' ? ' selected' : '' ?>>Total earnings</option><option value="CementGross"<?= $cbase === 'CementGross' ? ' selected' : '' ?>>Gross (loads)</option></select></div></div>
    <div class="control-group"><span class="control-group-label">Show</span><div class="control-group-row"><select class="unit-select" name="show"><option value="exc"<?= $cshow === 'exc' ? ' selected' : '' ?>>Exceptions only</option><option value="all"<?= $cshow === 'all' ? ' selected' : '' ?>>Every pay sheet</option></select></div></div>
    <div class="control-group"><span class="control-group-label">Rules</span><div class="control-group-row"><button type="submit" class="small-btn">Check</button></div></div>
    <?php endif; ?>
    <noscript><button type="submit">Show</button></noscript>
</div></header></form>
<?= $anTabs ?>

<?php if ($tab === 'period'): ?>
<?php if (!$byP): ?><p class="dim">No pay periods in that range.</p><?php else:
    $n = count($byP); $tE = $sum($byP, 'Earnings'); $tD = $sum($byP, 'Deductions'); $tN = $sum($byP, 'Net'); $tL = $sum($byP, 'Loads'); $tU = $sum($byP, 'Units');
    $best = $byP[0]; foreach ($byP as $r) if ((float)$r['Earnings'] > (float)$best['Earnings']) $best = $r; ?>
<div class="stat-bar">
    <div class="stat"><span class="k">Pay periods</span><span class="v"><?= $n ?></span></div><div class="stat"><span class="k">Total earnings</span><span class="v"><?= h(bp_money($tE)) ?></span></div><div class="stat"><span class="k">Deductions</span><span class="v"><?= h(bp_money($tD)) ?></span></div>
    <div class="stat"><span class="k">Net pay</span><span class="v"><?= h(bp_money($tN)) ?></span></div><div class="stat"><span class="k">Avg earnings per period</span><span class="v"><?= h($m($div($tE, $n))) ?></span></div>
    <div class="stat"><span class="k">Avg earnings per unit</span><span class="v"><?= h($m($div($tE, $tU))) ?></span></div><div class="stat"><span class="k">Avg per load</span><span class="v"><?= h($m($div($tE, $tL))) ?></span></div>
    <div class="stat"><span class="k">Highest period</span><span class="v"><?= h(bp_date($best['P'])) ?> &middot; <?= h(bp_money($best['Earnings'])) ?></span></div>
</div>
<?php   // bar chart: earnings and net pay per pay period (one hue for earnings, a neutral for net; hover a bar for the figures)
    $W = 1400; $H = 220; $L = 64; $B = 26; $T = 8; $mx = 0; foreach ($byP as $r) $mx = max($mx, (float)$r['Earnings'], (float)$r['Net']);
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
<div class="table-scroll table-fill" data-fit-below><table class="report-table bp-table" id="anP"><thead><tr>
    <th>Pay period ending</th><th class="num">Units</th><th class="num">Loads</th><th class="num">Gross</th><th class="num">Hourly</th><th class="num">Bonus</th><th class="num">Weekend</th><th class="num">Earnings</th><th class="num">Deductions</th><th class="num">Net pay</th>
    <th class="num" title="Total earnings divided by units paid">Avg per unit</th><th class="num" title="Total earnings divided by payment lines">Avg per load</th><th class="num" title="Deductions as a share of earnings">Deduct %</th><th class="num">Fuel L</th><th class="num">DEF L</th><?php if ($reviewBy !== null): ?><th class="num" title="Payment lines not OK against TMW (not in TMW, paid twice or on another tractor)">To review</th><?php endif; ?></tr></thead><tbody>
<?php foreach (array_reverse($byP) as $r): ?>
    <tr><td data-v="<?= h($r['P']) ?>"><a class="bp-link" href="<?= h(BASE_URL) ?>/payroll/brokers/?period=<?= h($r['P']) ?>"><?= h(bp_date($r['P'])) ?></a></td><td class="num"><?= (int)$r['Units'] ?></td><td class="num"><?= (int)$r['Loads'] ?></td>
        <td class="num"><?= h(bp_money($r['Gross'])) ?></td><td class="num"><?= h(bp_money($r['Hourly'], true)) ?></td><td class="num"><?= h(bp_money($r['Bonus'], true)) ?></td><td class="num"><?= h(bp_money($r['Weekend'], true)) ?></td>
        <td class="num"><?= h(bp_money($r['Earnings'])) ?></td><td class="num"><?= h(bp_money($r['Deductions'])) ?></td><td class="num"><?= h(bp_money($r['Net'])) ?></td>
        <td class="num"><?= h($m($div((float)$r['Earnings'], (int)$r['Units']))) ?></td><td class="num"><?= h($m($div((float)$r['Earnings'], (int)$r['Loads']))) ?></td><td class="num"><?= h($pct($div((float)$r['Deductions'], (float)$r['Earnings']))) ?></td>
        <td class="num"><?= h(number_format((float)$r['FuelL'])) ?></td><td class="num"><?= h(number_format((float)$r['DefL'])) ?></td>
<?php if ($reviewBy !== null): $rv = $reviewBy[$r['P']] ?? 0; ?><td class="num<?= $rv ? ' bad' : '' ?>"><?= $rv ?: '' ?></td><?php endif; ?></tr>
<?php endforeach; ?>
    <tr class="bp-total"><td>Total</td><td class="num"><?= (int)$tU ?></td><td class="num"><?= (int)$tL ?></td><td class="num"><?= h(bp_money($sum($byP, 'Gross'))) ?></td><td class="num"><?= h(bp_money($sum($byP, 'Hourly'), true)) ?></td><td class="num"><?= h(bp_money($sum($byP, 'Bonus'), true)) ?></td><td class="num"><?= h(bp_money($sum($byP, 'Weekend'), true)) ?></td>
        <td class="num"><?= h(bp_money($tE)) ?></td><td class="num"><?= h(bp_money($tD)) ?></td><td class="num"><?= h(bp_money($tN)) ?></td><td class="num"><?= h($m($div($tE, $tU))) ?></td><td class="num"><?= h($m($div($tE, $tL))) ?></td><td class="num"><?= h($pct($div($tD, $tE))) ?></td>
        <td class="num"><?= h(number_format($sum($byP, 'FuelL'))) ?></td><td class="num"><?= h(number_format($sum($byP, 'DefL'))) ?></td><?php if ($reviewBy !== null): ?><td class="num"><?= array_sum($reviewBy) ?: '' ?></td><?php endif; ?></tr>
</tbody></table></div>
<?php endif; ?>

<?php elseif ($tab === 'unit'): ?>
<?php if (!$byU): ?><p class="dim">No pay in that range.</p><?php else:
    usort($byU, fn($a, $b) => (float)$b['Earnings'] <=> (float)$a['Earnings']); $nP = count($byP); $tE = $sum($byU, 'Earnings'); $tD = $sum($byU, 'Deductions'); $tN = $sum($byU, 'Net'); $tL = $sum($byU, 'Loads'); $tG = $sum($byU, 'Gross'); $tPer = $sum($byU, 'Periods'); ?>
<div class="stat-bar"><div class="stat"><span class="k">Units paid</span><span class="v"><?= count($byU) ?></span></div><div class="stat"><span class="k">Total earnings</span><span class="v"><?= h(bp_money($tE)) ?></span></div><div class="stat"><span class="k">Avg earnings per unit</span><span class="v"><?= h($m($div($tE, count($byU)))) ?></span></div><div class="stat"><span class="k">Top unit</span><span class="v"><?= h($byU[0]['Unit']) ?> &middot; <?= h(bp_money($byU[0]['Earnings'])) ?> (<?= h($pct($div((float)$byU[0]['Earnings'], $tE))) ?>)</span></div></div>
<div class="table-scroll table-fill" data-fit-below><table class="report-table bp-table" id="anU"><thead><tr>
    <th>Unit</th><th>Driver</th><th>Company</th><th class="num">Periods</th><th class="num">Loads</th><th class="num">Gross</th><th class="num">Earnings</th><th class="num" title="Share of all earnings in the range">Share</th><th class="num">Deductions</th><th class="num">Net pay</th>
    <th class="num" title="Earnings per pay period the unit was paid in">Avg per period</th><th class="num">Avg per load</th><th class="num">Loads per period</th><th class="num">Fuel L</th></tr></thead><tbody>
<?php foreach ($byU as $r): ?>
    <tr><td><b><?= h($r['Unit']) ?></b></td><td><?= h($r['Driver']) ?></td><td><?= h($r['Company']) ?></td><td class="num"><?= (int)$r['Periods'] ?></td><td class="num"><?= (int)$r['Loads'] ?></td><td class="num"><?= h(bp_money($r['Gross'])) ?></td>
        <td class="num"><?= h(bp_money($r['Earnings'])) ?></td><td class="num"><?= h($pct($div((float)$r['Earnings'], $tE))) ?></td><td class="num"><?= h(bp_money($r['Deductions'])) ?></td><td class="num"><?= h(bp_money($r['Net'])) ?></td>
        <td class="num"><?= h($m($div((float)$r['Earnings'], (int)$r['Periods']))) ?></td><td class="num"><?= h($m($div((float)$r['Earnings'], (int)$r['Loads']))) ?></td><td class="num"><?= h(number_format($div((float)$r['Loads'], (int)$r['Periods']) ?? 0, 1)) ?></td><td class="num"><?= h(number_format((float)$r['FuelL'])) ?></td></tr>
<?php endforeach; ?>
    <tr class="bp-total"><td>Total</td><td></td><td></td><td class="num"><?= (int)$tPer ?></td><td class="num"><?= (int)$tL ?></td><td class="num"><?= h(bp_money($tG)) ?></td><td class="num"><?= h(bp_money($tE)) ?></td><td class="num">100.0%</td><td class="num"><?= h(bp_money($tD)) ?></td><td class="num"><?= h(bp_money($tN)) ?></td><td class="num"><?= h($m($div($tE, $tPer))) ?></td><td class="num"><?= h($m($div($tE, $tL))) ?></td><td class="num"><?= h(number_format($div($tL, $tPer) ?? 0, 1)) ?></td><td class="num"><?= h(number_format($sum($byU, 'FuelL'))) ?></td></tr>
</tbody></table></div>
<?php endif; ?>

<?php elseif ($tab === 'customer'): ?>
<?php if ($custErr): ?><p class="bad"><?= h($custErr) ?></p><?php elseif (!$byC): ?><p class="dim">No payment lines matched to TMW orders in that range.</p><?php else:
    $tO = $sum($byC, 'Orders'); $tG = $sum($byC, 'Gross'); $tR = $sum($byC, 'Rev'); $tGR = $sum($byC, 'GrossRev'); $tT = $sum($byC, 'Total'); ?>
<div class="stat-bar"><div class="stat"><span class="k">Customers</span><span class="v"><?= count($byC) ?></span></div><div class="stat"><span class="k">Orders paid</span><span class="v"><?= (int)$tO ?></span></div><div class="stat"><span class="k">Gross paid</span><span class="v"><?= h(bp_money($tG)) ?></span></div><div class="stat"><span class="k">TMW revenue</span><span class="v"><?= h(bp_money($tR)) ?></span></div><div class="stat"><span class="k">Pay % of Rev</span><span class="v"><?= h($pct($div($tGR, $tR))) ?></span></div></div>
<div class="table-scroll table-fill" data-fit-below><table class="report-table bp-table" id="anC"><thead><tr>
    <th>Customer (TMW Bill To)</th><th class="num">Orders</th><th class="num">Lines</th><th class="num">Gross paid</th><th class="num">Total paid</th><th class="num">TMW revenue</th><th class="num">Pay % of Rev</th><th class="num" title="TMW revenue less gross paid">Revenue less pay</th><th class="num">Avg gross per order</th></tr></thead><tbody>
<?php foreach ($byC as $r): $p = $div($r['GrossRev'], $r['Rev']); ?>
    <tr><td><?= h($r['BillTo']) ?></td><td class="num"><?= (int)$r['Orders'] ?></td><td class="num"><?= (int)$r['Lines'] ?></td><td class="num"><?= h(bp_money($r['Gross'])) ?></td><td class="num"><?= h(bp_money($r['Total'])) ?></td>
        <td class="num"><?= h($m($r['Rev'] > 0 ? $r['Rev'] : null)) ?></td><td class="num" data-v="<?= $p !== null ? round($p * 100, 2) : '' ?>"><?= h($pct($p)) ?></td><td class="num"><?= h($m($r['Rev'] > 0 ? $r['Rev'] - $r['GrossRev'] : null)) ?></td><td class="num"><?= h($m($div($r['Gross'], $r['Orders']))) ?></td></tr>
<?php endforeach; ?>
    <tr class="bp-total"><td>Total</td><td class="num"><?= (int)$tO ?></td><td class="num"><?= (int)$sum($byC, 'Lines') ?></td><td class="num"><?= h(bp_money($tG)) ?></td><td class="num"><?= h(bp_money($tT)) ?></td><td class="num"><?= h(bp_money($tR)) ?></td><td class="num"><?= h($pct($div($tGR, $tR))) ?></td><td class="num"><?= h(bp_money($tR - $tGR)) ?></td><td class="num"><?= h($m($div($tG, $tO))) ?></td></tr>
</tbody></table></div>
<?php endif; ?>

<?php elseif ($tab === 'charges'): $K = ['union' => 'Union dues', 'ins' => 'Insurance', 'oo' => 'O/O insurance']; ?>
<?php if (!$chk || !$chk['rows']): ?><p class="dim">No pay sheets in that range.</p><?php else:
    $nR = count($chk['rows']); $bad = array_values(array_filter($chk['rows'], fn($r) => $r['Issues'] > 0)); $show = $cshow === 'all' ? $chk['rows'] : $bad;
    $uf = function ($k, $v) { return $v === null ? 'not found' : ($k === 'ins' ? rtrim(rtrim(number_format($v, 2), '0'), '.') . '% of earnings' : bp_money($v)); }; ?>
<div class="stat-bar"><div class="stat"><span class="k">Pay sheets checked</span><span class="v"><?= $nR ?></span></div><div class="stat"><span class="k">With an exception</span><span class="v<?= $bad ? ' flag' : '' ?>"><?= count($bad) ?></span></div>
<?php foreach ($K as $k => $lab): $nb = 0; foreach ($chk['rows'] as $r) if ($r['c'][$k]['Status'] !== '') $nb++; ?>
    <div class="stat"><span class="k"><?= h($lab) ?> expected</span><span class="v"><?= h($uf($k, $chk['usual'][$k])) ?></span><span class="s"><?= $nb ? $nb . ' flagged' : 'none flagged' ?></span></div>
<?php endforeach; ?></div>
<p class="dim" style="margin:0 0 8px;font-size:12px">Matched deductions &ndash; <?php foreach ($K as $k => $lab): ?><b><?= h($lab) ?>:</b> <?= $chk['matched'][$k] ? h(implode('; ', array_slice($chk['matched'][$k], 0, 8))) . (count($chk['matched'][$k]) > 8 ? ' &hellip;' : '') : '<span class="bad">nothing matched</span>' ?> &nbsp; <?php endforeach; ?></p>

<div class="bp-h" style="font-weight:600;margin:10px 0 4px">By unit</div>
<div class="table-scroll bp-fill bp-fill-s"><table class="report-table bp-table" id="anCU"><thead><tr><th>Unit</th><th>Driver</th><th class="num">Pay sheets</th>
<?php foreach ($K as $lab): ?><th class="num"><?= h($lab) ?> charged</th><th class="num"><?= h($lab) ?> flagged</th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($chk['units'] as $u): ?>
    <tr><td><b><?= h($u['Unit']) ?></b></td><td><?= h($u['Driver']) ?></td><td class="num"><?= (int)$u['Periods'] ?></td>
<?php foreach ($K as $k => $lab): $x = $u['k'][$k]; ?><td class="num"><?= (int)$x['n'] ?></td><td class="num<?= $x['bad'] ? ' bad' : '' ?>"><?= $x['bad'] ?: '' ?></td><?php endforeach; ?></tr>
<?php endforeach; ?>
</tbody></table></div>

<div class="bp-h" style="font-weight:600;margin:14px 0 4px"><?= $cshow === 'all' ? 'Every pay sheet' : 'Exceptions' ?> <span class="dim" style="font-weight:400">(<?= count($show) ?>)</span></div>
<?php if (!$show): ?><p class="dim">Nothing to flag: every charge is at the expected amount.</p><?php else: ?>
<div class="table-scroll table-fill" data-fit-below><table class="report-table bp-table" id="anCX"><thead><tr><th>Pay period ending</th><th>Unit</th><th>Driver</th><th class="num">Earnings</th>
<?php foreach ($K as $k => $lab): ?><th class="num"><?= h($lab) ?></th><?php if ($k === 'ins'): ?><th class="num">Rate</th><?php endif; ?><th><?= h($lab) ?> check</th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($show as $r): ?>
    <tr><td data-v="<?= h($r['P']) ?>"><?= h(bp_date($r['P'])) ?></td><td><b><?= h($r['Unit']) ?></b></td><td><?= h($r['Driver']) ?></td><td class="num"><?= h(bp_money($r['Earnings'])) ?></td>
<?php foreach ($K as $k => $lab): $c = $r['c'][$k]; ?>
        <td class="num"><?= $c['N'] ? h(bp_money($c['Amt'])) : '' ?></td><?php if ($k === 'ins'): ?><td class="num"><?= $c['Pct'] !== null ? h(number_format($c['Pct'], 2)) . '%' : '' ?></td><?php endif; ?>
        <td<?= $c['Status'] !== '' ? ' class="bad"' : ' class="dim"' ?>><?= $c['Status'] !== '' ? h($c['Status']) . ($c['Diff'] !== null ? h(' (' . ($c['Diff'] > 0 ? '+' : '-') . bp_money(abs($c['Diff'])) . ')') : '') : ($c['Exp'] !== null ? 'OK' : '') ?></td>
<?php endforeach; ?></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
<?php endif; ?>

<?php else: /* deductions */ ?>
<?php if (!$byD): ?><p class="dim">No deductions in that range.</p><?php else: $tA = $sum($byD, 'Amount'); $tH = $sum($byD, 'HST'); $tT = $sum($byD, 'Total'); ?>
<div class="stat-bar"><div class="stat"><span class="k">Deductions (incl. HST)</span><span class="v"><?= h(bp_money($tT)) ?></span></div><div class="stat"><span class="k">Before HST</span><span class="v"><?= h(bp_money($tA)) ?></span></div><div class="stat"><span class="k">HST</span><span class="v"><?= h(bp_money($tH)) ?></span></div><div class="stat"><span class="k">Categories</span><span class="v"><?= count($cats) ?></span></div></div>
<p class="dim" style="margin:0 0 6px;font-size:13px">Click a category to see the items in it. <a href="#" id="anAll" class="bp-link">Expand all</a></p>
<div class="table-scroll table-fill" data-fit-below><table class="report-table bp-table an-tree" id="anD"><thead><tr>
    <th>Category / item</th><th class="num">Times</th><th class="num">Units</th><th class="num">Amount</th><th class="num">HST</th><th class="num">Total</th><th class="num" title="Share of all deductions">Share</th><th class="num">Avg each</th></tr></thead><tbody>
<?php foreach ($cats as $ci => $c): $many = count($c['Items']) > 1; ?>
    <tr class="an-cat<?= $many ? ' an-has' : '' ?>" data-c="<?= $ci ?>"><td><?= $many ? '<span class="an-caret">&#9656;</span>' : '<span class="an-caret" style="visibility:hidden">&#9656;</span>' ?><b><?= h($c['Category']) ?></b><?= $many ? ' <span class="dim">(' . count($c['Items']) . ' items)</span>' : '' ?></td><td class="num"><?= (int)$c['N'] ?></td><td class="num"><?= (int)$c['Units'] ?></td><td class="num"><?= h(bp_money($c['Amount'])) ?></td><td class="num"><?= h(bp_money($c['HST'], true)) ?></td><td class="num"><b><?= h(bp_money($c['Total'])) ?></b></td><td class="num"><?= h($pct($div($c['Total'], $tT))) ?></td><td class="num"><?= h($m($div($c['Total'], $c['N']))) ?></td></tr>
<?php if ($many) foreach ($c['Items'] as $r): ?>
    <tr class="an-item" data-c="<?= $ci ?>" hidden><td style="padding-left:30px"<?= count($r['Variants']) > 1 ? ' title="' . h('Keyed as: ' . implode('; ', $r['Variants'])) . '"' : '' ?>><?= h($r['Item']) ?><?= count($r['Variants']) > 1 ? ' <span class="dim">(' . count($r['Variants']) . ' spellings)</span>' : '' ?></td><td class="num"><?= (int)$r['N'] ?></td><td class="num"><?= (int)$r['Units'] ?></td><td class="num"><?= h(bp_money($r['Amount'])) ?></td><td class="num"><?= h(bp_money($r['HST'], true)) ?></td><td class="num"><?= h(bp_money($r['Total'])) ?></td><td class="num"><?= h($pct($div((float)$r['Total'], $tT))) ?></td><td class="num"><?= h($m($div((float)$r['Total'], (int)$r['N']))) ?></td></tr>
<?php endforeach; endforeach; ?>
    <tr class="bp-total"><td>Total</td><td class="num"><?= (int)$sum($byD, 'N') ?></td><td></td><td class="num"><?= h(bp_money($tA)) ?></td><td class="num"><?= h(bp_money($tH, true)) ?></td><td class="num"><?= h(bp_money($tT)) ?></td><td class="num">100.0%</td><td></td></tr>
</tbody></table></div>
<script>
(function () {
  var t = document.getElementById("anD"); if (!t) return;
  function set(c, open) { var cat = t.querySelector('tr.an-cat[data-c="' + c + '"]'); if (!cat) return; cat.classList.toggle("open", open);
    Array.prototype.forEach.call(t.querySelectorAll('tr.an-item[data-c="' + c + '"]'), function (r) { r.hidden = !open; }); }
  t.addEventListener("click", function (e) { var r = e.target.closest("tr.an-has"); if (!r) return; set(r.getAttribute("data-c"), !r.classList.contains("open")); });
  var all = document.getElementById("anAll"), open = false;
  all.addEventListener("click", function (e) { e.preventDefault(); open = !open; all.textContent = open ? "Collapse all" : "Expand all";
    Array.prototype.forEach.call(t.querySelectorAll("tr.an-has"), function (r) { set(r.getAttribute("data-c"), open); }); });
})();
</script>
<?php endif; ?>
<?php endif; ?>
<script>Array.prototype.forEach.call(document.querySelectorAll("#anForm select"), function (s) { s.addEventListener("change", function () { if (s.getAttribute("data-reset")) { var pp = s.form.elements["period"]; if (pp) pp.value = ""; } document.getElementById("anForm").submit(); }); });</script>
<script>
(function () {   // the chart's heading shrinks / expands it (remembered); the table below re-fits to the room left
  var c = document.getElementById("anChart"), h = document.getElementById("anChartH"); if (!c || !h) return;
  try { if (localStorage.getItem("anChartShut") === "1") c.classList.add("shut"); } catch (e) { }
  function refit() { window.dispatchEvent(new Event("resize")); }
  h.addEventListener("click", function () { var on = c.classList.toggle("shut"); try { localStorage.setItem("anChartShut", on ? "1" : "0"); } catch (e) { } refit(); });
  refit();
})();
</script>
<?php bp_sort_js(['anP', 'anU', 'anC', 'anCU', 'anCX']); ?>
<?php endif; ?>
<?php echo '</div>'; payroll_shell_end(); ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
