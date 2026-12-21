<?php
/**
 * IT > Data Check > Calendar: feeds down, days across. Built on the Data chat's views, with no schedule or rule of this page's own:
 *   dbo.vFeedLastSeen (one row per feed: Health and Reason), dbo.vFeedDay (one row per feed and day: Complete / HasEarlyData / HasFailed) and dbo.FeedDeliveryItem (the files behind a cell).
 * A click opens the items for that day (items.php). Read only (report_ro).
 */
$pageTitle = 'Data Check - Calendar';
$dvBuild = 'build 1978';   // shown in any error so a stale copy on the server is obvious
require __DIR__ . '/../../includes/functions.php';
require_page_access('it-deliveries');
require_once __DIR__ . '/../../includes/ui.php';
require __DIR__ . '/../../payroll/brokers/lib.php';   // bp_sort_js()
$pdo = get_pdo();
$self = BASE_URL . '/it/deliveries/';
$cal = $self . 'calendar.php';   // this page: the day-by-day grid
$feedLink = function (string $id) use ($cal): string { $q = $_GET; unset($q['h']); $q['feed'] = $id; return $cal . '?' . http_build_query($q); };   // keeps the dates chosen
$today = date('Y-m-d');

$fCat = trim((string)($_GET['cat'] ?? '')); if (strlen($fCat) > 30) $fCat = '';
$fShow = ($_GET['show'] ?? '') === 'attn' ? 'attn' : '';
$fH = in_array($_GET['h'] ?? '', ['Failed', 'Overdue', 'Behind', 'Learning', 'OK'], true) ? $_GET['h'] : '';   // a stat tile filters the feeds; the boxes stay
$fInact = ($_GET['inact'] ?? '') === '1';
$okDt = function ($v) { $x = DateTime::createFromFormat('Y-m-d', (string)$v); return $x && $x->format('Y-m-d') === (string)$v; };
$range = (string)($_GET['range'] ?? 'today'); if (!in_array($range, ['custom', 'today', 'yesterday', 'last7', 'last14', 'thismonth'], true)) $range = 'today';
$fFeed = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_GET['feed'] ?? '')); if (strlen($fFeed) > 60) $fFeed = '';   // ExpectID is text, like BACKUP_CLARITY_HCL
$fQ = trim((string)($_GET['q'] ?? '')); if (strlen($fQ) > 60) $fQ = substr($fQ, 0, 60);
$goDay = (string)($_GET['d'] ?? ''); $gd = DateTime::createFromFormat('Y-m-d', $goDay); $goDay = ($gd && $gd->format('Y-m-d') === $goDay) ? $goDay : '';

$toTime = function ($v) { $x = preg_replace('/\s+/', ' ', preg_replace('/:(AM|PM)$/i', ' $1', trim((string)$v))); $t = strtotime($x); return $t ?: false; };
$ymd = function ($v) use ($toTime) { if ($v === null || $v === '') return ''; $t = $toTime($v); return $t ? date('Y-m-d', $t) : ''; };
$dt = function ($v) use ($toTime) { if ($v === null || $v === '') return ''; $t = $toTime($v); return $t ? date('D, M j, g:i A', $t) : (string)$v; };
$tm = function ($v) use ($toTime) { if ($v === null || $v === '') return ''; $t = $toTime($v); return $t ? date('g:i A', $t) : ''; };
$sk = function ($s) { return strtolower(preg_replace('/[^a-z]/i', '', (string)$s)); };   // Received, Late, Waiting, Missing, Failed, Empty, Partial, Not expected

$errs = []; $feeds = []; $dayBy = [];
try { $st = $pdo->query("SELECT * FROM dbo.vFeedLastSeen"); $feeds = $st->fetchAll(PDO::FETCH_ASSOC); foreach ($feeds as &$ff) { $hh = trim((string)($ff["Health"] ?? "")); $ff["_h"] = in_array($hh, ["Failed", "Overdue", "Behind", "Learning", "OK"], true) ? $hh : "Learning"; } unset($ff); }
catch (Throwable $e) { $errs[] = 'The feed list could not be read (' . $dvBuild . '): ' . safe_err($e); }

// the days on show: the last N, ending today; a Data Health link (feed + d) widens the grid to take in an older day
$yest = date('Y-m-d', strtotime($today . ' -1 day'));
if ($range === 'today') { $start = $today; $end = $today; }
elseif ($range === 'yesterday') { $start = $yest; $end = $yest; }
elseif ($range === 'last14') { $start = date('Y-m-d', strtotime($today . ' -13 days')); $end = $today; }
elseif ($range === 'thismonth') { $start = date('Y-m-01'); $end = $today; }
elseif ($range === 'custom') {
    $start = $okDt($_GET['from'] ?? '') ? (string)$_GET['from'] : date('Y-m-d', strtotime($today . ' -6 days')); $end = $okDt($_GET['to'] ?? '') ? (string)$_GET['to'] : $today;
    if ($start > $end) { $t0 = $start; $start = $end; $end = $t0; }
} else { $start = date('Y-m-d', strtotime($today . ' -6 days')); $end = $today; }   // last 7 days (the default)
// a Data Health link (feed + d) widens the grid to take in an older day
if ($goDay !== '' && $goDay < $start) { $start = $goDay; if ($range !== 'custom') $range = 'custom'; }
if ((strtotime($end) - strtotime($start)) / 86400 > 119) $start = date('Y-m-d', strtotime($end . ' -119 days'));   // 120 days is the most the grid shows
$nDays = (int)round((strtotime($end) - strtotime($start)) / 86400) + 1;
$days = []; for ($i = 0; $i < $nDays; $i++) $days[] = date('Y-m-d', strtotime($start . ' +' . $i . ' days'));
try {   // one row per feed and day, facts only
    $st = $pdo->prepare("SELECT * FROM dbo.vFeedDay WHERE [Day] >= :a AND [Day] <= :b"); $st->execute([':a' => $start, ':b' => $end]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $q = array_change_key_case($r, CASE_LOWER); $dd = $ymd($q['day'] ?? ''); if ($dd !== '') $dayBy[trim((string)($q['expectid'] ?? ''))][$dd] = $q; }
} catch (Throwable $e) { $errs[] = 'The feed days could not be read (' . $dvBuild . '): ' . safe_err($e); }

