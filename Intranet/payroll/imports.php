<?php
// Payroll > Pay Period Imports: every pay period imported from the CBS Owner Operator pay workbook (Task 23, Broker) and from the company driver pay workbooks and Paymate journal (Task 27, Company), and the ones that look to be missing.
// Read only (report_ro). Tables: dbo.BrokerPaySettlement (broker audit rules in bp_period_audit() in brokers/lib.php); dbo.DriverPaySettlement, DriverPayItem, PayrollJournal, view vDriverPayCheck (company).
$pageTitle = 'Pay Period Imports';
require __DIR__ . '/../includes/functions.php';
require_page_access('payroll-imports');
require __DIR__ . '/brokers/lib.php';
$pdo = get_pdo();
$breadcrumb = '<a href="' . BASE_URL . '/payroll/">Payroll</a> / Pay Period Imports';
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/payroll-shell.php';
payroll_shell_start('payroll-imports');
fuel_shell_loading();   // the menu and a Loading pill reach the browser at once while the queries below run

$err = ''; $periods = []; $audit = []; $unitsBy = [];
$yearF = isset($_GET['y']) ? (int)$_GET['y'] : (int)date('Y');   // this year unless another (or 'All years', y=all) is picked
$showF = in_array($_GET['show'] ?? '', ['attn', 'missing', 'check', 'imported'], true) ? $_GET['show'] : '';
$typeF = '';   // the page shows Company and Broker side by side, so there is no Pay type filter
$coErr = ''; $coRows = [];
try {
    $periods = $pdo->query("SELECT CONVERT(varchar(10), PayPeriodEnd, 23) AS P, MAX(CONVERT(varchar(10), PayDate, 23)) AS PayDate, COUNT(*) AS Units,
                                   SUM(TotalEarnings) AS Earnings, SUM(Deductions) AS Deductions, SUM(NetPay) AS NetPay, SUM(PaymentLines) AS Lines,
                                   COUNT(DISTINCT SourceFile) AS Files, MAX(SourceFile) AS SourceFile
                            FROM dbo.BrokerPaySettlement GROUP BY PayPeriodEnd ORDER BY PayPeriodEnd")->fetchAll();
    foreach ($pdo->query("SELECT CONVERT(varchar(10), PayPeriodEnd, 23) AS P, LTRIM(RTRIM(Unit)) AS U FROM dbo.BrokerPaySettlement")->fetchAll() as $r) $unitsBy[$r['P']][] = (string)$r['U'];
    $audit = bp_period_audit($periods, $unitsBy, date('Y-m-d'));
} catch (Throwable $e) {
    $err = 'The broker pay tables could not be read -- has the broker pay import (Task 23) been set up, and SELECT granted to report_ro? ' . safe_err($e);
}
// Company driver pay: one row per pay period (every two weeks, paid 11 days after the period ends); needs both the workbooks and the Paymate journal
try {
    $wb = []; $jn = []; $df = [];
    foreach ($pdo->query("SELECT CONVERT(varchar(10), S.PayPeriodEnd, 23) AS P, MAX(CONVERT(varchar(10), S.PayDate, 23)) AS PayDate, COUNT(*) AS Units, COUNT(DISTINCT S.SourceFile) AS Files, MAX(S.SourceFile) AS SourceFile,
                (SELECT COUNT(*) FROM dbo.DriverPayItem I JOIN dbo.DriverPaySettlement S2 ON S2.SettlementID = I.SettlementID WHERE S2.PayPeriodEnd = S.PayPeriodEnd) AS Lines
            FROM dbo.DriverPaySettlement S GROUP BY S.PayPeriodEnd")->fetchAll(PDO::FETCH_ASSOC) as $x) $wb[$x['P']] = $x;
    foreach ($pdo->query("SELECT CONVERT(varchar(10), PeriodEnd, 23) AS P, MAX(CONVERT(varchar(10), PaymentDate, 23)) AS PayDate, COUNT(*) AS Emps, SUM(TotalPayments) AS Earnings, SUM(TotalDeductions) AS Deductions, SUM(NetPay) AS NetPay, MAX(SourceFile) AS SourceFile
            FROM dbo.PayrollJournal WHERE Dept IN ('TKEAST', 'TKWEST') GROUP BY PeriodEnd")->fetchAll(PDO::FETCH_ASSOC) as $x) $jn[$x['P']] = $x;
    // Drivers still to look at: not OK, not "lines reconciled" (the unpaired lines carry the same dollars both sides), and not signed off as Reviewed (dbo.DriverPayReview, sql/227) while the totals are unchanged.
    $recon = "NOT (C.Status = 'Total OK, lines differ' AND ABS(ISNULL((SELECT SUM(ISNULL(I.WorkbookAmount, 0) - ISNULL(I.JournalAmount, 0)) FROM dbo.vDriverPayItemCheck I WHERE I.Status <> 'OK' AND ((C.SettlementID IS NOT NULL AND I.SettlementID = C.SettlementID) OR (C.SettlementID IS NULL AND I.JournalID = C.JournalID))), 0)) < 0.02)";
    $revd = "NOT EXISTS (SELECT 1 FROM dbo.DriverPayReview R WHERE R.ReviewKey = CASE WHEN C.SettlementID IS NOT NULL THEN 's' + CAST(C.SettlementID AS varchar(12)) ELSE 'j' + CAST(C.JournalID AS varchar(12)) END AND ABS(ISNULL(R.WorkbookTotal, 0) - ISNULL(C.WorkbookTotal, 0)) < 0.005 AND ABS(ISNULL(R.JournalTotal, 0) - ISNULL(C.JournalTotal, 0)) < 0.005)";
    $fast = false;   // read the two views once into temp tables (the correlated test below would otherwise re-read the item view for every driver)
    try {
        $pdo->exec("IF OBJECT_ID('tempdb..#pc') IS NOT NULL DROP TABLE #pc; IF OBJECT_ID('tempdb..#pi') IS NOT NULL DROP TABLE #pi;
            SELECT C.PayPeriodEnd, C.Status, C.SettlementID, C.JournalID, C.WorkbookTotal, C.JournalTotal INTO #pc FROM dbo.vDriverPayCheck C WHERE C.Status NOT IN ('OK', 'Nothing to pay', 'Vacation used for insurance');
            SELECT I.SettlementID, I.JournalID, SUM(ISNULL(I.WorkbookAmount, 0) - ISNULL(I.JournalAmount, 0)) AS D INTO #pi FROM dbo.vDriverPayItemCheck I WHERE I.Status <> 'OK' GROUP BY I.SettlementID, I.JournalID;");
        $recon2 = str_replace("(SELECT SUM(ISNULL(I.WorkbookAmount, 0) - ISNULL(I.JournalAmount, 0)) FROM dbo.vDriverPayItemCheck I WHERE I.Status <> 'OK' AND", "(SELECT SUM(I.D) FROM #pi I WHERE", $recon);
        $df = []; foreach ($pdo->query("SELECT CONVERT(varchar(10), C.PayPeriodEnd, 23) AS P, COUNT(*) AS N FROM #pc C WHERE 1 = 1 AND $recon2 AND $revd GROUP BY C.PayPeriodEnd")->fetchAll(PDO::FETCH_ASSOC) as $x) $df[$x['P']] = (int)$x['N'];
        $fast = true;
    } catch (Throwable $e3) { $df = []; }
    foreach ($fast ? [] : ["AND $recon AND $revd", "AND $recon", ""] as $xtra) {
        try { $df = []; foreach ($pdo->query("SELECT CONVERT(varchar(10), C.PayPeriodEnd, 23) AS P, COUNT(*) AS N FROM dbo.vDriverPayCheck C WHERE C.Status NOT IN ('OK', 'Nothing to pay', 'Vacation used for insurance') $xtra GROUP BY C.PayPeriodEnd")->fetchAll(PDO::FETCH_ASSOC) as $x) $df[$x['P']] = (int)$x['N']; break; } catch (Throwable $e2) {}
    }
    $all = array_unique(array_merge(array_keys($wb), array_keys($jn))); sort($all);
    if ($all) {   // expected periods: every 14 days from the first imported one, up to the last whose pay date has passed
        $first = strtotime($all[0]); $today = strtotime(date('Y-m-d'));
        for ($t = $first; $t + 11 * 86400 <= $today || in_array(date('Y-m-d', $t), $all, true); $t += 14 * 86400) $all[] = date('Y-m-d', $t);
        $all = array_unique($all); sort($all);
    }
    foreach ($all as $P) {
        $w = $wb[$P] ?? null; $j = $jn[$P] ?? null; $n = $df[$P] ?? 0;
        $st = ($w && $j) ? 'Imported' : (($w || $j) ? 'Check units' : (isset($wb[$P]) || isset($jn[$P]) ? 'Imported' : 'Missing'));
        $note = $st === 'Missing' ? 'No company driver workbook or Paymate journal imported for this period' : ($w && !$j ? 'Workbook imported, Paymate journal not' : (!$w && $j ? 'Paymate journal imported, driver workbook not' : ($n ? $n . ' driver' . ($n > 1 ? 's' : '') . ' differ from Paymate' : '')));
        $coRows[] = ['Type' => 'Company', 'P' => $P, 'PayDate' => ($w['PayDate'] ?? $j['PayDate'] ?? date('Y-m-d', strtotime($P) + 11 * 86400)), 'Status' => $st, 'Imported' => $st !== 'Missing', 'Units' => (int)($w['Units'] ?? $j['Emps'] ?? 0),
            'Earnings' => $j['Earnings'] ?? null, 'Deductions' => $j['Deductions'] ?? null, 'NetPay' => $j['NetPay'] ?? null, 'Lines' => (int)($w['Lines'] ?? 0), 'Files' => (int)($w['Files'] ?? 0) + ($j ? 1 : 0),
            'SourceFile' => trim(($w['SourceFile'] ?? '') . ($j ? ($w ? ' + ' : '') . $j['SourceFile'] : '')), 'Note' => $note, 'Link' => BASE_URL . '/payroll/driver-pay/?p=' . $P, 'Flag' => $n > 0];
    }
} catch (Throwable $e) { $coErr = 'The company driver pay tables could not be read: ' . safe_err($e); }
foreach ($audit as &$a0) { $a0['Type'] = 'Broker'; $a0['Link'] = BASE_URL . '/payroll/brokers/?period=' . $a0['P']; $a0['Flag'] = false; }
unset($a0);
$audit = array_merge($typeF === 'company' ? [] : $audit, $typeF === 'broker' ? [] : $coRows);
usort($audit, fn($a, $b) => strcmp($a['P'], $b['P']) ?: strcmp($a['Type'], $b['Type']));
$periodsAll = $periods;
$years = array_values(array_unique(array_map(fn($r) => (int)substr($r['P'], 0, 4), $audit)));
if (!isset($_GET['y']) && !in_array($yearF, $years, true)) $yearF = 0;   // nothing for this year yet: show everything
$auditY = $yearF !== 0 ? array_values(array_filter($audit, fn($r) => (int)substr($r['P'], 0, 4) === $yearF)) : $audit;   // the pills and the summary tile follow the Year
$missing = count(array_filter($auditY, fn($r) => $r['Status'] === 'Missing'));
$check = count(array_filter($auditY, fn($r) => in_array($r['Status'], ['Check units', 'Off schedule'], true) || !empty($r['Flag'])));
$imported = count(array_filter($auditY, fn($r) => $r['Imported']));
$impRows = array_values(array_filter($auditY, fn($r) => $r['Imported']));
$latest = $impRows ? end($impRows) : null; $earliest = $impRows ? $impRows[0] : null;
$isMiss = fn($r) => $r['Status'] === 'Missing';
$isChk = fn($r) => in_array($r['Status'], ['Check units', 'Off schedule'], true) || !empty($r['Flag']);
$rows = array_values(array_filter($audit, function ($r) use ($yearF, $showF, $isMiss, $isChk) {
    if ($yearF !== 0 && (int)substr($r['P'], 0, 4) !== $yearF) return false;
    switch ($showF) {
        case 'attn': return $r['Status'] !== 'Imported' || $isChk($r);
        case 'missing': return $isMiss($r);
        case 'check': return $isChk($r);
        case 'imported': return !empty($r['Imported']);
    }
    return true;
}));
$tEarn = 0.0; $tDed = 0.0; $tNet = 0.0; foreach ($rows as $r) if (!empty($r['Imported'])) { $tEarn += (float)$r['Earnings']; $tDed += (float)$r['Deductions']; $tNet += (float)$r['NetPay']; }
$self = BASE_URL . '/payroll/imports.php';
$tileUrl = function (string $v) use ($self, $typeF, $yearF, $showF) { $q = array_filter(['type' => $typeF, 'y' => $yearF ?: 'all', 'show' => $showF === $v ? '' : $v], fn($x) => $x !== ''); return $self . '?' . http_build_query($q); };   // a stat tile is a link: click again to clear
ob_start(); ?>
<form method="get" id="piForm" class="dbx-ctl"><select name="y" class="month-select" title="Year"><option value="all">All years</option><?php foreach ($years as $y): ?><option value="<?= $y ?>"<?= $y === $yearF ? ' selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select>
<select name="show" class="month-select" title="Show"><option value="">All pay periods</option><option value="attn"<?= $showF === 'attn' ? ' selected' : '' ?>>Missing or to check</option><option value="missing"<?= $showF === 'missing' ? ' selected' : '' ?>>Missing</option><option value="check"<?= $showF === 'check' ? ' selected' : '' ?>>To check</option><option value="imported"<?= $showF === 'imported' ? ' selected' : '' ?>>Imported</option></select>
<?php if ($_GET): ?><a href="<?= h($self) ?>" style="font-size:12px">Clear filters</a><?php endif; ?></form>
<?php $ctl = ob_get_clean();
payroll_shell_head('Pay Period Imports', $ctl);
function pi_pill(string $s): string {
    $cls = $s === 'Imported' ? 'pill-success' : ($s === 'Missing' ? 'pill-failed' : 'pill-nodata');
    return '<span class="pill ' . $cls . '"><span class="pill-dot" aria-hidden="true"></span>' . h($s) . '</span>';
}
?>
<style>
.page { max-width: none; }
.dim { color: var(--ink-soft); }
main.page { max-width: none !important; width: 100%; box-sizing: border-box; padding: 0 !important; }
main.page > form > header.ui-filters { margin-left: 0 !important; margin-right: 0 !important; }
.pi-wrap { padding: 0 16px; }
.btn { padding: 5px 12px; border: 1px solid #c5ccd6; background: #fff; border-radius: 6px; font-size: 12px; cursor: pointer; text-decoration: none; color: inherit; }
main.page > p { margin: 8px 16px; }
.pi-table th, .pi-table td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; }
.pi-table td.num, .pi-table th.num { text-align: right; font-family: inherit; font-variant-numeric: tabular-nums; }
.pi-table th.s-asc::after { content: ' \25B2'; font-size: 9px; } .pi-table th.s-desc::after { content: ' \25BC'; font-size: 9px; }
.pi-table td.note { white-space: normal; min-width: 260px; }
.pi-table tr.pi-miss td { background: rgba(200, 60, 50, .09); }
.pi-table tr.pi-chk td { background: rgba(42, 111, 176, .08); } .pi-table tr.pi-chk td.note { color: #b23a2e; font-weight: 600; }
.pi-table .pill { padding: 1px 8px 1px 6px; font-size: 12px; }
.pi-link { color: var(--accent); font-weight: 600; text-decoration: none; }
.fx-stack > .fx-card.pi-sum { flex: none !important; height: auto !important; min-height: 0 !important; padding: 4px 12px 6px; } .pi-sum .pi-table th, .pi-sum .pi-table td { padding: 3px 14px 3px 8px; } .pi-sum td.bad { color: #b23a2e; font-weight: 700; }
.pi-two { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 6px; flex: 1 1 0; min-height: 0; }
.pi-two > .fx-card { display: flex; flex-direction: column; min-height: 0; overflow: hidden; padding: 6px 12px 8px; }
.pi-bar { font: 700 13px/20px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: var(--navy, #0e1a2e); min-height: 26px; flex: none; } .pi-bar .dim { font-weight: 400; font-size: 12px; margin-left: 6px; }
.pi-sc { overflow: auto; flex: 1 1 0; min-height: 0; } .pi-sc thead th { position: sticky; top: 0; z-index: 2; background: #f4f6fa; }
.pi-table td.note { min-width: 0; max-width: 200px; font-size: 12px; }
#piStats { display: grid !important; grid-template-columns: repeat(auto-fit, minmax(110px, 1fr)); gap: 6px !important; background: none !important; border: 0 !important; margin: 0 !important; padding: 0 !important; height: auto !important; min-height: 0 !important; }
#piStats .stat { display: block !important; box-sizing: border-box !important; background: #fff !important; border: 1px solid var(--line, #e1e6ef) !important; border-top: 3px solid #cfd7e4 !important; border-radius: 8px !important; box-shadow: 0 1px 3px rgba(20, 40, 70, .08) !important; padding: 3px 8px 4px !important; min-width: 0 !important; height: auto !important; min-height: 0 !important; flex: none !important; text-decoration: none; color: inherit; }
#piStats .stat.on { border-top-color: var(--accent, #2b5d8a) !important; }
#piStats .stat .k { white-space: nowrap !important; font-size: 9.5px !important; letter-spacing: .03em !important; overflow: hidden; text-overflow: ellipsis; }
#piStats .stat .v { font-size: 16px !important; font-family: inherit !important; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
</style>
<?php if ($coErr): ?><p class="bad"><?= h($coErr) ?></p><?php endif; ?>
<?php if ($err && $typeF !== 'company'): ?><p class="bad"><?= h($err) ?></p><?php elseif (!$impRows && !$audit): ?><p class="dim">No pay periods have been imported yet.</p><?php else: ?>
<div class="stat-bar" id="piStats">
    <a class="stat clickable<?= $showF === 'imported' ? ' on' : '' ?>" href="<?= h($tileUrl('imported')) ?>" title="Show the imported pay periods"><div class="k">Pay periods imported</div><div class="v"><?= $imported ?></div></a>
    <div class="stat"><div class="k">First pay period ending</div><div class="v"><?= h(bp_date($earliest['P'])) ?></div></div>
    <div class="stat"><div class="k">Latest pay period ending</div><div class="v"><?= h(bp_date($latest['P'])) ?></div></div>
    <a class="stat clickable<?= $showF === 'missing' ? ' on' : '' ?>" href="<?= h($tileUrl('missing')) ?>" title="Show only the missing pay periods"><div class="k">Missing</div><div class="v<?= $missing ? ' flag' : '' ?>"><?= $missing ?></div></a>
    <a class="stat clickable<?= $showF === 'check' ? ' on' : '' ?>" href="<?= h($tileUrl('check')) ?>" title="Show only the pay periods to check"><div class="k">To check</div><div class="v<?= $check ? ' flag' : '' ?>"><?= $check ?></div></a>
    <div class="stat"><div class="k">Units on the latest</div><div class="v"><?= $latest ? (int)$latest['Units'] : 0 ?></div></div>
    <div class="stat" title="Total of the imported pay periods listed below"><div class="k">Earnings</div><div class="v"><?= h(bp_money($tEarn)) ?></div></div>
    <div class="stat" title="Total of the imported pay periods listed below"><div class="k">Deductions</div><div class="v"><?= h(bp_money($tDed)) ?></div></div>
    <div class="stat" title="Total of the imported pay periods listed below"><div class="k">Net pay</div><div class="v"><?= h(bp_money($tNet)) ?></div></div>
</div>
<?php
$piSum = [];
foreach (['Company', 'Broker'] as $pt) {
    $a = array_values(array_filter($auditY, fn($r) => $r['Type'] === $pt)); $ai = array_values(array_filter($a, fn($r) => $r['Imported']));
    $rw = array_values(array_filter($auditY, fn($r) => $r['Type'] === $pt && !empty($r['Imported'])));
    $piSum[$pt] = ['imp' => count($ai), 'miss' => count(array_filter($a, fn($r) => $r['Status'] === 'Missing')), 'chk' => count(array_filter($a, $isChk)),
        'units' => array_sum(array_map(fn($r) => (int)$r['Units'], $rw)), 'lines' => array_sum(array_map(fn($r) => (int)($r['Lines'] ?? 0), $rw)),
        'e' => array_sum(array_map(fn($r) => (float)$r['Earnings'], $rw)), 'd' => array_sum(array_map(fn($r) => (float)$r['Deductions'], $rw)), 'n' => array_sum(array_map(fn($r) => (float)$r['NetPay'], $rw))];
} ?>
<div class="fx-card pi-sum"><table class="report-table pi-table"><thead><tr><th></th><th class="num">Imported</th><th class="num">Missing</th><th class="num">To check</th><th class="num" title="Units paid, added up over the pay periods">Units paid</th><th class="num">Payment lines</th><th class="num">Earnings</th><th class="num">Deductions</th><th class="num">Net pay</th></tr></thead><tbody>
<?php foreach ($piSum as $pt => $x): ?><tr><td><b><?= h($pt) ?></b></td><td class="num"><?= $x['imp'] ?></td><td class="num<?= $x['miss'] ? ' bad' : '' ?>"><?= $x['miss'] ?></td><td class="num<?= $x['chk'] ? ' bad' : '' ?>"><?= $x['chk'] ?></td><td class="num"><?= number_format($x['units']) ?></td><td class="num"><?= number_format($x['lines']) ?></td><td class="num"><?= h(bp_money($x['e'])) ?></td><td class="num"><?= h(bp_money($x['d'])) ?></td><td class="num"><?= h(bp_money($x['n'])) ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<div class="pi-two">
<?php foreach (['Company', 'Broker'] as $piType): $tr = array_values(array_filter($rows, fn($r) => $r['Type'] === $piType)); ?>
<div class="fx-card"><div class="pi-bar"><?= h($piType) ?> <span class="dim"><?= count($tr) ?> pay periods</span></div>
<div class="pi-sc"><table class="report-table pi-table"><thead><tr>
    <th>Pay period ending</th><th>Paid</th><th>Status</th><th class="num">Units</th><th class="num">Earnings</th><th class="num">Deductions</th><th class="num">Net pay</th><th>Note</th></tr></thead><tbody>
<?php foreach ($tr as $r): $cls = $r['Status'] === 'Missing' ? 'pi-miss' : (($r['Status'] === 'Imported' && empty($r['Flag'])) ? '' : 'pi-chk'); ?>
    <tr class="<?= $cls ?>"><td data-v="<?= h($r['P']) ?>"><?php if ($r['Imported']): ?><a class="pi-link" href="<?= h($r['Link']) ?>"><?= h(bp_date($r['P'])) ?></a><?php else: ?><?= h(bp_date($r['P'])) ?><?php endif; ?></td>
        <td class="dim" data-v="<?= h($r['PayDate'] ?? '') ?>"><?= h(bp_date($r['PayDate'] ?? '', false)) ?></td><td><?= pi_pill($r['Status']) ?></td>
<?php if ($r['Imported']): ?>
        <td class="num"><?= (int)$r['Units'] ?></td><td class="num"><?= $r['Earnings'] === null ? '' : h(bp_money($r['Earnings'])) ?></td><td class="num"><?= $r['Deductions'] === null ? '' : h(bp_money($r['Deductions'])) ?></td><td class="num"><?= $r['NetPay'] === null ? '' : h(bp_money($r['NetPay'])) ?></td>
<?php else: ?>
        <td colspan="4" class="dim" style="text-align:center;font-style:italic">&mdash; not imported &mdash;</td>
<?php endif; ?>
        <td class="note <?= ($r['Status'] === 'Imported' && empty($r['Flag'])) ? 'dim' : '' ?>" title="<?= h($r['SourceFile'] ?? '') ?>"><?= h($r['Note']) ?></td></tr>
<?php endforeach; ?>
<?php if (!$tr): ?><tr><td colspan="8" class="dim">Nothing to show for these filters.</td></tr><?php endif; ?>
</tbody></table></div></div>
<?php endforeach; ?>
</div>
<script>
(function () {   // click a column heading to sort; click again to reverse (not-imported rows have blanks and sort last)
  function val(td) { if (!td) return null; var v = td.hasAttribute("data-v") ? td.getAttribute("data-v") : td.textContent.trim(); if (v === "" || /not imported/i.test(v)) return null;
    if (/^-?\$?[\d,]*\.?\d+$/.test(v)) return parseFloat(v.replace(/[$,]/g, "")); return v.toLowerCase(); }
  Array.prototype.forEach.call(document.querySelectorAll(".pi-table"), function (t) {
    var sc = -1, sd = 1;
    Array.prototype.forEach.call(t.tHead.rows[0].cells, function (th, idx) { th.style.cursor = "pointer"; th.style.userSelect = "none"; th.title = "Click to sort";
      th.addEventListener("click", function () {
        sd = sc === idx ? -sd : 1; sc = idx;
        Array.prototype.forEach.call(t.tHead.rows[0].cells, function (x) { x.classList.remove("s-asc", "s-desc"); }); th.classList.add(sd === 1 ? "s-asc" : "s-desc");
        var tb = t.tBodies[0], rows = Array.prototype.filter.call(tb.rows, function (r) { return r.cells.length > 2; }).map(function (r, i) { var short = r.cells.length < 8, k = short ? (idx >= 3 && idx <= 6 ? null : val(r.cells[idx === 7 ? 4 : idx])) : val(r.cells[idx]); return { r: r, i: i, v: k }; });
        rows.sort(function (a, b) { if (a.v === null || b.v === null) return a.v === b.v ? a.i - b.i : (a.v === null ? 1 : -1);
          var c = (typeof a.v === "number" && typeof b.v === "number") ? a.v - b.v : String(a.v).localeCompare(String(b.v), undefined, { numeric: true }); return c ? c * sd : a.i - b.i; });
        rows.forEach(function (x) { tb.appendChild(x.r); });
      }); });
  });
})();
</script>
<script>Array.prototype.forEach.call(document.querySelectorAll("#piForm select"), function (s) { s.addEventListener("change", function () { document.getElementById("piForm").submit(); }); });</script>
<?php endif; ?>
<?php fuel_shell_loaded(); payroll_shell_end(); ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
