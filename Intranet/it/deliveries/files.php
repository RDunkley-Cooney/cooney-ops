<?php
/**
 * IT > Data Check > Import History: every file, report and data load received, one row each (dbo.FeedDeliveryItem), newest first.
 * Filters: days, feed, kind, result, search. Click a feed or a row for that import's details (run.php). Export CSV. Read only (report_ro).
 */
$pageTitle = 'Data Check - Files received';
$dvBuild = 'build 1988';
require __DIR__ . '/../../includes/functions.php';
require_page_access('it-deliveries');
require_once __DIR__ . '/../../includes/ui.php';
require_once __DIR__ . '/nav.php';
require __DIR__ . '/../../payroll/brokers/lib.php';   // bp_sort_js()
$pdo = get_pdo();
$self = BASE_URL . '/it/deliveries/';
$realToday = date('Y-m-d'); $dOk = function ($v) use ($realToday) { return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) && $v <= $realToday && $v >= date('Y-m-d', strtotime('-400 days')); };
$toD = $dOk($_GET['to'] ?? '') ? $_GET['to'] : $realToday;
$fromD = $dOk($_GET['from'] ?? '') ? $_GET['from'] : (isset($_GET['days']) && (int)$_GET['days'] > 0 && (int)$_GET['days'] <= 400 ? date('Y-m-d', strtotime($toD . ' -' . ((int)$_GET['days'] - 1) . ' days')) : $toD);
if ($fromD > $toD) $fromD = $toD;
$days = (int)round((strtotime($toD) - strtotime($fromD)) / 86400) + 1;
$fFeed = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_GET['feed'] ?? '')); if (strlen($fFeed) > 60) $fFeed = '';
$fKind = in_array($_GET['kind'] ?? '', ['all', 'data'], true) ? $_GET['kind'] : 'files';   // files and reports (default) / data loads / all
$fRes = in_array($_GET['res'] ?? '', ['ok', 'empty', 'failed', 'bad'], true) ? $_GET['res'] : '';
$fQ = trim((string)($_GET['q'] ?? '')); if (strlen($fQ) > 60) $fQ = substr($fQ, 0, 60);
$toTime = function ($v) { $x = preg_replace('/\s+/', ' ', preg_replace('/:(AM|PM)$/i', ' $1', trim((string)$v))); $t = strtotime($x); return $t ?: false; };
$sk = function ($s) { return strtolower(preg_replace('/[^a-z]/i', '', (string)$s)); };

$errs = []; $feeds = []; $info = [];
try { foreach ($pdo->query("SELECT ExpectID, FeedName, Category, Kind, TaskNumber FROM dbo.vFeedLastSeen")->fetchAll(PDO::FETCH_ASSOC) as $f) $info[(string)$f['ExpectID']] = $f; }
catch (Throwable $e) { $errs[] = 'The feed list could not be read (' . $dvBuild . '): ' . safe_err($e); }
$rows = [];
try {
    $hasLag = true; try { $pdo->query("SELECT TOP 1 LoadLagDays FROM dbo.FeedDeliveryItem")->fetchAll(); } catch (Throwable $e) { $hasLag = false; }
    $w = "ReceivedAt IS NOT NULL AND ReceivedAt >= :a AND ReceivedAt < :b"; $p = [':a' => $fromD, ':b' => date('Y-m-d', strtotime($toD . ' +1 day'))];
    if ($fFeed !== '') { $w .= " AND ExpectID = :f"; $p[':f'] = $fFeed; }
    $st = $pdo->prepare("SELECT TOP 5000 ExpectID, CONVERT(varchar(10), ItemDate, 23) AS D, CONVERT(varchar(16), ReceivedAt, 120) AS A, ItemName, ItemRows, Result, Detail, " . ($hasLag ? 'LoadLagDays' : 'CAST(NULL AS int)') . " AS L FROM dbo.FeedDeliveryItem WHERE $w ORDER BY ReceivedAt DESC");
    $st->execute($p);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $i = $info[(string)$r['ExpectID']] ?? null; $isData = $i && (string)$i['Kind'] === 'Data';
        if ($fKind === 'files' && $isData) continue; if ($fKind === 'data' && !$isData) continue;
        if ($fQ !== '' && stripos((string)$r['ItemName'] . ' ' . (string)($i['FeedName'] ?? $r['ExpectID']) . ' ' . (string)$r['Detail'], $fQ) === false) continue;
        $r['_feed'] = $i ? (string)$i['FeedName'] : (string)$r['ExpectID']; $r['_cat'] = $i ? (string)$i['Category'] : ''; $rows[] = $r;
    }
} catch (Throwable $e) { $errs[] = 'The import history could not be read (' . $dvBuild . '): ' . safe_err($e); }

