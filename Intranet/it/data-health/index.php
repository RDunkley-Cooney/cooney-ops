<?php
/**
 * IT > Data Health: the morning work list. Built on the Data chat's handoff 2026-11-30:
 *   dbo.vDataHealthCheckStatus (one row per check) and dbo.vDataHealthWorkList (one row per open exception, same shape for every check).
 * An exception's key is CheckID + ItemType + ItemID + Message: a note clears it (dbo.DataHealthNote, written by note.php) and it comes back if the message changes.
 * Each item links into the Data Coverage tabs (DetailTab) for the detail. Read only here (report_ro); notes are written through fuel_editor.
 */
$pageTitle = 'Data Health';
$dhBuild = 'build 1919';   // shown in any error so a stale copy on the server is obvious
ini_set('max_execution_time', 120);
require __DIR__ . '/../../includes/functions.php';
require_page_access('it-data-health');
require_once __DIR__ . '/../../includes/ui.php';
require __DIR__ . '/../../payroll/brokers/lib.php';   // bp_sort_js()
$pdo = get_pdo();
$self = BASE_URL . '/it/data-health/';
$cov = BASE_URL . '/it/data-coverage/';
$today = date('Y-m-d');

$sev = in_array($_GET['sev'] ?? '', ['2', '3'], true) ? (int)$_GET['sev'] : 1;   // 1 = High only (default), 2 = High and Medium, 3 = all
$fOwner = trim((string)($_GET['own'] ?? '')); $fArea = trim((string)($_GET['area'] ?? '')); $fType = trim((string)($_GET['it'] ?? '')); $fCheck = trim((string)($_GET['chk'] ?? ''));
foreach (['fOwner', 'fArea', 'fType', 'fCheck'] as $v) if (strlen($$v) > 60) $$v = substr($$v, 0, 60);
$qry = trim((string)($_GET['q'] ?? '')); if (strlen($qry) > 60) $qry = substr($qry, 0, 60);
$clr = in_array($_GET['cl'] ?? '', ['1', '2'], true) ? (int)$_GET['cl'] : 0;   // 0 hide cleared (default), 1 show everything, 2 cleared only

$errs = [];
$run = function (string $sql, array $p = []) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($p); return $st->fetchAll(PDO::FETCH_ASSOC); };
$toTime = function ($v) { $x = preg_replace('/\s+/', ' ', preg_replace('/:(AM|PM)$/i', ' $1', trim((string)$v))); $t = strtotime($x); return $t ?: false; };
$dDate = function ($v) use ($toTime) { if ($v === null || $v === '') return ''; $t = $toTime($v); return $t ? date('D, M j', $t) : (string)$v; };
$ymd = function ($v) use ($toTime) { if ($v === null || $v === '') return ''; $t = $toTime($v); return $t ? date('Y-m-d', $t) : ''; };

$checks = []; $work = []; $notes = []; $noteErr = '';
try { $checks = $run("SELECT * FROM dbo.vDataHealthCheckStatus ORDER BY SortOrder, CheckID"); } catch (Throwable $e) { $errs[] = 'The check list could not be read (' . $dhBuild . '): ' . safe_err($e); }
try { $work = $run("SELECT TOP 20000 * FROM dbo.vDataHealthWorkList ORDER BY Severity, SortOrder, CheckID, ItemID"); } catch (Throwable $e) { $errs[] = 'The work list could not be read (' . $dhBuild . '): ' . safe_err($e); }
try { foreach ($run("SELECT CheckID, ItemType, ItemID, Message, Note FROM dbo.DataHealthNote") as $r) $notes[$r['CheckID'] . '|' . $r['ItemType'] . '|' . $r['ItemID'] . '|' . $r['Message']] = $r['Note']; }
catch (Throwable $e) { $noteErr = 'Notes are not available yet: run sql/234_Create-DataHealthNote.sql in SSMS (' . $dhBuild . ': ' . safe_err($e) . ')'; }

