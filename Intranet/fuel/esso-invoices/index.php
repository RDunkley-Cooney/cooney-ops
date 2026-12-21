<?php
$pageTitle = 'Esso Invoices';
/**
 * Fuel Reporting > Esso Invoices: each Esso invoice (Invoice.xlsx, about weekly, Task 31) against the fuel loaded for the same period, and the invoice log's problems.
 * Reads dbo.vFuelSupplierInvoiceCheck (Supplier = 'Esso') and dbo.vFuelSupplierInvoiceLogCheck (Issue <> 'OK') through report_ro. Read only.
 * Opened from the Data Health work list (FUEL_ESSO_INVOICE, FUEL_ESSO_UNPAID, FUEL_ESSO_PAYABLES).
 */
require __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/ui.php';
require_page_access('fuel-yard-tanks');
$pdo = get_pdo();
$breadcrumb = '<a href="' . BASE_URL . '/fuel/">Fuel Reporting</a> / Esso Invoices';
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/fuel-shell.php';
fuel_shell_start('fuel-yard-tanks');
fuel_shell_loading();
$inv = []; $log = []; $invErr = ''; $logErr = '';
$d0 = function ($v) { return $v === null || $v === '' ? '' : number_format((float)$v, 2); };
try {
    $inv = $pdo->query("SELECT InvoiceNo, CONVERT(varchar(10), PeriodStart, 120) AS PeriodStart, CONVERT(varchar(10), PeriodEnd, 120) AS PeriodEnd, Status, InvoiceAmount, FuelSubTotal, LoadedSubTotal, Diff, CheckStatus, OverlappingInvoices, GroupBilled, GroupLoaded, GroupDiff
        FROM dbo.vFuelSupplierInvoiceCheck WHERE Supplier = 'Esso' ORDER BY PeriodStart DESC, InvoiceNo DESC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $invErr = 'The Esso invoice check could not be read: ' . safe_err($e); }
try {
    $log = $pdo->query("SELECT Issue, InvoiceNo, InvoiceAmount, LogInvoiceNo, LogAmount, LogSheet, LogRow, Message FROM dbo.vFuelSupplierInvoiceLogCheck WHERE ISNULL(Issue, '') <> 'OK' ORDER BY Issue, InvoiceNo")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $logErr = 'The invoice log check could not be read: ' . safe_err($e); }
$isOk = function ($r) { return strncmp(trim((string)($r['CheckStatus'] ?? '')), 'Match', 5) === 0; };
$nWarn = 0; foreach ($inv as $r) if (!$isOk($r)) $nWarn++;
$last = $inv ? $inv[0] : null;
fuel_shell_loaded();
fuel_shell_head('Esso Invoices');
$bar = [['Invoices', number_format(count($inv)), '', ''], ['Match', number_format(count($inv) - $nWarn), '', 'ok'], ['Warnings', number_format($nWarn), $nWarn > 0 ? 'flag' : '', 'warn'],
        ['Log problems', number_format(count($log)), count($log) > 0 ? 'flag' : '', ''], ['Latest period', $last ? date('M j', strtotime($last['PeriodStart'])) . ' - ' . date('M j', strtotime($last['PeriodEnd'])) : '-', '', '']];
echo '<div class="stat-bar" id="esStats" style="--n:' . count($bar) . '">';
foreach ($bar as $x) echo '<div class="stat"' . ($x[3] !== '' ? ' data-f="' . $x[3] . '" style="cursor:pointer" title="Click to show only these (click again to show all)"' : '') . '><span class="k">' . h($x[0]) . '</span><span class="v' . ($x[2] !== '' ? ' ' . $x[2] : '') . '">' . h((string)$x[1]) . '</span></div>';
echo '</div>';
fuel_shell_fit_now();
?>
<style>
  #esStats{margin:0 !important; grid-template-columns:repeat(var(--n),minmax(0,1fr)) !important; gap:6px !important;} #esStats .stat{padding:3px 8px 4px !important; height:auto !important; min-height:0 !important; overflow:visible !important;} #esStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; overflow:hidden; text-overflow:ellipsis;} #esStats .stat .v{white-space:nowrap;}
  #esStats .stat.on{outline:2px solid #2e6db4; outline-offset:-2px;}
  @media (max-width:1500px){ #esStats{grid-template-columns:repeat(auto-fit,minmax(110px,1fr)) !important;} #esStats .stat .v{font-size:20px !important;} }
  .yc-flow{display:grid; grid-template-columns:minmax(0,1fr); grid-template-rows:minmax(0,3fr) minmax(0,2fr); gap:6px; flex:1 1 auto; min-height:0; overflow:hidden;}
  .yc-sec{background:var(--panel,#fff); border:1px solid var(--line,#e1e6ef); border-radius:10px; padding:6px 12px 8px; box-sizing:border-box; display:flex; flex-direction:column; margin:0 !important; min-height:0; overflow:hidden;}
  .yc-bar{display:flex; align-items:center; gap:8px; font:700 13px/20px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; color:var(--navy,#0e1a2e); margin:0 0 4px; min-height:26px; flex:none; user-select:none;}
  .fs-xb{margin-left:auto; font:inherit; font-size:11px; font-weight:600; padding:1px 8px; border:1px solid var(--line,#e1e6ef); border-radius:6px; background:var(--panel,#fff); color:var(--accent,#2b5d8a); cursor:pointer;} .fs-xb:hover{background:#eef4fc;}
  .es-body{flex:1 1 0; min-height:0; overflow:auto;} .es-note{background:#fdf0d3; color:#8a5a00; border:1px solid #e8cf8f; border-radius:6px; padding:6px 10px; font-size:12.5px; margin:0 0 6px;} .es-empty{color:#5b6472; padding:12px 4px;}
  .es-t{border-collapse:collapse; width:100%; font-size:12.5px;} .es-t td,.es-t th{padding:4px 8px; text-align:left; border-bottom:1px solid #eceff4; white-space:nowrap;}
  .es-t th{position:sticky; top:0; background:#f7f5ee; font-size:10.5px; text-transform:uppercase; letter-spacing:.04em; color:#5b6472; cursor:pointer; user-select:none; z-index:1;} .es-t th.asc::after{content:' \25B2'; font-size:8px;} .es-t th.desc::after{content:' \25BC'; font-size:8px;}
  .es-t .n{text-align:right; font-variant-numeric:tabular-nums;} .es-t .bad{color:#b23a2e; font-weight:700;} .es-t .ok{color:#2c6e46;} .es-t td.msg{white-space:normal; min-width:260px;}
  .yc-flow.yc-focus{grid-template-rows:minmax(0,1fr);} .yc-flow.yc-focus > .yc-sec:not(.yc-xl){display:none !important;}
</style>
<div class="yc-flow" id="esFlow">
<div class="yc-sec" id="esSecI"><div class="yc-bar" title="Billed on the invoice against the Esso fuel loaded for the same period. Where invoice periods overlap, the group columns compare the combined billed and loaded amounts.">Esso invoices</div><div class="es-body">
<?php if ($invErr !== ''): ?><div class="es-note"><?= h($invErr) ?></div>
<?php elseif (!$inv): ?><div class="es-empty">No Esso invoices loaded yet.</div>
<?php else: ?>
<table class="es-t" id="esInv"><thead><tr><th>Invoice</th><th>Period start</th><th>Period end</th><th>Status</th><th class="n">Invoice $</th><th class="n">Fuel sub-total</th><th class="n">Loaded sub-total</th><th class="n">Diff</th><th>Check</th><th class="n">Group billed</th><th class="n">Group loaded</th><th class="n">Group diff</th></tr></thead><tbody>
<?php foreach ($inv as $r): $ok = $isOk($r); $grp = (int)($r['OverlappingInvoices'] ?? 0) > 0; ?>
<tr data-f="<?= $ok ? 'ok' : 'warn' ?>"><td><?= h(trim((string)$r['InvoiceNo'])) ?></td><td data-v="<?= h($r['PeriodStart']) ?>"><?= h($r['PeriodStart'] ? date('M j, Y', strtotime($r['PeriodStart'])) : '') ?></td><td data-v="<?= h($r['PeriodEnd']) ?>"><?= h($r['PeriodEnd'] ? date('M j, Y', strtotime($r['PeriodEnd'])) : '') ?></td><td><?= h(trim((string)$r['Status'])) ?></td>
<td class="n"><?= h($d0($r['InvoiceAmount'])) ?></td><td class="n"><?= h($d0($r['FuelSubTotal'])) ?></td><td class="n"><?= h($d0($r['LoadedSubTotal'])) ?></td><td class="n<?= $ok ? '' : ' bad' ?>"><?= h($d0($r['Diff'])) ?></td><td class="<?= $ok ? 'ok' : 'bad' ?>"><?= $ok ? '&#10003; ' : '&#9888; ' ?><?= h(trim((string)$r['CheckStatus'])) ?></td>
<td class="n"><?= $grp ? h($d0($r['GroupBilled'])) : '' ?></td><td class="n"><?= $grp ? h($d0($r['GroupLoaded'])) : '' ?></td><td class="n<?= $grp && !$ok ? ' bad' : '' ?>"><?= $grp ? h($d0($r['GroupDiff'])) : '' ?></td></tr>
<?php endforeach; ?></tbody></table>
<?php endif; ?></div></div>
<div class="yc-sec" id="esSecL"><div class="yc-bar" title="Invoices in the invoice log that do not agree with the invoice file (only the ones with a problem are listed).">Invoice log problems</div><div class="es-body">
<?php if ($logErr !== ''): ?><div class="es-note"><?= h($logErr) ?></div>
<?php elseif (!$log): ?><div class="es-empty">No problems found in the invoice log.</div>
<?php else: ?>
<table class="es-t" id="esLog"><thead><tr><th>Issue</th><th>Invoice</th><th class="n">Invoice $</th><th>Log invoice</th><th class="n">Log $</th><th>Log sheet</th><th class="n">Log row</th><th>Message</th></tr></thead><tbody>
<?php foreach ($log as $r): ?>
<tr><td class="bad"><?= h(trim((string)$r['Issue'])) ?></td><td><?= h(trim((string)$r['InvoiceNo'])) ?></td><td class="n"><?= h($d0($r['InvoiceAmount'])) ?></td><td><?= h(trim((string)$r['LogInvoiceNo'])) ?></td><td class="n"><?= h($d0($r['LogAmount'])) ?></td><td><?= h(trim((string)$r['LogSheet'])) ?></td><td class="n"><?= h((string)$r['LogRow']) ?></td><td class="msg"><?= h(trim((string)$r['Message'])) ?></td></tr>
<?php endforeach; ?></tbody></table>
<?php endif; ?></div></div>
</div>
<?php fuel_shell_end(); ?>
<script>
(function () {
  var flow = document.getElementById('esFlow'); if (!flow) return;
  var secs = Array.prototype.slice.call(flow.querySelectorAll('.yc-sec'));
  secs.forEach(function (sec) { var bar = sec.querySelector('.yc-bar'), bt = document.createElement('button'); bt.type = 'button'; bt.className = 'fs-xb'; bt.textContent = 'Expand';
    bt.addEventListener('click', function () { var on = !sec.classList.contains('yc-xl'); secs.forEach(function (o) { o.classList.remove('yc-xl'); o.querySelector('.fs-xb').textContent = 'Expand'; });
      if (on) { sec.classList.add('yc-xl'); bt.textContent = 'Collapse'; } flow.classList.toggle('yc-focus', on); }); bar.appendChild(bt); });
  // stat pills filter the invoice table
  var cur = '';
  Array.prototype.forEach.call(document.querySelectorAll('#esStats .stat[data-f]'), function (p) {
    p.addEventListener('click', function () { var f = p.getAttribute('data-f'); cur = cur === f ? '' : f;
      Array.prototype.forEach.call(document.querySelectorAll('#esStats .stat'), function (q) { q.classList.toggle('on', cur !== '' && q.getAttribute('data-f') === cur); });
      Array.prototype.forEach.call(document.querySelectorAll('#esInv tbody tr'), function (tr) { tr.style.display = cur === '' || tr.getAttribute('data-f') === cur ? '' : 'none'; }); });
  });
  // click a heading to sort
  ['esInv', 'esLog'].forEach(function (id) { var t = document.getElementById(id); if (!t) return;
    Array.prototype.forEach.call(t.querySelectorAll('thead th'), function (th, ci) {
      th.addEventListener('click', function () { var asc = !th.classList.contains('asc'); Array.prototype.forEach.call(t.querySelectorAll('th'), function (x) { x.classList.remove('asc', 'desc'); }); th.classList.add(asc ? 'asc' : 'desc');
        var rows = Array.prototype.slice.call(t.tBodies[0].rows), num = th.classList.contains('n');
        function key(tr) { var c = tr.cells[ci], v = c.getAttribute('data-v'); if (v === null) v = c.textContent.trim(); if (num) { var f = parseFloat(v.replace(/[^0-9.\-]/g, '')); return isNaN(f) ? -Infinity : f; } return v.toLowerCase(); }
        rows.sort(function (a, b) { var x = key(a), y = key(b); return (x < y ? -1 : x > y ? 1 : 0) * (asc ? 1 : -1); }); rows.forEach(function (r) { t.tBodies[0].appendChild(r); }); });
    }); });
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
