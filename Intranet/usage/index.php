<?php
/**
 * Usage report (admins): how often each user opens each page, from dbo.PageHit (sql/138; written by require_page_access()).
 * Group by Section (the top-level area, e.g. Fuel Reporting), User, Page or Day; filter by date range and user.
 */
$pageTitle = 'Usage Report';
require __DIR__ . '/../includes/functions.php';
require_admin();
require_page_access('usage');   // not a cataloged page; this adds the Notes button
$isDate = function ($s) { return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4)); };
$today = date('Y-m-d');
$presets = ['custom' => 'Custom Range', 'today' => 'Today', 'yesterday' => 'Yesterday', 'last7' => 'Last 7 Days', 'last30' => 'Last 30 Days', 'thisweek' => 'This Week', 'thismonth' => 'This Month', 'thisyear' => 'This Year', 'lastyear' => 'Last Year'];
$rng = isset($presets[$_GET['r'] ?? '']) ? $_GET['r'] : ($isDate($_GET['from'] ?? '') ? 'custom' : 'last30');
if ($rng === 'custom') { $to = $isDate($_GET['to'] ?? '') ? $_GET['to'] : $today; $from = $isDate($_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-d', strtotime($to . ' -29 days')); }
elseif ($rng === 'today') { $from = $to = $today; }
elseif ($rng === 'yesterday') { $from = $to = date('Y-m-d', strtotime('-1 day')); }
elseif ($rng === 'last7') { $to = $today; $from = date('Y-m-d', strtotime('-6 days')); }
elseif ($rng === 'thisweek') { $to = $today; $from = date('Y-m-d', strtotime('monday this week')); }
elseif ($rng === 'thismonth') { $to = $today; $from = date('Y-m-01'); }
elseif ($rng === 'thisyear') { $to = $today; $from = date('Y-01-01'); }
elseif ($rng === 'lastyear') { $from = date('Y-01-01', strtotime('-1 year')); $to = date('Y-12-31', strtotime('-1 year')); }
else { $to = $today; $from = date('Y-m-d', strtotime('-29 days')); }
$mo = in_array($_GET['mo'] ?? '', array_map('strval', range(1, 12)), true) ? (int)$_GET['mo'] : 0; $qt = in_array($_GET['qt'] ?? '', ['Q1', 'Q2', 'Q3', 'Q4'], true) ? $_GET['qt'] : '';
if ($mo || $qt) {   // narrow to a month or quarter of the year the range ends in
    $Y = (int)substr($to, 0, 4); $m1 = $mo ?: ((int)substr($qt, 1) - 1) * 3 + 1; $m2 = $mo ?: $m1 + 2;
    $from = sprintf('%04d-%02d-01', $Y, $m1); $to = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $Y, $m2))); $rng = 'custom';
}
if ($from > $to) { $t = $from; $from = $to; $to = $t; }
$uid = (int)($_GET['user'] ?? 0);
$pdo = get_pdo(); $err = ''; $rows = []; $users = [];
try {
    $users = $pdo->query("SELECT UserID, Username, DisplayName FROM dbo.AppUsers ORDER BY COALESCE(NULLIF(DisplayName, ''), Username)")->fetchAll();
    $st = $pdo->prepare("SELECT h.UserID, COALESCE(NULLIF(u.DisplayName, ''), u.Username) AS UserName, h.PageKey, COALESCE(p.DisplayName, h.PageKey) AS Page,
            COALESCE(par.DisplayName, p.DisplayName, h.PageKey) AS Section, CONVERT(varchar(10), h.HitOn, 120) AS Day, COUNT(*) AS Hits, CONVERT(varchar(19), MAX(h.HitOn), 120) AS LastHit
        FROM dbo.PageHit h JOIN dbo.AppUsers u ON u.UserID = h.UserID
        LEFT JOIN dbo.AppPages p ON p.PageKey = h.PageKey LEFT JOIN dbo.AppPages par ON par.PageID = p.ParentPageID
        WHERE h.HitOn >= CAST(:f AS date) AND h.HitOn < DATEADD(DAY, 1, CAST(:t AS date))" . ($uid ? " AND h.UserID = :u" : '') . "
        GROUP BY h.UserID, COALESCE(NULLIF(u.DisplayName, ''), u.Username), h.PageKey, COALESCE(p.DisplayName, h.PageKey), COALESCE(par.DisplayName, p.DisplayName, h.PageKey), CONVERT(varchar(10), h.HitOn, 120)
        ORDER BY MAX(h.HitOn) DESC");
    $bind = [':f' => $from, ':t' => $to]; if ($uid) $bind[':u'] = $uid;
    $st->execute($bind); $rows = $st->fetchAll();
} catch (Throwable $e) {
    $err = 'The usage table could not be read (has sql/138 been run?): ' . safe_err($e);
}
$totHits = array_sum(array_map('intval', array_column($rows, 'Hits')));
$nUsers = count(array_unique(array_column($rows, 'UserID'))); $nPages = count(array_unique(array_column($rows, 'PageKey')));
$sections = array_values(array_unique(array_column($rows, 'Section'))); sort($sections, SORT_NATURAL | SORT_FLAG_CASE);
$fd = function ($s) { $t = strtotime((string)$s); return $t ? date('D, M j, Y', $t) : ''; };
$ft = function ($s) { $t = strtotime((string)$s); return $t ? date('H:i', $t) : ''; };
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/ui.php';
$userOpts = [0 => 'All users'];
foreach ($users as $u) $userOpts[(int)$u['UserID']] = ($u['DisplayName'] !== '' && $u['DisplayName'] !== null) ? $u['DisplayName'] : $u['Username'];
$secOpts = ['' => 'All sections']; foreach ($sections as $sc) $secOpts[$sc] = $sc;
$mn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']; $mOpt = '<option value="">All Months</option>'; foreach ($mn as $i => $nm) $mOpt .= '<option value="' . ($i + 1) . '"' . ($mo === $i + 1 ? ' selected' : '') . '>' . $nm . '</option>';
$qOpt = '<option value="">All Quarters</option>'; foreach (['Q1' => 'Q1 (Jan&ndash;Mar)', 'Q2' => 'Q2 (Apr&ndash;Jun)', 'Q3' => 'Q3 (Jul&ndash;Sep)', 'Q4' => 'Q4 (Oct&ndash;Dec)'] as $k => $l) $qOpt .= '<option value="' . $k . '"' . ($qt === $k ? ' selected' : '') . '>' . $l . '</option>';
$pOpt = ''; foreach ($presets as $k => $l) $pOpt .= '<option value="' . $k . '"' . ($rng === $k ? ' selected' : '') . '>' . h($l) . '</option>';
$clr = "this.form.mo.value=''; this.form.qt.value=''";
echo '<form method="get" id="uForm"><header class="ui-filters"><button type="button" class="filters-toggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button><div class="controls">';
echo '<div class="control-group" id="dateSelectionsGroup"><span class="control-group-label">Date Selections</span><div class="control-group-row"><select name="r" class="month-select" style="width:100%; max-width:none;" onchange="' . $clr . '">' . $pOpt . '</select></div>';
echo '<div class="control-group-row"><div class="date-range-box"><input type="date" class="date-input" name="from" value="' . h($from) . '" onchange="this.form.r.value=\'custom\'; ' . $clr . '"><span class="date-range-sep">to</span><input type="date" class="date-input" name="to" value="' . h($to) . '" onchange="this.form.r.value=\'custom\'; ' . $clr . '"></div></div>';
echo '<div class="control-group-row"><select name="mo" class="month-select" onchange="this.form.qt.value=\'\'">' . $mOpt . '</select><select name="qt" class="month-select" onchange="this.form.mo.value=\'\'">' . $qOpt . '</select></div></div>';
echo '<div class="control-group"><span class="control-group-label">User</span><div class="control-group-row">' . ui_select('user', $userOpts, (string)$uid) . '</div></div>';
echo '<div class="control-group"><span class="control-group-label">Find on this page</span><div class="control-group-row">' . ui_select('', $secOpts, '', 'id="fSec"') . '<input type="text" id="fQ" class="text-input" placeholder="user or page" style="width:170px" autocomplete="off"></div></div>';
echo '</div></header></form>';
echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#uForm select[name], #uForm input[name]"), function (i) { i.addEventListener("change", function () { i.form.submit(); }); });</script>';
if (!function_exists('page_stat_bar')) { function page_stat_bar(array $items): void {   // the standard stat bar (styled by assets/ui-standard.css), same markup as the other reports
    echo '<div class="stat-bar">';
    foreach ($items as $x) echo '<div class="stat"><div class="k">' . h((string)$x[0]) . '</div><div class="v' . (!empty($x[2]['flag']) ? ' flag' : '') . '">' . h((string)$x[1]) . '</div></div>';
    echo '</div>';
} }
page_stat_bar([['Page opens', number_format($totHits)], ['Users', $nUsers], ['Pages', $nPages]]);
?>
<style>
  main.page{max-width:none !important; width:100%; box-sizing:border-box; padding:0 !important;}
  main.page > header.ui-filters, main.page > form > header.ui-filters{margin-left:0 !important; margin-right:0 !important;}
  main.page .ui-stats{margin-left:0 !important; margin-right:0 !important;}
  .us .gb{display:flex;gap:8px;align-items:center;margin:0 0 8px}
  .us .seg{display:inline-flex;border:1px solid #12233d;border-radius:5px;overflow:hidden}.us .seg button{padding:6px 12px;border:0;background:#fff;color:#12233d;cursor:pointer;font-size:13px}
  .us .seg button.active{background:#12233d;color:#fff}.us .seg .ord{display:inline-block;min-width:15px;margin-left:5px;border-radius:8px;background:#fff;color:#12233d;font-size:11px;text-align:center}
  .us .gb .plain{padding:6px 12px;border-radius:5px;border:1px solid #12233d;background:#12233d;color:#fff;cursor:pointer;font-size:13px}
  .us th.n,.us td.n{text-align:right}.us tr.grp td{background:#eef0f4;font-weight:700;cursor:pointer}.us tr.grp .m{font-weight:400;color:#5b6472}
  .us th{cursor:pointer}.us .car{display:inline-block;width:14px}.us .muted{color:#5b6472}
</style>
<section class="us">
  <?php if ($err): ?><p style="color:#8e2c27"><?= h($err) ?></p><?php endif; ?>
  <div class="gb" style="padding:10px 16px 0"><span class="seg" id="grpSeg"></span><button type="button" class="plain" id="grpClear" hidden>No grouping</button><button type="button" class="plain" id="grpAll" hidden>Expand all</button></div>
  <div class="table-scroll table-fill" data-fit-below><table class="report-table dt" id="uTbl">
    <thead><tr><th>Section</th><th>Page</th><th>User</th><th>Day</th><th class="n">Opens</th><th>Last opened</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr data-g="<?= h(json_encode(['section' => (string)$r['Section'], 'user' => (string)$r['UserName'], 'page' => (string)$r['Page'], 'day' => $fd($r['Day'])])) ?>" data-hits="<?= (int)$r['Hits'] ?>" data-sec="<?= h((string)$r['Section']) ?>" data-day="<?= h($r['Day']) ?>" data-q="<?= h(strtolower($r['UserName'] . ' ' . $r['Page'] . ' ' . $r['Section'])) ?>">
        <td><?= h($r['Section']) ?></td><td><?= h($r['Page']) ?></td><td><?= h($r['UserName']) ?></td><td data-v="<?= h($r['Day']) ?>"><?= h($fd($r['Day'])) ?></td><td class="n" data-v="<?= (int)$r['Hits'] ?>"><?= (int)$r['Hits'] ?></td><td data-v="<?= h($r['LastHit']) ?>"><?= h($fd($r['LastHit'])) ?> <span class="muted"><?= h($ft($r['LastHit'])) ?></span></td></tr>
    <?php endforeach; if (!$rows): ?><tr><td colspan="6" class="muted">No page opens in this range.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</section>
<script>
(function () {
  var $ = function (i) { return document.getElementById(i); }, body = $('uTbl').tBodies[0];
  var LEVELS = [['section', 'Section'], ['user', 'User'], ['page', 'Page'], ['day', 'Day']];
  var levels = ['user', 'section', 'page'], open = {}, sortCol = 5, sortDir = 'desc';
  var items = Array.prototype.slice.call(body.querySelectorAll('tr[data-g]')).map(function (r) { return {r: r, g: JSON.parse(r.dataset.g)}; });
  function esc(t) { return String(t).replace(/[&<>"]/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]; }); }
  function keep(r) { var s = $('fSec').value, q = $('fQ').value.trim().toLowerCase(); return (!s || r.dataset.sec === s) && (!q || r.dataset.q.indexOf(q) >= 0); }
  function hits(list) { return list.reduce(function (a, x) { return a + (parseInt(x.r.dataset.hits, 10) || 0); }, 0); }
  function cellVal(x) { var c = x.r.cells[sortCol], v = c.dataset.v !== undefined ? c.dataset.v : c.textContent.trim(); return sortCol === 4 ? parseFloat(v) || 0 : v; }
  function cmp(a, b) { var x = cellVal(a), y = cellVal(b), r = typeof x === 'number' ? x - y : String(x).localeCompare(String(y), undefined, {numeric: true}); return sortDir === 'asc' ? r : -r; }
  function render() {
    var list = items.filter(function (x) { return keep(x.r); }).sort(cmp), out = [];
    function walk(arr, d, path) {
      if (d >= levels.length) { arr.forEach(function (x) { out.push(x.r); x.r.hidden = false; }); return; }
      var k = levels[d], map = {}, order = [];
      arr.forEach(function (x) { var v = x.g[k]; if (!map[v]) { map[v] = []; order.push(v); } map[v].push(x); });
      order.sort(function (a, b) { return k === 'day' ? 0 : hits(map[b]) - hits(map[a]); });
      order.forEach(function (v) {
        var p = path + '\u0001' + v, isOpen = !!open[p], tr = document.createElement('tr');
        tr.className = 'grp'; tr.dataset.p = p;
        tr.innerHTML = '<td colspan="6" style="padding-left:' + (8 + d * 22) + 'px"><span class="car">' + (isOpen ? '▾' : '▸') + '</span> ' + esc(v) + ' <span class="m">&middot; ' + hits(map[v]) + ' opens</span></td>';
        out.push(tr);
        if (isOpen) walk(map[v], d + 1, p);
      });
    }
    items.forEach(function (x) { x.r.hidden = true; });
    walk(list, 0, '');
    Array.prototype.slice.call(body.querySelectorAll('tr.grp')).forEach(function (g) { g.remove(); });
    out.forEach(function (r) { body.appendChild(r); });
    $('grpClear').hidden = $('grpAll').hidden = !levels.length;
    Array.prototype.forEach.call($('grpSeg').children, function (b) { var i = levels.indexOf(b.dataset.k), o = b.querySelector('.ord'); b.classList.toggle('active', i >= 0); o.textContent = i >= 0 ? i + 1 : ''; o.hidden = i < 0; });
  }
  LEVELS.forEach(function (l) { var b = document.createElement('button'); b.type = 'button'; b.dataset.k = l[0]; b.innerHTML = esc(l[1]) + '<span class="ord" hidden></span>'; $('grpSeg').appendChild(b); });
  $('grpSeg').addEventListener('click', function (e) { var b = e.target.closest('button'); if (!b) return; var i = levels.indexOf(b.dataset.k); if (i >= 0) levels.splice(i, 1); else levels.push(b.dataset.k); open = {}; render(); });
  $('grpClear').addEventListener('click', function () { levels = []; open = {}; render(); });
  $('grpAll').addEventListener('click', function () { var any = Array.prototype.some.call(body.querySelectorAll('tr.grp'), function (g) { return !open[g.dataset.p]; }); if (any) { (function expand(arr, d, path) { if (d >= levels.length) return; var k = levels[d], seen = {}; arr.forEach(function (x) { var v = x.g[k]; if (seen[v]) return; seen[v] = 1; var p = path + '\u0001' + v; open[p] = true; expand(arr.filter(function (y) { return y.g[k] === v; }), d + 1, p); }); })(items.filter(function (x) { return keep(x.r); }), 0, ''); } else open = {}; render(); });
  body.addEventListener('click', function (e) { var g = e.target.closest('tr.grp'); if (!g) return; var p = g.dataset.p; open[p] = !open[p]; if (!open[p]) Object.keys(open).forEach(function (k) { if (k.indexOf(p + '\u0001') === 0) delete open[k]; }); render(); });
  $('uTbl').tHead.addEventListener('click', function (e) { var th = e.target.closest('th'); if (!th) return; var i = th.cellIndex; sortDir = (sortCol === i && sortDir === 'asc') ? 'desc' : 'asc'; sortCol = i; render(); });
  ['fSec', 'fQ'].forEach(function (id) { $(id).addEventListener('input', render); $(id).addEventListener('change', render); });
  render();
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
