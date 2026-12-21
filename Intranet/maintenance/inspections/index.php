<?php
/**
 * Maintenance > Inspections -- driver vehicle inspections (DVIR) from Platform Science, read-only.
 * Data: dbo.PSInspection, PSInspectionDefect, PSInspectionRepair, PSInspectionRepairEvent and the view dbo.vPSInspectionDefectStatus,
 * loaded about every minute by Task 19 (ps-consumer). History starts 2026-10-29. Platform Science test logins (driver ELD TEST, units
 * Instinct and test) are left out everywhere.
 * Tabs: All defects (default), Inspections (one day, click one for its defects), Unit history, Driver activity.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('maintenance-inspections');
$pdo = get_pdo();

$tab = in_array($_GET['tab'] ?? '', ['def', 'insp', 'unit', 'drv'], true) ? $_GET['tab'] : 'def';
$isDate = function ($s) { return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4)); };
$today = date('Y-m-d');
$day = $isDate($_GET['day'] ?? '') ? $_GET['day'] : $today;
$from = $isDate($_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-d', strtotime('-13 days'));
$to = $isDate($_GET['to'] ?? '') ? $_GET['to'] : $today;
if ($from > $to) { $t = $from; $from = $to; $to = $t; }
$unit = substr(trim((string)($_GET['unit'] ?? '')), 0, 50);

$MOMENT = ['preTrip' => 'Pre-trip', 'interTrip' => 'Inter-trip', 'postTrip' => 'Post-trip'];
$RSTAT = ['notRepaired' => 'Not repaired', 'assetInTransit' => 'In transit', 'maintenanceScheduled' => 'Scheduled', 'maintenanceInProgress' => 'In progress',
          'waitingForParts' => 'Waiting for parts', 'repaired' => 'Repaired', 'wontRepair' => "Won't repair"];
$RPILL = ['notRepaired' => 'bad', 'assetInTransit' => 'warn', 'maintenanceScheduled' => 'warn', 'maintenanceInProgress' => 'warn', 'waitingForParts' => 'warn', 'repaired' => 'ok', 'wontRepair' => ''];
$statusLbl = function ($s) use ($RSTAT) { $s = (string)$s; return $RSTAT[$s] ?? ($s !== '' ? ucfirst(preg_replace('/(?<!^)([A-Z])/', ' $1', $s)) : '—'); };
$pill = function ($s) use ($RPILL, $statusLbl) { return '<span class="pill ' . ($RPILL[(string)$s] ?? '') . '">' . h($statusLbl($s)) . '</span>'; };
$fdate = function ($s) { return $s ? date('D, M j, Y', strtotime(substr((string)$s, 0, 10))) : ''; };
$ftime = function ($s) { return strlen((string)$s) >= 16 ? substr((string)$s, 11, 5) : ''; };
$ro = function ($v) { $v = trim((string)$v); return $v === '' ? '' : '<a href="#" class="ro" data-wo="' . h($v) . '" title="Show repair order ' . h($v) . '">' . h($v) . '</a>'; };
$nm = function ($f, $l) { $n = trim(trim((string)$f) . ' ' . trim((string)$l)); return $n !== '' ? $n : '—'; };
$confirmText = function ($d, $bare = false) use ($nm) {   // worded like Platform Science, always with the time
    $how = (string)($d['ConfirmedHow'] ?? ''); if ($how === '') return '';
    $t = !empty($d['ConfirmedAt']) ? date('D M j g:i A', strtotime((string)$d['ConfirmedAt'])) : '';
    $who = trim($nm($d['ConfirmedByFirstName'] ?? '', $d['ConfirmedByLastName'] ?? ''), '— ') !== '' ? $nm($d['ConfirmedByFirstName'], $d['ConfirmedByLastName']) : '';
    $mom = ['preTrip' => 'pre-trip', 'interTrip' => 'inter-trip', 'postTrip' => 'post-trip'][(string)($d['ConfirmedOnMoment'] ?? '')] ?? '';
    if ($how === 'Driver') $head = 'Driver acknowledged: Repaired';
    elseif ($how === 'Not listed') $head = 'Driver acknowledged: Repaired' . ($mom !== '' ? ' (dropped on the ' . $mom . ')' : '');
    elseif ($how === 'Inactive') $head = 'Closed on inspection';
    else $head = $how;
    if ($bare) return $head;
    return implode(', ', array_filter([$head, $t, $who], 'strlen'));
};
$matchFlag = function ($m, $tmt = '') {
    $m = (string)$m;
    if ($m === 'Check type') return ' <span class="pill warn" title="Matched TMT unit ' . h($tmt) . ', but only in the other asset table (a trailer matched to a vehicle, or the reverse)">Check type</span>';
    if ($m === 'Ambiguous' || $m === 'Not found') return ' <span class="pill" title="Not matched to a TMT unit (' . h($m) . '); retried every run and nightly. A B-train pair entered as one number (210211) is never matched">No TMT match</span>';
    return '';
};
// defect stage comes from vPSInspectionDefectStatus.Stage: Open (nobody has acted), Updated (maintenance is on it),
// Awaiting driver (maintenance says repaired, no inspection has confirmed it), Repaired (confirmed), Closed (won't repair / dropped)
$STAGE = ['open' => ['Open', 'bad', ''], 'updated' => ['Updated', 'warn', ''], 'awaiting' => ['Awaiting driver', '', 'background:#dbeafe;color:#1e40af'], 'repaired' => ['Repaired', 'ok', ''], 'closed' => ['Closed', '', 'background:#e5e7eb;color:#4b5563']];
$stage = function ($d) {
    $st = strtolower(preg_replace('/\s+/', '', (string)($d['Stage'] ?? '')));
    if ($st === 'awaitingdriver') return 'awaiting';
    if (in_array($st, ['open', 'updated', 'repaired', 'closed'], true)) {
        // a repair the driver acknowledged (or that an inspection closed) is finished: show it as Closed
        if ($st === 'repaired' && in_array((string)($d['ConfirmedHow'] ?? ''), ['Driver', 'Not listed', 'Inactive'], true)) return 'closed';
        return $st;
    }
    $cs = (string)$d['CurrentStatus'];   // fallback if the view has no Stage
    if (!(int)$d['IsOpen']) return $cs === 'wontRepair' ? 'closed' : 'repaired';
    return ($cs === '' || $cs === 'notRepaired') ? 'open' : 'updated';
};
$stagePill = function ($k) use ($STAGE) { $x = $STAGE[$k]; return '<span class="pill ' . $x[1] . '"' . ($x[2] ? ' style="' . $x[2] . '"' : '') . '>' . h($x[0]) . '</span>'; };
$drvSel = function ($names) {
    $names = array_values(array_unique(array_filter($names, function ($n) { return $n !== '' && $n !== '—'; }))); sort($names, SORT_NATURAL | SORT_FLAG_CASE);
    $o = '<div class="control-group"><span class="control-group-label">Driver</span><div class="control-group-row"><select id="fDrv" class="unit-select"><option value="">All drivers</option>';
    foreach ($names as $n) $o .= '<option>' . h($n) . '</option>';
    return $o . '</select></div></div>';
};
$nli = function ($r) { return ''; };   // the driver was logged in but not in a driving status when they submitted: just show the name, no note
$notTest = function ($a) { return "NOT (ISNULL($a.DriverFirstName, '') = 'ELD' AND ISNULL($a.DriverLastName, '') = 'TEST') AND $a.EquipmentID NOT IN ('Instinct', 'test') AND ISNULL($a.UnitMatch, '') <> 'Test'"; };
$errors = []; $q = function ($sql, $bind = []) use ($pdo, &$errors) {
    try { if ($bind) { $st = $pdo->prepare($sql); $st->execute($bind); return $st->fetchAll(PDO::FETCH_ASSOC); } return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); }
    catch (Throwable $e) { $errors[] = safe_err($e); return []; }
};

// Who has each unit right now, from TMW (dbo.OrderLegs, legs started in the last 14 days): a started leg (STD) is "now", otherwise the latest completed
// leg is "last". Platform Science unit numbers carry no T / TK, so TMW's are normalised the same way. Tractor and trailer are matched in their own column.
$legErr = false; $lastKnown = []; $holders = []; $phones = []; $phoneErr = '';
// "Last, First" (driver list) and "First Last" (TMW) both become the same sorted word list, so names match whichever way round they are written
$nameKey = function ($n) { $w = preg_split('/[^a-z0-9]+/', strtolower((string)$n), -1, PREG_SPLIT_NO_EMPTY); sort($w); return implode(' ', $w); };
$unitKey = function ($v) { return preg_replace('/(?<=\d)(TK|T)$/', '', strtoupper(trim((string)$v))); };
if (in_array($tab, ['def', 'insp', 'unit'], true)) {
    try {
        $legRows = $pdo->query("SELECT [Tractor], [Trailer], [Driver ID], [Driver Name], [Status], [Order Number], CONVERT(varchar(19), [Leg Start], 120) AS LS, CONVERT(varchar(19), [Leg End], 120) AS LE, [Start Company], [End Company], [End Province]
            FROM dbo.OrderLegs WHERE [Status] = 'STD' AND [Leg Start] >= DATEADD(DAY, -14, GETDATE()) ORDER BY [Leg Start] DESC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($legRows as $l) {
            if ($l['Status'] !== 'STD' || (trim((string)$l['Driver ID']) === '' && trim((string)$l['Driver Name']) === '')) continue;   // only a leg that has started counts
            foreach (['Tractor' => 'tractor', 'Trailer' => 'trailer'] as $col => $ty) {
                $k = $ty . '|' . $unitKey($l[$col]);
                if (trim((string)$l[$col]) !== '' && !isset($holders[$k])) $holders[$k] = $l;
            }
        }

        // Last known place of a unit that nobody has right now: where its most recent finished leg ended (last 60 days)
        try {
            $lastRows = $pdo->query("SELECT [Tractor], [Trailer], [Driver ID], [Driver Name], [Status], [Order Number], CONVERT(varchar(19), [Leg Start], 120) AS LS, CONVERT(varchar(19), COALESCE([Leg End], [Leg Start]), 120) AS LE, [Start Company], [End Company], [End Province]
                FROM dbo.OrderLegs WHERE [Status] <> 'STD' AND [Leg Start] <= GETDATE() AND COALESCE([Leg End], [Leg Start]) >= DATEADD(DAY, -60, GETDATE()) ORDER BY COALESCE([Leg End], [Leg Start]) DESC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($lastRows as $l) foreach (['Tractor' => 'tractor', 'Trailer' => 'trailer'] as $col => $ty) { $k = $ty . '|' . $unitKey($l[$col]); if (trim((string)$l[$col]) !== '' && !isset($lastKnown[$k])) $lastKnown[$k] = $l; }
        } catch (Throwable $e) { }
    } catch (Throwable $e) { $legErr = true; }
    // phone numbers from the driver list (dbo.DriverAssetInfo), matched on the TMW driver ID against its ID or Emp # column
    try {
        foreach ($pdo->query("SELECT [Emp #] AS E, [ID] AS I, [Driver] AS N, [Phone] AS P FROM dbo.DriverAssetInfo WHERE [Phone] IS NOT NULL AND LTRIM(RTRIM([Phone])) <> ''")->fetchAll(PDO::FETCH_ASSOC) as $dr) {
            foreach (['E', 'I'] as $c) { $k = strtoupper(trim((string)$dr[$c])); if ($k !== '' && !isset($phones[$k])) $phones[$k] = trim((string)$dr['P']); }
            $k = $nameKey($dr['N']); if ($k !== '' && !isset($phones['N:' . $k])) $phones['N:' . $k] = trim((string)$dr['P']);
        }
    } catch (Throwable $e) { $phoneErr = safe_err($e); $errors[] = 'Driver phone numbers could not be read: ' . $phoneErr; }
}
$holder = function ($unit, $type, $tmt = '') use (&$holders, $unitKey) {
    $u = $unitKey($tmt !== '' && $tmt !== null ? $tmt : $unit);
    $ty = strtolower((string)$type);
    foreach (($ty === 'tractor' || $ty === 'trailer') ? [$ty] : ['tractor', 'trailer'] as $t) if (isset($holders[$t . '|' . $u])) return $holders[$t . '|' . $u];
    return null;
};
$holderTxt = function ($l) use ($fdate, $ftime, &$phones, $nameKey) {
    if (!$l) return null;
    $n = trim((string)$l['Driver Name']); $id = trim((string)$l['Driver ID']);
    return ['name' => $n !== '' ? $n : $id, 'id' => $id, 'phone' => $phones[strtoupper($id)] ?? ($phones['N:' . $nameKey($l['Driver Name'])] ?? ''), 'now' => $l['Status'] === 'STD', 'ord' => trim((string)$l['Order Number']),
            'when' => $l['Status'] === 'STD' ? 'since ' . $fdate($l['LS']) . ' ' . $ftime($l['LS']) : 'ended ' . $fdate($l['LE'] ?: $l['LS']) . ' ' . $ftime($l['LE'] ?: $l['LS']),
            'where' => $l['Status'] === 'STD' ? trim((string)$l['Start Company']) . ' &rarr; ' . trim((string)$l['End Company']) : trim((string)$l['End Company']) . (trim((string)$l['End Province']) !== '' ? ', ' . trim((string)$l['End Province']) : '')];
};
$lastFor = function ($unit, $type, $tmt = '') use (&$lastKnown, $unitKey) {
    $u = $unitKey($tmt !== '' && $tmt !== null ? $tmt : $unit); $ty = strtolower((string)$type);
    foreach (($ty === 'tractor' || $ty === 'trailer') ? [$ty] : ['tractor', 'trailer'] as $t) if (isset($lastKnown[$t . '|' . $u])) return $lastKnown[$t . '|' . $u];
    return null;
};
$holderCell = function ($l, $last = null) use ($holderTxt, $legErr, $fdate, $ftime) {
    if ($legErr) return '<span class="muted small" title="dbo.OrderLegs could not be read">n/a</span>';
    $junk = function ($v) { return $v && preg_match('/<\s*null\s*>|^\s*unknown\s*$/i', (string)($v['Driver Name'] . ' ' . $v['Driver ID'])) && !preg_match('/[a-z]{3,}/i', preg_replace('/<\s*null\s*>|unknown/i', '', (string)($v['Driver Name'] . ' ' . $v['Driver ID']))); };   // TMW placeholder driver "<NULL> UNKNOWN" is no driver
    if ($junk($l)) $l = null;
    if ($junk($last)) $last = array_merge($last, ['Driver Name' => '', 'Driver ID' => '']);
    $x = $holderTxt($l);
    // nobody on a started leg: the driver last on the unit in TMW is still attached to it, so show them (with where that leg ended)
    if (!$x && $last && (trim((string)$last['Driver Name']) !== '' || trim((string)$last['Driver ID']) !== '')) $x = $holderTxt($last);
    if (!$x && $last && trim((string)$last['End Company']) !== '') {
        $pl = trim((string)$last['End Company']) . (trim((string)$last['End Province']) !== '' ? ', ' . trim((string)$last['End Province']) : '');
        return '<span class="pill" title="Nobody has this unit on a started TMW leg">Last known</span> <b>' . h($pl) . '</b><div class="muted small">ended ' . h($fdate($last['LE']) . ' ' . $ftime($last['LE'])) . (trim((string)$last['Order Number']) !== '' ? ' &middot; Order ' . h(trim((string)$last['Order Number'])) : '') . '</div>';
    }
    if (!$x) return '<span class="muted" title="No started TMW leg for this unit">&mdash;</span>';
    $loc = trim(str_replace(['&rarr;'], ['→'], $x['where']));
    return '<b>' . h($x['name']) . '</b>' . ($x['id'] !== '' && $x['id'] !== $x['name'] ? ' <span class="muted small">' . h($x['id']) . '</span>' : '')
        . ($x['phone'] !== '' ? '<div class="small"><a href="tel:' . h(preg_replace('/[^0-9+]/', '', $x['phone'])) . '">' . h($x['phone']) . '</a></div>' : '')
        . '<div>' . ($x['now'] ? '<span class="pill" style="background:#dcefe3;border-color:#a3d1b3">Now</span>' : '<span class="pill">Last</span>') . ' <span class="muted small">' . h($x['when']) . '</span></div>'
        . ($x['ord'] !== '' ? '<div class="muted small">Order ' . h($x['ord']) . ($loc !== '' ? ' &middot; ' . h($loc) : '') . '</div>' : '');
};

// Trailers: where each one is now, from dbo.vTrailerTMWLocation (one row per trailer; planned legs are not treated as having happened). Falls back to the leg logic above when the view is not there.
$trailerLoc = []; $trailerLocOk = false;
if (in_array($tab, ['def', 'insp', 'unit'], true)) {
    try {
        if ($pdo->query("SELECT OBJECT_ID('dbo.vTrailerTMWLocation', 'V')")->fetchColumn()) {
            foreach ($pdo->query("SELECT * FROM dbo.vTrailerTMWLocation")->fetchAll(PDO::FETCH_ASSOC) as $tl) $trailerLoc[strtoupper(trim((string)$tl['Trailer']))] = $tl;
            $trailerLocOk = true;
        }
    } catch (Throwable $e) { $trailerLocOk = false; }
}
$dt = function ($s) use ($fdate, $ftime) { return $s ? trim($fdate($s) . ' ' . $ftime($s)) : ''; };
$trailerCell = function ($tl) use ($dt) {
    if (!$tl) return '';
    $g = function ($k) use ($tl) { return trim((string)($tl[$k] ?? '')); };
    $out = '';
    $st = $g('LocationStatus');
    if ($st === 'With driver') {
        $drv = $g('Last Driver'); if (preg_match('/<\s*null\s*>|^\s*unknown\s*$/i', $drv) && !preg_match('/[a-z]{3,}/i', preg_replace('/<\s*null\s*>|unknown/i', '', $drv))) $drv = '';   // TMW placeholder driver
        $bits = [];
        if ($drv !== '') $bits[] = '<b>' . h($drv) . '</b>';
        if ($g('Last Tractor') !== '') $bits[] = h($g('Last Tractor'));
        $line = implode(' &middot; ', $bits);
        if ($g('Destination') !== '') $line .= ($line !== '' ? ' &rarr; ' : '&rarr; ') . h($g('Destination'));
        $out .= '<div>' . $line . '</div>' . ($g('Last Order') !== '' ? '<div class="muted small">Order ' . h($g('Last Order')) . '</div>' : '');
    } elseif ($st === 'Dropped') {
        $pl = $g('Location') . ($g('Location Province') !== '' ? ', ' . $g('Location Province') : '');
        $out .= '<div><span class="pill">Dropped</span> At <b>' . h($pl) . '</b>' . ($g('Since') !== '' ? ' <span class="muted small">since ' . h($dt($g('Since'))) . '</span>' : '') . '</div>';
    }
    if ($g('Next Leg') !== '') {
        $out .= '<div class="muted small" style="color:#7b8696">Next: ' . h($g('Next To')) . ($g('Next Start') !== '' ? ' ' . h($dt($g('Next Start'))) : '') . ' (planned)' . ($g('Next Tractor') !== '' ? ' &middot; ' . h($g('Next Tractor')) : '') . '</div>';
    }
    return $out;
};
// The cell: trailers from the view, everything else from the started / last leg
$locCell = function ($unit, $type, $tmt = '') use (&$trailerLoc, &$trailerLocOk, $trailerCell, $holder, $lastFor, $holderCell) {
    if ($trailerLocOk && strtolower((string)$type) === 'trailer') {
        $k = strtoupper(trim((string)($tmt !== '' && $tmt !== null ? $tmt : $unit)));
        return $trailerCell($trailerLoc[$k] ?? null);
    }
    $hl = $holder($unit, $type, (string)$tmt);
    return $holderCell($hl, $hl ? null : $lastFor($unit, $type, (string)$tmt));
};

// Other open repair orders on the same unit (TMT, not Closed / Canceled), so they can be repaired at the same time as the defect
$unitWOs = [];
if ($tab === 'def') {
    try {
        foreach ($pdo->query("SELECT LTRIM(RTRIM(w.ORDERNUM)) AS wo, LTRIM(RTRIM(w.UNITNUMBER)) AS unit, LTRIM(RTRIM(w.STATUS)) AS st, DATEDIFF(day, w.OPENED, GETDATE()) AS days
                FROM TMWAMS.dbo.VIEW_REPAIRORDER_SUMMARY w WHERE UPPER(LTRIM(RTRIM(ISNULL(w.STATUS, '')))) NOT IN ('CLOSED', 'CANCELED', 'CANCELLED') ORDER BY w.OPENED")->fetchAll(PDO::FETCH_ASSOC) as $w) $unitWOs[strtoupper($w['unit'])][] = $w;
    } catch (Throwable $e) { $errors[] = 'Other open work orders could not be read: ' . safe_err($e); }
}
$otherWOs = function ($d) use (&$unitWOs, $ro) {
    $k = strtoupper(trim((string)($d['TMTUnitNumber'] !== null && trim((string)$d['TMTUnitNumber']) !== '' ? $d['TMTUnitNumber'] : $d['EquipmentID'])));
    $own = trim((string)$d['LastRepairOrder']); $out = '';
    foreach ($unitWOs[$k] ?? [] as $w) {
        if ($w['wo'] === $own) continue;
        $out .= '<div class="small">' . $ro($w['wo']) . ' <span class="muted">' . h(ucfirst(strtolower($w['st']))) . ' &middot; ' . (int)$w['days'] . 'd</span></div>';
    }
    return $out === '' ? '' : '<div class="muted small" style="margin-top:4px" title="Other open repair orders on this unit: repair at the same time">Also open:</div>' . $out;
};

$status = null; $ageMin = null;   // the Task 19 service: checks in every 15 minutes, so no update for 45 minutes (three missed check-ins) means it may have stopped
try { $r = $pdo->query("SELECT TOP 1 * FROM dbo.TaskHeader WHERE taskNumber = 19")->fetch(PDO::FETCH_ASSOC); } catch (Throwable $e) { $r = null; }
$fileDate = null;   // FileDate on TaskHeader: when the last inspection message arrived. It can be hours old on a quiet night or weekend, so it is shown on its own and never used to decide whether the service is healthy
if ($r) {
    // The health time is the status-update column the service sets every 15 minutes (not FileDate). Prefer a column called updated, then last run / last time; a column with 'file' in its name is never used.
    $isTime = function ($k, $v) { return $v && preg_match('/^[A-Za-z0-9_]+$/', (string)$k) && strtotime((string)$v); };
    $pick = null; $pickT = 0;   // the newest time on the row that is not FileDate: LastChecked (every 15 minutes); LastRunTime-type columns only hold the start of the day
    foreach ($r as $k => $v) { if ($isTime($k, $v) && preg_match('/updat|check|last|run|time|date/i', (string)$k) && !preg_match('/file|next|expect|creat/i', (string)$k) && strtotime((string)$v) > $pickT) { $pick = $k; $pickT = strtotime((string)$v); } }
    $diag = []; foreach ($r as $k => $v) { if ($v !== null && $v !== '' && strtotime((string)$v)) $diag[] = $k . ' = ' . substr((string)$v, 0, 19); }   // every time on the TaskHeader row, shown on the warning to see which one is the check-in
    if ($pick !== null) {
        $status = date('Y-m-d H:i:s', strtotime((string)$r[$pick]));   // shown as stored: the database's own (Eastern) time, not converted
        // how old it is is worked out by the database server, so both times are on the same clock (the web server's clock can be in another timezone)
        try { $ageMin = (int)$pdo->query("SELECT DATEDIFF(MINUTE, [$pick], GETDATE()) FROM dbo.TaskHeader WHERE taskNumber = 19")->fetchColumn(); } catch (Throwable $e) { $ageMin = null; }
    }
    foreach ($r as $k => $v) { if ($isTime($k, $v) && preg_match('/file.*date|filedate/i', (string)$k)) { $fileDate = date('Y-m-d H:i:s', strtotime((string)$v)); $fileCol = $k; break; } }
    // A message that arrived in the last 45 minutes shows the service is working even when the check-in time on TaskHeader has not moved (it can sit at midnight)
    if (!empty($fileCol)) { try { $fa = (int)$pdo->query("SELECT DATEDIFF(MINUTE, [$fileCol], GETDATE()) FROM dbo.TaskHeader WHERE taskNumber = 19")->fetchColumn(); if ($ageMin === null || $fa < $ageMin) $ageMin = $fa; } catch (Throwable $e) { } }
}

// Who TMW had on the unit at inspection time (dbo.vPSInspectionTMW, matched in SQL); skipped quietly if the view is not there yet
$tmwSel = ", CAST(NULL AS varchar(100)) AS TMWDriver, CAST(NULL AS varchar(50)) AS TMWOrder, CAST(NULL AS varchar(20)) AS TMWMatch"; $tmwJoin = '';
if (in_array($tab, ['def', 'insp'], true)) { try { if ($pdo->query("SELECT OBJECT_ID('dbo.vPSInspectionTMW', 'V')")->fetchColumn()) { $tmwSel = ", t.TMWDriver, t.TMWOrder, t.TMWMatch" . ($pdo->query("SELECT COL_LENGTH('dbo.vPSInspectionTMW', 'HookedTractor')")->fetchColumn() ? ", t.HookedTractor" : ", CAST(NULL AS varchar(20)) AS HookedTractor") . ($pdo->query("SELECT COL_LENGTH('dbo.vPSInspectionTMW', 'TMWTrailerDiffers')")->fetchColumn() ? ", t.TMWTrailerDiffers, t.TMWTrailer" : ", CAST(NULL AS int) AS TMWTrailerDiffers, CAST(NULL AS varchar(20)) AS TMWTrailer"); $tmwJoin = " LEFT JOIN dbo.vPSInspectionTMW t ON t.InspectionID = i.InspectionID"; } } catch (Throwable $e) { } }
$tmwBase = function ($r, $m, $dn, $tail, $ht) {
    if ($m === '' || $m === 'No TMW leg') return $ht !== '' ? '<div class="small muted" title="The tractor this person inspected nearest in time, so probably what it was hooked to">on tractor ' . h($ht) . '</div>' : '';
    if ($m === 'Different') return '<div class="small" style="color:#b45309" title="The person who inspected it is not the driver TMW had on this unit at the time">&#9888; TMW: ' . h($dn) . $tail . '</div>';
    if ($m === 'No inspector' && $dn !== '') return '<div class="small muted" title="Nobody is named on the inspection; this is who TMW had on the unit">TMW: ' . h($dn) . $tail . '</div>';
    return $tail !== '' ? '<div class="small muted" title="The order the unit was on when inspected">' . ltrim(substr($tail, 0, 0) . preg_replace('/^ &middot; /', '', $tail)) . '</div>' : '';
};
$tmwNote = function ($r) use ($tmwBase) {
    $m = (string)($r['TMWMatch'] ?? ''); $dn = trim((string)($r['TMWDriver'] ?? '')); $o = trim((string)($r['TMWOrder'] ?? '')); $ht = trim((string)($r['HookedTractor'] ?? ''));
    $tail = ($o !== '' ? ' &middot; order ' . h($o) : '') . ($ht !== '' ? ' &middot; on tractor ' . h($ht) : '');   // a trailer: the tractor the same person inspected nearest in time
    $warn = !empty($r['TMWTrailerDiffers']) ? '<div class="small" style="color:#b45309" title="The trailer was pulled on this person\'s own leg, but TMW has a different trailer (or none) on that leg: dispatch may need to correct it">&#9888; TMW trailer: ' . (trim((string)($r['TMWTrailer'] ?? '')) !== '' ? h(trim((string)$r['TMWTrailer'])) : 'none') . '</div>' : '';
    $base = $tmwBase($r, $m, $dn, $tail, $ht);
    return $base . $warn;
};
$defList = $defEvt = []; $defects = $inspRows = $inspDef = $inspRep = $units = $uInsp = $uDef = $uEvt = $drv = []; $uTmt = null;
if ($tab === 'def') {
    // ConfirmedOnMoment (pre-trip / inter-trip / post-trip of the inspection that confirmed it) is a newer column of the view
    $momSel = 'CAST(NULL AS varchar(20))';
    try { if ($pdo->query("SELECT COL_LENGTH('dbo.vPSInspectionDefectStatus', 'ConfirmedOnMoment')")->fetchColumn()) $momSel = 'v.ConfirmedOnMoment'; } catch (Throwable $e) { }
    $defects = $q("SELECT v.DefectID, v.EquipmentID, v.TMTUnitNumber, v.UnitMatch, v.EquipmentType, v.ComponentName, v.DefectDescription, v.IsMajor, v.CurrentStatus, v.IsOpen, v.Stage, v.RepairsNotConfirmed, v.ConfirmedHow, " . $momSel . " AS ConfirmedOnMoment, CONVERT(varchar(19), v.ConfirmedAtLocal, 120) AS ConfirmedAt, v.ConfirmedByFirstName, v.ConfirmedByLastName,
            CONVERT(varchar(19), v.FoundAtLocal, 120) AS FoundAt, v.DaysOpen, CONVERT(varchar(19), v.LastRepairedLocal, 120) AS LastRepaired,
            CONVERT(varchar(19), v.FirstSeenLocal, 120) AS FirstSeen, v.ReportedByFirstName, v.ReportedByLastName, v.DaysSinceFirstSeen,
            CONVERT(varchar(19), v.LastSeenLocal, 120) AS LastSeen, v.LastSeenByFirstName, v.LastSeenByLastName, CONVERT(varchar(19), v.LastRepairUpdateLocal, 120) AS LastRepair,
            v.LastRepairUpdateBy, v.LastRepairComment, v.LastRepairOrder, v.InspectorComment, v.InspectionReceived, v.SeenOnInspections, i.City, fi.City AS FirstCity
        FROM dbo.vPSInspectionDefectStatus v LEFT JOIN dbo.PSInspection i ON i.InspectionID = v.LastInspectionID
        LEFT JOIN dbo.PSInspection fi ON fi.InspectionID = v.FirstInspectionID
        WHERE v.EquipmentID NOT IN ('Instinct', 'test') AND ISNULL(v.UnitMatch, '') <> 'Test'
          AND (v.IsOpen = 1 OR COALESCE(CASE WHEN v.Stage = 'Closed' THEN v.LastRepairUpdateLocal ELSE v.ConfirmedAtLocal END, v.ConfirmedAtLocal, v.LastRepairUpdateLocal, v.LastSeenLocal) >= DATEADD(DAY, -7, GETDATE()))
        ORDER BY v.IsOpen DESC, v.IsMajor DESC, v.FirstSeenLocal");
    // the history behind each open defect: every inspection that listed it (an open defect is carried onto later inspections under the same DefectID, so the first report is the earliest of them, not OriginalInspectionID), then its repair updates
    $openIds = "SELECT DefectID FROM dbo.vPSInspectionDefectStatus WHERE EquipmentID NOT IN ('Instinct', 'test') AND ISNULL(UnitMatch, '') <> 'Test'";
    foreach ($q("SELECT d.DefectID, d.InspectionID, ROW_NUMBER() OVER (PARTITION BY d.DefectID ORDER BY i.InspectionEndUTC, d.InspectionID) AS Rn, CONVERT(varchar(19), i.InspectionEndLocal, 120) AS Finished, i.InspectionMoment, i.InspectedByFirstName AS DriverFirstName, i.InspectedByLastName AS DriverLastName, i.DriverLoggedIn, i.City, d.Status, d.Comment" . $tmwSel . "
        FROM dbo.PSInspectionDefect d JOIN dbo.PSInspection i ON i.InspectionID = d.InspectionID" . $tmwJoin . "
        WHERE d.DefectID IN ($openIds) AND " . $notTest('i') . " ORDER BY d.DefectID, i.InspectionEndUTC, d.InspectionID") as $r) $defList[$r['DefectID']][] = $r;
    foreach ($q("SELECT e.DefectID, CONVERT(varchar(19), e.RepairUpdatedAtLocal, 120) AS Upd, e.UserName, e.UserRole, e.RepairStatus, e.RepairComment, e.RepairOrder,
        CASE WHEN EXISTS (SELECT 1 FROM dbo.PSInspectionRepairEvent n WHERE n.DefectID = e.DefectID AND n.UserName = e.UserName AND n.RepairUpdatedAtUTC > e.RepairUpdatedAtUTC AND n.RepairUpdatedAtUTC <= DATEADD(MINUTE, 2, e.RepairUpdatedAtUTC)) THEN 1 ELSE 0 END AS Superseded
        FROM dbo.PSInspectionRepairEvent e WHERE e.DefectID IN ($openIds) ORDER BY e.DefectID, e.RepairUpdatedAtUTC, e.Seq") as $r) $defEvt[$r['DefectID']][] = $r;
} elseif ($tab === 'insp') {
    $inspRows = $q("SELECT i.InspectionID, CONVERT(varchar(19), i.InspectionEndLocal, 120) AS Finished, i.EquipmentID, i.UnitMatch, i.EquipmentType, i.InspectionMoment, i.InspectedByFirstName AS DriverFirstName, i.InspectedByLastName AS DriverLastName, i.DriverLoggedIn,
            i.IsSafe, i.NumberOfDefects, i.NumberOfMajorDefects, i.City, i.DurationSeconds" . $tmwSel . " FROM dbo.PSInspection i" . $tmwJoin . "
        WHERE i.InspectionDate = CAST(:d AS date) AND " . $notTest('i') . " ORDER BY i.InspectionEndLocal DESC", [':d' => $day]);
    $d0 = $q("SELECT d.InspectionID, d.DefectID, d.ComponentName, d.Description, d.Comment, d.Status, d.IsMajor, d.FirstMediaURL FROM dbo.PSInspectionDefect d JOIN dbo.PSInspection i ON i.InspectionID = d.InspectionID
        WHERE i.InspectionDate = CAST(:d AS date) AND " . $notTest('i') . " ORDER BY d.IsMajor DESC, d.ComponentName", [':d' => $day]);
    foreach ($d0 as $r) $inspDef[$r['InspectionID']][] = $r;
    $r0 = $q("SELECT r.InspectionID, r.DefectID, r.Seq, r.RepairType, r.Status, r.Comment, CONVERT(varchar(19), r.UpdatedAtLocal, 120) AS Upd, r.UserName, r.UserRole, r.RepairOrder FROM dbo.PSInspectionRepair r JOIN dbo.PSInspection i ON i.InspectionID = r.InspectionID
        WHERE i.InspectionDate = CAST(:d AS date) AND " . $notTest('i') . " ORDER BY r.DefectID, r.Seq", [':d' => $day]);
    foreach ($r0 as $r) $inspRep[$r['InspectionID'] . '|' . $r['DefectID']][] = $r;
} elseif ($tab === 'unit') {
    $units = array_column($q("SELECT DISTINCT EquipmentID FROM dbo.PSInspection WHERE EquipmentID NOT IN ('Instinct', 'test') AND ISNULL(UnitMatch, '') <> 'Test' AND EquipmentID IS NOT NULL ORDER BY EquipmentID"), 'EquipmentID');
    if ($unit !== '') {
        $uTmt = $q("SELECT TOP 1 TMTUnitNumber, UnitMatch FROM dbo.PSInspection WHERE EquipmentID = :u AND TMTUnitNumber IS NOT NULL AND TMTUnitNumber <> '' ORDER BY InspectionEndUTC DESC", [':u' => $unit])[0] ?? null;
        $uInsp = $q("SELECT TOP 300 CONVERT(varchar(19), i.InspectionEndLocal, 120) AS Finished, i.InspectionMoment, i.InspectedByFirstName AS DriverFirstName, i.InspectedByLastName AS DriverLastName, i.DriverLoggedIn, i.IsSafe, i.NumberOfDefects, i.NumberOfMajorDefects, i.City, i.EquipmentType
            FROM dbo.PSInspection i WHERE i.EquipmentID = :u AND " . $notTest('i') . " ORDER BY i.InspectionEndLocal DESC", [':u' => $unit]);
        $uDef = $q("SELECT v.DefectID, v.ComponentName, v.DefectDescription, v.IsMajor, v.CurrentStatus, v.IsOpen, CONVERT(varchar(19), v.FirstSeenLocal, 120) AS FirstSeen, v.ReportedByFirstName, v.ReportedByLastName,
                v.DaysSinceFirstSeen, v.SeenOnInspections, CONVERT(varchar(19), v.LastRepairUpdateLocal, 120) AS LastRepair, v.LastRepairUpdateBy, v.LastRepairComment, v.LastRepairOrder
            FROM dbo.vPSInspectionDefectStatus v WHERE v.EquipmentID = :u ORDER BY v.IsOpen DESC, v.FirstSeenLocal DESC", [':u' => $unit]);
        $uEvt = $q("SELECT TOP 300 CONVERT(varchar(19), e.RepairUpdatedAtLocal, 120) AS Upd, e.ComponentName, e.DefectName, e.RepairStatus, e.RepairComment, e.RepairOrder, e.UserName, e.UserRole,
            CASE WHEN EXISTS (SELECT 1 FROM dbo.PSInspectionRepairEvent n WHERE n.DefectID = e.DefectID AND n.UserName = e.UserName AND n.RepairUpdatedAtUTC > e.RepairUpdatedAtUTC AND n.RepairUpdatedAtUTC <= DATEADD(MINUTE, 2, e.RepairUpdatedAtUTC)) THEN 1 ELSE 0 END AS Superseded
            FROM dbo.PSInspectionRepairEvent e WHERE e.EquipmentID = :u ORDER BY e.RepairUpdatedAtUTC DESC, e.Seq DESC", [':u' => $unit]);
    }
} else {
    $drv = $q("SELECT CONVERT(varchar(10), i.InspectionDate, 120) AS D, LTRIM(RTRIM(ISNULL(i.InspectedByFirstName, '') + ' ' + ISNULL(i.InspectedByLastName, ''))) AS Driver,
            SUM(CASE WHEN i.InspectionMoment = 'preTrip' THEN 1 ELSE 0 END) AS Pre, SUM(CASE WHEN i.InspectionMoment = 'interTrip' THEN 1 ELSE 0 END) AS Inter,
            SUM(CASE WHEN i.InspectionMoment = 'postTrip' THEN 1 ELSE 0 END) AS Post, COUNT(*) AS Tot, AVG(CAST(i.DurationSeconds AS float)) AS AvgSec,
            SUM(CASE WHEN i.DurationSeconds < 60 THEN 1 ELSE 0 END) AS Short, SUM(i.NumberOfDefects) AS Defects
        FROM dbo.PSInspection i WHERE i.InspectionDate >= CAST(:f AS date) AND i.InspectionDate <= CAST(:t AS date) AND " . $notTest('i') . "
        GROUP BY i.InspectionDate, LTRIM(RTRIM(ISNULL(i.InspectedByFirstName, '') + ' ' + ISNULL(i.InspectedByLastName, ''))) ORDER BY i.InspectionDate DESC, Driver", [':f' => $from, ':t' => $to]);
}
$tabUrl = function ($t) { return '?tab=' . $t; };
$breadcrumb = '<a href="' . BASE_URL . '/maintenance/">Maintenance</a> / Inspections';
$dur = function ($s) { if ($s === null || $s === '') return ''; $s = (int)round((float)$s); return intdiv($s, 60) . 'm ' . str_pad((string)($s % 60), 2, '0', STR_PAD_LEFT) . 's'; };
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Inspections</title>
<?php require __DIR__ . '/../_style.php'; ?>
<style>
  .table-wrap{padding:0 16px 24px;} td,th{text-align:left;} td.n, th.n{text-align:right; font-variant-numeric:tabular-nums;}
  .tabs{display:flex; gap:6px; padding:10px 16px 0; flex-shrink:0;}
  .tabs a{padding:6px 14px; border:1px solid var(--line); border-bottom:none; border-radius:6px 6px 0 0; background:#eef0f4; color:var(--navy); text-decoration:none; font:600 12.5px 'Helvetica Neue',Arial,sans-serif;}
  .tabs a.on{background:#fff; border-color:var(--navy);}
  td{white-space:normal;} td.nw{white-space:nowrap;}
  tr.row{cursor:pointer;} tr.det > td{background:#faf8f2; padding:8px 12px 12px 28px;} tr.det table{width:auto; min-width:520px;} tr.det td.inner{padding:3px 10px; border-top:1px solid #e8e4d8; background:transparent;}
  .muted{color:var(--muted);} .major{color:#8e2c27; font-weight:700;} .flag{color:#8e2c27; font-weight:600;}
  .note{font:12px 'Helvetica Neue',Arial,sans-serif; color:var(--muted); margin:8px 0;}
  .stale{background:#fbeae8; color:#7a2622; border:1px solid #e3b3af; border-radius:6px; padding:6px 12px; font:12px 'Helvetica Neue',Arial,sans-serif; margin:8px 0;}
  a.ul{color:var(--navy);} .small{font-size:11px;}
  .pill.bad{background:#fbeae8; color:var(--red);}
  tr.gh{display:none;} tr.grp{cursor:pointer;} tr.grp > td{background:#eef0f4; font-weight:700; color:var(--navy);} tr.grp:hover > td{background:#e4e8ef;}
  .seg.small button{position:relative;} .ord{display:inline-block; background:#fff; color:#12233d; border-radius:8px; padding:0 5px; margin-left:4px; font-size:10px; font-weight:700;}
  a.ro{color:var(--navy);font-weight:600;text-decoration:underline;cursor:pointer}
  #woBack{position:fixed;inset:0;background:rgba(18,35,61,.45);z-index:5000;display:none;align-items:flex-start;justify-content:center;padding:6vh 16px;overflow:auto}
  #woBack.open{display:flex}
  #woBox{background:#fff;border-radius:10px;max-width:720px;width:100%;box-shadow:0 12px 40px rgba(0,0,0,.3);padding:18px 22px 20px;font:13px/1.45 'Helvetica Neue',Arial,sans-serif;color:var(--ink);text-align:left}
  #woBox,#woBox *{font-family:'Helvetica Neue',Arial,sans-serif;letter-spacing:normal;text-transform:none}
  #woBox h3{margin:0 0 12px;padding-bottom:10px;border-bottom:1px solid var(--line);font-size:17px;font-weight:700;color:var(--navy);display:flex;justify-content:space-between;align-items:flex-start;gap:10px}
  #woBox h3 button{background:none;border:0;font-size:24px;line-height:1;cursor:pointer;color:var(--muted);padding:0 2px}
  #woBox dl{display:grid;grid-template-columns:110px 1fr 110px 1fr;gap:6px 14px;font-size:13px;margin:0 0 14px}
  #woBox dt{color:var(--muted);font-size:11.5px;padding-top:1px} #woBox dd{margin:0;font-size:13px;overflow-wrap:anywhere}
  #woBox .sec{border-top:1px solid var(--line);padding:10px 0;font-size:13px}
  #woBox .sec b{font-size:13px;color:var(--navy);margin-right:6px}
  #woBox .sec .small{font-size:11.5px}
  #woBox .sec pre{white-space:pre-wrap;font-size:13px;margin:6px 0 0;padding:8px 10px;background:#f6f4ee;border-radius:6px;color:#2a3441}
  @media(max-width:560px){#woBox dl{grid-template-columns:100px 1fr}}
</style>
</head>
<body data-page="maintenance-inspections">
<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><?= $breadcrumb ?></nav>
  </div>
  <div class="tabs">
    <a href="<?= $tabUrl('def') ?>" class="<?= $tab === 'def' ? 'on' : '' ?>">All defects</a>
    <a href="<?= $tabUrl('insp') ?>" class="<?= $tab === 'insp' ? 'on' : '' ?>">Inspections</a>
    <a href="<?= $tabUrl('unit') ?>" class="<?= $tab === 'unit' ? 'on' : '' ?>">Unit history</a>
    <a href="<?= $tabUrl('drv') ?>" class="<?= $tab === 'drv' ? 'on' : '' ?>">Driver activity</a>
  </div>
<?php if ($tab === 'def'):
    $nMajor = 0; $nSt = ['open' => 0, 'updated' => 0, 'awaiting' => 0, 'repaired' => 0, 'closed' => 0]; $nNA = 0;
    foreach ($defects as $d) { $nSt[$stage($d)]++; if ((int)$d['IsOpen'] && (int)$d['RepairsNotConfirmed'] > 0) $nNA++; if ((int)$d['IsOpen'] && (int)$d['IsMajor']) $nMajor++; } ?>
  <header id="reportHeader"><button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
    </button><div class="controls">
    <div class="control-group"><span class="control-group-label">Type</span><div class="control-group-row"><select id="fType" class="unit-select"><option value="">All units</option><option value="tractor">Tractors</option><option value="trailer">Trailers</option></select></div></div>
    <div class="control-group"><span class="control-group-label">Stage</span><div class="control-group-row"><select id="fSt" class="unit-select"><option value="">All defects</option><option value="open">Open</option><option value="updated">Updated</option><option value="awaiting">Awaiting driver</option><option value="repaired">Repaired</option><option value="closed">Closed</option><option value="na">Repair not accepted (<?= $nNA ?>)</option></select></div></div>
    <div class="control-group"><span class="control-group-label">Severity</span><div class="control-group-row"><select id="fMaj" class="unit-select"><option value="">All defects</option><option value="1">Major only</option></select></div></div>
    <div class="control-group"><span class="control-group-label">Location (last inspection)</span><div class="control-group-row"><select id="fCity" class="unit-select"><option value="">All locations</option>
      <?php foreach (array_values(array_unique(array_filter(array_column($defects, 'City')))) as $c): ?><option><?= h($c) ?></option><?php endforeach; ?></select></div></div>
    <?= $drvSel(array_map(function ($d) use ($nm) { return $nm($d['ReportedByFirstName'], $d['ReportedByLastName']); }, $defects)) ?>
    <div class="control-group"><span class="control-group-label">Search</span><div class="control-group-row"><input type="text" id="fQ" class="text-input" placeholder="unit, component, defect"></div></div>
  </div></header>
  <div class="stat-bar">
    <div class="stat"><div class="k">All defects</div><div class="v"><?= count($defects) ?></div></div>
    <div class="stat"><div class="k">Open</div><div class="v"><?= $nSt['open'] ?></div></div>
    <div class="stat"><div class="k">Updated</div><div class="v"><?= $nSt['updated'] ?></div></div>
    <div class="stat"><div class="k">Awaiting driver</div><div class="v"><?= $nSt['awaiting'] ?></div></div>
    <div class="stat"><div class="k">Repaired</div><div class="v"><?= $nSt['repaired'] ?></div></div>
    <div class="stat"><div class="k">Closed</div><div class="v"><?= $nSt['closed'] ?></div></div>
    <div class="stat"><div class="k" title="Major defects that are still open or updated">Major, not repaired</div><div class="v<?= $nMajor ? ' flag' : '' ?>"><?= $nMajor ?></div></div>
    <div class="stat"><div class="k" title="The time the inspection service (Task 19) last checked in. It does this every 15 minutes.">Service last update</div><div class="v" style="font-size:12px"><?= $status ? h($fdate($status) . ' ' . $ftime($status)) : 'unknown' ?></div></div>
    <div class="stat"><div class="k" title="When the last inspection message was received. This can be hours old on a quiet night or weekend, so it does not show whether the service is working.">Last inspection received</div><div class="v" style="font-size:12px"><?= $fileDate ? h($fdate($fileDate) . ' ' . $ftime($fileDate)) : 'unknown' ?></div></div>
  </div>
<?php elseif ($tab === 'insp'): ?>
  <header id="reportHeader"><button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
    </button><form method="get" class="controls" id="f"><input type="hidden" name="tab" value="insp">
    <div class="control-group"><span class="control-group-label">Day</span><div class="control-group-row"><div class="date-range-box"><input type="date" class="date-input" name="day" value="<?= h($day) ?>"></div>
      <div class="seg"><button type="button" data-d="<?= h($today) ?>">Today</button><button type="button" data-d="<?= h(date('Y-m-d', strtotime('-1 day'))) ?>">Yesterday</button></div></div></div>
    <?= $drvSel(array_map(function ($r) use ($nm) { return $nm($r['DriverFirstName'], $r['DriverLastName']); }, $inspRows)) ?>
    <div class="control-group"><span class="control-group-label">Search</span><div class="control-group-row"><input type="text" id="fQ" class="text-input" placeholder="unit, driver, city"></div></div>
  </form></header>
<?php elseif ($tab === 'unit'): ?>
  <header id="reportHeader"><button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
    </button><form method="get" class="controls" id="f"><input type="hidden" name="tab" value="unit">
    <div class="control-group"><span class="control-group-label">Unit (as in Platform Science)</span><div class="control-group-row"><input type="text" name="unit" class="text-input" list="uList" value="<?= h($unit) ?>" placeholder="e.g. 2365" autocomplete="off"><button type="submit" class="pick-btn">Show</button></div></div>
    <datalist id="uList"><?php foreach ($units as $u): ?><option value="<?= h($u) ?>"><?php endforeach; ?></datalist>
  </form></header>
<?php else: ?>
  <header id="reportHeader"><button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
    </button><form method="get" class="controls" id="f"><input type="hidden" name="tab" value="drv">
    <div class="control-group"><span class="control-group-label">Date range</span><div class="control-group-row"><div class="date-range-box"><input type="date" class="date-input" name="from" value="<?= h($from) ?>"><span class="date-range-sep">to</span><input type="date" class="date-input" name="to" value="<?= h($to) ?>"></div></div></div>
    <div class="control-group"><span class="control-group-label">Show</span><div class="control-group-row"><select id="fShow" class="unit-select"><option value="">All driver days</option><option value="nopre">Post-trip but no pre-trip</option><option value="short">Very short inspections (under 1 min)</option></select></div></div>
    <?= $drvSel(array_map(function ($r) { return (string)$r['Driver']; }, $drv)) ?>
    <div class="control-group"><span class="control-group-label">Search</span><div class="control-group-row"><input type="text" id="fQ" class="text-input" placeholder="driver"></div></div>
  </form></header>
<?php endif; ?>
  <div class="body">
<?php if ($tab !== 'unit'): ?>
    <div class="table-search" id="grpBar"><div class="seg small" id="grpSeg"></div>
      <button type="button" class="small-btn" id="grpClear" hidden>No grouping</button>
      <button type="button" class="small-btn" id="grpAll" hidden>Expand all</button>
    </div>
<?php endif; ?>
    <div class="table-wrap">
<?php foreach (array_slice(array_unique($errors), 0, 3) as $e): ?><div class="load-error"><?= h($e) ?></div><?php endforeach; ?>
<?php if ($status && $ageMin !== null && $ageMin > 45): ?><div class="stale">The inspection service (Task 19) has not updated since <?= h($fdate($status) . ' ' . $ftime($status)) ?>. It checks in every 15 minutes, so it may have stopped; what is shown can be out of date. <span class="muted small">(Read from <?= h((string)$pick) ?>. TaskHeader times: <?= h(implode('; ', $diag)) ?>)</span></div><?php endif; ?>

<?php if ($tab === 'def'): ?>
    <style>
      #dTbl{width:100%;table-layout:fixed}
      #dTbl>thead>tr>th,#dTbl>tbody>tr.drow>td{padding-left:6px;padding-right:6px;overflow-wrap:anywhere}
      #dTbl>thead>tr>th{overflow-wrap:normal}
      #dTbl>thead>tr>th:nth-child(1){width:64px}   /* Unit */
      #dTbl>thead>tr>th:nth-child(2){width:112px}  /* Component */
      #dTbl>thead>tr>th:nth-child(3){width:66px}   /* Severity */
      #dTbl>thead>tr>th:nth-child(5){width:100px}  /* Status */
      #dTbl>thead>tr>th:nth-child(6){width:160px}  /* First reported */
      #dTbl>thead>tr>th:nth-child(7){width:64px}   /* Times reported */
      #dTbl>thead>tr>th:nth-child(8){width:54px}   /* Days open */
      #dTbl>thead>tr>th:nth-child(9){width:160px}  /* Last reported */
      #dTbl>thead>tr>th:nth-child(10){width:160px} /* Last repair update */
      #dTbl>thead>tr>th:nth-child(11){width:84px}  /* Repair order */
      #dTbl>thead>tr>th:nth-child(12){width:290px} /* With driver (TMW) */
      #dTbl>tbody>tr.drow>td.nw{white-space:normal}
      #dTbl>tbody>tr.drow>td:nth-child(1),#dTbl>tbody>tr.drow>td:nth-child(6),#dTbl>tbody>tr.drow>td:nth-child(9) div:first-of-type,#dTbl>tbody>tr.drow>td:nth-child(10) div:first-of-type{white-space:nowrap}
    </style>
    <table id="dTbl"><thead><tr><th class="l">Unit</th><th class="l">Component</th><th class="l">Severity</th><th class="l">Defect</th><th class="l">Status</th><th class="l" title="Who first reported it, when Platform Science says it was found, and the city of the first inspection we received">First reported</th><th class="n" title="How many inspections listed this defect">Times reported</th><th class="n">Days open</th><th class="l" title="Who last reported it (the latest inspection that listed it), and when">Last reported</th><th class="l">Last repair update</th><th class="l">Repair order</th><th class="l" title="Who has the unit in TMW right now: the driver on a leg that has started and not finished">With driver (TMW), else last known location</th></tr></thead><tbody>
    <?php foreach ($defects as $d): $maj = (int)$d['IsMajor']; ?>
      <tr class="row drow" data-g="<?= h(json_encode(['unit' => (string)$d['EquipmentID'], 'type' => ucfirst((string)$d['EquipmentType']), 'comp' => (string)$d['ComponentName'], 'driver' => $nm($d['ReportedByFirstName'], $d['ReportedByLastName']), 'status' => $STAGE[$stage($d)][0], 'city' => (string)($d['City'] ?: '—'), 'sev' => $maj ? 'Major' : 'Minor'])) ?>" data-maj1="<?= $maj ?>" data-st="<?= $stage($d) ?>" data-drv="<?= h($nm($d['ReportedByFirstName'], $d['ReportedByLastName'])) ?>" data-na="<?= (int)$d['IsOpen'] && (int)$d['RepairsNotConfirmed'] > 0 ? 1 : 0 ?>" data-type="<?= h(strtolower((string)$d['EquipmentType'])) ?>" data-maj="<?= $maj ?>" data-city="<?= h((string)$d['City']) ?>" data-q="<?= h(strtolower($d['EquipmentID'] . ' ' . $d['ComponentName'] . ' ' . $d['DefectDescription'] . ' ' . (($hx = $holderTxt($holder($d['EquipmentID'], $d['EquipmentType'], (string)($d['TMTUnitNumber'] ?? '')))) ? $hx['name'] . ' ' . $hx['id'] : ''))) ?>">
        <td class="nw"><b title="<?= h(ucfirst((string)$d['EquipmentType'])) ?>"><?= h($d['EquipmentID']) ?></b><?= $matchFlag($d['UnitMatch'] ?? '', $d['TMTUnitNumber'] ?? '') ?><?= (int)$d['InspectionReceived'] === 0 ? ' <span class="muted small" title="Only repair updates were received: the inspection is from before the service started">(repairs only)</span>' : '' ?></td>
        <td><?= h($d['ComponentName']) ?></td>
        <td class="nw" data-v="<?= $maj ?>"><?= $maj ? '<span class="major">&#9650; Major</span>' : 'Minor' ?></td>
        <td><?= h($d['DefectDescription']) ?><?= (int)$d['IsOpen'] && (int)$d['RepairsNotConfirmed'] > 0 ? '<div><span class="pill bad" title="Maintenance marked it repaired but a later inspection still listed it as active' . ($d['LastRepaired'] ? '; last marked repaired ' . h($fdate($d['LastRepaired'])) : '') . '">Marked repaired ' . (int)$d['RepairsNotConfirmed'] . '&times;, still reported</span></div>' : '' ?><?= trim((string)$d['InspectorComment']) !== '' ? '<div class="muted small">' . h($d['InspectorComment']) . '</div>' : '' ?></td>
        <td class="nw"><?= $stagePill($stage($d)) ?><?php $sk = $stage($d); if ($sk === 'repaired' && $d['ConfirmedHow']): ?><div class="muted small" title="How the repair was confirmed"><?= h($confirmText($d)) ?></div><?php elseif ($sk === 'updated' || $sk === 'awaiting'): ?><div class="muted small"><?= h($statusLbl($d['CurrentStatus'])) ?></div><?php endif; ?></td>
        <?php $fnd = $d['FoundAt'] ?: $d['FirstSeen']; ?><td class="nw" title="When Platform Science says the defect was found"><?= h($nm($d['ReportedByFirstName'], $d['ReportedByLastName'])) ?><div><?= h($fdate($fnd)) ?> <span class="muted"><?= h($ftime($fnd)) ?></span></div><?= $d['FirstCity'] ? '<div class="muted small">' . h($d['FirstCity']) . '</div>' : '' ?></td>
        <td class="n" data-v="<?= (int)$d['SeenOnInspections'] ?>"><?= (int)$d['SeenOnInspections'] ?></td>
        <?php $dop = $d['DaysOpen'] !== null && $d['DaysOpen'] !== '' ? (int)$d['DaysOpen'] : (int)$d['DaysSinceFirstSeen']; ?><td class="n" data-v="<?= $dop ?>"><?= $dop ?></td>
        <td class="nw"><?= h($nm($d['LastSeenByFirstName'], $d['LastSeenByLastName'])) ?><div><?= h($fdate($d['LastSeen'])) ?> <span class="muted"><?= h($ftime($d['LastSeen'])) ?></span></div><?= $d['City'] ? '<div class="muted small">' . h($d['City']) . '</div>' : '' ?></td>
        <td><?php if ($d['LastRepair']): ?><?= h($d['LastRepairUpdateBy']) ?><div><?= h($fdate($d['LastRepair'])) ?> <span class="muted"><?= h($ftime($d['LastRepair'])) ?></span></div><?= trim((string)$d['LastRepairComment']) !== '' ? '<div class="muted small">' . h($d['LastRepairComment']) . '</div>' : '' ?><?php else: ?><span class="muted">&mdash;</span><?php endif; ?></td>
        <td class="nw"><?= $ro($d['LastRepairOrder']) ?><?= $stage($d) === 'closed' ? '' : $otherWOs($d) ?></td>
        <td><?php if ($stage($d) === 'closed') { echo '<span class="muted" title="Closed defects do not need the current driver">&mdash;</span>'; } else { echo $locCell($d['EquipmentID'], $d['EquipmentType'], (string)($d['TMTUnitNumber'] ?? '')); } ?></td></tr>
      <tr class="det" hidden><td colspan="12">
        <div class="small" style="font-weight:700;color:var(--navy);margin-bottom:3px">Inspections that listed this defect</div>
        <table><thead><tr><th class="l">Date</th><th class="l">Time</th><th class="l">Inspection</th><th class="l">Driver</th><th class="l">City</th><th class="l">Status</th><th class="l">Comment</th><th class="l"></th></tr></thead><tbody>
        <?php foreach ($defList[$d['DefectID']] ?? [] as $l): ?>
          <tr><td class="inner nw"><?= h($fdate($l['Finished'])) ?></td><td class="inner nw"><?= h($ftime($l['Finished'])) ?></td><td class="inner nw"><?= h($MOMENT[$l['InspectionMoment']] ?? $l['InspectionMoment']) ?></td><td class="inner"><?= h($nm($l['DriverFirstName'], $l['DriverLastName'])) ?><?= $nli($l) ?><?= $tmwNote($l) ?></td><td class="inner"><?= h($l['City']) ?></td>
            <td class="inner nw"><?= $pill($l['Status']) ?></td><td class="inner"><?= h($l['Comment']) ?></td><td class="inner nw"><?= (int)$l['Rn'] === 1 ? '<span class="pill">First report</span>' : '' ?></td></tr>
        <?php endforeach; if (empty($defList[$d['DefectID']])): ?><tr><td class="inner muted" colspan="8">No inspection received for this defect: only repair updates arrived (the inspection is from before 2026-10-29).</td></tr><?php endif; ?></tbody></table>
        <div class="small" style="font-weight:700;color:var(--navy);margin:10px 0 3px">Repair updates</div>
        <?php $closedRow = ''; if ($stage($d) === 'closed' && $d['ConfirmedHow']) { $cw = $nm($d['ConfirmedByFirstName'] ?? '', $d['ConfirmedByLastName'] ?? ''); $closedRow = '<tr><td class="inner nw">' . h($fdate($d['ConfirmedAt'])) . '</td><td class="inner nw">' . h($ftime($d['ConfirmedAt'])) . '</td><td class="inner">' . ($cw !== '—' ? h($cw) : '') . '</td><td class="inner">' . ((string)$d['ConfirmedHow'] === 'Driver' || (string)$d['ConfirmedHow'] === 'Not listed' ? 'driver' : '') . '</td><td class="inner nw">' . $stagePill('closed') . '</td><td class="inner">' . h($confirmText($d, true)) . '</td><td class="inner"></td></tr>'; } ?>
        <?php if (empty($defEvt[$d['DefectID']]) && $closedRow !== ''): ?><table><thead><tr><th class="l">Date</th><th class="l">Time</th><th class="l">By</th><th class="l">Role</th><th class="l">Status</th><th class="l">Comment</th><th class="l">Repair order</th></tr></thead><tbody><?= $closedRow ?></tbody></table>
        <?php elseif (empty($defEvt[$d['DefectID']])): ?><span class="muted small">No repair updates yet.</span><?php else: ?>
        <?php $nSup = 0; foreach ($defEvt[$d['DefectID']] as $e) if ((int)$e['Superseded']) $nSup++; ?>
        <?php if ($nSup): ?><div class="small" style="margin:0 0 3px"><a href="#" class="supTgl" data-n="<?= $nSup ?>" onclick="event.stopPropagation();var t=this.closest('td'),on=!t.classList.contains('showsup');t.classList.toggle('showsup',on);t.querySelectorAll('tr.sup').forEach(function(r){r.hidden=!on});this.textContent=on?'Hide quick follow-ups':'Show all updates ('+this.dataset.n+' hidden)';return false">Show all updates (<?= $nSup ?> hidden)</a> <span class="muted">An update followed by another from the same person within 2 minutes is hidden.</span></div><?php endif; ?>
        <table><thead><tr><th class="l">Date</th><th class="l">Time</th><th class="l">By</th><th class="l">Role</th><th class="l">Status</th><th class="l">Comment</th><th class="l">Repair order</th></tr></thead><tbody>
        <?php foreach ($defEvt[$d['DefectID']] as $e): $sup = (int)$e['Superseded']; ?>
          <tr<?= $sup ? ' class="sup" hidden' : '' ?>><td class="inner nw"><?= h($fdate($e['Upd'])) ?></td><td class="inner nw"><?= h($ftime($e['Upd'])) ?><span class="muted small">:<?= h(substr((string)$e['Upd'], 17, 2)) ?></span></td><td class="inner"><?= h($e['UserName']) ?></td><td class="inner"><?= h($e['UserRole']) ?></td><td class="inner nw"><?= $pill($e['RepairStatus']) ?></td><td class="inner"><?= h($e['RepairComment']) ?></td><td class="inner nw"><?= $ro($e['RepairOrder']) ?></td></tr>
        <?php endforeach; ?><?= $closedRow ?></tbody></table><?php endif; ?></td></tr>
    <?php endforeach; if (!$defects): ?><tr><td colspan="12" class="muted">No defects.</td></tr><?php endif; ?>
    </tbody></table>

