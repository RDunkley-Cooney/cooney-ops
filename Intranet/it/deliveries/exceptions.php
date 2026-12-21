<?php
/**
 * IT > Data Check > Exceptions: everything that went wrong with an import, in one list, newest first:
 *   files that arrived empty or failed (dbo.FeedDeliveryItem), real warnings and errors the imports logged (dbo.TaskExecutionLog, routine ones on dbo.DataHealthWarningIgnore left out),
 *   and feeds the Data chat judges Overdue or Behind (dbo.vFeedLastSeen). Filters: period, type, search. Export CSV. Read only (report_ro).
 */
$pageTitle = 'Data Check - Exceptions';
$dvBuild = 'build 1971';
require __DIR__ . '/../../includes/functions.php';
require_page_access('it-deliveries');
require_once __DIR__ . '/../../includes/ui.php';
require_once __DIR__ . '/nav.php';
require __DIR__ . '/../../payroll/brokers/lib.php';   // bp_sort_js()
$pdo = get_pdo();
$self = BASE_URL . '/it/deliveries/';
$today = date('Y-m-d');
$realToday = date('Y-m-d'); $dOk = function ($v) use ($realToday) { return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) && $v <= $realToday && $v >= date('Y-m-d', strtotime('-400 days')); };
$toD = $dOk($_GET['to'] ?? '') ? $_GET['to'] : $realToday;
$fromD = $dOk($_GET['from'] ?? '') ? $_GET['from'] : (isset($_GET['days']) && (int)$_GET['days'] > 0 && (int)$_GET['days'] <= 400 ? date('Y-m-d', strtotime($toD . ' -' . ((int)$_GET['days'] - 1) . ' days')) : $toD);
if ($fromD > $toD) $fromD = $toD;
$days = (int)round((strtotime($toD) - strtotime($fromD)) / 86400) + 1;
$fType = in_array($_GET['type'] ?? '', ['file', 'warning', 'error', 'missing', 'row'], true) ? $_GET['type'] : '';
$fRun = (int)($_GET['run'] ?? 0); $fAllRows = ($_GET['rows'] ?? '') === 'all' || $fRun > 0;
$canEdit = function_exists('user_can_access_page') && user_can_access_page('it-deliveries-edit');
$fQ = trim((string)($_GET['q'] ?? '')); if (strlen($fQ) > 60) $fQ = substr($fQ, 0, 60);
$toTime = function ($v) { $x = preg_replace('/\s+/', ' ', preg_replace('/:(AM|PM)$/i', ' $1', trim((string)$v))); $t = strtotime($x); return $t ?: false; };
$ymd = function ($v) use ($toTime) { if ($v === null || $v === '') return ''; $t = $toTime($v); return $t ? date('Y-m-d', $t) : ''; };
$sk = function ($s) { return strtolower(preg_replace('/[^a-z]/i', '', (string)$s)); };
$from = $fromD;
$errs = []; $info = []; $byTask = []; $ex = [];
try { foreach ($pdo->query("SELECT * FROM dbo.vFeedLastSeen")->fetchAll(PDO::FETCH_ASSOC) as $f) { $info[(string)$f['ExpectID']] = $f; if ((int)$f['TaskNumber'] > 0 && !isset($byTask[(int)$f['TaskNumber']])) $byTask[(int)$f['TaskNumber']] = $f; } }
catch (Throwable $e) { $errs[] = 'The feed list could not be read (' . $dvBuild . '): ' . safe_err($e); }

// 1. empty and failed files
try {
    $st = $pdo->prepare("SELECT TOP 1000 ExpectID, CONVERT(varchar(10), ItemDate, 23) AS D, CONVERT(varchar(16), ReceivedAt, 120) AS A, ItemName, Result, Detail FROM dbo.FeedDeliveryItem WHERE Result IN ('Empty', 'Failed') AND ReceivedAt IS NOT NULL AND ReceivedAt >= :a ORDER BY ReceivedAt DESC");
    $st->execute([':a' => $from]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $i = $info[(string)$r['ExpectID']] ?? null; if ($i && (int)($i['Active'] ?? 1) !== 1) continue;
        $ex[] = ['t' => 'file', 'at' => (string)$r['A'], 'feed' => $i ? (string)$i['FeedName'] : (string)$r['ExpectID'], 'cat' => $i ? (string)$i['Category'] : '', 'what' => trim((string)$r['ItemName']), 'res' => (string)$r['Result'], 'msg' => trim((string)$r['Detail']), 'url' => $self . 'run.php?' . http_build_query(['e' => (string)$r['ExpectID'], 'd' => $r['D']])]; }
} catch (Throwable $e) { $errs[] = 'The empty and failed files could not be read (' . $dvBuild . '): ' . safe_err($e); }

