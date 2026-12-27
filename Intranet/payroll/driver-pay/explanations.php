<?php
// Payroll > Pay Explanations: company driver pays where the workbook and Paymate are not the same, and why. For payroll and management.
// Two lists: Still open (no reason yet) and Explained (reviewed with a reason, a line assigned to another code, vacation used for insurance, same money under other codes).
// Tables: views dbo.vDriverPayCheck and dbo.vDriverPayItemCheck; dbo.DriverPayReview (reason: sql/289), dbo.DriverPayLineAssign (imports/driver-pay/07b). Read only (report_ro).
$pageTitle = 'Pay Explanations';
ini_set('max_execution_time', 120);
require __DIR__ . '/../../includes/functions.php';
require_page_access('payroll-pay-explanations');
if (empty(current_user()['IsAdmin'])) {   // pay by driver: until sql/289 has registered the page (an unregistered page is open to everyone), administrators only
    $reg = false; try { $reg = (bool)get_pdo()->query("SELECT COUNT(*) FROM dbo.AppPages WHERE PageKey = 'payroll-pay-explanations' AND IsActive = 1")->fetchColumn(); } catch (Throwable $e) { }
    if (!$reg) { header('Location: ' . rtrim(BASE_URL, '/') . '/?denied=payroll-pay-explanations'); exit; }
}
require __DIR__ . '/../brokers/lib.php';   // bp_money(), bp_date(), bp_sort_js()
require_once __DIR__ . '/../../includes/pay-explain.php';
$pdo = get_pdo(); $err = ''; $warn = '';
$fy = isset($_GET['y']) ? (int)$_GET['y'] : (int)date('Y'); $fm = (int)($_GET['m'] ?? 0); $fp = preg_match('/^\d{4}-\d\d-\d\d$/', (string)($_GET['period'] ?? '')) ? (string)$_GET['period'] : '';
$allP = []; try { $allP = $pdo->query("SELECT CONVERT(varchar(10), PayPeriodEnd, 23) AS P FROM dbo.vDriverPayCheck GROUP BY PayPeriodEnd ORDER BY PayPeriodEnd DESC")->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) { $err = 'The driver pay tables could not be read: ' . safe_err($e); }
$inRange = function () use (&$allP, &$fy, &$fm) { return array_values(array_filter($allP, fn($d) => (!$fy || (int)substr($d, 0, 4) === $fy) && (!$fm || (int)substr($d, 5, 2) === $fm))); };
$periodsIn = $inRange(); if (!isset($_GET['y']) && !$periodsIn) { $fy = 0; $periodsIn = $inRange(); }   // nothing paid yet this year: every year
if ($fp !== '' && !in_array($fp, $periodsIn, true)) $fp = '';
$from = $fp !== '' ? $fp : ($periodsIn ? end($periodsIn) : ''); $to = $fp !== '' ? $fp : ($periodsIn[0] ?? '');
$open = []; $done = [];
if ($err === '' && $from !== '') try {
    $get = function (string $sql) use ($pdo, $from, $to) { $st = $pdo->prepare($sql); $st->execute([':f' => $from, ':t' => $to]); return $st->fetchAll(PDO::FETCH_ASSOC); };
    $rg = fn($c) => "$c >= CAST(:f AS date) AND $c <= CAST(:t AS date)";
    $pays = $get("SELECT CONVERT(varchar(10), PayPeriodEnd, 23) AS P, Workbook, DriverName, EmployeeName, EmpCode, WorkbookTotal, JournalTotal, Status, SettlementID, JournalID FROM dbo.vDriverPayCheck WHERE " . $rg('PayPeriodEnd') . " AND Status <> 'Nothing to pay'");
    $lines = []; foreach ($get("SELECT SettlementID, PayCode, WorkbookAmount, JournalAmount, Status FROM dbo.vDriverPayItemCheck WHERE " . $rg('PayPeriodEnd') . " AND Status <> 'OK'") as $r) $lines[(int)$r['SettlementID']][] = $r;
    $rev = []; try { foreach ($pdo->query("SELECT *, CONVERT(varchar(16), ReviewedAt, 120) AS At FROM dbo.DriverPayReview")->fetchAll(PDO::FETCH_ASSOC) as $r) $rev[trim((string)$r['ReviewKey'])] = $r; } catch (Throwable $e2) { $warn = 'The reviews could not be read, so reviewed pays show as still open.'; }
    $asg = []; $ak = fn($p, $w, $e) => $p . '|' . strtoupper(trim((string)$w)) . '|' . strtoupper(trim((string)$e));
    try { foreach ($get("SELECT CONVERT(varchar(10), PayPeriodEnd, 23) AS P, Workbook, EmpCode, FromCode, ToCode, AssignedBy, CONVERT(varchar(16), AssignedAt, 120) AS At FROM dbo.DriverPayLineAssign WHERE " . $rg('PayPeriodEnd')) as $r) $asg[$ak($r['P'], $r['Workbook'], $r['EmpCode'])][] = $r; } catch (Throwable $e2) { }   // script 07b not run: none
    $np = dp_code_links($pdo)['notpaid'];
    foreach ($pays as $r) {
        $sid = (int)$r['SettlementID']; $jid = (int)$r['JournalID']; $st = trim((string)$r['Status']); $gap = dp_line_gap($lines[$sid] ?? [], $np); if (!$sid) $gap = dp_line_gap([], $np);
        $name = trim((string)$r['DriverName']) !== '' ? trim((string)$r['DriverName']) : trim((string)$r['EmployeeName']);
        $x = ['p' => $r['P'], 'name' => $name, 'q' => $sid ? 's=' . $sid : 'j=' . $jid, 'wb' => (float)$r['WorkbookTotal'], 'pm' => (float)$r['JournalTotal'], 'why' => [], 'kind' => [], 'by' => [], 'at' => '', 'nr' => false];
        $x['d'] = round($x['pm'] - $x['wb'], 2) + 0.0;   // what Paymate paid over the workbook
        foreach ($sid ? ($asg[$ak($r['P'], $r['Workbook'], $r['EmpCode'])] ?? []) : [] as $a) { $x['why'][] = trim($a['FromCode']) . ' assigned to ' . trim($a['ToCode']); $x['kind']['Assigned'] = 1; $x['by'][trim((string)$a['AssignedBy'])] = 1; $x['at'] = max($x['at'], (string)$a['At']); }
        $rv = $rev[$sid ? 's' . $sid : 'j' . $jid] ?? null; $rvOk = $rv && abs((float)$rv['WorkbookTotal'] - $x['wb']) < 0.005 && abs((float)$rv['JournalTotal'] - $x['pm']) < 0.005; $note = $rv ? trim((string)($rv['Note'] ?? '')) : '';
        $need = dp_needs_reason($st, $gap); $what = dp_gap_text($st, $gap);
        if ($st === DP_VAC_INS) { $x['why'][] = DP_VAC_INS; $x['kind'][DP_VAC_INS] = 1; $x['by']['Automatic'] = 1; }
        elseif (!$need && $st === 'Total OK, lines differ' && $gap['n']) { $x['why'][] = 'Same money under other codes. ' . $what; $x['kind']['Same money, other codes'] = 1; $x['by']['Automatic'] = 1; }
        if ($rvOk && ($need || $note !== '')) {
            $x['why'][] = $note !== '' ? $note : 'No reason given'; $x['nr'] = $note === ''; $x['kind'][$note !== '' ? 'Reviewed' : 'No reason given'] = 1;
            unset($x['by']['Automatic']); $x['by'][trim((string)$rv['ReviewedBy'])] = 1; $x['at'] = max($x['at'], (string)$rv['At']);
        }
        if ($need && !$rvOk) {
            $x['what'] = $what . ($x['why'] ? '. ' . implode('. ', $x['why']) : '') . ($rv ? '. Reviewed by ' . trim((string)$rv['ReviewedBy']) . ($note !== '' ? ' (' . $note . ')' : '') . ', but a total has changed since' : '');
            $x['amt'] = abs($x['d']) >= 0.02 ? abs($x['d']) : abs(round($gap['net'], 2)); $open[] = $x;
        } elseif ($x['why']) { $x['what'] = $what; $done[] = $x; }
    }
    usort($open, fn($a, $b) => $b['amt'] <=> $a['amt'] ?: strcmp($b['p'], $a['p']));
    usort($done, fn($a, $b) => strcmp($b['p'], $a['p']) ?: strcasecmp($a['name'], $b['name']));
} catch (Throwable $e) { $err = 'The pay explanations could not be read: ' . safe_err($e); $open = $done = []; }

