<?php
require_once __DIR__ . '/../../includes/functions.php';   // a direct request for this file needs a login too
/**
 * Data Check dashboard (included at the top of the Data Check page, it/deliveries/index.php).
 * One answer to "did my data load, was it correct, and if not when and why":
 *   a verdict, a tile per area, and a "Needs you" list of only the things a person has to act on.
 * Sources, all read only: dbo.vFeedDay (per feed and day), dbo.vFeedLastSeen (Health and Reason from the Data chat), dbo.FeedDeliveryItem (empty / failed files by name), dbo.TaskExecutionLog (real warnings),
 *   dbo.vDataHealthWorkList + dbo.DataHealthNote (correctness, High severity by default) and dbo.FeedExpectation (projects what falls due).
 * Expects from the page: $pdo, $self, $today, $feeds (feed list shaped ExpectID, FeedName, Category, Kind, TaskNumber, TaskName, Active), $sk, $toTime, $ymd, $errs, $dvBuild.
 */
$dbBack = 14;            // days looked back for things still not put right
$dbSev = in_array($_GET['sev'] ?? '', ['2', '3'], true) ? (int)$_GET['sev'] : 1;   // Data Health: 1 High only (default), 2 High and Medium, 3 all
$dbFrom = date('Y-m-d', strtotime($today . ' -' . $dbBack . ' days'));
$dbArea = function ($cat) { $c = strtolower(trim((string)$cat)); return $c === 'report' ? 'Reports' : ($c === 'telematics' ? 'Telematics' : ($c === 'backup' ? 'Backups' : 'Imports')); };
$dbDay = function (string $d) use ($today) { $t = strtotime($d); $x = date('D, M j', $t); return $d === $today ? $x . ' (today)' : ($d === date('Y-m-d', strtotime($today . ' +1 day')) ? $x . ' (tomorrow)' : $x); };
$dbHist = $today !== date('Y-m-d');   // looking at a past day
$dbB = $dbHist ? [':b' => date('Y-m-d', strtotime($today . ' +1 day'))] : [];
$dbItems = []; $dbCovered = 0; $dbSoFar = 0; $dbRefreshed = '';

$dbInfo = [];   // ExpectID => register facts from the status view
foreach ($feeds as $f) $dbInfo[(string)$f['ExpectID']] = ['name' => (string)$f['FeedName'], 'cat' => (string)$f['Category'], 'kind' => (string)($f['Kind'] ?? ''), 'task' => (int)($f['TaskNumber'] ?? 0), 'taskName' => trim((string)($f['TaskName'] ?? '')), 'active' => (int)($f['Active'] ?? 1) === 1];

// ---- 1. one row per feed and day (dbo.vFeedDay): facts only, no schedule. Used for the 14-day strip. ----
$dbDays = [];   // ExpectID => day => state (ok / warn / bad)
$dbProb = [];   // nothing is judged here any more: the verdicts come from dbo.vFeedLastSeen (Health and Reason) below
try {
    $st = $pdo->prepare("SELECT * FROM dbo.vFeedDay WHERE [Day] >= :a AND [Day] <= :b"); $st->execute([':a' => $dbFrom, ':b' => $today]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $q = array_change_key_case($r, CASE_LOWER); $e = trim((string)($q['expectid'] ?? '')); $i = $dbInfo[$e] ?? null; if (!$i || !$i['active']) continue;
        $d = $ymd($q['day'] ?? ''); if ($d === '' || $d > $today) continue;
        if ((int)($q['hasfailed'] ?? 0) === 1 && (int)($q['complete'] ?? 0) !== 1) $c = 'bad';
        elseif ((int)($q['complete'] ?? 0) === 1) $c = 'ok';
        elseif ((int)($q['hasearlydata'] ?? 0) === 1 && $d < $today) $c = 'warn';
        else continue;
        $dbDays[$e][$d] = $c;
    }
} catch (Throwable $e) { $errs[] = 'The feed days could not be read for the dashboard (' . $dvBuild . '): ' . safe_err($e); }

// ---- per-area health strip: the last 14 days, worst state of the day across the area's feeds ----
$dbStrip = []; $dbFeedN = []; $dbOnTime = [];
foreach ($dbInfo as $e => $i) if ($i['active']) { $a = $dbArea($i['cat']); $dbFeedN[$a] = ($dbFeedN[$a] ?? 0) + 1; }
$rank = ['none' => 0, 'ok' => 1, 'warn' => 2, 'bad' => 3];
foreach ($dbDays as $e => $byD) { $a = $dbArea($dbInfo[$e]['cat']);
    foreach ($byD as $d => $c) { if (!isset($dbStrip[$a][$d]) || $rank[$c] > $rank[$dbStrip[$a][$d]]) $dbStrip[$a][$d] = $c; if ($d === $today && $c === 'ok') $dbOnTime[$a] = ($dbOnTime[$a] ?? 0) + 1; }
}

// ---- 2. files that came in empty or failed, by name (unless a good copy came in after) ----
$dbRepl = [];
$dbFileIds = []; foreach ($dbInfo as $e => $i) if ($i['active'] && in_array($i['kind'], ['File', 'SGReport'], true)) $dbFileIds[] = (string)$e;
if ($dbFileIds) {
    try {
        $ph = []; $pr = [':a' => $dbFrom]; foreach ($dbFileIds as $n => $e) { $ph[] = ':e' . $n; $pr[':e' . $n] = $e; }
        $st = $pdo->prepare("SELECT ExpectID, CONVERT(varchar(10), ItemDate, 23) AS D, CONVERT(varchar(16), ReceivedAt, 120) AS A, ItemName, Result, Detail FROM dbo.FeedDeliveryItem
                             WHERE ItemDate >= :a" . ($dbHist ? " AND ItemDate <= :b" : '') . " AND ReceivedAt IS NOT NULL AND Result IN ('OK', 'Empty', 'Failed') AND ExpectID IN (" . implode(',', $ph) . ") ORDER BY ReceivedAt DESC");
        $st->execute($pr + ($dbHist ? [':b' => $today] : []));
        $okAt = []; $badRows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $e = (string)$r['ExpectID']; if ($r['Result'] === 'OK') { if (!isset($okAt[$e][$r['D']]) || $r['A'] > $okAt[$e][$r['D']]) $okAt[$e][$r['D']] = $r['A']; } else $badRows[] = $r; }
        foreach ($badRows as $r) { $e = (string)$r['ExpectID']; if (isset($okAt[$e][$r['D']]) && $okAt[$e][$r['D']] > $r['A']) continue; $dbRepl[] = $r; }
    } catch (Throwable $e) { $errs[] = 'The empty and failed files could not be read for the dashboard (' . $dvBuild . '): ' . safe_err($e); }
}
$dbReplFeed = []; foreach ($dbRepl as $r) $dbReplFeed[(string)$r['ExpectID']] = true;

// build the items from 2
foreach ($dbRepl as $r) {
    $e = (string)$r['ExpectID']; $i = $dbInfo[$e]; $t = $toTime($r['A']);
    $dbItems[] = ['area' => $dbArea($i['cat']), 'sev' => 2, 'what' => 'Replace ' . trim((string)$r['ItemName']), 'when' => ($t ? 'came in ' . date('D, M j, g:i A', $t) : $dbDay($r['D'])),
        'why' => ($r['Result'] === 'Failed' ? 'Failed to load' : 'Arrived empty') . ' (' . $i['name'] . '). ' . trim((string)$r['Detail']), 'url' => $self . 'run.php?' . http_build_query(['e' => $e, 'd' => $r['D']]), 'n' => 1];
}

// ---- 3. real warnings the imports logged in the last 2 days (routine ones on the ignore list are left out) ----
try {
    $wBase = "FROM dbo.TaskExecutionLog l WHERE UPPER(LTRIM(RTRIM(l.LogLevel))) IN ('WARN', 'WARNING') AND l.LogDateTime >= :a AND l.TaskNumber IS NOT NULL" . ($dbHist ? " AND l.LogDateTime < :b" : '');
    $wCols = "SELECT CAST(l.TaskNumber AS int) AS N, COUNT(*) AS C, MAX(LEFT(l.LogMessage, 200)) AS M, CONVERT(varchar(16), MAX(l.LogDateTime), 120) AS T ";
    $wIgn = " AND NOT EXISTS (SELECT 1 FROM dbo.DataHealthWarningIgnore g WHERE g.Active = 1 AND (g.TaskNumber IS NULL OR CAST(g.TaskNumber AS varchar(10)) = CAST(l.TaskNumber AS varchar(10))) AND l.LogMessage LIKE g.Pattern)";
    $wGrp = " GROUP BY CAST(l.TaskNumber AS int)"; $wFrom = date('Y-m-d', strtotime($today . ' -1 day'));
    $wp = [':a' => $wFrom] + ($dbHist ? [':b' => date('Y-m-d', strtotime($today . ' +1 day'))] : []);
    try { $st = $pdo->prepare($wCols . $wBase . $wIgn . $wGrp); $st->execute($wp); }
    catch (Throwable $e) { $st = $pdo->prepare($wCols . $wBase . $wGrp); $st->execute($wp); }
    $tn = []; foreach ($dbInfo as $i) if ($i['task'] > 0 && $i['taskName'] !== '' && !isset($tn[$i['task']])) $tn[$i['task']] = $i['taskName'];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $n = (int)$r['N']; $t = $toTime($r['T']);
        $dbItems[] = ['area' => 'Imports', 'sev' => 1, 'what' => 'Warning: ' . ($tn[$n] ?? 'Task ' . $n), 'when' => $t ? date('D, M j, g:i A', $t) : 'last 2 days', 'why' => (int)$r['C'] . ' warning' . ((int)$r['C'] === 1 ? '' : 's') . ': ' . trim((string)$r['M']),
            'url' => BASE_URL . '/it/deliveries/exceptions.php?' . http_build_query(['type' => 'warning', 'days' => 2, 'q' => 'Task ' . $n]), 'n' => (int)$r['C']];
    }
} catch (Throwable $e) { $errs[] = 'The import warnings could not be read for the dashboard (' . $dvBuild . '): ' . safe_err($e); }