// 2. warnings and errors in the task log
try {
    $base = "FROM dbo.TaskExecutionLog l WHERE (UPPER(LTRIM(RTRIM(l.LogLevel))) IN ('WARN', 'WARNING', 'ERROR', 'FATAL', 'CRITICAL')) AND l.LogDateTime >= :a AND l.TaskNumber IS NOT NULL";
    $cols = "SELECT TOP 1500 CAST(l.TaskNumber AS int) AS N, UPPER(LTRIM(RTRIM(l.LogLevel))) AS L, CONVERT(varchar(16), l.LogDateTime, 120) AS T, LEFT(l.LogMessage, 400) AS M ";
    $ign = " AND NOT EXISTS (SELECT 1 FROM dbo.DataHealthWarningIgnore g WHERE g.Active = 1 AND (g.TaskNumber IS NULL OR CAST(g.TaskNumber AS varchar(10)) = CAST(l.TaskNumber AS varchar(10))) AND l.LogMessage LIKE g.Pattern AND UPPER(LTRIM(RTRIM(l.LogLevel))) IN ('WARN', 'WARNING'))";
    $ord = " ORDER BY l.LogDateTime DESC";
    try { $st = $pdo->prepare($cols . $base . $ign . $ord); $st->execute([':a' => $from]); } catch (Throwable $e) { $st = $pdo->prepare($cols . $base . $ord); $st->execute([':a' => $from]); $errs[] = 'The ignore list for routine warnings could not be applied, so every warning line is listed.'; }
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $n = (int)$r['N']; $i = $byTask[$n] ?? null; $isW = in_array($r['L'], ['WARN', 'WARNING'], true);
        $ex[] = ['t' => $isW ? 'warning' : 'error', 'at' => (string)$r['T'], 'feed' => $i ? (string)$i['FeedName'] : 'Task ' . $n, 'cat' => $i ? (string)$i['Category'] : '', 'what' => 'Task ' . $n . ($i && !empty($i['TaskName']) ? ' ' . $i['TaskName'] : ''), 'res' => $isW ? 'Warning' : 'Error', 'msg' => trim((string)$r['M']),
            'url' => $i ? $self . 'run.php?' . http_build_query(['e' => (string)$i['ExpectID'], 'd' => $ymd($r['T'])]) : BASE_URL . '/it/deliveries/jobs.php?' . http_build_query(['task' => $n])]; }
} catch (Throwable $e) { $errs[] = 'The task log could not be read (' . $dvBuild . '): ' . safe_err($e); }

// 3. feeds the Data chat judges Overdue or Behind (its own verdict and reason; no schedule here)
foreach ($info as $e => $i) {
    $h = trim((string)($i['Health'] ?? '')); if (!in_array($h, ['Overdue', 'Behind'], true) || (int)($i['Active'] ?? 1) !== 1) continue;
    $dd = $ymd($i['LatestDataDay'] ?? '');
    $ex[] = ['t' => 'missing', 'at' => ($dd !== '' ? $dd : $today) . ' 00:00', 'feed' => (string)$i['FeedName'], 'cat' => (string)$i['Category'], 'what' => $dd !== '' ? 'data through ' . date('D, M j', strtotime($dd)) : 'no good file', 'res' => $h, 'msg' => trim((string)($i['Reason'] ?? '')), 'url' => $self . 'calendar.php?' . http_build_query(['feed' => $e])];
}