$self = BASE_URL . '/payroll/driver-pay/explanations.php'; $canPay = user_can_access_page('payroll-driver-pay');
$breadcrumb = '<a href="' . BASE_URL . '/payroll/">Payroll</a> / Pay Explanations';
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/payroll-shell.php';
payroll_shell_start('payroll-pay-explanations');
$yrs = array_values(array_unique(array_map(fn($d) => (int)substr($d, 0, 4), $allP))); $mn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
$diff = fn(float $d) => abs($d) < 0.02 ? 'None' : bp_money(abs($d)) . ($d > 0 ? ' more paid' : ' less paid');
$who = fn(array $x) => $canPay ? '<a class="bp-link" href="' . h(BASE_URL . '/payroll/driver-pay/detail.php?' . $x['q']) . '" title="Open the pay detail">' . h($x['name']) . '</a>' : h($x['name']);
$kinds = []; foreach ($done as $x) foreach ($x['kind'] as $k => $_) $kinds[$k] = ($kinds[$k] ?? 0) + 1; ksort($kinds);
$nr = count(array_filter($done, fn($x) => $x['nr']));
$range = $fp !== '' ? 'Pay period ending ' . bp_date($fp) : ($from !== '' ? 'Pay periods ending ' . bp_date($from) . ' to ' . bp_date($to) : '');
ob_start(); if ($allP): ?>
<form method="get" id="peForm" class="dbx-ctl">
    <select class="month-select" name="y" data-reset="1" title="Year"><option value="0">All years</option><?php foreach ($yrs as $y): ?><option value="<?= $y ?>"<?= $y === $fy ? ' selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select>
    <select class="month-select" name="m" data-reset="1" title="Month"><option value="">All months</option><?php foreach ($mn as $i => $nm): ?><option value="<?= $i + 1 ?>"<?= $fm === $i + 1 ? ' selected' : '' ?>><?= h($nm) ?></option><?php endforeach; ?></select>
    <select class="month-select" name="period" title="Pay period"><option value="">All periods in range</option><?php foreach ($periodsIn as $p): ?><option value="<?= h($p) ?>"<?= $p === $fp ? ' selected' : '' ?>><?= h(bp_date($p)) ?></option><?php endforeach; ?></select>
    <input type="text" id="peQ" placeholder="driver, reason" title="Search both lists" aria-label="Search">
    <button type="button" class="fs-xb" id="pePrint">Print</button><button type="button" class="fs-xb" id="peXls" title="Save both lists as a file that opens in Excel">Excel</button>
