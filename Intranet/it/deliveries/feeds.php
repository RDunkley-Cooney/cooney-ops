<?php
/**
 * IT > Data Check > Feed status: one row per feed, from the Data chat's dbo.vFeedLastSeen. The page holds no rules and no schedules:
 * Health (Failed / Overdue / Behind / Learning / OK) and Reason come from the view exactly as given, learned from each feed's own history.
 * The other columns are for information. File details refresh hourly at :15; the run time is live. Filters: health, search. Export CSV. Read only (report_ro).
 */
$pageTitle = 'Data Check - Feed status';
$dvBuild = 'build 1983';
require __DIR__ . '/../../includes/functions.php';
require_page_access('it-deliveries');
require_once __DIR__ . '/../../includes/ui.php';
require_once __DIR__ . '/nav.php';
require __DIR__ . '/../../payroll/brokers/lib.php';   // bp_sort_js()
$pdo = get_pdo();
$self = BASE_URL . '/it/deliveries/';
$fH = in_array($_GET['h'] ?? '', ['Failed', 'Overdue', 'Behind', 'Learning', 'OK'], true) ? $_GET['h'] : '';
$fQ = trim((string)($_GET['q'] ?? '')); if (strlen($fQ) > 60) $fQ = substr($fQ, 0, 60);
$realToday = date('Y-m-d'); $dOk = function ($v) use ($realToday) { return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) && $v <= $realToday && $v >= date('Y-m-d', strtotime('-400 days')); };
$dFilt = $dOk($_GET['from'] ?? '') || $dOk($_GET['to'] ?? '');   // health is as of now; the dates only narrow the list to feeds whose last file came in within them
$toD = $dOk($_GET['to'] ?? '') ? $_GET['to'] : $realToday; $fromD = $dOk($_GET['from'] ?? '') ? $_GET['from'] : $toD; if ($fromD > $toD) $fromD = $toD;
$toTime = function ($v) { $x = preg_replace('/\s+/', ' ', preg_replace('/:(AM|PM)$/i', ' $1', trim((string)$v))); $t = strtotime($x); return $t ?: false; };
$errs = []; $rows = [];
try {
    foreach ($pdo->query("SELECT * FROM dbo.vFeedLastSeen")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $q = []; foreach ($r as $k => $v) $q[strtolower($k)] = $v;
        $e = trim((string)($q['expectid'] ?? '')); if ($e === '') continue;
        if (array_key_exists('active', $q) && $q['active'] !== null && (int)$q['active'] === 0) continue;
        $q['_id'] = $e; $q['_feed'] = trim((string)($q['feedname'] ?? '')) !== '' ? trim((string)$q['feedname']) : $e; $q['_cat'] = trim((string)($q['category'] ?? '')); $q['_task'] = (int)($q['tasknumber'] ?? 0);
        $h = trim((string)($q['health'] ?? '')); $q['_h'] = in_array($h, ['Failed', 'Overdue', 'Behind', 'Learning', 'OK'], true) ? $h : 'Learning';
        $rows[] = $q;
    }
} catch (Throwable $e) { $errs[] = 'The feed status (dbo.vFeedLastSeen) could not be read (' . $dvBuild . '): ' . safe_err($e) . ' If it says permission denied, the Data chat needs to grant SELECT on dbo.vFeedLastSeen to the report_ro login.'; }