// ---- 3b. import runs the Data chat records (dbo.vFeedRun): failed or stalled runs not followed by a good one, and rejected rows still open ----
if (!$dbHist) {
    try {
        $good = []; $badRuns = [];
        foreach ($pdo->query("SELECT TOP 800 * FROM dbo.vFeedRun WHERE StartedAt >= '" . $dbFrom . "' ORDER BY StartedAt DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $q = array_change_key_case($r, CASE_LOWER); $k = (string)($q['expectid'] ?? '') . '|' . strtolower(trim((string)($q['itemname'] ?? ''))); $s = (string)($q['status'] ?? ''); $t = $toTime($q['startedat'] ?? '') ?: 0;
            if (in_array($s, ['Complete', 'Partial'], true)) { if (!isset($good[$k]) || $t > $good[$k]) $good[$k] = $t; }
            elseif ($s === 'Failed' || (int)($q['stalled'] ?? 0) === 1) $badRuns[] = [$q, $k, $t];
        }
        foreach ($badRuns as [$q, $k, $t]) {
            if (isset($good[$k]) && $good[$k] > $t) continue;
            $e = (string)($q['expectid'] ?? ''); $i = $dbInfo[$e] ?? null; $stall = (int)($q['stalled'] ?? 0) === 1;
            $dbItems[] = ['area' => $i ? $dbArea($i['cat']) : 'Imports', 'sev' => 2, 'what' => ($stall ? 'Run stalled: ' : 'Run failed: ') . trim((string)($q['itemname'] ?? '')), 'when' => $t ? date('D, M j, g:i A', $t) : '',
                'why' => trim((string)($q['statusdetail'] ?? '')) !== '' ? trim((string)$q['statusdetail']) : ($stall ? 'Still running after 2 hours.' : 'The import could not load the file.'), 'url' => $self . 'run.php?' . http_build_query(['e' => $e] + ($t ? ['d' => date('Y-m-d', $t)] : [])), 'n' => 1];
        }
        foreach ($pdo->query("SELECT RunID, ExpectID, ItemName, COUNT(*) AS N, MAX(DetectedAt) AS T FROM dbo.vFeedRowException WHERE ResolutionStatus = 'Open' GROUP BY RunID, ExpectID, ItemName")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $e = (string)$r['ExpectID']; $i = $dbInfo[$e] ?? null; $t = $toTime($r['T']);
            $dbItems[] = ['area' => $i ? $dbArea($i['cat']) : 'Imports', 'sev' => 1, 'what' => 'Rejected rows: ' . trim((string)$r['ItemName']), 'when' => $t ? date('D, M j, g:i A', $t) : '',
                'why' => (int)$r['N'] . ' row' . ((int)$r['N'] === 1 ? '' : 's') . ' rejected and not yet reviewed.', 'url' => $self . 'exceptions.php?' . http_build_query(['run' => (int)$r['RunID'], 'type' => 'row', 'days' => 90]), 'n' => (int)$r['N']];
        }
    } catch (Throwable $e) { /* the run record is only there for imports the Data chat has switched on */ }
}

// ---- 3c. server health (written hourly by the root collector): red items and a collector that has stopped ----
if (!$dbHist && is_readable('/var/lib/intranet-health/status.json')) {
    $hj = json_decode((string)@file_get_contents('/var/lib/intranet-health/status.json'), true);
    if (is_array($hj)) {
        $hAge = time() - (int)strtotime((string)($hj['generated'] ?? '')); $hBad = (int)($hj['counts']['bad'] ?? 0);
        if ($hBad > 0) $dbItems[] = ['area' => 'Server', 'sev' => 2, 'what' => 'Server health: ' . $hBad . ' to fix', 'when' => date('D, M j, g:i A', (int)strtotime((string)$hj['generated'])),
            'why' => 'The hourly server check found ' . $hBad . ' thing' . ($hBad === 1 ? '' : 's') . ' in red (patching, configuration or an insecure page).', 'url' => $self . 'health.php', 'n' => $hBad];
        elseif ($hAge > 6 * 3600) $dbItems[] = ['area' => 'Server', 'sev' => 1, 'what' => 'Server health check has stopped', 'when' => date('D, M j, g:i A', (int)strtotime((string)$hj['generated'])),
            'why' => 'The last check was ' . (int)round($hAge / 3600) . ' hours ago; the hourly job on the server may have stopped.', 'url' => $self . 'health.php', 'n' => 1];
    }
}

// ---- 3d. feed health (dbo.vFeedLastSeen): the Data chat's own verdict (Health) and reason; this page adds no rules of its own ----
$dbAH = []; $dbHc = ['Failed' => 0, 'Overdue' => 0, 'Behind' => 0, 'Learning' => 0, 'OK' => 0]; $dbCalc = '';
try {
    foreach ($pdo->query("SELECT * FROM dbo.vFeedLastSeen")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $q = array_change_key_case($r, CASE_LOWER);
        if (!empty($q['calculatedat']) && (string)$q['calculatedat'] > $dbCalc) $dbCalc = (string)$q['calculatedat'];
        $e = trim((string)($q['expectid'] ?? '')); $i = $dbInfo[$e] ?? null; if ($e === '' || !$i || !$i['active']) continue;
        $h = trim((string)($q['health'] ?? '')); if (!isset($dbHc[$h])) $h = 'Learning'; $dbHc[$h]++; $a0 = $dbArea($i['cat']); $dbAH[$a0]['n'] = ($dbAH[$a0]['n'] ?? 0) + 1; if (in_array($h, ['Failed', 'Overdue', 'Behind'], true)) $dbAH[$a0]['b'] = ($dbAH[$a0]['b'] ?? 0) + 1;
        if (!in_array($h, ['Overdue', 'Behind', 'Failed'], true)) continue;
        if ($h === 'Failed' && (isset($dbReplFeed[$e]) || !$dbHist)) { if (isset($dbReplFeed[$e])) continue; }   // a failed file is already listed by name above
        $ddT = $toTime($q['latestdataday'] ?? ''); $ds = $ddT ? date('D, M j', $ddT) : '';
        $why = trim((string)($q['reason'] ?? '')); if ($why === '') $why = $h === 'Failed' ? 'The last import for this feed failed.' : 'See Feed status.';
        $dbItems[] = ['area' => $dbArea($i['cat']), 'sev' => $h === 'Behind' ? 1 : 2, 'what' => $i['name'], 'when' => $ds !== '' ? 'data through ' . $ds : 'last good file',
            'why' => $why, 'url' => $self . 'feeds.php?' . http_build_query(['h' => $h]), 'n' => 1];
    }
} catch (Throwable $e) { $errs[] = 'The feed health view could not be read for the dashboard (' . $dvBuild . '): ' . safe_err($e); }
$dbRefreshed = $dbCalc;


// ---- 4. correctness: open Data Health items (High only unless asked), not cleared by a note ----
$dbSevN = []; $dbHealth = 0; $dbHealthAll = 0; $dbHealthUrl = BASE_URL . '/it/data-health/?' . http_build_query(['sev' => $dbSev]);
try {
    if ($dbHist) throw new Exception('past day');   // Data Health items are open now, not a record of that day
    $wk = $pdo->query("SELECT TOP 5000 * FROM dbo.vDataHealthWorkList ORDER BY Severity, SortOrder, CheckID, ItemID")->fetchAll(PDO::FETCH_ASSOC);
    $nt = []; try { foreach ($pdo->query("SELECT CheckID, ItemType, ItemID, Message FROM dbo.DataHealthNote")->fetchAll(PDO::FETCH_ASSOC) as $r) $nt[$r['CheckID'] . '|' . $r['ItemType'] . '|' . $r['ItemID'] . '|' . $r['Message']] = true; } catch (Throwable $e) { /* notes not set up yet */ }
    $cov = BASE_URL . '/it/data-coverage/';   // retired page: links into it are dropped below
    $dhLink = function (array $r) use ($cov, $ymd, $today, $self) {
        $tab = trim((string)($r['DetailTab'] ?? '')); $t = trim((string)($r['ItemType'] ?? '')); $id = trim((string)($r['ItemID'] ?? '')); $d = $ymd($r['ItemDate'] ?? null);
        $win = $d !== '' ? ['r' => 'custom', 'from' => date('Y-m-d', strtotime($d . ' -6 days')), 'to' => min($today, date('Y-m-d', strtotime($d . ' +1 day')))] : [];
        $k = $t === 'Driver' ? 'driver' : ($t === 'Trailer' ? 'trailer' : '');
        if (preg_match('/^Task\s*#?\s*(\d+)\b/i', trim($t . ' ' . $id), $tm) || ($tab === 'Job Activity' && preg_match('/(\d+)/', $id, $tm)))
            return BASE_URL . '/it/deliveries/jobs.php?' . http_build_query(['task' => $tm[1]] + ($d !== '' ? ['from' => date('Y-m-d', strtotime($d . ' -6 days')), 'to' => min($today, date('Y-m-d', strtotime($d . ' +1 day')))] : []));
        switch ($tab) {
            case 'Day detail': if ($t === 'Trailer') return $cov . '?' . http_build_query(['tab' => 'trailers', 'id' => $id] + $win); return $cov . '?' . http_build_query(['tab' => 'day', 'k' => $k === 'driver' ? 'driver' : 'unit', 'id' => $id] + $win);
            case 'IDs': return $cov . '?' . http_build_query(['tab' => 'ids', 'q' => $id, 'res' => 'ALL']);
            case 'Fleet lists': return $cov . '?' . http_build_query(['tab' => 'fleet', 'q' => $id, 'res' => 'ALL']);
            case 'Pay periods': return $cov . '?' . http_build_query(['tab' => 'pay', 'res' => 'ALL']);
            case 'Reports': return $cov . '?' . http_build_query(['tab' => 'reports', 'feed' => $id]);
            case 'Trucks': if ($d !== '' && in_array(strtoupper(trim((string)($r['CheckID'] ?? ''))), ['TRUCK_MOVED_NO_DRIVER', 'TRUCK_LEG_NO_GPS'], true)) return $cov . '?' . http_build_query(['tab' => 'day', 'k' => 'unit', 'id' => $id] + $win);
                return $cov . '?' . http_build_query(['tab' => 'trucks', 'q' => $id]);
            case 'Feeds': $fk = preg_match('/^(Unit|Driver|Trailer):/i', $id, $m) ? strtolower($m[1]) : ''; $fk = $fk === 'unit' ? '' : $fk;
                return $cov . '?' . http_build_query(['tab' => 'feeds', 'k' => $fk] + $win + (stripos($id, 'TMW legs') !== false && $d !== '' ? ['gap' => $d] : []));
        }
        return '';
    };
    foreach ($wk as $r) {
        $cid = strtoupper(trim((string)($r['CheckID'] ?? ''))); $tab = trim((string)($r['DetailTab'] ?? ''));
        if (in_array($cid, ['DELIVERY_MISSING', 'TASK_WARNING'], true) || in_array($tab, ['Deliveries', 'Import Schedule'], true)) continue;   // shown above from the calendar and the warnings
        if (isset($nt[($r['CheckID'] ?? '') . '|' . ($r['ItemType'] ?? '') . '|' . ($r['ItemID'] ?? '') . '|' . ($r['Message'] ?? '')])) continue;   // cleared by a note
        $dbHealthAll++;
        $sv = (int)($r['Severity'] ?? 3); $dbSevN[$sv] = ($dbSevN[$sv] ?? 0) + 1; if ($sv > $dbSev) continue;
        $dbHealth++; $d = $ymd($r['ItemDate'] ?? null);
        $dbItems[] = ['area' => 'Correctness', 'sev' => $sv === 1 ? 2 : 1, 'what' => trim((string)($r['CheckName'] ?? $r['CheckID'])) . ($r['ItemID'] ?? '' ? ': ' . trim((string)$r['ItemID']) : ''), 'when' => $d !== '' ? $dbDay($d) : '',
            'why' => trim((string)($r['Message'] ?? '')), 'url' => (strpos($u = $dhLink($r), $cov) === 0 || $u === '') ? $dbHealthUrl : $u, 'n' => 1];
    }
} catch (Throwable $e) { if (!$dbHist) $errs[] = 'The Data Health work list could not be read for the dashboard (' . $dvBuild . '): ' . safe_err($e); }


// ---- files and reports received: per day (last 14 days) and the latest few ----
$dbPerDay = []; $dbRecent = [];
if ($dbFileIds) {
    try {
        $ph = []; $pr = [':a' => $dbFrom]; foreach ($dbFileIds as $n => $e) { $ph[] = ':e' . $n; $pr[':e' . $n] = $e; }
        $in = implode(',', $ph);
        $st = $pdo->prepare("SELECT CONVERT(varchar(10), ReceivedAt, 23) AS D, Result, COUNT(*) AS N FROM dbo.FeedDeliveryItem WHERE ReceivedAt >= :a" . ($dbHist ? " AND ReceivedAt < :b" : '') . " AND Result <> 'NotExpected' AND ExpectID IN ($in) GROUP BY CONVERT(varchar(10), ReceivedAt, 23), Result");
        $st->execute($pr + $dbB); foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $dbPerDay[$r['D']][$sk($r['Result'])] = (int)$r['N'];
        $st = $pdo->prepare("SELECT TOP 12 ExpectID, ItemName, ItemRows, Result, CONVERT(varchar(16), ReceivedAt, 120) AS A, Detail FROM dbo.FeedDeliveryItem WHERE ReceivedAt IS NOT NULL AND ReceivedAt >= :a" . ($dbHist ? " AND ReceivedAt < :b" : '') . " AND ExpectID IN ($in) ORDER BY ReceivedAt DESC");
        $st->execute($pr + $dbB); $dbRecent = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { /* the chart and list are optional */ }
}
$dbToday = 0; $dbTodayOk = 0; foreach ($dbPerDay[$today] ?? [] as $k => $n) { $dbToday += $n; if ($k === 'ok') $dbTodayOk += $n; }

// ---- numbers ----
$dbAreas = ['Imports' => 'Imports', 'Reports' => 'Reports', 'Telematics' => 'Telematics', 'Backups' => 'Backups', 'Correctness' => 'Correctness'];
$dbCnt = array_fill_keys(array_keys($dbAreas), 0); $dbRed = 0;
foreach ($dbItems as $it) { $dbCnt[$it['area']]++; if ($it['sev'] >= 2) $dbRed++; }
$dbAreaRank = ['Imports' => 0, 'Reports' => 1, 'Telematics' => 2, 'Backups' => 3, 'Correctness' => 4];
usort($dbItems, function ($a, $b) use ($dbAreaRank) { return [$b['sev'], $dbAreaRank[$a['area']] ?? 9, $a['what']] <=> [$a['sev'], $dbAreaRank[$b['area']] ?? 9, $b['what']]; });
$dbN = count($dbItems);
$dbStale = false;   // age is worked out in SQL so the web server's clock and time zone cannot make it wrong
try { $ag = $pdo->query("SELECT DATEDIFF(MINUTE, MAX(CalculatedAt), GETDATE()) AS A FROM dbo.vFeedLastSeen")->fetch(PDO::FETCH_ASSOC); if ($ag && isset($ag['A']) && (int)$ag['A'] > 180) $dbStale = true; } catch (Throwable $e) { /* optional */ }
// ---- menu overview: one tile per Data Check page with its headline figure (all read only, facts from the Data chat views) ----
$mo = [];
$pF = $pFrom ?? $today; $pA = $pF . ' 00:00:00'; $pB = date('Y-m-d', strtotime($today . ' +1 day')) . ' 00:00:00'; $moMulti = $pF !== $today;
$moPer = $moMulti ? 'in period' : ($dbHist ? 'that day' : 'today');
$moRuns = ['n' => 0, 'bad' => 0, 'c' => 0, 'p' => 0, 'f' => 0, 'rr' => 0, 'ri' => 0, 'rj' => 0, 'rd' => 0]; $moRows = 0; $moWarn = 0; $moJobs = ['n' => 0, 'bad' => 0, 'warn' => 0, 'run' => 0, 'stop' => 0, 'tasks' => 0]; $moJobsOk = false; $moRunsOk = false; $moF = ['n' => 0, 'ok' => 0, 'bad' => 0]; $moFA = [];
try { $st = $pdo->prepare("SELECT COUNT(*) AS N, SUM(CASE WHEN Status = 'Failed' OR Stalled = 1 THEN 1 ELSE 0 END) AS B, SUM(CASE WHEN Status = 'Complete' THEN 1 ELSE 0 END) AS C, SUM(CASE WHEN Status = 'Partial' THEN 1 ELSE 0 END) AS P, COUNT(DISTINCT ExpectID) AS F, SUM(CAST(ISNULL(RowsReceived, 0) AS bigint)) AS RR, SUM(CAST(ISNULL(RowsInserted, 0) AS bigint)) AS RI, SUM(CAST(ISNULL(RowsRejected, 0) AS bigint)) AS RJ, SUM(CAST(ISNULL(RowsDuplicate, 0) AS bigint)) AS RD FROM dbo.vFeedRun WHERE StartedAt >= :a AND StartedAt < :b"); $st->execute([':a' => $pA, ':b' => $pB]); $q = $st->fetch(PDO::FETCH_ASSOC); $moRuns = ['n' => (int)$q['N'], 'bad' => (int)$q['B'], 'c' => (int)$q['C'], 'p' => (int)$q['P'], 'f' => (int)$q['F'], 'rr' => (int)$q['RR'], 'ri' => (int)$q['RI'], 'rj' => (int)$q['RJ'], 'rd' => (int)$q['RD']]; $moRunsOk = true; } catch (Throwable $e) { }
$moRowRuns = 0; $moErr = 0; $moExF = 0;
try { $st = $pdo->prepare("SELECT COUNT(*) AS N, COUNT(DISTINCT RunID) AS R FROM dbo.vFeedRowException WHERE DetectedAt >= :a AND DetectedAt < :b AND ISNULL(ResolutionStatus, 'Open') = 'Open'"); $st->execute([':a' => $pA, ':b' => $pB]); $q = $st->fetch(PDO::FETCH_ASSOC); $moRows = (int)$q['N']; $moRowRuns = (int)$q['R']; } catch (Throwable $e) { }
try { $wq = "SELECT UPPER(LTRIM(RTRIM(l.LogLevel))) AS L, COUNT(*) AS N FROM dbo.TaskExecutionLog l WHERE (UPPER(LTRIM(RTRIM(l.LogLevel))) IN ('WARN', 'WARNING', 'ERROR', 'FATAL', 'CRITICAL')) AND l.LogDateTime >= :a AND l.LogDateTime < :b AND l.TaskNumber IS NOT NULL";
    $wg = " GROUP BY UPPER(LTRIM(RTRIM(l.LogLevel)))";
    try { $st = $pdo->prepare($wq . " AND NOT EXISTS (SELECT 1 FROM dbo.DataHealthWarningIgnore g WHERE g.Active = 1 AND (g.TaskNumber IS NULL OR CAST(g.TaskNumber AS varchar(10)) = CAST(l.TaskNumber AS varchar(10))) AND l.LogMessage LIKE g.Pattern AND UPPER(LTRIM(RTRIM(l.LogLevel))) IN ('WARN', 'WARNING'))" . $wg); $st->execute([':a' => $pA, ':b' => $pB]); }
    catch (Throwable $e) { $st = $pdo->prepare($wq . $wg); $st->execute([':a' => $pA, ':b' => $pB]); }
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { if (in_array($r['L'], ['WARN', 'WARNING'], true)) $moWarn += (int)$r['N']; else $moErr += (int)$r['N']; } } catch (Throwable $e) { }
try { $st = $pdo->prepare("SELECT ExpectID, COUNT(*) AS N FROM dbo.FeedDeliveryItem WHERE Result IN ('Empty', 'Failed') AND ReceivedAt IS NOT NULL AND ReceivedAt >= :a AND ReceivedAt < :b GROUP BY ExpectID"); $st->execute([':a' => $pA, ':b' => $pB]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $i0 = $dbInfo[(string)$r['ExpectID']] ?? null; if (!$i0 || $i0['active']) $moExF += (int)$r['N']; } } catch (Throwable $e) { }
$moExM = $dbHc['Overdue'] + $dbHc['Behind']; $moExAll = $moExF + $moWarn + $moErr + $moExM + $moRows; $moExRed = $moExF + $moErr + $moExM + $moRows;
try { $st = $pdo->prepare("SELECT COUNT(*) AS N, SUM(CASE WHEN Status = 'Failed' THEN 1 ELSE 0 END) AS B, SUM(CASE WHEN Status = 'Warning' THEN 1 ELSE 0 END) AS W, SUM(CASE WHEN Status = 'Running' THEN 1 ELSE 0 END) AS R, SUM(CASE WHEN Status = 'Stopped' THEN 1 ELSE 0 END) AS S, COUNT(DISTINCT TaskNumber) AS T FROM dbo.vTaskRun WHERE StartedAt >= :a AND StartedAt < :b"); $st->execute([':a' => $pA, ':b' => $pB]); $q = $st->fetch(PDO::FETCH_ASSOC); $moJobs = ['n' => (int)$q['N'], 'bad' => (int)$q['B'], 'warn' => (int)$q['W'], 'run' => (int)$q['R'], 'stop' => (int)$q['S'], 'tasks' => (int)$q['T']]; $moJobsOk = true; } catch (Throwable $e) { }
if ($dbFileIds) { try { $ph = []; $pr = [':a' => $pA, ':b' => $pB]; foreach ($dbFileIds as $n => $e) { $ph[] = ':e' . $n; $pr[':e' . $n] = $e; }
    $st = $pdo->prepare("SELECT ExpectID, Result, COUNT(*) AS N FROM dbo.FeedDeliveryItem WHERE ReceivedAt >= :a AND ReceivedAt < :b AND Result <> 'NotExpected' AND ExpectID IN (" . implode(',', $ph) . ") GROUP BY ExpectID, Result"); $st->execute($pr);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $fa = $dbArea($dbInfo[(string)$r['ExpectID']]['cat'] ?? ''); $moFA[$fa]['n'] = ($moFA[$fa]['n'] ?? 0) + (int)$r['N']; if (in_array($r['Result'], ['Empty', 'Failed'], true)) $moFA[$fa]['b'] = ($moFA[$fa]['b'] ?? 0) + (int)$r['N']; $moF['n'] += (int)$r['N']; if ($r['Result'] === 'OK') $moF['ok'] += (int)$r['N']; elseif (in_array($r['Result'], ['Empty', 'Failed'], true)) $moF['bad'] += (int)$r['N']; } } catch (Throwable $e) { } }
$moAttn = $dbHc['Failed'] + $dbHc['Overdue'] + $dbHc['Behind']; $moFeeds = array_sum($dbHc);
$moRepl = count($dbRepl); $moSrv = null; $moSrvAge = 0;
if (is_readable('/var/lib/intranet-health/status.json')) { $hj = json_decode((string)@file_get_contents('/var/lib/intranet-health/status.json'), true); if (is_array($hj)) { $moSrv = (int)($hj['counts']['bad'] ?? 0); $moSrvAge = time() - (int)strtotime((string)($hj['generated'] ?? '')); } }
$moAct = 0; foreach ($dbInfo as $i) if ($i['active']) $moAct++;
$moRep = $dbFeedN['Reports'] ?? 0; $moRepBad = 0; foreach ($dbDays as $e => $byD) if ($dbArea($dbInfo[$e]['cat']) === 'Reports') foreach ($byD as $dd => $cc) if ($cc === 'bad' && $dd >= $pF && $dd <= $today) { $moRepBad++; break; }
$moAge = $moSrv === null ? '' : ($moSrvAge >= 3600 ? (int)round($moSrvAge / 3600) . ' hours ago' : max(1, (int)round($moSrvAge / 60)) . ' minutes ago');
$dbStrip['All'] = []; foreach (['Imports', 'Reports', 'Telematics', 'Backups'] as $a) foreach ($dbStrip[$a] ?? [] as $d => $c) if (!isset($dbStrip['All'][$d]) || $rank[$c] > $rank[$dbStrip['All'][$d]]) $dbStrip['All'][$d] = $c;
$stN = max(7, min(14, (int)round((strtotime($today) - strtotime($pF ?? $today)) / 86400) + 1)); $dbStrip['Jobs'] = [];
try { $st = $pdo->prepare("SELECT CONVERT(varchar(10), StartedAt, 23) AS D, COUNT(*) AS N, SUM(CASE WHEN Status = 'Failed' THEN 1 ELSE 0 END) AS B, SUM(CASE WHEN Status IN ('Warning', 'Stopped') THEN 1 ELSE 0 END) AS W FROM dbo.vTaskRun WHERE StartedAt >= :a AND StartedAt < :b GROUP BY CONVERT(varchar(10), StartedAt, 23)");
    $st->execute([':a' => date('Y-m-d', strtotime($today . ' -' . ($stN - 1) . ' days')), ':b' => date('Y-m-d', strtotime($today . ' +1 day'))]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $dbStrip['Jobs'][$r['D']] = (int)$r['B'] ? 'bad' : ((int)$r['W'] ? 'warn' : ((int)$r['N'] ? 'ok' : 'none')); } catch (Throwable $e) { }
$moGot = 0; foreach ($feeds as $f0) { $f0 = array_change_key_case($f0, CASE_LOWER); if ((int)($f0['active'] ?? 1) !== 1) continue; $f0 = array_change_key_case($f0, CASE_LOWER); $t0 = $toTime($f0['lastitemat'] ?? ''); if ($t0 && date('Y-m-d', $t0) >= $pF && date('Y-m-d', $t0) <= $today) $moGot++; }
$moAreaRows = []; foreach (['Imports', 'Reports', 'Telematics', 'Backups'] as $a) { $n = $dbAH[$a]['n'] ?? 0; $bd = $dbAH[$a]['b'] ?? 0; if ($n) $moAreaRows[] = [$a . ' · ' . $n . ' feeds', $bd ? $bd . ' need' . ($bd === 1 ? 's' : '') . ' attention' : '✓ All good', $bd ? 'bad' : 'ok']; }
$moFilesRows = [['Files ' . $moPer, $moF['n']], ['Loaded clean', $moF['ok'], 'ok'], ['Empty or failed', $moF['bad'], 'bad']];
foreach (['Imports', 'Reports', 'Telematics', 'Backups'] as $a) if (!empty($moFA[$a]['n'])) $moFilesRows[] = [$a, $moFA[$a]['n'] . (!empty($moFA[$a]['b']) ? ' (' . $moFA[$a]['b'] . ' bad)' : ''), !empty($moFA[$a]['b']) ? 'bad' : null];
$moDays = ['ok' => 0, 'warn' => 0, 'bad' => 0]; for ($n = 0; $n <= $dbBack; $n++) { $c0 = $dbStrip['Imports'][date('Y-m-d', strtotime($today . ' -' . $n . ' days'))] ?? ''; if ($c0 !== '') $moDays[$c0]++; }
$moRDays = ['ok' => 0, 'warn' => 0]; for ($n = 0; $n <= $dbBack; $n++) { $c0 = $dbStrip['Reports'][date('Y-m-d', strtotime($today . ' -' . $n . ' days'))] ?? ''; if (isset($moRDays[$c0])) $moRDays[$c0]++; }
$moSrvOk = $moSrv === null ? null : (int)($hj['counts']['ok'] ?? 0); $moSrvWarn = $moSrv === null ? null : (int)($hj['counts']['warn'] ?? 0);
$mo[] = ['feeds.php', 'Feed status', $moAttn ? 'bad' : 'ok', $moAttn ? $moAttn . ' need' . ($moAttn === 1 ? 's' : '') . ' attention' : '✓ All good', array_merge([['Got a file in period', $moGot . ' of ' . $moFeeds], ['Health', [['Failed', $dbHc['Failed'], 'bad'], ['Overdue', $dbHc['Overdue'], 'bad'], ['Behind', $dbHc['Behind'], 'warn'], ['Learning', $dbHc['Learning'], 'na'], ['OK', $dbHc['OK'], 'ok']]]], $moAreaRows), 'All'];
$mo[] = ['runs.php', 'Import runs', $moRuns['bad'] ? 'bad' : 'ok', !$moRunsOk ? 'Open' : ($moRuns['bad'] ? $moRuns['bad'] . ' failed or stalled' : '✓ All good'), $moRunsOk ? [['Runs ' . $moPer, $moRuns['n'] . ' from ' . $moRuns['f'] . ' feeds'], ['Rows received', number_format($moRuns['rr'])], ['Rows inserted', number_format($moRuns['ri']), 'ok'], ['Rows rejected', number_format($moRuns['rj']), 'bad'], ['Complete', $moRuns['c'], 'ok'], ['Partial', $moRuns['p'], 'warn'], ['Failed or stalled', $moRuns['bad'], 'bad']] : [], 'Imports'];
$mo[] = ['files.php', 'Files received', $moF['bad'] ? 'bad' : 'ok', $moF['bad'] ? $moF['bad'] . ' empty or failed' : '✓ All good', $moFilesRows, 'All'];
$mo[] = ['exceptions.php', 'Exceptions', $moExRed ? 'bad' : ($moExAll ? 'warn' : 'ok'), $moExAll ? $moExAll . ' exception' . ($moExAll === 1 ? '' : 's') : '✓ All good', [['Empty or failed files', $moExF, 'bad'], ['Warnings ' . $moPer, $moWarn, 'warn'], ['Errors ' . $moPer, $moErr, 'bad'], ['Rejected rows (open)', $moRows, 'warn'], ['Overdue or behind', $moExM, 'bad']], 'All'];
$vgv = function (array $r, array $names, $def = '') { $lc = []; foreach ($r as $k => $v) $lc[strtolower($k)] = $v; foreach ($names as $n) if (array_key_exists(strtolower($n), $lc) && $lc[strtolower($n)] !== null) return $lc[strtolower($n)]; return $def; };
$vkept = function ($key, callable $load) { $f = rtrim(sys_get_temp_dir(), '/\\') . '/intranet_dc_' . $key . '.json'; if (is_file($f) && time() - (int)filemtime($f) < 90) { $d = json_decode((string)@file_get_contents($f), true); if (is_array($d)) return $d; } $d = $load(); @file_put_contents($f, json_encode($d, JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX); return $d; };
$vChecks = []; $vSrc = []; $vOk = false;
try { $vChecks = $vkept('checks', function () use ($pdo) { try { return $pdo->query("SELECT * FROM dbo.vDataHealthCheckStatus ORDER BY SortOrder, CheckID")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { return $pdo->query("SELECT * FROM dbo.vDataHealthCheckStatus")->fetchAll(PDO::FETCH_ASSOC); } });
    $vSrc = $vkept('sources', function () use ($pdo) { return $pdo->query("SELECT * FROM dbo.vFeedDataSource")->fetchAll(PDO::FETCH_ASSOC); }); $vOk = true; } catch (Throwable $e) { }
require_once __DIR__ . '/nav.php'; $vChecks = dc_drop_cleared($pdo, $vChecks);   // cleared items don't count
$vDays = dc_source_days($pdo);
$vBad = 0; $vOpen = 0; $vStale = 0; $vRealToday = date('Y-m-d');
foreach ($vChecks as $c) { $st0 = strtolower(trim((string)$vgv($c, ['Status', 'CheckStatus', 'State']))); $op = (int)$vgv($c, ['OpenItems', 'Open', 'ItemCount', 'Items'], 0);
    if ($op > 0 || in_array($st0, ['fired', 'broken', 'error', 'failed'], true)) { $vBad++; $vOpen += $op; } }
foreach ($vSrc as $r) { $l0 = $toTime($vgv($r, ['LastDate'])); if ($l0 && !dc_event_source((string)$vgv($r, ['Feed'])) && (int)floor((strtotime($vRealToday) - strtotime(date('Y-m-d', $l0))) / 86400) > ($vDays[strtolower(trim((string)$vgv($r, ['Feed'])))] ?? DC_SOURCE_DAYS)) $vStale++; }
$mo[] = ['validation.php', 'Validation & reconciliation', !$vOk ? 'na' : ($vBad ? 'bad' : ($vStale ? 'warn' : 'ok')), !$vOk ? 'Open' : ($vBad ? $vBad . ' need' . ($vBad === 1 ? 's' : '') . ' attention' : ($vStale ? $vStale . ' behind' : '✓ All good')), $vOk ? [['Checks', count($vChecks)], ['Checks with open items', $vBad, 'bad'], ['Open items', $vOpen, 'bad'], ['Data sources', count($vSrc)], ['Sources behind', $vStale, 'warn']] : [], null];
$rpD = ['c' => 0, 'e' => 0, 'f' => 0];
try { $st = $pdo->prepare("SELECT * FROM dbo.vFeedDay WHERE [Day] >= :a AND [Day] <= :b"); $st->execute([':a' => $pF, ':b' => $today]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $q = array_change_key_case($r, CASE_LOWER); $e0 = trim((string)($q['expectid'] ?? '')); $i0 = $dbInfo[$e0] ?? null; if (!$i0 || !$i0['active']) continue; $d0 = substr((string)($q['day'] ?? ''), 0, 10);
        $k0 = (int)($q['complete'] ?? 0) === 1 ? 'c' : ((int)($q['hasfailed'] ?? 0) === 1 ? 'f' : ((int)($q['hasearlydata'] ?? 0) === 1 && $d0 < date('Y-m-d') ? 'e' : '')); if ($k0 !== '') $rpD[$k0]++; } } catch (Throwable $e) { }
$mo[] = ['reporting.php', 'Reporting', $rpD['f'] ? 'bad' : ($rpD['e'] ? 'warn' : 'ok'), $rpD['f'] ? $rpD['f'] . ' failed feed-day' . ($rpD['f'] === 1 ? '' : 's') : ($rpD['e'] ? $rpD['e'] . ' early-data feed-day' . ($rpD['e'] === 1 ? '' : 's') : '✓ All good'), [['Feed-days failed', $rpD['f'], 'bad'], ['Feed-days with only early data', $rpD['e'], 'warn'], ['Feed-days covered', $rpD['c'], 'ok']], 'All'];
$shRows = [];
if ($moSrv !== null && is_array($hj)) {
    $shG = []; foreach (($hj['checks'] ?? []) as $c0) $shG[(string)($c0['group'] ?? '')][] = $c0;
    $shRows[] = ['Pages scanned', (int)($hj['pages_scanned'] ?? 0)];
    foreach ($shG as $g0 => $rs0) { $b0 = 0; $w0 = 0; foreach ($rs0 as $c0) { if (($c0['status'] ?? '') === 'bad') $b0++; elseif (($c0['status'] ?? '') === 'warn') $w0++; }
        $shRows[] = [preg_replace('/,.*$/', '', $g0) . ' · ' . count($rs0) . ' checks', $b0 ? $b0 . ' to fix' : ($w0 ? $w0 . ' to check' : '✓ All good'), $b0 ? 'bad' : ($w0 ? 'warn' : 'ok')]; }
    $cb0 = 0; $cw0 = 0; $cn0 = 0; foreach (($hj['findings'] ?? []) as $f0) { $cn0++; if (($f0['status'] ?? '') === 'bad') $cb0++; elseif (($f0['status'] ?? '') === 'warn') $cw0++; }
    $shRows[] = ['Code scan · ' . $cn0 . ' rules', $cb0 ? $cb0 . ' to fix' : ($cw0 ? $cw0 . ' to check' : '✓ All good'), $cb0 ? 'bad' : ($cw0 ? 'warn' : 'ok')];
    $shRows[] = ['Checks passing', (int)$moSrvOk . ' of ' . ((int)$moSrvOk + (int)$moSrvWarn + $moSrv)];
    $shRows[] = ['Checked', date('D, M j, g:i A', (int)strtotime((string)($hj['generated'] ?? '')))];
}
$mo[] = ['health.php', 'Server health', $moSrv === null ? 'na' : ($moSrv > 0 ? 'bad' : ($moSrvAge > 6 * 3600 ? 'warn' : ($moSrvWarn ? 'warn' : 'ok'))), $moSrv === null ? 'Open' : ($moSrv > 0 ? $moSrv . ' to fix' : ($moSrvAge > 6 * 3600 ? 'Check stopped' : ($moSrvWarn ? $moSrvWarn . ' to check' : '✓ All good'))), $shRows, null];
$jT = ['all' => 0, 'Failed' => 0, 'Overdue' => 0, 'Due' => 0, 'Never Run' => 0, 'Disabled' => 0]; $jWarn = 0; $jOk = false;
try { if (!defined('JOBS_DATA_LIB')) define('JOBS_DATA_LIB', true); require_once __DIR__ . '/jobs-data.php'; require_once __DIR__ . '/jobs-lib.php';
    foreach (ts_summary($pdo) as $j0) { $jT['all']++; if (isset($jT[$j0['Status']])) $jT[$j0['Status']]++; }
    $jOk = true; } catch (Throwable $e) { }
$jFR = 0;   // tasks with at least one failed run in the selected dates, and warnings in them: the same two tiles as the Job activity page
try { $st = $pdo->prepare("SELECT COUNT(*) FROM (SELECT TaskNumber FROM dbo.vTaskRun WHERE StartedAt >= :a AND StartedAt < :b AND Status = 'Failed' GROUP BY TaskNumber) x"); $st->execute([':a' => $pA, ':b' => $pB]); $jFR = (int)$st->fetchColumn(); } catch (Throwable $e) { }
$jWarn = $moWarn;
$mo[] = ['jobs.php', 'Job activity', !$jOk ? 'na' : (($jT['Failed'] || $jT['Overdue'] || $jFR) ? 'bad' : (($jT['Due'] || $jWarn) ? 'warn' : 'ok')), !$jOk ? 'Open' : (($jT['Failed'] + $jT['Overdue']) ? ($jT['Failed'] + $jT['Overdue']) . ' to fix' : ($jFR ? $jFR . ' with a failed run' : (($jT['Due'] + $jWarn) ? ($jT['Due'] + $jWarn) . ' to check' : '✓ All good'))), $jOk ? [['Tasks', $jT['all']], ['Failed', $jT['Failed'], 'bad'], ['Overdue', $jT['Overdue'], 'bad'], ['Due', $jT['Due'], 'warn'], ['Never run · Disabled', $jT['Never Run'] . ' · ' . $jT['Disabled']], ['Tasks with a failed run', $jFR, 'bad'], ['Warnings in period', $jWarn, 'warn']] : [], 'Jobs'];
$moOrder = ['feeds.php', 'files.php', 'runs.php', 'exceptions.php', 'validation.php', 'reporting.php', 'jobs.php', 'health.php'];
usort($mo, function ($a, $b) use ($moOrder) { return array_search($a[0], $moOrder) <=> array_search($b[0], $moOrder); });
// overall health: the average share of things that are working, so one failed file among hundreds does not sink the score
$hsP = [];   // label => [good, total]
$hsP['Feeds working'] = [$moFeeds - $dbHc['Failed'] - $dbHc['Overdue'] - $dbHc['Behind'], $moFeeds];
$hsP['Files loaded clean'] = [$moF['ok'], $moF['n']];
$hsP['Import runs complete'] = [$moRuns['n'] - $moRuns['bad'], $moRuns['n']];
$hsP['Checks and sources fine'] = [(count($vChecks) - $vBad) + (count($vSrc) - $vStale), count($vChecks) + count($vSrc)];
$hsP['Feed days without a failure'] = [$rpD['c'] + $rpD['e'], $rpD['c'] + $rpD['e'] + $rpD['f']];
$hsP['Tasks without a failure'] = [$jT['all'] - $jT['Failed'] - $jT['Overdue'] - $jFR, $jT['all']];
if ($moSrv !== null) $hsP['Server items green'] = [(int)$moSrvOk, (int)$moSrvOk + (int)$moSrvWarn + $moSrv];
$hsFr = []; foreach ($hsP as $l0 => [$g0, $t0]) if ($t0 > 0) $hsFr[$l0] = max(0, min(1, $g0 / $t0));
$hsScore = $hsFr ? (int)round(array_sum($hsFr) / count($hsFr) * 100) : 0; $hsTone = !$hsFr ? 'na' : ($hsScore >= 90 ? 'ok' : ($hsScore >= 60 ? 'warn' : 'bad'));
$hsRows = [['Score', $hsScore . ' / 100']]; foreach (['Feeds working', 'Files loaded clean', 'Import runs complete', 'Checks and sources fine', 'Tasks without a failure'] as $l0) if (isset($hsFr[$l0])) { $pc0 = (int)floor($hsFr[$l0] * 100); $hsRows[] = [$l0, $pc0 . '%', $pc0 >= 90 ? 'ok' : ($pc0 >= 60 ? 'warn' : 'bad')]; }
array_unshift($mo, ['', 'Overall health', $hsTone, !$hsFr ? 'No data' : ($hsTone === 'ok' ? '✓ Healthy' : ($hsTone === 'warn' ? 'Fair' : 'Poor')), $hsRows, 'All']);
$dbKeep = array_intersect_key($_GET, array_flip(['range', 'from', 'to', 'cat', 'q', 'show', 'inact', 'feed', 'd']));
$dbHealthUrl = BASE_URL . '/it/data-health/?' . http_build_query(['sev' => $dbSev]);
?>
<style>
.dbx-body { padding: 8px 12px 14px; display: flex; flex-direction: column; gap: 8px; }
.dbx-card { background: #fff; border: 1px solid var(--line); border-radius: 8px; padding: 10px 12px; min-width: 0; } .dbx-card h3 { margin: 0 0 6px; font-size: 12px; font-weight: 700; color: var(--ink-soft); text-transform: uppercase; letter-spacing: .04em; }
.dbx-grid { display: grid; gap: 8px; grid-template-columns: minmax(0, 1fr); } @media (min-width: 1100px) { .dbx-grid { grid-template-columns: minmax(0, 1.6fr) minmax(300px, 1fr); align-items: stretch; } }
.dbx-right { display: grid; gap: 8px; align-content: start; }
.dbx-xb { float: right; margin-left: 8px; font: inherit; font-size: 11px; font-weight: 600; text-transform: none; letter-spacing: 0; padding: 1px 8px; border: 1px solid var(--line); border-radius: 6px; background: var(--panel, #fff); color: var(--accent); cursor: pointer; } .dbx-xb:hover { background: var(--accent-soft, #E5EDF3); }

/* one screen: the Overview fills the window under the page header and every block scrolls inside itself (set by the script at the end) */
#db.dbx-fit { height: var(--dbh, auto); overflow: hidden; }
#db.dbx-fit > * { flex: none; } #db.dbx-fit > .dbx-grid { flex: 1 1 0; min-height: 0; }
#db.dbx-fit .dbx-left { min-height: 0; display: flex; flex-direction: column; } #db.dbx-fit .dbx-left > .dbx-card { flex: 1 1 0; min-height: 0; }
#db.dbx-fit .dbx-grid > .dbx-card, #db.dbx-fit .dbx-right { min-height: 0; } #db.dbx-fit .dbx-card { overflow: auto; }
#db.dbx-fit .dbx-right { grid-template-rows: auto minmax(0, 1fr); align-content: stretch; } #db.dbx-fit .dbx-right > .dbx-card:only-child { grid-row: 1 / -1; }
#db.dbx-fit .dbx-list { max-height: none; overflow: visible; } #db.dbx-fit .dbx-list th, #db.dbx-fit .dbx-tbl th { top: 0; }
#db.dbx-fit .dbx-bars { height: clamp(70px, 20vh, 220px); } #db.dbx-fit.dbx-focus .dbx-bars { height: 60vh; }
#db.dbx-fit .dbx-xl { grid-row: auto; } #db.dbx-focus .dbx-grid:not(:has(.dbx-xl)) { display: none; } #db.dbx-focus .dbx-right:has(.dbx-xl) > .dbx-xl { height: 100%; }
.dbx-xl .dbx-list { max-height: none; } .dbx-xl .dbx-bars { height: 280px; } .dbx-grid:has(.dbx-xl) { grid-template-columns: minmax(0, 1fr) !important; } #db.dbx-focus .dbx-card:not(.dbx-xl) { display: none; } #db.dbx-focus .dbx-right:not(:has(.dbx-xl)) { display: none; } #db.dbx-focus .dbx-right { display: block; } #db.dbx-focus .dbx-xl .dbx-tbl, #db.dbx-focus .dbx-xl .dbx-list { max-height: none; }
.dbx-list { max-height: 34vh; overflow: auto; margin: 0 -4px; } .dbx-list table, .dbx-tbl { width: 100%; border-collapse: collapse; font-size: 12.5px; }
.dbx-list th, .dbx-tbl th { position: sticky; top: 0; background: #fff; z-index: 2; text-align: left; padding: 6px 8px; border-bottom: 1px solid var(--line); color: var(--ink-soft); font-weight: 600; white-space: nowrap; }
.dbx-list td, .dbx-tbl td { padding: 5px 8px; border-bottom: 1px solid #eef1f5; vertical-align: top; } .dbx-list tbody tr:hover td, .dbx-tbl tbody tr:hover td { background: #f3f7fb; }
.dbx-list td:nth-child(2), .dbx-list td:nth-child(3) { white-space: nowrap; } .dbx-tbl td.n, .dbx-tbl th.n { text-align: right; font-variant-numeric: tabular-nums; }
.dbx-pill { font-size: 11px; font-weight: 700; padding: 1px 8px; border-radius: 9px; white-space: nowrap; display: inline-block; } .dbx-pill.bad { background: #f6cfc9; color: #8f2a20; } .dbx-pill.warn { background: #fbeabd; color: #7a5300; } .dbx-pill.ok { background: #cfe9d8; color: #1f5f3a; }
.dbx-when { float: right; font-weight: 400; text-transform: none; letter-spacing: 0; font-size: 11px; }
.dbx-ok { color: #1f7a4a; font-weight: 600; font-size: 14px; padding: 6px 0 4px; }
.dbx-bars { display: flex; align-items: flex-end; gap: 4px; height: 120px; border-bottom: 1px solid var(--line); } .dbx-bar { flex: 1; height: 100%; display: flex; flex-direction: column; justify-content: flex-end; gap: 1px; } .dbx-bar i { display: block; border-radius: 2px; background: #5cbd85; } .dbx-bar i.warn { background: #f0c040; } .dbx-bar i.bad { background: #e0604f; }
.dbx-bl { display: flex; gap: 4px; font-size: 10px; color: var(--ink-soft); margin-top: 3px; } .dbx-bl span { flex: 1; text-align: center; }
.dbx-row { display: grid; grid-template-columns: 84px minmax(0, 1fr) 54px; gap: 8px; align-items: center; margin: 5px 0; font-size: 12.5px; }
.dbx-strip { display: grid; grid-template-columns: repeat(15, minmax(0, 1fr)); gap: 2px; } .dbx-strip i { display: block; width: auto; min-width: 0; height: 14px; margin: 0; padding: 0; border: 0; border-radius: 2px; background: #e3e7ee; font-style: normal; } .dbx-strip i.ok { background: #5cbd85; } .dbx-strip i.warn { background: #f0c040; } .dbx-strip i.bad { background: #e0604f; }
.dbx-leg { display: flex; gap: 12px; white-space: nowrap; font-size: 12px; margin-top: 6px; } .dbx-leg i { display: inline-block; width: 12px; height: 12px; border-radius: 2px; margin-right: 5px; vertical-align: -1px; }
.dbx-soon div { font-size: 12.5px; margin: 3px 0; }
.dbx-note { font-size: 12px; color: var(--ink-soft); margin: 2px 0 0; }
.dbx-chips { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 6px; } .dbx-chip { font-size: 12px; padding: 2px 9px; border-radius: 9px; text-decoration: none; white-space: nowrap; border: 1px solid transparent; } .dbx-chip.bad { background: #f6cfc9; color: #8f2a20; } .dbx-chip.warn { background: #fbeabd; color: #7a5300; } .dbx-chip.wait { background: #e3ebf7; color: #1f3f6d; } .dbx-chip:hover { border-color: currentColor; } .dbx-chips { align-items: center; } .dbx-chip { display: inline-block; box-sizing: border-box; padding: 2px 9px; font-size: 11px; font-weight: 700; line-height: 1.4; } .dbx-chip.ok { background: #cfe9d8; color: #1f5f3a; } .dbx-chip.wait { background: #e4e6ea; color: #4a5260; }
.dbx-head { background: var(--panel, #fff); border: 1px solid var(--line, #e1e6ef); border-radius: 10px; padding: 0 16px; box-sizing: border-box; height: 52px; min-height: 52px; flex-wrap: nowrap; } .dbx-head h2 small { font-size: 13px; font-weight: 500; color: var(--ink-soft); margin-left: 6px; } .dbx-ctl { display: flex; gap: 10px; margin: 0; } .dbx-ctl label { font-size: 11px; color: var(--ink-soft); display: flex; align-items: center; gap: 5px; } .dbx-ctl select { font-size: 12px; padding: 3px 6px; }
.dbx-head { display: flex; align-items: center; gap: 12px; flex-wrap: nowrap; } .dbx-head .dbx-ctl { margin-left: auto; } .dbx-head h2 { margin: 0 !important; padding: 0 !important; border: 0 !important; font-size: 18px; line-height: 1.2; } .dbx-head h2::before, .dbx-head h2::after { display: none !important; } .dbx-ttl { display: flex; align-items: baseline; gap: 12px; min-width: 0; } .dbx-head h2 { display: flex !important; align-items: baseline; gap: 8px; } .dbx-head h2 small { margin: 0 !important; line-height: 1.2; } .dbx-head > .dim { line-height: 1.2; } .dbx-hist { background: #fdf0d3; border: 1px solid #e8cf8f; color: #8a5a00; border-radius: 8px; padding: 6px 12px; font-size: 12px; } .dbx-head .dbx-pill { font-size: 12px; padding: 3px 11px; }
.dbx-kpis { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 8px; } @media (max-width: 1000px) { .dbx-kpis { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
.dbx-kpi { all: unset; box-sizing: border-box; display: block; cursor: pointer; background: #fff; border: 1px solid var(--line); border-top: 3px solid #cfd7e4; border-radius: 8px; padding: 3px 12px 4px; box-shadow: 0 1px 3px rgba(20,40,70,.08); }
.dbx-kpi:hover { box-shadow: 0 3px 10px rgba(20,40,70,.16); } .dbx-kpi:focus-visible { outline: 2px solid var(--accent); } .dbx-kpi.on { box-shadow: 0 0 0 2px var(--accent); }
.dbx-kpi .k { display: block; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; line-height: 1.3; color: var(--ink-soft); }
.dbx-kpi .v { display: inline; font-size: 20px; line-height: 1.2; font-weight: 700; font-variant-numeric: tabular-nums; } .dbx-kpi .d { display: inline; margin-left: 6px; font-size: 11px; color: var(--ink-soft); }
.dbx-kpi.run { border-top-color: #3b6fd4; } .dbx-kpi.run .v { color: #1f4fa8; } .dbx-kpi.ok { border-top-color: #1f9d55; } .dbx-kpi.ok .v { color: #1f7a4a; } .dbx-kpi.warn { border-top-color: #e0a100; } .dbx-kpi.warn .v { color: #9a6c00; } .dbx-kpi.bad { border-top-color: #d64535; } .dbx-kpi.bad .v { color: #b23a2e; }
.dbx-menu { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; } @media (max-width: 1100px) { .dbx-menu { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
.dbx-mt { margin: 0 !important; align-self: stretch; box-sizing: border-box; display: flex; flex-direction: column; gap: 5px; text-decoration: none; color: inherit; background: #fff; border: 1px solid var(--line); border-radius: 8px; padding: 8px 12px 10px; box-shadow: 0 1px 3px rgba(20,40,70,.08); }
.dbx-mt:hover { box-shadow: 0 3px 10px rgba(20,40,70,.16); border-color: var(--accent); } div.dbx-mt:hover { box-shadow: 0 1px 3px rgba(20,40,70,.08); border-color: var(--line); }
#db.dbx-fit > .dbx-menu { flex: 1 1 0; min-height: 0; grid-template-rows: repeat(3, minmax(0, 1fr)); } #db.dbx-fit .dbx-mt { min-height: 0; overflow: hidden; }
.dbx-mt .hd { display: flex; justify-content: space-between; align-items: center; gap: 8px; } .dbx-mt .t { font-size: 12px; font-weight: 700; color: var(--ink-soft); text-transform: uppercase; letter-spacing: .04em; }
.dbx-mt .rw{display:block; position:relative; flex:1 1 0; min-height:0; overflow:hidden;} .dbx-mt table.rt{position:absolute; top:0; left:0; width:100%; height:100%; border-collapse:collapse; table-layout:auto; margin:0;} .dbx-mt .rt td{vertical-align:middle !important; padding:0 !important; border:0 !important; border-top:1px solid #eef1f5 !important; font-size:14px; line-height:1.2; background:transparent; color:inherit;} .dbx-mt .rt tr:first-child td{border-top:0 !important;} .dbx-mt .rt td.vv{text-align:right; white-space:nowrap; padding-left:8px !important;} .dbx-mt .rt .c{display:inline-block; font-size:14px; line-height:1.2; margin:0; padding:0;} .dbx-mt .rt b.c{font-weight:700; font-variant-numeric:tabular-nums;} .dbx-mt .rt td .dbx-pill{vertical-align:middle;} .dbx-mt .rt .ch{display:inline-flex; justify-content:flex-end;}
.dbx-mt .ch { display: flex; gap: 4px; flex-wrap: wrap; justify-content: flex-end; } .dbx-mt .ch { align-items: center; } .dbx-mt .dbx-pill { line-height: 16px; margin: 0 !important; padding: 1px 8px !important; border: 0 !important; height: auto !important; min-height: 0 !important; align-self: center; } .dbx-mt .r { min-height: 0; padding: 0; display: flex; flex: 1 1 0; align-items: center; justify-content: space-between; font-size: 14px; border-top: 1px solid #eef1f5; } .dbx-mt .r b { font-size: 16px; } .dbx-mt .sl { font-size: 10px; color: var(--ink-soft); line-height: 1; margin-top: 2px; } .dbx-mt .dbx-strip { flex: none; grid-template-columns: repeat(7, minmax(0, 1fr)); } .dbx-mt .dbx-strip i { height: 8px !important; } .dbx-mt .r b { font-variant-numeric: tabular-nums; }
 .dbx-strip i.ok { background: #5cbd85; } .dbx-strip i.warn { background: #f0c040; } .dbx-strip i.bad { background: #e0604f; }
.dbx-pill.na { background: #e3e7ee; color: #45506a; }
</style>
<?php
$dbTone = $dbN === 0 ? 'ok' : ($dbRed > 0 ? 'bad' : 'warn');
echo '';
dc_tabs('overview');
$kp = function (string $k, string $v, string $sub, string $cls, string $a = '', string $tip = '') { return '<' . ($a !== '' ? 'button type="button" data-a="' . h($a) . '"' : 'div') . ' class="dbx-kpi ' . $cls . '" title="' . h($tip) . '"><span class="k">' . h($k) . '</span><span class="v">' . h($v) . '</span><span class="d">' . h($sub) . '</span></' . ($a !== '' ? 'button' : 'div') . '>'; };
?>
<div class="dbx-body" id="db">
<?php foreach ($errs as $e) echo '<p class="bad">' . h($e) . '</p>'; ?>
<div class="dbx-head"><div class="dbx-ttl"><h2>Overview <small><?= $moMulti ? h(date('M j', strtotime($pF)) . ' to ' . date('M j, Y', strtotime($today))) : h(date('l, M j', strtotime($today))) . ($dbHist ? ', ' . h(date('Y', strtotime($today))) : '') ?></small></h2><span class="dim"><?= (int)array_sum($dbFeedN) ?> feeds watched<?php if ($dbRefreshed !== '' && ($t = $toTime($dbRefreshed))) echo ' &middot; feed status refreshed ' . h(date('D g:i A', $t)); ?></span></div><span style="flex:1"></span><?= $ovCtl ?? '' ?></div>
<?php if ($dbHist): ?><div class="dbx-hist">Viewing <b><?= h(date('l, M j, Y', strtotime($today))) ?></b>: what was wrong up to that day, as the data stands now (a file replaced since is not shown). Correctness items and feed health are for today only. <a class="bp-link" href="<?= h($self) ?>">Back to today</a></div><?php endif; ?>
<div class="dbx-menu"><?php foreach ($mo as [$mf, $mt, $mc, $mp, $mr, $mstrip]): ?><<?= $mf === '' ? 'div' : 'a' ?> class="dbx-mt <?= h($mc) ?>"<?php if ($mf !== ''): ?> href="<?= h($self . $mf . (in_array($mf, ['runs.php', 'files.php', 'exceptions.php', 'calendar.php', 'reporting.php'], true) ? '?' . http_build_query(['from' => $pF, 'to' => $today] + ($mf === 'calendar.php' ? ['range' => 'custom'] : [])) : '')) ?>"<?php endif; ?>><span class="hd"><span class="t"><?= h($mt) ?></span><span class="dbx-pill <?= h($mc) ?>"><?= h($mp) ?></span></span>
<span class="rw"><table class="rt"><tbody><?php foreach ($mr as $mrow): $ml = $mrow[0]; $mv = $mrow[1]; $mtn = $mrow[2] ?? ''; ?><tr style="height:<?= number_format(100 / max(1, count($mr)), 3, '.', '') ?>%"><td class="l"><span class="c"><?= h($ml) ?></span></td><td class="vv"><?php if (is_array($mv)): ?><span class="ch"><?php foreach ($mv as [$cl, $cn, $ct]) if ($cn) echo '<span class="dbx-pill ' . h($ct) . '">' . (int)$cn . ' ' . h($cl) . '</span>'; ?></span><?php elseif ($mtn !== '' && ((string)$mv !== '0' || in_array($mtn, ['bad', 'warn'], true))): ?><span class="dbx-pill <?= h((string)$mv !== '0' ? $mtn : 'ok') ?>"><?= h((string)$mv) ?></span><?php else: ?><b class="c"><?= h((string)$mv) ?></b><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></span>
<?php if ($mstrip): ?><span class="sl">Last <?= (int)$stN ?> days, to <?= h(date('M j', strtotime($today))) ?></span><span class="dbx-strip" style="grid-template-columns:repeat(<?= (int)$stN ?>,minmax(0,1fr))"><?php for ($n = $stN - 1; $n >= 0; $n--) { $d = date('Y-m-d', strtotime($today . ' -' . $n . ' days')); echo '<i class="' . ($dbStrip[$mstrip][$d] ?? 'none') . '" title="' . h(date('D M j', strtotime($d))) . '"></i>'; } ?></span><?php else: ?><span class="sl">Where things stand now: the dates do not change this</span><?php endif; ?></<?= $mf === '' ? 'div' : 'a' ?>><?php endforeach; ?></div>
<?php if ($dbStale): ?><div class="dv-note">The feed status was last refreshed over 3 hours ago (<?= h(date('D g:i A', $toTime($dbRefreshed))) ?>). Check the hourly refresh before trusting the green.</div><?php endif; ?>
</div>
<script>(function () { var tiles = document.querySelectorAll(".dbx-kpi[data-a]"), rows = document.querySelectorAll("#dbRows tr"), cur = "";
  Array.prototype.forEach.call(tiles, function (t) { t.addEventListener("click", function (e) { e.preventDefault(); var a = t.getAttribute("data-a"); cur = cur === a ? "" : a;
    Array.prototype.forEach.call(tiles, function (x) { x.classList.toggle("on", x.getAttribute("data-a") === cur); });
    Array.prototype.forEach.call(rows, function (r) { r.style.display = !cur || r.getAttribute("data-a") === cur ? "" : "none"; }); }); }); })();</script>
<script>(function () { Array.prototype.forEach.call(document.querySelectorAll(".dbx-body .dbx-card"), function (c) { var h = c.querySelector("h3"); if (!h) return; var b = document.createElement("button"); b.type = "button"; b.className = "dbx-xb"; b.textContent = "Expand"; b.title = "Show this block at full size";
  b.addEventListener("click", function () { Array.prototype.forEach.call(document.querySelectorAll(".dbx-xl"), function (o) { if (o !== c) { o.classList.remove("dbx-xl"); var ob = o.querySelector(".dbx-xb"); if (ob) ob.textContent = "Expand"; } }); var on = c.classList.toggle("dbx-xl"); document.getElementById("db").classList.toggle("dbx-focus", on); b.textContent = on ? "Collapse" : "Expand"; if (on && c.scrollIntoView) c.scrollIntoView({ block: "nearest" }); }); h.insertBefore(b, h.firstChild); }); })();</script>
<script>(function () { var db = document.getElementById("db"); if (!db) return;
  function fit() { if (window.innerWidth >= 1100 && window.innerHeight >= 620) { db.classList.remove("dbx-fit"); db.style.removeProperty("--dbh"); var top = db.getBoundingClientRect().top + window.pageYOffset; db.style.setProperty("--dbh", Math.max(520, window.innerHeight - top - 14) + "px"); db.classList.add("dbx-fit"); } else { db.classList.remove("dbx-fit"); } }
  fit(); window.addEventListener("resize", fit); window.addEventListener("load", fit); })();</script>