// ---- link into the Data Coverage tabs: DetailTab + ItemType + ItemID + ItemDate ----
$link = function (array $r) use ($cov, $ymd, $today) {
    $tab = trim((string)($r['DetailTab'] ?? '')); $t = trim((string)($r['ItemType'] ?? '')); $id = trim((string)($r['ItemID'] ?? '')); $d = $ymd($r['ItemDate'] ?? null);
    $win = $d !== '' ? ['r' => 'custom', 'from' => date('Y-m-d', strtotime($d . ' -6 days')), 'to' => min($today, date('Y-m-d', strtotime($d . ' +1 day')))] : [];
    $k = $t === 'Driver' ? 'driver' : ($t === 'Trailer' ? 'trailer' : '');
    // A task warning opens that task's WARNING lines in TaskExecutionLog (routine ones the Data chat ignores are hidden there)
    if (strtoupper(trim((string)($r['CheckID'] ?? ''))) === 'TASK_WARNING' && preg_match('/(\d+)/', trim($t . ' ' . $id), $tw))
        return BASE_URL . '/it/deliveries/exceptions.php?' . http_build_query(['type' => 'warning', 'days' => 2, 'q' => 'Task ' . $tw[1]]);
    // A scheduled task / import job ("Task 7 Gate Data Import") opens its run history in Job Activity, on the item's date
    if (preg_match('/^Task\s*#?\s*(\d+)\b/i', trim($t . ' ' . $id), $tm) || ($tab === 'Job Activity' && preg_match('/(\d+)/', $id, $tm)))
        return BASE_URL . '/it/deliveries/jobs.php?' . http_build_query(['task' => $tm[1]] + ($d !== '' ? ['from' => date('Y-m-d', strtotime($d . ' -6 days')), 'to' => min($today, date('Y-m-d', strtotime($d . ' +1 day')))] : []));
    if (strtoupper(trim((string)($r['CheckID'] ?? ''))) === 'FUEL_CARD_DENIED' || strtoupper(trim((string)($r['CheckID'] ?? ''))) === 'FUEL_CARD_ALERT') return BASE_URL . '/fuel/declined/';
    switch ($tab) {
        case 'Day detail': if ($t === 'Trailer') return $cov . '?' . http_build_query(['tab' => 'trailers', 'id' => $id] + $win); return $cov . '?' . http_build_query(['tab' => 'day', 'k' => $k === 'driver' ? 'driver' : 'unit', 'id' => $id] + $win);
        case 'IDs': return $cov . '?' . http_build_query(['tab' => 'ids', 'q' => $id, 'res' => 'ALL']);
        case 'Fleet lists': return $cov . '?' . http_build_query(['tab' => 'fleet', 'q' => $id, 'res' => 'ALL']);
        case 'Pay periods': return $cov . '?' . http_build_query(['tab' => 'pay', 'res' => 'ALL']);
        case 'Reports': return $cov . '?' . http_build_query(['tab' => 'reports', 'feed' => $id]);
        case 'Trucks': if ($d !== '' && in_array(strtoupper(trim((string)($r['CheckID'] ?? ''))), ['TRUCK_MOVED_NO_DRIVER', 'TRUCK_LEG_NO_GPS'], true)) return $cov . '?' . http_build_query(['tab' => 'day', 'k' => 'unit', 'id' => $id] + $win);
            return $cov . '?' . http_build_query(['tab' => 'trucks', 'q' => $id]);
        case 'Fuel check':   // the fuel checks: the item type says which Fuel page shows it
            if (strncasecmp(trim((string)($r['CheckID'] ?? '')), 'FUEL_ESSO_', 10) === 0) return BASE_URL . '/fuel/esso-invoices/';   // the Esso invoice checks (FUEL_ESSO_INVOICE, _UNPAID, _PAYABLES)
            if ($t === 'Fuel card') return BASE_URL . '/fuel/cards/?' . http_build_query(['q' => $id]);
            if ($t === 'Invoice') return BASE_URL . '/fuel/yard-tanks/' . ($d !== '' ? '?' . http_build_query(['r' => 'custom'] + $win) : '');
            if ($t === 'Delivery') return BASE_URL . '/fuel/yard-dips/' . ($d !== '' ? '?' . http_build_query(['r' => 'custom'] + $win) : '');
            return BASE_URL . '/fuel/';
        case 'Import Schedule': return BASE_URL . '/it/deliveries/';   // retired page: its job is done by Deliveries
        case 'Deliveries': return BASE_URL . '/it/deliveries/calendar.php?' . http_build_query(['feed' => $id] + ($d !== '' ? ['d' => $d] : []));
        case 'Feeds': $fk = preg_match('/^(Unit|Driver|Trailer):/i', $id, $m) ? strtolower($m[1]) : ''; $fk = $fk === 'unit' ? '' : $fk;
            return $cov . '?' . http_build_query(['tab' => 'feeds', 'k' => $fk] + $win + (stripos($id, 'TMW legs') !== false && $d !== '' ? ['gap' => $d] : []));
    }
    return $cov;
};

