<?php
// Payroll > Broker Pay > Pay repeats to review: pay sheets that repeat payment lines or fuel purchases of the same unit's sheets up to 6 pay periods before or after
// (a sheet not cleared after a driver quit, a copied sheet, a purchase carried forward ...), compared side by side, with a way to delete the duplicate sheet. A second tab lists orders paid more than once.
// Reads with report_ro: BrokerPaySettlement, BrokerPayLine, BrokerPayFuel (the scan is bp_repeat_scan() in lib.php), vBrokerPayLineCheck. Deleting goes through repeat-delete.php, which runs
// dbo.usp_DeleteBrokerPaySettlement with its own login (BROKERPAY_DB_USER / BROKERPAY_DB_PASS in config.php, EXECUTE on that procedure only; sql/104).
$pageTitle = 'Pay Repeats to Review';
ini_set('max_execution_time', 120);
require __DIR__ . '/../../includes/functions.php';
require_page_access('payroll-broker-repeats');
require __DIR__ . '/lib.php';
$pdo = get_pdo();

$tabs = ['sheets' => 'Repeated pay sheets', 'orders' => 'Orders paid more than once'];
$tab = array_key_exists($_GET['tab'] ?? '', $tabs) ? $_GET['tab'] : 'sheets';
$cmp = (int)($_GET['settlement'] ?? 0);
$canDelete = defined('BROKERPAY_DB_USER') && defined('BROKERPAY_DB_PASS');
$stF = trim((string)($_GET['status'] ?? '')); $unitF = trim((string)($_GET['unit'] ?? ''));
$STAT = ['Identical', 'Mostly repeated', 'Some lines repeated', 'Odd period'];
$err = ''; $list = []; $orders = []; $A = $B = null; $linesA = $linesB = $fuelA = $fuelB = $itemsA = $itemsB = [];
$gone = (int)($_GET['deleted'] ?? 0);
$win = max(1, min(12, (int)($_GET['periods'] ?? 6)));   // pay periods looked at before and after each sheet
$skipNo = !empty($_GET['skipno']);   // leave out lines that have no order number
$stat = null; $showF = in_array($_GET['show'] ?? '', ['done', 'all'], true) ? $_GET['show'] : 'open';   // open = not yet marked correct
$conf = []; $confReady = false;   // marked correct: 'PP|Unit' => [Note, ConfirmedBy, ConfirmedAt]; the table comes from sql/105

