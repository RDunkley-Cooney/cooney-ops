<?php
/**
 * Open orders: orders still in TMW's pipeline (or any stage), grouped and filtered like the other Customer Summary pages.
 * dbo.OrdersReporting holds every CBS order since 2025-01-01 whatever its status ([Order Stage]: Open / Completed / Transferred /
 * No invoice / Cancelled). Open is the default. Amounts are what is on the order so far; stop times on orders not yet delivered
 * are TMW's planned times. Same header, date selections, customer picker, drill-down tree and Export to CSV as accessorials / unlinked.
 */
require __DIR__ . '/../includes/functions.php';
require_page_access('customer-summary');
require_page_access('cs-open');
require __DIR__ . '/lib.php';

$STAGES = ['In Yard', 'Open', 'Completed', 'Transferred', 'No invoice', 'Cancelled'];
$STATUS = ['AVL' => 'Available', 'PLN' => 'Planned', 'DSP' => 'Dispatched', 'STD' => 'Started', 'CMP' => 'Completed', 'CAN' => 'Cancelled'];
function op_date($s, $fallback) { $d = DateTime::createFromFormat('Y-m-d', (string)$s); return ($d && $d->format('Y-m-d') === $s) ? $s : $fallback; }
function op_day($v) {
    $s = trim((string)$v);
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m)) return "$m[1]-$m[2]-$m[3]";
    $t = strtotime(preg_replace('/:(AM|PM)$/i', ' $1', $s));
    return $t ? date('Y-m-d', $t) : $s;
}
function op_list($k) {
    $v = $_GET[$k] ?? []; if (!is_array($v)) $v = [$v];
    $out = []; foreach ($v as $x) { $x = trim((string)$x); if ($x !== '') $out[$x] = true; }
    return array_slice(array_keys($out), 0, 500);
}
// Delivery timing (started orders only). Assumptions, easy to change here:
const OP_AVG_MPH = 45;        // average moving speed incl. normal stops, miles per hour
const OP_ROAD_FACTOR = 1.25;  // GPS straight-line distance x this = road distance
const OP_AT_RISK_MIN = 60;    // under this many minutes of slack = At risk
const OP_PING_MAX_MIN = 180;  // a GPS ping older than this is not used
function op_miles($la1, $lo1, $la2, $lo2) {
    $r = 3958.8; $p1 = deg2rad($la1); $p2 = deg2rad($la2); $dp = $p2 - $p1; $dl = deg2rad($lo2 - $lo1);
    $a = sin($dp / 2) ** 2 + cos($p1) * cos($p2) * sin($dl / 2) ** 2;
    return 2 * $r * asin(min(1, sqrt($a)));
}
/** [last update time, minutes old by the database's own clock] of a Task table row, or null. The update column is found by name (updated / last run / last time). */
function op_task_age($pdo, int $n) {
    try {
        $r = $pdo->query("SELECT TOP 1 * FROM dbo.TaskHeader WHERE taskNumber = $n")->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        $best = null; $bestT = 0;   // the check-in is the newest time on the row (LastChecked, every 15 minutes); LastRunTime-type columns hold only the start of the day, and FileDate is when the last message came
        foreach ($r as $k => $v) { if ($v && preg_match('/^[A-Za-z0-9_]+$/', (string)$k) && preg_match('/updat|check|last|run|time|date/i', (string)$k) && !preg_match('/file|next|expect|creat/i', (string)$k) && ($t = strtotime((string)$v)) && $t > $bestT) { $best = $k; $bestT = $t; } }
        if ($best !== null) {
            $age = (int)$pdo->query("SELECT DATEDIFF(MINUTE, [$best], GETDATE()) FROM dbo.TaskHeader WHERE taskNumber = $n")->fetchColumn();
            return [date('Y-m-d H:i', $bestT), $age];
        }
    } catch (Throwable $e) {}
    return null;
}
function op_day2($v) { return substr(trim((string)$v), 0, 19); }
function op_unit($v) { $v = trim((string)$v); return (strlen($v) > 1 && strtoupper(substr($v, -1)) === 'T') ? substr($v, 0, -1) : $v; }
$thisYear = (int)date('Y');
$year = (string)($_GET['year'] ?? 'today');
if (!in_array($year, ['today', 'week', 'month', 'custom', 'all'], true) && !preg_match('/^20\d\d$/', $year)) $year = 'today';
$month = (string)($_GET['month'] ?? 'all');
if ($month !== 'all' && !(ctype_digit($month) && (int)$month >= 1 && (int)$month <= 12)) $month = 'all';
$quarter = (string)($_GET['quarter'] ?? 'all');
if (!in_array($quarter, ['all', 'Q1', 'Q2', 'Q3', 'Q4'], true)) $quarter = 'all';
$from = op_date($_GET['from'] ?? '', date('Y-m-01'));
$to = op_date($_GET['to'] ?? '', date('Y-m-d'));
$stage = (string)($_GET['stage'] ?? 'Open');
if ($stage !== 'all' && !in_array($stage, $STAGES, true)) $stage = 'Open';
$statusSel = array_values(array_filter(op_list('status'), function ($x) use ($STATUS) { return isset($STATUS[$x]); }));
$billTo = op_list('bill'); $optBill = [];
$export = ($_GET['export'] ?? '') === 'csv';

