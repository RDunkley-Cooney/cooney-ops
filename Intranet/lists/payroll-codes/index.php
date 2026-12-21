<?php
// Lists > Payroll > Codes: the plain-English description beside each Paymate pay code (earnings) and deduction code on the Company Driver Pay pages.
// Codes come from what Paymate and the workbooks actually contain plus any already described; type a description and tab out to save (blank removes it). Saves: save.php (sql/171).
$pageTitle = 'Payroll Codes';
require __DIR__ . '/../../includes/functions.php';
require_page_access('payroll-codes');
$pdo = get_pdo();
$err = ''; $rows = [];
try {
    $desc = [];
    foreach ($pdo->query("SELECT LTRIM(RTRIM(Code)) AS C, Side, Description FROM dbo.PayrollCodeDescription")->fetchAll(PDO::FETCH_ASSOC) as $r) $desc[strtoupper($r['C'])] = $r;
    $seen = [];   // [code => [side, lines]]
    foreach ($pdo->query("SELECT LTRIM(RTRIM(PayCode)) AS C, COUNT(*) AS N FROM dbo.vDriverPayItemCheck WHERE ISNULL(PayCode, '') <> '' GROUP BY LTRIM(RTRIM(PayCode))")->fetchAll(PDO::FETCH_ASSOC) as $r) $seen[strtoupper($r['C'])] = ['c' => $r['C'], 'side' => 'Earning', 'n' => (int)$r['N']];
    foreach ($pdo->query("SELECT LTRIM(RTRIM(Code)) AS C, COUNT(*) AS N FROM dbo.PayrollJournalLine WHERE Side = 'Deduction' AND ISNULL(Code, '') <> '' GROUP BY LTRIM(RTRIM(Code))")->fetchAll(PDO::FETCH_ASSOC) as $r) $seen[strtoupper($r['C'])] = ['c' => $r['C'], 'side' => 'Deduction', 'n' => (int)$r['N']];
    foreach ($desc as $k => $d) if (!isset($seen[$k])) $seen[$k] = ['c' => $d['C'], 'side' => $d['Side'], 'n' => 0];
    $lk = []; $linkOn = true;   // how each pay code is treated (dbo.PayrollCodeLink, sql/280)
    try { foreach ($pdo->query("SELECT LTRIM(RTRIM(Code)) AS C, Kind, LTRIM(RTRIM(LinkedCode)) AS L FROM dbo.PayrollCodeLink")->fetchAll(PDO::FETCH_ASSOC) as $x) $lk[strtoupper($x['C'])] = $x['Kind'] === 'NotPaid' ? 'NOTPAID' : 'SAME:' . $x['L']; } catch (Throwable $e) { $linkOn = false; }
    foreach ($seen as $k => $s) $rows[] = ['code' => $s['c'], 'side' => $s['side'], 'n' => $s['n'], 'desc' => $desc[$k]['Description'] ?? '', 'link' => $lk[$k] ?? ''];
    usort($rows, fn($a, $b) => [$a['side'] === 'Earning' ? 0 : 1, strtoupper($a['code'])] <=> [$b['side'] === 'Earning' ? 0 : 1, strtoupper($b['code'])]);
} catch (Throwable $e) { $err = safe_err($e); }
$canEdit = user_can_access_page('payroll-codes');
$earn = []; foreach ($rows as $r) if ($r['side'] === 'Earning') $earn[] = $r['code'];
$pointsTo = [];   // code => the code it is combined with, so a choice that would loop back is not offered
foreach ($rows as $r) if (strncmp($r['link'], 'SAME:', 5) === 0) $pointsTo[strtoupper($r['code'])] = strtoupper(substr($r['link'], 5));
$breadcrumb = '<a href="' . BASE_URL . '/lists/">Lists</a> / Payroll Codes';
require __DIR__ . '/../../includes/header.php';
require __DIR__ . '/../../includes/lists-shell.php';
lists_shell_start('payroll-codes');
lists_head('Payroll codes', '', '');
$nEarn = count($earn); $nDed = count($rows) - $nEarn; $nNoDesc = 0; foreach ($rows as $r) if (trim((string)$r['desc']) === '') $nNoDesc++;
?>
<style>
  td input[type=text]{width:100%; max-width:420px;}
  tr.saved td{background:#eef7f0;} tr.err td{background:#fbe3e1;} .dim{color:var(--ink-soft);}
</style>
<div class="stat-bar" id="lxStats">
  <div class="stat" data-f="all" title="Click to filter"><span class="k">Codes</span><span class="v" data-c="all"><?= count($rows) ?></span></div>
  <div class="stat" data-f="Earning" title="Click to filter"><span class="k">Pay codes</span><span class="v" data-c="Earning"><?= $nEarn ?></span></div>
  <div class="stat" data-f="Deduction" title="Click to filter"><span class="k">Deduction codes</span><span class="v" data-c="Deduction"><?= $nDed ?></span></div>
  <div class="stat" data-f="nodesc" title="Click to filter"><span class="k">No description yet</span><span class="v<?= $nNoDesc ? ' flag' : '' ?>" data-c="nodesc"><?= $nNoDesc ?></span></div>
</div>
<div class="fx-card lx-card">
<?php if ($err): ?><p class="load-error"><strong>Couldn't load the codes.</strong> <?= h($err) ?> (has sql/171 been run?)</p>
<?php else: ?>
<div class="lx-scroll"><table class="report-table" id="tbl"><thead><tr><th>Type</th><th>Code</th><th>Description</th><?php if ($linkOn): ?><th title="How this pay code counts on the Driver Pay pages">Treat as</th><?php endif; ?><th class="num">Lines in the data</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?>
  <tr data-code="<?= h($r['code']) ?>" data-side="<?= h($r['side']) ?>"><td class="dim"><?= h($r['side']) ?></td><td><b><?= h($r['code']) ?></b></td>
    <td><input type="text" maxlength="100" value="<?= h($r['desc']) ?>" data-orig="<?= h($r['desc']) ?>"<?= $canEdit ? '' : ' disabled' ?> placeholder="Plain-English description"></td><?php if ($linkOn): ?><td><?php if ($r['side'] === 'Earning'): ?><select class="lk" data-orig="<?= h($r['link']) ?>"<?= $canEdit ? '' : ' disabled' ?>>
        <option value="">Normal pay</option><option value="NOTPAID"<?= $r['link'] === 'NOTPAID' ? ' selected' : '' ?>>Not paid out (taxable benefit)</option>
        <optgroup label="Combine with (same pay, named differently)">
<?php foreach ($earn as $ec): if (strcasecmp($ec, $r['code']) === 0) continue;
    $mine = strtoupper($r['code']); $theirs = strtoupper($ec);
    if (isset($pointsTo[$theirs]) && $pointsTo[$theirs] !== $mine) continue;   // that code is already combined with another one
    if (isset($pointsTo[$theirs]) && $pointsTo[$theirs] === $mine) continue;   // it is combined with this one already
    if (isset($pointsTo[$mine]) && $pointsTo[$mine] !== $theirs) continue;   // this code is combined with another already: change that first ?><option value="SAME:<?= h($ec) ?>"<?= strcasecmp($r['link'], 'SAME:' . $ec) === 0 ? ' selected' : '' ?>><?= h($ec) ?></option>
<?php endforeach; ?></optgroup></select><?php endif; ?></td><?php endif; ?><td class="num dim"><?= $r['n'] ? number_format($r['n']) : '' ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<script>
(function () {
  var flt = 'all', rowsEl = document.querySelectorAll('#tbl tbody tr');
  function noDesc(tr) { var i = tr.querySelector('input[type=text]'); return !i || i.value.trim() === ''; }
  function counts() {
    var c = { all: 0, Earning: 0, Deduction: 0, nodesc: 0 };
    rowsEl.forEach(function (tr) { c.all++; c[tr.dataset.side] = (c[tr.dataset.side] || 0) + 1; if (noDesc(tr)) c.nodesc++; });
    document.querySelectorAll('#lxStats .stat').forEach(function (st) { var f = st.dataset.f, v = st.querySelector('.v'); v.textContent = c[f] || 0; if (f === 'nodesc') v.classList.toggle('flag', c.nodesc > 0); st.classList.toggle('on', flt === f); });
  }
  function apply() {   // the pills are quick filters: a click shows just that kind; the lit pill goes back to All
    rowsEl.forEach(function (tr) { tr.style.display = (flt === 'all' || flt === tr.dataset.side || (flt === 'nodesc' && noDesc(tr))) ? '' : 'none'; });
    counts();
  }
  document.getElementById('lxStats').addEventListener('click', function (e) { var t = e.target.closest('.stat'); if (!t) return; flt = (flt === t.dataset.f) ? 'all' : t.dataset.f; apply(); });
  document.querySelectorAll('#tbl input[type=text]').forEach(function (inp) { inp.addEventListener('input', counts); });   // the counts follow what is typed; a row stays put until a pill is clicked again
  apply();
  document.querySelectorAll('#tbl input[type=text]').forEach(function (inp) {
    inp.addEventListener('change', function () {
      var tr = inp.closest('tr'), body = new URLSearchParams({ code: tr.dataset.code, side: tr.dataset.side, description: inp.value.trim() }).toString();
      fetch('save.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body })
        .then(function (r) { return r.json(); })
        .then(function (j) { tr.classList.remove('err'); if (j.success) { tr.classList.add('saved'); setTimeout(function () { tr.classList.remove('saved'); }, 1200); inp.dataset.orig = inp.value; } else { tr.classList.add('err'); window.alert('Not saved: ' + (j.error || 'error')); } })
        .catch(function () { tr.classList.add('err'); window.alert('Could not reach the server'); });
    });
  });
  document.querySelectorAll('#tbl select.lk').forEach(function (sel) {   // link a code: not paid out, or the same pay as another code
    sel.addEventListener('change', function () {
      var tr = sel.closest('tr'), body = new URLSearchParams({ code: tr.dataset.code, treat: sel.value }).toString();
      fetch('link-save.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body })
        .then(function (r) { return r.json(); })
        .then(function (j) { tr.classList.remove('err'); if (j.success) { tr.classList.add('saved'); setTimeout(function () { tr.classList.remove('saved'); }, 1200); sel.dataset.orig = sel.value; } else { tr.classList.add('err'); window.alert('Not saved: ' + (j.error || 'error')); sel.value = sel.dataset.orig || ''; } })
        .catch(function () { tr.classList.add('err'); window.alert('Could not reach the server'); sel.value = sel.dataset.orig || ''; });
    });
  });
})();
</script>
<?php endif; ?>
</div>
<?php lists_shell_end(); require __DIR__ . '/../../includes/footer.php'; ?>
