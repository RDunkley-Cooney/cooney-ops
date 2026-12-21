<?php
/**
 * IT > Data Check > Import configuration: the feed register (dbo.FeedExpectation), reduced to what a person decides: the feed's name, category, Active and a note.
 * Task, kind, match and any schedule fields belong to the Data chat and are shown read-only; nothing here judges when a file is due.
 * Edit saves through save.php (dbo.usp_FeedExpectationSave); there is no add and no delete (a feed is switched off with Active). History reads dbo.FeedExpectationLog (history.php).
 */
$pageTitle = 'Data Check - Settings';
$dvBuild = 'build 1975';
require __DIR__ . '/../../includes/functions.php';
require_page_access('it-deliveries');
require_once __DIR__ . '/../../includes/ui.php';
require __DIR__ . '/../../payroll/brokers/lib.php';   // bp_sort_js()
$pdo = get_pdo();
$self = BASE_URL . '/it/deliveries/';
$canEdit = user_can_access_page('it-deliveries-edit');
$fCat = trim((string)($_GET['cat'] ?? '')); if (strlen($fCat) > 30) $fCat = '';
$fInact = ($_GET['inact'] ?? '') === '1';
$fS = in_array($_GET['s'] ?? '', ['all', 'active', 'inactive'], true) ? $_GET['s'] : '';   // a stat tile
$fQ = trim((string)($_GET['q'] ?? '')); if (strlen($fQ) > 60) $fQ = substr($fQ, 0, 60);

$errs = []; $rows = []; $tasks = []; $sources = [];
try { $rows = $pdo->query("SELECT * FROM dbo.FeedExpectation")->fetchAll(PDO::FETCH_ASSOC); }
catch (Throwable $e) { $errs[] = 'The register could not be read (' . $dvBuild . '): ' . safe_err($e) . ' (If it says permission denied, run sql/239.)'; }
try { foreach ($pdo->query("SELECT taskNumber, Name FROM dbo.TaskHeader ORDER BY taskNumber")->fetchAll(PDO::FETCH_ASSOC) as $t) $tasks[(int)$t['taskNumber']] = trim((string)$t['Name']); }
catch (Throwable $e) { $errs[] = 'The task list could not be read: ' . safe_err($e); }

catch (Throwable $e) { $errs[] = 'The data source list (dbo.vFeedDataSource) could not be read: ' . safe_err($e); }

$toTime = function ($v) { $x = preg_replace('/\s+/', ' ', preg_replace('/:(AM|PM)$/i', ' $1', trim((string)$v))); return strtotime($x) ?: false; };
// one register row -> the fields the page uses; column names are found without regard to case, so a renamed or extra column does not break it
$ALIAS = ['ExpectID' => ['ExpectID'], 'FeedName' => ['FeedName'], 'Category' => ['Category'], 'TaskNumber' => ['TaskNumber'], 'Kind' => ['Kind'], 'Match' => ['Match', 'MatchPattern', 'Pattern'],
          'Frequency' => ['Frequency'], 'WeekDay' => ['WeekDay'], 'IntervalDays' => ['IntervalDays'], 'DueDays' => ['DueDays'], 'DueTime' => ['DueTime'], 'MinCount' => ['MinCount'],
          'AllowEmpty' => ['AllowEmpty'], 'Active' => ['Active'], 'StartDate' => ['StartDate'], 'Note' => ['Note']];