function rp_yes($v): string { return ($v === null || $v === '') ? '' : (((int)$v) ? 'Yes' : 'No'); }
function rp_pill(?string $s): string {
    $s = (string)$s; $cls = $s === 'Identical' ? 'pill-failed' : ($s === 'Mostly repeated' ? 'pill-failed' : ($s === 'Some lines repeated' ? 'pill-nodata' : 'pill-unknown'));
    return '<span class="pill ' . $cls . '"><span class="pill-dot" aria-hidden="true"></span>' . h($s === '' ? '-' : $s) . '</span>';
}
try {
    try {
        foreach ($pdo->query("SELECT CONVERT(varchar(10), PayPeriodEnd, 23) AS PP, LTRIM(RTRIM(Unit)) AS Unit, Note, ConfirmedBy, CONVERT(varchar(16), ConfirmedAt, 120) AS At FROM dbo.BrokerPayRepeatConfirm")->fetchAll() as $c) $conf[$c['PP'] . '|' . $c['Unit']] = $c;
        $confReady = true;
    } catch (Throwable $e) { $confReady = false; }
    if ($cmp > 0) {
        $st = $pdo->prepare("SELECT LTRIM(RTRIM(Unit)) AS Unit FROM dbo.BrokerPaySettlement WHERE SettlementID = :i"); $st->execute([':i' => $cmp]); $uu = $st->fetch();
        $scan = $uu ? bp_repeat_scan($pdo, $uu['Unit'], $win, $skipNo) : [];
        $B = $scan[$cmp] ?? null;
        if (!$B) { $err = 'That pay sheet does not repeat anything within ' . $win . ' pay periods (it may already have been removed).'; }
        else {
            $withId = (int)($_GET['with'] ?? 0); $okWith = false; foreach ($B['Matches'] as $mx) if ($mx[0] === $withId) $okWith = true;
            if ($okWith) $B['PrevSettlementID'] = $withId;
            $st = $pdo->prepare("SELECT SettlementID, LTRIM(RTRIM(Unit)) AS Unit, CONVERT(varchar(10), PayPeriodEnd, 23) AS PP, CompanyName, DriverName, TotalEarnings, Deductions, NetPay, PaymentLines, SourceFile FROM dbo.BrokerPaySettlement WHERE SettlementID = :i");
            $st->execute([':i' => (int)$B['PrevSettlementID']]); $A = $st->fetch() ?: null;
            $ids = [(int)$B['SettlementID']] + ($A ? [1 => (int)$A['SettlementID']] : []);
            $ls = $pdo->prepare("SELECT LineNumber, LTRIM(RTRIM(OrderNumber)) AS OrderNumber, CONVERT(varchar(10), OrderDateTime, 23) AS D, ShipperCity, ConsigneeCity, Gross, Total, Note FROM dbo.BrokerPayLine WHERE SettlementID = :i ORDER BY LineNumber");
            $fs = $pdo->prepare("SELECT FuelType, CONVERT(varchar(10), PurchaseDate, 23) AS D, Location, Litres, Vendor, Total FROM dbo.BrokerPayFuel WHERE SettlementID = :i ORDER BY PurchaseDate, FuelID");
            $is = $pdo->prepare("SELECT LTRIM(RTRIM(ISNULL(ItemType, ''))) AS T, LTRIM(RTRIM(ISNULL(Item, ''))) AS Item, LTRIM(RTRIM(ISNULL(Category, ''))) AS Cat, Total FROM dbo.BrokerPayItem WHERE SettlementID = :i ORDER BY ItemType DESC, Category, Item");
            $is->execute([':i' => $ids[0]]); $itemsB = $is->fetchAll(); if ($A) { $is->execute([':i' => (int)$A['SettlementID']]); $itemsA = $is->fetchAll(); }
            $ls->execute([':i' => $ids[0]]); $linesB = $ls->fetchAll(); $fs->execute([':i' => $ids[0]]); $fuelB = $fs->fetchAll();
            if ($A) { $ls->execute([':i' => $ids[1]]); $linesA = $ls->fetchAll(); $fs->execute([':i' => $ids[1]]); $fuelA = $fs->fetchAll(); }
        }
    } elseif ($tab === 'sheets') {
        $list = array_values(bp_repeat_scan($pdo, $unitF, $win, $skipNo, $stat));
        if ($stF !== '' && in_array($stF, $STAT, true)) $list = array_values(array_filter($list, fn($r) => $r['RStatus'] === $stF));
        $ord = ['Identical' => 1, 'Mostly repeated' => 2, 'Some lines repeated' => 3];
        usort($list, fn($x, $y) => [$ord[$x['RStatus']], $y['PP'], $x['Unit']] <=> [$ord[$y['RStatus']], $x['PP'], $y['Unit']]);
        $list = array_slice($list, 0, 1000);
        $nDone = 0; foreach ($list as $r) if (isset($conf[$r['PP'] . '|' . $r['Unit']])) $nDone++;
        if ($showF !== 'all') $list = array_values(array_filter($list, fn($r) => (isset($conf[$r['PP'] . '|' . $r['Unit']])) === ($showF === 'done')));
    } else {
        $p = []; $w = "[Times Paid] > 1 AND LTRIM(RTRIM(CAST([Order Number] AS varchar(30)))) NOT IN ('', '-', '0')";
        if ($unitF !== '') { $w .= " AND LTRIM(RTRIM(Unit)) = :u"; $p[':u'] = $unitF; }
        $st = $pdo->prepare("SELECT TOP (1000) LineID, SettlementID, CONVERT(varchar(10), [Pay Period End], 23) AS PP, LTRIM(RTRIM(Unit)) AS Unit, [Company] AS Company, [Driver] AS Driver, LTRIM(RTRIM(CAST([Order Number] AS varchar(30)))) AS OrderNumber,
                                    CONVERT(varchar(10), [Order Date], 23) AS D, Total, [Times Paid] AS TimesPaid, [Also Paid In] AS AlsoPaid, [Check Status] AS CheckStatus
                             FROM dbo.vBrokerPayLineCheck WHERE $w ORDER BY [Order Number], [Pay Period End]");
        $st->execute($p); $orders = $st->fetchAll();
    }
} catch (Throwable $e) { $err = 'The pay repeats could not be read: ' . safe_err($e) . ' '; }

$breadcrumb = '<a href="' . BASE_URL . '/payroll/">Payroll</a> / <a href="' . BASE_URL . '/payroll/brokers/">Broker Pay</a> / ' . ($cmp > 0 ? '<a href="' . BASE_URL . '/payroll/brokers/repeats.php">Pay Repeats to Review</a> / Compare' : 'Pay Repeats to Review');
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/payroll-shell.php';
payroll_shell_start('payroll-broker-repeats');
payroll_shell_head('Pay Repeats to Review');
echo '<div class="fx-card">';
$self = BASE_URL . '/payroll/brokers/repeats.php';
$keyL = function (array $l) use ($skipNo) {   // the same lines the scan compares (bp_repeat_scan)
    $no = in_array($l['OrderNumber'], ['', '-', '0'], true); $tot = number_format((float)$l['Total'], 2, '.', '');
    if ($no && ($skipNo || ((float)$tot == 0.0 && trim((string)$l['Note']) === ''))) return 'skip|' . $l['LineNumber'] . '|' . mt_rand();
    return $no ? 'x|' . $tot . '|' . trim((string)$l['Note']) : $l['OrderNumber'] . '|' . $tot;
};
$keyI = fn(array $i) => $i['T'] . '|' . $i['Item'] . '|' . $i['Cat'] . '|' . number_format((float)$i['Total'], 2, '.', '');
$keyF = fn(array $f) => $f['FuelType'] . '|' . $f['D'] . '|' . $f['Location'] . '|' . number_format((float)$f['Litres'], 2, '.', '');
?>
<style>
.page { max-width: none; } .dim { color: var(--ink-soft); }
.rp-tabs { display: flex; gap: 4px; margin: 0 0 8px; border-bottom: 1px solid var(--line); }
.rp-tabs a { font-size: 14px; font-weight: 600; padding: 5px 14px; border: 1px solid transparent; border-bottom: none; color: var(--ink-soft); text-decoration: none; }
.rp-tabs a.on { background: var(--panel); border-color: var(--line); color: var(--ink); margin-bottom: -1px; }
.rp-bar { display: flex; flex-wrap: wrap; gap: 8px 14px; align-items: flex-end; margin: 0 0 8px; }
.rp-bar label { display: flex; flex-direction: column; gap: 2px; font-size: 11px; color: var(--ink-soft); }
.rp-bar select, .rp-bar input { font: inherit; font-size: 13px; padding: 4px 8px; height: 30px; box-sizing: border-box; }
.rp-table th, .rp-table td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; } .rp-table th { padding: 5px 8px; }
.rp-table td.num, .rp-table th.num { text-align: right; font-family: var(--font-mono); }
.rp-table tbody tr.rp-go { cursor: pointer; } .rp-table tbody tr.rp-go:hover td { background: rgba(42,111,176,.07); }
.rp-link { color: var(--accent); font-weight: 600; text-decoration: none; }
.rp-two { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; align-items: start; } @media (max-width: 1100px) { .rp-two { grid-template-columns: 1fr; } }
.rp-h { font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--ink-soft); margin: 12px 0 4px; }
.rp-box { background: var(--panel); border: 1px solid var(--line); padding: 8px 12px; margin: 0 0 8px; font-size: 13px; } .rp-box b { display: inline-block; min-width: 110px; font-weight: 600; color: var(--ink-soft); }
.rp-box.new { border-left: 4px solid var(--fail); } .rp-box.old { border-left: 4px solid #3b78c8; }
tr.rp-rep td { background: rgba(214,160,40,.18); }
.rp-del { margin-top: 6px; font: inherit; font-size: 13px; padding: 4px 12px; cursor: pointer; color: var(--fail); border: 1px solid var(--fail); background: transparent; }
dialog#rpDlg { max-width: 760px; width: 92vw; border: 1px solid var(--ink); padding: 14px 18px; } dialog#rpDlg::backdrop { background: rgba(0,0,0,.35); }
dialog#rpDlg textarea { width: 100%; box-sizing: border-box; font: inherit; font-size: 13px; padding: 6px; }
.rp-msg { padding: 8px 12px; margin: 0 0 8px; background: var(--success-soft); color: var(--success); font-weight: 600; }
</style>
<div class="pp-full"></div>
<?php if ($gone): ?><div class="rp-msg">Pay sheet <?= (int)$gone ?> was deleted.</div><?php endif; ?>
<?php if ($err !== ''): ?><p class="empty"><?= h($err) ?></p><?php endif; ?>

<?php if ($cmp > 0 && $B): ?>
<p><a class="rp-link" href="<?= h($self) ?>">&lsaquo; Back to the repeats list</a></p>
<p class="dim" style="margin:0 0 8px">Unit <b><?= h($B['Unit']) ?></b> &middot; <?= rp_pill($B['RStatus']) ?> &middot; <?= (int)$B['LinesRep'] ?> of <?= (int)$B['Lines'] ?> payment lines, <?= (int)$B['FuelRep'] ?> of <?= (int)$B['Fuel'] ?> fuel purchases and <?= (int)$B['ChargesRep'] ?> of <?= (int)$B['Charges'] ?> earning and deduction items repeat other sheets of this unit within <?= (int)$win ?> pay periods before or after it.
    Highlighted rows are the same on both sheets. Delete the sheet that should not be there.</p>
<?php if (count($B['Matches']) > 0): ?><p class="dim" style="margin:0 0 8px">Compare with: <?php foreach ($B['Matches'] as $mx): $on = $mx[0] === (int)$B['PrevSettlementID']; ?><a class="rp-link" style="margin-right:12px;<?= $on ? 'text-decoration:underline' : 'font-weight:400' ?>" href="<?= h($self . '?settlement=' . (int)$B['SettlementID'] . '&with=' . $mx[0] . '&periods=' . (int)$win . ($skipNo ? '&skipno=1' : '')) ?>"><?= h(bp_date($mx[1])) ?> (<?= (int)$mx[2] ?> line<?= $mx[2] === 1 ? '' : 's' ?>, <?= (int)$mx[3] ?> fuel)</a><?php endforeach; ?></p><?php endif; ?>
<?php $cfB = $conf[$B['PP'] . '|' . $B['Unit']] ?? null; $cfA = $A ? ($conf[$A['PP'] . '|' . $A['Unit']] ?? null) : null; ?>
<div class="rp-box" id="rpAct" style="display:flex;flex-wrap:wrap;gap:8px 12px;align-items:center">
<strong>Decide for each sheet</strong> <span class="dim" style="font-size:13px">Tick <b>Correct</b> or <b>Delete</b> on either sheet below. Correct also marks that sheet's lines paid more than once as correct.</span>
<input type="text" id="rpNote" maxlength="200" placeholder="Reason (required, kept in the log), e.g. same fixed deduction every pay" style="flex:1;min-width:260px;font:inherit;font-size:13px;padding:4px 8px">
<button type="button" id="rpConfirm" disabled>Confirm changes</button>
<?php if ($cfB): ?><button type="button" id="rpUndoB" title="Put this pay sheet back on the list to review">Undo correct on this sheet</button><?php endif; ?>
<span class="dim" id="rpOkMsg" style="font-size:13px;flex-basis:100%"></span></div>
<script>
document.addEventListener("DOMContentLoaded", function () {   // the tick boxes are in the sheets below this bar
  "use strict";
  var win = "&periods=<?= (int)$win ?><?= $skipNo ? '&skipno=1' : '' ?>", note = document.getElementById("rpNote"), btn = document.getElementById("rpConfirm"), msg = document.getElementById("rpOkMsg"), undo = document.getElementById("rpUndoB");
  var boxes = Array.prototype.slice.call(document.querySelectorAll("input.rpA")), thisId = "<?= (int)$B['SettlementID'] ?>";
  function post(url, body, done) {
    fetch(url, { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: body + win })
      .then(function (r) { return r.json(); }).then(done).catch(function () { done({ success: false, error: "Could not reach the server" }); });
  }
  function picks() { var o = []; boxes.forEach(function (b) { if (b.checked) o.push({ id: b.getAttribute("data-id"), act: b.getAttribute("data-act"), label: b.getAttribute("data-label") }); }); return o; }
  function sync() { var p = picks(); btn.disabled = !p.length || note.value.trim().length < 5;
    msg.textContent = p.length ? p.map(function (x) { return (x.act === "delete" ? "Delete " : "Mark correct: ") + x.label; }).join("   \u2022   ") : ""; }
  boxes.forEach(function (b) { b.addEventListener("change", function () {
    if (b.checked) boxes.forEach(function (o) { if (o !== b && ((o.getAttribute("data-id") === b.getAttribute("data-id")) || (b.getAttribute("data-act") === "delete" && o.getAttribute("data-act") === "delete"))) o.checked = false; });
    sync(); }); });
  note.addEventListener("input", sync);
  btn.addEventListener("click", function () {
    var p = picks(), why = note.value.trim(), q = p.map(function (x) { return (x.act === "delete" ? "DELETE (can be restored): " : "Mark correct: ") + x.label; }).join("\n");
    if (!window.confirm("Confirm these changes?\n\n" + q + "\n\nReason: " + why)) return;
    btn.disabled = true;
    var jobs = p.filter(function (x) { return x.act === "correct"; }).concat(p.filter(function (x) { return x.act === "delete"; }));
    (function next(i) {
      if (i >= jobs.length) { var d = jobs.filter(function (x) { return x.act === "delete"; })[0]; if (d && d.id === thisId) location.href = "repeats.php?deleted=" + encodeURIComponent(d.id); else if (d) location.reload(); else location.reload(); return; }
      var x = jobs[i]; msg.textContent = (x.act === "delete" ? "Deleting " : "Saving ") + x.label + "\u2026";
      post(x.act === "delete" ? "sheet-flag.php" : "repeat-confirm.php", (x.act === "delete" ? "action=delete&reason=" : "action=confirm&note=") + encodeURIComponent(why) + "&id=" + encodeURIComponent(x.id), function (j) {
        if (j.success) next(i + 1); else { msg.textContent = (j.error || "Not saved") + " (" + x.label + "). Anything listed before it was saved."; sync(); } });
    })(0);
  });
  if (undo) undo.addEventListener("click", function () { if (!window.confirm("Put this pay sheet back on the list to review?")) return;
    post("repeat-confirm.php", "action=undo&id=" + thisId, function (j) { if (j.success) location.reload(); else msg.textContent = j.error || "Not saved"; }); });
});
</script>
<div class="rp-two">
<?php foreach ([['old', $A, $linesA, $fuelA, $linesB, $fuelB, 'Matched pay sheet', $itemsA, $itemsB], ['new', $B, $linesB, $fuelB, $linesA, $fuelA, 'This pay sheet', $itemsB, $itemsA]] as [$cls, $S, $L, $F, $oL, $oF, $title, $I, $oI]):
    if (!$S) { echo '<div><div class="rp-h">' . h($title) . '</div><p class="dim">Not found.</p></div>'; continue; }
    $isNew = $cls === 'new'; $sid = (int)$S['SettlementID'];
    $oLk = array_flip(array_map($keyL, $oL)); $oFk = array_flip(array_map($keyF, $oF)); $oIk = array_flip(array_map($keyI, $oI)); ?>
<div>
    <div class="rp-h"><?= h($title) ?></div>
    <div class="rp-box <?= $cls ?>">
        <div><b>Pay period end</b><?= h(bp_date($isNew ? $S['PP'] : $S['PP'])) ?></div>
        <div><b>Company</b><?= h($isNew ? $S['Company'] : $S['CompanyName']) ?></div>
        <div><b>Driver</b><?= h($isNew ? $S['Driver'] : $S['DriverName']) ?></div>
        <?php $mine = $isNew ? [(float)$B['Earnings'], (float)$B['Deductions'], (float)$B['Net']] : [(float)($A['TotalEarnings'] ?? 0), (float)($A['Deductions'] ?? 0), (float)($A['NetPay'] ?? 0)];
              $oth = $isNew ? [(float)($A['TotalEarnings'] ?? 0), (float)($A['Deductions'] ?? 0), (float)($A['NetPay'] ?? 0)] : [(float)$B['Earnings'], (float)$B['Deductions'], (float)$B['Net']];
              $tc = fn($k) => abs($mine[$k] - $oth[$k]) < 0.005 ? '' : ' style="color:var(--danger,#b00020);font-weight:600"'; ?>
        <div><b>Total earnings</b><span<?= $tc(0) ?>><?= h(bp_money($mine[0])) ?></span> &nbsp; <b style="min-width:0">Deductions</b> <span<?= $tc(1) ?>><?= h(bp_money($mine[1])) ?></span> &nbsp; <b style="min-width:0">Net pay</b> <span<?= $tc(2) ?>><?= h(bp_money($mine[2])) ?></span></div>
        <div><b>Workbook</b><?= bp_workbook_html($isNew ? $S['SrcFile'] : $S['SourceFile']) ?></div>
        <?php $cfS = $conf[$S['PP'] . '|' . $S['Unit']] ?? null; $lab = 'Unit ' . $B['Unit'] . ', pay period ending ' . bp_date($S['PP']); ?>
        <div class="rp-act" style="display:flex;gap:16px;flex-wrap:wrap;align-items:center"><b>This sheet is</b>
            <label><input type="checkbox" class="rpA" data-id="<?= $sid ?>" data-act="correct" data-label="<?= h($lab) ?>"<?= $confReady ? '' : ' disabled title="sql/105 has not been run"' ?>> Correct</label>
            <label><input type="checkbox" class="rpA" data-id="<?= $sid ?>" data-act="delete" data-label="<?= h($lab) ?>"<?= $canDelete ? '' : ' disabled title="Deleting is not set up on this server (sql/104)"' ?>> Delete</label>
            <?php if ($cfS): ?><span class="pill pill-success" title="<?= h(($cfS['Note'] ?? '') . ' - ' . $cfS['ConfirmedBy'] . ', ' . $cfS['At']) ?>"><span class="pill-dot" aria-hidden="true"></span>Marked correct</span><?php endif; ?></div>
    </div>
    <div class="rp-h">Earnings and deductions (<?= count($I) ?>)</div>
    <div class="table-scroll"><table class="report-table rp-table"><thead><tr><th>Type</th><th>Item</th><th>Category</th><th class="num">Total</th></tr></thead><tbody>
    <?php foreach ($I as $it): ?><tr class="<?= isset($oIk[$keyI($it)]) ? 'rp-rep' : '' ?>"><td><?= h($it['T']) ?></td><td><?= h($it['Item']) ?></td><td><?= h($it['Cat']) ?></td><td class="num"><?= h(bp_money($it['Total'])) ?></td></tr>
    <?php endforeach; if (!$I): ?><tr><td colspan="4" class="dim">No earning or deduction items.</td></tr><?php endif; ?></tbody></table></div>
    <div class="rp-h">Payment lines (<?= count($L) ?>)</div>
    <div class="table-scroll"><table class="report-table rp-table"><thead><tr><th>#</th><th>Order</th><th>Date</th><th>From</th><th>To</th><th class="num">Total</th><th>Note</th></tr></thead><tbody>
    <?php foreach ($L as $l): ?><tr class="<?= isset($oLk[$keyL($l)]) ? 'rp-rep' : '' ?>"><td><?= (int)$l['LineNumber'] ?></td><td><?= h($l['OrderNumber']) ?></td><td><?= h(bp_date($l['D'], false)) ?></td><td><?= h($l['ShipperCity']) ?></td><td><?= h($l['ConsigneeCity']) ?></td><td class="num"><?= h(bp_money($l['Total'])) ?></td><td><?= h($l['Note']) ?></td></tr>
    <?php endforeach; if (!$L): ?><tr><td colspan="7" class="dim">No payment lines.</td></tr><?php endif; ?></tbody></table></div>
    <div class="rp-h">Fuel purchases (<?= count($F) ?>)</div>
    <div class="table-scroll"><table class="report-table rp-table"><thead><tr><th>Type</th><th>Date</th><th>Location</th><th class="num">Litres</th><th>Vendor</th><th class="num">Total</th></tr></thead><tbody>
    <?php foreach ($F as $f): ?><tr class="<?= isset($oFk[$keyF($f)]) ? 'rp-rep' : '' ?>"><td><?= h($f['FuelType']) ?></td><td><?= h(bp_date($f['D'], false)) ?></td><td><?= h($f['Location']) ?></td><td class="num"><?= h(number_format((float)$f['Litres'], 2)) ?></td><td><?= h($f['Vendor']) ?></td><td class="num"><?= h(bp_money($f['Total'])) ?></td></tr>
    <?php endforeach; if (!$F): ?><tr><td colspan="6" class="dim">No fuel purchases.</td></tr><?php endif; ?></tbody></table></div>
</div>
<?php endforeach; ?>
</div>
<?php if (!$canDelete): ?><p class="dim" style="margin-top:10px">Deleting is not set up on this server (BROKERPAY_DB_USER / BROKERPAY_DB_PASS are not in config.php; see sql/104).</p><?php endif; ?>

<?php elseif ($cmp === 0): ?>
<form method="get" action="<?= h($self) ?>" id="rpForm"><header class="ui-filters"><button type="button" class="filters-toggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button><div class="controls">
    <input type="hidden" name="tab" value="<?= h($tab) ?>">
    <?php if ($tab === 'sheets'): ?><div class="control-group"><span class="control-group-label">Repeat status</span><div class="control-group-row"><select class="unit-select" name="status"><option value="">All</option><?php foreach ($STAT as $s): ?><option<?= $s === $stF ? ' selected' : '' ?>><?= h($s) ?></option><?php endforeach; ?></select></div></div><?php endif; ?>
    <?php if ($tab === 'sheets' && $confReady): ?><div class="control-group"><span class="control-group-label">Show</span><div class="control-group-row"><select class="unit-select" name="show"><option value="open"<?= $showF === 'open' ? ' selected' : '' ?>>Not yet reviewed</option><option value="done"<?= $showF === 'done' ? ' selected' : '' ?>>Marked correct</option><option value="all"<?= $showF === 'all' ? ' selected' : '' ?>>All</option></select></div></div><?php endif; ?>
    <?php if ($tab === 'sheets'): ?><div class="control-group"><span class="control-group-label">Look before and after</span><div class="control-group-row"><select class="unit-select" name="periods"><?php foreach ([1, 2, 3, 4, 6, 8, 12] as $n): ?><option value="<?= $n ?>"<?= $n === $win ? ' selected' : '' ?>><?= $n ?> pay period<?= $n === 1 ? '' : 's' ?></option><?php endforeach; ?></select></div></div><?php endif; ?>
    <?php if ($tab === 'sheets'): ?><div class="control-group"><span class="control-group-label">Order numbers</span><div class="control-group-row"><label style="display:flex;align-items:center;gap:6px;font-size:11px"><input type="checkbox" name="skipno" value="1"<?= $skipNo ? ' checked' : '' ?>> Ignore lines with no order number</label></div></div><?php endif; ?>
    <div class="control-group"><span class="control-group-label">Unit</span><div class="control-group-row"><input type="text" class="text-input" name="unit" value="<?= h($unitF) ?>" style="width:90px" autocomplete="off"></div></div>
    <div class="control-group"><span class="control-group-label">Reset</span><div class="control-group-row"><button type="button" class="small-btn" onclick="location.href='<?= h($self . '?tab=' . $tab) ?>'">Reset</button></div></div>
</div></header></form>
<div class="rp-tabs"><?php foreach ($tabs as $k => $lab): ?><a href="<?= h($self . '?tab=' . $k) ?>"<?= $tab === $k ? ' class="on"' : '' ?>><?= h($lab) ?></a><?php endforeach; ?></div>
<script>Array.prototype.forEach.call(document.querySelectorAll("#rpForm select, #rpForm input"), function (i) { i.addEventListener("change", function () { i.form.submit(); }); });</script>
<?php if ($tab === 'sheets'): ?>
<p class="dim" style="margin:0 0 8px;font-size:12px">Each row is a pay sheet whose payment lines (same order and total), fuel purchases (same date, location and litres) or earning and deduction items (same item and amount) are also on the same unit's other sheets up to <?= (int)$win ?> pay periods before or after it. A line with no order number is compared by its amount and note. Items alone only count when at least half of the sheet repeats, so a fixed charge every pay is not flagged. <b>Identical</b> means everything repeats and the earnings, deductions and net pay match, likely a sheet that was not cleared after a driver quit. Click a row to compare the two sheets line by line.</p>
<?php if (!$list && $err === ''): ?><p class="empty"><?= $showF === 'open' && $confReady && !empty($nDone) ? 'Nothing left to review: ' . (int)$nDone . ' repeated pay sheet' . ($nDone === 1 ? ' is' : 's are') . ' marked correct (Show: Marked correct).' : 'No repeated pay sheets' . ($stat ? ': ' . (int)$stat['sheets'] . ' pay sheets, ' . (int)$stat['lines'] . ' payment lines and ' . (int)$stat['fuel'] . ' fuel purchases were compared' . ($unitF !== '' ? ' for unit ' . h($unitF) : '') . ' within ' . (int)$win . ' pay periods before and after each sheet.' : '.') ?></p><?php elseif ($list): ?>
<div class="table-scroll table-fill" data-fit-below><table class="report-table rp-table"><thead><tr><th>Status</th><th>Pay period ending</th><th>Unit</th><th>Company</th><th>Driver</th><th>Repeats (pay period: lines + fuel + items)</th><th class="num">Lines</th><th class="num">Repeated</th><th class="num">Fuel</th><th class="num">Repeated</th><th class="num">Items</th><th class="num">Repeated</th><th class="num">Earnings</th><th class="num">Deductions</th><th class="num">Net pay</th></tr></thead><tbody>
<?php foreach ($list as $r): ?><?php $cf = $conf[$r['PP'] . '|' . $r['Unit']] ?? null; ?><tr class="rp-go" data-href="<?= h($self . '?settlement=' . (int)$r['SettlementID'] . '&periods=' . (int)$win . ($skipNo ? '&skipno=1' : '')) ?>"><td><?= rp_pill($r['RStatus']) ?><?php if ($cf): ?> <span class="pill pill-success" title="<?= h(($cf['Note'] ?? '') . ' - ' . $cf['ConfirmedBy'] . ', ' . $cf['At']) ?>"><span class="pill-dot" aria-hidden="true"></span>Correct</span><?php endif; ?></td><td><a class="rp-link" href="<?= h($self . '?settlement=' . (int)$r['SettlementID'] . '&periods=' . (int)$win . ($skipNo ? '&skipno=1' : '')) ?>"><?= h(bp_date($r['PP'])) ?></a></td><td><b><?= h($r['Unit']) ?></b></td><td><?= h($r['Company']) ?></td><td><?= h($r['Driver']) ?></td><td><?php foreach ($r['Matches'] as $mx): ?><span style="margin-right:10px"><?= h(bp_date($mx[1], false)) ?> <span class="dim">(<?= (int)$mx[2] ?>+<?= (int)$mx[3] ?>+<?= (int)($mx[4] ?? 0) ?>)</span></span><?php endforeach; ?></td><td class="num"><?= (int)$r['Lines'] ?></td><td class="num"><?= (int)$r['LinesRep'] ?></td><td class="num"><?= (int)$r['Fuel'] ?></td><td class="num"><?= (int)$r['FuelRep'] ?></td><td class="num"><?= (int)$r['Charges'] ?></td><td class="num"><?= (int)$r['ChargesRep'] ?></td><td class="num"><?= h(bp_money($r['Earnings'])) ?></td><td class="num"><?= h(bp_money($r['Deductions'])) ?></td><td class="num"><?= h(bp_money($r['Net'])) ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php endif; ?>
<?php else: ?>
<p class="dim" style="margin:0 0 8px;font-size:12px">Orders with more than one paid line across the pay periods. An order paid on a later sheet after a missed billing is normal; "Also paid in" lists the other sheets. Work with no order number is not listed.</p>
<?php if (!$orders && $err === ''): ?><p class="empty">No orders are paid more than once.</p><?php elseif ($orders): ?>
<div class="table-scroll table-fill" data-fit-below><table class="report-table rp-table"><thead><tr><th>Order</th><th>Order date</th><th>Pay period ending</th><th>Unit</th><th>Company</th><th>Driver</th><th class="num">Total</th><th class="num">Times paid</th><th>Also paid in</th><th>Check</th></tr></thead><tbody>
<?php foreach ($orders as $r): ?><tr><td><b><?= h($r['OrderNumber']) ?></b></td><td><?= h(bp_date($r['D'], false)) ?></td><td><a class="rp-link" href="<?= h(BASE_URL . '/payroll/brokers/?id=' . (int)$r['SettlementID']) ?>"><?= h(bp_date($r['PP'])) ?></a></td><td><?= h($r['Unit']) ?></td><td><?= h($r['Company']) ?></td><td><?= h($r['Driver']) ?></td><td class="num"><?= h(bp_money($r['Total'])) ?></td><td class="num"><?= (int)$r['TimesPaid'] ?></td><td><?= h($r['AlsoPaid']) ?></td><td><?= bp_status_pill($r['CheckStatus']) ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php endif; endif; ?>
<script>
Array.prototype.forEach.call(document.querySelectorAll("tr.rp-go"), function (r) { r.addEventListener("click", function (e) { if (e.target.closest("a")) return; location.href = r.getAttribute("data-href"); }); });
</script>
<?php endif; ?>

<?php echo '</div>'; payroll_shell_end(); ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
