<?php
/**
 * IT > Data Check > Reporting: how each feed has been doing, from the Data chat's views only (dbo.vFeedLastSeen for Health, dbo.vFeedDay for the days) and
 * dbo.FeedDeliveryItem for the most common empty / failed messages. Counts are days: covered, failed, or only early data. No schedule, so no "share on file".
 * Sortable; Export CSV. Read only (report_ro).
 */
$pageTitle = 'Data Check - Reporting';
$dvBuild = 'build 1979';
require __DIR__ . '/../../includes/functions.php';
require_page_access('it-deliveries');
require_once __DIR__ . '/../../includes/ui.php';
require_once __DIR__ . '/nav.php';
require __DIR__ . '/../../payroll/brokers/lib.php';   // bp_sort_js()
$pdo = get_pdo();
$self = BASE_URL . '/it/deliveries/';
$fCat = trim((string)($_GET['cat'] ?? '')); if (strlen($fCat) > 30) $fCat = '';
$realToday = date('Y-m-d'); $dOk = function ($v) use ($realToday) { return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) && $v <= $realToday && $v >= date('Y-m-d', strtotime('-400 days')); };
$toD = $dOk($_GET['to'] ?? '') ? $_GET['to'] : $realToday; $fromD = $dOk($_GET['from'] ?? '') ? $_GET['from'] : $toD; if ($fromD > $toD) $fromD = $toD;
$g = function (array $r, array $names, $def = null) { $lc = []; foreach ($r as $k => $v) $lc[strtolower($k)] = $v; foreach ($names as $n) if (array_key_exists(strtolower($n), $lc) && $lc[strtolower($n)] !== null) return $lc[strtolower($n)]; return $def; };
$errs = []; $feeds = []; $common = []; $cats = []; $dayN = [];
try { $feeds = $pdo->query("SELECT * FROM dbo.vFeedLastSeen")->fetchAll(PDO::FETCH_ASSOC); }
catch (Throwable $e) { $errs[] = 'The feed list could not be read (' . $dvBuild . '): ' . safe_err($e); }
foreach ($feeds as $f) $cats[(string)$f['Category']] = (string)$f['Category']; ksort($cats);
try {   // days per feed: covered, failed (no complete file), or only early data; the day itself is today at most
    $t7 = $fromD; $t30 = date('Y-m-d', strtotime('-29 days')); $tod = date('Y-m-d');
    $st = $pdo->prepare("SELECT * FROM dbo.vFeedDay WHERE [Day] >= :a AND [Day] <= :b"); $st->execute([':a' => $t30, ':b' => $tod]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $q = array_change_key_case($r, CASE_LOWER); $e = trim((string)($q['expectid'] ?? '')); $d = substr((string)($q['day'] ?? ''), 0, 10);
        $k = (int)($q['complete'] ?? 0) === 1 ? 'c' : ((int)($q['hasfailed'] ?? 0) === 1 ? 'f' : ((int)($q['hasearlydata'] ?? 0) === 1 && $d < $tod ? 'e' : ''));
        if ($k === '') continue;
        $dayN[$e]['30' . $k] = ($dayN[$e]['30' . $k] ?? 0) + 1; if ($d >= $t7 && $d <= $toD) $dayN[$e]['7' . $k] = ($dayN[$e]['7' . $k] ?? 0) + 1;
    }
} catch (Throwable $e) { $errs[] = 'The feed days could not be read (' . $dvBuild . '): ' . safe_err($e); }
$hr = ['Failed' => 1, 'Overdue' => 2, 'Behind' => 3, 'Learning' => 4, 'OK' => 5];
$rows = [];
foreach ($feeds as $f) {
    if ((int)($f['Active'] ?? 1) !== 1) continue; if ($fCat !== '' && (string)$f['Category'] !== $fCat) continue;
    $e = trim((string)$f['ExpectID']); $h = trim((string)($f['Health'] ?? '')); if (!isset($hr[$h])) $h = 'Learning'; $n = $dayN[$e] ?? [];
    $rows[] = ['id' => $e, 'name' => (string)$f['FeedName'], 'cat' => (string)$f['Category'], 'kind' => (string)($f['Kind'] ?? ''), 'h' => $h, 'why' => trim((string)($f['Reason'] ?? '')),
        'c7' => (int)($n['7c'] ?? 0), 'f7' => (int)($n['7f'] ?? 0), 'e7' => (int)($n['7e'] ?? 0), 'c30' => (int)($n['30c'] ?? 0), 'f30' => (int)($n['30f'] ?? 0), 'e30' => (int)($n['30e'] ?? 0)];
}
usort($rows, function ($a, $b) use ($hr) { return [$hr[$a['h']], -$a['f30'], $a['name']] <=> [$hr[$b['h']], -$b['f30'], $b['name']]; });   // the Data chat's worst verdict first
try {
    foreach ($pdo->query("SELECT TOP 12 LEFT(Detail, 120) AS M, Result, COUNT(*) AS N, MAX(CONVERT(varchar(10), ReceivedAt, 23)) AS Last FROM dbo.FeedDeliveryItem WHERE Result IN ('Empty', 'Failed') AND ReceivedAt >= DATEADD(day, -30, GETDATE()) AND Detail IS NOT NULL GROUP BY LEFT(Detail, 120), Result ORDER BY COUNT(*) DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) $common[] = $r;
} catch (Throwable $e) { /* optional */ }
if (($_GET['csv'] ?? '') === '1') {
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="feed-health-' . date('Ymd') . '.csv"');
    $o = fopen('php://output', 'w'); fputcsv($o, ['Result', 'Feed', 'Category', 'Kind', 'Why', 'Covered days (period)', 'Failed days (period)', 'Early-only days (period)', 'Covered days 30d', 'Failed days 30d', 'Early-only days 30d']);
    foreach ($rows as $r) fputcsv($o, [$r['name'], $r['cat'], $r['kind'], $r['h'], $r['why'], $r['c7'], $r['f7'], $r['e7'], $r['c30'], $r['f30'], $r['e30']]); exit;
}
$hc = array_fill_keys(array_keys($hr), 0); $nF7 = 0; foreach ($rows as $r) { $hc[$r['h']]++; $nF7 += $r['f7']; }
$mk = function ($name, $label, $opts, $sel) { $o = '<option value="">' . h($label) . '</option>'; foreach ($opts as $v => $l) $o .= '<option value="' . h((string)$v) . '"' . ((string)$v === (string)$sel ? ' selected' : '') . '>' . h((string)$l) . '</option>'; return '<select name="' . h($name) . '" class="month-select">' . $o . '</select>'; };
$csvUrl = $self . 'reporting.php?' . http_build_query(array_merge($_GET, ['csv' => '1']));
$breadcrumb = '<a href="' . BASE_URL . '/it/">IT</a> / <a href="' . h($self) . '">Data Check</a> / Reporting';
require __DIR__ . '/../../includes/header.php';
?>
<style>
.dim { color: var(--ink-soft); } .bp-link { color: var(--accent); font-weight: 600; text-decoration: none; }
.bp-table th, .bp-table td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; } .bp-table td.msg { white-space: normal; max-width: 520px; }
.bp-table th { padding: 5px 8px; cursor: pointer; user-select: none; } .bp-table th:hover { text-decoration: underline; }
.bp-table th.s-asc::after { content: " \25B2"; font-size: 9px; } .bp-table th.s-desc::after { content: " \25BC"; font-size: 9px; }
.bp-table td.num, .bp-table th.num { text-align: right; font-family: var(--font-mono); }
.rp-bar { display: inline-block; width: 90px; height: 8px; background: #e3e7ee; border-radius: 4px; vertical-align: middle; margin-right: 6px; overflow: hidden; } .rp-bar i { display: block; height: 100%; background: #5cbd85; } .rp-bar i.warn { background: #f0c040; } .rp-bar i.bad { background: #e0604f; }
.rp { margin: 0; padding: 8px 12px 14px; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; align-items: stretch; grid-auto-rows: var(--ph, 60vh); }
.rp-pane { background: #fff; border: 1px solid var(--line); border-radius: 8px; padding: 10px 12px; min-width: 0; min-height: 0; display: flex; flex-direction: column; overflow: hidden; }
.rp-pane .table-scroll { flex: 1 1 auto; min-height: 0; max-height: none !important; height: auto !important; overflow-x: hidden; overflow-y: auto; }
.rp-pane h3 { margin: 0 0 6px; font-size: 12px; font-weight: 700; color: var(--ink-soft); text-transform: uppercase; letter-spacing: .04em; display: flex; align-items: center; gap: 8px; } .rp-pane h3 .dv-pill { text-transform: none; letter-spacing: 0; }
.rp-xb { margin-left: auto; font: inherit; font-size: 11px; font-weight: 600; text-transform: none; letter-spacing: 0; padding: 1px 8px; border: 1px solid var(--line); border-radius: 6px; background: var(--panel, #fff); color: var(--accent); cursor: pointer; } .rp-xb:hover { background: var(--accent-soft, #E5EDF3); }
.rp.rp-focus { grid-template-columns: minmax(0, 1fr); grid-auto-rows: var(--pf, 80vh); } .rp.rp-focus .rp-pane:not(.rp-xl) { display: none; }
.rp-pane .bp-table { width: 100%; table-layout: auto; } .rp-pane .bp-table th, .rp-pane .bp-table td { white-space: normal; vertical-align: top; } .rp-pane .bp-table td:first-child, .rp-pane .bp-table th:first-child { white-space: nowrap; }
.rp-pane .bp-table td.num { white-space: nowrap; } .rp-pane .bp-table thead th { white-space: nowrap; padding: 2px 8px; line-height: 1.2; height: 22px; } .rp-pane .bp-table td.msg { min-width: 0; max-width: none; }
.rp-pane .rp-sub { display: block; color: var(--ink-soft); font-weight: 400; word-break: break-word; }
.dv-pill { display: inline-block; font-size: 11px; font-weight: 700; padding: 1px 8px; border-radius: 9px; } .dv-pill.ok { background: #cfe9d8; color: #1f5f3a; } .dv-pill.bad { background: #f6cfc9; color: #8f2a20; } .dv-pill.warn { background: #fbeabd; color: #7a5300; } .dv-pill.na { background: #eceff3; color: #5b6472; }
</style>
<div class="pp-full"></div>
<?php require_once __DIR__ . "/nav.php"; dc_start(); ?>
<?php
echo '<form method="get" id="rForm"><header class="ui-filters"><button type="button" class="filters-toggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button><div class="controls"><div class="control-group"><span class="control-group-label">Feeds</span><div class="control-group-row">' . $mk('cat', 'All categories', $cats, $fCat) . '</div></div><div class="control-group"><span class="control-group-label">From</span><div class="control-group-row"><input type="date" name="from" value="' . h($fromD) . '" max="' . h($realToday) . '" class="month-select" style="padding:2px 6px"></div><span class="control-group-label">To</span><div class="control-group-row"><input type="date" name="to" value="' . h($toD) . '" max="' . h($realToday) . '" class="month-select" style="padding:2px 6px">' . ($fromD !== $realToday || $toD !== $realToday ? ' <a class="bp-link" href="' . h($self . 'reporting.php') . '">Today</a>' : '') . '</div></div></div></header></form>';
echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#rForm select, #rForm input[type=date]"), function (i) { i.addEventListener("change", function () { i.form.submit(); }); });</script>';
foreach ($errs as $e) echo '<p class="bad" style="margin:6px 16px">' . h($e) . '</p>';
$rt = function ($key, $label, $val, $cls) { return '<a class="stat" data-f="' . h($key) . '" href="#" title="' . ($key === '' ? 'Show all feeds' : 'Show only these') . '" style="text-decoration:none;color:inherit;cursor:pointer"><span class="k">' . h($label) . '</span><span class="v' . $cls . '">' . $val . '</span></a>'; };
echo '<div class="stat-bar">' . $rt('', 'Feeds', count($rows), '');
foreach ($hc as $hn => $c) echo $rt($hn, $hn, $c, ($c && in_array($hn, ['Failed', 'Overdue'], true) ? ' flag' : ($c && $hn === 'Behind' ? ' amber' : '')));
echo $rt('f7', 'Failed feed-days', $nF7, $nF7 ? ' flag' : '') . '</div>';
dc_tabs('reporting');
?>
<?php
$byCat = []; foreach ($rows as $r) $byCat[$r['cat'] !== '' ? $r['cat'] : 'Other'][] = $r; ksort($byCat);
$nBox = count($byCat) + ($common ? 1 : 0); $paneRows = max(1, (int)ceil($nBox / 2)); $pid = 0; ?>
<?php if (!$rows && !$common && !$errs): ?><p class="dim" style="margin:6px 12px">No feeds to show.</p><?php else: ?>
<div class="rp" id="rp" style="--ph: calc((100vh - 250px - <?= $paneRows * 8 ?>px) / <?= $paneRows ?>); --pf: calc(100vh - 250px);">
<?php foreach ($byCat as $cat => $cr): $pid++; $nb = 0; foreach ($cr as $x) if (in_array($x['h'], ['Failed', 'Overdue', 'Behind'], true)) $nb++; ?>
<div class="rp-pane" data-box="1"><h3><?= h($cat) ?> <span class="dim">&middot; <?= count($cr) ?> feed<?= count($cr) === 1 ? '' : 's' ?></span> <span class="rp-badge" data-def="<?= $nb ?>"><?= $nb ? '<span class="dv-pill bad">' . $nb . ' need' . ($nb === 1 ? 's' : '') . ' attention</span>' : '<span class="dv-pill ok">&#10003; All good</span>' ?></span></h3>
<div class="table-scroll"><table class="report-table bp-table" id="rTbl<?= $pid ?>"><thead><tr><th>Result</th><th>Feed</th><th class="num">Covered</th><th class="num">Failed</th><th class="num">Early</th><th class="num">Covered 30d</th><th class="num">Failed 30d</th><th class="num">Early 30d</th></tr></thead><tbody>
<?php foreach ($cr as $r): $pc = $r['h'] === 'OK' ? 'ok' : ($r['h'] === 'Learning' ? 'na' : ($r['h'] === 'Behind' ? 'warn' : 'bad')); ?>
<tr data-h="<?= h($r['h']) ?>" data-f7="<?= (int)$r['f7'] ?>"><td data-v="<?= (int)$hr[$r['h']] ?>"><span class="dv-pill <?= $pc ?>"><?= h($r['h']) ?></span></td><td><a class="bp-link" href="<?= h($self . 'run.php?' . http_build_query(['e' => $r['id']])) ?>"><?= h($r['name']) ?></a><?php if ($r['why'] !== '' && $r['h'] !== 'OK'): ?><span class="rp-sub"><?= h($r['why']) ?></span><?php endif; ?></td><td class="num"><?= $r['c7'] ?></td><td class="num"><?= $r['f7'] ?: '' ?></td><td class="num"><?= $r['e7'] ?: '' ?></td><td class="num"><?= $r['c30'] ?></td><td class="num"><?= $r['f30'] ?: '' ?></td><td class="num"><?= $r['e30'] ?: '' ?></td></tr>
<?php endforeach; ?></tbody></table></div></div>
<?php endforeach; ?>
<?php if ($common): ?><div class="rp-pane"><h3>Most common empty or failed messages <span class="dim">&middot; last 30 days</span></h3>
<div class="table-scroll"><table class="report-table bp-table"><thead><tr><th>Result</th><th class="num">Times</th><th>Last seen</th><th>What the import said</th></tr></thead><tbody>
<?php foreach ($common as $r): ?><tr><td><?= h((string)$r['Result']) ?></td><td class="num"><?= (int)$r['N'] ?></td><td><?= h((string)$r['Last']) ?></td><td class="msg"><?= h(trim((string)$r['M'])) ?></td></tr><?php endforeach; ?></tbody></table></div></div><?php endif; ?>
</div>
<?php bp_sort_js(array_map(function ($i) { return 'rTbl' . $i; }, range(1, max(1, $pid)))); ?>
<script>(function () { var g = document.getElementById("rp"); if (!g) return;
  Array.prototype.forEach.call(g.querySelectorAll(".rp-pane"), function (p) { var h = p.querySelector("h3"), b = document.createElement("button"); b.type = "button"; b.className = "rp-xb"; b.textContent = "Expand"; b.title = "Show this block at full size";
    b.addEventListener("click", function () { var on = !p.classList.contains("rp-xl"); Array.prototype.forEach.call(g.querySelectorAll(".rp-pane"), function (o) { o.classList.remove("rp-xl"); var ob = o.querySelector(".rp-xb"); if (ob) ob.textContent = "Expand"; }); if (on) { p.classList.add("rp-xl"); b.textContent = "Collapse"; } g.classList.toggle("rp-focus", on); fit(); }); h.appendChild(b); });
  function fit() { g.style.removeProperty("--ph"); g.style.removeProperty("--pf"); var n = g.children.length, cols = Math.max(1, getComputedStyle(g).gridTemplateColumns.split(" ").length), rows = Math.ceil(n / cols), top = g.getBoundingClientRect().top + window.pageYOffset, H = Math.max(360, window.innerHeight - top - 16);
    g.style.setProperty("--ph", Math.max(220, Math.floor((H - (rows - 1) * 8 - 22) / rows)) + "px"); g.style.setProperty("--pf", (H - 22) + "px"); }
  fit(); window.addEventListener("resize", fit); window.addEventListener("load", fit);
  /* stat tiles: only the rows change, every box stays */
  var tiles = document.querySelectorAll(".stat-bar a.stat"), cur = "";
  var cls = { OK: "ok", Learning: "na", Behind: "warn", f7: "bad", Failed: "bad", Overdue: "bad" };
  function apply(f) { cur = f;
    Array.prototype.forEach.call(g.querySelectorAll("[data-box]"), function (p) { var tb = p.querySelector("tbody"), n = 0, none = tb.querySelector(".rp-none");
      if (!none) { none = document.createElement("tr"); none.className = "rp-none"; none.style.display = "none"; none.innerHTML = '<td colspan="8" class="dim">Nothing matches.</td>'; tb.insertBefore(none, tb.firstChild); }
      Array.prototype.forEach.call(tb.rows, function (r) { if (r === none) return; var show = f === "" || (f === "f7" ? parseInt(r.getAttribute("data-f7"), 10) > 0 : r.getAttribute("data-h") === f); r.style.display = show ? "" : "none"; if (show) n++; });
      none.style.display = n ? "none" : ""; var bd = p.querySelector(".rp-badge"); if (!bd.getAttribute("data-html")) bd.setAttribute("data-html", bd.innerHTML);
      bd.innerHTML = f === "" ? bd.getAttribute("data-html") : (n ? '<span class="dv-pill ' + (cls[f] || "bad") + '">' + n + ' match' + (n === 1 ? "" : "es") + '</span>' : '<span class="dv-pill na">None</span>'); });
    Array.prototype.forEach.call(tiles, function (a) { var tf = a.getAttribute("data-f"); a.classList.toggle("on", tf !== "" && tf === f); }); }
  Array.prototype.forEach.call(tiles, function (a) { a.addEventListener("click", function (e) { e.preventDefault(); var tf = a.getAttribute("data-f"); apply(tf !== "" && cur !== tf ? tf : ""); }); });
})();</script>
<?php endif; ?>
<?php dc_end(); require __DIR__ . '/../../includes/footer.php'; ?>