// ---- the feeds to show ----
$cats = []; foreach ($feeds as $f) $cats[(string)$f['Category']] = (string)$f['Category'];
ksort($cats);
$keep = [];
foreach ($feeds as $f) {
    $id = (string)$f['ExpectID']; $act = (int)($f['Active'] ?? 1) === 1;
    if ($fFeed !== '') { if ($id !== $fFeed) continue; }
    else {
        if (!$act && !$fInact) continue;
        if ($fCat !== '' && (string)$f['Category'] !== $fCat) continue;
        if ($fQ !== '' && stripos((string)$f['FeedName'] . ' ' . (string)($f['TaskName'] ?? '') . ' ' . (string)($f['Category'] ?? ''), $fQ) === false) continue;
        if ($fShow === 'attn' && (!$act || !in_array($f['_h'], ['Failed', 'Overdue', 'Behind'], true))) continue;
        if ($fH !== '' && $f['_h'] !== $fH) continue;
    }
    $keep[] = $f;
}
usort($keep, function ($a, $b) {   // category, active first, then by task so a task's file row and data rows sit together, then name
    $ta = (int)($a['TaskNumber'] ?? 0) ?: 99999; $tb = (int)($b['TaskNumber'] ?? 0) ?: 99999;
    return strcmp((string)$a['Category'], (string)$b['Category']) ?: ((int)($b['Active'] ?? 1) <=> (int)($a['Active'] ?? 1)) ?: ($ta <=> $tb) ?: strcmp((string)$a['FeedName'], (string)$b['FeedName']);
});

// real warnings the imports logged (dbo.TaskExecutionLog), per task and day; routine ones on the Data chat's ignore list are left out. A green day with a warning is not all clear.
$wLog = []; $wFlagged = true;
try {
    $wLo = date('Y-m-d', strtotime($start . ' -3 days')); $wHi = date('Y-m-d', strtotime($end . ' +1 day'));
    $wBase = "FROM dbo.TaskExecutionLog l WHERE UPPER(LTRIM(RTRIM(l.LogLevel))) IN ('WARN', 'WARNING') AND l.LogDateTime >= :a AND l.LogDateTime < :b AND l.TaskNumber IS NOT NULL";
    $wCols = "SELECT CAST(l.TaskNumber AS int) AS N, CONVERT(varchar(10), l.LogDateTime, 23) AS D, COUNT(*) AS C, MAX(LEFT(l.LogMessage, 160)) AS M ";
    $wIgn = " AND NOT EXISTS (SELECT 1 FROM dbo.DataHealthWarningIgnore g WHERE g.Active = 1 AND (g.TaskNumber IS NULL OR CAST(g.TaskNumber AS varchar(10)) = CAST(l.TaskNumber AS varchar(10))) AND l.LogMessage LIKE g.Pattern)";
    $wGrp = " GROUP BY CAST(l.TaskNumber AS int), CONVERT(varchar(10), l.LogDateTime, 23)";
    try { $st = $pdo->prepare($wCols . $wBase . $wIgn . $wGrp); $st->execute([':a' => $wLo, ':b' => $wHi]); }
    catch (Throwable $e) { $wFlagged = false; $st = $pdo->prepare($wCols . $wBase . $wGrp); $st->execute([':a' => $wLo, ':b' => $wHi]); }
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $wLog[(int)$r['N']][$r['D']] = ['n' => (int)$r['C'], 'm' => trim((string)$r['M'])];
} catch (Throwable $e) { $errs[] = 'The import warnings could not be read, so a day with a warning may show as plain green (' . $dvBuild . '): ' . safe_err($e); }
if (!$wFlagged) $errs[] = 'The ignore list for routine warnings could not be applied, so every warning line is marked.';
$warnIn = function (int $tn, string $lo, string $hi) use (&$wLog) {
    if ($tn <= 0 || empty($wLog[$tn])) return null;
    $n = 0; $m = ''; foreach ($wLog[$tn] as $d => $w) if ($d >= $lo && $d <= $hi) { $n += $w['n']; $m = $w['m']; }
    return $n > 0 ? ['n' => $n, 'm' => $m] : null;
};

// ---- numbers for the stat bar (active feeds, whatever the filters) ----
$hc = ['Failed' => 0, 'Overdue' => 0, 'Behind' => 0, 'Learning' => 0, 'OK' => 0]; $nAct = 0;
foreach ($feeds as $f) { if ((int)($f['Active'] ?? 1) !== 1) continue; $nAct++; $hc[$f['_h']]++; }

