<?php
/**
 * Recruiting: drivers hired and drivers who left, this year against last, with why they left (Terminated / Resigned / Retired / Other)
 * and the active drivers who are 65 or older ("ready to retire"). Source: the Drivers list, dbo.DriverAssetInfo (Hire Date, Last Day, Birthdate,
 * Terminal, Type, and LeaveReason from sql/181). Read only; the reason is set on Lists > Drivers ("Left because").
 */
$pageTitle = 'Recruiting';
require __DIR__ . '/../includes/functions.php';
require_page_access('recruiting');
$RETIRE_AGE = 65; $NEAR_AGE = 60;
$today = new DateTime('today'); $curY = (int)$today->format('Y');
$year = (int)($_GET['y'] ?? $curY); if ($year < $curY - 8 || $year > $curY) $year = $curY;
$py = $year - 1; $term = trim((string)($_GET['t'] ?? '')); $type = trim((string)($_GET['ty'] ?? ''));
$err = ''; $rows = []; $termOpts = []; $typeOpts = []; $noReason = false;
try {
    $pdo = get_pdo();
    $sel = "SELECT LTRIM(RTRIM([Emp #])) AS Emp, Driver, ISNULL(LTRIM(RTRIM(Terminal)), '') AS Terminal, ISNULL(LTRIM(RTRIM([Type])), '') AS DType, CONVERT(varchar(10), Birthdate, 23) AS Birth, CONVERT(varchar(10), [Hire Date], 23) AS Hire, CONVERT(varchar(10), [Last Day], 23) AS LastDay, ISNULL(Comments, '') AS Comments";
    try { $all = $pdo->query($sel . ", ISNULL(LeaveReason, '') AS Reason FROM dbo.DriverAssetInfo")->fetchAll(PDO::FETCH_ASSOC); }
    catch (Throwable $e1) { $noReason = true; $all = $pdo->query($sel . ", '' AS Reason FROM dbo.DriverAssetInfo")->fetchAll(PDO::FETCH_ASSOC); }
    foreach ($all as $r) { if ($r['Terminal'] !== '') $termOpts[$r['Terminal']] = $r['Terminal']; if ($r['DType'] !== '') $typeOpts[$r['DType']] = $r['DType']; }
    ksort($termOpts, SORT_NATURAL | SORT_FLAG_CASE); ksort($typeOpts, SORT_NATURAL | SORT_FLAG_CASE);
    foreach ($all as $r) {
        if ($term !== '' && strcasecmp($r['Terminal'], $term) !== 0) continue;
        if ($type !== '' && strcasecmp($r['DType'], $type) !== 0) continue;
        $r['Age'] = $r['Birth'] ? (int)(new DateTime($r['Birth']))->diff($today)->y : null;
        $r['Active'] = !$r['LastDay'] || $r['LastDay'] > $today->format('Y-m-d');
        $rows[] = $r;
    }
} catch (Throwable $e) { $err = safe_err($e); }