// the Data Coverage page is retired: items whose detail was there show as plain text
$link0 = $link; $link = function (array $r) use ($link0, $cov) { $u = $link0($r); return strpos($u, $cov) === 0 ? '' : $u; };
// ---- the work list after the filters ----
foreach ($work as $i => $r) { $key = ($r['CheckID'] ?? '') . '|' . ($r['ItemType'] ?? '') . '|' . ($r['ItemID'] ?? '') . '|' . ($r['Message'] ?? ''); $work[$i]['_Key'] = json_encode([(string)($r['CheckID'] ?? ''), (string)($r['ItemType'] ?? ''), (string)($r['ItemID'] ?? ''), (string)($r['Message'] ?? '')], JSON_UNESCAPED_UNICODE); $work[$i]['_Note'] = $notes[$key] ?? ''; $work[$i]['_Cl'] = array_key_exists($key, $notes) ? 1 : 0; }
$options = function (array $rows, string $col) { $o = []; foreach ($rows as $r) { $v = trim((string)($r[$col] ?? '')); if ($v !== '') $o[$v] = $v; } ksort($o); return $o; };
$oOwner = $options($work, 'Owner') + $options($checks, 'Owner'); ksort($oOwner); $oArea = $options($work, 'Area') + $options($checks, 'Area'); ksort($oArea); $oType = $options($work, 'ItemType');
$oCheck = []; foreach ($checks as $c) $oCheck[(string)$c['CheckID']] = (string)($c['CheckName'] ?? $c['CheckID']);
$rows = array_values(array_filter($work, function ($r) use ($sev, $fOwner, $fArea, $fType, $fCheck, $qry, $clr) {
    if ((int)($r['Severity'] ?? 3) > $sev) return false;
    if ($fOwner !== '' && (string)($r['Owner'] ?? '') !== $fOwner) return false; if ($fArea !== '' && (string)($r['Area'] ?? '') !== $fArea) return false;
    if ($fType !== '' && (string)($r['ItemType'] ?? '') !== $fType) return false; if ($fCheck !== '' && (string)($r['CheckID'] ?? '') !== $fCheck) return false;
    if ($qry !== '' && stripos(($r['ItemID'] ?? '') . ' ' . ($r['Message'] ?? '') . ' ' . ($r['CheckName'] ?? '') . ' ' . ($r['_Note'] ?? ''), $qry) === false) return false;
    if ($clr === 0 && $r['_Cl']) return false; if ($clr === 2 && !$r['_Cl']) return false; return true; }));