$n = ['Failed' => 0, 'Overdue' => 0, 'Behind' => 0, 'Learning' => 0, 'OK' => 0]; foreach ($rows as $r) $n[$r['_h']]++;
$nAll = count($rows);
$rank = ['Failed' => 0, 'Overdue' => 1, 'Behind' => 2, 'Learning' => 3, 'OK' => 4];
usort($rows, function ($a, $b) use ($rank) { return [$rank[$a['_h']], strtolower($a['_feed'])] <=> [$rank[$b['_h']], strtolower($b['_feed'])]; });
$catAll = []; foreach ($rows as $r) { $c0 = $r['_cat'] !== '' ? $r['_cat'] : 'Other'; $catAll[$c0] = ($catAll[$c0] ?? 0) + (in_array($r['_h'], ['Failed', 'Overdue', 'Behind'], true) ? 1 : 0); }   // every box stays on screen whatever the filter
if ($fH !== '') $rows = array_values(array_filter($rows, function ($r) use ($fH) { return $r['_h'] === $fH; }));
if ($dFilt) $rows = array_values(array_filter($rows, function ($r) use ($fromD, $toD, $toTime) { $t = $toTime($r['lastitemat'] ?? ''); $d = $t ? date('Y-m-d', $t) : ''; return $d !== '' && $d >= $fromD && $d <= $toD; }));
if ($fQ !== '') $rows = array_values(array_filter($rows, function ($r) use ($fQ) { return stripos($r['_feed'] . ' ' . $r['_cat'] . ' ' . ($r['lastitemname'] ?? '') . ' ' . ($r['lastitemdetail'] ?? ''), $fQ) !== false; }));
$fmtT = function ($v) use ($toTime) { $t = $toTime($v); return $t ? date('D, M j, g:i A', $t) : ''; };
$fmtS = function ($v) use ($toTime) { $t = $toTime($v); return $t ? date('M j, g:i A', $t) : ''; };
$fmtD = function ($v) use ($toTime) { $t = $toTime($v); return $t ? date('D, M j', $t) : ''; };