// Year windows: the selected year to today (or the whole year when it is over), and the year before up to the same day, plus the whole of that year
$endY = $year === $curY ? $today->format('m-d') : '12-31';
$A = ["$year-01-01", "$year-$endY"]; $B = ["$py-01-01", "$py-$endY"]; $Bfull = ["$py-01-01", "$py-12-31"];
$in = function ($d, $w) { return $d !== null && $d !== '' && $d >= $w[0] && $d <= $w[1]; };
$reasons = ['Terminated', 'Resigned', 'Retired', 'Other', ''];   // '' = not set yet
$count = function ($field, $w, $reason = null) use ($rows, $in) { $n = 0; foreach ($rows as $r) { if (!$in($r[$field], $w)) continue; if ($field === 'LastDay' && !$r['Active'] && false) continue; if ($reason !== null && $r['Reason'] !== $reason) continue; $n++; } return $n; };
$hA = $count('Hire', $A); $hB = $count('Hire', $B); $hBf = $count('Hire', $Bfull);
$lA = $count('LastDay', $A); $lB = $count('LastDay', $B); $lBf = $count('LastDay', $Bfull);
$active = array_filter($rows, function ($r) { return $r['Active']; });
$ready = array_values(array_filter($active, function ($r) use ($RETIRE_AGE) { return $r['Age'] !== null && $r['Age'] >= $RETIRE_AGE; }));
$near = array_filter($active, function ($r) use ($RETIRE_AGE, $NEAR_AGE) { return $r['Age'] !== null && $r['Age'] >= $NEAR_AGE && $r['Age'] < $RETIRE_AGE; });
usort($ready, function ($a, $b) { return ($b['Age'] <=> $a['Age']); });
$noBirth = count(array_filter($active, function ($r) { return $r['Age'] === null; }));
$hiredList = array_values(array_filter($rows, function ($r) use ($in, $A) { return $in($r['Hire'], $A); })); usort($hiredList, function ($a, $b) { return strcmp($b['Hire'], $a['Hire']); });
$leftList = array_values(array_filter($rows, function ($r) use ($in, $A) { return $in($r['LastDay'], $A); })); usort($leftList, function ($a, $b) { return strcmp($b['LastDay'], $a['LastDay']); });
$monthly = function ($field, $y) use ($rows) { $m = array_fill(1, 12, 0); foreach ($rows as $r) { $d = $r[$field]; if ($d && (int)substr($d, 0, 4) === $y) $m[(int)substr($d, 5, 2)]++; } return $m; };
$yLab = function ($w) use ($year, $curY) { return $w; };
$net = $hA - $lA;
$fmtD = function ($d) { $t = strtotime((string)$d); return $t ? date('M j, Y', $t) : ''; };
$years = function ($r) use ($today) { if (!$r['Hire']) return ''; $e = $r['LastDay'] && $r['LastDay'] <= $today->format('Y-m-d') ? new DateTime($r['LastDay']) : $today; return number_format((new DateTime($r['Hire']))->diff($e)->days / 365.25, 1); };
$breadcrumb = 'Recruiting';
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/ui.php';
$yOpts = []; for ($y = $curY; $y >= $curY - 8; $y--) $yOpts[$y] = (string)$y;
ui_filters([['Year', ui_select('y', $yOpts, (string)$year)], ['Terminal', ui_select('t', ['' => 'All'] + $termOpts, $term)], ['Driver Type', ui_select('ty', ['' => 'All'] + $typeOpts, $type)]], ['form' => 'rcForm', 'method' => 'get', 'autosubmit' => true]);
if (!function_exists('page_stat_bar')) { function page_stat_bar(array $items): void {   // the standard stat bar (styled by assets/ui-standard.css), same markup as the other reports
    echo '<div class="stat-bar">';
    foreach ($items as $x) echo '<div class="stat"><div class="k">' . h((string)$x[0]) . '</div><div class="v' . (!empty($x[2]['flag']) ? ' flag' : '') . '">' . h((string)$x[1]) . '</div></div>';
    echo '</div>';
} }
page_stat_bar([['Active drivers', count($active)], ["Hired $year" . ($year === $curY ? ' (YTD)' : ''), $hA], ["Hired $py (same period)", $hB], ["Left $year" . ($year === $curY ? ' (YTD)' : ''), $lA], ["Left $py (same period)", $lB], ['Net ' . $year, ($net > 0 ? '+' : '') . $net, ['flag' => $net < 0]], ["Retirement age ($RETIRE_AGE+)", count($ready), ['flag' => count($ready) > 0]], ["Age $NEAR_AGE to " . ($RETIRE_AGE - 1), count($near)]]);
$delta = function ($a, $b) { $d = $a - $b; return $d === 0 ? '0' : ($d > 0 ? '+' : '') . $d; };
$chart = function ($field, $title) use ($monthly, $year, $py) {
    $a = $monthly($field, $year); $b = $monthly($field, $py); $mx = max(1, max($a), max($b)); $W = 520; $H = 170; $L = 26; $B = 22; $T = 8; $bw = ($W - $L) / 12;
    $s = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" class="rc-svg">';
    for ($g = 0; $g <= 4; $g++) { $y = $H - $B - ($H - $B - $T) * $g / 4; $s .= '<line x1="' . $L . '" x2="' . $W . '" y1="' . $y . '" y2="' . $y . '" stroke="#e4e8ee"/><text x="' . ($L - 4) . '" y="' . ($y + 4) . '" text-anchor="end">' . round($mx * $g / 4, $mx < 4 ? 1 : 0) . '</text>'; }
    $mn = ['J', 'F', 'M', 'A', 'M', 'J', 'J', 'A', 'S', 'O', 'N', 'D'];
    for ($m = 1; $m <= 12; $m++) {
        $x = $L + ($m - 1) * $bw; $hb = ($H - $B - $T) * $b[$m] / $mx; $ha = ($H - $B - $T) * $a[$m] / $mx; $bwid = max(3, $bw / 2 - 3);
        $s .= '<rect x="' . ($x + 2) . '" y="' . ($H - $B - $hb) . '" width="' . $bwid . '" height="' . $hb . '" rx="2" fill="#a9b4c2"><title>' . $py . ' ' . $mn[$m - 1] . ': ' . $b[$m] . '</title></rect>';
        $s .= '<rect x="' . ($x + 4 + $bwid) . '" y="' . ($H - $B - $ha) . '" width="' . $bwid . '" height="' . $ha . '" rx="2" fill="#2c5f8a"><title>' . $year . ' ' . $mn[$m - 1] . ': ' . $a[$m] . '</title></rect>';
        $s .= '<text x="' . ($x + $bw / 2) . '" y="' . ($H - 6) . '" text-anchor="middle">' . $mn[$m - 1] . '</text>';
    }
    return '<div class="rc-card"><h3>' . h($title) . '</h3>' . $s . '</svg><div class="rc-leg"><span><i style="background:#2c5f8a"></i>' . $year . '</span><span><i style="background:#a9b4c2"></i>' . $py . '</span></div></div>';
};
?>
<style>
  main.page{max-width:none !important; width:100%; box-sizing:border-box; padding:0 !important;}
  main.page > header.ui-filters, main.page > form > header.ui-filters{margin-left:0 !important; margin-right:0 !important;}
  main.page .ui-stats{margin-left:0 !important; margin-right:0 !important;}
  .rc-body{padding:12px 16px 30px;} .rc-note{background:#fdf0d3; color:#8a5a00; border:1px solid #e8cf8f; border-radius:6px; padding:6px 10px; font-size:12.5px; margin-bottom:10px;}
  .rc-grid{display:grid; gap:12px; grid-template-columns:minmax(0,1fr);} @media (min-width:1000px){.rc-grid{grid-template-columns:minmax(0,1fr) minmax(0,1fr);} .rc-wide{grid-column:1 / -1;}}
  .rc-card{background:#fff; border:1px solid var(--line, #e4e0d6); border-radius:8px; padding:10px 14px; min-width:0;} .rc-card h3{margin:0 0 8px; font-size:12px; font-weight:700; color:#5c6b82; text-transform:uppercase; letter-spacing:.04em;}
  table.rc{width:100%; border-collapse:collapse; font-size:13px;} table.rc th{text-align:left; font-weight:600; color:#5c6b82; padding:5px 8px; border-bottom:1px solid #e4e8ee; white-space:nowrap;} table.rc td{padding:4px 8px; border-bottom:1px solid #eef1f5;} table.rc .n{text-align:right; font-variant-numeric:tabular-nums;} table.rc tr.tot td{font-weight:700; border-top:2px solid #cfd6df;}
  /* click a card's title to enlarge it over the whole grid; click again (or Esc) to go back */
  .rc-grid > .rc-card > h3{cursor:pointer;} .rc-grid > .rc-card > h3::after{content:'\2922'; float:right; font-size:14px;} .rc-grid > .rc-card.rc-max > h3::after{content:'\2921';}
  .rc-grid.has-max > .rc-card:not(.rc-max){display:none;} .rc-grid.has-max > .rc-card.rc-max{grid-column:1 / -1;}
  .rc-grid > .rc-card.rc-max{display:flex; flex-direction:column; overflow:hidden;} .rc-max .rc-scroll{flex:1 1 auto; min-height:0; max-height:none;} .rc-max .rc-svg{flex:1 1 auto; min-height:0; max-height:none;}
  .rc-body.rc-fit{overflow:hidden !important;}
  .rc-up{color:#1f7a4a; font-weight:600;} .rc-dn{color:#b23a2e; font-weight:600;} .rc-scroll{max-height:360px; overflow:auto;} .rc-scroll th{position:sticky; top:0; background:#fff;}
  .rc-svg{width:100%; height:auto; display:block;} .rc-svg text{font-size:10.5px; fill:#5c6b82;} .rc-leg{display:flex; gap:14px; font-size:12px; margin-top:4px;} .rc-leg i{display:inline-block; width:12px; height:12px; border-radius:2px; margin-right:5px; vertical-align:-1px;}
  table.srt th{cursor:pointer; user-select:none;} table.srt th.asc::after{content:' \25B2'; font-size:9px;} table.srt th.desc::after{content:' \25BC'; font-size:9px;}
  table.rc td.cm{max-width:280px; color:#44505f; font-size:12px;}
  .rc-nav{display:flex; gap:6px; margin-bottom:10px;} .rc-nav a{padding:5px 14px; border:1px solid #cfd6df; border-radius:16px; text-decoration:none; color:#44505f; font-size:13px; background:#fff;} .rc-nav a.on{background:#12233d; color:#fff; border-color:#12233d; font-weight:600;}
  .rc-sub{color:#5c6b82; font-size:12px; margin:0 0 6px;}
</style>
<div class="rc-body" id="rcBody">
<div class="rc-nav"><a class="on" href="<?= h(BASE_URL) ?>/recruiting/">Hiring</a><a href="<?= h(BASE_URL) ?>/recruiting/trucks/">Trucks and drivers</a></div>
<?php if ($err !== ''): ?><div class="rc-note">Could not read the driver list: <?= h($err) ?></div><?php endif; ?>
<?php if ($noReason): ?><div class="rc-note">The "Left because" field is not set up yet (run sql/181), so everyone who left shows as Not set.</div><?php endif; ?>
<div class="rc-grid">
  <div class="rc-card rc-wide"><h3>Hired and left, <?= $year ?> against <?= $py ?></h3>
    <table class="rc"><thead><tr><th></th><th class="n"><?= $year ?><?= $year === $curY ? ' to date' : '' ?></th><th class="n"><?= $py ?> same period</th><th class="n">Change</th><th class="n"><?= $py ?> full year</th></tr></thead><tbody>
      <?php $line = function ($label, $a, $b, $bf, $goodUp, $cls = '') use ($delta) { $d = $a - $b; $c = $d === 0 ? '' : (($d > 0) === $goodUp ? 'rc-up' : 'rc-dn'); echo '<tr class="' . $cls . '"><td>' . h($label) . '</td><td class="n">' . $a . '</td><td class="n">' . $b . '</td><td class="n ' . $c . '">' . $delta($a, $b) . '</td><td class="n">' . $bf . '</td></tr>'; };
      $line('Drivers hired', $hA, $hB, $hBf, true, 'tot');
      $line('Drivers who left', $lA, $lB, $lBf, false, 'tot');
      foreach ($reasons as $rs) { if ($rs === '' && $count('LastDay', $A, '') === 0 && $count('LastDay', $Bfull, '') === 0) continue; $line($rs === '' ? 'Not set' : $rs, $count('LastDay', $A, $rs), $count('LastDay', $B, $rs), $count('LastDay', $Bfull, $rs), false); }
      $line('Net change (hired minus left)', $hA - $lA, $hB - $lB, $hBf - $lBf, true, 'tot'); ?>
    </tbody></table>
    </div>
  <?= $chart('Hire', 'Hired by month') ?>
  <?= $chart('LastDay', 'Left by month') ?>
  <div class="rc-card"><h3>Hired in <?= $year ?> (<?= count($hiredList) ?>)</h3>
    <div class="rc-scroll"><table class="rc srt"><thead><tr><th>Driver</th><th>Terminal</th><th>Type</th><th>Hired</th><th>Still here</th><th>Comments</th></tr></thead><tbody>
    <?php foreach ($hiredList as $r): ?><tr><td><?= h($r['Driver']) ?></td><td><?= h($r['Terminal']) ?></td><td><?= h($r['DType']) ?></td><td><?= h($fmtD($r['Hire'])) ?></td><td><?= $r['Active'] ? 'Yes' : 'Left ' . h($fmtD($r['LastDay'])) ?></td><td class="cm"><?= h($r['Comments']) ?></td></tr><?php endforeach; ?>
    <?php if (!$hiredList): ?><tr><td colspan="6" class="rc-sub">No hires.</td></tr><?php endif; ?></tbody></table></div></div>
  <div class="rc-card"><h3>Left in <?= $year ?> (<?= count($leftList) ?>)</h3>
    <div class="rc-scroll"><table class="rc srt"><thead><tr><th>Driver</th><th>Terminal</th><th>Type</th><th>Last day</th><th>Left because</th><th class="n">Years</th><th>Comments</th></tr></thead><tbody>
    <?php foreach ($leftList as $r): ?><tr><td><?= h($r['Driver']) ?></td><td><?= h($r['Terminal']) ?></td><td><?= h($r['DType']) ?></td><td><?= h($fmtD($r['LastDay'])) ?></td><td><?= $r['Reason'] !== '' ? h($r['Reason']) : '<span class="rc-sub">Not set</span>' ?></td><td class="n"><?= h($years($r)) ?></td><td class="cm"><?= h($r['Comments']) ?></td></tr><?php endforeach; ?>
    <?php if (!$leftList): ?><tr><td colspan="7" class="rc-sub">Nobody left.</td></tr><?php endif; ?></tbody></table></div></div>
  <div class="rc-card"><h3>Retirement age &mdash; active drivers <?= $RETIRE_AGE ?> or older (<?= count($ready) ?>)</h3>
    <div class="rc-scroll"><table class="rc srt"><thead><tr><th>Driver</th><th>Terminal</th><th class="n">Age</th><th class="n">Years</th><th>Comments</th></tr></thead><tbody>
    <?php foreach ($ready as $r): ?><tr><td><?= h($r['Driver']) ?></td><td><?= h($r['Terminal']) ?></td><td class="n"><?= (int)$r['Age'] ?></td><td class="n"><?= h($years($r)) ?></td><td class="cm"><?= h($r['Comments']) ?></td></tr><?php endforeach; ?>
    <?php if (!$ready): ?><tr><td colspan="5" class="rc-sub">Nobody is <?= $RETIRE_AGE ?> or older.</td></tr><?php endif; ?></tbody></table></div>
    <?php if ($noBirth): ?><p class="rc-sub" style="margin-top:6px"><?= $noBirth ?> active driver<?= $noBirth === 1 ? ' has' : 's have' ?> no Birthdate, so cannot be counted.</p><?php endif; ?></div>
  <div class="rc-card"><h3>Coming up &mdash; active drivers age <?= $NEAR_AGE ?> to <?= $RETIRE_AGE - 1 ?> (<?= count($near) ?>)</h3>
    <div class="rc-scroll"><table class="rc srt"><thead><tr><th>Driver</th><th>Terminal</th><th class="n">Age</th><th class="n">Years</th><th>Comments</th></tr></thead><tbody>
    <?php $nr = $near; usort($nr, function ($a, $b) { return $b['Age'] <=> $a['Age']; }); foreach ($nr as $r): ?><tr><td><?= h($r['Driver']) ?></td><td><?= h($r['Terminal']) ?></td><td class="n"><?= (int)$r['Age'] ?></td><td class="n"><?= h($years($r)) ?></td><td class="cm"><?= h($r['Comments']) ?></td></tr><?php endforeach; ?>
    <?php if (!$nr): ?><tr><td colspan="5" class="rc-sub">Nobody in this range.</td></tr><?php endif; ?></tbody></table></div></div>
</div>
</div>
<script>
(function () {
  var g = document.querySelector('.rc-grid'); if (!g) return;
  g.addEventListener('click', function (e) {
    var h = e.target.closest('.rc-grid > .rc-card > h3'); if (!h) return;
    var c = h.parentNode, on = !c.classList.contains('rc-max');
    Array.prototype.forEach.call(g.children, function (x) { x.classList.remove('rc-max'); });
    if (on) c.classList.add('rc-max'); g.classList.toggle('has-max', on);
    h.title = on ? 'Click to shrink' : 'Click to enlarge';
    fit();
  });
  // enlarged: the card fills what is left of the page (no page scroll); only the table inside scrolls
  function fit() {
    var b = document.getElementById('rcBody'), c = g.querySelector('.rc-max');
    if (!b) return;
    Array.prototype.forEach.call(g.children, function (x) { x.style.height = ''; });
    b.classList.toggle('rc-fit', !!c);
    if (!c) return;
    b.scrollTop = 0;
    c.style.height = Math.max(200, b.getBoundingClientRect().bottom - c.getBoundingClientRect().top - 12) + 'px';
  }
  window.addEventListener('resize', function () { setTimeout(fit, 50); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { var m = document.querySelector('.rc-card.rc-max > h3'); if (m) m.click(); } });
})();
</script>
<script>
(function () {   // click a heading to sort that list (again to reverse); numbers as numbers, dates as dates, blanks last
  function val(td) { var t = (td.textContent || '').trim(); if (t === '' || t === 'Not set') return null; var n = parseFloat(t.replace(/,/g, '')); if (!isNaN(n) && /^-?[\d.,]+$/.test(t)) return n; var d = Date.parse(t); if (!isNaN(d) && /\d{4}/.test(t) && /[A-Za-z]{3}/.test(t)) return d; return t.toLowerCase(); }
  Array.prototype.forEach.call(document.querySelectorAll('table.srt'), function (tb) {
    var ths = tb.tHead.rows[0].cells, tbody = tb.tBodies[0];
    Array.prototype.forEach.call(ths, function (th, i) {
      th.addEventListener('click', function () {
        var dir = th.classList.contains('asc') ? -1 : 1; Array.prototype.forEach.call(ths, function (h) { h.classList.remove('asc', 'desc'); }); th.classList.add(dir === 1 ? 'asc' : 'desc');
        var rs = Array.prototype.filter.call(tbody.rows, function (r) { return r.cells.length > i; });
        rs.sort(function (a, b) { var x = val(a.cells[i]), y = val(b.cells[i]); if (x === null && y === null) return 0; if (x === null) return 1; if (y === null) return -1; return (typeof x === 'number' && typeof y === 'number' ? x - y : String(x).localeCompare(String(y))) * dir; });
        rs.forEach(function (r) { tbody.appendChild(r); });
      });
    });
  });
})();
</script>
<script>
(function () {   // the page itself never scrolls: filter bar and stats bar stay put, only the area under them scrolls
  function lock() {
    var b = document.getElementById('rcBody'); if (!b) return; var f = document.querySelector('footer'), fh = f ? f.offsetHeight : 0;
    b.style.height = Math.max(240, window.innerHeight - b.getBoundingClientRect().top - fh) + 'px'; b.style.overflow = 'auto'; b.style.boxSizing = 'border-box';
    document.documentElement.style.overflow = 'hidden'; document.body.style.overflow = 'hidden';
  }
  lock(); window.addEventListener('resize', lock); window.addEventListener('load', lock); setTimeout(lock, 300);
  var hdr = document.querySelector('header.ui-filters'); if (hdr) { var t = hdr.querySelector('.filters-toggle'); if (t) t.addEventListener('click', function () { setTimeout(lock, 50); setTimeout(lock, 250); }); }
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
