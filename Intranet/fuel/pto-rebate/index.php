<?php
// Fuel Reporting > PTO Fuel Rebate (Task 24): the PTO diesel rebate claims from Holly Transportation Services.
// Tabs: Claims (upload a file, claim status and each claim checked against its unit detail), Rebate by unit (unit x month), Trend (rebate per month).
// Reads dbo.PTORebateMonthly, PTORebateClaim and view dbo.vPTORebateClaimCheck through report_ro. The upload saves through the separate pto_upload login (pto_rebate_lib.php).
$pageTitle = 'PTO Fuel Rebate';
ini_set('max_execution_time', 300);
require __DIR__ . '/../../includes/functions.php';
require_page_access('fuel-pto-rebate');
require __DIR__ . '/pto_rebate_lib.php';
require_once __DIR__ . '/../../payroll/brokers/lib.php';   // bp_sort_js(), bp_money(), bp_date()
if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['pto_csrf'])) $_SESSION['pto_csrf'] = bin2hex(random_bytes(16));

function pto_pill(string $status): string {
    $map = ['OK' => 'pill-success', 'Received' => 'pill-success', 'WARNING' => 'pill-nodata', 'Pending' => 'pill-nodata', 'FAILED' => 'pill-failed', 'Different' => 'pill-failed', 'No unit detail' => 'pill-unknown', 'No claim amount' => 'pill-unknown'];
    return '<span class="pill ' . ($map[$status] ?? 'pill-unknown') . '"><span class="pill-dot" aria-hidden="true"></span>' . h($status === 'No unit detail' ? 'No unit' : $status) . '</span>';
}

