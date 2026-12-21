<?php
/**
 * IT > Data Check > Import details: one feed's import for a day (or the last two weeks): the files and rows received, how the task's other sources got on that day
 * (a task's file row says the import ran, its Data rows say each day is there), and the log lines the task wrote around then (dbo.TaskExecutionLog). Read only (report_ro).
 */
$pageTitle = 'Data Check - Import details';
$dvBuild = 'build 1971';
require __DIR__ . '/../../includes/functions.php';
require_page_access('it-deliveries');
require_once __DIR__ . '/../../includes/ui.php';
require_once __DIR__ . '/nav.php';
$pdo = get_pdo();
$self = BASE_URL . '/it/deliveries/';
$e = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_GET['e'] ?? '')); if (strlen($e) > 60) $e = '';
$d = (string)($_GET['d'] ?? ''); $dd = DateTime::createFromFormat('Y-m-d', $d); $d = ($dd && $dd->format('Y-m-d') === $d) ? $d : '';
$toTime = function ($v) { $x = preg_replace('/\s+/', ' ', preg_replace('/:(AM|PM)$/i', ' $1', trim((string)$v))); $t = strtotime($x); return $t ?: false; };
$sk = function ($s) { return strtolower(preg_replace('/[^a-z]/i', '', (string)$s)); };
$dayState = function ($q) {   // the Data chat's day facts as a label: no schedule involved
    if (!$q) return null; $q = array_change_key_case($q, CASE_LOWER);
    $st = (int)($q['complete'] ?? 0) === 1 ? 'Covered' : ((int)($q['hasfailed'] ?? 0) === 1 ? 'Failed' : ((int)($q['hasearlydata'] ?? 0) === 1 ? 'Early data only' : 'Nothing'));
    return ['Status' => $st, 'Detail' => trim((string)($q['detail'] ?? '')), 'Items' => $q['items'] ?? null];
};
$errs = []; $f = null; $sib = []; $items = []; $log = []; $slot = null;
try { $st = $pdo->prepare("SELECT * FROM dbo.vFeedLastSeen WHERE ExpectID = :e"); $st->execute([':e' => $e]); $f = $st->fetch(PDO::FETCH_ASSOC) ?: null; }
catch (Throwable $x) { $errs[] = 'The feed could not be read (' . $dvBuild . '): ' . safe_err($x); }
$tn = $f ? (int)($f['TaskNumber'] ?? 0) : 0;
$lo = $d !== '' ? $d : date('Y-m-d', strtotime('-13 days')); $hi = $d !== '' ? $d : date('Y-m-d');
if ($f) {
    try {
        $st = $pdo->prepare("SELECT CONVERT(varchar(10), ItemDate, 23) AS D, CONVERT(varchar(16), ReceivedAt, 120) AS A, ItemName, ItemRows, Result, Detail FROM dbo.FeedDeliveryItem WHERE ExpectID = :e AND ItemDate >= :a AND ItemDate <= :b ORDER BY ItemDate DESC, ReceivedAt DESC");
        $st->execute([':e' => $e, ':a' => $lo, ':b' => $hi]); $items = $st->fetchAll(PDO::FETCH_ASSOC);
        if ($d !== '') { $st = $pdo->prepare("SELECT TOP 1 * FROM dbo.vFeedDay WHERE ExpectID = :e AND [Day] = :d"); $st->execute([':e' => $e, ':d' => $d]); $slot = $dayState($st->fetch(PDO::FETCH_ASSOC) ?: null); }
    } catch (Throwable $x) { $errs[] = 'The files could not be read (' . $dvBuild . '): ' . safe_err($x); }
    if ($tn > 0) {
        try {   // the task's other feeds: did each one get its day?
            $st = $pdo->prepare("SELECT ExpectID, FeedName, Kind FROM dbo.vFeedLastSeen WHERE TaskNumber = :t AND ExpectID <> :e ORDER BY Kind, FeedName"); $st->execute([':t' => $tn, ':e' => $e]); $sib = $st->fetchAll(PDO::FETCH_ASSOC);
            if ($sib && $d !== '') { $ph = []; $pr = [':d' => $d]; foreach ($sib as $n => $s) { $ph[] = ':s' . $n; $pr[':s' . $n] = $s['ExpectID']; }
                $st = $pdo->prepare("SELECT * FROM dbo.vFeedDay WHERE [Day] = :d AND ExpectID IN (" . implode(',', $ph) . ")"); $st->execute($pr);
                $bs = []; foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $bs[(string)$r['ExpectID']] = $dayState($r); foreach ($sib as $n => $s) $sib[$n]['_s'] = $bs[(string)$s['ExpectID']] ?? null; }
        } catch (Throwable $x) { /* optional */ }
        try {
            $from = date('Y-m-d', strtotime($lo . ' -1 day')); $to = date('Y-m-d', strtotime($hi . ' +2 days'));
            $st = $pdo->prepare("SELECT TOP 400 CONVERT(varchar(19), LogDateTime, 120) AS T, LogLevel, LEFT(LogMessage, 600) AS M FROM dbo.TaskExecutionLog WHERE TaskNumber = :t AND LogDateTime >= :a AND LogDateTime < :b ORDER BY LogDateTime DESC");
            $st->execute([':t' => $tn, ':a' => $from, ':b' => $to]); $log = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $x) { $errs[] = 'The log lines could not be read (' . $dvBuild . '): ' . safe_err($x); }
    }
}
// the Data chat's run record (dbo.vFeedRun): counts that add up, file identity, rules checked; only for imports they have switched on
$runs = []; $rules = [];
try {
    $st = $pdo->prepare("SELECT TOP 30 * FROM dbo.vFeedRun WHERE ExpectID = :e AND StartedAt >= :a AND StartedAt < :b ORDER BY StartedAt DESC");
    $st->execute([':e' => $e, ':a' => $lo, ':b' => date('Y-m-d', strtotime($hi . ' +1 day'))]); $runs = $st->fetchAll(PDO::FETCH_ASSOC);
    $ids = []; foreach ($runs as $r) { foreach ($r as $k => $v) if (strtolower($k) === 'runid') $ids[] = (int)$v; }
    if ($ids) { try { foreach ($pdo->query("SELECT * FROM dbo.FeedRunRule WHERE RunID IN (" . implode(',', $ids) . ")")->fetchAll(PDO::FETCH_ASSOC) as $r) { $q = array_change_key_case($r, CASE_LOWER); $rules[(int)$q['runid']][] = $q; } } catch (Throwable $x) { /* rules arrive in phase 3 */ } }
} catch (Throwable $x) { $runs = []; }
$nW = 0; $nE = 0; foreach ($log as $r) { $l = strtoupper(trim((string)$r['LogLevel'])); if ($l === 'WARN' || $l === 'WARNING') $nW++; elseif (strpos($l, 'ERR') === 0 || $l === 'FATAL' || $l === 'CRITICAL') $nE++; }
$nRows = 0; $nBad = 0; foreach ($items as $r) { $nRows += (int)$r['ItemRows']; if (in_array($sk($r['Result']), ['empty', 'failed'], true)) $nBad++; }
$breadcrumb = '<a href="' . BASE_URL . '/it/">IT</a> / <a href="' . h($self) . '">Data Check</a> / <a href="' . h($self . 'runs.php') . '">Import runs</a> / Details';
require __DIR__ . '/../../includes/header.php';
?>
<style>
.dim { color: var(--ink-soft); } .bp-link { color: var(--accent); font-weight: 600; text-decoration: none; }
.rn-t { width: 100%; border-collapse: collapse; } .rn-t th { text-align: left; padding: 2px 8px; border-bottom: 1px solid var(--ink-soft, #6b7686); color: var(--ink); font-weight: 600; white-space: nowrap; background: #eef2f9; } .rn-t td { padding: 3px 8px; border-bottom: 1px solid #eef1f5; vertical-align: top; line-height: 1.3; } .rn-t td.n, .rn-t th.n { text-align: right; font-variant-numeric: tabular-nums; }
.rn-pill { font-size: 11px; font-weight: 700; padding: 1px 8px; border-radius: 9px; display: inline-block; white-space: nowrap; margin: 0; border: 0; } .rn-pill.ok { background: #cfe9d8; color: #1f5f3a; } .rn-pill.bad { background: #f6cfc9; color: #8f2a20; } .rn-pill.warn { background: #fbeabd; color: #7a5300; } .rn-pill.na { background: #eceff3; color: #5b6472; }
.dv-pill { display: inline-block; font-size: 11px; font-weight: 700; padding: 1px 8px; border-radius: 9px; } .dv-pill.ok { background: #cfe9d8; color: #1f5f3a; } .dv-pill.bad { background: #f6cfc9; color: #8f2a20; } .dv-pill.warn { background: #fbeabd; color: #7a5300; } .dv-pill.na { background: #eceff3; color: #5b6472; }
.rd-panes { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; align-items: stretch; padding: 8px 12px 14px; grid-auto-rows: var(--ph, 60vh); }
.rd-pane { background: #fff; border: 1px solid var(--line); border-radius: 8px; padding: 10px 12px; min-width: 0; min-height: 0; display: flex; flex-direction: column; overflow: hidden; }
.rd-pane .table-scroll { flex: 1 1 auto; min-height: 0; max-height: none !important; height: auto !important; overflow-x: hidden; overflow-y: auto; }
.rd-pane h3 { margin: 0 0 6px; font-size: 12px; font-weight: 700; color: var(--ink-soft); text-transform: uppercase; letter-spacing: .04em; display: flex; align-items: center; gap: 8px; } .rd-pane h3 .dv-pill { text-transform: none; letter-spacing: 0; }
.rd-xb { margin-left: auto; font: inherit; font-size: 11px; font-weight: 600; text-transform: none; letter-spacing: 0; padding: 1px 8px; border: 1px solid var(--line); border-radius: 6px; background: var(--panel, #fff); color: var(--accent); cursor: pointer; } .rd-xb:hover { background: var(--accent-soft, #E5EDF3); }
.rd-panes:not(.rd-focus) .rd-pane:last-child:nth-child(odd) { grid-column: 1 / -1; }
.rd-panes.rd-focus { grid-template-columns: minmax(0, 1fr); grid-auto-rows: var(--pf, 80vh); } .rd-panes.rd-focus .rd-pane:not(.rd-xl) { display: none; }
.rd-pane .rn-t th, .rd-pane .rn-t td { white-space: normal; } .rd-pane .rn-t td:first-child, .rd-pane .rn-t th:first-child { white-space: nowrap; }
.rd-pane .rd-sub { display: block; color: var(--ink-soft); font-weight: 400; word-break: break-word; } .rd-pane .rd-mono { font-family: var(--font-mono, monospace); font-size: 11.5px; }
.rd-pane .rn-log { flex: 1 1 auto; min-height: 0; overflow: auto; font-family: var(--font-mono, ui-monospace, Menlo, Consolas, monospace); line-height: 1.5; background: var(--accent-soft, #E5EDF3); color: var(--ink, #17212B); border: 1px solid var(--line, #D9E0E6); border-radius: 6px; padding: 6px 10px; } .rd-pane .rn-log .w { color: #8a5a00; font-weight: 600; } .rd-pane .rn-log .x { color: #b23a2e; font-weight: 600; } .rd-pane .rn-log .t { color: var(--ink-soft); }
</style>
<div class="pp-full"></div>
<?php require_once __DIR__ . "/nav.php"; dc_start(); ?>
<?php
foreach ($errs as $x) echo '<p class="bad" style="margin:6px 16px">' . h($x) . '</p>';
if (!$f) { echo '<p class="dim" style="margin:12px 16px">Choose an import from <a class="bp-link" href="' . h($self . 'runs.php') . '">Import runs</a>.</p>'; dc_end(); require __DIR__ . '/../../includes/footer.php'; exit; }
$act = (int)($f['Active'] ?? 1) === 1;
$hh = trim((string)($f['Health'] ?? '')); $hcl = $hh === 'OK' ? 'ok' : (in_array($hh, ['Learning', ''], true) ? 'na' : ($hh === 'Behind' ? 'warn' : 'bad'));
$stat = function ($k, $v, $cls = '', $tip = '') { return '<div class="stat"><span class="k">' . $k . '</span><span class="v' . ($cls !== '' ? ' ' . $cls : '') . '"' . ($tip !== '' ? ' title="' . h($tip) . '"' : '') . ' style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' . $v . '</span></div>'; };
echo '<div class="stat-bar">' . $stat('Import', h((string)$f['FeedName']), '', (string)$f['FeedName']) . $stat('Day', h($d !== '' ? date('D, M j', strtotime($d)) : 'Last 14 days')) . $stat('Files', count($items)) . $stat('Rows', number_format($nRows)) . $stat('Empty or failed', $nBad, $nBad ? 'flag' : '') . $stat('Log warnings', $nW, $nW ? 'amber' : '') . $stat('Log errors', $nE, $nE ? 'flag' : '') . '</div>';
dc_tabs('runs');
$nPanes = 2 + ($runs ? 1 : 0) + ($sib ? 1 : 0) + ($tn ? 1 : 0); $paneRows = max(1, (int)ceil($nPanes / 2));
$rcl = function ($q) { $stall = (int)($q['stalled'] ?? 0) === 1; $stt = (string)($q['status'] ?? ''); return [$stall, $stt, $stall ? 'bad' : ($stt === 'Complete' ? 'ok' : ($stt === 'Partial' ? 'warn' : ($stt === 'Running' ? 'na' : 'bad')))]; };
$nRunBad = 0; foreach ($runs as $r) { [$sl0, $st0, $c0] = $rcl(array_change_key_case($r, CASE_LOWER)); if ($c0 === 'bad') $nRunBad++; }
?>
<div class="rd-panes" id="rdPanes" style="--ph: calc((100vh - 250px - <?= $paneRows * 8 ?>px) / <?= $paneRows ?>); --pf: calc(100vh - 250px);">
<div class="rd-pane"><h3>This import <span class="dv-pill <?= $hcl ?>"><?= h($hh !== '' ? $hh : 'Learning') ?></span></h3>
<div class="table-scroll"><table class="rn-t"><tbody>
<tr><td class="dim" style="width:130px">Feed</td><td><b><?= h((string)$f['FeedName']) ?></b> &middot; <?= h((string)$f['Category']) ?> &middot; <?= h((string)($f['Kind'] ?? '')) ?><?= $act ? '' : ' (inactive)' ?></td></tr>
<tr><td class="dim">Result</td><td><span class="rn-pill <?= $hcl ?>"><?= h($hh !== '' ? $hh : 'Learning') ?></span> <?= h(trim((string)($f['Reason'] ?? ''))) ?></td></tr>
<?php if ($slot): ?><tr><td class="dim">That day's result</td><td><?php $k = $sk($slot['Status'] ?? ''); ?><span class="rn-pill <?= $k === 'covered' ? 'ok' : ($k === 'earlydataonly' || $k === 'nothing' ? 'warn' : 'bad') ?>"><?= h((string)$slot['Status']) ?></span> <?= h(trim((string)($slot['Detail'] ?? ''))) ?></td></tr><?php endif; ?>
<?php if (!empty($f['Note'])): ?><tr><td class="dim">Note</td><td><?= h((string)$f['Note']) ?></td></tr><?php endif; ?>
<tr><td class="dim">Task</td><td><?= $tn ? '<a class="bp-link" target="_blank" rel="noopener" href="' . h(BASE_URL . '/it/deliveries/jobs.php?task=' . $tn) . '">Task ' . $tn . ' in Job activity</a>' . (!empty($f['TaskName']) ? ' &middot; ' . h((string)$f['TaskName']) : '') : '<span class="dim">no task linked (an automatic feed)</span>' ?></td></tr>
<tr><td class="dim">More</td><td><a class="bp-link" href="<?= h($self . 'calendar.php?' . http_build_query(['feed' => $e] + ($d !== '' ? ['d' => $d] : []))) ?>">Calendar for this feed</a> &middot; <a class="bp-link" href="<?= h($self . 'files.php?' . http_build_query(['feed' => $e, 'days' => 35, 'kind' => 'all'])) ?>">35 days of history</a></td></tr>
</tbody></table></div></div>
<?php if ($runs): ?>
<div class="rd-pane"><h3>Runs <span class="dim">&middot; <?= count($runs) ?> run<?= count($runs) === 1 ? '' : 's' ?></span> <?= $nRunBad ? '<span class="dv-pill bad">' . $nRunBad . ' need' . ($nRunBad === 1 ? 's' : '') . ' attention</span>' : '<span class="dv-pill ok">&#10003; All good</span>' ?></h3>
<div class="table-scroll"><table class="rn-t"><thead><tr><th>Result</th><th>Run and file</th><th>Started</th><th>Rows</th><th>What the import said</th></tr></thead><tbody>
<?php foreach ($runs as $r): $q = array_change_key_case($r, CASE_LOWER); $rid = (int)($q['runid'] ?? 0); [$stall, $stt, $cl] = $rcl($q);
    $rc = (int)($q['rowsreceived'] ?? 0); $parts = ['Inserted' => (int)($q['rowsinserted'] ?? 0), 'Updated' => (int)($q['rowsupdated'] ?? 0), 'Rejected' => (int)($q['rowsrejected'] ?? 0), 'Duplicate' => (int)($q['rowsduplicate'] ?? 0), 'Skipped' => (int)($q['rowsskipped'] ?? 0)];
    $acc = array_sum($parts); $okc = $rc === $acc; $t1 = $toTime($q['startedat'] ?? ''); $t2 = $toTime($q['finishedat'] ?? ''); ?>
<tr><td><span class="rn-pill <?= $cl ?>"><?= $stall ? 'Stalled' : h($stt) ?></span></td>
<td><b>Run <?= $rid ?></b><span class="rd-sub"><?= h(trim((string)($q['itemname'] ?? ''))) ?></span><?php if (!empty($q['filehash'])): ?><span class="rd-sub rd-mono">hash <?= h(substr((string)$q['filehash'], 0, 16)) ?>&hellip;<?= !empty($q['filesizebytes']) ? ' &middot; ' . number_format((int)$q['filesizebytes'] / 1024, 1) . ' KB' : '' ?></span><?= !empty($q['archivepath']) ? '<span class="rd-sub">' . h((string)$q['archivepath']) . '</span>' : '' ?><?php endif; ?><?php if (!empty($q['parentrunid'])): ?><span class="rd-sub">Same file as run <?= (int)$q['parentrunid'] ?> (dropped again after it failed)</span><?php endif; ?><?php foreach ($rules[$rid] ?? [] as $ru): ?><span class="rd-sub"><?= h((string)($ru['rulecode'] ?? 'Rule')) ?>: <?= h((string)($ru['ruletext'] ?? '')) ?> &middot; tested <?= number_format((int)($ru['rowstested'] ?? 0)) ?>, failed <b><?= number_format((int)($ru['rowsfailed'] ?? 0)) ?></b></span><?php endforeach; ?></td>
<td><?= h($t1 ? date('M j, g:i A', $t1) : '') ?><?= $t2 ? '<span class="rd-sub">took ' . max(0, $t2 - $t1) . ' seconds</span>' : '' ?></td>
<td>Received <b><?= number_format($rc) ?></b> = <?php $ps = []; foreach ($parts as $k => $v) $ps[] = number_format($v) . ' ' . strtolower($k); echo h(implode(' + ', $ps)); ?> <span class="rn-pill <?= $okc ? 'ok' : 'bad' ?>"><?= $okc ? '&#10003; adds up' : '&#10005; short by ' . number_format($rc - $acc) ?></span><?php if ($parts['Rejected'] > 0): ?><span class="rd-sub"><a class="bp-link" href="<?= h($self . 'exceptions.php?' . http_build_query(['run' => $rid, 'type' => 'row', 'days' => 90])) ?>">See the <?= number_format($parts['Rejected']) ?> rejected rows</a></span><?php endif; ?></td>
<td><?= h(trim((string)($q['statusdetail'] ?? ''))) ?></td></tr>
<?php endforeach; ?></tbody></table></div></div>
<?php endif; ?>
<div class="rd-pane"><h3>Files and rows received <span class="dim">&middot; <?= count($items) ?> file<?= count($items) === 1 ? '' : 's' ?></span> <?= $nBad ? '<span class="dv-pill bad">' . $nBad . ' empty or failed</span>' : '<span class="dv-pill ok">&#10003; All good</span>' ?></h3>
<?php if (!$items): ?><p class="dim" style="margin:4px 0">Nothing was received for <?= $d !== '' ? 'this day' : 'these days' ?>.<?= $slot ? ' The day view says: ' . h(trim((string)($slot['Detail'] ?? $slot['Status']))) : '' ?></p><?php else: ?>
<div class="table-scroll"><table class="rn-t"><thead><tr><th>Result</th><th>File</th><th>Received</th><th class="n">Rows</th><th>What the import said</th></tr></thead><tbody>
<?php foreach ($items as $r): $k = $sk($r['Result']); $t = $toTime($r['A']); ?>
<tr><td><span class="rn-pill <?= $k === 'ok' ? 'ok' : (in_array($k, ['empty', 'failed'], true) ? 'bad' : 'na') ?>"><?= $k === 'ok' ? '&#10003; Loaded' : h((string)$r['Result']) ?></span></td><td><b><?= h(trim((string)$r['ItemName'])) ?></b></td><td><?= h($t ? date('M j, g:i A', $t) : '') ?><span class="rd-sub">data day <?= h((string)$r['D']) ?></span></td><td class="n"><?= $r['ItemRows'] === null ? '' : number_format((int)$r['ItemRows']) ?></td><td><?= h(trim((string)$r['Detail'])) ?></td></tr>
<?php endforeach; ?></tbody></table></div><?php endif; ?></div>
<?php if ($sib): ?><div class="rd-pane"><h3>Same task, other sources <span class="dim">&middot; <?= count($sib) ?><?= $d !== '' ? ' &middot; ' . h(date('D, M j', strtotime($d))) : '' ?></span></h3>
<div class="table-scroll"><table class="rn-t"><thead><tr><th>That day</th><th>Source</th><th>Kind</th><th class="n">Rows</th></tr></thead><tbody>
<?php foreach ($sib as $s): $sl = $s['_s'] ?? null; $k = $sl ? $sk($sl['Status'] ?? '') : ''; ?>
<tr><td><?= $sl ? '<span class="rn-pill ' . ($k === 'covered' ? 'ok' : (in_array($k, ['earlydataonly', 'nothing'], true) ? 'warn' : 'bad')) . '">' . h((string)$sl['Status']) . '</span>' : '<span class="dim">' . ($d === '' ? 'pick a day' : 'no row') . '</span>' ?></td><td><a class="bp-link" href="<?= h($self . 'run.php?' . http_build_query(['e' => (string)$s['ExpectID']] + ($d !== '' ? ['d' => $d] : []))) ?>"><?= h((string)$s['FeedName']) ?></a></td><td><?= h((string)$s['Kind']) ?></td><td class="n"><?= $sl && $sl['Items'] !== null ? number_format((int)$sl['Items']) : '' ?></td></tr>
<?php endforeach; ?></tbody></table></div></div><?php endif; ?>
<?php if ($tn): ?><div class="rd-pane"><h3>Log lines <span class="dim">&middot; task <?= $tn ?>, around <?= $d !== '' ? h(date('M j', strtotime($d))) : 'the last two weeks' ?></span> <?= $nE ? '<span class="dv-pill bad">' . $nE . ' error' . ($nE === 1 ? '' : 's') . '</span>' : ($nW ? '<span class="dv-pill warn">' . $nW . ' warning' . ($nW === 1 ? '' : 's') . '</span>' : '<span class="dv-pill ok">&#10003; All good</span>') ?></h3>
<?php if (!$log): ?><p class="dim" style="margin:4px 0">No log lines in this window.</p><?php else: ?>
<div class="rn-log"><?php foreach ($log as $r): $l = strtoupper(trim((string)$r['LogLevel'])); $c = ($l === 'WARN' || $l === 'WARNING') ? 'w' : (strpos($l, 'ERR') === 0 || $l === 'FATAL' ? 'x' : ''); ?><div><span class="t"><?= h(substr((string)$r['T'], 5, 11)) ?></span> <span class="<?= $c ?>"><?= h(str_pad($l, 7)) ?></span> <?= h((string)$r['M']) ?></div><?php endforeach; ?></div><?php endif; ?></div><?php endif; ?>
</div>
<script>(function () { var g = document.getElementById("rdPanes"); if (!g) return;
  Array.prototype.forEach.call(g.querySelectorAll(".rd-pane"), function (p) { var h = p.querySelector("h3"), b = document.createElement("button"); b.type = "button"; b.className = "rd-xb"; b.textContent = "Expand"; b.title = "Show this block at full size";
    b.addEventListener("click", function () { var on = !p.classList.contains("rd-xl"); Array.prototype.forEach.call(g.querySelectorAll(".rd-pane"), function (o) { o.classList.remove("rd-xl"); var ob = o.querySelector(".rd-xb"); if (ob) ob.textContent = "Expand"; }); if (on) { p.classList.add("rd-xl"); b.textContent = "Collapse"; } g.classList.toggle("rd-focus", on); fit(); }); h.appendChild(b); });
  function fit() { g.style.removeProperty("--ph"); g.style.removeProperty("--pf"); var n = g.children.length, cols = Math.max(1, getComputedStyle(g).gridTemplateColumns.split(" ").length), rows = Math.ceil(n / cols), top = g.getBoundingClientRect().top + window.pageYOffset, H = Math.max(360, window.innerHeight - top - 16);
    g.style.setProperty("--ph", Math.max(220, Math.floor((H - (rows - 1) * 8 - 22) / rows)) + "px"); g.style.setProperty("--pf", (H - 22) + "px"); }
  fit(); window.addEventListener("resize", fit); window.addEventListener("load", fit); })();</script>
<?php dc_end(); require __DIR__ . '/../../includes/footer.php'; ?>