$used = [];
$norm = function (array $r) use ($ALIAS, $toTime, &$used) {
    $lc = []; foreach ($r as $k => $v) $lc[strtolower($k)] = [$k, $v];
    $o = [];
    foreach ($ALIAS as $f => $names) { $o[$f] = ''; foreach ($names as $n) if (isset($lc[strtolower($n)])) { $o[$f] = $lc[strtolower($n)][1]; $used[strtolower($lc[strtolower($n)][0])] = 1; break; } }
    $o['DueTime'] = $o['DueTime'] === null ? '' : substr(preg_match('/^\d{1,2}:\d{2}/', (string)$o['DueTime']) ? (string)$o['DueTime'] : ($toTime($o['DueTime']) ? date('H:i', $toTime($o['DueTime'])) : (string)$o['DueTime']), 0, 5);
    $o['StartDate'] = ($o['StartDate'] === null || $o['StartDate'] === '') ? '' : (($t = $toTime($o['StartDate'])) ? date('Y-m-d', $t) : '');
    foreach (['AllowEmpty', 'Active'] as $b) $o[$b] = (int)($o[$b] === '' || $o[$b] === null ? 0 : $o[$b]) ? 1 : 0;
    foreach (['TaskNumber', 'WeekDay', 'IntervalDays'] as $n) $o[$n] = ($o[$n] === '' || $o[$n] === null) ? '' : (int)$o[$n];
    foreach (['ExpectID', 'FeedName', 'Category', 'Kind', 'Match', 'Frequency', 'Note'] as $s) $o[$s] = trim((string)($o[$s] ?? ''));
    $o['DueDays'] = $o['DueDays'] === '' ? 0 : (int)$o['DueDays']; $o['MinCount'] = $o['MinCount'] === '' ? 1 : (int)$o['MinCount'];
    return $o;
};
$list = []; foreach ($rows as $r) { $used = []; $n = $norm($r); $extra = []; foreach ($r as $k => $v) if (empty($used[strtolower($k)])) $extra[$k] = $v === null ? '' : trim((string)$v); $n['_extra'] = $extra; $list[] = $n; }
$cats = []; foreach ($list as $n) if ($n['Category'] !== '') $cats[$n['Category']] = $n['Category']; ksort($cats);
$extraCols = []; foreach ($list as $n) foreach ($n['_extra'] as $k => $v) $extraCols[$k] = 1;
$nAll = count($list); $nAct = 0; foreach ($list as $n) if ($n['Active']) $nAct++;
$keep = array_values(array_filter($list, function ($n) use ($fCat, $fInact, $fQ, $fS) {
    if ($fS === 'inactive') { if ($n['Active']) return false; } elseif ($fS === 'all') { } elseif (!$n['Active'] && !$fInact && $fS !== 'active') return false;
    if ($fCat !== '' && $n['Category'] !== $fCat) return false;
    if ($fQ !== '' && stripos($n['ExpectID'] . ' ' . $n['FeedName'] . ' ' . $n['Match'] . ' ' . $n['Note'], $fQ) === false) return false;
    return true;
}));
usort($keep, function ($a, $b) { return [$a['Category'], $a['FeedName']] <=> [$b['Category'], $b['FeedName']]; });
$WD = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