$nHigh = 0; $nNew = 0; $nClr = 0; foreach ($work as $r) { if ($r['_Cl']) { $nClr++; continue; } if ((int)($r['Severity'] ?? 3) === 1) $nHigh++; if ($ymd($r['FirstSeen'] ?? null) === $today) $nNew++; }
// A Fired check counts only its open items: cleared ones (a note written) no longer count, and a check whose items are all cleared moves to the OK group as "Cleared".
$openBy = []; $clBy = []; $newBy = [];
foreach ($work as $r) { $ck = (string)($r['CheckID'] ?? ''); if ($r['_Cl']) { $clBy[$ck] = ($clBy[$ck] ?? 0) + 1; continue; } $openBy[$ck] = ($openBy[$ck] ?? 0) + 1; if ($ymd($r['FirstSeen'] ?? null) === $today) $newBy[$ck] = ($newBy[$ck] ?? 0) + 1; }
foreach ($checks as $i => $c) { if ((string)($c['Status'] ?? '') !== 'Fired') continue; $ck = (string)($c['CheckID'] ?? '');
    if (!empty($clBy[$ck]) || !empty($openBy[$ck])) { $checks[$i]['OpenItems'] = $openBy[$ck] ?? 0; $checks[$i]['NewToday'] = $newBy[$ck] ?? 0; if (empty($openBy[$ck]) && !empty($clBy[$ck])) { $checks[$i]['Status'] = 'Cleared'; $checks[$i]['RunMessage'] = $clBy[$ck] . ' cleared with a note. ' . (string)($c['RunMessage'] ?? ''); } } }
$byStatus = []; foreach ($checks as $c) $byStatus[(string)($c['Status'] ?? '')][] = $c;
$failing = array_merge($byStatus['Broken'] ?? [], $byStatus['Error'] ?? [], $byStatus['Fired'] ?? [], $byStatus['Not run'] ?? []);
$okList = array_merge($byStatus['Cleared'] ?? [], $byStatus['OK'] ?? []); $offList = $byStatus['Disabled'] ?? [];
$lastRun = null; foreach ($checks as $c) if (!empty($c['LastRunAt']) && ($lastRun === null || ($toTime($c['LastRunAt']) ?: 0) > ($toTime($lastRun) ?: 0))) $lastRun = $c['LastRunAt'];
$nBad = count($byStatus['Broken'] ?? []) + count($byStatus['Error'] ?? []);

