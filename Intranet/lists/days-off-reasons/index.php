<?php
// Lists > Payroll > Days-off reasons: the reasons offered on the driver days-off calendar (dbo.DayOffReason). Codes should be payroll pay codes so days off can be tied to payroll later.
// Reads with report_ro; saves go through save.php (fuel_editor).
$pageTitle = 'Days-off reasons';
require __DIR__ . '/../../includes/functions.php';
require_page_access('days-off-reasons');
$pdo = get_pdo();
$err = ''; $rows = []; $codes = [];
try {
    $rows = $pdo->query("SELECT r.ReasonCode, r.Description, r.SortOrder, r.Active, (SELECT COUNT(*) FROM dbo.DriverDayOff d WHERE d.ReasonCode = r.ReasonCode) AS Uses FROM dbo.DayOffReason r ORDER BY r.Active DESC, r.SortOrder, r.ReasonCode")->fetchAll();
} catch (Throwable $e) { $err = 'The reason list could not be read - has sql/193 been run? ' . safe_err($e); }
try {   // payroll pay codes not yet in the list, with their Lists > Payroll > Codes descriptions (dbo.PayrollCodeDescription), to pick from
    $have = array_map(fn($r) => strtoupper(trim($r['ReasonCode'])), $rows);
    $pd = [];
    try { foreach ($pdo->query("SELECT LTRIM(RTRIM(Code)) AS c, Description AS d FROM dbo.PayrollCodeDescription WHERE Side = 'Earning'")->fetchAll() as $r) $pd[strtoupper($r['c'])] = (string)$r['d']; } catch (Throwable $e) { /* optional */ }
    $all = [];
    foreach ($pdo->query("SELECT DISTINCT LTRIM(RTRIM(PayCode)) AS c FROM dbo.vDriverPayItemCheck WHERE PayCode IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $c) if ($c !== '') $all[strtoupper($c)] = $c;
    foreach ($pd as $k => $d) if (!isset($all[$k])) $all[$k] = $k;
    ksort($all);
    foreach ($all as $k => $c) if (!in_array($k, $have, true)) $codes[$c] = $pd[$k] ?? '';
} catch (Throwable $e) { /* optional */ }
$breadcrumb = '<a href="' . BASE_URL . '/lists/">Lists</a> / Days-off reasons';
require __DIR__ . '/../../includes/header.php';
require __DIR__ . '/../../includes/lists-shell.php';
lists_shell_start('days-off-reasons');
lists_head('Days-off reasons', '', '');
$nOn = 0; $nUsed = 0; foreach ($rows as $r) { if ((int)$r['Active']) $nOn++; if ((int)$r['Uses']) $nUsed++; }
?>
<style>
.dor table{width:100%;} .dor .msg{min-height:18px; font-size:13px; flex:none;} .dor tr.off td{color:#8a93a3;} .dor .msg.err{color:#b23a2e;} .dor .msg.ok{color:#2c7a4b;}
.dor td.n{width:70px;} .dor td.n input{width:60px;} .dor td.d input{width:100%;}
</style>
<div class="stat-bar" id="lxStats">
  <div class="stat" data-f="all" title="Click to filter"><span class="k">Reasons</span><span class="v"><?= count($rows) ?></span></div>
  <div class="stat" data-f="on" title="Click to filter"><span class="k">On</span><span class="v"><?= $nOn ?></span></div>
  <div class="stat" data-f="used" title="Click to filter"><span class="k">In use on the calendar</span><span class="v"><?= $nUsed ?></span></div>
</div>
<div class="fx-card lx-card dor">
  <?php if ($err): ?><p style="color:#b23a2e"><?= h($err) ?></p><?php endif; ?>
  <div class="add lx-bar">
    <?php if ($codes): ?><select id="pick" title="Payroll pay codes not yet in the list"><option value="">Pick a payroll code&hellip;</option><?php foreach ($codes as $c => $d): ?><option value="<?= h($c) ?>" data-d="<?= h($d) ?>"><?= h($c . ($d !== '' ? ' - ' . $d : '')) ?></option><?php endforeach; ?></select><?php endif; ?>
    <input type="text" id="aCode" placeholder="Code" maxlength="20" style="width:110px"><input type="text" id="aDesc" placeholder="Description" maxlength="100" style="width:260px"><input type="number" id="aSort" placeholder="Order" style="width:80px">
    <button type="button" id="aBtn" class="fp-primary">Add reason</button>
  </div>
  <div class="msg lx-msg" id="msg"></div>
  <div class="lx-scroll"><table id="tbl"><thead><tr><th>Code</th><th>Description</th><th>Order</th><th>On</th><th>Used</th><th></th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?>
    <tr data-code="<?= h($r['ReasonCode']) ?>" class="<?= $r['Active'] ? '' : 'off' ?>">
      <td><b><?= h($r['ReasonCode']) ?></b></td>
      <td class="d"><input type="text" class="fd" maxlength="100" value="<?= h($r['Description']) ?>"></td>
      <td class="n"><input type="number" class="fs" value="<?= (int)$r['SortOrder'] ?>"></td>
      <td><input type="checkbox" class="fa" <?= $r['Active'] ? 'checked' : '' ?>></td>
      <td><?= (int)$r['Uses'] ?></td>
      <td><?php if (!(int)$r['Uses']): ?><button type="button" class="del" title="Remove">&times;</button><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="6" class="muted">No reasons yet. Pick a payroll code above, give it a description and add it.</td></tr><?php endif; ?>
  </tbody></table></div>
</div>
<script>
(function(){   // the pills are quick filters: a click shows just that kind, the lit pill goes back to All; the counts follow the On boxes
  var flt = 'all', rowsEl = document.querySelectorAll('#tbl tbody tr[data-code]');
  function isOn(tr){ var c = tr.querySelector('.fa'); return !!(c && c.checked); }
  function isUsed(tr){ return (parseInt(tr.cells[4].textContent, 10) || 0) > 0; }
  function counts(){
    var c = { all: 0, on: 0, used: 0 }; rowsEl.forEach(function(tr){ c.all++; if (isOn(tr)) c.on++; if (isUsed(tr)) c.used++; });
    document.querySelectorAll('#lxStats .stat').forEach(function(st){ st.querySelector('.v').textContent = c[st.dataset.f]; st.classList.toggle('on', flt === st.dataset.f); });
  }
  function apply(){ rowsEl.forEach(function(tr){ tr.style.display = (flt === 'all' || (flt === 'on' && isOn(tr)) || (flt === 'used' && isUsed(tr))) ? '' : 'none'; }); counts(); }
  document.getElementById('lxStats').addEventListener('click', function(e){ var t = e.target.closest('.stat'); if (!t) return; flt = flt === t.dataset.f ? 'all' : t.dataset.f; apply(); });
  document.querySelectorAll('#tbl .fa').forEach(function(c){ c.addEventListener('change', counts); });
  apply();
})();
(function(){
  var URL_ = 'save.php', msg = document.getElementById('msg');
  function say(t, c){ msg.textContent = t || ''; msg.className = 'msg ' + (c || ''); }
  function post(o, ok){
    var b = new URLSearchParams(o);
    fetch(URL_, { method: 'POST', credentials: 'same-origin', body: b }).then(function(r){ return r.json(); })
      .then(function(j){ if (j.success) ok(); else say(j.error || 'Could not save', 'err'); }).catch(function(){ say('Could not save', 'err'); });
  }
  var pick = document.getElementById('pick');
  if (pick) pick.addEventListener('change', function(){ var o = pick.selectedOptions[0]; document.getElementById('aCode').value = pick.value; document.getElementById('aDesc').value = o && o.dataset.d ? o.dataset.d : ''; });
  document.getElementById('aBtn').addEventListener('click', function(){
    post({ action: 'add', code: document.getElementById('aCode').value, description: document.getElementById('aDesc').value, sort: document.getElementById('aSort').value || 0 }, function(){ location.reload(); });
  });
  var tb = document.querySelector('#tbl tbody');
  tb.addEventListener('change', function(e){
    var tr = e.target.closest('tr[data-code]'); if (!tr) return;
    post({ action: 'update', code: tr.dataset.code, description: tr.querySelector('.fd').value, sort: tr.querySelector('.fs').value || 0, active: tr.querySelector('.fa').checked ? 1 : 0 },
      function(){ tr.classList.toggle('off', !tr.querySelector('.fa').checked); say('Saved', 'ok'); });
  });
  tb.addEventListener('click', function(e){
    var b = e.target.closest('.del'); if (!b) return; var tr = b.closest('tr');
    if (!confirm('Remove ' + tr.dataset.code + ' from the list?')) return;
    post({ action: 'delete', code: tr.dataset.code }, function(){ tr.remove(); say('Removed', 'ok'); });
  });
})();
</script>
<?php lists_shell_end(); require __DIR__ . '/../../includes/footer.php'; ?>
