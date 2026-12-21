<?php
// Payroll > Broker Pay > Compare pay sheets: the sheets ticked on the Broker Pay list (1 to 4), side by side: totals, earnings and deductions, payment lines, fuel.
// Anything that is the same on another ticked sheet is highlighted. Each sheet can be marked Correct, or Deleted (moved to the ...Deleted tables, out of every total, and can be Restored later; sql/106).
// Reads with report_ro (live tables, or the ...Deleted tables for a deleted sheet). Marking correct: repeat-confirm.php. Delete / restore: sheet-flag.php.
$pageTitle = 'Compare Pay Sheets';
require __DIR__ . '/../../includes/functions.php';
if (!user_can_access_page('payroll-brokers')) require_page_access('payroll-broker-repeats');   // also used by the payroll-brokers page
require __DIR__ . '/lib.php';
$pdo = get_pdo();

$ids = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? '')))))), 0, 4);
$canDelete = defined('BROKERPAY_DB_USER') && defined('BROKERPAY_DB_PASS');
$err = ''; $sheets = []; $conf = []; $confReady = false;
try {
    foreach ($ids as $i) { $x = bp_load_sheet($pdo, $i); if ($x) $sheets[] = $x; else $err .= 'Pay sheet ' . $i . ' was not found. '; }
} catch (Throwable $e) { $err = 'The pay sheets could not be read: ' . safe_err($e); }
try {
    foreach ($pdo->query("SELECT CONVERT(varchar(10), PayPeriodEnd, 23) AS PP, LTRIM(RTRIM(Unit)) AS Unit, Note, ConfirmedBy, CONVERT(varchar(16), ConfirmedAt, 120) AS At FROM dbo.BrokerPayRepeatConfirm")->fetchAll() as $c) $conf[$c['PP'] . '|' . $c['Unit']] = $c;
    $confReady = true;
} catch (Throwable $e) { $confReady = false; }