$breadcrumb = '<a href="' . BASE_URL . '/it/">IT</a> / Data Health';
require __DIR__ . '/../../includes/header.php';
$statBar = function (array $items): void { echo '<div class="stat-bar">'; foreach ($items as $x) echo '<div class="stat"><span class="k">' . h($x[0]) . '</span><span class="v' . (!empty($x[2]) ? ' flag' : '') . '">' . h((string)$x[1]) . '</span></div>'; echo '</div>'; };
$mkSel = function ($name, $label, $opts, $sel) { $o = '<option value="">' . h($label) . '</option>'; foreach ($opts as $v => $l) $o .= '<option value="' . h((string)$v) . '"' . ((string)$v === (string)$sel ? ' selected' : '') . '>' . h((string)$l) . '</option>'; return '<select name="' . h($name) . '" class="month-select">' . $o . '</select>'; };
$sevName = [1 => 'High', 2 => 'Medium', 3 => 'Low'];
?>
<style>
.dim { color: var(--ink-soft); }
.bp-table th, .bp-table td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; }
.bp-table th { padding: 5px 8px; cursor: pointer; user-select: none; } .bp-table th:hover { text-decoration: underline; }
.bp-table th.s-asc::after { content: " \25B2"; font-size: 9px; } .bp-table th.s-desc::after { content: " \25BC"; font-size: 9px; }
.bp-table td.num, .bp-table th.num { text-align: right; font-family: var(--font-mono); }
.bp-table td.msg { white-space: normal; min-width: 280px; max-width: 520px; }
.bp-table td.bad { color: var(--fail); font-weight: 600; } .bp-table td.warn { color: #9a6b00; font-weight: 600; } .bp-table td.ok { color: #1f7a4a; font-weight: 600; }
.bp-link { color: var(--accent); font-weight: 600; text-decoration: none; }
.dh-pill { display: inline-block; min-width: 56px; text-align: center; font-size: 11px; font-weight: 700; padding: 1px 8px; border-radius: 9px; }
.dh-s1 { background: #f6cfc9; color: #8f2a20; } .dh-s2 { background: #fbeabd; color: #7a5300; } .dh-s3 { background: #eceff3; color: #5b6472; }
.dh-box { border: 1px solid var(--line); border-radius: 6px; padding: 6px 10px; margin: 0 0 8px; background: #fff; } .dh-box h3 { margin: 0 0 4px; font-size: 14px; }
.dh-checks { max-height: 30vh; overflow: auto; } details.dh-ok > summary { cursor: pointer; font-size: 13px; color: #1f5f3a; font-weight: 600; } details.dh-ok { margin-top: 4px; }
.dh-note { font-size: 12px; margin: 0 0 8px; padding: 6px 10px; border-radius: 6px; background: #fdf0d3; color: #8a5a00; border: 1px solid #e8cf8f; }
.dh-nin { width: 190px; font-size: 12px; padding: 2px 5px; } .dh-nsave, .dh-nopen { font-size: 11px; padding: 2px 8px; cursor: pointer; } .dh-nmsg { font-size: 11px; margin-left: 6px; color: var(--ink-soft); }
</style>
<div class="pp-full"></div>
<?php
echo '<form method="get" id="dhForm"><header class="ui-filters"><button type="button" class="filters-toggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button><div class="controls">';
echo '<div class="control-group"><span class="control-group-label">Work list</span><div class="control-group-row">' . $mkSel('sev', 'High only', ['2' => 'High and Medium', '3' => 'All severities'], $sev === 1 ? '' : (string)$sev) . $mkSel('own', 'All owners', $oOwner, $fOwner) . $mkSel('area', 'All areas', $oArea, $fArea) . $mkSel('it', 'All item types', $oType, $fType) . $mkSel('chk', 'All checks', $oCheck, $fCheck) . $mkSel('cl', 'Not cleared', ['1' => 'Include cleared', '2' => 'Cleared only'], $clr ? (string)$clr : '') . '<input type="text" name="q" class="text-input" style="width:140px" value="' . h($qry) . '" placeholder="Search&hellip;" autocomplete="off"></div></div>';
echo '</div></header></form>';
echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#dhForm select"), function (i) { i.addEventListener("change", function () { i.form.submit(); }); }); Array.prototype.forEach.call(document.querySelectorAll("#dhForm input[name=q]"), function (i) { i.addEventListener("keydown", function (e) { if (e.key === "Enter") i.form.submit(); }); });</script>';
foreach ($errs as $e) echo '<p class="bad">' . h($e) . '</p>';
$statBar([['Open items', count($work) - $nClr], ['High', $nHigh, $nHigh > 0], ['New today', $nNew], ['Checks failing', count($failing), count($failing) > 0], ['Broken or errored', $nBad, $nBad > 0], ['Cleared', $nClr], ['Last run', $lastRun ? date('D, M j, g:i A', $toTime($lastRun) ?: 0) : '-']]);

$fuelOn = $fArea === 'Fuel'; $fuelUrl = '?' . http_build_query(array_filter(['sev' => $_GET['sev'] ?? '', 'area' => $fuelOn ? '' : 'Fuel']));
echo '<div style="margin:0 0 8px"><a href="' . h($fuelUrl) . '" class="dh-nsave" style="display:inline-block;text-decoration:none;font-size:12px;padding:3px 12px;margin-right:8px;' . ($fuelOn ? 'background:#1f5f3a;color:#fff;border-color:#1f5f3a;' : '') . '" title="' . ($fuelOn ? 'Show every area again' : 'Show only the Fuel checks and their items') . '">Fuel checks' . ($fuelOn ? ' (on)' : '') . '</a><button type="button" id="dhRun" class="dh-nsave" style="font-size:12px;padding:3px 12px" title="Run every check now instead of waiting for the next scheduled run">Run checks now</button><span id="dhRunMsg" class="dim" style="font-size:12px;margin-left:8px" aria-live="polite"></span></div>';
// ---- one block per state of the checks: failing ones listed, OK ones collapsed ----
$chkRow = function (array $c) use ($self, $sevName, $dDate, $link, $toTime) {
    $st = (string)($c['Status'] ?? ''); $cls = in_array($st, ['Broken', 'Error'], true) ? 'bad' : ($st === 'Fired' ? 'warn' : (in_array($st, ['OK', 'Cleared'], true) ? 'ok' : 'dim')); $sv = (int)($c['Severity'] ?? 3);
    $det = trim((string)($c['DetailTab'] ?? '')); $lr = !empty($c['LastRunAt']) ? date('D, M j, g:i A', $toTime($c['LastRunAt']) ?: 0) : '';
    echo '<tr><td><a class="bp-link" href="' . h($self . '?chk=' . urlencode((string)$c['CheckID']) . '&sev=3&cl=1') . '" title="' . h((string)($c['Description'] ?? '')) . '">' . h((string)($c['CheckName'] ?? $c['CheckID'])) . '</a></td><td>' . h((string)($c['Area'] ?? '')) . '</td><td>' . h((string)($c['Owner'] ?? '')) . '</td><td data-v="' . $sv . '"><span class="dh-pill dh-s' . $sv . '">' . h($sevName[$sv] ?? '') . '</span></td><td class="' . $cls . '">' . h($st) . '</td>'
        . '<td class="num" data-v="' . (float)($c['OpenItems'] ?? 0) . '">' . h(number_format((float)($c['OpenItems'] ?? 0))) . '</td><td class="num" data-v="' . (float)($c['NewToday'] ?? 0) . '">' . h(number_format((float)($c['NewToday'] ?? 0))) . '</td><td class="msg' . (in_array($st, ['Broken', 'Error'], true) ? ' bad' : '') . '">' . h((string)($c['RunMessage'] ?? '')) . '</td><td data-v="' . h(!empty($c['LastRunAt']) ? date('Y-m-d H:i', $toTime($c['LastRunAt']) ?: 0) : '') . '">' . h($lr) . '</td><td><a href="#" class="bp-link dh-rc" data-chk="' . h((string)$c['CheckID']) . '" title="Run just this check again">Re-check</a></td></tr>';
};
$chkHead = '<thead><tr><th>Check</th><th>Area</th><th>Owner</th><th>Severity</th><th>Status</th><th class="num">Open</th><th class="num">New today</th><th>Run message</th><th>Last run</th><th></th></tr></thead>';
if ($failing) { echo '<div class="dh-box"><h3>Checks that need attention</h3><div class="dh-checks"><table class="report-table bp-table" id="dhChkBad">' . $chkHead . '<tbody>'; foreach ($failing as $c) $chkRow($c); echo '</tbody></table></div>';
    if ($nBad) echo '<p class="dim" style="margin:4px 0 0;font-size:12px">Broken: the check found more than it is allowed to list, so nothing went on the work list; treat it as a bad check, not as work. Error: the check\'s SQL failed.</p>'; echo '</div>'; }
elseif ($checks) echo '<div class="dh-note" style="background:#eef6f0;color:#1f5f3a;border-color:#cfe5d6">Every check is OK.</div>';
if ($okList) { echo '<details class="dh-ok"><summary>' . count($okList) . (count($okList) === 1 ? ' check OK or cleared' : ' checks OK or cleared') . '</summary><div class="dh-box"><table class="report-table bp-table" id="dhChkOk">' . $chkHead . '<tbody>'; foreach ($okList as $c) $chkRow($c); echo '</tbody></table></div></details>'; }
if ($offList) { echo '<details class="dh-ok"><summary class="dim">' . count($offList) . ' disabled</summary><div class="dh-box"><table class="report-table bp-table" id="dhChkOff">' . $chkHead . '<tbody>'; foreach ($offList as $c) $chkRow($c); echo '</tbody></table></div></details>'; }
if ($noteErr !== '') echo '<div class="dh-note">' . h($noteErr) . '</div>';
bp_sort_js(array_values(array_filter([$failing ? 'dhChkBad' : null, $okList ? 'dhChkOk' : null, $offList ? 'dhChkOff' : null])));
?>
<h3 style="margin:10px 0 4px;font-size:14px">Work list <span class="dim" style="font-weight:400;font-size:12px">&nbsp; <?= h($dhBuild) ?> &middot; <?= count($rows) ?> shown. <?= $sev === 1 ? 'High severity only: choose All severities for the rest. ' : '' ?>Write a note and press Clear to take an item off; it comes back if its message changes.</span></h3>
<?php if (!$checks && !$work && !$errs): ?><p class="dim">Nothing to show yet.</p>
<?php elseif (!$rows): ?><p class="dim">Nothing on the work list<?= $sev === 1 ? ' at High severity' : '' ?><?= $clr === 0 && $nClr ? ' (' . $nClr . ' cleared)' : '' ?>.</p>
<?php else: ?>
<div class="table-scroll table-fill" data-fit-below><table class="report-table bp-table" id="dhWork"><thead><tr><th>Severity</th><th>Check</th><th>Item</th><th>Date</th><th>Message</th><th class="num">Days open</th><th class="num">Reopened</th><th>Owner</th><th>Note</th></tr></thead><tbody>
<?php foreach ($rows as $r): $sv = (int)($r['Severity'] ?? 3); $cl = !empty($r['_Cl']); ?>
<tr><td data-v="<?= $sv ?>"><span class="dh-pill dh-s<?= $sv ?>"><?= h($sevName[$sv] ?? '') ?></span></td>
<td data-v="<?= h((string)($r['CheckName'] ?? '')) ?>"><?= h((string)($r['CheckName'] ?? $r['CheckID'])) ?></td>
<td data-v="<?= h((string)($r['ItemID'] ?? '')) ?>"><?php $lk = $link($r); $lt = h((string)($r['ItemType'] ?? '')) . ' ' . h((string)($r['ItemID'] ?? '')); echo $lk !== '' ? '<a class="bp-link" href="' . h($lk) . '" title="Open ' . h((string)($r['DetailTab'] ?? 'the detail')) . '">' . $lt . '</a>' : $lt; ?></td>
<td data-v="<?= h($ymd($r['ItemDate'] ?? null)) ?>"><?= h($dDate($r['ItemDate'] ?? null)) ?></td>
<td class="msg"><?= h((string)($r['Message'] ?? '')) ?></td>
<td class="num" data-v="<?= (int)($r['DaysOpen'] ?? 0) ?>"><?= h((string)(int)($r['DaysOpen'] ?? 0)) ?></td>
<td class="num<?= (int)($r['TimesReopened'] ?? 0) > 0 ? ' warn' : '' ?>" data-v="<?= (int)($r['TimesReopened'] ?? 0) ?>"><?= (int)($r['TimesReopened'] ?? 0) > 0 ? 'x' . (int)$r['TimesReopened'] : '' ?></td>
<td><?= h((string)($r['Owner'] ?? '')) ?></td>
<td data-v="<?= h($r['_Note']) ?>"><input type="text" class="dh-nin" maxlength="300" value="<?= h($r['_Note']) ?>" placeholder="Note to clear" data-nk="<?= h($r['_Key']) ?>"> <button type="button" class="dh-nsave"><?= $cl ? 'Save' : 'Clear' ?></button><?= $cl ? ' <button type="button" class="dh-nopen" title="Put this back on the list">Reopen</button>' : '' ?><span class="dh-nmsg"></span></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php bp_sort_js(['dhWork']); ?>
<script>
(function () {
  var t = document.getElementById('dhWork'), URL0 = <?= json_encode($self . 'note.php') ?>; if (!t) return;
  function go(b, open) {
    var td = b.closest('td'), inp = td.querySelector('.dh-nin'), msg = td.querySelector('.dh-nmsg'), nk = JSON.parse(inp.getAttribute('data-nk'));
    if (!open && !inp.value.trim()) { msg.textContent = 'write a note first'; return; }
    msg.textContent = 'saving…';
    fetch(URL0, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ checkid: nk[0], itemtype: nk[1], itemid: nk[2], message: nk[3], note: inp.value, action: open ? 'reopen' : 'save' }) })
      .then(function (r) { return r.json(); }).then(function (j) { if (j.success) location.reload(); else msg.textContent = j.error || 'could not save'; }).catch(function () { msg.textContent = 'could not save'; });
  }
  t.addEventListener('click', function (e) { var b = e.target.closest('button.dh-nsave, button.dh-nopen'); if (b) go(b, b.classList.contains('dh-nopen')); });
  t.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target.classList.contains('dh-nin')) { e.preventDefault(); go(e.target.closest('td').querySelector('.dh-nsave'), false); } });
})();
</script>
<?php endif; ?>
<script>
(function () {   // Run checks now / Re-check: a full run can take a minute or more, so show a running state; Busy shows the message and is not retried
  var URL1 = <?= json_encode($self . 'run.php') ?>, btn = document.getElementById('dhRun'), msg = document.getElementById('dhRunMsg'), busy = false;
  if (!btn) return;
  function run(chk, label) {
    if (busy) return; busy = true; var t0 = Date.now(), tick;
    var all = document.querySelectorAll('#dhRun, .dh-rc'); Array.prototype.forEach.call(all, function (b) { b.style.pointerEvents = 'none'; b.style.opacity = '.5'; });
    function show() { msg.style.color = ''; msg.textContent = 'Running ' + label + ' … ' + Math.round((Date.now() - t0) / 1000) + 's (a full run can take a minute or more)'; }
    function done(text, bad) { clearInterval(tick); busy = false; Array.prototype.forEach.call(all, function (b) { b.style.pointerEvents = ''; b.style.opacity = ''; }); msg.style.color = bad ? 'var(--fail)' : ''; msg.textContent = text; }
    show(); tick = setInterval(show, 1000);
    var ctl = window.AbortController ? new AbortController() : null, to = setTimeout(function () { if (ctl) ctl.abort(); }, 330000);
    fetch(URL1, { method: 'POST', credentials: 'same-origin', signal: ctl ? ctl.signal : undefined, body: new URLSearchParams(chk ? { checkid: chk } : {}) })
      .then(function (r) { return r.json(); }).then(function (j) {
        clearTimeout(to);
        if (!j.success) { done(j.error || 'The run could not be started.', true); return; }
        if (j.status === 'Done') { done('Done: ' + (j.checks !== null ? j.checks + ' check' + (j.checks === 1 ? '' : 's') + ' run, ' : '') + (j.open !== null ? j.open + ' open problem' + (j.open === 1 ? '' : 's') + ', ' : '') + (j.seconds !== null ? j.seconds + 's' : '') + '. Reloading…', false); setTimeout(function () { location.reload(); }, 800); }
        else if (j.status === 'Busy') done((j.message || 'A run is already going.') + ' Try again in a minute.', true);
        else done((j.status || 'Failed') + ': ' + (j.message || 'the run did not finish.'), true);
      }).catch(function () { clearTimeout(to); done('The run did not answer in time. It may still be going on the server: reload in a minute to see the new results.', true); });
  }
  btn.addEventListener('click', function () { run('', 'all checks'); });
  document.addEventListener('click', function (e) { var a = e.target.closest ? e.target.closest('a.dh-rc') : null; if (a) { e.preventDefault(); run(a.getAttribute('data-chk'), a.getAttribute('data-chk')); } });
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
