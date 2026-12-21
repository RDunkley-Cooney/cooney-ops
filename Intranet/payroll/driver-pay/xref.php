<?php
// Payroll > Driver Pay Employee Cross-Reference: which Paymate employee is which workbook driver (dbo.PayrollEmployeeXref, TKEAST / TKWEST).
// Lists employees with no workbook name or not found in Driver Assets; edit Workbook, Workbook name, Active and Notes. Saving sets MatchMethod = 'Manual' (the import never overwrites that).
// Read with report_ro; saved through xref-save.php (fuel_editor, granted by sql/154).
$pageTitle = 'Driver Pay Employee Cross-Reference';
require __DIR__ . '/../../includes/functions.php';
require_page_access('payroll-driver-pay-xref');
$pdo = get_pdo();
$err = ''; $rows = []; $names = [];
try {
    foreach ($pdo->query("SELECT EmpCode, EmployeeName, Dept, Workbook, WorkbookName, TMWDriverID, PNetDriverID, DriverAssetMatch, MatchMethod, Active, Notes FROM dbo.PayrollEmployeeXref WHERE Dept IN ('TKEAST', 'TKWEST') ORDER BY EmployeeName")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = ['emp' => trim((string)$r['EmpCode']), 'name' => trim((string)$r['EmployeeName']), 'dept' => trim((string)$r['Dept']), 'wb' => trim((string)$r['Workbook']), 'wn' => trim((string)$r['WorkbookName']),
            'tmw' => trim((string)$r['TMWDriverID']), 'pn' => trim((string)$r['PNetDriverID']), 'match' => (int)$r['DriverAssetMatch'], 'how' => trim((string)$r['MatchMethod']), 'active' => $r['Active'] === null ? 1 : (int)$r['Active'], 'notes' => (string)$r['Notes']];
    }
    // workbook names that no employee is linked to yet (suggestions for the Workbook name box)
    foreach ($pdo->query("SELECT DISTINCT S.Workbook, S.DriverName FROM dbo.DriverPaySettlement S WHERE NOT EXISTS (SELECT 1 FROM dbo.PayrollEmployeeXref X WHERE X.Workbook = S.Workbook AND X.WorkbookName = S.DriverName) ORDER BY S.DriverName")->fetchAll(PDO::FETCH_ASSOC) as $n) {
        $names[] = ['wb' => trim((string)$n['Workbook']), 'n' => trim((string)$n['DriverName'])];
    }
} catch (Throwable $e) { $err = safe_err($e); }
$canEdit = user_can_access_page('payroll-driver-pay-xref');
$breadcrumb = '<a href="' . BASE_URL . '/payroll/">Payroll</a> / Driver Pay Employee Cross-Reference';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Driver Pay Employee Cross-Reference</title>
<?php require __DIR__ . '/../../maintenance/_style.php'; ?>
<?php require __DIR__ . '/../../telematics/_filters.php'; ?>
<style>
  .table-wrap{padding:0 16px 24px;} td,th{text-align:left;}
  th[data-k]{cursor:pointer; user-select:none;} th.sorted::after{content:' \25B2'; font-size:9px;} th.sorted.desc::after{content:' \25BC';}
  .btn{padding:5px 12px; border:1px solid #c5ccd6; background:#fff; border-radius:6px; font-size:12px; cursor:pointer;}
  .sp{display:inline-block; font-size:11px; font-weight:600; padding:1px 10px; border-radius:10px; background:#e6e8ec; color:#5b6472;} .sp.ok{background:#dcefe3; color:#1f6b3a;} .sp.bad{background:#fbe3e1; color:#a3231d;}
  td input[type=text], td select{font-size:12px; padding:3px 6px; border:1px solid #c5ccd6; border-radius:5px; background:#fff;} td input.wn{width:190px;} td input.nt{width:200px;}
  tr.saved td{background:#eef7f0;} .msg{font-size:12px; margin-left:8px;} .msg.bad{color:#b3261e;} .tw{font-size:12px; color:var(--muted); margin-top:6px;}
</style>
</head>
<body>
<div id="app">
  <div class="topbar"><a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a><nav class="breadcrumb"><?= $breadcrumb ?></nav></div>
  <header id="reportHeader">
    <button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button>
    <div class="controls">
      <div class="control-group"><span class="control-group-label">Show</span><div class="control-group-row"><select id="fShow" class="unit-select"><option value="attn">Needs attention</option><option value="">Everyone</option><option value="noname">No workbook name</option><option value="nomatch">Not in Driver Assets</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Department</span><div class="control-group-row"><select id="fDept" class="unit-select"><option value="">All</option><option>TKEAST</option><option>TKWEST</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Search</span><div class="control-group-row"><input type="text" id="fQ" class="text-input" style="width:170px" placeholder="name, employee #"></div></div>
    </div>
  </header>
  <div class="stat-bar" id="stats"></div>
  <div class="body"><div class="table-wrap">
  <?php if ($err): ?><div class="load-error"><strong>Couldn't load the cross-reference.</strong><br><?= h($err) ?></div>
  <?php else: ?>
    <table id="tbl"><thead><tr><th data-k="emp">Employee #</th><th data-k="name">Paymate name</th><th data-k="dept">Dept</th><th data-k="wb">Workbook</th><th data-k="wn">Workbook name</th><th data-k="tmw">TMW driver</th><th data-k="match">Driver Assets</th><th data-k="how">Matched by</th><th>Active</th><th data-k="notes">Notes</th><th></th></tr></thead><tbody></tbody></table>
    <div class="empty-state" id="empty" style="display:none">Nothing to show.</div>
    <datalist id="wnList"></datalist>
    <div class="tw">Type the name exactly as it is on the workbook (the box suggests names not linked yet). Saving marks the row Manual, which the import never overwrites. The workbooks carry names only, so this table links them to Paymate employees.</div>
  <?php endif; ?>
  </div></div>
</div>
<script>
(function () {
  "use strict";
<?php readfile(__DIR__ . '/../../maintenance/_common.js'); ?>

  var ALL = <?= json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  var NAMES = <?= json_encode($names, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  var CAN = <?= $canEdit ? 'true' : 'false' ?>;
  var $ = function (id) { return document.getElementById(id); };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  if (!$('tbl')) return;
  var sortKey = 'name', sortDir = 1, view = [];
  $('wnList').innerHTML = NAMES.map(function (n) { return '<option value="' + esc(n.n) + '">' + esc(n.wb) + '</option>'; }).join('');
  function render() {
    var sh = $('fShow').value, dp = $('fDept').value, q = $('fQ').value.trim().toLowerCase();
    view = ALL.filter(function (r) {
      if (sh === 'attn' && !(r.wn === '' || !r.match)) return false; if (sh === 'noname' && r.wn !== '') return false; if (sh === 'nomatch' && r.match) return false;
      if (dp && r.dept !== dp) return false; return !q || (r.name + ' ' + r.emp + ' ' + r.wn + ' ' + r.tmw).toLowerCase().indexOf(q) >= 0;
    });
    view.sort(function (a, b) { var x = a[sortKey], y = b[sortKey]; return (typeof x === 'number' ? x - y : String(x == null ? '' : x).localeCompare(String(y == null ? '' : y), undefined, {numeric: true})) * sortDir; });
    var nn = 0, nm = 0; ALL.forEach(function (r) { if (r.wn === '') nn++; if (!r.match) nm++; });
    $('stats').innerHTML = '<div class="stat"><span class="k">Employees</span><span class="v">' + ALL.length + '</span></div><div class="stat"><span class="k">No workbook name</span><span class="v' + (nn ? ' flag' : '') + '">' + nn + '</span></div><div class="stat"><span class="k">Not in Driver Assets</span><span class="v' + (nm ? ' flag' : '') + '">' + nm + '</span></div><div class="stat"><span class="k">Showing</span><span class="v">' + view.length + '</span></div>';
    $('tbl').tBodies[0].innerHTML = view.map(function (r, i) {
      var ro = CAN ? '' : ' disabled';
      return '<tr data-i="' + i + '"><td>' + esc(r.emp) + '</td><td>' + esc(r.name) + '</td><td>' + esc(r.dept) + '</td>' +
        '<td><select class="wb"' + ro + '><option value=""></option><option' + (r.wb === 'DRI' ? ' selected' : '') + '>DRI</option><option' + (r.wb === 'WEST' ? ' selected' : '') + '>WEST</option></select></td>' +
        '<td><input type="text" class="wn" list="wnList" value="' + esc(r.wn) + '"' + ro + '></td><td>' + esc(r.tmw) + '</td>' +
        '<td><span class="sp ' + (r.match ? 'ok' : 'bad') + '">' + (r.match ? 'Found' : 'Not found') + '</span></td><td>' + esc(r.how) + '</td>' +
        '<td><input type="checkbox" class="ac"' + (r.active ? ' checked' : '') + ro + '></td><td><input type="text" class="nt" maxlength="200" value="' + esc(r.notes) + '"' + ro + '></td>' +
        '<td>' + (CAN ? '<button type="button" class="btn sv">Save</button><span class="msg"></span>' : '') + '</td></tr>';
    }).join('');
    $('empty').style.display = view.length ? 'none' : 'block';
    document.querySelectorAll('#tbl th[data-k]').forEach(function (th) { th.classList.toggle('sorted', th.dataset.k === sortKey); th.classList.toggle('desc', th.dataset.k === sortKey && sortDir < 0); });
  }
  $('tbl').tBodies[0].addEventListener('click', function (e) {
    var b = e.target.closest('button.sv'); if (!b) return;
    var tr = b.closest('tr'), r = view[+tr.dataset.i], msg = tr.querySelector('.msg');
    var wb = tr.querySelector('.wb').value, wn = tr.querySelector('.wn').value.trim();
    if ((wb === '') !== (wn === '')) { msg.className = 'msg bad'; msg.textContent = 'Set both the workbook and the name, or neither.'; return; }
    var fd = new FormData(); fd.append('emp', r.emp); fd.append('workbook', wb); fd.append('name', wn); fd.append('active', tr.querySelector('.ac').checked ? '1' : '0'); fd.append('notes', tr.querySelector('.nt').value.trim());
    b.disabled = true; msg.className = 'msg'; msg.textContent = 'Saving...';
    fetch('xref-save.php', {method: 'POST', body: fd, credentials: 'same-origin'}).then(function (x) { return x.json(); }).then(function (j) {
      b.disabled = false;
      if (!j.success) { msg.className = 'msg bad'; msg.textContent = j.error || 'Not saved'; return; }
      r.wb = wb; r.wn = wn; r.active = tr.querySelector('.ac').checked ? 1 : 0; r.notes = tr.querySelector('.nt').value.trim(); r.how = 'Manual';
      tr.classList.add('saved'); msg.textContent = 'Saved';
    }).catch(function () { b.disabled = false; msg.className = 'msg bad'; msg.textContent = 'Not saved (connection)'; });
  });
  document.querySelectorAll('#tbl th[data-k]').forEach(function (th) { th.addEventListener('click', function () { if (sortKey === th.dataset.k) sortDir = -sortDir; else { sortKey = th.dataset.k; sortDir = 1; } render(); }); });
  ['fShow', 'fDept'].forEach(function (id) { $(id).addEventListener('change', render); }); $('fQ').addEventListener('input', render);
  render();
})();
</script>
</body>
</html>