</form>
<?php endif; $ctl = ob_get_clean(); payroll_shell_head('Pay Explanations', $ctl); ?>
<style>
.dim { color: var(--ink-soft); } .pe-print { display: none; }
#peStats{display:grid !important; grid-template-columns:repeat(auto-fit,minmax(130px,1fr)); gap:6px !important; background:none !important; border:0 !important; margin:0 !important; padding:0 !important; height:auto !important; min-height:0 !important;}
#peStats .stat{display:block !important; box-sizing:border-box !important; background:#fff !important; border:1px solid var(--line,#e1e6ef) !important; border-top:3px solid #cfd7e4 !important; border-radius:8px !important; box-shadow:0 1px 3px rgba(20,40,70,.08) !important; padding:3px 8px 4px !important; min-width:0 !important; height:auto !important; min-height:0 !important; flex:none !important;}
#peStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important;} #peStats .stat .v{font-size:16px !important; font-family:inherit !important;} #peStats .stat .v.flag{color:#b23a2e;}
#peQ { font: inherit; font-size: 12px; width: 150px; height: 26px; box-sizing: border-box; padding: 2px 8px; border: 1px solid #c9d1de; border-radius: 6px; background: #fff; }
.fx-stack > .pe-card { display: flex; flex-direction: column; padding: 8px 10px; box-sizing: border-box; overflow: hidden !important; }
.fx-stack.fx-fit > .pe-open { flex: 0 1 auto !important; max-height: 45%; min-height: 110px; } .fx-stack.fx-fit > .pe-done { flex: 1 1 0 !important; }
.fx-stack.fx-fit { padding-bottom: 13px; box-sizing: border-box; }
.pe-h { display: flex; align-items: center; justify-content: space-between; gap: 8px; font: 700 13px/20px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: var(--navy, #0e1a2e); min-height: 26px; margin: 0 0 4px; flex: none; }
.pe-h small { font-weight: 400; color: #5b6b7f; font-size: 11px; margin-left: 6px; } .pe-h label { font-size: 11px; font-weight: 600; color: #5b6b7f; } .pe-h select { font: inherit; font-size: 12px; font-weight: 400; margin-left: 4px; }
.fs-xb { font: inherit; font-size: 11px; font-weight: 600; padding: 1px 8px; border: 1px solid var(--line, #e1e6ef); border-radius: 6px; background: var(--panel, #fff); color: var(--accent, #2b5d8a); cursor: pointer; } .fs-xb:hover { background: #eef4fc; }
.pe-sc { overflow: auto; flex: 1 1 auto; min-height: 0; }
.pe-t { width: 100%; } .pe-t th, .pe-t td { padding: 3px 8px; line-height: 1.3; font-size: 12px; white-space: nowrap; text-align: left; } .pe-t th { position: sticky; top: 0; z-index: 1; padding: 5px 8px; cursor: pointer; user-select: none; }
.pe-t th.s-asc::after { content: " \25B2"; font-size: 9px; } .pe-t th.s-desc::after { content: " \25BC"; font-size: 9px; }
.pe-t td.num, .pe-t th.num { text-align: right; font-family: var(--font-mono); } .pe-t td.why { white-space: normal; min-width: 220px; width: 45%; } .pe-t td.bad { color: var(--fail); font-weight: 600; } .pe-t tr[hidden] { display: none; }
.bp-link { color: var(--accent); font-weight: 600; text-decoration: none; }
@media print {
    @page { size: letter landscape; margin: 10mm; }
    .topbar, .dc-side, .dbx-head, .fs-xb, .pe-h label, .fx-load, #notesBtn, .notes-btn, footer { display: none !important; }
    .pe-print { display: block; font-size: 12px; margin: 0 0 6px; } .pe-print b { font-size: 16px; }
    html, body, .page, .dc-app, .dc-main, .fx-stack, .fx-stack > .pe-card, .pe-sc { display: block !important; height: auto !important; max-height: none !important; min-height: 0 !important; overflow: visible !important; margin: 0 !important; padding: 0 !important; border: 0 !important; box-shadow: none !important; background: #fff !important; width: auto !important; max-width: none !important; }
    .pe-t th { position: static; } .pe-t tr { break-inside: avoid; } .pe-t th, .pe-t td { font-size: 10px; padding: 2px 5px; } .pe-t th::after { content: "" !important; }     .pe-t .bp-link { color: inherit; font-size: inherit; } body > :not(.page):not(main) { display: none !important; } .pe-h { margin-top: 10px; }
}
</style>
<div class="pe-print"><b>Company driver pay: explanations</b><br><?= h($range) ?> &middot; printed <?= h(date('D, M j, Y')) ?></div>
<?php if ($err): ?><div class="fx-card"><p class="bad"><?= h($err) ?></p></div><?php elseif (!$allP): ?><div class="fx-card"><p class="dim">No company driver pay has been imported yet.</p></div><?php else: ?>
<div class="stat-bar" id="peStats"><?php foreach ([['Still open', count($open), count($open) > 0], ['Amount still open', bp_money(array_sum(array_column($open, 'amt'))), count($open) > 0], ['Explained', count($done)], ['Explained difference', bp_money(array_sum(array_map(fn($x) => abs($x['d']), $done)))], ['No reason given', $nr, $nr > 0]] as $x): ?><div class="stat"><span class="k"><?= h($x[0]) ?></span><span class="v<?= !empty($x[2]) ? ' flag' : '' ?>"><?= h((string)$x[1]) ?></span></div><?php endforeach; ?></div>
<?php if ($warn): ?><p class="bad" style="margin:0"><?= h($warn) ?></p><?php endif; ?>
<div class="fx-card pe-card pe-open"><div class="pe-h"><span>Still open <small><span id="peNo"><?= count($open) ?></span> with no reason yet<?= $canPay && $open ? ' · open the pay to add one' : '' ?></small></span></div>
<?php if (!$open): ?><p class="dim" style="margin:2px 0">Nothing open: every pay in this range agrees or has a reason.</p><?php else: ?>
<div class="pe-sc"><table class="report-table pe-t" id="peO"><thead><tr><th>Pay period ending</th><th>Driver</th><th class="num">Workbook</th><th class="num">Paymate</th><th class="num" title="Paymate against the workbook">Difference</th><th>What does not match</th></tr></thead><tbody>
<?php foreach ($open as $x): ?><tr><td data-v="<?= h($x['p']) ?>"><?= h(bp_date($x['p'])) ?></td><td><?= $who($x) ?></td><td class="num"><?= h(bp_money($x['wb'])) ?></td><td class="num"><?= h(bp_money($x['pm'])) ?></td><td class="num<?= abs($x['d']) >= 0.02 ? ' bad' : '' ?>" data-v="<?= $x['d'] ?>"><?= h($diff($x['d'])) ?></td><td class="why"><?= h($x['what']) ?></td></tr>
<?php endforeach; ?></tbody></table></div><?php endif; ?></div>
<div class="fx-card pe-card pe-done"><div class="pe-h"><span>Explained <small><span id="peNd"><?= count($done) ?></span> with a reason</small></span><?php if (count($kinds) > 1): ?><label>Show<select id="peK" class="month-select"><option value="">All reasons</option><?php foreach ($kinds as $k => $c): ?><option value="<?= h($k) ?>"><?= h($k . ' (' . $c . ')') ?></option><?php endforeach; ?></select></label><?php endif; ?></div>
<?php if (!$done): ?><p class="dim" style="margin:2px 0">No explained pays in this range.</p><?php else: ?>
<div class="pe-sc"><table class="report-table pe-t" id="peD"><thead><tr><th>Pay period ending</th><th>Driver</th><th class="num">Workbook</th><th class="num">Paymate</th><th class="num" title="Paymate against the workbook">Difference</th><th>Explanation</th><th>By</th><th>Date</th></tr></thead><tbody>
<?php foreach ($done as $x): ?><tr data-k="<?= h('|' . implode('|', array_keys($x['kind'])) . '|') ?>"><td data-v="<?= h($x['p']) ?>"><?= h(bp_date($x['p'])) ?></td><td><?= $who($x) ?></td><td class="num"><?= h(bp_money($x['wb'])) ?></td><td class="num"><?= h(bp_money($x['pm'])) ?></td><td class="num" data-v="<?= $x['d'] ?>"><?= h($diff($x['d'])) ?></td><td class="why<?= $x['nr'] ? ' bad' : '' ?>"><?= h(implode('. ', $x['why'])) ?></td><td><?= h(implode(', ', array_keys($x['by']))) ?></td><td data-v="<?= h($x['at']) ?>"><?= $x['at'] !== '' ? h(bp_date(substr($x['at'], 0, 10))) : '' ?></td></tr>
<?php endforeach; ?></tbody></table></div><?php endif; ?></div>
<script>
(function () {
  "use strict";
  var g = function (i) { return document.getElementById(i); }, F = g("peForm"), Q = g("peQ"), K = g("peK"), A = function (l) { return Array.prototype.slice.call(l); };
  A(F.querySelectorAll("select")).forEach(function (s) { s.addEventListener("change", function () { if (s.getAttribute("data-reset")) F.elements["period"].value = ""; F.submit(); }); });
  F.addEventListener("submit", function (e) { if (document.activeElement === Q) e.preventDefault(); });
  function rows(id) { return g(id) ? A(g(id).tBodies[0].rows) : []; }
  function filter() {
    var q = Q.value.trim().toLowerCase(), k = K ? K.value : "";
    [["peO", "peNo"], ["peD", "peNd"]].forEach(function (x) { var n = 0; rows(x[0]).forEach(function (r) { r.hidden = (q !== "" && r.textContent.toLowerCase().indexOf(q) < 0) || (x[0] === "peD" && k !== "" && r.getAttribute("data-k").indexOf("|" + k + "|") < 0); if (!r.hidden) n++; }); g(x[1]).textContent = n; });
  }
  Q.addEventListener("input", filter); if (K) K.addEventListener("change", filter);
  g("pePrint").addEventListener("click", function () { window.print(); });
  g("peXls").addEventListener("click", function () {   // both lists as filtered; money as plain numbers
    function c(v) { v = String(v); if (/^[=+\-@\t]/.test(v) && !/^-?\d+(\.\d+)?$/.test(v)) v = "'" + v; return '"' + v.replace(/"/g, '""') + '"'; }
    var out = [["List", "Pay period ending", "Driver", "Workbook", "Paymate", "Paymate less workbook", "Explanation", "By", "Date"].map(c).join(",")], num = function (t) { return t.textContent.replace(/[$,]/g, ""); };
    [["peO", "Still open"], ["peD", "Explained"]].forEach(function (x) { rows(x[0]).forEach(function (r) { if (r.hidden) return; var d = r.cells; out.push([x[1], d[0].getAttribute("data-v"), d[1].textContent, num(d[2]), num(d[3]), d[4].getAttribute("data-v"), d[5].textContent, d[6] ? d[6].textContent : "", d[7] ? d[7].getAttribute("data-v").slice(0, 10) : ""].map(c).join(",")); }); });
    var a = document.createElement("a"); a.href = URL.createObjectURL(new Blob(["\ufeff" + out.join("\r\n")], { type: "text/csv;charset=utf-8" })); a.download = "pay-explanations_<?= h($from) ?>_<?= h($to) ?>.csv"; document.body.appendChild(a); a.click(); document.body.removeChild(a);
  });
})();
</script>
<?php bp_sort_js(['peO', 'peD']); endif; ?>
<?php payroll_shell_end(); ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