// ---- Upload (posted from the Claims tile) -------------------------------------------
$result = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    @set_time_limit(300);
    if (!hash_equals($_SESSION['pto_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $result = ['status' => 'FAILED', 'message' => 'The page expired. Reload it and upload the file again.', 'lines' => []];
    } elseif (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        $err = $_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE;
        $why = [UPLOAD_ERR_INI_SIZE => 'the file is larger than the server allows (upload_max_filesize)', UPLOAD_ERR_FORM_SIZE => 'the file is too large', UPLOAD_ERR_PARTIAL => 'the upload was interrupted', UPLOAD_ERR_NO_FILE => 'no file was chosen'][$err] ?? "upload error $err";
        $result = ['status' => 'FAILED', 'message' => "Nothing was imported: $why.", 'lines' => []];
    } else {
        $u = function_exists('current_user') ? current_user() : null;
        $who = $u ? (trim((string)($u['DisplayName'] ?? '')) !== '' ? trim((string)$u['DisplayName']) : trim((string)($u['Username'] ?? ''))) : ($_SERVER['REMOTE_ADDR'] ?? '');
        $result = pto_import_upload($_FILES['file']['tmp_name'], $_FILES['file']['name'], $who);
    }
}

// ---- Data ------------------------------------------------------------------
$dbError = null; $claims = []; $lastLoad = null; $monthly = []; $years = []; $year = 0; $unitList = []; $unitSel = '';
$mn = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
try {
    $pdo = get_pdo();
    $feeOk = true;   // sql/252 (the processor's share): without it the page shows the gross figures and says so
    $cl = "CONVERT(varchar(10), [Period Start], 120) AS PeriodStart, CONVERT(varchar(10), [Period End], 120) AS PeriodEnd, [Claim Type] AS ClaimType, Status, [Pending] AS Pending, [Received] AS Received,
                CONVERT(varchar(10), [Status Updated On], 120) AS StatusUpdatedOn, Units, [Unit Months] AS UnitMonths, [Unit Detail Total] AS UnitDetailTotal, [Difference] AS Diff, [Check Status] AS CheckStatus";
    try { $claims = $pdo->query("SELECT $cl, FeePct, [Gross] AS Gross, [Fee] AS Fee, [Net] AS Net, [Net Pending] AS NetPending, [Net Received] AS NetReceived FROM dbo.vPTORebateClaimNet ORDER BY [Period Start] DESC, [Claim Type]")->fetchAll(); }
    catch (Throwable $e0) { $feeOk = false; $claims = $pdo->query("SELECT $cl FROM dbo.vPTORebateClaimCheck ORDER BY [Period Start] DESC, [Claim Type]")->fetchAll();
        foreach ($claims as $k => $c) { $g = (float)$c['Pending'] + (float)$c['Received']; $claims[$k] += ['FeePct' => 0, 'Gross' => $g, 'Fee' => 0, 'Net' => $g, 'NetPending' => (float)$c['Pending'], 'NetReceived' => (float)$c['Received']]; } }
    $lastLoad = $pdo->query("SELECT CONVERT(varchar(19), MAX(D), 120) FROM (SELECT MAX(ISNULL(UpdatedDateTime, ImportDateTime)) AS D FROM dbo.PTORebateMonthly UNION ALL SELECT MAX(ISNULL(UpdatedDateTime, ImportDateTime)) FROM dbo.PTORebateClaim) X")->fetchColumn();
    {
        try { $monthly = $pdo->query("SELECT LTRIM(RTRIM(Unit)) AS Unit, CONVERT(varchar(10), RebateMonth, 120) AS M, NetRebate AS Rebate, Rebate AS Gross FROM dbo.vPTORebateMonthlyNet")->fetchAll(); }
        catch (Throwable $e1) { $feeOk = false; $monthly = $pdo->query("SELECT LTRIM(RTRIM(Unit)) AS Unit, CONVERT(varchar(10), RebateMonth, 120) AS M, Rebate, Rebate AS Gross FROM dbo.PTORebateMonthly")->fetchAll(); }
        $years = array_values(array_unique(array_map(fn($r) => (int)substr($r['M'], 0, 4), $monthly))); rsort($years);
        $year = (int)($_GET['y'] ?? 0); if ($year && !in_array($year, $years, true)) $year = 0;
        if (!$year && ($_GET['y'] ?? '') !== 'all' && $years) $year = $years[0];
        $unitList = array_values(array_unique(array_map(fn($r) => (string)$r['Unit'], $monthly)));
        usort($unitList, fn($a, $b) => (is_numeric($a) && is_numeric($b)) ? (int)$a <=> (int)$b : strcmp($a, $b));
        $unitSel = (string)($_GET['u'] ?? ''); if ($unitSel !== '' && !in_array($unitSel, $unitList, true)) $unitSel = '';
    }
} catch (Throwable $e) { $dbError = safe_err($e); }
$self = BASE_URL . '/fuel/pto-rebate/';
$breadcrumb = '<a href="' . BASE_URL . '/fuel/">Fuel Reporting</a> / PTO Fuel Rebate';
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/fuel-shell.php';
fuel_shell_start('fuel-pto-rebate');
fuel_shell_head('PTO Fuel Rebate');
$sbC = $sbU = $sbT = [];   // stat pills from each tile, shown together above the tiles
ob_start();
$m2 = fn($v) => ($v === null || $v === '') ? '' : bp_money($v);
?>
<style>
.page { max-width: none; }
.dim { color: var(--ink-soft); }
.sd-bar { display: flex; flex-wrap: wrap; gap: 8px 14px; align-items: flex-end; margin: 0 0 8px; font-size: 13px; }
.sd-bar label { display: flex; flex-direction: column; gap: 2px; font-size: 11px; color: var(--ink-soft); }
.sd-bar select, .sd-bar input, .sd-bar button { font: inherit; font-size: 13px; padding: 4px 8px; height: 30px; box-sizing: border-box; color: var(--ink); }
.bp-table { border-collapse: collapse; width: 100%; font-size: 12.5px; font-family: inherit; }
.bp-table th, .bp-table td { white-space: nowrap; padding: 4px 8px; line-height: 1.25; text-align: left; border-bottom: 1px solid #eceff4; }
.bp-table th { height: 27px; box-sizing: border-box; cursor: pointer; user-select: none; background: #f7f5ee; font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: #5b6472; }
.bp-table th:hover { text-decoration: underline; }
.bp-table th.s-asc::after { content: " \25B2"; font-size: 9px; } .bp-table th.s-desc::after { content: " \25BC"; font-size: 9px; }
.bp-table td.num, .bp-table th.num { text-align: right; font-variant-numeric: tabular-nums; }
.bp-table td.bad { color: var(--fail); }
.bp-table tr.bp-total td { font-weight: 400; border-top: 2px solid var(--ink); font-size: 12.5px; }
.bp-table .pill { padding: 1px 8px 1px 6px; font-size: 12px; }
.pto-up .sd-bar { margin: 0; }
.pto-result { margin: 0 0 10px; } .pto-issues { margin: 4px 0; padding-left: 20px; font-size: 13px; } .pto-issues .pto-warning strong { color: var(--nodata); } .pto-issues .pto-error strong { color: var(--fail); }
.pto-log { margin: 4px 0; padding-left: 20px; font-size: 12px; }
.bp-fill { overflow: auto; max-height: calc(100vh - 300px); border-bottom: 1px solid var(--line); }
.bp-fill thead th { position: sticky; top: 0; z-index: 3; background: #f7f5ee; border-bottom: 0; box-shadow: inset 0 -1px 0 #d6dbe5; }
.an-chart { margin: 0 0 12px; max-width: 1400px; } .an-chart h2 { font-size: 13px; margin: 0 0 4px; font-weight: 600; } .an-chart svg { width: 100%; height: auto; display: block; }
.an-chart .gl { stroke: var(--line); stroke-width: 1; } .an-chart .ax { fill: var(--ink-soft); font-size: 11px; } .an-chart .b1 { fill: var(--accent); } .an-chart rect:hover { opacity: .75; }
.an-chart .cp { stroke: var(--ink-soft); stroke-width: 1; stroke-dasharray: 3 3; opacity: .6; }

.yc-flow{display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1fr); grid-template-rows:minmax(0,1fr) minmax(0,1fr); gap:6px; flex:1 1 auto; min-height:0; overflow:hidden;}
.yc-sec{background:var(--panel,#fff); border:1px solid var(--line,#e1e6ef); border-radius:10px; padding:6px 12px 8px; box-sizing:border-box; display:flex; flex-direction:column; margin:0 !important; min-height:0; overflow:hidden;}
.yc-bar{display:flex; align-items:center; gap:8px; font:700 13px/20px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; color:var(--navy,#0e1a2e); margin:0 0 4px; min-height:28px; flex:none; user-select:none;} .yc-bar form{margin:0;} .yc-bar label{font-weight:400;}
.pt-body{flex:1 1 0; min-height:0; overflow:auto;} #ptoC th, #ptoC td{padding:4px 5px;} #ptoC{font-size:12px;} #ptoC .pill{font-size:11px; padding:1px 6px 1px 5px;} .pt-body{scrollbar-gutter:auto;} .pt-body .table-scroll, .pt-body .bp-fill{overflow:visible !important; max-height:none !important; border-bottom:0;} .pt-body .bp-fill thead th{top:0;}
.fs-xb{margin-left:auto; font:inherit; font-size:11px; font-weight:600; padding:1px 8px; border:1px solid var(--line,#e1e6ef); border-radius:6px; background:var(--panel,#fff); color:var(--accent,#2b5d8a); cursor:pointer; height:auto;} .fs-xb:hover{background:#eef4fc;}
.yc-flow.yc-focus{grid-template-columns:minmax(0,1fr); grid-template-rows:minmax(0,1fr);} .yc-flow.yc-focus > .yc-sec:not(.yc-xl){display:none !important;} .yc-flow.yc-focus > .yc-xl{grid-row:1 !important; grid-column:1 !important;}
.pt-foot { flex: none; border-top: 1px solid var(--line, #e1e6ef); padding-top: 6px; margin-top: 6px; font-size: 12px; } .pt-foot .pto-result { margin: 0 0 4px; max-height: 80px; overflow: auto; } .pt-foot p { margin: 0 0 3px; }
.pto-up { display: flex; align-items: center; gap: 8px; margin: 0; } .pto-up input[type=file] { font: inherit; font-size: 12px; max-width: 230px; }
.yd-btn { height: 24px; padding: 0 14px; border: 0; border-radius: 4px; background: #1f5fae; color: #fff; font-weight: 700; font-size: 12.5px; cursor: pointer; }
#ptStats{margin:0 !important; grid-template-columns:repeat(var(--n),minmax(0,1fr)) !important; gap:6px !important;} #ptStats .stat{padding:3px 8px 4px !important; height:auto !important; min-height:0 !important; overflow:visible !important;} #ptStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; overflow:hidden; text-overflow:ellipsis;} #ptStats .stat .v{font-size:17px !important; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;}
@media (max-width:1500px){ #ptStats{grid-template-columns:repeat(auto-fit,minmax(130px,1fr)) !important;} #ptStats .stat .v{font-size:20px !important;} }
.yc-bar select.month-select{background:#fff; color:var(--ink,#1b2230); border:1px solid #c9d1de; border-radius:6px; font-family:inherit; height:26px; box-sizing:border-box; font-size:12px; padding:2px 6px; width:auto; min-width:0; max-width:none;} .yc-bar label{font-size:12px;}
.bp-table thead tr.bp-total td { position: sticky; top: 27px; z-index: 3; background: #fff; border-top: 0; border-bottom: 0; box-shadow: inset 0 -2px 0 var(--ink); font-weight: 400; }   /* a shadow, not a border: collapsed borders do not travel with a sticky cell */
#ptoU th:first-child, #ptoU td:first-child { position: sticky; left: 0; z-index: 2; background: #fff; min-width: 64px; width: 64px; box-sizing: border-box; }
#ptoU th:nth-child(2), #ptoU td:nth-child(2) { position: sticky; left: 64px; z-index: 2; background: #fff; box-sizing: border-box; min-width: 84px; width: 84px; }
#ptoU.pt-all th:nth-child(2), #ptoU.pt-all td:nth-child(2) { min-width: 56px; width: 56px; }
#ptoU.pt-all th:nth-child(3), #ptoU.pt-all td:nth-child(3) { position: sticky; left: 120px; z-index: 2; background: #fff; box-sizing: border-box; min-width: 84px; width: 84px; }
#ptoU:not(.pt-all) th:nth-child(2), #ptoU:not(.pt-all) td:nth-child(2), #ptoU.pt-all th:nth-child(3), #ptoU.pt-all td:nth-child(3) { box-shadow: 1px 0 0 #d6dbe5; }
#ptoU thead th:nth-child(-n+3) { z-index: 5; background: #f7f5ee; } #ptoU thead tr.bp-total td:nth-child(-n+3) { z-index: 4; background: #fff; }
#ptoU:not(.pt-all) thead th:nth-child(3), #ptoU:not(.pt-all) thead tr.bp-total td:nth-child(3), #ptoU:not(.pt-all) td:nth-child(3) { position: static; z-index: auto; }
#ptoU:not(.pt-all) thead th:nth-child(3) { position: sticky; top: 0; z-index: 3; background: #f7f5ee; } #ptoU:not(.pt-all) thead tr.bp-total td:nth-child(3) { position: sticky; top: 27px; z-index: 3; background: #fff; }
#ptoU thead tr.bp-total td { box-shadow: inset 0 -2px 0 var(--ink) !important; }   /* the locked cells' edge line must not replace the black line */
#ptoU:not(.pt-all) thead tr.bp-total td:nth-child(2), #ptoU.pt-all thead tr.bp-total td:nth-child(3) { box-shadow: inset 0 -2px 0 var(--ink), 1px 0 0 #d6dbe5 !important; }
#ptoU thead tr:first-child th { box-shadow: inset 0 -1px 0 #d6dbe5; } #ptoU:not(.pt-all) thead tr:first-child th:nth-child(2), #ptoU.pt-all thead tr:first-child th:nth-child(3) { box-shadow: inset 0 -1px 0 #d6dbe5, 1px 0 0 #d6dbe5; }
</style>

<?php if ($dbError): ?><p class="bad">The PTO rebate tables could not be read -- have the scripts for Task 24 been run, and SELECT granted to report_ro? <?= h($dbError) ?></p>
<?php else: ?>
<div class="yc-flow" id="ptFlow">
<div class="yc-sec" id="ptSecC"><div class="yc-bar">Claims</div><div class="pt-body">
<?php if (!$claims): ?><p class="dim">No claims loaded yet. Upload the client status sheet.</p><?php else:
    $tP = $tR = $tF = $tG = 0.0; foreach ($claims as $c) { $tP += (float)$c['NetPending']; $tR += (float)$c['NetReceived']; $tG += (float)$c['Gross']; $tF += (float)$c['Fee']; }
    $latest = $claims[0]; $nDiff = count(array_filter($claims, fn($c) => $c['CheckStatus'] === 'Different')); ?>
<?php $d0 = function ($v) { return '$' . number_format((float)$v); };
    $sbC = [['Latest claim', date('M', strtotime($latest['PeriodStart'])) . '-' . date('M Y', strtotime($latest['PeriodEnd'])), false], ['Status', (string)$latest['Status'], false],
    ['Received (net)', $d0($tR), false], ['Pending (net)', $d0($tP), false], ['Processor share', $feeOk ? $d0($tF) : 'run sql/252', !$feeOk], ['Claims that differ', (string)$nDiff, $nDiff > 0],
    ['Last change', $lastLoad ? date('M j', strtotime($lastLoad)) : '-', false]]; ?>

<div class="table-scroll bp-fill"><table class="report-table bp-table" id="ptoC"><thead><tr><th>Claim period</th><th>Status</th><th class="num">Gross</th><th class="num">Fee</th><th class="num">Net</th><th>Updated</th><th class="num">Units</th><th class="num">Unit detail</th><th class="num">Diff</th><th>Check</th></tr><tr class="bp-total"><td>Total</td><td></td><td class="num"><?= h(bp_money($tG)) ?></td><td class="num"><?= $feeOk ? h(bp_money($tF)) : '' ?></td><td class="num"><?= h(bp_money($tR + $tP)) ?></td><td></td><td></td><td></td><td></td><td></td></tr></thead><tbody>
<?php foreach ($claims as $c): ?>
    <tr><td data-v="<?= h($c['PeriodStart']) ?>"><?= h(date('M j', strtotime($c['PeriodStart']))) ?> - <?= h(date('M j, Y', strtotime($c['PeriodEnd']))) ?></td><td><?= pto_pill($c['Status']) ?></td>
        <td class="num"><?= h($m2($c['Gross'])) ?></td><td class="num"><?= $feeOk ? h($m2($c['Fee'])) : '' ?></td><td class="num"><?= h($m2($c['Net'])) ?></td><td data-v="<?= h($c['StatusUpdatedOn']) ?>"><?= h($c['StatusUpdatedOn'] ? date('M j, Y', strtotime($c['StatusUpdatedOn'])) : '') ?></td>
        <td class="num"><?= h($c['Units']) ?></td><td class="num"><?= h($m2($c['UnitDetailTotal'])) ?></td><td class="num<?= $c['CheckStatus'] === 'Different' ? ' bad' : '' ?>"><?= h($m2($c['Diff'])) ?></td><td><?= pto_pill($c['CheckStatus']) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php bp_sort_js(['ptoC']); endif; ?>

</div>
<div class="pt-foot">
<?php if ($result): ?>
<section class="pto-result">
    <p><?= pto_pill($result['status']) ?> <?= h($result['message']) ?></p>
    <?php $issues = array_filter($result['lines'], fn($l) => $l[0] !== 'INFO'); $info = array_filter($result['lines'], fn($l) => $l[0] === 'INFO'); ?>
    <?php if ($issues): ?><ul class="pto-issues"><?php foreach ($issues as $l): ?><li class="pto-<?= strtolower(h($l[0])) ?>"><strong><?= h($l[0]) ?></strong> <?= h($l[1]) ?></li><?php endforeach; ?></ul><?php endif; ?>
    <?php if ($info): ?><details><summary class="dim" style="font-size:13px;cursor:pointer">Import log (<?= count($info) ?> lines)</summary><ul class="pto-log"><?php foreach ($info as $l): ?><li><?= h($l[1]) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
</section>
<?php endif; ?>
<form class="pto-up" method="post" enctype="multipart/form-data" action="<?= h($self) ?>">
    <input type="hidden" name="csrf" value="<?= h($_SESSION['pto_csrf']) ?>"><input type="hidden" name="MAX_FILE_SIZE" value="<?= (int)PTO_MAX_BYTES ?>">
    <span class="dim" title="Either the rebate per unit per month workbook or the client status sheet. A newer copy updates only what changed; nothing is deleted.">Holly file (.xlsx)</span>
    <input type="file" name="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required><button type="submit" class="yd-btn">Upload</button>
</form>
</div>
</div>
<div class="yc-sec" id="ptSecU"><div class="yc-bar" title="Net of the processor's share">Rebate by unit (net)<?php if ($monthly): ?><form method="get" style="margin-left:10px" id="ptoForm">
    <label>Year <select name="y" class="month-select"><?php foreach ($years as $y): ?><option value="<?= $y ?>"<?= $y === $year ? ' selected' : '' ?>><?= $y ?></option><?php endforeach; ?><option value="all"<?= !$year ? ' selected' : '' ?>>All years</option></select></label> <label>Unit <select name="u" class="month-select"><option value="">All units</option><?php foreach ($unitList as $u0): ?><option value="<?= h($u0) ?>"<?= $u0 === $unitSel ? ' selected' : '' ?>><?= h($u0) ?></option><?php endforeach; ?></select></label><noscript><button type="submit">Show</button></noscript></form><?php endif; ?></div><div class="pt-body">

<?php if (!$monthly): ?><p class="dim">No unit detail loaded yet. Upload the rebate per unit per month workbook.</p><?php else:
    $cols = $year ? range(1, 12) : $years; $grid = []; $colTot = array_fill_keys($cols, 0.0);
    foreach ($monthly as $r) { $y = (int)substr($r['M'], 0, 4); $mo = (int)substr($r['M'], 5, 2); if ($year && $y !== $year) continue; if ($unitSel !== '' && (string)$r['Unit'] !== $unitSel) continue; $c = $year ? $mo : $y;
        $grid[$r['Unit']][$c] = ($grid[$r['Unit']][$c] ?? 0.0) + (float)$r['Rebate']; $colTot[$c] += (float)$r['Rebate']; }
    uksort($grid, fn($a, $b) => (is_numeric($a) && is_numeric($b)) ? (int)$a <=> (int)$b : strcmp((string)$a, (string)$b));
    asort($years); $years = array_reverse(array_values($years)); $gt = array_sum($colTot); ?>

<?php $sbU = [['Units', (string)count($grid), false], ['Net rebate ' . ($year ?: 'all years'), '$' . number_format($gt), false]]; ?>
<?php if ($year): ?>
<div class="table-scroll bp-fill"><table class="report-table bp-table" id="ptoU"><thead><tr><th>Unit</th><th class="num">Total</th>
<?php foreach ($cols as $c): ?><th class="num"><?= h($year ? $mn[$c - 1] : $c) ?></th><?php endforeach; ?></tr><tr class="bp-total"><td>Total</td><td class="num"><?= h(bp_money($gt)) ?></td><?php foreach ($cols as $c): ?><td class="num"><?= h(bp_money($colTot[$c])) ?></td><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($grid as $u => $row): $t = array_sum($row); ?>
    <tr><td><?= h($u) ?></td><td class="num"><?= h(bp_money($t)) ?></td><?php foreach ($cols as $c): ?><td class="num"><?= isset($row[$c]) ? h(bp_money($row[$c])) : '' ?></td><?php endforeach; ?></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php else:   /* all years: one row per unit per year, months across, the same layout as a single year */
    $yg = []; $mTot = array_fill(1, 12, 0.0);
    foreach ($monthly as $r) { if ($unitSel !== '' && (string)$r['Unit'] !== $unitSel) continue; $y = (int)substr($r['M'], 0, 4); $mo = (int)substr($r['M'], 5, 2);
        $yg[$r['Unit']][$y][$mo] = ($yg[$r['Unit']][$y][$mo] ?? 0.0) + (float)$r['Rebate']; $mTot[$mo] += (float)$r['Rebate']; }
    uksort($yg, fn($a, $b) => (is_numeric($a) && is_numeric($b)) ? (int)$a <=> (int)$b : strcmp((string)$a, (string)$b)); $gT = array_sum($mTot); ?>
<div class="table-scroll bp-fill"><table class="report-table bp-table pt-all" id="ptoU"><thead><tr><th>Unit</th><th class="num">Year</th><th class="num">Total</th><?php for ($m = 1; $m <= 12; $m++): ?><th class="num"><?= h($mn[$m - 1]) ?></th><?php endfor; ?></tr>
<tr class="bp-total"><td>Total</td><td></td><td class="num"><?= h(bp_money($gT)) ?></td><?php for ($m = 1; $m <= 12; $m++): ?><td class="num"><?= h(bp_money($mTot[$m])) ?></td><?php endfor; ?></tr></thead><tbody>
<?php foreach ($yg as $u => $byY): krsort($byY); foreach ($byY as $y => $row): ?>
    <tr><td><?= h($u) ?></td><td class="num"><?= $y ?></td><td class="num"><?= h(bp_money(array_sum($row))) ?></td><?php for ($m = 1; $m <= 12; $m++): ?><td class="num"><?= isset($row[$m]) ? h(bp_money($row[$m])) : '' ?></td><?php endfor; ?></tr>
<?php endforeach; endforeach; ?>
</tbody></table></div>
<?php endif; ?>
<script>var f = document.getElementById("ptoForm"); Array.prototype.forEach.call(f.querySelectorAll("select"), function (x) { x.addEventListener("change", function () { f.submit(); }); });</script>
<?php bp_sort_js(['ptoU']); endif; ?>

</div></div>
<div class="yc-sec" id="ptSecS"><div class="yc-bar">Summary by year</div><div class="pt-body">
<?php if (!$claims && !$monthly): ?><p class="dim">Nothing loaded yet.</p><?php else:
    $sy = [];
    foreach ($monthly as $r) { $y = (int)substr($r['M'], 0, 4); $sy[$y]['u'][$r['Unit']] = 1; $sy[$y]['m'][substr($r['M'], 0, 7)] = 1; }
    foreach ($claims as $c) { $y = (int)substr($c['PeriodStart'], 0, 4); $sy[$y]['g'] = ($sy[$y]['g'] ?? 0.0) + (float)$c['Gross']; $sy[$y]['f'] = ($sy[$y]['f'] ?? 0.0) + (float)$c['Fee']; $sy[$y]['net'] = ($sy[$y]['net'] ?? 0.0) + (float)$c['Net']; $sy[$y]['n'] = ($sy[$y]['n'] ?? 0) + 1; if ($c['CheckStatus'] === 'Different') $sy[$y]['dif'] = ($sy[$y]['dif'] ?? 0) + 1; }
    krsort($sy); $gG = $gF = $gN = 0.0; ?>
<div class="table-scroll bp-fill"><table class="report-table bp-table" id="ptoS"><thead><tr><th>Year</th><th class="num">Claims</th><th class="num">Gross</th><th class="num">Fee</th><th class="num">Net</th><th class="num">Units</th><th class="num">Months</th><th class="num">Differ</th></tr><tr class="bp-total"><td>Total</td><td></td><td class="num"><?= h(bp_money($gG)) ?></td><td class="num"><?= $feeOk ? h(bp_money($gF)) : '' ?></td><td class="num"><?= h(bp_money($gN)) ?></td><td></td><td></td><td></td></tr></thead><tbody>
<?php foreach ($sy as $y => $r): $gG += $r['g'] ?? 0; $gF += $r['f'] ?? 0; $gN += $r['net'] ?? 0; ?>
    <tr><td><?= $y ?></td><td class="num"><?= (int)($r['n'] ?? 0) ?></td><td class="num"><?= h(bp_money($r['g'] ?? 0)) ?></td><td class="num"><?= $feeOk ? h(bp_money($r['f'] ?? 0)) : '' ?></td><td class="num"><?= h(bp_money($r['net'] ?? 0)) ?></td><td class="num"><?= isset($r['u']) ? count($r['u']) : '' ?></td><td class="num"><?= isset($r['m']) ? count($r['m']) : '' ?></td><td class="num<?= !empty($r['dif']) ? ' bad' : '' ?>"><?= (int)($r['dif'] ?? 0) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php bp_sort_js(['ptoS']); endif; ?>
</div></div>
<div class="yc-sec" id="ptSecT"><div class="yc-bar">Trend</div><div class="pt-body">

<?php if (!$monthly): ?><p class="dim">No unit detail loaded yet. Upload the rebate per unit per month workbook.</p><?php else:
    $byM = []; foreach ($monthly as $r) { $k = substr($r['M'], 0, 7); $byM[$k] = ($byM[$k] ?? 0.0) + (float)$r['Rebate']; } ksort($byM); $keys = array_keys($byM); $n = count($keys);
    $mx = max($byM) ?: 1; $mag = pow(10, floor(log10($mx))); $step = $mag; foreach ([1, 2, 2.5, 5, 10] as $f) { if ($mx / ($f * $mag) <= 5) { $step = $f * $mag; break; } } $top = ceil($mx / $step) * $step;
    $W = 1400; $H = 240; $L = 64; $B = 26; $T = 8; $slot = ($W - $L - 8) / $n; $bw = max(3, min(30, $slot - 4)); $ph = $H - $B - $T;
    $best = array_search($mx, $byM); $claimAt = [];
    foreach ($claims as $c) { $k = substr($c['PeriodStart'], 0, 7); $i = array_search($k, $keys, true); if ($i !== false) $claimAt[$i] = $c; } ?>
<?php $sbT = [['Months', (string)$n, false], ['Total net rebate', '$' . number_format(array_sum($byM)), false], ['Best month', date('M Y', strtotime($best . '-01')), false]]; ?>
<div class="an-chart"><h2>Net rebate per month (all units); dashed lines mark the start of each claim period</h2>
<svg viewBox="0 0 <?= $W ?> <?= $H ?>" role="img" aria-label="PTO rebate per month">
<?php for ($g = 0; $g <= $top + 0.001; $g += $step): $y = $T + $ph - $ph * $g / $top; ?>
    <line class="gl" x1="<?= $L ?>" x2="<?= $W ?>" y1="<?= round($y, 1) ?>" y2="<?= round($y, 1) ?>"/><text class="ax" x="<?= $L - 6 ?>" y="<?= round($y + 4, 1) ?>" text-anchor="end">$<?= h(number_format($g)) ?></text>
<?php endfor; foreach ($keys as $i => $k): $x = $L + $slot * $i + ($slot - $bw) / 2; $hh = $ph * $byM[$k] / $top; ?>
    <?php if (isset($claimAt[$i])): $c = $claimAt[$i]; ?><line class="cp" x1="<?= round($L + $slot * $i, 1) ?>" x2="<?= round($L + $slot * $i, 1) ?>" y1="<?= $T ?>" y2="<?= $T + $ph ?>"><title><?= h('Claim ' . bp_date($c['PeriodStart'], false) . ' to ' . bp_date($c['PeriodEnd']) . ' (' . $c['Status'] . ')') ?></title></line><?php endif; ?>
    <rect class="b1" x="<?= round($x, 1) ?>" y="<?= round($T + $ph - $hh, 1) ?>" width="<?= round($bw, 1) ?>" height="<?= round($hh, 1) ?>" rx="2"><title><?= h(date('M Y', strtotime($k . '-01')) . ': ' . bp_money($byM[$k])) ?></title></rect>
    <?php if ($n <= 18 || $i % (int)ceil($n / 18) === 0): ?><text class="ax" x="<?= round($x + $bw / 2, 1) ?>" y="<?= $H - 8 ?>" text-anchor="middle"><?= h(date("M 'y", strtotime($k . '-01'))) ?></text><?php endif; ?>
<?php endforeach; ?>
</svg></div>
<?php endif; ?>
</div></div>
</div>
<?php endif; ?>
<?php
$bodyHtml = ob_get_clean();
$sb = array_merge($sbC ?? [], $sbU ?? [], $sbT ?? []);
if ($sb) { echo '<div class="stat-bar" id="ptStats" style="--n:' . count($sb) . '">'; foreach ($sb as $x) echo '<div class="stat"><span class="k">' . h($x[0]) . '</span><span class="v' . ($x[2] ? ' flag' : '') . '">' . h((string)$x[1]) . '</span></div>'; echo '</div>'; }
echo $bodyHtml;
fuel_shell_end();
echo '<script>(function () { var flow = document.getElementById("ptFlow"); if (!flow) return; var secs = Array.prototype.slice.call(flow.querySelectorAll(".yc-sec"));
  secs.forEach(function (sec) { var bar = sec.querySelector(".yc-bar"), bt = document.createElement("button"); bt.type = "button"; bt.className = "fs-xb"; bt.textContent = "Expand";
    bt.addEventListener("click", function () { var on = !sec.classList.contains("yc-xl"); secs.forEach(function (o) { o.classList.remove("yc-xl"); o.querySelector(".fs-xb").textContent = "Expand"; });
      if (on) { sec.classList.add("yc-xl"); bt.textContent = "Collapse"; } flow.classList.toggle("yc-focus", on); }); bar.appendChild(bt); }); })();</script>';
require __DIR__ . '/../../includes/footer.php'; ?>