if (($_GET['csv'] ?? '') === '1') {
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="feed-status-' . date('Ymd') . '.csv"');
    $o = fopen('php://output', 'w'); fputcsv($o, ['Result', 'Feed', 'Category', 'Import last ran', 'Last run status', 'Last file or load', 'File', 'Result', 'Last good', 'Data through', 'Days behind', 'Usual lag (days)', 'Reason']);
    foreach ($rows as $r) fputcsv($o, [$r['_h'], $r['_feed'], $r['_cat'], $r['lastrunat'] ?? '', $r['lastrunstatus'] ?? '', $r['lastitemat'] ?? '', $r['lastitemname'] ?? '', $r['lastitemresult'] ?? '', $r['lastgoodat'] ?? '', $r['latestdataday'] ?? '', $r['daysbehindnow'] ?? '', $r['usuallagdays'] ?? '', $r['reason'] ?? '']); exit;
}
$csvUrl = $self . 'feeds.php?' . http_build_query(array_merge($_GET, ['csv' => '1']));
$breadcrumb = '<a href="' . BASE_URL . '/it/">IT</a> / <a href="' . h($self) . '">Data Check</a> / Feed status';
require __DIR__ . '/../../includes/header.php';
?>
<style>
.dim { color: var(--ink-soft); } .bp-link { color: var(--accent); font-weight: 600; text-decoration: none; }
.bp-table th, .bp-table td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; } .bp-table th { padding: 5px 8px; cursor: pointer; user-select: none; } .bp-table th:hover { text-decoration: underline; }
.bp-table th.s-asc::after { content: " \25B2"; font-size: 9px; } .bp-table th.s-desc::after { content: " \25BC"; font-size: 9px; }
.bp-table td.num, .bp-table th.num { text-align: right; font-family: var(--font-mono); } .bp-table td.msg { white-space: normal; min-width: 200px; max-width: 360px; }
.dv-pill { display: inline-block; font-size: 11px; font-weight: 700; padding: 1px 8px; border-radius: 9px; } .dv-pill.ok { background: #cfe9d8; color: #1f5f3a; } .dv-pill.warn { background: #fbeabd; color: #7a5300; } .dv-pill.bad { background: #f6cfc9; color: #8f2a20; } .dv-pill.grey { background: #e4e6ea; color: #4a5260; }
.fs-panes { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; align-items: stretch; padding: 8px 12px 14px; grid-auto-rows: var(--ph, 60vh); }
.fs-pane { background: #fff; border: 1px solid var(--line); border-radius: 8px; padding: 10px 12px; min-width: 0; min-height: 0; display: flex; flex-direction: column; overflow: hidden; }
.fs-pane .table-scroll { flex: 1 1 auto; min-height: 0; max-height: none !important; height: auto !important; overflow-x: hidden; overflow-y: auto; }
.fs-pane .bp-table { width: 100%; table-layout: auto; } .fs-pane .bp-table th, .fs-pane .bp-table td { white-space: normal; vertical-align: top; } .fs-pane .bp-table td:first-child, .fs-pane .bp-table th:first-child { white-space: nowrap; }
.fs-pane .bp-table thead th { white-space: nowrap; padding: 2px 8px; line-height: 1.2; height: 22px; }
.fs-pane .bp-table, .fs-pane .bp-table th, .fs-pane .bp-table td, .fs-pane .bp-table a, .fs-pane .bp-table b, .fs-pane .fs-sub, .fs-pane .dv-pill, .fs-pane h3, .fs-pane h3 .dv-pill, .fs-pane .fs-xb { font-size: 12.5px !important; line-height: 1.3; }
.fs-pane .bp-table td.msg { min-width: 0; max-width: none; width: 30%; } .fs-pane .fs-sub { max-width: none; overflow: visible; text-overflow: clip; word-break: break-word; }
.fs-pane h3 { margin: 0 0 6px; font-size: 12px; font-weight: 700; color: var(--ink-soft); text-transform: uppercase; letter-spacing: .04em; display: flex; align-items: center; gap: 8px; } .fs-pane h3 .dv-pill { text-transform: none; letter-spacing: 0; }
.fs-xb { margin-left: auto; font: inherit; font-size: 11px; font-weight: 600; text-transform: none; letter-spacing: 0; padding: 1px 8px; border: 1px solid var(--line); border-radius: 6px; background: var(--panel, #fff); color: var(--accent); cursor: pointer; } .fs-xb:hover { background: var(--accent-soft, #E5EDF3); }
.fs-panes.fs-focus { grid-template-columns: minmax(0, 1fr); grid-auto-rows: var(--pf, 80vh); } .fs-panes.fs-focus .fs-pane:not(.fs-xl) { display: none; }
.fs-sub { display: block; font-size: 11px; color: var(--ink-soft); font-weight: 400; max-width: 300px; overflow: hidden; text-overflow: ellipsis; }
</style>
<div class="pp-full"></div>
<?php dc_start(); ?>
<?php
$mk = function ($name, $opts, $sel) { $o = ''; foreach ($opts as $v => $l) $o .= '<option value="' . h((string)$v) . '"' . ((string)$v === (string)$sel ? ' selected' : '') . '>' . h($l) . '</option>'; return '<select name="' . h($name) . '" class="month-select">' . $o . '</select>'; };
echo '<form method="get" id="fsForm"><header class="ui-filters"><button type="button" class="filters-toggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button><div class="controls">';
echo '<div class="control-group"><span class="control-group-label">Show</span><div class="control-group-row">' . $mk('h', ['' => 'All feeds', 'Failed' => 'Failed', 'Overdue' => 'Overdue', 'Behind' => 'Behind', 'Learning' => 'Learning', 'OK' => 'OK'], $fH) . '<input type="text" class="text-input" name="q" value="' . h($fQ) . '" placeholder="Search feed, file, message" style="width:200px"></div></div>';
echo '<div class="control-group"><span class="control-group-label" title="Health is as of now; set dates to list only feeds whose last file came in within them">Last file from</span><div class="control-group-row"><input type="date" name="from" value="' . h($dFilt ? $fromD : '') . '" max="' . h($realToday) . '" class="month-select" style="padding:2px 6px"></div><span class="control-group-label">To</span><div class="control-group-row"><input type="date" name="to" value="' . h($dFilt ? $toD : '') . '" max="' . h($realToday) . '" class="month-select" style="padding:2px 6px">' . ($dFilt ? ' <a class="bp-link" href="' . h($self . 'feeds.php') . '" title="Clear the dates and list every feed">Clear dates</a>' : '') . '</div></div>';
echo '</div></header></form>';
echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#fsForm select, #fsForm input[type=date]"), function (i) { i.addEventListener("change", function () { i.form.submit(); }); }); Array.prototype.forEach.call(document.querySelectorAll("#fsForm input[name=q]"), function (i) { i.addEventListener("keydown", function (e) { if (e.key === "Enter") i.form.submit(); }); });</script>';
foreach ($errs as $e) echo '<p class="bad" style="margin:6px 16px">' . h($e) . '</p>';
$tile = function ($hv, $label, $val, $cls) use ($fH, $self, $fQ, $dFilt, $fromD, $toD) {   // click a number to list just those feeds; click it again (or Feeds) to show them all
    $on = $hv !== '' && $fH === $hv;
    $q = ($fQ !== '' ? ['q' => $fQ] : []) + ($dFilt ? ['from' => $fromD, 'to' => $toD] : []) + (($hv !== '' && !$on) ? ['h' => $hv] : []);
    return '<a class="stat' . ($on ? ' on' : '') . '" href="' . h($self . 'feeds.php' . ($q ? '?' . http_build_query($q) : '')) . '" style="text-decoration:none;color:inherit;cursor:pointer"><span class="k">' . $label . '</span><span class="v' . ($cls !== '' ? ' ' . $cls : '') . '">' . $val . '</span></a>';
};
echo '<div class="stat-bar">' . $tile('', 'Feeds', $nAll, '') . $tile('Failed', 'Failed', $n['Failed'], $n['Failed'] ? 'flag' : '') . $tile('Overdue', 'Overdue', $n['Overdue'], $n['Overdue'] ? 'flag' : '') . $tile('Behind', 'Behind', $n['Behind'], $n['Behind'] ? 'amber' : '') . $tile('Learning', 'Learning', $n['Learning'], '') . $tile('OK', 'OK', $n['OK'], '') . '</div>';
?>
<div>
<?php if ($catAll): ?>
<?php $num = function ($v) { return is_numeric($v) ? rtrim(rtrim(number_format((float)$v, 1), '0'), '.') : ''; };
$byCat = []; foreach ($rows as $r) $byCat[$r['_cat'] !== '' ? $r['_cat'] : 'Other'][] = $r; foreach (array_keys($catAll) as $c0) if (!isset($byCat[$c0])) $byCat[$c0] = []; ksort($byCat); $pid = 0; ?>
<div class="fs-panes" id="fsPanes">
<?php foreach ($byCat as $cat => $cr): $pid++; $nb = (int)($catAll[$cat] ?? 0); ?>
<div class="fs-pane"><h3><?= h($cat) ?> <span class="dim">&middot; <?= count($cr) ?> feed<?= count($cr) === 1 ? '' : 's' ?></span> <?= ($nb ? '<span class="dv-pill bad">' . $nb . ' need' . ($nb === 1 ? 's' : '') . ' attention</span>' : '<span class="dv-pill ok">&#10003; All good</span>') ?></h3>
<div class="table-scroll"><table class="report-table bp-table" id="fsTbl<?= $pid ?>"><thead><tr><th>Result</th><th>Feed</th><th>Last file or load</th><th>Data to</th><th>Why</th></thead><tbody>
<?php if (!$cr): ?><tr><td colspan="5" class="dim">No feeds match.</td></tr><?php endif; foreach ($cr as $r): $h = $r['_h']; $cl = $h === 'OK' ? 'ok' : ($h === 'Learning' ? 'grey' : ($h === 'Behind' ? 'warn' : 'bad')); $ic = $h === 'OK' ? '&#10003; OK' : ($h === 'Learning' ? 'Learning' : ($h === 'Behind' ? '&#9888; Behind' : ($h === 'Overdue' ? '&#9201; Overdue' : '&#10005; Failed')));
    $run = (string)($r['lastrunat'] ?? ''); $itm = (string)($r['lastitemat'] ?? ''); $dd = (string)($r['latestdataday'] ?? ''); $res = trim((string)($r['lastitemresult'] ?? '')); $det = trim((string)($r['lastitemdetail'] ?? '')); $bh = $r['daysbehindnow'] ?? null; $lg = $r['usuallagdays'] ?? null; ?>
<tr><td><span class="dv-pill <?= $cl ?>"><?= $ic ?></span></td>
<td><a class="bp-link" href="<?= h($self . 'calendar.php?' . http_build_query(['feed' => $r['_id']])) ?>"><?= h($r['_feed']) ?></a><span class="fs-sub"><?= h($r['_cat']) ?><?= $r['_task'] > 0 ? ' &middot; Task ' . (int)$r['_task'] : '' ?></span></td>
<td data-v="<?= h($itm) ?>"><?= h($fmtS($itm)) ?><?php if (trim((string)($r['lastitemname'] ?? '')) !== ''): ?><span class="fs-sub" title="<?= h($det) ?>"><b><?= h(trim((string)$r['lastitemname'])) ?></b><?= $res !== '' && strcasecmp($res, 'OK') !== 0 ? ' &middot; ' . h($res) : '' ?></span><?php endif; ?><span class="fs-sub">import ran <?= h($fmtS($run)) ?><?= trim((string)($r['lastrunstatus'] ?? '')) !== '' ? ' &middot; ' . h(trim((string)$r['lastrunstatus'])) : '' ?></span></td>
<td data-v="<?= h($dd) ?>"><?= h($fmtD($dd)) ?><?php if (is_numeric($bh) || is_numeric($lg)): ?><span class="fs-sub"><?= is_numeric($bh) ? h($num($bh)) . ' day' . ((float)$bh === 1.0 ? '' : 's') . ' behind' : '' ?><?= is_numeric($lg) ? (is_numeric($bh) ? ' &middot; ' : '') . 'usually ' . h($num($lg)) : '' ?></span><?php endif; ?></td>
<td class="msg"><?= h(trim((string)($r['reason'] ?? ''))) ?></td></tr>
<?php endforeach; ?></tbody></table></div></div>
<?php endforeach; ?>
</div>
<?php bp_sort_js(array_map(function ($i) { return 'fsTbl' . $i; }, range(1, max(1, $pid)))); ?>
<script>(function () { var g = document.getElementById("fsPanes"); if (!g) return;
  Array.prototype.forEach.call(g.querySelectorAll(".fs-pane"), function (p) { var h = p.querySelector("h3"), b = document.createElement("button"); b.type = "button"; b.className = "fs-xb"; b.textContent = "Expand"; b.title = "Show this block at full size";
    b.addEventListener("click", function () { var on = !p.classList.contains("fs-xl"); Array.prototype.forEach.call(g.querySelectorAll(".fs-pane"), function (o) { o.classList.remove("fs-xl"); var ob = o.querySelector(".fs-xb"); if (ob) ob.textContent = "Expand"; }); if (on) { p.classList.add("fs-xl"); b.textContent = "Collapse"; } g.classList.toggle("fs-focus", on); fit(); }); h.appendChild(b); });
  function fit() { g.style.removeProperty("--ph"); g.style.removeProperty("--pf"); var n = g.children.length, cols = Math.max(1, getComputedStyle(g).gridTemplateColumns.split(" ").length), rows = Math.ceil(n / cols), top = g.getBoundingClientRect().top + window.pageYOffset, H = Math.max(360, window.innerHeight - top - 16);
    g.style.setProperty("--ph", Math.max(220, Math.floor((H - (rows - 1) * 8 - 22) / rows)) + "px"); g.style.setProperty("--pf", (H - 22) + "px"); }
  fit(); window.addEventListener("resize", fit); window.addEventListener("load", fit); })();</script>
<?php endif; ?>
</div>
<?php dc_end(); require __DIR__ . '/../../includes/footer.php'; ?>