// which keys appear on how many of the ticked sheets: a row is highlighted when another ticked sheet has it too
$cnt = ['L' => [], 'F' => [], 'I' => []];
foreach ($sheets as $n => $sh) {
    foreach (['L' => 'bp_key_line', 'F' => 'bp_key_fuel', 'I' => 'bp_key_item'] as $k => $fn) foreach (array_unique(array_map($fn, $sh[$k])) as $key) $cnt[$k][$key][$n] = true;
}
$N = count($sheets);
$breadcrumb = '<a href="' . BASE_URL . '/payroll/">Payroll</a> / <a href="' . BASE_URL . '/payroll/brokers/">Broker Pay</a> / Compare';
require __DIR__ . '/../../includes/header.php';
$back = BASE_URL . '/payroll/brokers/';
?>
<style>
.page { max-width: none; } .dim { color: var(--ink-soft); }
.rp-link { color: var(--accent); font-weight: 600; text-decoration: none; }
.cp-grid { display: grid; grid-template-columns: repeat(<?= max(1, $N) ?>, minmax(420px, 1fr)); gap: 16px; align-items: start; overflow-x: auto; padding-bottom: 8px; }
.rp-table th, .rp-table td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; } .rp-table th { padding: 5px 8px; }
.rp-table td.num, .rp-table th.num { text-align: right; font-family: var(--font-mono); }
.rp-h { font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--ink-soft); margin: 12px 0 4px; }
.rp-box { background: var(--panel); border: 1px solid var(--line); padding: 8px 12px; margin: 0 0 8px; font-size: 13px; } .rp-box b { display: inline-block; min-width: 110px; font-weight: 600; color: var(--ink-soft); }
.rp-box.live { border-left: 4px solid #3b78c8; } .rp-box.gone { border-left: 4px solid var(--fail); opacity: .85; }
.rp-diff { color: var(--fail, #b00020); font-weight: 600; }
tr.rp-rep td { background: rgba(214,160,40,.18); }
#cpAct { display: flex; flex-wrap: wrap; gap: 8px 12px; align-items: center; background: var(--panel); border: 1px solid var(--line); padding: 8px 12px; margin: 0 0 12px; font-size: 13px; }
</style>
<div class="pp-full"></div>
<p><a class="rp-link" href="<?= h($back) ?>">&lsaquo; Back to Broker Pay</a></p>
<?php if ($err !== ''): ?><p class="empty"><?= h($err) ?></p><?php endif; ?>
<?php if (!$sheets): ?><p class="empty">Tick one to four pay sheets on the Broker Pay list, then click Compare.</p>
<?php else: ?>
<p class="dim" style="margin:0 0 8px">Highlighted rows are the same on another ticked sheet. A figure in red differs from another ticked sheet. Tick <b>Correct</b> or <b>Delete</b> on a sheet (a deleted sheet shows <b>Restore</b>), give a reason, and confirm. Delete moves the sheet out of all totals and checks; it stays on the Broker Pay list under Show deleted and can be restored.</p>
<div id="cpAct">
    <strong>Decide for each sheet</strong>
    <input type="text" id="rpNote" maxlength="200" placeholder="Reason (required, kept in the log), e.g. same fixed deduction every pay" style="flex:1;min-width:260px;font:inherit;font-size:13px;padding:4px 8px">
    <button type="button" id="rpConfirm" disabled>Confirm changes</button>
    <span class="dim" id="rpOkMsg" style="font-size:13px;flex-basis:100%"></span>
</div>
<div class="cp-grid">
<?php foreach ($sheets as $n => $sh): $S = $sh['S']; $gone = $sh['Deleted']; $sid = (int)$S['SettlementID'];
    $cf = $gone ? null : ($conf[$S['PP'] . '|' . $S['Unit']] ?? null);
    $lab = 'Unit ' . $S['Unit'] . ', pay period ending ' . bp_date($S['PP']);
    $diff = function (string $col) use ($sheets, $n) { foreach ($sheets as $m => $o) if ($m !== $n && abs((float)$o['S'][$col] - (float)$sheets[$n]['S'][$col]) >= 0.005) return ' class="rp-diff"'; return ''; };
    $hit = function (string $k, string $key) use ($cnt, $n) { foreach ($cnt[$k][$key] ?? [] as $m => $_) if ($m !== $n) return true; return false; }; ?>
<div>
    <div class="rp-box <?= $gone ? 'gone' : 'live' ?>">
        <div><b>Pay period end</b><?= h(bp_date($S['PP'])) ?> <?php if ($gone): ?><span class="pill pill-failed" title="<?= h('Deleted ' . $S['DeletedAt'] . ' by ' . $S['DeletedBy'] . ': ' . $S['DeleteReason']) ?>"><span class="pill-dot" aria-hidden="true"></span>Deleted</span><?php elseif ($cf): ?><span class="pill pill-success" title="<?= h(($cf['Note'] ?? '') . ' - ' . $cf['ConfirmedBy'] . ', ' . $cf['At']) ?>"><span class="pill-dot" aria-hidden="true"></span>Correct</span><?php endif; ?></div>
        <div><b>Unit</b><?= h($S['Unit']) ?></div>
        <div><b>Company</b><?= h($S['CompanyName']) ?></div>
        <div><b>Driver</b><?= h($S['DriverName']) ?></div>
        <div><b>Total earnings</b><span<?= $diff('TotalEarnings') ?>><?= h(bp_money($S['TotalEarnings'])) ?></span> &nbsp; <b style="min-width:0">Deductions</b> <span<?= $diff('Deductions') ?>><?= h(bp_money($S['Deductions'])) ?></span> &nbsp; <b style="min-width:0">Net pay</b> <span<?= $diff('NetPay') ?>><?= h(bp_money($S['NetPay'])) ?></span></div>
        <div><b>Workbook</b><?= bp_workbook_html($S['SourceFile']) ?></div>
        <?php if ($gone): ?><div><b>Deleted</b><?= h($S['DeletedAt']) ?> by <?= h($S['DeletedBy']) ?> &mdash; <?= h($S['DeleteReason']) ?></div><?php endif; ?>
        <div style="display:flex;gap:16px;flex-wrap:wrap;align-items:center;margin-top:4px"><b style="min-width:0">This sheet is</b>
        <?php if ($gone): ?>
            <label><input type="checkbox" class="rpA" data-id="<?= $sid ?>" data-act="restore" data-label="<?= h($lab) ?>"<?= $canDelete ? '' : ' disabled title="Deleting is not set up on this server (sql/104)"' ?>> Restore</label>
        <?php else: ?>
            <label><input type="checkbox" class="rpA" data-id="<?= $sid ?>" data-act="correct" data-label="<?= h($lab) ?>"<?= $confReady ? '' : ' disabled title="sql/105 has not been run"' ?>> Correct</label>
            <label><input type="checkbox" class="rpA" data-id="<?= $sid ?>" data-act="delete" data-label="<?= h($lab) ?>"<?= $canDelete ? '' : ' disabled title="Deleting is not set up on this server (sql/104)"' ?>> Delete</label>
            <?php if ($cf): ?><button type="button" class="rpU" data-id="<?= $sid ?>" title="Put this pay sheet back on the list to review">Undo correct</button><?php endif; ?>
        <?php endif; ?></div>
    </div>
    <div class="rp-h">Earnings and deductions (<?= count($sh['I']) ?>)</div>
    <div class="table-scroll"><table class="report-table rp-table"><thead><tr><th>Type</th><th>Item</th><th>Category</th><th class="num">Total</th></tr></thead><tbody>
    <?php foreach ($sh['I'] as $it): ?><tr class="<?= $hit('I', bp_key_item($it)) ? 'rp-rep' : '' ?>"><td><?= h($it['T']) ?></td><td><?= h($it['Item']) ?></td><td><?= h($it['Cat']) ?></td><td class="num"><?= h(bp_money($it['Total'])) ?></td></tr>
    <?php endforeach; if (!$sh['I']): ?><tr><td colspan="4" class="dim">None.</td></tr><?php endif; ?></tbody></table></div>
    <div class="rp-h">Payment lines (<?= count($sh['L']) ?>)</div>
    <div class="table-scroll"><table class="report-table rp-table"><thead><tr><th>#</th><th>Order</th><th>Date</th><th>From</th><th>To</th><th class="num">Total</th><th>Note</th></tr></thead><tbody>
    <?php foreach ($sh['L'] as $l): ?><tr class="<?= $hit('L', bp_key_line($l)) ? 'rp-rep' : '' ?>"><td><?= (int)$l['LineNumber'] ?></td><td><?= h($l['OrderNumber']) ?></td><td><?= h(bp_date($l['D'], false)) ?></td><td><?= h($l['ShipperCity']) ?></td><td><?= h($l['ConsigneeCity']) ?></td><td class="num"><?= h(bp_money($l['Total'])) ?></td><td><?= h($l['Note']) ?></td></tr>
    <?php endforeach; if (!$sh['L']): ?><tr><td colspan="7" class="dim">No payment lines.</td></tr><?php endif; ?></tbody></table></div>
    <div class="rp-h">Fuel purchases (<?= count($sh['F']) ?>)</div>
    <div class="table-scroll"><table class="report-table rp-table"><thead><tr><th>Type</th><th>Date</th><th>Location</th><th class="num">Litres</th><th>Vendor</th><th class="num">Total</th></tr></thead><tbody>
    <?php foreach ($sh['F'] as $f): ?><tr class="<?= $hit('F', bp_key_fuel($f)) ? 'rp-rep' : '' ?>"><td><?= h($f['FuelType']) ?></td><td><?= h(bp_date($f['D'], false)) ?></td><td><?= h($f['Location']) ?></td><td class="num"><?= h(number_format((float)$f['Litres'], 2)) ?></td><td><?= h($f['Vendor']) ?></td><td class="num"><?= h(bp_money($f['Total'])) ?></td></tr>
    <?php endforeach; if (!$sh['F']): ?><tr><td colspan="6" class="dim">No fuel purchases.</td></tr><?php endif; ?></tbody></table></div>
</div>
<?php endforeach; ?>
</div>
<script>
(function () {
  "use strict";
  var note = document.getElementById("rpNote"), btn = document.getElementById("rpConfirm"), msg = document.getElementById("rpOkMsg");
  var boxes = Array.prototype.slice.call(document.querySelectorAll("input.rpA"));
  function post(url, body, done) {
    fetch(url, { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: body })
      .then(function (r) { return r.json(); }).then(done).catch(function () { done({ success: false, error: "Could not reach the server" }); });
  }
  function picks() { var o = []; boxes.forEach(function (b) { if (b.checked) o.push({ id: b.getAttribute("data-id"), act: b.getAttribute("data-act"), label: b.getAttribute("data-label") }); }); return o; }
  var WORD = { correct: "Mark correct: ", delete: "DELETE: ", restore: "RESTORE: " };
  function sync() { var p = picks(); btn.disabled = !p.length || note.value.trim().length < 5;
    msg.textContent = p.length ? p.map(function (x) { return WORD[x.act] + x.label; }).join("   •   ") : ""; }
  boxes.forEach(function (b) { b.addEventListener("change", function () {
    if (b.checked) boxes.forEach(function (o) { if (o !== b && o.getAttribute("data-id") === b.getAttribute("data-id")) o.checked = false; });
    sync(); }); });
  note.addEventListener("input", sync);
  btn.addEventListener("click", function () {
    var p = picks(), why = note.value.trim(), q = p.map(function (x) { return WORD[x.act] + x.label; }).join("\n");
    if (!window.confirm("Confirm these changes?\n\n" + q + "\n\nReason: " + why + (p.some(function (x) { return x.act === "delete"; }) ? "\n\nA deleted sheet leaves all totals. It stays on Broker Pay under Show deleted and can be restored." : ""))) return;
    btn.disabled = true;
    var order = { correct: 0, restore: 1, delete: 2 }, jobs = p.slice().sort(function (a, b) { return order[a.act] - order[b.act]; });
    (function next(i) {
      if (i >= jobs.length) { location.reload(); return; }
      var x = jobs[i]; msg.textContent = "Saving " + x.label + "…";
      post(x.act === "correct" ? "repeat-confirm.php" : "sheet-flag.php", (x.act === "correct" ? "action=confirm&note=" : "action=" + x.act + "&reason=") + encodeURIComponent(why) + "&id=" + encodeURIComponent(x.id), function (j) {
        if (j.success) next(i + 1); else { msg.textContent = (j.error || "Not saved") + " (" + x.label + "). Anything listed before it was saved."; sync(); } });
    })(0);
  });
  Array.prototype.forEach.call(document.querySelectorAll("button.rpU"), function (u) { u.addEventListener("click", function () {
    if (!window.confirm("Put this pay sheet back on the list to review?")) return;
    post("repeat-confirm.php", "action=undo&id=" + encodeURIComponent(u.getAttribute("data-id")), function (j) { if (j.success) location.reload(); else msg.textContent = j.error || "Not saved"; }); }); });
})();
</script>
<?php endif; ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
