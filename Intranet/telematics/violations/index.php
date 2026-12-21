<?php
/**
 * Violations -- hours-of-service violations and warnings from dbo.vPSViolation (Platform Science): actual and probable (an estimate while a tablet was out of coverage).
 * Withdrawn ones (Deleted = 1) are left out. Not an official HOS record. Until Platform Science switches the stream on the view is empty: "No data yet".
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('telematics-violations');
require_once __DIR__ . '/../../includes/fuel-table.php';

[$from, $to, $rng, $mo, $qt] = ft_range('last30');   // the same Date Selections as the other reports
$rows = []; $seen = []; $err = null; $viewOk = false; $capped = false; $CAP = 3000;
try {
    $pdo = get_pdo();
    $viewOk = (bool)$pdo->query("SELECT OBJECT_ID('dbo.vPSViolation', 'V')")->fetchColumn();
    if ($viewOk) {
        $st = $pdo->prepare("SELECT TOP " . ($CAP + 1) . " DriverUsername AS u, DriverFirstName AS fn, DriverLastName AS ln, ViolationLabel AS lbl, IsWarning AS wn, IsProbable AS pr, IsOpen AS op,
                    CONVERT(varchar(19), StartLocal, 120) AS s, CONVERT(varchar(19), EndLocal, 120) AS e, DrivingTime AS dt
                FROM dbo.vPSViolation WHERE Deleted = 0 AND StartLocal >= :a AND StartLocal < DATEADD(day, 1, :b) ORDER BY StartLocal DESC");
        $st->execute([':a' => $from, ':b' => $to]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (preg_match('/eld\s*test/i', $r['fn'] . ' ' . $r['ln'] . ' ' . $r['u'])) continue;
            // the same violation can sit in the feed several times (re-sent updates); show it once
            $dk = trim((string)$r['u']) . '|' . (string)$r['lbl'] . '|' . (int)$r['wn'] . '|' . (int)$r['pr'] . '|' . $r['s'];
            if (isset($seen[$dk])) { $i = $seen[$dk]; if ((string)$r['e'] > (string)$rows[$i]['e']) { $rows[$i]['e'] = $r['e']; $rows[$i]['dt'] = (string)$r['dt']; } continue; }
            if (count($rows) >= $CAP) { $capped = true; break; }
            $seen[$dk] = count($rows);
            $rows[] = ['u' => trim((string)$r['u']), 'name' => trim(trim((string)$r['ln']) . ', ' . trim((string)$r['fn']), ' ,'), 'lbl' => (string)$r['lbl'], 'wn' => (int)$r['wn'], 'pr' => (int)$r['pr'], 'op' => (int)$r['op'], 's' => $r['s'], 'e' => $r['e'], 'dt' => (string)$r['dt']];
        }
    }
} catch (Throwable $e) { $err = safe_err($e); }
$breadcrumb = '<a href="' . BASE_URL . '/telematics/">Telematics Reports</a> / Violations';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Violations</title>
<?php require __DIR__ . '/../../maintenance/_style.php'; ?>
<?php require __DIR__ . '/../_filters.php'; ?>
<style>
  .stat-bar{display:flex; gap:0; background:#efece2; border-bottom:1px solid var(--line, #d7d2c3); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; overflow-x:auto;}
  .stat{padding:6.75px 18px; border-right:1px solid var(--line, #d7d2c3); flex-shrink:0; min-width:110px;}
  .stat .k{font-size:9.5px; text-transform:uppercase; letter-spacing:.07em; color:var(--muted, #6b7686);}
  .stat .v{font-size:16px; font-weight:700; color:var(--navy, #12233d); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  .table-wrap{padding:0 16px 24px;} td,th{text-align:left;} td.n,th.n{text-align:right; font-variant-numeric:tabular-nums;}
  th[data-k]{cursor:pointer; user-select:none;} th.sorted::after{content:' \25B2'; font-size:9px;} th.sorted.desc::after{content:' \25BC';}
  .sp{display:inline-block; font-size:11px; font-weight:600; padding:1px 10px; border-radius:10px; background:#f8dcd8; color:#b3261e;}
  .sp.w{background:#fdf0d3; color:#8a5a00;} .sp.p{background:#fff; color:#b3261e; border:1px dashed #b3261e;} .sp.w.p{color:#8a5a00; border-color:#8a5a00;}
  tr.pr td{color:#6b7380;} .btn{padding:5px 12px; border:1px solid #c5ccd6; background:#fff; border-radius:6px; font-size:12px; cursor:pointer;}
  .noteline{margin:10px 16px; font-size:12px; color:var(--muted);} a.dl{color:inherit; text-decoration:underline dotted;}
</style>
</head>
<body>
<div id="app">
  <div class="topbar"><a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a><nav class="breadcrumb"><?= $breadcrumb ?></nav></div>
  <header id="reportHeader">
    <button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button>
    <form method="get" class="controls" id="f">
      <?= ft_date_group($from, $to, $rng, $mo, $qt) ?>
      <div class="control-group"><span class="control-group-label">Violation</span><div class="control-group-row"><select id="fType" class="unit-select"><option value="">All</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Show</span><div class="control-group-row"><select id="fKind" class="unit-select"><option value="">Violations and warnings</option><option value="v">Violations only</option><option value="w">Warnings only</option><option value="open">Open only</option><option value="actual">Actual only (no probable)</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Search</span><div class="control-group-row"><input type="text" id="fQ" class="text-input" style="width:150px" placeholder="driver"></div></div>
    </form>
  </header>
  <div class="stat-bar" id="stats"></div>
  <div class="body"><div class="table-wrap">
  <?php if ($err): ?><div class="load-error"><strong>Couldn't load Violations.</strong><br><?= h($err) ?></div>
  <?php elseif (!$viewOk): ?><div class="empty-state">No data yet. Platform Science has not switched the violations stream on.</div>
  <?php elseif (!$rows): ?><div class="empty-state">No violations or warnings from <?= h($from) ?> to <?= h($to) ?>.</div>
  <?php else: ?>
    <?php if ($capped): ?><div class="muted small" style="padding:8px 0">Showing the newest <?= $CAP ?>; choose a shorter period to see the rest.</div><?php endif; ?>
    <table id="tbl"><thead><tr><th data-k="s">Start</th><th data-k="e">End</th><th data-k="name">Driver</th><th data-k="lbl">Violation</th><th data-k="kind">Kind</th><th data-k="op">Open</th><th data-k="dt" class="n" title="Driving done while in violation">Driving in violation</th></tr></thead><tbody></tbody></table>
    <div class="empty-state" id="empty" style="display:none">Nothing matches.</div>
  <?php endif; ?>
  </div>
</div>
<script>
(function () {
  "use strict";
<?php readfile(__DIR__ . '/../../maintenance/_common.js'); ?>

  var ALL = <?= json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  var $ = function (id) { return document.getElementById(id); };
  document.querySelectorAll('#f select[name=r], #f select[name=mo], #f select[name=qt], #f input[type=date]').forEach(function (i) { i.addEventListener('change', function () { i.form.submit(); }); });
  if (!$('tbl')) return;
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  ALL.forEach(function (r) { r.kind = (r.wn ? 'Warning' : 'Violation') + (r.pr ? ' (probable)' : ''); });
  var seen = {}; ALL.forEach(function (r) { seen[r.lbl] = 1; }); Object.keys(seen).sort().forEach(function (v) { var o = document.createElement('option'); o.value = o.textContent = v; $('fType').appendChild(o); });
  var sortKey = 's', sortDir = -1, view = [];
  function render() {
    var ty = $('fType').value, k = $('fKind').value, q = $('fQ').value.trim().toLowerCase();
    view = ALL.filter(function (r) {
      if (ty && r.lbl !== ty) return false;
      if (k === 'v' && r.wn) return false; if (k === 'w' && !r.wn) return false; if (k === 'open' && !r.op) return false; if (k === 'actual' && r.pr) return false;
      return !q || (r.name + ' ' + r.u).toLowerCase().indexOf(q) >= 0;
    });
    view.sort(function (a, b) { var x = a[sortKey], y = b[sortKey]; if (x == null || x === '') return 1; if (y == null || y === '') return -1; return (typeof x === 'number' ? x - y : String(x).localeCompare(String(y), undefined, {numeric: true})) * sortDir; });
    var nv = 0, nw = 0, np = 0, no = 0, dr = {}; view.forEach(function (r) { if (r.wn) nw++; else nv++; if (r.pr) np++; if (r.op) no++; dr[r.u] = 1; });
    $('stats').innerHTML = '<div class="stat"><div class="k">Violations</div><div class="v">' + nv + '</div></div><div class="stat"><div class="k">Warnings</div><div class="v">' + nw + '</div></div><div class="stat"><div class="k">Probable</div><div class="v">' + np + '</div></div><div class="stat"><div class="k">Open</div><div class="v">' + no + '</div></div><div class="stat"><div class="k">Drivers</div><div class="v">' + Object.keys(dr).length + '</div></div>';
    $('tbl').tBodies[0].innerHTML = view.map(function (r) {
      return '<tr' + (r.pr ? ' class="pr"' : '') + '><td class="nw">' + esc((r.s || '').slice(0, 16)) + '</td><td class="nw">' + (r.e ? esc(r.e.slice(0, 16)) : '') + '</td><td><a class="dl" href="../driver-log/?driver%5B%5D=' + encodeURIComponent(r.u) + '&from=' + esc((r.s || '').slice(0, 10)) + '&to=' + esc((r.s || '').slice(0, 10)) + '" title="Open the driver log for that day">' + esc(r.name) + '</a></td><td>' + esc(r.lbl) + '</td><td><span class="sp' + (r.wn ? ' w' : '') + (r.pr ? ' p' : '') + '">' + esc(r.kind) + '</span></td><td>' + (r.op ? 'Open' : '') + '</td><td class="n">' + esc(r.dt) + '</td></tr>';
    }).join('');
    $('empty').style.display = view.length ? 'none' : 'block';
    document.querySelectorAll('#tbl th[data-k]').forEach(function (th) { th.classList.toggle('sorted', th.dataset.k === sortKey); th.classList.toggle('desc', th.dataset.k === sortKey && sortDir < 0); });
  }
  document.querySelectorAll('#tbl th[data-k]').forEach(function (th) { th.addEventListener('click', function () { if (sortKey === th.dataset.k) sortDir = -sortDir; else { sortKey = th.dataset.k; sortDir = 1; } render(); }); });
  ['fType', 'fKind'].forEach(function (i) { $(i).addEventListener('change', render); }); $('fQ').addEventListener('input', render);
  render();
})();
</script>
</body>
</html>