// 4. rejected rows (the Data chat's dbo.vFeedRowException; appears once their phase 2 is live for a feed)
try {
    $rw = "SELECT TOP 1500 * FROM dbo.vFeedRowException WHERE DetectedAt >= :a" . ($fRun > 0 ? " AND RunID = :r" : '') . " ORDER BY DetectedAt DESC";
    $st = $pdo->prepare($rw); $st->execute([':a' => $fRun > 0 ? '2020-01-01' : $from] + ($fRun > 0 ? [':r' => $fRun] : []));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $q = []; foreach ($r as $k => $v) $q[strtolower($k)] = $v; $gq = function ($k, $d = '') use ($q) { return isset($q[$k]) && $q[$k] !== null ? $q[$k] : $d; };
        $rs = trim((string)$gq('resolutionstatus', 'Open')); if (!$fAllRows && $rs !== 'Open') continue;
        $i = $info[(string)$gq('expectid')] ?? null; $dy = $ymd($gq('detectedat'));
        $ex[] = ['t' => 'row', 'at' => (string)$gq('detectedat'), 'feed' => $i ? (string)$i['FeedName'] : (string)$gq('expectid'), 'cat' => $i ? (string)$i['Category'] : '', 'what' => trim((string)$gq('itemname')) . ' row ' . $gq('sourcerow'),
            'res' => $rs, 'msg' => trim((string)$gq('errortext')) . ($gq('fieldname') !== '' ? ' [' . $gq('fieldname') . ' = ' . $gq('originalvalue') . ']' : '') . ($gq('recordkey') !== '' ? ' key ' . $gq('recordkey') : '') . ($gq('resolutionnote') !== '' ? ' - note: ' . $gq('resolutionnote') : ''),
            'url' => $self . 'run.php?' . http_build_query(['e' => (string)$gq('expectid')] + ($dy !== '' ? ['d' => $dy] : [])), 'id' => (int)$gq('exceptionid'), 'line' => (string)$gq('originalline')]; }
} catch (Throwable $e) { /* not there yet: rejected rows appear once the Data chat's phase 2 is live */ }