$breadcrumb = '<a href="' . BASE_URL . '/it/">IT</a> / <a href="' . BASE_URL . '/it/deliveries/">Data Check</a> / Calendar';
require __DIR__ . '/../../includes/header.php';
$statBar = function (array $items) use ($fH): void { echo '<div class="stat-bar">'; foreach ($items as $x) { $on = $x[3] !== '' && $fH === $x[3]; $q = $_GET; unset($q['h'], $q['feed']); if ($x[3] !== '' && !$on) $q['h'] = $x[3]; echo '<a class="stat' . ($on ? ' on' : '') . '" href="' . h(BASE_URL . '/it/deliveries/calendar.php' . ($q ? '?' . http_build_query($q) : '')) . '" title="' . ($on ? 'Show all feeds again' : ($x[3] !== '' ? 'Show only these' : 'Show all feeds')) . '" style="text-decoration:none;color:inherit;cursor:pointer"><span class="k">' . h($x[0]) . '</span><span class="v' . (!empty($x[2]) ? ' flag' : '') . '">' . h((string)$x[1]) . '</span></a>'; } echo '</div>'; };
$mkSel = function ($name, $label, $opts, $sel) { $o = '<option value="">' . h($label) . '</option>'; foreach ($opts as $v => $l) $o .= '<option value="' . h((string)$v) . '"' . ((string)$v === (string)$sel ? ' selected' : '') . '>' . h((string)$l) . '</option>'; return '<select name="' . h($name) . '" class="month-select">' . $o . '</select>'; };
?>
<style>
.dim { color: var(--ink-soft); }
.bp-table th, .bp-table td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; }
.bp-table th { padding: 5px 8px; cursor: pointer; user-select: none; } .bp-table th:hover { text-decoration: underline; }
.bp-table th.s-asc::after { content: " \25B2"; font-size: 9px; } .bp-table th.s-desc::after { content: " \25BC"; font-size: 9px; }
.bp-table td.num, .bp-table th.num { text-align: right; font-family: var(--font-mono); }
.bp-link { color: var(--accent); font-weight: 600; text-decoration: none; }
.dv-box { border: 1px solid var(--line); border-radius: 6px; padding: 6px 10px; margin: 0 0 10px; background: #fff; } .dv-box h3 { margin: 0 0 4px; font-size: 14px; }
main.page > .table-scroll { width: auto; max-width: 100%; box-sizing: border-box; }  /* the standard 16px side margins plus width:100% pushed the page 32px wider than the screen */
.dv-grid { border-collapse: separate; border-spacing: 2px; font-size: 12px; }
.dv-grid th { font-weight: 600; text-align: center; padding: 2px 3px; color: var(--ink-soft); font-size: 11px; line-height: 1.15; white-space: nowrap; }
.dv-grid thead th { background: #eef2f9 !important; box-shadow: 0 1px 0 var(--ink-soft, #6b7686) !important; z-index: 4 !important; } .dv-grid thead th:first-child { left: 0; z-index: 5 !important; }
.dv-grid th.today { color: var(--ink); text-decoration: underline; }
.dv-grid th.wk { color: var(--ink-soft); opacity: .75; }
.dv-grid td.feed { text-align: left; padding: 1px 8px 1px 2px; white-space: nowrap; font-weight: 500; font-size: 12px; position: sticky; left: 0; background: #fff; z-index: 1; }
.dv-grid td.feed small { display: none; }
.dv-panes { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; align-items: stretch; margin: 0; padding: 8px 12px 14px; grid-auto-rows: var(--ph, 60vh); }
.dv-pane { background: #fff; border: 1px solid var(--line); border-radius: 8px; padding: 10px 12px; min-width: 0; min-height: 0; display: flex; flex-direction: column; overflow: hidden; }
.dv-pane .table-scroll { flex: 1 1 auto; min-height: 0; max-height: none !important; height: auto !important; overflow: auto; }
.dv-pane h3 { margin: 0 0 6px; font-size: 12px; font-weight: 700; color: var(--ink-soft); text-transform: uppercase; letter-spacing: .04em; display: flex; align-items: center; gap: 8px; }
.dv-xb { margin-left: auto; font: inherit; font-size: 11px; font-weight: 600; text-transform: none; letter-spacing: 0; padding: 1px 8px; border: 1px solid var(--line); border-radius: 6px; background: var(--panel, #fff); color: var(--accent); cursor: pointer; } .dv-xb:hover { background: var(--accent-soft, #E5EDF3); }
.dv-panes.dv-focus { grid-template-columns: minmax(0, 1fr); grid-auto-rows: var(--pf, 80vh); } .dv-panes.dv-focus .dv-pane:not(.dv-xl) { display: none; }
.dv-pane h3 .dv-pill { text-transform: none; letter-spacing: 0; }
.dv-pane .dv-grid td.feed { background: #fff; }
.dv-grid tr.cat td { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--ink-soft); padding: 8px 2px 0; background: transparent; }
.dv-grid tr.off td.feed { color: var(--ink-soft); font-weight: 400; }
.dv-grid td.c { padding: 0; width: 34px; min-width: 34px; max-width: 34px; height: 22px; text-align: center; border-radius: 4px; }
.dv-grid td.c button { all: unset; box-sizing: border-box; width: 100%; height: 100%; min-height: 22px; display: flex; align-items: center; justify-content: center; font-size: 11px; font-weight: 700; cursor: pointer; border-radius: 4px; padding: 0 3px; white-space: nowrap; overflow: hidden; }
.dv-grid td.c button:focus-visible { outline: 2px solid var(--accent); }
.dv-grid td.dv-ok button { background: #cfe9d8; color: #1f5f3a; } .dv-grid td.dv-late button { background: #fbeabd; color: #7a5300; }
.dv-grid td.dv-wait button { background: #fff; color: #5b6472; box-shadow: inset 0 0 0 1px #aeb6c2; } .dv-grid td.dv-bad button { background: #f6cfc9; color: #8f2a20; }
.dv-grid th.today, .dv-grid td.c.tcol { }
.dv-grid td.dv-cov button { background: #eaf5ee; } .dv-grid td.dv-none button { background: transparent; } .dv-grid td.dv-cov button:hover, .dv-grid td.dv-none button:hover { box-shadow: inset 0 0 0 1px #aeb6c2; }
.dv-grid td.dv-na button { background: transparent; }
.dv-grid td.dv-ok.dv-warn button { background: #fbeabd; color: #7a5300; }
.dv-grid td.dv-back button { position: relative; } .dv-grid td.dv-back button::after { content: ''; position: absolute; top: 2px; right: 2px; width: 5px; height: 5px; border-radius: 50%; background: #1f5f3a; }
.dv-na { background: repeating-linear-gradient(45deg, transparent 0 4px, rgba(120,130,145,.18) 4px 5px); }
.dv-grid td.c:hover button { filter: brightness(.95); }
.dv-pill { display: inline-block; min-width: 62px; text-align: center; font-size: 11px; font-weight: 700; padding: 1px 8px; border-radius: 9px; }
.dv-pill.ok { background: #cfe9d8; color: #1f5f3a; } .dv-pill.late { background: #fbeabd; color: #7a5300; } .dv-pill.wait { background: #eceff3; color: #5b6472; } .dv-pill.bad { background: #f6cfc9; color: #8f2a20; }
.dv-key { font-size: 12px; display: flex; gap: 12px; flex-wrap: wrap; align-items: center; margin: 2px 0 6px; } .dv-key span { display: inline-flex; align-items: center; gap: 4px; } .dv-key i { display: inline-block; width: 14px; height: 14px; border-radius: 3px; }
#dvModal { position: fixed; inset: 0; z-index: 6000; background: rgba(18,35,61,.45); align-items: flex-start; justify-content: center; padding: 16px; overflow: auto; }
.dv-mbox { background: var(--panel, #fff); color: var(--ink); border-radius: 8px; max-width: min(1400px, 96vw); width: 100%; padding: 14px 18px 16px; position: relative; box-shadow: 0 10px 40px rgba(0,0,0,.3); }
#dvMx { position: absolute; top: 6px; right: 12px; font-size: 22px; background: none; border: 0; cursor: pointer; color: var(--ink-soft); }
.dv-mbox h3 { margin: 0 0 2px; font-size: 15px; } .dv-mbox p { margin: 0 0 8px; font-size: 12px; }
.dv-mbox td.msg { white-space: normal; min-width: 320px; max-width: 760px; }
.dv-note { font-size: 12px; margin: 0 0 8px; padding: 6px 10px; border-radius: 6px; background: #fdf0d3; color: #8a5a00; border: 1px solid #e8cf8f; }
.dv-pill.na { background: #eceff3; color: #5b6472; }
</style>
<div class="pp-full"></div>
<?php require_once __DIR__ . "/nav.php"; dc_start(); ?>
<?php
echo '<form method="get" id="dvForm"><header class="ui-filters"><button type="button" class="filters-toggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button><div class="controls">';
if ($fFeed) {
    $ff = $sumBy[$fFeed] ?? null;
    echo '<input type="hidden" name="feed" value="' . $fFeed . '">' . ($goDay !== '' ? '<input type="hidden" name="d" value="' . h($goDay) . '">' : '');
    echo '<div class="control-group"><span class="control-group-label">Feed</span><div class="control-group-row"><b>' . h($ff ? (string)$ff['FeedName'] : 'Feed ' . $fFeed) . '</b> <a href="' . h($cal) . '" style="font-size:12px;align-self:center">Show all feeds</a></div></div>';
} else {
    echo '<div class="control-group"><span class="control-group-label">Feeds</span><div class="control-group-row">' . $mkSel('cat', 'All categories', $cats, $fCat) . $mkSel('show', 'All feeds', ['attn' => 'Needs attention (Failed, Overdue or Behind)'], $fShow) . '<input type="text" class="text-input" name="q" value="' . h($fQ) . '" placeholder="Search…" style="width:150px"></div></div>';
}
echo '<div class="control-group"><span class="control-group-label">From</span><div class="control-group-row"><select name="range" id="dvRange" class="month-select" style="display:none">' . implode('', array_map(function ($v, $l) use ($range) { return '<option value="' . $v . '"' . ($v === $range ? ' selected' : '') . '>' . $l . '</option>'; }, ['custom', 'today', 'yesterday', 'last7', 'last14', 'thismonth'], ['Custom', 'Today', 'Yesterday', 'Last 7 days', 'Last 14 days', 'This month'])) . '</select><input type="date" name="from" id="dvFrom" class="month-select" style="padding:2px 6px" value="' . h($start) . '"></div><span class="control-group-label">To</span><div class="control-group-row"><input type="date" name="to" id="dvTo" class="month-select" style="padding:2px 6px" value="' . h($end) . '">' . ($start !== $today || $end !== $today ? ' <a class="bp-link" href="' . h($cal) . '">Today</a>' : '') . '</div></div>';
echo '<div class="control-group"><span class="control-group-label">Feeds shown</span><div class="control-group-row">' . $mkSel('inact', 'Hide inactive feeds', ['1' => 'Show inactive feeds'], $fInact ? '1' : '') . '</div></div>';
echo '</div></header></form>';
echo '<script>(function () { var f = document.getElementById("dvForm"), rg = document.getElementById("dvRange"), fr = document.getElementById("dvFrom"), to = document.getElementById("dvTo");
  function ymd(d) { return d.getFullYear() + "-" + ("0" + (d.getMonth() + 1)).slice(-2) + "-" + ("0" + d.getDate()).slice(-2); }
  function go() { var d = f.querySelector("input[name=d]"); if (d) d.parentNode.removeChild(d); f.submit(); }
  rg.addEventListener("change", function () { var t = new Date(), a = new Date(t), b = new Date(t), v = rg.value;
    if (v === "custom") return;
    if (v === "yesterday") { a.setDate(t.getDate() - 1); b = new Date(a); } else if (v === "last7") a.setDate(t.getDate() - 6); else if (v === "last14") a.setDate(t.getDate() - 13); else if (v === "thismonth") a = new Date(t.getFullYear(), t.getMonth(), 1);
    fr.value = ymd(a); to.value = ymd(b); go(); });
  [fr, to].forEach(function (i) { i.addEventListener("change", function () { if (fr.value && to.value) { rg.value = "custom"; go(); } }); }); })();
Array.prototype.forEach.call(document.querySelectorAll("#dvForm select:not(#dvRange)"), function (i) { i.addEventListener("change", function () { i.form.submit(); }); }); Array.prototype.forEach.call(document.querySelectorAll("#dvForm input[name=q]"), function (i) { i.addEventListener("keydown", function (e) { if (e.key === "Enter") i.form.submit(); }); });</script>';
foreach ($errs as $e) echo '<p class="bad">' . h($e) . '</p>';
$statBar([['Feeds', $nAct, false, ''], ['Failed', $hc['Failed'], $hc['Failed'] > 0, 'Failed'], ['Overdue', $hc['Overdue'], $hc['Overdue'] > 0, 'Overdue'], ['Behind', $hc['Behind'], $hc['Behind'] > 0, 'Behind'], ['Learning', $hc['Learning'], false, 'Learning'], ['OK', $hc['OK'], false, 'OK']]);
?>
<?php require_once __DIR__ . '/nav.php'; dc_tabs('calendar'); ?>
<div class="dv-key"><span><i style="background:#cfe9d8"></i>Covered</span><span><i style="background:#fbeabd"></i>Only early data (not counted yet)</span><span><i style="background:#f6cfc9"></i>A file failed</span><span><i style="background:#fff;box-shadow:inset 0 0 0 1px #aeb6c2"></i>Nothing for that day</span><span class="dim">Click a cell for the files behind it. A &#9888; (amber) means it loaded but the import logged a warning. Whether a blank day matters is the Data chat's call: see Health and Why under Feed details.</span></div>
<?php if ($feeds && !$dayBy && !$errs): ?><p class="dv-note">The day view (dbo.vFeedDay) returned no rows for these days (<?= h($dvBuild) ?>), so the grid is empty. The feed details below still show.</p><?php endif; ?>
<?php if (!$feeds && !$errs): ?><p class="dim">Nothing to show yet.</p>
<?php elseif (!$keep && $fFeed !== ""): ?><p class="dim">No feeds match these filters.</p>
<?php else:
    $lastCat = null; $open = false;
    $catN = []; $catBad = []; $catKept = []; foreach ($keep as $f) { $c0 = (string)$f['Category']; $catKept[$c0] = ($catKept[$c0] ?? 0) + 1; }
    foreach ($feeds as $f) { $c0 = (string)$f['Category']; if ((int)($f['Active'] ?? 1) === 1 || $fInact) $catN[$c0] = ($catN[$c0] ?? 0) + 1; }
    foreach ($feeds as $f) { $c0 = (string)$f['Category']; if ((int)($f['Active'] ?? 1) === 1 && in_array($f['_h'], ['Failed', 'Overdue', 'Behind'], true)) $catBad[$c0] = ($catBad[$c0] ?? 0) + 1; }
    $keepP = $keep; $have = array_flip(array_map(function ($f) { return (string)$f['Category']; }, $keep));   // a box with nothing to show stays, so the layout does not jump
    if ($fFeed === '') foreach ($feeds as $f) { $c0 = (string)$f['Category']; if (($fCat === '' || $fCat === $c0) && !isset($have[$c0])) { $have[$c0] = 1; $keepP[] = ['Category' => $c0, '_empty' => true]; } }
    usort($keepP, function ($a, $b) { return strcmp((string)$a['Category'], (string)$b['Category']); });
    echo '<div class="dv-panes">';
    foreach ($keepP as $f):
        $cat = (string)$f['Category'];
        if ($cat !== $lastCat) {   // each type gets its own pane, like the cards on the Overview
            if ($open) echo '</tbody></table></div></div>';
            $open = true; $lastCat = $cat; $nb = $catBad[$cat] ?? 0;
            echo '<div class="dv-pane"><h3>' . h($cat) . ' <span class="dim">&middot; ' . (int)($catN[$cat] ?? 0) . ' feed' . (($catN[$cat] ?? 0) === 1 ? '' : 's') . '</span>' . ($fH !== '' ? (($catKept[$cat] ?? 0) ? ' <span class="dv-pill ' . ($fH === 'OK' ? 'ok' : ($fH === 'Behind' ? 'warn' : ($fH === 'Learning' ? 'na' : 'bad'))) . '">' . $catKept[$cat] . ' match' . ($catKept[$cat] === 1 ? '' : 'es') . '</span>' : ' <span class="dv-pill na">None</span>') : ($nb ? ' <span class="dv-pill bad">' . $nb . ' need' . ($nb === 1 ? 's' : '') . ' attention</span>' : ' <span class="dv-pill ok">&#10003; All good</span>')) . '</h3>';
            echo '<div class="table-scroll"><table class="dv-grid"><thead><tr><th style="text-align:left"></th>';
            foreach ($days as $d) { $t = strtotime($d); $wk = (int)date('N', $t) >= 6; echo '<th class="' . ($d === $today ? 'today' : '') . ($wk ? ' wk' : '') . '">' . substr(date('D', $t), 0, 1) . '<br>' . date('j', $t) . '</th>'; }
            echo '</tr></thead><tbody>';
        }
        if (!empty($f['_empty'])) { echo '<tr><td class="dim" colspan="' . (count($days) + 1) . '" style="padding:6px 8px">No feeds match.</td></tr>'; continue; }
        $id = (string)$f['ExpectID']; $act = (int)($f['Active'] ?? 1) === 1; $tn = (int)($f['TaskNumber'] ?? 0);
        $btn = function (string $d, string $tip) use ($id, $f, $tn) { return '<button type="button" data-t="' . $tn . '" data-e="' . h($id) . '" data-from="' . h($d) . '" data-to="' . h($d) . '" data-name="' . h((string)$f['FeedName']) . '" title="' . h($tip) . '">'; };
        echo '<tr class="' . ($act ? '' : 'off') . '"><td class="feed">' . ($fFeed !== '' ? '<span style="font-weight:600;' . ($act ? '' : 'font-weight:400;color:var(--ink-soft)') . '" title="' . h(($act ? '' : 'Inactive. ') . (string)($f['Note'] ?? '')) . '">' . h((string)$f['FeedName']) . '</span>' : '<a class="bp-link" style="' . ($act ? '' : 'font-weight:400;color:var(--ink-soft)') . '" href="' . h($feedLink((string)$id)) . '" title="' . h(($act ? '' : 'Inactive. ') . (string)($f['Note'] ?? '')) . '">' . h((string)$f['FeedName']) . '</a>') . '<small>' . ($f['_h'] === 'OK' ? '' : h($f['_h'])) . '</small></td>';
        foreach ($days as $d) {
            $q = $dayBy[$id][$d] ?? null; $when = date('D, M j', strtotime($d));
            if (!$q) { echo '<td class="c dv-none">' . $btn($d, 'Nothing for ' . $when) . '</button></td>'; continue; }
            $cmp = (int)($q['complete'] ?? 0) === 1; $fail = (int)($q['hasfailed'] ?? 0) === 1; $early = (int)($q['hasearlydata'] ?? 0) === 1;
            $det = trim((string)($q['detail'] ?? '')); $nr = $q['itemrows'] ?? null;
            $warn = $cmp ? $warnIn($tn, $d, $d) : null;
            if ($cmp) { $cls = 'dv-ok'; $lab = ''; $tip = 'Covered'; }
            elseif ($fail) { $cls = 'dv-bad'; $lab = '&#10007;'; $tip = 'A file for this day failed'; }
            elseif ($early) { $cls = 'dv-late'; $lab = ''; $tip = 'Only early data so far: rows from before the day ended, not counted yet'; }
            else { $cls = 'dv-na'; $lab = ''; $tip = 'Nothing counted'; }
            if (!empty($q['completedat']) && $cmp) $tip .= ', complete ' . $dt($q['completedat']);
            if ($nr !== null && $nr !== '') $tip .= ', ' . number_format((int)$nr) . ' rows';
            if ($det !== '') $tip .= ' - ' . $det;
            $tip .= ' (' . $when . ')';
            if ($warn) { $cls .= ' dv-warn'; $lab = trim($lab . ' &#9888;'); $tip .= ' - WARNING: ' . $warn['n'] . ' warning' . ($warn['n'] === 1 ? '' : 's') . ' logged when this loaded: ' . $warn['m']; }
            echo '<td class="c ' . $cls . '">' . $btn($d, $tip) . $lab . '</button></td>';
        }
        echo '</tr>';
    endforeach;
    if ($open) echo '</tbody></table></div></div>';
    echo '</div>';
    echo '<script>(function () { var g = document.querySelector(".dv-panes"); if (!g) return;
  Array.prototype.forEach.call(g.querySelectorAll(".dv-pane"), function (p) { var h = p.querySelector("h3"), b = document.createElement("button"); b.type = "button"; b.className = "dv-xb"; b.textContent = "Expand"; b.title = "Show this block at full size";
    b.addEventListener("click", function () { var on = !p.classList.contains("dv-xl"); Array.prototype.forEach.call(g.querySelectorAll(".dv-pane"), function (o) { o.classList.remove("dv-xl"); var ob = o.querySelector(".dv-xb"); if (ob) ob.textContent = "Expand"; });
      if (on) { p.classList.add("dv-xl"); b.textContent = "Collapse"; } g.classList.toggle("dv-focus", on); fit(); }); h.appendChild(b); });
  function fit() { g.style.removeProperty("--ph"); g.style.removeProperty("--pf"); var n = g.children.length, cols = Math.max(1, getComputedStyle(g).gridTemplateColumns.split(" ").length), rows = Math.ceil(n / cols), top = g.getBoundingClientRect().top + window.pageYOffset, H = Math.max(360, window.innerHeight - top - 16);
    g.style.setProperty("--ph", Math.max(220, Math.floor((H - (rows - 1) * 8 - 22) / rows)) + "px"); g.style.setProperty("--pf", (H - 22) + "px"); }
  fit(); window.addEventListener("resize", fit); window.addEventListener("load", fit); })();</script>';
endif;

// ---- the summary: one row per feed ----
if ($keep):
    $hr = ['Failed' => 1, 'Overdue' => 2, 'Behind' => 3, 'Learning' => 4, 'OK' => 5];
?>
<details style="margin-top:10px"<?= $fFeed ? ' open' : '' ?>><summary style="cursor:pointer;font-size:13px;font-weight:600">Feed details <span class="dim" style="font-weight:400;font-size:12px">&nbsp; <?= h($dvBuild) ?> &middot; <?= count($keep) ?> feeds, with the Data chat's verdict and reason</span></summary>
<div class="table-scroll" style="max-height:60vh"><table class="report-table bp-table" id="dvSum"><thead><tr><th>Result</th><th>Feed</th><th>Category</th><th>Task</th><th>Why</th><th>Last file or load</th><th>Data through</th><th class="num" title="Days from the newest complete data day to today">Days behind</th></tr></thead><tbody>
<?php $sumKeep = $keep; usort($sumKeep, function ($a, $b) use ($hr) { $ta = (int)($a['TaskNumber'] ?? 0); $tb = (int)($b['TaskNumber'] ?? 0); return [$hr[$a['_h']], $ta ?: 99999, (string)$a['FeedName']] <=> [$hr[$b['_h']], $tb ?: 99999, (string)$b['FeedName']]; });
foreach ($sumKeep as $f): $act = (int)($f['Active'] ?? 1) === 1; $tn = (int)($f['TaskNumber'] ?? 0); $hh = $f['_h']; $pc = $hh === 'OK' ? 'ok' : ($hh === 'Learning' ? 'wait' : ($hh === 'Behind' ? 'late' : 'bad')); $db = $f['DaysBehindNow'] ?? null; ?>
    <tr<?= $act ? '' : ' class="dim"' ?>>
        <td data-v="<?= (int)$hr[$hh] ?>"><span class="dv-pill <?= $pc ?>"><?= h($hh) ?></span></td>
        <td><?php $nt = (string)($f['Note'] ?? '') !== '' ? ' title="' . h((string)$f['Note']) . '"' : ''; if ($fFeed !== ''): ?><b<?= $nt ?>><?= h((string)$f['FeedName']) ?></b><?php else: ?><a class="bp-link" href="<?= h($feedLink((string)$f['ExpectID'])) ?>"<?= $nt ?>><?= h((string)$f['FeedName']) ?></a><?php endif; ?><?= $act ? '' : ' <span class="dim">(inactive' . ((string)($f['Note'] ?? '') !== '' ? ': ' . h((string)$f['Note']) : '') . ')</span>' ?></td>
        <td><?= h((string)$f['Category']) ?></td>
        <td data-v="<?= $tn ?>"><?= $tn ? '<a class="bp-link" href="' . h(BASE_URL . '/it/deliveries/jobs.php?task=' . $tn) . '" target="_blank" rel="noopener" title="Open this task in Job activity (new tab)">Task ' . $tn . '</a> ' . h((string)($f['TaskName'] ?? '')) : h((string)($f['TaskName'] ?? '')) ?></td>
        <td><?= h(trim((string)($f['Reason'] ?? ''))) ?></td>
        <td data-v="<?= h($ymd($f['LastItemAt'] ?? '') . ' ' . $tm($f['LastItemAt'] ?? '')) ?>"><?= h($dt($f['LastItemAt'] ?? '')) ?><?= trim((string)($f['LastItemName'] ?? '')) !== '' ? '<div class="dim" style="font-size:11px">' . h(trim((string)$f['LastItemName'])) . '</div>' : '' ?></td>
        <td data-v="<?= h($ymd($f['LatestDataDay'] ?? '')) ?>"><?= $ymd($f['LatestDataDay'] ?? '') !== '' ? h(date('D, M j', strtotime($ymd($f['LatestDataDay'])))) : '' ?></td>
        <td class="num" data-v="<?= is_numeric($db) ? (int)$db : -1 ?>"><?= is_numeric($db) ? (int)$db : '' ?></td>
    </tr>
<?php endforeach; ?>
</tbody></table></div></details>
<?php bp_sort_js(['dvSum']); endif; ?>

<div id="dvModal" style="display:none"><div class="dv-mbox"><button type="button" id="dvMx" aria-label="Close">&times;</button><div id="dvMb"></div></div></div>
<script>
(function () {
  var box = document.getElementById('dvModal'), mb = document.getElementById('dvMb'), URL0 = <?= json_encode($self . 'items.php') ?>;
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function when(s) { if (!s) return ''; var d = new Date(s.replace(' ', 'T')); if (isNaN(d)) return esc(s); return d.toLocaleDateString('en-CA', { weekday: 'short', month: 'short', day: 'numeric' }) + ', ' + d.toLocaleTimeString('en-CA', { hour: 'numeric', minute: '2-digit' }); }
  function day(s) { var d = new Date(s + 'T12:00:00'); return isNaN(d) ? esc(s) : d.toLocaleDateString('en-CA', { weekday: 'short', month: 'short', day: 'numeric' }); }
  function close() { box.style.display = 'none'; }
  document.getElementById('dvMx').addEventListener('click', close);
  box.addEventListener('click', function (e) { if (e.target === box) close(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
  var sCol = -1, sDir = 1;
  mb.addEventListener('click', function (e) {
    var th = e.target.closest ? e.target.closest('th') : null; if (!th) return;
    var tbl = th.closest('table'); if (!tbl || !tbl.tBodies[0]) return;
    var idx = Array.prototype.indexOf.call(th.parentNode.children, th);
    sDir = (sCol === idx) ? -sDir : 1; sCol = idx;
    Array.prototype.forEach.call(th.parentNode.children, function (t) { t.classList.remove('s-asc', 's-desc'); });
    th.classList.add(sDir === 1 ? 's-asc' : 's-desc');
    function v(td) { var x = td.hasAttribute('data-v') ? td.getAttribute('data-v') : td.textContent.trim(); if (x !== '' && !isNaN(x.replace(/,/g, ''))) return parseFloat(x.replace(/,/g, '')); return x.toLowerCase(); }
    var rows = Array.prototype.slice.call(tbl.tBodies[0].rows).map(function (r, i) { return { r: r, i: i, v: v(r.cells[idx]) }; });
    rows.sort(function (a, b) {
      var an = a.v === '', bn = b.v === ''; if (an || bn) return an === bn ? a.i - b.i : (an ? 1 : -1);
      var c = (typeof a.v === 'number' && typeof b.v === 'number') ? a.v - b.v : String(a.v).localeCompare(String(b.v), undefined, { numeric: true });
      return c ? c * sDir : a.i - b.i;
    });
    rows.forEach(function (o) { tbl.tBodies[0].appendChild(o.r); });
  });
  function open(b) {
    sCol = -1; sDir = 1;
    var e = b.getAttribute('data-e'), a = b.getAttribute('data-from'), z = b.getAttribute('data-to'), nm = b.getAttribute('data-name');
    box.style.display = 'flex';
    mb.innerHTML = '<h3>' + esc(nm) + '</h3><p class="dim">' + (a === z ? day(a) : day(a) + ' to ' + day(z)) + ' &middot; ' + esc(b.getAttribute('title') || '') + '</p><p class="dim">Loading&hellip;</p>';
    fetch(URL0 + '?e=' + encodeURIComponent(e) + '&t=' + encodeURIComponent(b.getAttribute('data-t') || '0') + '&from=' + encodeURIComponent(a) + '&to=' + encodeURIComponent(z), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); }).then(function (j) {
        var head = mb.innerHTML.replace(/<p class="dim">Loading[^<]*<\/p>/, '');
        if (!j || !j.ok) { mb.innerHTML = head + '<p class="bad">' + esc((j && j.error) || 'Could not be read') + '</p>'; return; }
        if (!j.rows.length && a === z && j.slot && String(j.slot.status).toLowerCase() === 'received' && j.slot.detail) { mb.innerHTML = head + '<p class="dim">' + esc(j.slot.detail) + '</p>'; return; }   // on file with no rows that day (the day's own text says which file)
        if (!j.rows.length) { mb.innerHTML = head + '<p class="dim">' + (a === z ? 'Nothing is on file for this day: no rows or files dated ' + day(a) + ' have loaded.' : 'Nothing is on file for this slot.') + '</p>'; return; }
        var lo = '', hi = ''; j.rows.forEach(function (r) { var x = (r.at || '').substr(0, 10); if (x) { if (!lo || x < lo) lo = x; if (!hi || x > hi) hi = x; } });
        var tk = b.getAttribute('data-t');
        if (tk && tk !== '0' && lo) head += '<p style="margin:0 0 6px;font-size:12px"><a class="bp-link" target="_blank" rel="noopener" href="<?= h(BASE_URL) ?>/it/deliveries/jobs.php?task=' + encodeURIComponent(tk) + '&from=' + lo + '&to=' + hi + '">See the job runs for Task ' + esc(tk) + ' on ' + (lo === hi ? day(lo) : day(lo) + ' to ' + day(hi)) + '</a></p>';
        if (j.warn && j.warn.length) { head += '<div style="background:#fbeabd;color:#7a5300;border-radius:5px;padding:6px 10px;margin:0 0 8px;font-size:12.5px"><b>&#9888; ' + j.warn.length + ' warning' + (j.warn.length === 1 ? '' : 's') + ' logged when this loaded</b><br>' + j.warn.slice(0, 6).map(function (w) { return esc(when(w.at)) + ' &ndash; ' + esc(w.msg); }).join('<br>') + (j.warn.length > 6 ? '<br>&hellip; and ' + (j.warn.length - 6) + ' more' : '') + '</div>'; }
        var h = head + '<div class="table-scroll" style="max-height:78vh"><table class="report-table bp-table"><thead><tr><th>Item date</th><th>Received</th><th>Loaded</th><th>Item</th><th class="num">Rows</th><th>Result</th><th>Detail</th></tr></thead><tbody>';
        j.rows.forEach(function (r) {
          var bad = /^(failed|empty|partial)/i.test(r.result), ok = /^ok/i.test(r.result);
          var lag = (r.lag !== null && r.lag !== undefined) ? r.lag : r.at ? Math.round((new Date(r.at.substr(0, 10) + 'T12:00:00') - new Date(r.d + 'T12:00:00')) / 86400000) : null;
          h += '<tr><td data-v="' + esc(r.d) + '">' + day(r.d) + '</td><td data-v="' + esc(r.at) + '">' + when(r.at) + '</td><td data-v="' + (lag == null ? '' : lag) + '">' + (lag == null ? '' : lag <= 0 ? 'Same day' : '+' + lag + ' day' + (lag === 1 ? '' : 's') + ' later') + '</td><td>' + esc(r.name) + '</td><td class="num">' + (r.rows == null ? '' : r.rows.toLocaleString('en-CA')) + '</td><td style="font-weight:700;color:' + (bad ? 'var(--fail)' : ok ? '#1f7a4a' : 'var(--ink-soft)') + '">' + esc(r.result) + '</td><td class="msg">' + esc(r.detail) + '</td></tr>';
        });
        mb.innerHTML = h + '</tbody></table></div>' + (j.rows.length >= 400 ? '<p class="dim">Showing the latest 400.</p>' : '');
      }).catch(function () { mb.innerHTML = mb.innerHTML.replace(/<p class="dim">Loading[^<]*<\/p>/, '') + '<p class="bad">Could not reach the server.</p>'; });
  }
  document.addEventListener('click', function (e) { var b = e.target.closest ? e.target.closest('.dv-grid td.c button') : null; if (b) open(b); });
<?php if ($fFeed && $goDay !== ''): ?>
  Array.prototype.some.call(document.querySelectorAll('.dv-grid td.c button'), function (b) { if (b.getAttribute('data-from') <= <?= json_encode($goDay) ?> && <?= json_encode($goDay) ?> <= b.getAttribute('data-to')) { open(b); return true; } return false; });
<?php endif; ?>
})();
</script>
<?php dc_end(); require __DIR__ . '/../../includes/footer.php'; ?>