<?php elseif ($tab === 'insp'): ?>
    <p class="note"><?= count($inspRows) ?> inspection<?= count($inspRows) === 1 ? '' : 's' ?> on <?= h($fdate($day)) ?>. Click one to see its defects and their repair history.</p>
    <table id="iTbl"><thead><tr><th class="l">Date</th><th class="l">Time</th><th class="l">Unit</th><th class="l">Inspection</th><th class="l">Driver</th><th class="l">Safe</th><th class="n">Defects (major)</th><th class="l">City</th><th class="n">Took</th><th class="l" title="Who has the unit in TMW right now (not necessarily who had it when it was inspected)">With driver (TMW), else last known location</th></tr></thead><tbody>
    <?php foreach ($inspRows as $r): $id = $r['InspectionID']; $nd = (int)$r['NumberOfDefects']; $dn = $nm($r['DriverFirstName'], $r['DriverLastName']); ?>
      <tr class="row" data-nd="<?= $nd ?>" data-g="<?= h(json_encode(['unit' => (string)$r['EquipmentID'], 'type' => ucfirst((string)$r['EquipmentType']), 'moment' => (string)($MOMENT[$r['InspectionMoment']] ?? $r['InspectionMoment']), 'driver' => $dn, 'city' => (string)($r['City'] ?: '—'), 'safe' => $r['IsSafe'] === null ? '—' : ((int)$r['IsSafe'] ? 'Safe' : 'Not safe')])) ?>" data-id="<?= h($id) ?>" data-drv="<?= h($dn) ?>" data-q="<?= h(strtolower($r['EquipmentID'] . ' ' . $dn . ' ' . $r['City'])) ?>">
        <td class="nw"><?= h($fdate($r['Finished'])) ?></td><td class="nw"><?= h($ftime($r['Finished'])) ?></td>
        <td class="nw"><b title="<?= h(ucfirst((string)$r['EquipmentType'])) ?>"><?= h($r['EquipmentID']) ?></b><?= $matchFlag($r['UnitMatch'] ?? '', '') ?></td>
        <td class="nw"><?= h($MOMENT[$r['InspectionMoment']] ?? $r['InspectionMoment']) ?></td><td><?= h($dn) ?><?= $nli($r) ?><?= $tmwNote($r) ?></td>
        <td class="nw"><?= $r['IsSafe'] === null ? '' : ((int)$r['IsSafe'] ? '<span class="pill ok">Safe</span>' : '<span class="pill bad">Not safe</span>' . ((int)$r['NumberOfDefects'] === 0 ? ' <span class="muted" style="font-size:10.5px;" title="The driver marked this inspection not safe but no defect was recorded against it">no defect recorded</span>' : '')) ?></td>
        <td class="n"><?= $nd ?><?= (int)$r['NumberOfMajorDefects'] ? ' <span class="major">(' . (int)$r['NumberOfMajorDefects'] . ')</span>' : '' ?></td>
        <td><?= h($r['City']) ?></td><td class="n nw"><?= h($dur($r['DurationSeconds'])) ?></td>
        <td><?= $locCell($r['EquipmentID'], $r['EquipmentType'], (string)($r['TMTUnitNumber'] ?? '')) ?></td></tr>
      <tr class="det" hidden><td colspan="10">
        <?php $ds = $inspDef[$id] ?? []; if (!$ds): ?><span class="muted">No defects on this inspection.</span><?php else: ?>
        <table><thead><tr><th class="l">Component</th><th class="l">Defect</th><th class="l">Driver&rsquo;s comment</th><th class="l">Status</th><th class="l">Photo</th></tr></thead><tbody>
        <?php foreach ($ds as $d): ?>
          <tr><td class="inner"><?= (int)$d['IsMajor'] ? '<span class="major">&#9650;</span> ' : '' ?><?= h($d['ComponentName']) ?></td><td class="inner"><?= h($d['Description']) ?></td><td class="inner"><?= h($d['Comment']) ?></td><td class="inner nw"><?= $pill($d['Status']) ?></td>
            <td class="inner nw"><?= $d['FirstMediaURL'] ? '<a class="ul" href="' . h($d['FirstMediaURL']) . '" target="_blank" rel="noopener">Photo</a>' : '' ?></td></tr>
          <?php foreach ($inspRep[$id . '|' . $d['DefectID']] ?? [] as $rp): ?>
          <tr><td class="inner muted small" colspan="5" style="padding-left:28px">&#8627; <?= h($fdate($rp['Upd']) . ' ' . $ftime($rp['Upd'])) ?> &middot; <?= h($rp['RepairType']) ?><?= $rp['Status'] ? ' &middot; ' . h($statusLbl($rp['Status'])) : '' ?> &middot; <?= h($rp['UserName']) ?> (<?= h($rp['UserRole']) ?>)<?= trim((string)$rp['Comment']) !== '' ? ' &mdash; ' . h($rp['Comment']) : '' ?><?= $rp['RepairOrder'] ? ' &middot; RO ' . $ro($rp['RepairOrder']) : '' ?></td></tr>
          <?php endforeach; ?>
        <?php endforeach; ?></tbody></table><?php endif; ?></td></tr>
    <?php endforeach; if (!$inspRows): ?><tr><td colspan="10" class="muted">No inspections on this day.</td></tr><?php endif; ?>
    </tbody></table>

