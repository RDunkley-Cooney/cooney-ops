<?php
/**
 * IT > Data Check > Import History (runs): one row per import run with counts that add up, from the Data chat's dbo.vFeedRun (phase 1 of their reply).
 * RowsReceived = Inserted + Updated + Rejected + Duplicate + Skipped. Complete / Partial / Failed / Running (Stalled after 2 hours). Until the view exists, files.php shows the files received instead.
 * Filters: period, feed, status, search. Export CSV. Read only (report_ro).
 */
$pageTitle = 'Data Check - Import runs';
$dvBuild = 'build 1984';
require __DIR__ . '/../../includes/functions.php';
require_page_access('it-deliveries');
require_once __DIR__ . '/../../includes/ui.php';
require_once __DIR__ . '/nav.php';
require __DIR__ . '/../../payroll/brokers/lib.php';   // bp_sort_js()
$pdo = get_pdo();
$self = BASE_URL . '/it/deliveries/';
$realToday = date('Y-m-d'); $dOk = function ($v) use ($realToday) { return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) && $v <= $realToday && $v >= date('Y-m-d', strtotime('-400 days')); };
$toD = $dOk($_GET['to'] ?? '') ? $_GET['to'] : $realToday;
$fromD = $dOk($_GET['from'] ?? '') ? $_GET['from'] : (isset($_GET['days']) && in_array((int)$_GET['days'], [1, 2, 7, 14, 35, 90], true) ? date('Y-m-d', strtotime($toD . ' -' . ((int)$_GET['days'] - 1) . ' days')) : $toD);
if ($fromD > $toD) $fromD = $toD;
$days = (int)round((strtotime($toD) - strtotime($fromD)) / 86400) + 1;
$fFeed = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_GET['feed'] ?? '')); if (strlen($fFeed) > 60) $fFeed = '';
$fSt = in_array($_GET['st'] ?? '', ['Complete', 'Partial', 'Failed', 'Running', 'Stalled'], true) ? $_GET['st'] : '';
$fQ = trim((string)($_GET['q'] ?? '')); if (strlen($fQ) > 60) $fQ = substr($fQ, 0, 60);
$toTime = function ($v) { $x = preg_replace('/\s+/', ' ', preg_replace('/:(AM|PM)$/i', ' $1', trim((string)$v))); $t = strtotime($x); return $t ?: false; };
$g = function (array $r, $k, $def = null) { return array_key_exists($k, $r) && $r[$k] !== null ? $r[$k] : $def; };
$errs = []; $info = []; $rows = []; $has = true;
try { foreach ($pdo->query("SELECT ExpectID, FeedName, Category FROM dbo.vFeedLastSeen")->fetchAll(PDO::FETCH_ASSOC) as $f) $info[(string)$f['ExpectID']] = $f; } catch (Throwable $e) { $errs[] = 'The feed list could not be read (' . $dvBuild . '): ' . safe_err($e); }
try { $pdo->query("SELECT TOP 1 RunID FROM dbo.vFeedRun")->fetchAll(); } catch (Throwable $e) { $has = false; $errs[] = 'The run record (dbo.vFeedRun) could not be read (' . $dvBuild . '): ' . safe_err($e) . ' If it says permission denied, the Data chat needs to grant SELECT on dbo.vFeedRun to the report_ro login.'; }
try {
    $w = "StartedAt >= :a AND StartedAt < :b"; $p = [':a' => $fromD, ':b' => date('Y-m-d', strtotime($toD . ' +1 day'))];
    if ($fFeed !== '') { $w .= " AND ExpectID = :f"; $p[':f'] = $fFeed; }
    $st = $pdo->prepare("SELECT TOP 5000 * FROM dbo.vFeedRun WHERE $w ORDER BY StartedAt DESC"); $st->execute($p);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $i = $info[(string)$g($r, 'ExpectID', '')] ?? null; $r['_feed'] = $i ? (string)$i['FeedName'] : (string)$g($r, 'ExpectID', ''); $r['_cat'] = $i ? (string)$i['Category'] : '';
        if ($fQ !== '' && stripos($r['_feed'] . ' ' . $g($r, 'ItemName', '') . ' ' . $g($r, 'StatusDetail', ''), $fQ) === false) continue; $rows[] = $r; }
} catch (Throwable $e) { $errs[] = 'The runs could not be read (' . $dvBuild . '): ' . safe_err($e); }
$catBad = []; $catHas = []; foreach ($rows as $r) { $c0 = $r['_cat'] !== '' ? $r['_cat'] : 'Other'; $catHas[$c0] = ($catHas[$c0] ?? 0) + 1; if ((string)$g($r, 'Status', '') === 'Failed' || (int)$g($r, 'Stalled', 0) === 1) $catBad[$c0] = ($catBad[$c0] ?? 0) + 1; }   // per box, before any filter
$n = ['Complete' => 0, 'Partial' => 0, 'Failed' => 0, 'Running' => 0]; $nSt = 0;   // counted before the status filter, so each number stays the same when you click one
foreach ($rows as $r) { $s = (string)$g($r, 'Status', ''); if (isset($n[$s])) $n[$s]++; if ((int)$g($r, 'Stalled', 0) === 1) $nSt++; }
if ($fSt !== '') $rows = array_values(array_filter($rows, function ($r) use ($fSt, $g) { return $fSt === 'Stalled' ? (int)$g($r, 'Stalled', 0) === 1 : (string)$g($r, 'Status', '') === $fSt; }));
if (($_GET['csv'] ?? '') === '1') {
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="import-runs-' . date('Ymd') . '.csv"');
    $o = fopen('php://output', 'w'); fputcsv($o, ['Run', 'Started', 'Finished', 'Feed', 'File', 'Status', 'Received', 'Inserted', 'Updated', 'Rejected', 'Duplicate', 'Skipped', 'Detail', 'File hash']);
    foreach ($rows as $r) fputcsv($o, [$g($r, 'RunID'), $g($r, 'StartedAt'), $g($r, 'FinishedAt'), $r['_feed'], $g($r, 'ItemName'), $g($r, 'Status'), $g($r, 'RowsReceived'), $g($r, 'RowsInserted'), $g($r, 'RowsUpdated'), $g($r, 'RowsRejected'), $g($r, 'RowsDuplicate'), $g($r, 'RowsSkipped'), $g($r, 'StatusDetail'), $g($r, 'FileHash')]); exit;
}
$tR = 0; $tRej = 0; foreach ($rows as $r) { $tR += (int)$g($r, 'RowsReceived', 0); $tRej += (int)$g($r, 'RowsRejected', 0); }
$mk = function ($name, $opts, $sel) { $o = ''; foreach ($opts as $v => $l) $o .= '<option value="' . h((string)$v) . '"' . ((string)$v === (string)$sel ? ' selected' : '') . '>' . h($l) . '</option>'; return '<select name="' . h($name) . '" class="month-select">' . $o . '</select>'; };
$feedOpts = ['' => 'All feeds']; $fs = $info; uasort($fs, function ($a, $b) { return strcmp((string)$a['FeedName'], (string)$b['FeedName']); }); foreach ($fs as $id => $f) $feedOpts[$id] = (string)$f['FeedName'];
$csvUrl = $self . 'runs.php?' . http_build_query(array_merge($_GET, ['csv' => '1']));
$breadcrumb = '<a href="' . BASE_URL . '/it/">IT</a> / <a href="' . h($self) . '">Data Check</a> / Import runs';
require __DIR__ . '/../../includes/header.php';
?>
<style>
.dim { color: var(--ink-soft); } .bp-link { color: var(--accent); font-weight: 600; text-decoration: none; }
.bp-table th, .bp-table td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; } .bp-table th { padding: 5px 8px; cursor: pointer; user-select: none; } .bp-table th:hover { text-decoration: underline; }
.bp-table th.s-asc::after { content: " \25B2"; font-size: 9px; } .bp-table th.s-desc::after { content: " \25BC"; font-size: 9px; }
.bp-table td.num, .bp-table th.num { text-align: right; font-family: var(--font-mono); } .bp-table td.msg { white-space: normal; min-width: 240px; max-width: 480px; }
.dv-pill { display: inline-block; font-size: 11px; font-weight: 700; padding: 1px 8px; border-radius: 9px; } .dv-pill.ok { background: #cfe9d8; color: #1f5f3a; } .dv-pill.warn { background: #fbeabd; color: #7a5300; } .dv-pill.bad { background: #f6cfc9; color: #8f2a20; } .dv-pill.run { background: #dce8ff; color: #1a4fc4; }
.rn-panes { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; align-items: stretch; padding: 8px 12px 14px; grid-auto-rows: var(--ph, 60vh); }
.rn-pane { background: #fff; border: 1px solid var(--line); border-radius: 8px; padding: 10px 12px; min-width: 0; min-height: 0; display: flex; flex-direction: column; overflow: hidden; }
.rn-pane .table-scroll { flex: 1 1 auto; min-height: 0; max-height: none !important; height: auto !important; overflow-x: hidden; overflow-y: auto; }
.rn-pane h3 { margin: 0 0 6px; font-weight: 700; color: var(--ink-soft); text-transform: uppercase; letter-spacing: .04em; display: flex; align-items: center; gap: 8px; } .rn-pane h3 .dv-pill { text-transform: none; letter-spacing: 0; }
.rn-xb { margin-left: auto; font: inherit; font-weight: 600; text-transform: none; letter-spacing: 0; padding: 1px 8px; border: 1px solid var(--line); border-radius: 6px; background: var(--panel, #fff); color: var(--accent); cursor: pointer; } .rn-xb:hover { background: var(--accent-soft, #E5EDF3); }
.rn-panes.rn-focus { grid-template-columns: minmax(0, 1fr); grid-auto-rows: var(--pf, 80vh); } .rn-panes.rn-focus .rn-pane:not(.rn-xl) { display: none; }
.rn-pane .bp-table { width: 100%; table-layout: auto; } .rn-pane .bp-table th, .rn-pane .bp-table td { white-space: normal; vertical-align: top; } .rn-pane .bp-table td:first-child, .rn-pane .bp-table th:first-child { white-space: nowrap; }
.rn-pane .bp-table thead th { white-space: nowrap; padding: 2px 8px; line-height: 1.2; height: 22px; } .rn-pane .bp-table td.msg { min-width: 0; max-width: none; width: 28%; }
.rn-pane .rn-sub { display: block; color: var(--ink-soft); font-weight: 400; word-break: break-word; }
.rn-pane, .rn-pane .bp-table, .rn-pane .bp-table th, .rn-pane .bp-table td, .rn-pane .bp-table a, .rn-pane .bp-table b, .rn-pane .rn-sub, .rn-pane .dv-pill, .rn-pane h3, .rn-pane .rn-xb { font-size: 12.5px !important; line-height: 1.3; }
</style>
<div class="pp-full"></div>
<?php require_once __DIR__ . "/nav.php"; dc_start(); ?>
<?php
echo '<form method="get" id="rnForm"><header class="ui-filters"><button type="button" class="filters-toggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button><div class="controls">';
echo '<div class="control-group"><span class="control-group-label">From</span><div class="control-group-row"><input type="date" name="from" value="' . h($fromD) . '" max="' . h($realToday) . '" class="month-select" style="padding:2px 6px"></div><span class="control-group-label">To</span><div class="control-group-row"><input type="date" name="to" value="' . h($toD) . '" max="' . h($realToday) . '" class="month-select" style="padding:2px 6px">' . ($fromD !== $realToday || $toD !== $realToday ? ' <a class="bp-link" href="' . h($self . 'runs.php') . '">Today</a>' : '') . '</div></div>';
echo '<div class="control-group"><span class="control-group-label">Show</span><div class="control-group-row">' . $mk('feed', $feedOpts, $fFeed) . $mk('st', ['' => 'Any status', 'Complete' => 'Complete', 'Partial' => 'Partial', 'Failed' => 'Failed', 'Running' => 'Running', 'Stalled' => 'Stalled'], $fSt) . '<input type="text" class="text-input" name="q" value="' . h($fQ) . '" placeholder="Search file, feed, message" style="width:190px"></div></div>';
echo '</div></header></form>';
echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#rnForm select, #rnForm input[type=date]"), function (i) { i.addEventListener("change", function () { i.form.submit(); }); }); Array.prototype.forEach.call(document.querySelectorAll("#rnForm input[name=q]"), function (i) { i.addEventListener("keydown", function (e) { if (e.key === "Enter") i.form.submit(); }); });</script>';
foreach ($errs as $e) echo '<p class="bad" style="margin:6px 16px">' . h($e) . '</p>';
$tile = function ($st, $label, $val, $cls) use ($fSt, $self, $fromD, $toD, $fFeed, $fQ) {   // click a number to list just those runs; click it again (or Runs) to show them all
    $on = $st !== '' && $fSt === $st;
    $q = ['from' => $fromD, 'to' => $toD] + ($fFeed !== '' ? ['feed' => $fFeed] : []) + ($fQ !== '' ? ['q' => $fQ] : []) + (($st !== '' && !$on) ? ['st' => $st] : []);
    return '<a class="stat' . ($on ? ' on' : '') . '" href="' . h($self . 'runs.php?' . http_build_query($q)) . '" style="text-decoration:none;color:inherit;cursor:pointer"><span class="k">' . $label . '</span><span class="v' . ($cls !== '' ? ' ' . $cls : '') . '">' . $val . '</span></a>';
};
$plain = function ($label, $val, $cls) { return '<div class="stat" style="cursor:default"><span class="k">' . $label . '</span><span class="v' . ($cls !== '' ? ' ' . $cls : '') . '">' . $val . '</span></div>'; };
echo '<div class="stat-bar">' . $tile('', 'Runs', count($rows), '') . $tile('Complete', 'Complete', $n['Complete'], '') . $tile('Partial', 'Partial', $n['Partial'], $n['Partial'] ? 'amber' : '') . $tile('Failed', 'Failed', $n['Failed'], $n['Failed'] ? 'flag' : '')
    . $tile('Running', 'Running', $n['Running'], '') . ($nSt ? $tile('Stalled', 'Stalled', $nSt, 'flag') : '') . $plain('Rows received', number_format($tR), '') . $plain('Rows rejected', number_format($tRej), $tRej ? 'flag' : '') . '</div>';
dc_tabs('files');
?>
<div>
<?php if (!$catHas && !$errs): ?><p class="dim" style="margin:6px 12px">No runs in this period.</p><?php elseif ($catHas):
$byCat = []; foreach ($rows as $r) $byCat[$r['_cat'] !== '' ? $r['_cat'] : 'Other'][] = $r; foreach (array_keys($catHas) as $c0) if (!isset($byCat[$c0])) $byCat[$c0] = [];
ksort($byCat); $pid = 0; $capN = 250; $paneRows = max(1, (int)ceil(count($byCat) / 2)); ?>
<div class="rn-panes" id="rnPanes" style="--ph: calc((100vh - 250px - <?= $paneRows * 8 ?>px) / <?= $paneRows ?>); --pf: calc(100vh - 250px);">
<?php foreach ($byCat as $cat => $cr): $pid++; $nb = (int)($catBad[$cat] ?? 0); ?>
<div class="rn-pane"><h3><?= h($cat) ?> <span class="dim">&middot; <?= number_format((int)($catHas[$cat] ?? 0)) ?> run<?= ($catHas[$cat] ?? 0) === 1 ? '' : 's' ?></span> <?= $fSt !== '' ? (count($cr) ? '<span class="dv-pill ' . ($fSt === 'Complete' ? 'ok' : ($fSt === 'Partial' ? 'warn' : ($fSt === 'Running' ? 'na' : 'bad'))) . '">' . count($cr) . ' match' . (count($cr) === 1 ? '' : 'es') . '</span>' : '<span class="dv-pill na">None</span>') : ($nb ? '<span class="dv-pill bad">' . $nb . ' failed or stalled</span>' : '<span class="dv-pill ok">&#10003; All good</span>') ?></h3>
<div class="table-scroll"><table class="report-table bp-table" id="rnTbl<?= $pid ?>"><thead><tr><th>Result</th><th>Feed and file</th><th>Started</th><th>Rows</th><th>Detail</th></tr></thead><tbody>
<?php if (!$cr): ?><tr><td colspan="5" class="dim">No runs match.</td></tr><?php endif; foreach (array_slice($cr, 0, $capN) as $r): $s = (string)$g($r, 'Status', ''); $stl = (int)$g($r, 'Stalled', 0) === 1; $t = $toTime($g($r, 'StartedAt', '')); $t2 = $toTime($g($r, 'FinishedAt', '')); $rej = (int)$g($r, 'RowsRejected', 0);
    $cl = $stl ? 'bad' : ($s === 'Complete' ? 'ok' : ($s === 'Partial' ? 'warn' : ($s === 'Running' ? 'run' : 'bad'))); $ic = $stl ? '&#9201; Stalled' : ($s === 'Complete' ? '&#10003; Complete' : ($s === 'Partial' ? '&#9888; Partial' : ($s === 'Running' ? '&#9679; Running' : '&#10005; ' . h($s)))); $dayS = $t ? date('Y-m-d', $t) : ''; ?>
<tr><td data-v="<?= h($stl ? 'Stalled' : $s) ?>"><span class="dv-pill <?= $cl ?>"><?= $ic ?></span></td>
<td><a class="bp-link" href="<?= h($self . 'run.php?' . http_build_query(['e' => (string)$g($r, 'ExpectID', '')] + ($dayS !== '' ? ['d' => $dayS] : []))) ?>"><?= h($r['_feed']) ?></a><span class="rn-sub"><b><?= h(trim((string)$g($r, 'ItemName', ''))) ?></b></span></td>
<td data-v="<?= h((string)$g($r, 'StartedAt', '')) ?>"><?= h($t ? date('M j, g:i A', $t) : '') ?><?= $t && $t2 ? '<span class="rn-sub">' . max(0, $t2 - $t) . ' seconds</span>' : '' ?></td>
<td data-v="<?= (int)$g($r, 'RowsReceived', 0) ?>"><?= number_format((int)$g($r, 'RowsReceived', 0)) ?> received<span class="rn-sub"><?= number_format((int)$g($r, 'RowsInserted', 0)) ?> inserted &middot; <?= number_format((int)$g($r, 'RowsUpdated', 0)) ?> updated &middot; <?= $rej > 0 ? '<a class="bp-link" style="color:#8f2a20" href="' . h($self . 'exceptions.php?' . http_build_query(['run' => (string)$g($r, 'RunID', ''), 'type' => 'row', 'days' => 90])) . '">' . number_format($rej) . ' rejected</a>' : '0 rejected' ?> &middot; <?= number_format((int)$g($r, 'RowsDuplicate', 0)) ?> duplicate &middot; <?= number_format((int)$g($r, 'RowsSkipped', 0)) ?> skipped</span></td>
<td class="msg"><?= h(trim((string)$g($r, 'StatusDetail', ''))) ?></td></tr>
<?php endforeach; if (count($cr) > $capN): ?><tr><td colspan="5" class="dim">Showing the newest <?= $capN ?> of <?= number_format(count($cr)) ?>. Use the filters above to narrow the list.</td></tr><?php endif; ?></tbody></table></div></div>
<?php endforeach; ?>
</div>
<?php bp_sort_js(array_map(function ($i) { return 'rnTbl' . $i; }, range(1, max(1, $pid)))); ?>
<script>(function () { var g = document.getElementById("rnPanes"); if (!g) return;
  Array.prototype.forEach.call(g.querySelectorAll(".rn-pane"), function (p) { var h = p.querySelector("h3"), b = document.createElement("button"); b.type = "button"; b.className = "rn-xb"; b.textContent = "Expand"; b.title = "Show this block at full size";
    b.addEventListener("click", function () { var on = !p.classList.contains("rn-xl"); Array.prototype.forEach.call(g.querySelectorAll(".rn-pane"), function (o) { o.classList.remove("rn-xl"); var ob = o.querySelector(".rn-xb"); if (ob) ob.textContent = "Expand"; }); if (on) { p.classList.add("rn-xl"); b.textContent = "Collapse"; } g.classList.toggle("rn-focus", on); fit(); }); h.appendChild(b); });
  function fit() { g.style.removeProperty("--ph"); g.style.removeProperty("--pf"); var n = g.children.length, cols = Math.max(1, getComputedStyle(g).gridTemplateColumns.split(" ").length), rows = Math.ceil(n / cols), top = g.getBoundingClientRect().top + window.pageYOffset, H = Math.max(360, window.innerHeight - top - 16);
    g.style.setProperty("--ph", Math.max(220, Math.floor((H - (rows - 1) * 8 - 22) / rows)) + "px"); g.style.setProperty("--pf", (H - 22) + "px"); }
  fit(); window.addEventListener("resize", fit); window.addEventListener("load", fit); })();</script>
<?php endif; ?>
</div>
<?php dc_end(); require __DIR__ . '/../../includes/footer.php'; ?>