// Columns wanted, in display order => [label, kind]. Only those that exist on the table are read.
$want = [
    'Order Number' => ['Order', 's'], 'Order Stage' => ['Stage', 's'], 'Trailer' => ['Tank', 's'], 'Order Status' => ['Status', 's'], 'Bill To' => ['Bill to', 's'], 'BOL Number' => ['BOL', 's'], 'Pickup Number' => ['Pickup #', 's'], 'CommodityDescription' => ['Product', 's'],
    'Shipper' => ['Shipper', 's'], 'Shipper City' => ['From', 's'], 'Consignee' => ['Consignee', 's'], 'Consignee City' => ['To', 's'], 'Consignee Province' => ['Prov', 's'],
    'Delivery Date Only' => ['Delivery date', 'd'], 'Delivery DriverName' => ['Driver', 's'], 'Delivery Tractor' => ['Tractor', 's'],
    'Pickup DriverName' => ['Pickup driver', 's'], 'Pickup Tractor' => ['Pickup tractor', 's'],
    'Billed Miles' => ['Miles', 'n'], 'Total Weight' => ['Weight', 'n'],
];
$rows = []; $cols = []; $error = null; $cut = false; $timingNote = ''; $asOf = ''; $asStale = false; $staleNote = '';
try {
    $pdo = get_pdo();
    [$db, $schema, $name] = cs_split_table(cs_orders_table());
    $have = $pdo->query("SELECT COLUMN_NAME FROM " . ($db ? "[$db]." : '') . "INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = " . $pdo->quote($schema) . " AND TABLE_NAME = " . $pdo->quote($name))->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('Order Stage', $have, true)) throw new RuntimeException('[Order Stage] is not on the orders table yet');
    $hasBill = in_array('Bill To', $have, true);
    // Precut orders (no driver, tractor or trailer on any leg AND no pickup number, not finished) are not in the yard and not open: they get an asset later, so they are left out.
    // An order with a pickup number but no asset is an open order waiting to be assigned, even when the import marked it In Yard.
    $hasPU = in_array('Pickup Number', $have, true);
    $assetless = "NOT EXISTS (SELECT 1 FROM dbo.OrderLegs ax WHERE ax.[Order Number] = o.[Order Number] AND (ISNULL(LTRIM(RTRIM(ax.[Driver ID])), '') <> '' OR ISNULL(LTRIM(RTRIM(ax.[Tractor])), '') <> '' OR ISNULL(LTRIM(RTRIM(ax.[Trailer])), '') <> ''))";
    $precut = $hasPU ? "(o.[Order Stage] IN ('In Yard', 'Open') AND ISNULL(LTRIM(RTRIM(o.[Pickup Number])), '') = '' AND $assetless)" : '0 = 1';
    $stageExpr = $hasPU ? "CASE WHEN o.[Order Stage] = 'In Yard' AND ISNULL(LTRIM(RTRIM(o.[Pickup Number])), '') <> '' AND $assetless THEN 'Open' ELSE o.[Order Stage] END" : 'o.[Order Stage]';
    $sql = [];
    foreach ($want as $c => $meta) {
        if (!in_array($c, $have, true)) continue;
        $cols[$c] = $meta;
        if ($c === 'Order Stage') { $sql[] = "LTRIM(RTRIM(CAST(($stageExpr) AS nvarchar(120)))) AS [Order Stage]"; continue; }
        $sql[] = $meta[1] === 'd' ? "CONVERT(varchar(10), o.[$c], 120) AS [$c]" : ($meta[1] === 's' ? "LTRIM(RTRIM(CAST(o.[$c] AS nvarchar(120)))) AS [$c]" : "o.[$c]");
    }
    $p = []; $where = "NOT $precut";
    if ($stage !== 'all') { $where .= " AND ($stageExpr) = :stage"; $p[':stage'] = $stage; }
    if ($statusSel) { $ph = []; foreach ($statusSel as $i => $v) { $ph[] = ":st$i"; $p[":st$i"] = $v; } $where .= ' AND o.[Order Status] IN (' . implode(',', $ph) . ')'; }
    if (in_array($year, ['today', 'week', 'month'], true)) {   // delivery date today, this week (Monday to Sunday) or this month
        $from = $year === 'today' ? date('Y-m-d') : ($year === 'week' ? date('Y-m-d', strtotime('monday this week')) : date('Y-m-01'));
        $to = $year === 'today' ? date('Y-m-d') : ($year === 'week' ? date('Y-m-d', strtotime('sunday this week')) : date('Y-m-t'));
    }
    if ($year === 'custom' || in_array($year, ['today', 'week', 'month'], true)) { $where .= ' AND o.[Delivery Date Only] >= :f AND o.[Delivery Date Only] < DATEADD(day, 1, CAST(:t AS date))'; $p[':f'] = $from; $p[':t'] = $to; }
    else {
        if ($year !== 'all') { $where .= ' AND YEAR(o.[Delivery Date Only]) = :y'; $p[':y'] = (int)$year; }
        if ($month !== 'all') { $where .= ' AND MONTH(o.[Delivery Date Only]) = :m'; $p[':m'] = (int)$month; }
        if ($quarter !== 'all') { $where .= ' AND DATEPART(quarter, o.[Delivery Date Only]) = :q'; $p[':q'] = (int)substr($quarter, 1); }
    }
    if ($hasBill && $billTo) { $ph = []; foreach ($billTo as $i => $v) { $ph[] = ":b$i"; $p[":b$i"] = $v; } $where .= ' AND o.[Bill To] IN (' . implode(',', $ph) . ')'; }
    $lim = $export ? 50000 : 20001;
    $st = $pdo->prepare("SELECT TOP $lim " . implode(', ', $sql) . " FROM " . cs_orders_table() . " AS o WHERE $where ORDER BY o.[Delivery Date Only] DESC, o.[Order Number]");
    $st->execute($p);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$export && count($rows) > 20000) { $cut = true; array_pop($rows); }
    if ($hasBill && !$export) {
        try {
            $ob = $pdo->prepare("SELECT DISTINCT TOP 3000 LTRIM(RTRIM(o.[Bill To])) AS b FROM " . cs_orders_table() . " AS o WHERE o.[Bill To] IS NOT NULL AND NOT $precut" . ($stage !== 'all' ? " AND ($stageExpr) = :stage" : '') . " ORDER BY 1");
            $ob->execute($stage !== 'all' ? [':stage' => $stage] : []); $optBill = array_map('trim', $ob->fetchAll(PDO::FETCH_COLUMN));
        } catch (Throwable $e) {}
    }

    // ---- Appointment and On time? (rules from the Orders handoff of 2026-10-30), for every order shown, whatever its stage ----
    // The delivery is the order's last DRP stop ([Stop Seq] DESC). Appointment = [Appt Latest] (earliest = latest is a fixed time).
    // Stop done (DNE): the import's [Minutes Late] (<= 0 is on time, with that many minutes early). Not done: [Arrival] is TMW's planned
    // time; for a started order with a truck we use a live estimate instead (GPS ping not older than OP_PING_MAX_MIN plus road distance at
    // OP_AVG_MPH, else the pickup departure / leg start plus the leg's loaded miles). Never earlier than now. No appt only when [Appt Latest] is NULL.
    $timingNote = '';
    $tm = []; $yardTl = [];
    try {
        $now = strtotime((string)$pdo->query("SELECT CONVERT(varchar(19), GETDATE(), 120)")->fetchColumn());
        $sq = $pdo->prepare("SELECT LTRIM(RTRIM(CAST(o.[Order Number] AS varchar(30)))) AS Ord, LTRIM(RTRIM(CAST(o.[Order Status] AS varchar(10)))) AS OS, LTRIM(RTRIM(CAST(($stageExpr) AS varchar(20)))) AS ST, CASE WHEN $assetless THEN 1 ELSE 0 END AS NA,
                LTRIM(RTRIM(CAST(o.[Delivery Tractor] AS varchar(20)))) AS Tr, o.[Consignee Lat] AS CLa, o.[Consignee Long] AS CLo, o.[Billed Miles] AS BM,
                LTRIM(RTRIM(CAST(d.SS AS varchar(10)))) AS SS, CONVERT(varchar(19), d.AE, 120) AS AE, CONVERT(varchar(19), d.AL, 120) AS AL, CONVERT(varchar(19), d.Arr, 120) AS Arr,
                d.OT AS OT, d.ML AS ML, d.DLa AS DLa, d.DLo AS DLo,
                CONVERT(varchar(19), pu.Dep, 120) AS PuDep, CONVERT(varchar(19), l.LS, 120) AS LS, l.LM AS LM, LTRIM(RTRIM(CAST(l.LTr AS varchar(20)))) AS LTr
            FROM " . cs_orders_table() . " AS o
            OUTER APPLY (SELECT TOP 1 s.[Stop Status] AS SS, s.[Appt Earliest] AS AE, s.[Appt Latest] AS AL, s.[Arrival] AS Arr, s.[On Time] AS OT, s.[Minutes Late] AS ML, s.[Lat] AS DLa, s.[Long] AS DLo
                         FROM dbo.OrderStops s WHERE s.[Order Number] = o.[Order Number] AND s.[Stop Type] = 'DRP' ORDER BY s.[Stop Seq] DESC) d
            OUTER APPLY (SELECT MAX(s.[Departure]) AS Dep FROM dbo.OrderStops s WHERE s.[Order Number] = o.[Order Number] AND s.[Stop Type] = 'PUP' AND s.[Stop Status] = 'DNE') pu
            OUTER APPLY (SELECT TOP 1 x.[Leg Start] AS LS, x.[Loaded Miles] AS LM, x.[Tractor] AS LTr FROM dbo.OrderLegs x
                         WHERE x.[Order Number] = o.[Order Number] AND x.[Status] = 'STD' AND o.[Order Status] = 'STD' ORDER BY x.[Leg Start] DESC) l
            WHERE $where");
        $sq->execute($p);
        $recs = $sq->fetchAll(PDO::FETCH_ASSOC);
        $units = [];
        foreach ($recs as $t) { if ($t['OS'] !== 'STD' || $t['SS'] === 'DNE') continue; foreach ([$t['Tr'], $t['LTr']] as $u) { $u = op_unit($u); if ($u !== '' && preg_match('/^[A-Za-z0-9]{1,8}$/', $u)) $units[$u] = true; } }
        $ping = [];
        if ($units) {
            $in = []; foreach (array_keys($units) as $u) { $in[] = $pdo->quote($u); $in[] = $pdo->quote($u . 'T'); }
            $pr = $pdo->query("SELECT V, La, Lo, T FROM (
                    SELECT LTRIM(RTRIM(g.VehicleNumber)) AS V, g.Latitude AS La, g.Longitude AS Lo, CONVERT(varchar(19), g.GPSDateTime, 120) AS T,
                           ROW_NUMBER() OVER (PARTITION BY LTRIM(RTRIM(g.VehicleNumber)) ORDER BY g.GPSDateTime DESC) AS rn
                    FROM dbo.vGPSPosition g WHERE g.VehicleNumber IN (" . implode(',', $in) . ") AND g.GPSDateTime >= DATEADD(MINUTE, -" . OP_PING_MAX_MIN . ", GETDATE()) AND g.Latitude IS NOT NULL AND g.Longitude IS NOT NULL) x
                WHERE rn = 1")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($pr as $g) { $u = op_unit($g['V']); if (!isset($ping[$u]) || $g['T'] > $ping[$u]['T']) $ping[$u] = $g; }
        }
        // In Yard orders: where the tank is, from the first leg flagged In Yard (its start company is the Cooney location), else blank
        $yard = [];
        try {
            $yq = $pdo->prepare("SELECT LTRIM(RTRIM(CAST(o.[Order Number] AS varchar(30)))) AS Ord, LTRIM(RTRIM(CAST(l.Co AS nvarchar(100)))) AS Co, LTRIM(RTRIM(CAST(l.Pr AS varchar(10)))) AS Pr, LTRIM(RTRIM(CAST(l.Tl AS varchar(20)))) AS Tl
                FROM " . cs_orders_table() . " AS o
                OUTER APPLY (SELECT TOP 1 x.[Start Company] AS Co, x.[Start Province] AS Pr, x.[Trailer] AS Tl FROM dbo.OrderLegs x WHERE x.[Order Number] = o.[Order Number] AND x.[In Yard] = 1 ORDER BY x.[Leg Number]) l
                WHERE $where AND ($stageExpr) = 'In Yard'");
            $yq->execute($p);
            foreach ($yq->fetchAll(PDO::FETCH_ASSOC) as $y) { $yardTl[trim((string)$y['Ord'])] = trim((string)$y['Tl']); $yard[trim((string)$y['Ord'])] = trim((string)$y['Co']) !== '' ? trim((string)$y['Co']) . (trim((string)$y['Pr']) !== '' ? ', ' . trim((string)$y['Pr']) : '') : ''; }
        } catch (Throwable $e) { error_log('customer-summary/open.php yard: ' . $e->getMessage()); }
        $fmt = function ($ts) use ($now) { return date('Y-m-d', $ts) === date('Y-m-d', $now) ? date('H:i', $ts) : date('M j H:i', $ts); };
        foreach ($recs as $t) {
            $ord = trim((string)$t['Ord']);
            if ($t['OS'] === 'CAN' || ($t['SS'] === null && $t['AL'] === null && $t['Arr'] === null)) continue;   // cancelled, or no delivery stop on file
            if ($t['ST'] === 'In Yard') {   // not planned yet: its 23:59 placeholder times mean nothing, so no ETA, slack or late flag
                $tm[$ord] = ['Timing' => 'In Yard', 'Appt' => '', 'Arrival / ETA' => '', 'Slack (min)' => null, 'Basis' => 'Not planned yet', 'Yard' => $yard[$ord] ?? ''];
                continue;
            }
            $al = $t['AL'] ?: null; $ae = $t['AE'] ?: null; $done = $t['SS'] === 'DNE';
            if ((int)$t['NA'] === 1 && !$done && $t['OS'] !== 'CMP') {   // has a pickup number but no driver, tractor or trailer yet: waiting to be assigned
                $apptTxt0 = !$al ? 'No appt' : ($ae && $ae === $al ? date('M j H:i', strtotime($al)) : (($ae ? date('M j H:i', strtotime($ae)) . ' – ' : 'by ') . date('M j H:i', strtotime($al))));
                $tm[$ord] = ['Timing' => 'Awaiting asset', 'Appt' => $apptTxt0, 'Arrival / ETA' => '', 'Slack (min)' => null, 'Basis' => 'Pickup number, no truck, driver or trailer yet', 'Yard' => ''];
                continue;
            }
            if (!$al) $apptTxt = 'No appt';
            elseif ($ae && $ae === $al) $apptTxt = $fmt(strtotime($al));
            else $apptTxt = ($ae ? $fmt(strtotime($ae)) . ' – ' : 'by ') . $fmt(strtotime($al));
            $eta = null; $basis = ''; $slack = null; $status = '';
            if ($done) {
                $eta = $t['Arr'] ? strtotime($t['Arr']) : null;
                if (!$al) { $status = 'No appt'; $basis = 'Delivered'; }
                else {
                    $ml = $t['ML'] !== null ? (int)$t['ML'] : (($t['OT'] !== null && (int)$t['OT'] === 1) ? 0 : ($eta ? (int)round(($eta - strtotime($al)) / 60) : null));
                    if ($ml === null) { $status = 'No estimate'; $basis = 'Delivered'; }
                    elseif ($ml <= 0) { $status = 'On time'; $slack = -$ml; $basis = 'Delivered: on time' . ($ml < 0 ? ', ' . (-$ml) . ' min early' : ''); }
                    else { $status = 'Late'; $slack = -$ml; $basis = 'Delivered: late, ' . $ml . ' min'; }
                }
            } else {
                $u = op_unit($t['Tr'] !== '' ? $t['Tr'] : $t['LTr']);
                $dla = $t['DLa'] !== null && (float)$t['DLa'] != 0 ? (float)$t['DLa'] : ($t['CLa'] !== null && (float)$t['CLa'] != 0 ? (float)$t['CLa'] : null);
                $dlo = $t['DLo'] !== null && (float)$t['DLo'] != 0 ? (float)$t['DLo'] : ($t['CLo'] !== null && (float)$t['CLo'] != 0 ? (float)$t['CLo'] : null);
                if ($t['OS'] === 'STD' && isset($ping[$u]) && $dla !== null && $dlo !== null) {
                    $mi = op_miles((float)$ping[$u]['La'], (float)$ping[$u]['Lo'], $dla, $dlo) * OP_ROAD_FACTOR;
                    $pt = strtotime($ping[$u]['T']);
                    $eta = $pt + (int)round($mi / OP_AVG_MPH * 3600);
                    $basis = 'GPS ' . max(0, (int)round(($now - $pt) / 60)) . ' min ago, ' . (int)round($mi) . ' mi to go';
                } elseif ($t['OS'] === 'STD' && ($t['PuDep'] || $t['LS']) && (((float)$t['LM'] > 0) || ((float)$t['BM'] > 0))) {
                    $lm = (float)$t['LM'] > 0 ? (float)$t['LM'] : (float)$t['BM'];   // the leg's loaded miles, else the order's billed miles
                    $from = strtotime($t['PuDep'] ?: $t['LS']);
                    $eta = $from + (int)round($lm / OP_AVG_MPH * 3600);
                    $basis = ($t['PuDep'] ? 'Left pickup ' : 'Started ') . date('M j H:i', $from) . ', ' . (int)round($lm) . ' mi' . ((float)$t['LM'] > 0 ? '' : ' (billed)');
                } elseif ($t['Arr'] && substr($t['Arr'], 11, 5) !== '23:59') {   // 23:59 is TMW's "not planned" placeholder, not a real arrival time
                    $eta = strtotime($t['Arr']);
                    $basis = ($t['OS'] === 'STD' ? 'TMW planned arrival' : 'TMW planned arrival (not started)');
                }
                if ($eta !== null && $eta < $now && strpos($basis, 'planned') === false) $eta = $now;   // an estimate is never in the past
                $slack = ($eta !== null && $al) ? (int)round((strtotime($al) - $eta) / 60) : null;
                if (!$al) $status = 'No appt';
                elseif ($eta === null) $status = 'No estimate';
                elseif ($slack < 0) $status = 'Late';
                elseif ($slack < OP_AT_RISK_MIN) $status = 'At risk';
                else $status = 'On time';
            }
            $tm[$ord] = ['Timing' => $status, 'Appt' => $apptTxt, 'Arrival / ETA' => $eta !== null ? date('Y-m-d H:i:s', $eta) : '', 'Slack (min)' => $slack, 'Basis' => $basis, 'Yard' => ''];
        }
    } catch (Throwable $e) {
        error_log('customer-summary/open.php timing: ' . $e->getMessage());
        $timingNote = 'Delivery timing could not be worked out (' . safe_err($e) . ').';
    }
    // Data as of: the latest of Task 26 (quick refresh, every 15 minutes) and Task 17 (daily full reload). Task 26 not updated for 45 minutes = stopped.
    $t26 = op_task_age($pdo, 26); $t17 = op_task_age($pdo, 17);
    $best = null; foreach ([$t26, $t17] as $tt) if ($tt && ($best === null || $tt[1] < $best[1])) $best = $tt;
    if ($best) $asOf = $best[0];
    if ($t26 && $t26[1] > 45) { $asStale = true; $staleNote = 'The quick refresh of live orders (Task 26) has not updated since ' . $t26[0] . ', so open orders may be out of date.'; }
    foreach ($rows as &$rt) { if (($rt['Order Stage'] ?? '') === 'In Yard' && trim((string)($rt['Trailer'] ?? '')) === '' && !empty($yardTl[trim((string)($rt['Order Number'] ?? ''))])) $rt['Trailer'] = $yardTl[trim((string)$rt['Order Number'])]; }   // the tank from the In Yard leg when the order row has none
    unset($rt);
    $vcols = ['Timing' => ['On time?', 's'], 'Appt' => ['Delivery appt', 's'], 'Arrival / ETA' => ['Arrival / ETA', 't'], 'Slack (min)' => ['Slack (min)', 'n'], 'Basis' => ['Basis', 's'], 'Yard' => ['Tank location', 's']];
    $newCols = [];
    foreach ($cols as $c => $m) { $newCols[$c] = $m; if ($c === 'Order Status') foreach ($vcols as $vk => $vm) $newCols[$vk] = $vm; }
    if (!isset($cols['Order Status'])) $newCols += $vcols;
    $cols = $newCols;
    foreach ($rows as &$rw) {
        $o = trim((string)($rw['Order Number'] ?? ''));
        $v = $tm[$o] ?? ['Timing' => '', 'Appt' => '', 'Arrival / ETA' => '', 'Slack (min)' => null, 'Basis' => '', 'Yard' => ''];
        foreach ($v as $k => $x) $rw[$k] = $x;
    }
    unset($rw);
} catch (Throwable $e) {
    error_log('customer-summary/open.php: ' . $e->getMessage());
    $error = 'Could not read the orders table. The Orders refresh that adds [Order Stage] (2026-10-30) may not be deployed yet, or report_ro lacks SELECT.';
}
if ($export && !$error) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="open_orders_' . date('Ymd') . '.csv"');
    $o = fopen('php://output', 'w');
    fputcsv($o, array_map(function ($m) { return $m[0]; }, array_values($cols)));
    foreach ($rows as $r) { $line = []; foreach ($cols as $c => $m) $line[] = $m[1] === 'd' ? op_day($r[$c]) : $r[$c]; fputcsv($o, $line); }
    fclose($o); exit;
}
$data = []; $revIdx = null; $i = 0;
$meta = []; foreach ($cols as $c => $m) { $m2 = ['k' => $c, 'l' => $m[0], 't' => $m[1]]; if ($c === 'Yard') $m2['h'] = 1; $meta[] = $m2; }
foreach ($rows as $r) { $line = []; foreach ($cols as $c => $m) { $v = $r[$c]; $line[] = $m[1] === 'd' ? op_day($v) : (($m[1] === 'n' || $m[1] === 'm') ? ($v === null ? null : (float)$v) : (string)$v); } $data[] = $line; }
$jsonFlags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$cur = ['year' => $year, 'month' => $month, 'quarter' => $quarter, 'from' => $from, 'to' => $to, 'stage' => $stage, 'status' => $statusSel, 'bill' => $billTo];
$qs = function (array $o = []) use ($cur) { return '?' . http_build_query(array_merge($cur, $o)); };
$monthNames = [1 => 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Open Orders</title>
<style>
  :root{
    --navy:#12233d; --navy2:#1c3457; --paper:#f6f4ee; --ink:#1b2430; --muted:#6b7686;
    --amber:#e8964a; --amber2:#c9762c; --line:#dedad0; --green:#3f8f5f; --red:#c1443f;
  }
  *{box-sizing:border-box;}
  html,body{height:100%; margin:0;}
  body{background:var(--paper); color:var(--ink); font-family:'Helvetica Neue',Arial,sans-serif; display:flex; flex-direction:column;}
  .topbar{
    background:#17212B; color:#fff; padding:10.5px 24px; flex-shrink:0;
    display:flex; align-items:baseline; gap:16px;
    font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
  }
  .topbar-home{ color:#fff; text-decoration:none; font-weight:600; letter-spacing:.01em; }
  .topbar .breadcrumb{ color:#C7D2DB; font-size:13px; }
  .topbar .breadcrumb a{ color:#C7D2DB; text-decoration:none; }
  .topbar .breadcrumb a:hover{ text-decoration:underline; }
  header{
    padding:14px 52px 12px 20px; background:var(--navy); color:#f2ede1; position:relative; flex-shrink:0;
    display:flex; flex-direction:column; align-items:stretch; gap:10px; border-bottom:3px solid var(--amber);
  }
  header.collapsed{padding-top:10px; padding-bottom:10px;}
  header.collapsed .controls{display:none;}
  .filters-toggle{
    position:absolute; top:50%; right:14px; transform:translateY(-50%); width:26px; height:26px; padding:0;
    background:rgba(255,255,255,.08); border:1px solid #33507a; border-radius:6px; color:#d8dee8; cursor:pointer;
    display:flex; align-items:center; justify-content:center;
  }
  .filters-toggle:hover{background:rgba(255,255,255,.16);}
  .filters-toggle svg{width:13px; height:13px; transition:transform .15s ease;}
  header.collapsed .filters-toggle svg{transform:rotate(180deg);}
  header .title-block{display:flex; flex-direction:column; gap:2px;}
  header h1{margin:0; font-size:18px; letter-spacing:.03em; font-weight:600; font-family:'Iowan Old Style','Georgia',serif;}
  header .sub{font-size:11.5px; color:#c8cfdb; letter-spacing:.02em;}
  .controls{display:flex; gap:8px; flex-wrap:wrap; align-items:stretch; font-size:12.5px;}
  .control-group{
    display:flex; flex-direction:column; align-items:center; gap:5px; padding:6px 10px;
    border:1px solid #33507a; border-radius:8px; background:rgba(28,52,87,.35);
  }
  .control-group-label{font-size:9px; text-transform:uppercase; letter-spacing:.07em; color:#9aa5bb; white-space:nowrap; text-align:center;}
  .control-group-row{display:flex; align-items:center; gap:8px; flex-wrap:wrap; justify-content:center;}
  .seg{display:flex; border:1px solid #33507a; border-radius:6px; overflow:hidden;}
  .seg button{
    background:var(--navy2); color:#d8dee8; border:none; padding:6px 12px; font-size:11.5px; cursor:pointer;
    letter-spacing:.02em; font-family:inherit; border-right:1px solid #33507a;
  }
  .seg button:last-child{border-right:none;}
  .seg button.active{background:var(--amber); color:#241300; font-weight:700;}
  .seg button:hover:not(.active){background:#243f66;}
  .month-select{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px;
    padding:6px 10px; font-size:11.5px; font-family:inherit; cursor:pointer;
  }
  .month-select:focus{outline:2px solid var(--amber);}
  .date-range-box{display:flex; align-items:center; gap:6px; background:var(--navy2); border:1px solid #33507a; border-radius:6px; padding:5px 8px;}
  .date-input{background:#0e1a2e; color:#f2ede1; border:1px solid #33507a; border-radius:5px; padding:4px 6px; font-size:11px; font-family:inherit; color-scheme:dark;}
  .date-range-sep{color:#9aa5bb; font-size:10.5px;}
  .toggle-chip{display:flex; align-items:center; gap:6px; background:var(--navy2); border:1px solid #33507a; border-radius:6px; padding:6px 12px; font-size:11.5px; color:#d8dee8; cursor:pointer; font-family:inherit;}
  .toggle-chip:hover{border-color:var(--amber);}
  .toggle-chip.active{background:var(--green); border-color:#2c6e46; color:#eafff0; font-weight:700;}
  .pick-btn{background:var(--amber); color:#241300; border:none; border-radius:6px; padding:6px 14px; font-size:11.5px; font-weight:700; cursor:pointer; font-family:inherit;}
  .pick-btn:hover{background:var(--amber2);}
  .reset-link{color:var(--amber); font-size:9px; text-transform:uppercase; letter-spacing:.05em; text-decoration:underline; background:none; border:none; cursor:pointer; font-family:inherit; padding:0;}
  .columns-btn{
    background:var(--navy2); border:1px solid #33507a; border-radius:6px; padding:6px 12px;
    font-size:11.5px; font-family:inherit; cursor:pointer; color:#d8dee8; white-space:nowrap;
  }
  .columns-btn:hover{border-color:var(--amber);}
  .columns-filter{position:relative;}
  .columns-panel{
    display:none; position:absolute; top:calc(100% + 4px); left:0; z-index:2000;
    background:#fff; border:1px solid var(--line); border-radius:8px; box-shadow:0 6px 18px rgba(18,35,61,.15);
    padding:8px; min-width:190px; max-width:420px; width:max-content; text-align:left; max-height:320px; overflow-y:auto; overflow-x:hidden; color:var(--ink);
  }
  .columns-panel.open{display:block;}
  .columns-panel-actions{display:flex; gap:8px; margin-bottom:6px; padding-bottom:6px; border-bottom:1px solid var(--line);}
  .columns-panel-actions button{background:none; border:none; color:var(--navy); font-size:10.5px; font-weight:700; cursor:pointer; text-decoration:underline; padding:2px 4px; font-family:inherit;}
  .columns-option{display:flex; flex-direction:row; align-items:center; justify-content:flex-start; gap:7px; padding:4px 2px; font-size:11.5px; border-radius:5px; cursor:pointer; text-align:left; color:var(--ink); width:100%;}
  .columns-option:hover{background:#faf8f2;}
  .columns-option input{margin:0; flex-shrink:0; width:14px; height:14px;}

  .stat-bar{display:flex; flex-wrap:wrap; gap:0; background:#efece2; border-bottom:1px solid var(--line); flex-shrink:0;}
  .stat{padding:6.75px 18px; border-right:1px solid var(--line); flex-shrink:0; min-width:120px;}
  .stat .k{font-size:9.5px; text-transform:uppercase; letter-spacing:.07em; color:var(--muted);}
  .stat .v{font-size:16px; font-weight:700; color:var(--navy); font-family:'Iowan Old Style',Georgia,serif;}
  .stat .v small{font-size:11px; font-weight:400; color:var(--muted); font-family:'Helvetica Neue',Arial,sans-serif;}
  .chips{padding:8px 18px; background:#fff; border-bottom:1px solid var(--line); font-size:11.5px; color:var(--muted); flex-shrink:0;}
  .chip{display:inline-block; background:#efece2; border:1px solid var(--line); border-radius:12px; padding:2px 10px; margin-right:8px; color:var(--ink);}
  .chip a{color:var(--amber2); text-decoration:none; font-weight:700;}
  .main{flex:1; overflow:auto; background:#fff; min-height:0;}
  .grid{display:grid; grid-template-columns:1fr 1fr; gap:0; border-bottom:1px solid var(--line);}
  .grid > div{border-right:1px solid var(--line); min-width:0;} .grid > div:last-child{border-right:0;}
  @media(max-width:900px){.grid{grid-template-columns:1fr;} .grid > div{border-right:0;}}
  .sec-h{margin:0; padding:10px 18px; background:#f6f4ee; border-bottom:1px solid var(--line); font-size:10.5px; text-transform:uppercase; letter-spacing:.05em; color:var(--navy); font-weight:700; display:flex; justify-content:space-between; align-items:center;}
  .sec-h a{color:var(--navy); text-transform:none; letter-spacing:0; font-weight:600; font-size:11.5px;}
  .tools{display:flex; gap:10px; align-items:center; flex-wrap:wrap; padding:10px 18px; background:#fff; border-bottom:1px solid var(--line);}
  .tools .seg button{padding:7px 14px;}
  .trail{flex:1; color:var(--muted); font-size:11.5px; letter-spacing:.02em;}
  th.srt{cursor:pointer; user-select:none;} th.srt:hover{background:#efece2;}
  th.srt.sorted.asc::after{content:' \25b4'; color:var(--amber2);} th.srt.sorted.desc::after{content:' \25be'; color:var(--amber2);}
  .dsc{color:var(--muted); font-size:11.5px; margin-left:6px;}
  table.lvl{table-layout:auto;} td.dcell table.lvl td:first-child{padding-left:14px;}
  .tool-btn{background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px; padding:7px 14px; font-size:11.5px; text-decoration:none; white-space:nowrap;}
  .tool-btn:hover{border-color:var(--amber);}
  tr.grow{cursor:pointer;} .rcaret{display:inline-block; width:14px; color:var(--amber2); transition:transform .15s ease;}
  tr.grow.open .rcaret{transform:rotate(90deg);}
  td.dcell{padding:0 0 0 28px; background:#faf8f2; text-align:left; white-space:normal;}
  table.inner{font-size:12px;} table.inner th{background:#efece2;}
  .dnone{padding:10px 14px; color:var(--muted); font-size:11.5px;}
  table{width:100%; border-collapse:collapse; font-size:12.5px;}
  th{text-align:right; padding:8px 12px; background:#f6f4ee; color:var(--navy); font-size:10.5px; text-transform:uppercase; letter-spacing:.03em; font-weight:700; border-bottom:1px solid var(--line);}
  th.l, td.l{text-align:left;}
  td{padding:7px 12px; border-top:1px solid var(--line); text-align:right; white-space:nowrap;}
  td.l{white-space:normal;}
  tr:hover td{background:#faf8f2;}
  .neg{color:var(--red);}
  a.nm{color:var(--navy); font-weight:600; text-decoration:none;} a.nm:hover{text-decoration:underline;}
  .bar{height:10px; background:var(--amber); border-radius:2px; min-width:1px;} td.barcell{width:30%; text-align:left;}
  .empty-state{text-align:center; padding:60px 20px; color:var(--muted); font-size:13px;}
  .err{padding:10px 18px; background:#fbeed9; color:#5a3b12; border-bottom:1px solid var(--line); font-size:12px;}
  .note{padding:10px 18px; color:var(--muted); font-size:11.5px; margin:0;}
  .tmp{display:inline-block; padding:1px 9px; border-radius:10px; font-size:11px; font-weight:700; background:#efece2; color:#5b6472; border:1px solid var(--line); white-space:nowrap;}
  .tmp.Awaitingasset{background:#e6edf9; color:#2a4a85; border-color:#b3c5e6;} .tmp.Late{background:#fbeae8; color:#a8332e; border-color:#e6b4b0;} .tmp.Atrisk{background:#fdeccf; color:#8a5200; border-color:#e8c27c;} .tmp.Ontime{background:#e3f2e8; color:#2c6e46; border-color:#a9d3b9;}
</style>
</head>
<body>
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><a href="./">Customer Summary</a> &rsaquo; Open Orders</nav>
  </div>
  <form method="get" id="f" style="display:contents;">
  <header id="reportHeader">
    <button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
    </button>
    <div class="controls">
      <?php if (!empty($hasBill)): ?>
      <div class="control-group">
        <div style="display:flex; align-items:center; justify-content:space-between; width:100%; gap:8px;">
          <span class="control-group-label">Customer Selections</span>
          <a class="reset-link" href="open.php">Reset</a>
        </div>
        <div class="control-group-row">
          <div class="columns-filter" data-label="Bill To">
            <button type="button" class="columns-btn">Bill To: All &#9662;</button>
            <div class="columns-panel">
              <div class="columns-panel-actions"><button type="button" data-act="all">Select all</button><button type="button" data-act="none">Clear</button></div>
              <?php foreach ($optBill as $o): ?>
                <label class="columns-option"><input type="checkbox" name="bill[]" value="<?= h($o) ?>" <?= in_array($o, $billTo, true) ? 'checked' : '' ?>><span><?= h($o) ?></span></label>
              <?php endforeach; ?>
              <?php foreach ($billTo as $o) if (!in_array($o, $optBill, true)): ?>
                <label class="columns-option"><input type="checkbox" name="bill[]" value="<?= h($o) ?>" checked><span><?= h($o) ?></span></label>
              <?php endif; ?>
            </div>
          </div>
          <div class="columns-filter" data-label="Status">
            <button type="button" class="columns-btn">Status: All &#9662;</button>
            <div class="columns-panel">
              <div class="columns-panel-actions"><button type="button" data-act="all">Select all</button><button type="button" data-act="none">Clear</button></div>
              <?php foreach ($STATUS as $k => $v): ?>
                <label class="columns-option"><input type="checkbox" name="status[]" value="<?= h($k) ?>" <?= in_array($k, $statusSel, true) ? 'checked' : '' ?>><span><?= h($v) ?> (<?= h($k) ?>)</span></label>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
      </div>
      <?php endif; ?>
      <div class="control-group">
        <span class="control-group-label">Date Selections (delivery date)</span>
        <div class="control-group-row">
          <input type="hidden" name="year" id="yearInput" value="<?= h($year) ?>">
          <div class="seg" id="yearSeg">
            <button type="button" data-year="today" class="<?= $year === 'today' ? 'active' : '' ?>">Today</button>
            <button type="button" data-year="week" class="<?= $year === 'week' ? 'active' : '' ?>">This Week</button>
            <button type="button" data-year="month" class="<?= $year === 'month' ? 'active' : '' ?>">This Month</button>
            <button type="button" data-year="<?= $thisYear - 1 ?>" class="<?= $year === (string)($thisYear - 1) ? 'active' : '' ?>"><?= $thisYear - 1 ?></button>
            <button type="button" data-year="<?= $thisYear ?>" class="<?= $year === (string)$thisYear ? 'active' : '' ?>"><?= $thisYear ?> YTD</button>
            <button type="button" data-year="custom" class="<?= $year === 'custom' ? 'active' : '' ?>">Custom Range</button>
          </div>
          <div class="date-range-box" id="dateRangeBox" style="<?= $year === 'custom' ? '' : 'display:none;' ?>">
            <input type="date" name="from" class="date-input" value="<?= h($from) ?>">
            <span class="date-range-sep">to</span>
            <input type="date" name="to" class="date-input" value="<?= h($to) ?>">
          </div>
        </div>
        <div class="control-group-row">
          <select name="month" class="month-select" data-submit>
            <option value="all">All Months</option>
            <?php foreach ($monthNames as $n => $nm): ?><option value="<?= $n ?>" <?= $month === (string)$n ? 'selected' : '' ?>><?= $nm ?></option><?php endforeach; ?>
          </select>
          <select name="quarter" class="month-select" data-submit>
            <option value="all">All Quarters</option>
            <option value="Q1" <?= $quarter === 'Q1' ? 'selected' : '' ?>>Q1 (Jan&ndash;Mar)</option>
            <option value="Q2" <?= $quarter === 'Q2' ? 'selected' : '' ?>>Q2 (Apr&ndash;Jun)</option>
            <option value="Q3" <?= $quarter === 'Q3' ? 'selected' : '' ?>>Q3 (Jul&ndash;Sep)</option>
            <option value="Q4" <?= $quarter === 'Q4' ? 'selected' : '' ?>>Q4 (Oct&ndash;Dec)</option>
          </select>
        </div>
      </div>
      <div class="control-group">
        <span class="control-group-label">Stage</span>
        <div class="control-group-row">
          <input type="hidden" name="stage" id="catInput" value="<?= h($stage) ?>">
          <div class="seg" id="catSeg">
            <?php foreach (array_merge($STAGES, ['all']) as $c): ?>
              <button type="button" data-v="<?= h($c) ?>" class="<?= $c === $stage ? 'active' : '' ?>"><?= $c === 'all' ? 'All' : h($c) ?></button>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
    </div>
  </header>
  </form>

  <?php if ($error): ?><div class="err"><?= h($error) ?></div><?php endif; ?>
  <?php if (!$error): ?>
  <div class="stat-bar" id="stats" data-asof="<?= h($asOf) ?>" data-stale="<?= $asStale ? '1' : '0' ?>"></div>
  <?php if ($staleNote): ?><div class="err"><?= h($staleNote) ?></div><?php endif; ?>
  <div class="main">
  <?php if (!$data): ?>
    <div class="empty-state">No orders for this selection.</div>
  <?php else: ?>
  <div class="tools">
    <div class="seg" id="expSeg"><button type="button" id="expAll">+ All</button><button type="button" id="colAll">- All</button></div>
    <div id="chain" style="display:contents" title="Pick the first group, then the next one appears. Pick Orders to stop and list the orders."></div>
    <div class="seg" id="tmSeg" title="Started orders: will they reach the delivery appointment? Estimated from the tractor's GPS position, else the leg start and miles.">
      <button type="button" data-tm="" class="active">All</button>
      <button type="button" data-tm="Late">Late</button>
      <button type="button" data-tm="At risk">At risk</button>
      <button type="button" data-tm="On time">On time</button>
      <button type="button" data-tm="Awaiting asset">Awaiting asset</button>
    </div>
    <input type="search" id="q" placeholder="Search order, BOL, pickup #, customer, driver..." style="border:1px solid #33507a;border-radius:6px;padding:6px 10px;font-size:11.5px;min-width:260px;background:#fff;color:var(--ink);">
    <span class="trail" id="trail"></span>
    <a class="tool-btn" href="<?= h($qs(['export' => 'csv'])) ?>">Export to CSV</a>
  </div>
  <?php if ($timingNote): ?><p class="note"><?= h($timingNote) ?></p><?php endif; ?>
  <?php if ($cut): ?><p class="note">More than 20,000 orders match, so only the newest 20,000 are shown here. Narrow the filters, or use Export to CSV for up to 50,000.</p><?php endif; ?>
  <div id="tree" data-stage="<?= h($stage) ?>" data-meta="<?= h(json_encode($meta, $jsonFlags)) ?>" data-rows="<?= h(json_encode($data, $jsonFlags)) ?>"></div>
  <?php endif; ?>
  </div>
  <?php endif; ?>

<script>
(function () {
  "use strict";
  var form = document.getElementById('f');
  var header = document.getElementById('reportHeader');
  var tog = document.getElementById('filtersToggle');
  var KEY = 'customer-summary-open-filters-collapsed';
  function setCollapsed(c) {
    header.classList.toggle('collapsed', c);
    tog.title = c ? 'Show filters' : 'Hide filters'; tog.setAttribute('aria-label', tog.title);
    try { localStorage.setItem(KEY, c ? '1' : '0'); } catch (e) {}
  }
  tog.addEventListener('click', function () { setCollapsed(!header.classList.contains('collapsed')); });
  try { if (localStorage.getItem(KEY) === '1') setCollapsed(true); } catch (e) {}

  function seg(id, inputId, custom) {
    var s = document.getElementById(id), inp = document.getElementById(inputId);
    s.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) return;
      var v = b.getAttribute('data-year') || b.getAttribute('data-v');
      inp.value = v;
      if (custom && v === 'custom') {
        document.getElementById('dateRangeBox').style.display = 'flex';
        s.querySelectorAll('button').forEach(function (x) { x.classList.toggle('active', x === b); });
        return;
      }
      form.submit();
    });
  }
  seg('yearSeg', 'yearInput', true); seg('catSeg', 'catInput');
  document.querySelectorAll('.date-input').forEach(function (el) {
    el.addEventListener('change', function () { if (form.elements['from'].value && form.elements['to'].value) form.submit(); });
  });
  document.querySelectorAll('[data-submit]').forEach(function (el) { el.addEventListener('change', function () { form.submit(); }); });

  document.querySelectorAll('.columns-filter').forEach(function (box) {
    var btn = box.querySelector('.columns-btn'), panel = box.querySelector('.columns-panel'), label = box.getAttribute('data-label');
    function boxes() { return panel.querySelectorAll('input[type=checkbox]'); }
    function refresh() {
      var on = Array.prototype.filter.call(boxes(), function (c) { return c.checked; });
      var t = on.length === 0 ? 'All' : on.length === 1 ? on[0].value : on.length + ' selected';
      if (t.length > 26) t = t.slice(0, 25) + '…';
      btn.innerHTML = label + ': ' + t.replace(/&/g, '&amp;').replace(/</g, '&lt;') + ' &#9662;';
    }
    var timer = null;
    function queue() { clearTimeout(timer); timer = setTimeout(function () { form.submit(); }, 700); }
    btn.addEventListener('click', function (e) { e.stopPropagation(); panel.classList.toggle('open'); });
    panel.addEventListener('click', function (e) { e.stopPropagation(); });
    panel.addEventListener('change', function () { refresh(); queue(); });
    panel.querySelector('[data-act=all]').addEventListener('click', function () { boxes().forEach(function (c) { c.checked = true; }); refresh(); queue(); });
    panel.querySelector('[data-act=none]').addEventListener('click', function () { boxes().forEach(function (c) { c.checked = false; }); refresh(); queue(); });
    refresh();
  });
  form.addEventListener('submit', function () {      // a fully ticked list means "no filter"
    document.querySelectorAll('.columns-panel').forEach(function (p) {
      var all = p.querySelectorAll('input[type=checkbox]');
      var on = Array.prototype.filter.call(all, function (c) { return c.checked; });
      if (all.length && on.length === all.length) all.forEach(function (c) { c.checked = false; });
    });
  });
  document.addEventListener('click', function () { document.querySelectorAll('.columns-panel.open').forEach(function (p) { p.classList.remove('open'); }); });

  // ---- Drill-down tree: Status / Bill To / Month / Driver / Tractor > ..., then the orders ----
  var tree = document.getElementById('tree');
  if (tree) {
    var META = JSON.parse(tree.getAttribute('data-meta') || '[]'), ALL = JSON.parse(tree.getAttribute('data-rows') || '[]'), L = ALL, tmFilter = '';
    var X = {}; META.forEach(function (m, i) { X[m.k] = i; });
    var iRev = X['Total Revenue Tax Out'] !== undefined ? X['Total Revenue Tax Out'] : X['Line Haul Revenue'];
    var iMi = X['Billed Miles'], iWt = X['Total Weight'];
    function pick(k, fb) { return function (r) { var v = X[k] === undefined ? '' : r[X[k]]; return v === '' || v == null ? (fb || '(none)') : v; }; }
    var DIMS = {
      status:  { name: 'Status',   key: pick('Order Status') },
      stage:   { name: 'Stage',    key: pick('Order Stage') },
      bill:    { name: 'Bill To',  key: pick('Bill To') },
      month:   { name: 'Month',    key: function (r) { var d = X['Delivery Date Only'] === undefined ? '' : r[X['Delivery Date Only']]; return d ? d.slice(0, 7) : '(no date)'; } },
      driver:  { name: 'Driver',   key: pick('Delivery DriverName', '(no driver)') },
      tractor: { name: 'Tractor',  key: pick('Delivery Tractor', '(no tractor)') },
      timing:  { name: 'On time?', key: pick('Timing', '(none)') },
      yard:    { name: 'Yard',     key: pick('Yard', '(no yard)') },
      product: { name: 'Product',  key: pick('CommodityDescription', '(none)') }
    };
    var ALLD = ['status', 'bill', 'month', 'driver', 'tractor', 'timing', 'product', 'yard'], chain = ['status', 'bill'], view = 'status>bill';
    try { var sc = JSON.parse(localStorage.getItem('customer-summary-open-chain') || 'null'); if (sc && sc.length && sc.every(function (d) { return d === 'orders' || ALLD.indexOf(d) >= 0; })) chain = sc.filter(function (d) { return d !== 'orders'; }); } catch (e) {}
    function levelsOf() { return chain.filter(function (d) { return d !== 'orders' && DIMS[d]; }); }

    var sorts = {};
    // The Yard grouping (where the tank is) only means something for In Yard orders: show its button when any row has a location, and open on it when the Stage is In Yard.
    var hasYard = X['Yard'] !== undefined && ALL.some(function (r) { return r[X['Yard']]; });
    if (!hasYard) { chain = chain.filter(function (d) { return d !== 'yard'; }); }
    if (hasYard && tree.getAttribute('data-stage') === 'In Yard') chain = ['yard', 'bill', 'product'];   // In Yard opens as Yard > Bill To > Product > orders
    view = chain.join('>');
    var total = 0;
    function calcTotal() { total = 0; if (iRev !== undefined) L.forEach(function (r) { total += r[iRev] || 0; }); }

    function esc(t) { return String(t == null ? '' : t).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }
    function money(v) { return (v < 0 ? '-$' : '$') + Math.abs(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
    function num(v) { return Math.round(v).toLocaleString('en-US'); }
    function monthLabel(ym) {
      var m = /^(\d{4})-(\d{2})/.exec(ym || ''); if (!m) return ym || '';
      return ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][+m[2] - 1] + ' ' + m[1];
    }
    function dayLabel(iso) {
      var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || ''); if (!m) return iso || '';
      return new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])).toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' });
    }
    function tLabel(iso) {
      var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(iso || ''); if (!m) return iso || '';
      return new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])).toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' }) + ' ' + m[4] + ':' + m[5];
    }
    function groupBy(rows, dim) {
      var m = {}, out = [];
      rows.forEach(function (r) {
        var k = DIMS[dim].key(r), g = m[k];
        if (!g) { g = m[k] = { label: k, rows: [], rev: 0, miles: 0, wt: 0 }; out.push(g); }
        g.rows.push(r);
        if (iRev !== undefined) g.rev += r[iRev] || 0;
        if (iMi !== undefined) g.miles += r[iMi] || 0;
        if (iWt !== undefined) g.wt += r[iWt] || 0;
      });
      out.forEach(function (g) { g.orders = g.rows.length; g.share = total ? 100 * g.rev / total : 0; });
      return out;
    }
    function cmp(k, dir) {
      return function (a, b) {
        var x = a[k], y = b[k], r;
        if (typeof x === 'number' && typeof y === 'number') r = x - y; else r = String(x).localeCompare(String(y), undefined, { numeric: true });
        return dir === 'asc' ? r : -r;
      };
    }
    function sortOf(depth, dflt) { var id = view + ':' + depth; if (!sorts[id]) sorts[id] = dflt; return sorts[id]; }
    function groupCols(dim) {
      var c = [{ k: 'label', t: DIMS[dim].name, l: 1 }, { k: 'orders', t: 'Orders' }];
      if (iMi !== undefined) c.push({ k: 'miles', t: 'Billed Miles' });
      if (iWt !== undefined) c.push({ k: 'wt', t: 'Weight' });
      if (iRev !== undefined) { c.push({ k: 'rev', t: 'Revenue' }); c.push({ k: 'share', t: 'Share' }); }
      return c;
    }
    function groupCell(g, c, dim) {
      switch (c.k) {
        case 'label': return esc(dim === 'month' ? monthLabel(g.label) : g.label);
        case 'orders': case 'miles': case 'wt': return num(g[c.k]);
        case 'share': return g.share.toFixed(1) + '%';
        case 'rev': return money(g.rev);
      }
      return '';
    }
    function renderGroups(rows, levels, depth, host) {
      var dim = levels[depth], cols = groupCols(dim);
      var st = sortOf(depth, dim === 'month' ? { k: 'label', dir: 'desc' } : { k: 'orders', dir: 'desc' });
      var groups = groupBy(rows, dim).sort(cmp(st.k, st.dir));
      var h = '<table class="lvl" data-depth="' + depth + '"><thead><tr>';
      cols.forEach(function (c) { h += '<th class="' + (c.l ? 'l ' : '') + 'srt' + (c.k === st.k ? ' sorted ' + st.dir : '') + '" data-k="' + c.k + '">' + c.t + '</th>'; });
      h += '</tr></thead><tbody>';
      groups.forEach(function (g, i) {
        h += '<tr class="grow" data-i="' + i + '">';
        cols.forEach(function (c, ci) {
          h += '<td class="' + (c.l ? 'l' : '') + '">' + (ci === 0 ? '<span class="rcaret">&#9656;</span>' : '') + groupCell(g, c, dim) + '</td>';
        });
        h += '</tr><tr class="drow" style="display:none;"><td colspan="' + cols.length + '" class="dcell"></td></tr>';
      });
      host.innerHTML = h + '</tbody></table>';
      host.querySelectorAll('th.srt').forEach(function (th) {
        th.addEventListener('click', function () {
          var k = th.getAttribute('data-k'), cur = sorts[view + ':' + depth];
          sorts[view + ':' + depth] = { k: k, dir: cur.k === k && cur.dir === 'desc' ? 'asc' : (cur.k === k ? 'desc' : (k === 'label' ? 'asc' : 'desc')) };
          renderGroups(rows, levels, depth, host);
        });
      });
      host.querySelectorAll('tr.grow').forEach(function (tr) {
        tr.addEventListener('click', function () { toggle(tr, groups[+tr.getAttribute('data-i')], levels, depth); });
      });
    }
    function toggle(tr, g, levels, depth) {
      var nx = tr.nextElementSibling, cell = nx.firstElementChild;
      var open = !tr.classList.contains('open');
      tr.classList.toggle('open', open); nx.style.display = open ? '' : 'none';
      if (open && !cell.firstChild) {
        if (depth + 1 < levels.length) renderGroups(g.rows, levels, depth + 1, cell); else renderDetails(g.rows, cell);
      }
    }
    function renderDetails(rows, host) {
      var st = sortOf('d', { k: X['Delivery Date Only'] !== undefined ? 'Delivery Date Only' : META[0].k, dir: 'desc' });
      var idx = X[st.k], dir = st.dir === 'asc' ? 1 : -1;
      var sorted = rows.slice().sort(function (a, b) {
        var x = a[idx], y = b[idx];
        if (x == null) x = ''; if (y == null) y = '';
        return (typeof x === 'number' && typeof y === 'number' ? x - y : String(x).localeCompare(String(y), undefined, { numeric: true })) * dir;
      });
      var h = '<table class="inner"><thead><tr>';
      META.forEach(function (m) { if (m.h) return; h += '<th class="' + (m.t === 's' || m.t === 'd' || m.t === 't' ? 'l ' : '') + 'srt' + (m.k === st.k ? ' sorted ' + st.dir : '') + '" data-k="' + esc(m.k) + '">' + esc(m.l) + '</th>'; });
      h += '</tr></thead><tbody>';
      sorted.forEach(function (r) {
        h += '<tr>' + META.map(function (m, i) {
          var v = r[i];
          if (m.h) return '';
          if (m.t === 'd') return '<td class="l">' + esc(dayLabel(v)) + '</td>';
          if (m.t === 't') return '<td class="l">' + esc(tLabel(v)) + '</td>';
          if (m.k === 'Timing') return '<td class="l">' + (v ? '<span class="tmp ' + esc(v).replace(/ /g, '') + '"' + (v === 'In Yard' ? ' title="In Yard: not planned yet"' : '') + '>' + esc(v === 'In Yard' && X['Yard'] !== undefined && r[X['Yard']] ? r[X['Yard']] : v) + '</span>' : '') + '</td>';
          if (m.k === 'Slack (min)') return '<td class="' + (v < 0 ? 'neg' : '') + '">' + (v == null ? '' : num(v)) + '</td>';
          if (m.t === 'm') return '<td class="' + (v < 0 ? 'neg' : '') + '">' + (v == null ? '' : money(v)) + '</td>';
          if (m.t === 'n') return '<td>' + (v == null ? '' : num(v)) + '</td>';
          return '<td class="l">' + esc(v) + '</td>';
        }).join('') + '</tr>';
      });
      host.innerHTML = h + '</tbody></table>';
      host.querySelectorAll('th.srt').forEach(function (th) {
        th.addEventListener('click', function () {
          var k = th.getAttribute('data-k'), cur = sorts[view + ':d'], t = META[X[k]].t;
          sorts[view + ':d'] = { k: k, dir: cur.k === k && cur.dir === 'desc' ? 'asc' : (cur.k === k ? 'desc' : (t === 'm' || t === 'n' ? 'desc' : 'asc')) };
          renderDetails(rows, host);
        });
      });
    }
    function expandAll(open) {
      var levels = levelsOf(), pending = Array.prototype.slice.call(tree.querySelectorAll('tr.grow')), guard = 0;
      while (pending.length && guard++ < 5000) {
        var tr = pending.shift();
        if (!open) { tr.classList.remove('open'); tr.nextElementSibling.style.display = 'none'; continue; }
        var depth = +tr.closest('table').getAttribute('data-depth');
        if (depth + 1 >= levels.length) continue;
        tr.click(); if (!tr.classList.contains('open')) tr.click();
        tr.nextElementSibling.querySelectorAll('tr.grow').forEach(function (t) { pending.push(t); });
      }
    }
    var HAY = ALL.map(function (r) { return r.join(' ').toLowerCase(); });
    function applyTm() {
      var ti = X['Timing'], q = document.getElementById('q').value.trim().toLowerCase();
      L = (tmFilter && ti !== undefined) || q ? ALL.filter(function (r, i) { return (!tmFilter || ti === undefined || r[ti] === tmFilter) && (!q || HAY[i].indexOf(q) >= 0); }) : ALL;
      calcTotal(); stats(); draw();
    }
    document.getElementById('q').addEventListener('input', applyTm);
    function stats() {
      var rev = 0, mi = 0; L.forEach(function (r) { if (iRev !== undefined) rev += r[iRev] || 0; if (iMi !== undefined) mi += r[iMi] || 0; });
      var h = '<div class="stat"><div class="k">Orders</div><div class="v">' + num(L.length) + '</div></div>';
      if (iRev !== undefined) h += '<div class="stat"><div class="k">Revenue so far</div><div class="v">' + money(rev) + '</div></div>';
      if (iMi !== undefined) h += '<div class="stat"><div class="k">Billed miles</div><div class="v">' + num(mi) + '</div></div>';
      var se = document.getElementById('stats'), ao = se.getAttribute('data-asof');
      if (ao) h += '<div class="stat"><div class="k">Data as of</div><div class="v"' + (se.getAttribute('data-stale') === '1' ? ' style="color:#c1443f"' : '') + '>' + esc(ao) + '</div></div>';
      se.innerHTML = h;
    }
    function chainUI() {
      var host = document.getElementById('chain'), h = '<div class="seg" id="grpSeg"><button type="button" data-d=""' + (chain.length ? '' : ' class="active"') + '>No Grouping</button>';
      ALLD.forEach(function (d) {
        if (d === 'yard' && !hasYard) return;
        var n = chain.indexOf(d);
        h += '<button type="button" data-d="' + d + '"' + (n >= 0 ? ' class="active"' : '') + '>By ' + esc(DIMS[d].name) + (n >= 0 && chain.length > 1 ? ' ' + (n + 1) : '') + '</button>';
      });
      host.innerHTML = h + '</div>';
      document.getElementById('expSeg').style.display = chain.length ? '' : 'none';
    }
    function draw() {
      view = chain.join('>') || 'none';
      var levels = levelsOf();
      chainUI();
      document.getElementById('trail').textContent = levels.map(function (d) { return DIMS[d].name; }).concat(['Orders']).join(' \u203a ');
      if (levels.length) renderGroups(L, levels, 0, tree); else renderDetails(L, tree);
      try { localStorage.setItem('customer-summary-open-chain', JSON.stringify(chain)); } catch (e) {}
    }
    document.getElementById('chain').addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) return;
      var d = b.getAttribute('data-d'), i = chain.indexOf(d);
      if (d === '') chain = []; else if (i >= 0) chain.splice(i, 1); else chain.push(d);
      draw();
    });
    document.getElementById('expAll').addEventListener('click', function () { expandAll(true); });
    document.getElementById('colAll').addEventListener('click', function () { expandAll(false); });
    document.getElementById('tmSeg').addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) return;
      tmFilter = b.getAttribute('data-tm');
      document.getElementById('tmSeg').querySelectorAll('button').forEach(function (x) { x.classList.toggle('active', x === b); });
      applyTm();
    });
    calcTotal(); stats(); draw();
  }
})();
</script>
</body>
</html>