<?php elseif ($tab === 'unit'): ?>
  <?php if ($unit === ''): ?><div class="empty-state">Choose a unit above to see its inspections, defects and repair updates.</div>
  <?php else: ?>
    <?php $uType = $uInsp ? (string)$uInsp[0]['EquipmentType'] : ''; $uh2 = $locCell($unit, $uType, (string)($uTmt['TMTUnitNumber'] ?? '')); ?>
    <p style="margin:14px 0 0;font-size:13px"><span class="muted">With driver (TMW):</span> <?= $uh2 ?></p>
    <h3 style="font:700 14px 'Helvetica Neue',Arial,sans-serif;color:var(--navy);margin:14px 0 4px">Unit <?= h($unit) ?> &mdash; defects<?= $uTmt ? ' <span class="muted small" style="font-weight:400">TMT unit ' . h($uTmt['TMTUnitNumber']) . ($uTmt['UnitMatch'] === 'Check type' ? ' &middot; check type' : '') . '</span>' : '' ?></h3>
    <table><thead><tr><th class="l">Component</th><th class="l">Defect</th><th class="l">Status</th><th class="l">Reported</th><th class="l">By</th><th class="n">Seen on</th><th class="n">Days</th><th class="l">Last repair update</th><th class="l">RO</th></tr></thead><tbody>
    <?php foreach ($uDef as $d): ?><tr<?= (int)$d['IsOpen'] ? '' : ' class="muted"' ?>><td><?= (int)$d['IsMajor'] ? '<span class="major">&#9650;</span> ' : '' ?><?= h($d['ComponentName']) ?></td><td><?= h($d['DefectDescription']) ?></td><td class="nw"><?= $pill($d['CurrentStatus']) ?></td>
      <td class="nw"><?= h($fdate($d['FirstSeen']) . ' ' . $ftime($d['FirstSeen'])) ?></td><td class="nw"><?= h($nm($d['ReportedByFirstName'], $d['ReportedByLastName'])) ?></td><td class="n"><?= (int)$d['SeenOnInspections'] ?> insp.</td><td class="n"><?= (int)$d['DaysSinceFirstSeen'] ?></td>
      <td><?= $d['LastRepair'] ? h($fdate($d['LastRepair']) . ' ' . $ftime($d['LastRepair'])) . ' <span class="muted">by ' . h($d['LastRepairUpdateBy']) . '</span>' . (trim((string)$d['LastRepairComment']) !== '' ? '<div class="muted small">' . h($d['LastRepairComment']) . '</div>' : '') : '' ?></td><td class="nw"><?= $ro($d['LastRepairOrder']) ?></td></tr>
    <?php endforeach; if (!$uDef): ?><tr><td colspan="9" class="muted">No defects for this unit.</td></tr><?php endif; ?></tbody></table>
    <h3 style="font:700 14px 'Helvetica Neue',Arial,sans-serif;color:var(--navy);margin:18px 0 4px">Inspections</h3>
    <table><thead><tr><th class="l">Date</th><th class="l">Time</th><th class="l">Inspection</th><th class="l">Driver</th><th class="l">Safe</th><th class="n">Defects (major)</th><th class="l">City</th></tr></thead><tbody>
    <?php foreach ($uInsp as $r): ?><tr><td class="nw"><?= h($fdate($r['Finished'])) ?></td><td class="nw"><?= h($ftime($r['Finished'])) ?></td><td class="nw"><?= h($MOMENT[$r['InspectionMoment']] ?? $r['InspectionMoment']) ?></td><td><?= h($nm($r['DriverFirstName'], $r['DriverLastName'])) ?><?= $nli($r) ?></td>
      <td class="nw"><?= $r['IsSafe'] === null ? '' : ((int)$r['IsSafe'] ? '<span class="pill ok">Safe</span>' : '<span class="pill bad">Not safe</span>' . ((int)$r['NumberOfDefects'] === 0 ? ' <span class="muted" style="font-size:10.5px;" title="The driver marked this inspection not safe but no defect was recorded against it">no defect recorded</span>' : '')) ?></td><td class="n"><?= (int)$r['NumberOfDefects'] ?><?= (int)$r['NumberOfMajorDefects'] ? ' <span class="major">(' . (int)$r['NumberOfMajorDefects'] . ')</span>' : '' ?></td><td><?= h($r['City']) ?></td></tr>
    <?php endforeach; if (!$uInsp): ?><tr><td colspan="7" class="muted">No inspections for this unit. Unit numbers are as Platform Science has them (no T or TK).</td></tr><?php endif; ?></tbody></table>
    <h3 style="font:700 14px 'Helvetica Neue',Arial,sans-serif;color:var(--navy);margin:18px 0 4px">Repair updates</h3>
    <?php $nSupU = 0; foreach ($uEvt as $e) if ((int)$e['Superseded']) $nSupU++; ?>
    <?php if ($nSupU): ?><div class="small" style="margin:0 0 4px"><a href="#" data-n="<?= $nSupU ?>" onclick="var t=document.getElementById('uEvtTbl'),on=!t.classList.contains('showsup');t.classList.toggle('showsup',on);t.querySelectorAll('tr.sup').forEach(function(r){r.hidden=!on});this.textContent=on?'Hide quick follow-ups':'Show all updates ('+this.dataset.n+' hidden)';return false">Show all updates (<?= $nSupU ?> hidden)</a> <span class="muted">An update followed by another from the same person within 2 minutes is hidden.</span></div><?php endif; ?>
    <table id="uEvtTbl"><thead><tr><th class="l">Date</th><th class="l">Time</th><th class="l">Component</th><th class="l">Defect</th><th class="l">Status</th><th class="l">By</th><th class="l">Comment</th><th class="l">RO</th></tr></thead><tbody>
    <?php foreach ($uEvt as $e): $sup = (int)$e['Superseded']; ?><tr<?= $sup ? ' class="sup" hidden' : '' ?>><td class="nw"><?= h($fdate($e['Upd'])) ?></td><td class="nw"><?= h($ftime($e['Upd'])) ?><span class="muted small">:<?= h(substr((string)$e['Upd'], 17, 2)) ?></span></td><td><?= h($e['ComponentName']) ?></td><td><?= h($e['DefectName']) ?></td><td class="nw"><?= $pill($e['RepairStatus']) ?></td><td class="nw"><?= h($e['UserName']) ?> <span class="muted small"><?= h($e['UserRole']) ?></span></td><td><?= h($e['RepairComment']) ?></td><td class="nw"><?= $ro($e['RepairOrder']) ?></td></tr>
    <?php endforeach; if (!$uEvt): ?><tr><td colspan="8" class="muted">No repair updates for this unit.</td></tr><?php endif; ?></tbody></table>
  <?php endif; ?>

