<?php
$pageTitle = 'My Report Checklist';
require __DIR__ . '/../includes/functions.php';
require_page_access('tasks');   // not a cataloged page, so everyone gets in; this adds the Notes button
$tasks = task_list();
$cat = [];   // the reports this user can open, to add to the list
try {
    $rows = get_pdo()->query("SELECT p.PageKey, p.DisplayName, p.RelativePath, pp.DisplayName AS ParentName FROM dbo.AppPages p LEFT JOIN dbo.AppPages pp ON pp.PageID = p.ParentPageID
                              WHERE p.IsActive = 1 AND p.RelativePath IS NOT NULL ORDER BY pp.DisplayName, p.DisplayName")->fetchAll();
    foreach ($rows as $r) if (user_can_access_page($r['PageKey'])) $cat[] = $r;
} catch (Throwable $e) { }
require __DIR__ . '/../includes/header.php';
$by = ['Daily' => [], 'Weekly' => [], 'Monthly' => []]; $done = 0;
foreach ($tasks as $t) { $by[$t['Frequency']][] = $t; }
$href = function ($rel) {   // AppPages paths are sometimes stored without the .php (or the closing slash), so point at the file that exists
    $rel = (string)$rel; $fs = realpath(__DIR__ . '/..') . $rel;
    if (preg_match('/\.\w+$/', $rel) || substr($rel, -1) === '/') return BASE_URL . $rel;
    if (is_file($fs . '.php')) return BASE_URL . $rel . '.php';
    if (is_dir($fs)) return BASE_URL . $rel . '/';
    return BASE_URL . $rel;
};
$label = function ($t) { return ($t['ParentName'] ? $t['ParentName'] . ' › ' : '') . ($t['DisplayName'] ?? $t['PageKey']); };
$dows = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
$daySel = function ($f, $cur) use ($dows) {   // the day picker: a weekday for Weekly, a day of the month for Monthly
    $o = '';
    if ($f === 'Weekly') foreach ($dows as $i => $d) $o .= '<option value="' . ($i + 1) . '"' . ((int)($cur ?: 1) === $i + 1 ? ' selected' : '') . '>' . $d . '</option>';
    else for ($i = 1; $i <= 31; $i++) $o .= '<option value="' . $i . '"' . ((int)($cur ?: 1) === $i ? ' selected' : '') . '>' . $i . '</option>';
    return $o;
};
$period = ['Daily' => 'today (weekdays only)', 'Weekly' => 'this week (Monday to Sunday)', 'Monthly' => 'this month'];
?>
<style>
  .ck h2{margin:22px 0 4px;font-size:16px;color:var(--navy,#12233d)} .ck .sub{color:#5b6472;font-size:12px;margin:0 0 6px}
  .ck ul{list-style:none;margin:0;padding:0;max-width:760px} .ck li{display:flex;align-items:center;gap:10px;padding:8px 10px;border-bottom:1px solid #e3e8ef;background:#fff}
  .ck li.done a.lnk{color:#6b7482;text-decoration:line-through} .ck li input[type=checkbox]{width:18px;height:18px;margin:0;cursor:pointer}
  .ck .when{margin-left:auto;font-size:11.5px;color:#5b6472;white-space:nowrap} .ck .x{background:none;border:none;color:#8e2c27;cursor:pointer;font-size:16px;padding:0 4px}
  .ck .empty{color:#5b6472;font-size:13px;padding:8px 10px} .ck .add{margin-top:26px;display:flex;gap:8px;flex-wrap:wrap;align-items:center} .ck .add select{padding:6px 8px}
</style>
<section class="landing ck">
  <h1>My Report Checklist</h1>
  <p class="subtitle">Your daily, weekly and monthly reports. Click Notes for how it works.</p>
  <?php foreach ($by as $f => $list): $n = count($list); $d = count(array_filter($list, function ($t) { return (int)$t['Done']; })); ?>
    <h2><?= h($f) ?> <span class="sub" style="font-weight:400"><?= $n ? "$d of $n done " . h($period[$f]) : '' ?></span></h2>
    <ul>
      <?php foreach ($list as $t): ?>
        <li class="<?= (int)$t['Done'] ? 'done' : '' ?>" data-p="<?= h($t['PageKey']) ?>" data-f="<?= h($f) ?>">
          <input type="checkbox" <?= (int)$t['Done'] ? 'checked' : '' ?> title="Tick or untick by hand">
          <?php if (!empty($t['RelativePath'])): ?><a class="lnk" href="<?= h($href($t['RelativePath'])) ?>"><?= h($label($t)) ?></a><?php else: ?><?= h($t['PageKey']) ?> (no longer in the catalog)<?php endif; ?>
          <?php if ($f !== 'Daily'): ?><label class="dd" style="font-size:12px;color:#5b6472"><?= $f === 'Weekly' ? 'Due' : 'Due on day' ?> <select class="dueSel"><?= $daySel($f, $t['DueDay']) ?></select></label><?php endif; ?>
          <span class="when"><?= $t['LastViewed'] ? 'Last viewed ' . h($t['LastViewed']) : 'Not viewed yet' ?></span>
          <button type="button" class="x" title="Remove from my list">&times;</button>
        </li>
      <?php endforeach; ?>
      <?php if (!$list): ?><li class="empty">Nothing on your <?= h(strtolower($f)) ?> list yet.</li><?php endif; ?>
    </ul>
  <?php endforeach; ?>
  <div class="add">
    <select id="addPage"><option value="">Add a report&hellip;</option>
      <?php foreach ($cat as $r): ?><option value="<?= h($r['PageKey']) ?>"><?= h(($r['ParentName'] ? $r['ParentName'] . ' › ' : '') . $r['DisplayName']) ?></option><?php endforeach; ?></select>
    <select id="addFreq"><option>Daily</option><option>Weekly</option><option>Monthly</option></select>
    <select id="addDayW" style="display:none"><?= $daySel('Weekly', 1) ?></select><select id="addDayM" style="display:none" title="Day of the month"><?= $daySel('Monthly', 1) ?></select>
    <button type="button" class="btn primary" id="addGo">Add</button><span id="addMsg" style="font-size:12.5px;color:#8e2c27"></span>
  </div>
</section>
<script>
(function () {
  function post(d) {
    return fetch('save.php', {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: new URLSearchParams(d).toString()})
      .then(function (r) { return r.json(); }, function () { return {success: false, error: 'Could not reach the server'}; });
  }
  document.querySelectorAll('.ck li[data-p]').forEach(function (li) {
    var d = {page: li.dataset.p, freq: li.dataset.f};
    li.querySelector('input').addEventListener('change', function () { var on = this.checked; post(Object.assign({action: 'toggle', on: on ? '1' : '0'}, d)).then(function (j) { if (j.success) location.reload(); else alert(j.error || 'Not saved'); }); });
    li.querySelector('.x').addEventListener('click', function () { post(Object.assign({action: 'remove'}, d)).then(function (j) { if (j.success) location.reload(); else alert(j.error || 'Not removed'); }); });
  });
  document.querySelectorAll('.dueSel').forEach(function (s) {
    var li = s.closest('li');
    s.addEventListener('change', function () { post({action: 'setday', page: li.dataset.p, freq: li.dataset.f, due: s.value}).then(function (j) { if (j.success) location.reload(); else alert(j.error || 'Not saved'); }); });
  });
  var fq = document.getElementById('addFreq');
  fq.addEventListener('change', function () { document.getElementById('addDayW').style.display = fq.value === 'Weekly' ? '' : 'none'; document.getElementById('addDayM').style.display = fq.value === 'Monthly' ? '' : 'none'; });
  document.getElementById('addGo').addEventListener('click', function () {
    var p = document.getElementById('addPage').value, m = document.getElementById('addMsg'); m.textContent = '';
    if (!p) { m.textContent = 'Choose a report'; return; }
    post({action: 'add', page: p, freq: fq.value, due: fq.value === 'Weekly' ? document.getElementById('addDayW').value : fq.value === 'Monthly' ? document.getElementById('addDayM').value : ''}).then(function (j) { if (j.success) location.reload(); else m.textContent = j.error || 'Not added'; });
  });
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