$ex = array_values(array_filter($ex, function ($r) use ($ymd, $toD) { if ($r['t'] === 'missing') return true; $d = $ymd($r['at']); return $d === '' || $d <= $toD; }));
usort($ex, function ($a, $b) { return strcmp($b['at'], $a['at']); });
$cnt = ['file' => 0, 'warning' => 0, 'error' => 0, 'missing' => 0, 'row' => 0]; foreach ($ex as $r) $cnt[$r['t']]++;
$catAll = []; foreach ($ex as $r) { $c0 = $r['cat'] !== '' ? $r['cat'] : 'Other'; $catAll[$c0] = ($catAll[$c0] ?? 0) + 1; }   // per box, before the type filter
$ex = array_values(array_filter($ex, function ($r) use ($fType, $fQ) { if ($fType !== '' && $r['t'] !== $fType) return false; return $fQ === '' || stripos($r['feed'] . ' ' . $r['what'] . ' ' . $r['msg'], $fQ) !== false; }));
if (($_GET['csv'] ?? '') === '1') {
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="exceptions-' . date('Ymd') . '.csv"');
    $o = fopen('php://output', 'w'); fputcsv($o, ['When', 'Type', 'Feed', 'Category', 'What', 'Result', 'Message']);
    foreach ($ex as $r) fputcsv($o, [$r['at'], $r['t'], $r['feed'], $r['cat'], $r['what'], $r['res'], $r['msg']]); exit;
}
$mk = function ($name, $opts, $sel) { $o = ''; foreach ($opts as $v => $l) $o .= '<option value="' . h((string)$v) . '"' . ((string)$v === (string)$sel ? ' selected' : '') . '>' . h($l) . '</option>'; return '<select name="' . h($name) . '" class="month-select">' . $o . '</select>'; };
$csvUrl = $self . 'exceptions.php?' . http_build_query(array_merge($_GET, ['csv' => '1']));
$breadcrumb = '<a href="' . BASE_URL . '/it/">IT</a> / <a href="' . h($self) . '">Data Check</a> / Exceptions';
require __DIR__ . '/../../includes/header.php';
?>
<style>
.dim { color: var(--ink-soft); }
.bp-table th, .bp-table td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; } .bp-table td.msg { white-space: normal; min-width: 300px; max-width: 640px; }
.bp-table th { padding: 5px 8px; cursor: pointer; user-select: none; } .bp-table th:hover { text-decoration: underline; }
.bp-table th.s-asc::after { content: " \25B2"; font-size: 9px; } .bp-table th.s-desc::after { content: " \25BC"; font-size: 9px; }
.bp-link { color: var(--accent); font-weight: 600; text-decoration: none; }
.dv-pill { display: inline-block; font-size: 11px; font-weight: 700; padding: 1px 8px; border-radius: 9px; } .dv-pill.bad { background: #f6cfc9; color: #8f2a20; } .dv-pill.warn { background: #fbeabd; color: #7a5300; } .dv-pill.ok { background: #cfe9d8; color: #1f5f3a; } .dv-pill.na { background: #eceff3; color: #5b6472; }
.rs-bg { position: fixed; inset: 0; background: rgba(10,20,40,.45); display: none; align-items: center; justify-content: center; z-index: 9000; } .rs-bg.on { display: flex; }
.rs-box { background: #fff; border-radius: 10px; padding: 16px 18px; width: min(520px, 92vw); } .rs-box h3 { margin: 0 0 8px; font-size: 15px; } .rs-box label { display: block; font-size: 12px; color: var(--ink-soft); margin: 8px 0 3px; } .rs-box select, .rs-box textarea { width: 100%; font: inherit; padding: 5px 7px; border: 1px solid var(--line); border-radius: 6px; }
.rs-line { font-family: var(--font-mono, monospace); font-size: 11.5px; background: #f3f5f9; border-radius: 6px; padding: 6px 8px; max-height: 90px; overflow: auto; word-break: break-all; } .rs-err { color: #b23a2e; font-size: 12px; margin-top: 6px; } .rs-btns { display: flex; gap: 8px; justify-content: flex-end; margin-top: 12px; }
.fl-panes { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; align-items: stretch; padding: 8px 12px 14px; grid-auto-rows: var(--ph, 60vh); }
.fl-pane { background: #fff; border: 1px solid var(--line); border-radius: 8px; padding: 10px 12px; min-width: 0; min-height: 0; display: flex; flex-direction: column; overflow: hidden; }
.fl-pane .table-scroll { flex: 1 1 auto; min-height: 0; max-height: none !important; height: auto !important; overflow-x: hidden; overflow-y: auto; }
.fl-pane h3 { margin: 0 0 6px; font-size: 12px; font-weight: 700; color: var(--ink-soft); text-transform: uppercase; letter-spacing: .04em; display: flex; align-items: center; gap: 8px; } .fl-pane h3 .dv-pill { text-transform: none; letter-spacing: 0; }
.fl-xb { margin-left: auto; font: inherit; font-size: 11px; font-weight: 600; text-transform: none; letter-spacing: 0; padding: 1px 8px; border: 1px solid var(--line); border-radius: 6px; background: var(--panel, #fff); color: var(--accent); cursor: pointer; } .fl-xb:hover { background: var(--accent-soft, #E5EDF3); }
.fl-panes.fl-focus { grid-template-columns: minmax(0, 1fr); grid-auto-rows: var(--pf, 80vh); } .fl-panes.fl-focus .fl-pane:not(.fl-xl) { display: none; }
.fl-pane .bp-table { width: 100%; table-layout: auto; } .fl-pane .bp-table th, .fl-pane .bp-table td { white-space: normal; vertical-align: top; } .fl-pane .bp-table td:first-child, .fl-pane .bp-table th:first-child { white-space: nowrap; }
.fl-pane .bp-table thead th { white-space: nowrap; padding: 2px 8px; line-height: 1.2; height: 22px; } .fl-pane .bp-table td.msg { min-width: 0; max-width: none; width: 40%; }
.fl-pane .fl-sub { display: block; color: var(--ink-soft); font-weight: 400; word-break: break-word; }
</style>
<div class="pp-full"></div>
<?php require_once __DIR__ . "/nav.php"; dc_start(); ?>
<?php
echo '<form method="get" id="xForm"><header class="ui-filters"><button type="button" class="filters-toggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button><div class="controls">';
echo '<div class="control-group"><span class="control-group-label">From</span><div class="control-group-row"><input type="date" name="from" value="' . h($fromD) . '" max="' . h($realToday) . '" class="month-select" style="padding:2px 6px"></div><span class="control-group-label">To</span><div class="control-group-row"><input type="date" name="to" value="' . h($toD) . '" max="' . h($realToday) . '" class="month-select" style="padding:2px 6px">' . ($fromD !== $realToday || $toD !== $realToday ? ' <a class="bp-link" href="' . h($self . 'exceptions.php') . '">Today</a>' : '') . '</div></div>';
echo '<div class="control-group"><span class="control-group-label">Show</span><div class="control-group-row">' . $mk('type', ['' => 'All types', 'file' => 'Empty or failed files', 'warning' => 'Warnings', 'error' => 'Errors', 'missing' => 'Overdue or behind', 'row' => 'Rejected rows'], $fType) . ($fRun > 0 ? '<input type="hidden" name="run" value="' . $fRun . '"><input type="hidden" name="days" value="' . $days . '">' : '') . '<input type="text" class="text-input" name="q" value="' . h($fQ) . '" placeholder="Search feed, file, message" style="width:200px"></div></div>';
echo '</div></header></form>';
echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#xForm select, #xForm input[type=date]"), function (i) { i.addEventListener("change", function () { i.form.submit(); }); }); Array.prototype.forEach.call(document.querySelectorAll("#xForm input[name=q]"), function (i) { i.addEventListener("keydown", function (e) { if (e.key === "Enter") i.form.submit(); }); });</script>';
foreach ($errs as $e) echo '<p class="bad" style="margin:6px 16px">' . h($e) . '</p>';
$tile = function ($key, $label, $cls) use ($cnt, $fType, $self, $fromD, $toD, $fRun, $fAllRows) {   // click a number to list just those; click it again to show everything
    $on = $fType === $key;
    $q = ['from' => $fromD, 'to' => $toD] + ($fRun > 0 ? ['run' => $fRun] : []) + ($fAllRows && $fRun <= 0 ? ['rows' => 'all'] : []) + ($on ? [] : ['type' => $key]);
    return '<a class="stat' . ($on ? ' on' : '') . '" href="' . h($self . 'exceptions.php?' . http_build_query($q)) . '" title="' . ($on ? 'Show all types again' : 'Show only these') . '" style="text-decoration:none;color:inherit;cursor:pointer"><span class="k">' . $label . '</span><span class="v' . ($cnt[$key] ? ' ' . $cls : '') . '">' . $cnt[$key] . '</span></a>';
};
echo '<div class="stat-bar">' . $tile('file', 'Empty or failed files', 'flag') . $tile('warning', 'Warnings', 'amber') . $tile('error', 'Errors', 'flag') . $tile('row', 'Rejected rows' . ($fAllRows ? '' : ' (open)'), 'flag') . $tile('missing', 'Overdue or behind', 'flag') . '</div>';
dc_tabs('exceptions');
?>
<div>
<?php if (!$catAll && !$errs): ?><p style="color:#1f7a4a;font-weight:600;margin:6px 12px">&#10003; No exceptions in this period.</p><?php elseif ($catAll):
$byCat = []; foreach ($ex as $r) $byCat[$r['cat'] !== '' ? $r['cat'] : 'Other'][] = $r; foreach (array_keys($catAll) as $c0) if (!isset($byCat[$c0])) $byCat[$c0] = [];
ksort($byCat); $pid = 0; $capN = 250; $paneRows = max(1, (int)ceil(count($byCat) / 2)); ?>
<div class="fl-panes" id="xPanes" style="--ph: calc((100vh - 250px - <?= $paneRows * 8 ?>px) / <?= $paneRows ?>); --pf: calc(100vh - 250px);">
<?php foreach ($byCat as $cat => $cr): $pid++; $nb = (int)($catAll[$cat] ?? 0); ?>
<div class="fl-pane"><h3><?= h($cat) ?> <span class="dim">&middot; <?= $nb ?> exception<?= $nb === 1 ? '' : 's' ?></span> <?= $fType !== '' ? (count($cr) ? '<span class="dv-pill ' . ($fType === 'warning' ? 'warn' : 'bad') . '">' . count($cr) . ' match' . (count($cr) === 1 ? '' : 'es') . '</span>' : '<span class="dv-pill na">None</span>') : ($nb ? '<span class="dv-pill bad">' . $nb . ' need' . ($nb === 1 ? 's' : '') . ' attention</span>' : '<span class="dv-pill ok">&#10003; All good</span>') ?></h3>
<div class="table-scroll"><table class="report-table bp-table" id="xTbl<?= $pid ?>"><thead><tr><th>Result</th><th>Feed</th><th>When</th><th>Message</th></tr></thead><tbody>
<?php if (!$cr): ?><tr><td colspan="4" class="dim">Nothing matches.</td></tr><?php endif; foreach (array_slice($cr, 0, $capN) as $r): $t = $toTime($r['at']); ?>
<tr><td data-v="<?= h($r['res']) ?>"><span class="dv-pill <?= $r['t'] === 'warning' ? 'warn' : (($r['t'] === 'row' && $r['res'] !== 'Open') ? 'ok' : 'bad') ?>"><?= h($r['res']) ?></span></td>
<td><a class="bp-link" href="<?= h($r['url']) ?>"><?= h($r['feed']) ?></a><span class="fl-sub"><?= h($r['what']) ?></span><?php if ($r['t'] === 'row' && $canEdit): ?><span class="fl-sub"><a class="bp-link" href="#" data-rs="<?= (int)$r['id'] ?>" data-st="<?= h($r['res']) ?>" data-line="<?= h($r['line']) ?>">Resolve</a></span><?php endif; ?></td>
<td data-v="<?= h($r['at']) ?>"><?= h($t ? ($r['t'] === 'missing' ? date('M j', $t) : date('M j, g:i A', $t)) : '') ?></td>
<td class="msg"><?= h($r['msg']) ?></td></tr>
<?php endforeach; if (count($cr) > $capN): ?><tr><td colspan="4" class="dim">Showing the newest <?= $capN ?> of <?= number_format(count($cr)) ?>. Use the filters above to narrow the list.</td></tr><?php endif; ?></tbody></table></div></div>
<?php endforeach; ?>
</div>
<?php bp_sort_js(array_map(function ($i) { return 'xTbl' . $i; }, range(1, max(1, $pid)))); ?>
<script>(function () { var g = document.getElementById("xPanes"); if (!g) return;
  Array.prototype.forEach.call(g.querySelectorAll(".fl-pane"), function (p) { var h = p.querySelector("h3"), b = document.createElement("button"); b.type = "button"; b.className = "fl-xb"; b.textContent = "Expand"; b.title = "Show this block at full size";
    b.addEventListener("click", function () { var on = !p.classList.contains("fl-xl"); Array.prototype.forEach.call(g.querySelectorAll(".fl-pane"), function (o) { o.classList.remove("fl-xl"); var ob = o.querySelector(".fl-xb"); if (ob) ob.textContent = "Expand"; }); if (on) { p.classList.add("fl-xl"); b.textContent = "Collapse"; } g.classList.toggle("fl-focus", on); fit(); }); h.appendChild(b); });
  function fit() { g.style.removeProperty("--ph"); g.style.removeProperty("--pf"); var n = g.children.length, cols = Math.max(1, getComputedStyle(g).gridTemplateColumns.split(" ").length), rows = Math.ceil(n / cols), top = g.getBoundingClientRect().top + window.pageYOffset, H = Math.max(360, window.innerHeight - top - 16);
    g.style.setProperty("--ph", Math.max(220, Math.floor((H - (rows - 1) * 8 - 22) / rows)) + "px"); g.style.setProperty("--pf", (H - 22) + "px"); }
  fit(); window.addEventListener("resize", fit); window.addEventListener("load", fit); })();</script>
<?php endif; ?>
<?php if ($canEdit): ?>
<div class="rs-bg" id="rsBg"><div class="rs-box"><h3>Resolve rejected row</h3><div class="rs-line" id="rsLine"></div>
<label for="rsSt">Status</label><select id="rsSt"><option>Reviewed</option><option>Corrected</option><option>Ignored</option><option>Open</option></select>
<label for="rsNote">Note</label><textarea id="rsNote" rows="3" maxlength="500" placeholder="What was checked or done"></textarea><div class="rs-err" id="rsErr"></div>
<div class="rs-btns"><button type="button" class="small-btn" id="rsCancel">Cancel</button><button type="button" class="pick-btn" id="rsSave">Save</button></div></div></div>
<script>(function () { var bg = document.getElementById("rsBg"), cur = 0; function $(i) { return document.getElementById(i); }
document.addEventListener("click", function (e) { var a = e.target.closest ? e.target.closest("[data-rs]") : null; if (!a) return; e.preventDefault(); cur = a.getAttribute("data-rs"); $("rsLine").textContent = a.getAttribute("data-line") || "(no original line kept)"; var s = a.getAttribute("data-st"); $("rsSt").value = s && s !== "Open" ? s : "Reviewed"; $("rsNote").value = ""; $("rsErr").textContent = ""; bg.classList.add("on"); });
$("rsCancel").onclick = function () { bg.classList.remove("on"); };
$("rsSave").onclick = function () { var f = new FormData(); f.append("id", cur); f.append("status", $("rsSt").value); f.append("note", $("rsNote").value);
 fetch("<?= h($self . 'resolve.php') ?>", { method: "POST", body: f, credentials: "same-origin" }).then(function (r) { return r.json(); }).then(function (j) { if (j && j.ok) location.reload(); else $("rsErr").textContent = (j && j.error) || "The change failed."; }).catch(function () { $("rsErr").textContent = "The change could not be sent."; }); };
})();</script>
<?php endif; ?>
</div>
<?php dc_end(); require __DIR__ . '/../../includes/footer.php'; ?>