<?php else: ?>
    <p class="note">One row per driver per day. History starts 2026-10-29. Inspections with no driver name are grouped as &ldquo;&mdash;&rdquo;.</p>
    <table id="vTbl"><thead><tr><th class="l">Date</th><th class="l">Driver</th><th class="n">Pre-trip</th><th class="n">Inter-trip</th><th class="n">Post-trip</th><th class="n">Total</th><th class="n">Avg time</th><th class="n">Under 1 min</th><th class="n">Defects</th><th class="l">Check</th></tr></thead><tbody>
    <?php foreach ($drv as $r): $nopre = (int)$r['Post'] > 0 && (int)$r['Pre'] === 0; $drn = $r['Driver'] !== '' ? $r['Driver'] : '—'; ?>
      <tr data-tot="<?= (int)$r['Tot'] ?>" data-g="<?= h(json_encode(['driver' => $drn, 'date' => $fdate($r['D'])])) ?>" data-drv="<?= h($drn) ?>" data-nopre="<?= $nopre ? 1 : 0 ?>" data-short="<?= (int)$r['Short'] > 0 ? 1 : 0 ?>" data-q="<?= h(strtolower($drn)) ?>"><td class="nw"><?= h($fdate($r['D'])) ?></td><td><?= h($drn) ?></td>
        <td class="n"><?= (int)$r['Pre'] ?></td><td class="n"><?= (int)$r['Inter'] ?></td><td class="n"><?= (int)$r['Post'] ?></td><td class="n"><b><?= (int)$r['Tot'] ?></b></td>
        <td class="n nw"><?= h($dur($r['AvgSec'])) ?></td><td class="n<?= (int)$r['Short'] ? ' flag' : '' ?>"><?= (int)$r['Short'] ?: '' ?></td><td class="n"><?= (int)$r['Defects'] ?: '' ?></td>
        <td class="nw"><?= $nopre ? '<span class="pill warn">Post-trip, no pre-trip</span>' : '' ?></td></tr>
    <?php endforeach; if (!$drv): ?><tr><td colspan="10" class="muted">No inspections in these dates.</td></tr><?php endif; ?>
    </tbody></table>