$catBad = []; $catHas = []; foreach ($rows as $r) { $c0 = $r['_cat'] !== '' ? $r['_cat'] : 'Other'; $catHas[$c0] = ($catHas[$c0] ?? 0) + 1; $k0 = $sk($r['Result']); if ($k0 === 'empty' || $k0 === 'failed') $catBad[$c0] = ($catBad[$c0] ?? 0) + 1; }   // per box, before the result filter
$nOk = 0; $nEmpty = 0; $nFail = 0; $nAll = count($rows);   // counted before the result filter, so each number stays the same when you click one
foreach ($rows as $r) { $k = $sk($r['Result']); if ($k === 'ok') $nOk++; elseif ($k === 'empty') $nEmpty++; elseif ($k === 'failed') $nFail++; }
if ($fRes !== '') $rows = array_values(array_filter($rows, function ($r) use ($fRes, $sk) { $k = $sk($r['Result']); return $fRes === 'bad' ? ($k === 'empty' || $k === 'failed') : $k === $fRes; }));
if (($_GET['csv'] ?? '') === '1') {
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="import-history-' . date('Ymd') . '.csv"');
    $o = fopen('php://output', 'w'); fputcsv($o, ['Received', 'Data day', 'Feed', 'Category', 'File', 'Rows', 'Result', 'Loaded days late', 'What the import said']);
    foreach ($rows as $r) fputcsv($o, [$r['A'], $r['D'], $r['_feed'], $r['_cat'], $r['ItemName'], $r['ItemRows'], $r['Result'], $r['L'], $r['Detail']]);
    exit;
}
$nRows = 0; foreach ($rows as $r) $nRows += (int)$r['ItemRows'];
$mk = function ($name, $opts, $sel) { $o = ''; foreach ($opts as $v => $l) $o .= '<option value="' . h((string)$v) . '"' . ((string)$v === (string)$sel ? ' selected' : '') . '>' . h($l) . '</option>'; return '<select name="' . h($name) . '" class="month-select">' . $o . '</select>'; };
$feedOpts = ['' => 'All feeds']; $fs = $info; uasort($fs, function ($a, $b) { return strcmp((string)$a['FeedName'], (string)$b['FeedName']); }); foreach ($fs as $id => $f) $feedOpts[$id] = (string)$f['FeedName'];
$csvUrl = $self . 'files.php?' . http_build_query(array_merge($_GET, ['csv' => '1']));
$breadcrumb = '<a href="' . BASE_URL . '/it/">IT</a> / <a href="' . h($self) . '">Data Check</a> / Files received';
require __DIR__ . '/../../includes/header.php';
?>
<style>
.dim { color: var(--ink-soft); }
.bp-table th, .bp-table td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; } .bp-table td.msg { white-space: normal; min-width: 260px; max-width: 560px; }
.bp-table th { padding: 5px 8px; cursor: pointer; user-select: none; } .bp-table th:hover { text-decoration: underline; }
.bp-table th.s-asc::after { content: " \25B2"; font-size: 9px; } .bp-table th.s-desc::after { content: " \25BC"; font-size: 9px; }
.bp-table td.num, .bp-table th.num { text-align: right; font-family: var(--font-mono); }
.bp-link { color: var(--accent); font-weight: 600; text-decoration: none; }
.dv-pill { display: inline-block; font-size: 11px; font-weight: 700; padding: 1px 8px; border-radius: 9px; }
.dv-pill.ok { background: #cfe9d8; color: #1f5f3a; } .dv-pill.bad { background: #f6cfc9; color: #8f2a20; } .dv-pill.na { background: #eceff3; color: #5b6472; }
.fl-panes { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; align-items: stretch; padding: 8px 12px 14px; grid-auto-rows: var(--ph, 60vh); }
.fl-pane { background: #fff; border: 1px solid var(--line); border-radius: 8px; padding: 10px 12px; min-width: 0; min-height: 0; display: flex; flex-direction: column; overflow: hidden; }
.fl-pane .table-scroll { flex: 1 1 auto; min-height: 0; max-height: none !important; height: auto !important; overflow-x: hidden; overflow-y: auto; }
.fl-pane h3 { margin: 0 0 6px; font-size: 12px; font-weight: 700; color: var(--ink-soft); text-transform: uppercase; letter-spacing: .04em; display: flex; align-items: center; gap: 8px; } .fl-pane h3 .dv-pill { text-transform: none; letter-spacing: 0; }
.fl-xb { margin-left: auto; font: inherit; font-size: 11px; font-weight: 600; text-transform: none; letter-spacing: 0; padding: 1px 8px; border: 1px solid var(--line); border-radius: 6px; background: var(--panel, #fff); color: var(--accent); cursor: pointer; } .fl-xb:hover { background: var(--accent-soft, #E5EDF3); }
.fl-panes.fl-focus { grid-template-columns: minmax(0, 1fr); grid-auto-rows: var(--pf, 80vh); } .fl-panes.fl-focus .fl-pane:not(.fl-xl) { display: none; }
.fl-pane .bp-table { width: 100%; table-layout: auto; } .fl-pane .bp-table th, .fl-pane .bp-table td { white-space: normal; vertical-align: top; } .fl-pane .bp-table td:first-child, .fl-pane .bp-table th:first-child { white-space: nowrap; }
.fl-pane .bp-table thead th { white-space: nowrap; padding: 2px 8px; line-height: 1.2; height: 22px; } .fl-pane .bp-table td.msg { min-width: 0; max-width: none; width: 30%; }
.fl-pane .fl-sub { display: block; color: var(--ink-soft); font-weight: 400; word-break: break-word; }
</style>
<div class="pp-full"></div>
<?php require_once __DIR__ . "/nav.php"; dc_start(); ?>
<?php
echo '<form method="get" id="fForm"><header class="ui-filters"><button type="button" class="filters-toggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button><div class="controls">';
echo '<div class="control-group"><span class="control-group-label">From</span><div class="control-group-row"><input type="date" name="from" value="' . h($fromD) . '" max="' . h($realToday) . '" class="month-select" style="padding:2px 6px"></div><span class="control-group-label">To</span><div class="control-group-row"><input type="date" name="to" value="' . h($toD) . '" max="' . h($realToday) . '" class="month-select" style="padding:2px 6px">' . ($fromD !== $realToday || $toD !== $realToday ? ' <a class="bp-link" href="' . h($self . 'files.php') . '">Today</a>' : '') . '</div></div>';
echo '<div class="control-group"><span class="control-group-label">Show</span><div class="control-group-row">' . $mk('feed', $feedOpts, $fFeed) . $mk('kind', ['files' => 'Files and reports', 'data' => 'Data loads', 'all' => 'Everything'], $fKind) . $mk('res', ['' => 'Any result', 'ok' => 'Loaded', 'bad' => 'Empty or failed', 'empty' => 'Empty', 'failed' => 'Failed'], $fRes) . '<input type="text" class="text-input" name="q" value="' . h($fQ) . '" placeholder="Search file, feed, message" style="width:190px"></div></div>';
echo '</div></header></form>';
echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#fForm select, #fForm input[type=date]"), function (i) { i.addEventListener("change", function () { i.form.submit(); }); }); Array.prototype.forEach.call(document.querySelectorAll("#fForm input[name=q]"), function (i) { i.addEventListener("keydown", function (e) { if (e.key === "Enter") i.form.submit(); }); });</script>';
foreach ($errs as $e) echo '<p class="bad" style="margin:6px 16px">' . h($e) . '</p>';
$tile = function ($res, $label, $val, $cls) use ($fRes, $self, $fromD, $toD, $fFeed, $fKind, $fQ) {   // click a number to list just those files; click it again (or Received) to show them all
    $on = $res !== '' && $fRes === $res;
    $q = ['from' => $fromD, 'to' => $toD] + ($fFeed !== '' ? ['feed' => $fFeed] : []) + ($fKind !== 'files' ? ['kind' => $fKind] : []) + ($fQ !== '' ? ['q' => $fQ] : []) + (($res !== '' && !$on) ? ['res' => $res] : []);
    return '<a class="stat' . ($on ? ' on' : '') . '" href="' . h($self . 'files.php?' . http_build_query($q)) . '" style="text-decoration:none;color:inherit;cursor:pointer"><span class="k">' . $label . '</span><span class="v' . ($cls !== '' ? ' ' . $cls : '') . '">' . $val . '</span></a>';
};
echo '<div class="stat-bar">' . $tile('', 'Received', $nAll, '') . $tile('ok', 'Loaded', $nOk, '') . $tile('empty', 'Empty', $nEmpty, $nEmpty ? 'flag' : '') . $tile('failed', 'Failed', $nFail, $nFail ? 'flag' : '')
    . '<div class="stat" style="cursor:default"><span class="k">Rows</span><span class="v">' . number_format($nRows) . '</span></div></div>';
dc_tabs('files');
?>
<div><?php if (count($rows) >= 5000): ?><p class="dim" style="margin:6px 12px">The newest 5,000 are shown.</p><?php endif; ?>
<?php if (!$catHas && !$errs): ?><p class="dim" style="margin:6px 12px">Nothing was received in this period.</p><?php elseif ($catHas):
$byCat = []; foreach ($rows as $r) $byCat[$r['_cat'] !== '' ? $r['_cat'] : 'Other'][] = $r; foreach (array_keys($catHas) as $c0) if (!isset($byCat[$c0])) $byCat[$c0] = [];
ksort($byCat); $pid = 0; $capN = 250; $paneRows = max(1, (int)ceil(count($byCat) / 2)); ?>
<div class="fl-panes" id="flPanes" style="--ph: calc((100vh - 250px - <?= $paneRows * 8 ?>px) / <?= $paneRows ?>); --pf: calc(100vh - 250px);">
<?php foreach ($byCat as $cat => $cr): $pid++; $nb = (int)($catBad[$cat] ?? 0); ?>
<div class="fl-pane"><h3><?= h($cat) ?> <span class="dim">&middot; <?= number_format((int)($catHas[$cat] ?? 0)) ?> file<?= ($catHas[$cat] ?? 0) === 1 ? '' : 's' ?></span> <?= $fRes !== '' ? (count($cr) ? '<span class="dv-pill ' . ($fRes === 'ok' ? 'ok' : 'bad') . '">' . count($cr) . ' match' . (count($cr) === 1 ? '' : 'es') . '</span>' : '<span class="dv-pill na">None</span>') : ($nb ? '<span class="dv-pill bad">' . $nb . ' empty or failed</span>' : '<span class="dv-pill ok">&#10003; All good</span>') ?></h3>
<div class="table-scroll"><table class="report-table bp-table" id="fTbl<?= $pid ?>"><thead><tr><th>Result</th><th>Feed and file</th><th>Received</th><th>Rows</th><th>What the import said</th></tr></thead><tbody>
<?php if (!$cr): ?><tr><td colspan="5" class="dim">Nothing matches.</td></tr><?php endif; foreach (array_slice($cr, 0, $capN) as $r): $k = $sk($r['Result']); $t = $toTime($r['A']); ?>
<tr><td data-v="<?= h((string)$r['Result']) ?>"><span class="dv-pill <?= $k === 'ok' ? 'ok' : (in_array($k, ['empty', 'failed'], true) ? 'bad' : 'na') ?>"><?= $k === 'ok' ? '&#10003; Loaded' : h((string)$r['Result']) ?></span></td>
<td><a class="bp-link" href="<?= h($self . 'run.php?' . http_build_query(['e' => (string)$r['ExpectID'], 'd' => $r['D']])) ?>"><?= h($r['_feed']) ?></a><span class="fl-sub"><b><?= h(trim((string)$r['ItemName'])) ?></b></span></td>
<td data-v="<?= h((string)$r['A']) ?>"><?= h($t ? date('M j, g:i A', $t) : '') ?><span class="fl-sub">data day <?= h((string)$r['D']) ?><?= $r['L'] === null ? '' : ' &middot; ' . (int)$r['L'] . ' day' . ((int)$r['L'] === 1 ? '' : 's') . ' late' ?></span></td>
<td class="num" data-v="<?= (int)$r['ItemRows'] ?>"><?= $r['ItemRows'] === null ? '' : number_format((int)$r['ItemRows']) ?></td><td class="msg"><?= h(trim((string)$r['Detail'])) ?></td></tr>
<?php endforeach; if (count($cr) > $capN): ?><tr><td colspan="5" class="dim">Showing the newest <?= $capN ?> of <?= number_format(count($cr)) ?>. Use the filters above to narrow the list.</td></tr><?php endif; ?></tbody></table></div></div>
<?php endforeach; ?>
</div>
<?php bp_sort_js(array_map(function ($i) { return 'fTbl' . $i; }, range(1, max(1, $pid)))); ?>
<script>(function () { var g = document.getElementById("flPanes"); if (!g) return;
  Array.prototype.forEach.call(g.querySelectorAll(".fl-pane"), function (p) { var h = p.querySelector("h3"), b = document.createElement("button"); b.type = "button"; b.className = "fl-xb"; b.textContent = "Expand"; b.title = "Show this block at full size";
    b.addEventListener("click", function () { var on = !p.classList.contains("fl-xl"); Array.prototype.forEach.call(g.querySelectorAll(".fl-pane"), function (o) { o.classList.remove("fl-xl"); var ob = o.querySelector(".fl-xb"); if (ob) ob.textContent = "Expand"; }); if (on) { p.classList.add("fl-xl"); b.textContent = "Collapse"; } g.classList.toggle("fl-focus", on); fit(); }); h.appendChild(b); });
  function fit() { g.style.removeProperty("--ph"); g.style.removeProperty("--pf"); var n = g.children.length, cols = Math.max(1, getComputedStyle(g).gridTemplateColumns.split(" ").length), rows = Math.ceil(n / cols), top = g.getBoundingClientRect().top + window.pageYOffset, H = Math.max(360, window.innerHeight - top - 16);
    g.style.setProperty("--ph", Math.max(220, Math.floor((H - (rows - 1) * 8 - 22) / rows)) + "px"); g.style.setProperty("--pf", (H - 22) + "px"); }
  fit(); window.addEventListener("resize", fit); window.addEventListener("load", fit); })();</script>
<?php endif; ?>
</div>
<?php dc_end(); require __DIR__ . '/../../includes/footer.php'; ?>