$mkSel = function ($name, $label, $opts, $sel) { $o = '<option value="">' . h($label) . '</option>'; foreach ($opts as $v => $l) $o .= '<option value="' . h((string)$v) . '"' . ((string)$v === (string)$sel ? ' selected' : '') . '>' . h((string)$l) . '</option>'; return '<select name="' . h($name) . '" class="month-select">' . $o . '</select>'; };
$statBar = function (array $items) use ($fS): void { echo '<div class="stat-bar">'; foreach ($items as $x) { $on = $fS === $x[2]; $q = $_GET; unset($q['s'], $q['inact']); if (!$on) $q['s'] = $x[2]; echo '<a class="stat' . ($on ? ' on' : '') . '" href="' . h(BASE_URL . '/it/deliveries/settings.php' . ($q ? '?' . http_build_query($q) : '')) . '" title="' . ($on ? 'Back to the default list' : 'Show only these') . '" style="text-decoration:none;color:inherit;cursor:pointer"><span class="k">' . h($x[0]) . '</span><span class="v">' . h((string)$x[1]) . '</span></a>'; } echo '</div>'; };
$breadcrumb = '<a href="' . BASE_URL . '/it/">IT</a> / <a href="' . h($self) . '">Data Check</a> / Settings';
require __DIR__ . '/../../includes/header.php';
?>
<style>
.dim { color: var(--ink-soft); }
.bp-table th, .bp-table td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; }
.bp-table th { padding: 5px 8px; cursor: pointer; user-select: none; } .bp-table th:hover { text-decoration: underline; }
.bp-table th.s-asc::after { content: " \25B2"; font-size: 9px; } .bp-table th.s-desc::after { content: " \25BC"; font-size: 9px; }
.bp-table td.num, .bp-table th.num { text-align: right; font-family: var(--font-mono); }
.bp-table td.msg { white-space: normal; min-width: 200px; max-width: 420px; }
.bp-table tr.off td { color: var(--ink-soft); }
.bp-link { color: var(--accent); font-weight: 600; text-decoration: none; background: none; border: 0; padding: 0; cursor: pointer; font-size: inherit; font-family: inherit; }
.dv-bar { display: flex; align-items: center; gap: 10px; margin: 0 0 8px; font-size: 12px; }
.dv-btn { font-size: 13px; font-weight: 600; padding: 4px 12px; border-radius: 5px; border: 1px solid var(--line); background: var(--panel); color: var(--ink); cursor: pointer; }
.dv-btn.pri { background: var(--accent, #1f4f8f); border-color: var(--accent, #1f4f8f); color: #fff; }
#dvModal, #dvHist { position: fixed; inset: 0; z-index: 6000; background: rgba(18,35,61,.45); align-items: flex-start; justify-content: center; padding: 16px; overflow: auto; }
.dv-mbox { background: var(--panel, #fff); color: var(--ink); border-radius: 8px; max-width: min(760px, 96vw); width: 100%; padding: 14px 18px 16px; position: relative; box-shadow: 0 10px 40px rgba(0,0,0,.3); }
#dvHist .dv-mbox { max-width: min(1200px, 96vw); }
.dv-x { position: absolute; top: 6px; right: 12px; font-size: 22px; background: none; border: 0; cursor: pointer; color: var(--ink-soft); }
.dv-mbox h3 { margin: 0 0 8px; font-size: 15px; }
.dv-f { display: grid; grid-template-columns: 1fr 1fr; gap: 8px 14px; }
.dv-f label { display: block; font-size: 12px; font-weight: 600; color: var(--ink-soft); }
.dv-f input[type=text], .dv-f input[type=number], .dv-f input[type=time], .dv-f input[type=date], .dv-f select { width: 100%; box-sizing: border-box; font-size: 13px; padding: 4px 6px; margin-top: 2px; }
.dv-f .w2 { grid-column: 1 / -1; } .dv-f .chk label { display: inline-flex; gap: 5px; align-items: center; font-weight: 500; color: var(--ink); margin-right: 16px; }
.dv-help { font-size: 12px; color: var(--ink-soft); margin: 2px 0 0; line-height: 1.35; font-weight: 400; }
.dv-err { background: #f6cfc9; color: #8f2a20; border-radius: 5px; padding: 6px 10px; font-size: 13px; margin: 8px 0 0; }
.dv-okbox { background: #cfe9d8; color: #1f5f3a; border-radius: 5px; padding: 8px 10px; font-size: 13px; margin: 8px 0 0; }
.dv-help b { color: var(--ink); }
</style>
<div class="pp-full"></div>
<?php require_once __DIR__ . "/nav.php"; dc_start(); ?>
<?php
echo '<form method="get" id="dvForm"><header class="ui-filters"><button type="button" class="filters-toggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button><div class="controls">';
echo '<div class="control-group"><span class="control-group-label">Feeds</span><div class="control-group-row">' . $mkSel('cat', 'All categories', $cats, $fCat) . $mkSel('inact', 'Hide inactive', ['1' => 'Show inactive'], $fInact ? '1' : '') . '<input type="text" class="text-input" name="q" value="' . h($fQ) . '" placeholder="Search…" style="width:150px"></div></div>';
echo '</div></header></form>';
echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#dvForm select"), function (i) { i.addEventListener("change", function () { i.form.submit(); }); }); Array.prototype.forEach.call(document.querySelectorAll("#dvForm input[type=text]"), function (i) { i.addEventListener("keydown", function (e) { if (e.key === "Enter") i.form.submit(); }); });</script>';
foreach ($errs as $e) echo '<p class="bad">' . h($e) . '</p>';
$statBar([['Expected feeds', $nAll, 'all'], ['Active', $nAct, 'active'], ['Inactive', $nAll - $nAct, 'inactive']]);
?>
<?php require_once __DIR__ . '/nav.php'; dc_tabs('settings'); ?>
<div class="dv-bar"><?php if (!$canEdit): ?><span class="dim">You can view the settings but not change them.</span><?php endif; ?>
<span class="dim"><?= count($keep) ?> shown. Only the name, category, Active and note are set here; when a file is expected is learned by the Data chat. New feeds come from the Data chat. Untick Active to stop watching a feed.</span></div>
<?php if (!$keep): ?><p class="dim">No expectations match these filters.</p><?php else: ?>
<div class="table-scroll table-fill"><table class="report-table bp-table" id="dvSet"><thead><tr>
<th>ID</th><th>Feed</th><th>Category</th><th>Task</th><th>Kind</th><th>Match</th><th>Active</th><th>Note</th>
<th data-nosort></th></tr></thead><tbody>
<?php foreach ($keep as $n): $tk = $n['TaskNumber'] === '' ? '' : ($n['TaskNumber'] . ' ' . ($tasks[$n['TaskNumber']] ?? '')); $sdT = $n['StartDate'] === '' ? '' : date('D, M j', strtotime($n['StartDate'])); $json = $n; unset($json['_extra']); ?>
<tr class="<?= $n['Active'] ? '' : 'off' ?>"><td><?= h($n['ExpectID']) ?></td><td><b><?= h($n['FeedName']) ?></b></td><td><?= h($n['Category']) ?></td><td><?= h(trim($tk)) ?></td><td><?= h($n['Kind']) ?></td><td><?= h($n['Match']) ?></td>
<td><?= $n['Active'] ? 'Yes' : 'No' ?></td><td class="msg"><?= h($n['Note']) ?></td>
<td><?php if ($canEdit): ?><button type="button" class="bp-link dv-edit" data-row="<?= h(json_encode($json)) ?>">Edit</button> &nbsp; <?php endif; ?><button type="button" class="bp-link dv-hist" data-e="<?= h($n['ExpectID']) ?>" data-name="<?= h($n['FeedName']) ?>">History</button></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php bp_sort_js(['dvSet']); endif; ?>

<div id="dvHist" style="display:none"><div class="dv-mbox"><button type="button" class="dv-x" data-close="dvHist" aria-label="Close">&times;</button><div id="dvHb"></div></div></div>
<?php if ($canEdit):
    $taskOpts = '<option value="">(none)</option>'; foreach ($tasks as $no => $nm) $taskOpts .= '<option value="' . (int)$no . '">' . h($no . ' ' . $nm) . '</option>'; ?>
<div id="dvModal" style="display:none"><div class="dv-mbox"><button type="button" class="dv-x" data-close="dvModal" aria-label="Close">&times;</button>
<h3 id="dvTitle">Edit feed</h3>
<form id="dvEdit" autocomplete="off"><input type="hidden" name="expect_id"><div class="dv-f">
<div class="w2"><label>Feed name<input type="text" name="feed_name" maxlength="100"></label></div>
<div><label>Category<select name="category"><option value="">Choose&hellip;</option><option>Import</option><option>Report</option><option>Telematics</option><option>Backup</option></select></label></div>
<div class="chk" style="align-self:end"><label><input type="checkbox" name="active" value="1" checked> Active (untick to stop watching)</label></div>
<div class="w2"><label>Note<input type="text" name="note" maxlength="300"></label></div>
<div class="w2"><p class="dv-help" id="dvFixed"></p></div>
</div>
<div id="dvMsg"></div>
<div style="margin-top:10px;display:flex;gap:8px"><button type="submit" class="dv-btn pri" id="dvSave">Save</button><button type="button" class="dv-btn" data-close="dvModal">Cancel</button></div>
</form></div></div>
<?php endif; ?>
<script>
(function () {
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function $(id) { return document.getElementById(id); }
  Array.prototype.forEach.call(document.querySelectorAll('[data-close]'), function (b) { b.addEventListener('click', function () { $(b.getAttribute('data-close')).style.display = 'none'; }); });
  ['dvModal', 'dvHist'].forEach(function (id) { var m = $(id); if (m) m.addEventListener('click', function (e) { if (e.target === m) m.style.display = 'none'; }); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') ['dvModal', 'dvHist'].forEach(function (id) { var m = $(id); if (m) m.style.display = 'none'; }); });

  // ---- History ----
  Array.prototype.forEach.call(document.querySelectorAll('.dv-hist'), function (b) {
    b.addEventListener('click', function () {
      var hb = $('dvHb'); $('dvHist').style.display = 'flex';
      hb.innerHTML = '<h3>History: ' + esc(b.getAttribute('data-name')) + '</h3><p class="dim">Loading&hellip;</p>';
      fetch('<?= h($self) ?>history.php?e=' + encodeURIComponent(b.getAttribute('data-e')), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
        var head = '<h3>History: ' + esc(b.getAttribute('data-name')) + '</h3>';
        if (!j || !j.ok) { hb.innerHTML = head + '<p class="bad">' + esc((j && j.error) || 'Could not be read') + '</p>'; return; }
        if (!j.rows.length) { hb.innerHTML = head + '<p class="dim">No changes are logged for this expectation.</p>'; return; }
        var h = head + '<div class="table-scroll" style="max-height:78vh"><table class="report-table bp-table"><thead><tr><th>When</th><th>By</th><th>Action</th><th>Before</th><th>After</th></tr></thead><tbody>';
        j.rows.forEach(function (r) { var d = new Date(r.at.replace(' ', 'T')); var w = isNaN(d) ? esc(r.at) : d.toLocaleDateString('en-CA', { weekday: 'short', month: 'short', day: 'numeric' }) + ', ' + d.toLocaleTimeString('en-CA', { hour: 'numeric', minute: '2-digit' });
          h += '<tr><td>' + w + '</td><td>' + esc(r.by) + '</td><td>' + esc(r.action) + '</td><td class="msg">' + esc(r.before) + '</td><td class="msg">' + esc(r.after) + '</td></tr>'; });
        hb.innerHTML = h + '</tbody></table></div>';
      }).catch(function () { hb.innerHTML = '<p class="bad">Could not reach the server.</p>'; });
    });
  });

<?php if ($canEdit): ?>
  // ---- Edit ----
  var f = $('dvEdit');
  function openForm(r) {
    $('dvMsg').innerHTML = ''; f.reset();
    $('dvTitle').textContent = 'Edit: ' + r.FeedName;
    f.expect_id.value = r.ExpectID; f.feed_name.value = r.FeedName; f.category.value = r.Category; f.active.checked = !!r.Active; f.note.value = r.Note;
    $('dvFixed').innerHTML = 'ID <b>' + esc(r.ExpectID) + '</b> &middot; kind <b>' + esc(r.Kind) + '</b>' + (r.TaskNumber === '' ? '' : ' &middot; task <b>' + esc(r.TaskNumber) + '</b>') + (r.Match ? ' &middot; match <b>' + esc(r.Match) + '</b>' : '') + '. These are set by the Data chat.';
    $('dvSave').disabled = false; $('dvSave').textContent = 'Save'; $('dvModal').style.display = 'flex';
  }
  Array.prototype.forEach.call(document.querySelectorAll('.dv-edit'), function (b) { b.addEventListener('click', function () { openForm(JSON.parse(b.getAttribute('data-row'))); }); });
  f.addEventListener('submit', function (e) {
    e.preventDefault();
    var sv = $('dvSave'); sv.disabled = true; sv.textContent = 'Saving (a few seconds)…'; $('dvMsg').innerHTML = '';
    fetch('<?= h($self) ?>save.php', { method: 'POST', credentials: 'same-origin', body: new FormData(f) }).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server sent an unexpected reply.' }; }); }).then(function (j) {
      if (!j || !j.ok) { sv.disabled = false; sv.textContent = 'Save'; $('dvMsg').innerHTML = '<div class="dv-err">' + esc((j && j.error) || 'The save failed.') + '</div>'; return; }
      var r = j.row || {};
      $('dvMsg').innerHTML = '<div class="dv-okbox">Saved' + '. The pages pick up the change at the next hourly run (:15).</div>';
      sv.textContent = 'Saved'; var c = document.createElement('button'); c.type = 'button'; c.className = 'dv-btn'; c.textContent = 'Close and refresh the list'; c.addEventListener('click', function () { location.reload(); }); sv.parentNode.appendChild(c);
    }).catch(function () { sv.disabled = false; sv.textContent = 'Save'; $('dvMsg').innerHTML = '<div class="dv-err">Could not reach the server.</div>'; });
  });
<?php endif; ?>
})();
</script>
<?php dc_end(); require __DIR__ . '/../../includes/footer.php'; ?>