<?php endif; ?>
  </div></div>
</div>
<script>
(function () {
  "use strict";
  var $ = function (i) { return document.getElementById(i); };
  var f = $('f'); if (f && f.elements.day) {
    f.elements.day.addEventListener('change', function () { f.submit(); });
    Array.prototype.forEach.call(f.querySelectorAll('.seg button[data-d]'), function (b) { b.addEventListener('click', function () { f.elements.day.value = b.dataset.d; f.submit(); }); });
  }
  if (f && f.elements.from) { var t = null; Array.prototype.forEach.call([f.elements.from, f.elements.to], function (el) { el.addEventListener('change', function () { clearTimeout(t); t = setTimeout(function () { if (f.elements.from.value && f.elements.to.value) f.submit(); }, 600); }); }); }
  // ---- filter-bar caret
  (function () {
    var header = $('reportHeader'), btn = $('filtersToggle'), KEY = 'maintenance-inspections-filters-collapsed';
    function set(c) { header.classList.toggle('collapsed', c); btn.title = c ? 'Show filters' : 'Hide filters'; btn.setAttribute('aria-label', btn.title); try { localStorage.setItem(KEY, c ? '1' : '0'); } catch (e) { } }
    btn.addEventListener('click', function () { set(!header.classList.contains('collapsed')); });
    try { if (localStorage.getItem(KEY) === '1') set(true); } catch (e) { }
  })();
  // ---- rows, filters and grouping (grouping starts collapsed; buttons add levels in the order clicked, click again to remove)
  var TAB = <?= json_encode($tab) ?>, tbl = $('dTbl') || $('iTbl') || $('vTbl');
  if (!tbl) return;
  var LEVELS = {
    def: [['type', 'Type'], ['unit', 'Unit'], ['driver', 'Driver'], ['sev', 'Severity'], ['status', 'Status']],
    insp: [['unit', 'Unit'], ['type', 'Type'], ['moment', 'Inspection'], ['driver', 'Driver'], ['city', 'City'], ['safe', 'Safe']],
    drv: [['driver', 'Driver'], ['date', 'Date']]
  }[TAB], levels = [], open = {}, body = tbl.tBodies[0], ncol = tbl.tHead.rows[0].cells.length;
  var items = Array.prototype.slice.call(body.querySelectorAll('tr[data-g]')).map(function (r) {
    var rows = [r]; if (r.nextElementSibling && r.nextElementSibling.classList.contains('det')) rows.push(r.nextElementSibling);
    return {r: r, rows: rows, g: JSON.parse(r.dataset.g)};
  });
  var empty = body.querySelector(':scope > tr:not([data-g]):not(.det)'); if (empty) empty = empty.cloneNode(true);
  function hay(r) {   // search what is shown on the row itself (not its expanded detail, which would match unrelated units), plus the data-q keywords
    if (r._h === undefined) { var x = r.nextElementSibling; r._h = ((r.dataset.q || '') + ' ' + r.textContent).toLowerCase().replace(/\s+/g, ' '); }
    return r._h;
  }
  function passes(r) {
    var d = r.dataset;
    if (TAB === 'def') { var ty = $('fType').value, mj = $('fMaj').value, st = $('fSt').value, ci = $('fCity').value, dv = $('fDrv').value, q = $('fQ').value.trim().toLowerCase(); return (!ty || d.type === ty) && (!mj || d.maj === mj) && (!st || (st === 'na' ? d.na === '1' : d.st === st)) && (!ci || d.city === ci) && (!dv || d.drv === dv) && (!q || hay(r).indexOf(q) >= 0); }
    if (TAB === 'insp') { var q2 = $('fQ').value.trim().toLowerCase(), dv2 = $('fDrv').value; return (!dv2 || d.drv === dv2) && (!q2 || hay(r).indexOf(q2) >= 0); }
    var dv3 = $('fDrv').value, sh = $('fShow').value, q3 = $('fQ').value.trim().toLowerCase();
    return (!dv3 || d.drv === dv3) && (!sh || (sh === 'nopre' && d.nopre === '1') || (sh === 'short' && d.short === '1')) && (!q3 || hay(r).indexOf(q3) >= 0);
  }
  function summary(list) {
    var n = list.length, a, t;
    if (TAB === 'def') { a = list.filter(function (x) { return x.r.dataset.maj1 === '1'; }).length; return n + ' defect' + (n === 1 ? '' : 's') + (a ? ', ' + a + ' major' : ''); }
    if (TAB === 'insp') { t = 0; list.forEach(function (x) { t += parseInt(x.r.dataset.nd, 10) || 0; }); return n + ' inspection' + (n === 1 ? '' : 's') + (t ? ', ' + t + ' defect' + (t === 1 ? '' : 's') : ''); }
    t = 0; list.forEach(function (x) { t += parseInt(x.r.dataset.tot, 10) || 0; }); return n + ' driver-day' + (n === 1 ? '' : 's') + ', ' + t + ' inspection' + (t === 1 ? '' : 's');
  }
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]; }); }
  function build(list, depth, path, out) {
    if (depth >= levels.length) { var kids = []; list.forEach(function (x) { x.rows.forEach(function (r) { out.push(r); kids.push(r); }); }); return kids; }
    var key = levels[depth], order = [], map = {}, direct = [];
    list.forEach(function (x) { var v = x.g[key] === undefined ? '—' : x.g[key]; if (!map[v]) { map[v] = []; order.push(v); } map[v].push(x); });
    order.forEach(function (v) {
      var p = path + '\u0001' + v, tr = document.createElement('tr'), isOpen = !!open[p];
      tr.className = 'grp'; tr.dataset.p = p; tr.innerHTML = '<td colspan="' + ncol + '" style="padding-left:' + (8 + depth * 22) + 'px"><span class="car">' + (isOpen ? '▾' : '▸') + '</span> ' + esc(v) + ' <span class="muted" style="font-weight:400">&middot; ' + summary(map[v]) + '</span></td>';
      out.push(tr); direct.push(tr); tr._kids = build(map[v], depth + 1, p, out);
    });
    return direct;
  }
  function vis() {   // collapsed groups hide everything under them
    Array.prototype.forEach.call(body.querySelectorAll('tr'), function (r) { r.classList.remove('gh'); });
    Array.prototype.forEach.call(body.querySelectorAll('tr.grp'), function (g) {
      var isOpen = !!open[g.dataset.p], hid = g.classList.contains('gh');
      (g._kids || []).forEach(function (k) { if (!isOpen || hid) k.classList.add('gh'); });
    });
  }
  function render() {
    var list = items.filter(function (x) { return passes(x.r); }), out = [];
    Array.prototype.slice.call(body.children).forEach(function (r) { body.removeChild(r); });
    if (!list.length) { if (empty) body.appendChild(empty); }
    else if (!levels.length) { list.forEach(function (x) { x.rows.forEach(function (r) { r.classList.remove('gh'); body.appendChild(r); }); }); }
    else { build(list, 0, '', out); out.forEach(function (r) { body.appendChild(r); }); vis(); }
    $('grpClear').hidden = !levels.length; $('grpAll').hidden = !levels.length;
    Array.prototype.forEach.call($('grpSeg').children, function (b) { var i = levels.indexOf(b.dataset.k), o = b.querySelector('.ord'); b.classList.toggle('active', i >= 0); if (o) o.textContent = i >= 0 ? i + 1 : ''; if (o) o.hidden = i < 0; });
  }
  $('grpSeg').innerHTML = LEVELS.map(function (l) { return '<button type="button" data-k="' + l[0] + '">' + l[1] + '<span class="ord" hidden></span></button>'; }).join('');
  $('grpSeg').addEventListener('click', function (e) { var b = e.target.closest('button'); if (!b) return; var i = levels.indexOf(b.dataset.k); if (i >= 0) levels.splice(i, 1); else levels.push(b.dataset.k); open = {}; render(); });
  $('grpClear').addEventListener('click', function () { levels = []; open = {}; render(); });
  $('grpAll').addEventListener('click', function () {
    var anyClosed = Array.prototype.some.call(body.querySelectorAll('tr.grp'), function (g) { return !open[g.dataset.p]; });
    Array.prototype.forEach.call(body.querySelectorAll('tr.grp'), function (g) { open[g.dataset.p] = anyClosed; }); render();
    $('grpAll').textContent = anyClosed ? 'Collapse all' : 'Expand all';
  });
  body.addEventListener('click', function (e) {
    var g = e.target.closest('tr.grp'); if (g) { open[g.dataset.p] = !open[g.dataset.p]; if (!open[g.dataset.p]) Object.keys(open).forEach(function (k) { if (k.indexOf(g.dataset.p + '\u0001') === 0) delete open[k]; }); render(); return; }
    var r = e.target.closest('tr.row'); if (r && !e.target.closest('a')) { var d = r.nextElementSibling; if (d && d.classList.contains('det')) d.hidden = !d.hidden; }
  });
  ['fType', 'fSt', 'fMaj', 'fCity', 'fDrv', 'fQ', 'fShow'].forEach(function (id) { var e = $(id); if (e) { e.addEventListener('input', render); e.addEventListener('change', render); } });
  // click a column heading to sort
  tbl.tHead.addEventListener('click', function (e) {
    var th = e.target.closest('th'); if (!th) return; var idx = th.cellIndex, num = th.classList.contains('n'), dir = (tbl.dataset.sc == idx && tbl.dataset.sd === 'asc') ? 'desc' : 'asc';
    function val(x) { var c = x.r.cells[idx], t = c ? (c.dataset.v !== undefined ? c.dataset.v : c.textContent.trim()) : ''; if (num) return parseFloat(String(t).replace(/[^0-9.\-]/g, '')) || 0;
      var m = /([A-Z][a-z]{2}) (\d{1,2}), (\d{4})(?:\s+(\d{1,2}:\d{2}))?/.exec(t);   // "Tue, Oct 20, 2026 07:15" sorts by date, not by weekday name
      if (m) { var mo = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'].indexOf(m[1]); if (mo >= 0) return m[3] + '-' + ('0' + (mo + 1)).slice(-2) + '-' + ('0' + m[2]).slice(-2) + ' ' + ('0' + (m[4] || '00:00')).slice(-5); }
      return t; }
    items.sort(function (a, b) { var x = val(a), y = val(b), r = num ? x - y : String(x).localeCompare(String(y), undefined, {numeric: true, sensitivity: 'base'}); return dir === 'asc' ? r : -r; });
    tbl.dataset.sc = idx; tbl.dataset.sd = dir; render();
  });
  render();
})();
</script>
<div id="woBack" aria-hidden="true"><div id="woBox" role="dialog" aria-modal="true"><h3><span id="woTitle">Repair order</span><button type="button" id="woX" aria-label="Close">&times;</button></h3><div id="woBody"></div></div></div>
<script>
(function () {
  var back = document.getElementById('woBack'), body = document.getElementById('woBody'), title = document.getElementById('woTitle');
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]; }); }
  function close() { back.classList.remove('open'); back.setAttribute('aria-hidden', 'true'); }
  function row(k, v) { return v === null || v === undefined || v === '' ? '' : '<dt>' + k + '</dt><dd>' + esc(v) + '</dd>'; }
  function show(d, wo) {
    if (!d.success) { body.innerHTML = '<p class="muted">' + esc(d.error || 'Could not load.') + '</p>'; return; }
    if (!d.found) { body.innerHTML = '<p class="muted">Repair order ' + esc(wo) + ' was not found in TMT. It may be mistyped, or not created yet.</p>'; return; }
    var w = d.wo; title.textContent = 'Repair order ' + w.wo + (w.status ? ' \u00b7 ' + w.status : '');
    var money = w.total === null ? '' : Number(w.total).toLocaleString('en-CA', {style: 'currency', currency: 'CAD'});
    var h = '<dl>' + row('Unit', w.unit + (w.utype ? ' (' + w.utype + ')' : '')) + row('Shop', w.shop) + row('Opened', w.opened) + row('Type', w.rotype) + row('Created by', w.createdBy) + row('Vendor', w.vendor)
      + row('Priority', w.priority) + row('Completed', w.completed ? w.completed + (w.completedBy ? ' by ' + w.completedBy : '') : '') + row('Make / model', [w.make, w.model, w.myear].filter(Boolean).join(' '))
      + row('Meter', w.reading !== null && w.reading !== '' ? Number(w.reading).toLocaleString() + (w.meter ? ' ' + w.meter : '') : '') + row('Location', w.loc) + row('PO', w.po) + row('Total', money) + '</dl>';
    if (!d.sections.length) h += '<p class="muted">No sections on this repair order.</p>';
    d.sections.forEach(function (s) {
      h += '<div class="sec"><b>Section ' + esc(s.sec) + '</b>' + (s.status ? ' <span class="pill">' + esc(s.status) + '</span>' : '') + (s.done ? ' <span class="muted small">done ' + esc(s.done) + '</span>' : '')
        + (s.complaint ? '<div>' + esc(s.complaint) + '</div>' : '') + ((s.code || s.reason) ? '<div class="muted small">' + esc([s.code, s.reason].filter(Boolean).join(' \u00b7 ')) + '</div>' : '')
        + (s.comment ? '<pre>' + esc(s.comment) + '</pre>' : '') + (s.modified ? '<div class="muted small">Changed ' + esc(s.modified) + (s.modBy ? ' by ' + esc(s.modBy) : '') + '</div>' : '') + '</div>';
    });
    body.innerHTML = h;
  }
  document.addEventListener('click', function (e) {
    var a = e.target.closest ? e.target.closest('a.ro') : null;
    if (!a) return;
    e.preventDefault(); e.stopPropagation();
    var wo = a.getAttribute('data-wo');
    title.textContent = 'Repair order ' + wo; body.innerHTML = '<p class="muted">Loading&hellip;</p>';
    back.classList.add('open'); back.setAttribute('aria-hidden', 'false');
    fetch('wo.php?wo=' + encodeURIComponent(wo), {credentials: 'same-origin'}).then(function (r) { if (r.status === 401) { body.innerHTML = '<p class="muted">Your session has expired. <a href="" onclick="location.reload(); return false;">Reload the page</a> to sign in again, then open the repair order.</p>'; return null; } return r.json().then(function (d) { show(d, wo); }); })
      .catch(function () { body.innerHTML = '<p class="muted">Could not load the repair order.</p>'; });
  }, true);
  document.getElementById('woX').addEventListener('click', close);
  back.addEventListener('click', function (e) { if (e.target === back) close(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
})();
</script>
</body>
</html>
