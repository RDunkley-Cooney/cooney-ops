<?php
/**
 * Driver Log > Full day: JSON for ONE driver and ONE log day, everything we hold about that driver's day from log-in to log-out of the truck.
 * GET d=<ELD username>, day=Y-m-d  ->  { ok, win:[from,to], units:[], tl:[ {t, e, k, title, detail} ], fuel:[], score:{date, rows:[[label,value]]}, pay:{...}|null, stats:{...}, notes:[] }
 * Sources (read only, each one optional -- a source that cannot be read adds a line to notes and the rest still shows):
 *   ELD status changes / notes (dbo.vPSDriverLog, dbo.PSDutyAnnotation), truck log-in / log-out (dbo.PSLogin), hours-of-service violations (dbo.vPSViolation),
 *   GPS stops of his truck while logged in (dbo.vGPSPosition), yard gate scans of that truck (dbo.GateData), fuel purchases of that truck that day (dbo.FuelDetail, date only),
 *   pickups / deliveries of orders he ran (dbo.OrderStops + the orders table), PNet scorecard (dbo.PNetDriverData, latest period on or before the day),
 *   pay for the pay period (dbo.vDriverPayCheck; only for people who can open Company Driver Pay).
 * The driver is tied to the order / pay data through dbo.PayrollEmployeeXref (PNetDriverID = ELD username -> TMWDriverID / EmpCode). Not an official HOS record.
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../_places.php';
if (!user_can_access_page('telematics-driver-day')) require_page_access_json('telematics-driver-log');   // the Driver Day dashboard reads the same data
header('Content-Type: application/json; charset=utf-8');
$u = trim((string)($_GET['d'] ?? '')); $day = (string)($_GET['day'] ?? '');
$dt = DateTime::createFromFormat('Y-m-d', $day);
if ($u === '' || strlen($u) > 20 || !$dt || $dt->format('Y-m-d') !== $day) { http_response_code(400); echo json_encode(['ok' => false, 'error' => 'driver and day are required']); exit; }
$d0 = $day . ' 00:00:00'; $d1 = date('Y-m-d H:i:s', strtotime($day) + 86400);
$notes = []; $tl = []; $units = []; $stats = ['drive' => 0, 'on' => 0, 'mi' => null, 'stops' => 0, 'deliv' => 0, 'pickup' => 0, 'fuelL' => 0, 'gate' => 0, 'viol' => 0, 'yard' => 0, 'pre' => null, 'post' => null, 'insp' => 0];
$hhmm = function ($s) { return substr((string)$s, 0, 19); };
$place = function ($loc, $la, $lo) { $loc = trim((string)$loc); $pl = ping_place_label($loc, $la, $lo); return $pl !== '' ? $pl : (($la !== null && $lo !== null && $la != 0) ? number_format((float)$la, 4, '.', '') . ', ' . number_format((float)$lo, 4, '.', '') : ''); };
$where = function ($c, $p) { return trim(trim((string)$c) . (trim((string)$p) !== '' ? ', ' . trim((string)$p) : ''), ' ,'); };
try {
    $pdo = get_pdo();
    // ---- ELD: status changes of the day, truck log-in / log-out, notes
    $now = (string)$pdo->query("SELECT CONVERT(varchar(19), GETDATE(), 120)")->fetchColumn();
    $st = $pdo->prepare("SELECT ChangeID AS id, Status AS st, StatusLabel AS lbl, CONVERT(varchar(19), EffectiveAtLocal, 120) AS s, CONVERT(varchar(19), EndAtLocal, 120) AS e, DurationMinutes AS mins, PowerUnit AS unit,
            OdometerMiles AS odo, City AS city, StateCode AS prov, AnnotationCount AS nn
        FROM dbo.vPSDriverLog WHERE DriverUsername = :d AND RecordKind = 'Status' AND EffectiveAtLocal < :d1 AND ISNULL(EndAtLocal, GETDATE()) > :d0 ORDER BY EffectiveAtLocal, ChangeID");
    $st->execute([':d' => $u, ':d0' => $d0, ':d1' => $d1]);
    $odo = []; $ids = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $s = max($d0, (string)$r['s']); $e = $r['e'] ? min($d1, (string)$r['e']) : min($d1, max($now, $s)); $un = trim((string)$r['unit']);
        $m = max(0, (strtotime($e) - strtotime($s)) / 60);
        if ($r['st'] === 'Driving') $stats['drive'] += $m; elseif ($r['st'] === 'On') $stats['on'] += $m;
        if ($un !== '') { $units[$un] = 1; if ($r['odo'] !== null) { $odo[$un][] = (float)$r['odo']; } }
        $tl[] = ['t' => $s, 'e' => $e >= $d1 ? null : $e, 'k' => 'eld', 'sub' => (string)$r['st'], 'title' => trim((string)$r['lbl']) !== '' ? trim((string)$r['lbl']) : (string)$r['st'],
                 'detail' => trim(($un !== '' ? 'Truck ' . $un . ' · ' : '') . $where($r['city'], $r['prov']) . ($m > 0 ? ' · ' . ($m >= 60 ? intdiv((int)$m, 60) . ' h ' . ((int)$m % 60) . ' m' : (int)$m . ' m') : ''))];
        if ((int)$r['nn'] > 0) $ids[] = (int)$r['id'];
    }
    // a zero-length status row, or two back-to-back rows of the same status, is one status: drop the empty ones and join the neighbours (e.g. Off duty 0 m followed by Off duty 7 h 33 m at the log-out)
    $merged = [];
    foreach ($tl as $k => $ev) {
        $nx = $tl[$k + 1] ?? null;
        if ($ev['e'] !== null && $ev['e'] <= $ev['t'] && $nx && ($nx['sub'] ?? '') === $ev['sub']) continue;
        $lastI = count($merged) - 1;
        if ($lastI >= 0 && $merged[$lastI]['sub'] === $ev['sub'] && $merged[$lastI]['e'] !== null && $ev['t'] <= $merged[$lastI]['e']) {
            $merged[$lastI]['e'] = $ev['e'];
            $mm = $ev['e'] === null ? null : (int)round((strtotime($ev['e']) - strtotime($merged[$lastI]['t'])) / 60);
            $merged[$lastI]['detail'] = preg_replace('/\s*·\s*(\d+ h )?\d+ m$/', '', (string)$merged[$lastI]['detail']) . ($mm ? ' · ' . ($mm >= 60 ? intdiv($mm, 60) . ' h ' . ($mm % 60) . ' m' : $mm . ' m') : '');
            continue;
        }
        $merged[] = $ev;
    }
    $tl = $merged;
    foreach (array_chunk($ids, 400) as $ch) {
        foreach ($pdo->query("SELECT CONVERT(varchar(19), CreatedAtLocal, 120) AS at, [Text] AS tx, OriginatorFirstName AS fn, OriginatorLastName AS ln FROM dbo.PSDutyAnnotation WHERE ParentChangeID IN (" . implode(',', $ch) . ") ORDER BY CreatedAtLocal")->fetchAll(PDO::FETCH_ASSOC) as $n) {
            $o = trim(trim((string)$n['fn']) === trim((string)$n['ln']) ? (string)$n['fn'] : trim((string)$n['fn']) . ' ' . trim((string)$n['ln']));
            $tl[] = ['t' => (string)$n['at'], 'e' => null, 'k' => 'note', 'title' => 'Note', 'detail' => ($o !== '' ? $o . ': ' : '') . trim((string)$n['tx'])];
        }
    }
    $winA = null; $winB = null; $lastEv = '';
    try {
        $lq = $pdo->prepare("SELECT EventType AS ev, CONVERT(varchar(19), EffectiveAtLocal, 120) AS at, PowerUnit AS unit, OdometerMiles AS odo, City AS city, StateCode AS prov FROM dbo.PSLogin
            WHERE DriverUsername = :d AND EventType IN ('Login', 'Logout') AND EffectiveAtLocal >= :d0 AND EffectiveAtLocal < :d1 ORDER BY EffectiveAtLocal");
        $lq->execute([':d' => $u, ':d0' => $d0, ':d1' => $d1]);
        foreach ($lq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $in = $r['ev'] === 'Login'; $un = trim((string)$r['unit']); if ($un !== '') { $units[$un] = 1; if ($r['odo'] !== null) $odo[$un][] = (float)$r['odo']; }
            if ($in && $winA === null) $winA = $r['at']; if (!$in) $winB = $r['at']; $lastEv = $in ? 'in' : 'out';
            $tl[] = ['t' => (string)$r['at'], 'e' => null, 'k' => $in ? 'login' : 'logout', 'title' => $in ? 'Logged into truck' : 'Logged out of truck', 'detail' => trim(($un !== '' ? 'Truck ' . $un . ' · ' : '') . $where($r['city'], $r['prov']) . ($r['odo'] !== null ? ' · odometer ' . number_format((float)$r['odo']) : ''))];
        }
    } catch (Throwable $e) { $notes[] = 'Truck log-ins are not available (dbo.PSLogin).'; }
    $evT = array_column($tl, 't');
    if ($winA === null && $evT) $winA = min($evT); if ($winB === null && $evT) { $ends = array_filter(array_column($tl, 'e')); $winB = max(array_merge($evT, $ends)); }
    if ($winA === null) { echo json_encode(['ok' => true, 'win' => null, 'units' => [], 'tl' => [], 'fuel' => [], 'score' => null, 'pay' => null, 'stats' => $stats, 'notes' => ['No log entries for this driver on this day.']]); exit; }
    $active = ($lastEv === 'in') && $day === substr($now, 0, 10);   // last truck event of the day is a log-in and the day is today: still logged in
    if ($active) $winB = $now;
    $a = $winA; $b = $winB ?: $d1; if ($b < $a) $b = $d1;
    // pre-trip = the first On-duty block right after the log-in; post-trip = the last On-duty block ending at the log-out (inferred from the duty status, the ELD has no separate inspection record)
    $preI = null; $postI = null;
    foreach ($tl as $i => $ev) { if ($ev['k'] === 'eld' && ($ev['sub'] ?? '') === 'On' && $ev['e'] && abs(strtotime($ev['t']) - strtotime($a)) <= 600) { $preI = $i; break; } }
    if (!$active) foreach ($tl as $i => $ev) { if ($ev['k'] === 'eld' && ($ev['sub'] ?? '') === 'On' && $ev['e'] && $i !== $preI && abs(strtotime($ev['e']) - strtotime($b)) <= 600 && ($postI === null || $ev['t'] > $tl[$postI]['t'])) $postI = $i; }
    foreach (['pre' => $preI, 'post' => $postI] as $kk => $i) {
        if ($i === null) continue; $m = (int)round((strtotime($tl[$i]['e']) - strtotime($tl[$i]['t'])) / 60); $stats[$kk] = $m;
        $tl[$i]['hl'] = 1; $tl[$i]['_lbl'] = ($kk === 'pre' ? 'Pre-trip' : 'Post-trip'); $tl[$i]['title'] = ($kk === 'pre' ? 'Pre-trip' : 'Post-trip') . ' · ' . ($m >= 60 ? intdiv($m, 60) . ' h ' . ($m % 60) . ' m' : $m . ' min');
    }
    $mi = 0; foreach ($odo as $un => $v) { $x = max($v) - min($v); if ($x >= 0 && $x < 3000) $mi += $x; } $stats['mi'] = $mi > 0 ? round($mi, 1) : null;
    $rule = ''; $lim = 70; $days = 7;   // every driver is on 70 h / 7 days; the rule set name is only shown when it is not the usual one
    try {
        $rq = $pdo->prepare("SELECT TOP 1 RuleSetName FROM dbo.vPSDriverAvailability WHERE DriverUsername = :d"); $rq->execute([':d' => $u]); $rule = trim((string)$rq->fetchColumn());
    } catch (Throwable $e) { /* try the rule set list */ }
    if ($rule === '') { try { $rq = $pdo->prepare("SELECT TOP 1 RuleSetName FROM dbo.PSDriverAvailabilityRuleSet WHERE DriverUsername = :d AND IsActive = 1"); $rq->execute([':d' => $u]); $rule = trim((string)$rq->fetchColumn()); } catch (Throwable $e) { /* no rule set: 70 h / 7 days */ } }
    $avail = null;   // Platform Science's own shift figures under the driver's ruleset (current shift only, so only for today)
    if ($day === substr($now, 0, 10)) {
        try {
            $aq = $pdo->prepare("SELECT TOP 1 ShiftOnDutySec AS od, ShiftOnDutyLeft AS odt, ShiftElapsedSec AS el, ShiftElapsedLeft AS elt, CycleOnDutySec AS cy, CycleOnDutyLeft AS cyt, CONVERT(varchar(19), NextStopAtLocal, 120) AS ns FROM dbo.vPSDriverAvailability WHERE DriverUsername = :d");
            $aq->execute([':d' => $u]); $ar = $aq->fetch(PDO::FETCH_ASSOC);
            if ($ar) $avail = ['od' => $ar['od'] !== null ? (int)$ar['od'] : null, 'odt' => trim((string)$ar['odt']), 'el' => $ar['el'] !== null ? (int)$ar['el'] : null, 'elt' => trim((string)$ar['elt']), 'cy' => $ar['cy'] !== null ? (int)$ar['cy'] : null, 'cyt' => trim((string)$ar['cyt']), 'ns' => $ar['ns'] ?: null];   // ...Sec are seconds (negative once a limit is passed); ...Left is the h:mm display text
        } catch (Throwable $e) { /* optional: fall back to the driving + on-duty sum */ }
    }
    // on-duty minutes (Driving + On) over the 7 days ending with this day, for the cycle gauge
    $cycle = null;
    try {
        $cq = $pdo->prepare("SELECT SUM(DATEDIFF(minute, CASE WHEN EffectiveAtLocal < :s THEN :s2 ELSE EffectiveAtLocal END, CASE WHEN ISNULL(EndAtLocal, GETDATE()) > :e THEN :e2 ELSE ISNULL(EndAtLocal, GETDATE()) END)) FROM dbo.vPSDriverLog
            WHERE DriverUsername = :d AND RecordKind = 'Status' AND Status IN ('Driving', 'On') AND EffectiveAtLocal < :e3 AND ISNULL(EndAtLocal, GETDATE()) > :s3");
        $cs = date('Y-m-d 00:00:00', strtotime($day . ' -6 day'));
        $cq->execute([':s' => $cs, ':s2' => $cs, ':s3' => $cs, ':e' => $d1, ':e2' => $d1, ':e3' => $d1, ':d' => $u]); $cycle = (int)$cq->fetchColumn();
    } catch (Throwable $e) { $notes[] = 'The 7-day total is not available.'; }
    $unitList = array_keys($units);
    $bare = function ($x) { return (strtoupper(substr($x, -1)) === 'T') ? substr($x, 0, -1) : $x; };
    $vehs = []; foreach ($unitList as $x) { $vehs[$bare($x)] = 1; $vehs[$bare($x) . 'T'] = 1; }
    $vehs = array_keys($vehs); $inV = $vehs ? implode(',', array_map(function ($x) use ($pdo) { return $pdo->quote($x); }, $vehs)) : "''";
    // ---- violations
    try {
        $vq = $pdo->prepare("SELECT ViolationLabel AS lbl, IsWarning AS wn, IsProbable AS pr, CONVERT(varchar(19), StartLocal, 120) AS s, CONVERT(varchar(19), EndLocal, 120) AS e FROM dbo.vPSViolation WHERE DriverUsername = :d AND Deleted = 0 AND StartLocal >= :d0 AND StartLocal < :d1 ORDER BY StartLocal");
        $vq->execute([':d' => $u, ':d0' => $d0, ':d1' => $d1]);
        foreach ($vq->fetchAll(PDO::FETCH_ASSOC) as $r) { $stats['viol']++; $tl[] = ['t' => (string)$r['s'], 'e' => $r['e'] ?: null, 'k' => 'viol', 'title' => ((int)$r['wn'] ? 'Warning: ' : 'Violation: ') . (string)$r['lbl'], 'detail' => (int)$r['pr'] ? 'probable (estimated while out of coverage)' : '']; }
    } catch (Throwable $e) { $notes[] = 'Violations are not available.'; }
    // ---- GPS stops of his truck(s) while logged in
    $pings = [];
    try {
        require_once __DIR__ . '/../../payroll/brokers/lib.php';
        $q = $pdo->prepare("SELECT TOP 30000 CONVERT(varchar(19), GPSDateTime, 120) AS T, GPSSpeed AS Sp, Location AS Loc, Latitude AS La, Longitude AS Lo FROM dbo.vGPSPosition
            WHERE VehicleNumber IN ($inV) AND GPSDateTime >= :a AND GPSDateTime <= :b ORDER BY GPSDateTime, id");
        $q->execute([':a' => $a, ':b' => $b]); $pings = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $pings[] = ['t' => $r['T'], 'sp' => $r['Sp'] === null ? null : (float)$r['Sp'], 'loc' => trim((string)$r['Loc']), 'la' => $r['La'] === null ? null : (float)$r['La'], 'lo' => $r['Lo'] === null ? null : (float)$r['Lo']];
        try {   // the truck's last ping before he logged in: if it was parked then, the stop started before the first ping we see, so it keeps its true (earlier) start
            $sq0 = $pdo->prepare("SELECT TOP 1 CONVERT(varchar(19), GPSDateTime, 120) AS T, GPSSpeed AS Sp, Location AS Loc, Latitude AS La, Longitude AS Lo FROM dbo.vGPSPosition WHERE VehicleNumber IN ($inV) AND GPSDateTime < :a AND GPSDateTime >= DATEADD(day, -1, CAST(:a2 AS datetime)) ORDER BY GPSDateTime DESC, id DESC");
            $sq0->execute([':a' => $a, ':a2' => $a]); $r0 = $sq0->fetch(PDO::FETCH_ASSOC);
            if ($r0 && $pings) array_unshift($pings, ['t' => (string)$r0['T'], 'sp' => $r0['Sp'] === null ? null : (float)$r0['Sp'], 'loc' => trim((string)$r0['Loc']), 'la' => $r0['La'] === null ? null : (float)$r0['La'], 'lo' => $r0['Lo'] === null ? null : (float)$r0['Lo']]);
        } catch (Throwable $e) { /* optional */ }
        foreach (bp_gps_stops($pings, 10) as $s) {
            $stats['stops']++;
            $early = strtotime((string)$s['start']) < strtotime($d0);
            $startAt = $d0;   // a stop carried over from the night before is listed when he comes on duty (he was in the sleeper before that), else at the top of the day
            if ($early) { $firstOn = null; foreach ($tl as $ev) { if (($ev['k'] ?? '') === 'eld' && in_array($ev['sub'] ?? '', ['Driving', 'On'], true) && ($firstOn === null || $ev['t'] < $firstOn)) $firstOn = $ev['t']; } if ($firstOn !== null && $firstOn > $d0 && $firstOn < (string)$s['end']) $startAt = $firstOn; }   // began the night before: placed at the top of the day, with its true start and full length in the text
            $tl[] = ['t' => $early ? $startAt : (string)$s['start'], 'e' => (string)$s['end'], 'k' => 'gps', 'title' => 'Truck stopped ' . ((int)$s['min'] >= 60 ? intdiv((int)$s['min'], 60) . ' h ' . ((int)$s['min'] % 60) . ' m' : (int)$s['min'] . ' m') . ($early ? ' (since ' . date('g:i A', strtotime((string)$s['start'])) . ' ' . (date('Y-m-d', strtotime((string)$s['start'])) === date('Y-m-d', strtotime($d0 . ' -1 day')) ? 'the night before' : date('M j', strtotime((string)$s['start']))) . ')' : ''), 'detail' => $place($s['loc'], $s['la'], $s['lo']), 'la' => $s['la'], 'lo' => $s['lo']];
        }
        if (!$pings) $notes[] = 'No GPS points for his truck while logged in.';
        // time inside one of our yards / terminals (any ping within the place's radius), merged into visits
        try {
            $yp = $pdo->query("SELECT Name, Latitude AS La, Longitude AS Lo, RadiusM AS R FROM dbo.Places WHERE Active = 1 AND PlaceType IN ('Yard', 'Terminal') AND Latitude IS NOT NULL AND Longitude IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
            $hav = function ($a1, $o1, $a2, $o2) { $r = 6371000; $p1 = deg2rad($a1); $p2 = deg2rad($a2); $dp = $p2 - $p1; $dl = deg2rad($o2 - $o1); $h = sin($dp / 2) ** 2 + cos($p1) * cos($p2) * sin($dl / 2) ** 2; return 2 * $r * asin(min(1, sqrt($h))); };
            $cur = null; $visits = [];
            foreach ($pings as $k => $pg) {
                $in = null;
                if ($pg['la'] !== null && $pg['lo'] !== null && $pg['la'] != 0) { $bd = 1e12; foreach ($yp as $y) { $dm = $hav($pg['la'], $pg['lo'], (float)$y['La'], (float)$y['Lo']); if ($dm <= max(150.0, (float)($y['R'] ?: 250)) && $dm < $bd) { $bd = $dm; $in = trim((string)$y['Name']); } } }
                if ($in !== null && $cur !== null && $cur['n'] === $in) { $cur['e'] = $pg['t']; }
                else {
                    if ($cur !== null) { $nx = $pg['t']; if (strtotime($nx) - strtotime($cur['e']) <= 1800) $cur['e'] = $nx; $visits[] = $cur; $cur = null; }
                    if ($in !== null) $cur = ['n' => $in, 's' => $pg['t'], 'e' => $pg['t']];
                }
            }
            if ($cur !== null) { if ($active && strtotime($b) - strtotime($cur['e']) <= 1800) $cur['e'] = $b; $visits[] = $cur; }
            foreach ($visits as $v) {
                $m = (int)round((strtotime($v['e']) - strtotime($v['s'])) / 60); if ($m < 1) continue;
                $wk = 0; foreach ($tl as $ev) {   // the "in our yards" figure counts only the part of the visit while he was working (driving or on duty), not sleeper or off duty
                    if (($ev['k'] ?? '') !== 'eld' || !in_array($ev['sub'] ?? '', ['Driving', 'On'], true)) continue;
                    $o0 = max(strtotime($v['s']), strtotime($ev['t'])); $o1 = min(strtotime($v['e']), strtotime((string)($ev['e'] ?: $d1))); if ($o1 > $o0) $wk += ($o1 - $o0) / 60;
                }
                $stats['yard'] += (int)round($wk);
                $stopM = 0; $la = null; $lo = null;   // a truck-stopped event inside the visit is the same thing: fold it in
                foreach ($tl as $i => $ev) {
                    if (($ev['k'] ?? '') !== 'gps' || strtotime($ev['t']) < strtotime($v['s']) - 300 || strtotime((string)$ev['e']) > strtotime($v['e']) + 300) continue;
                    $stopM += (int)round((strtotime($ev['e']) - strtotime($ev['t'])) / 60); if ($la === null) { $la = $ev['la']; $lo = $ev['lo']; } unset($tl[$i]);
                }
                $mergedPP = false;   // a pre-trip / post-trip block that sits inside this yard visit absorbs it (one event, not two)
                foreach ($tl as $i => $ev) {
                    if (empty($ev['hl']) || ($ev['k'] ?? '') !== 'eld' || empty($ev['e']) || strtotime($ev['t']) < strtotime($v['s']) - 300 || strtotime($ev['t']) > strtotime($v['e']) + 300) continue;
                    $tl[$i]['_yard'] = $v['n'];
                    if ($la !== null && !isset($tl[$i]['la'])) { $tl[$i]['la'] = $la; $tl[$i]['lo'] = $lo; }
                    $mergedPP = true; break;
                }
                if ($mergedPP) continue;
                $tl[] = ['t' => $v['s'], 'e' => $v['e'], 'k' => 'yard', 'title' => 'In yard · ' . $v['n'] . ((int)round($wk) > 0 ? ' · ' . ((int)round($wk) >= 60 ? intdiv((int)round($wk), 60) . ' h ' . ((int)round($wk) % 60) . ' m' : (int)round($wk) . ' m') . ' working' : ''), 'detail' => $stopM > 0 ? 'Truck stopped ' . ($stopM >= 60 ? intdiv($stopM, 60) . ' h ' . ($stopM % 60) . ' m' : $stopM . ' min') . ' inside the yard geofence' : 'Inside the yard geofence', 'la' => $la, 'lo' => $lo];
            }
        } catch (Throwable $e) { $notes[] = 'Yard time is not available.'; }
    } catch (Throwable $e) { $notes[] = 'GPS stops are not available.'; }
    // ---- gate scans of the truck(s)
    try {
        $in = "COALESCE(In_DateTime, CASE WHEN In_Date IS NOT NULL AND In_Time LIKE '[0-2][0-9]:[0-5][0-9]' THEN CAST(CONVERT(varchar(10), In_Date, 120) + ' ' + In_Time AS DATETIME) END)";
        $out = "COALESCE(Out_DateTime, CASE WHEN Out_Date IS NOT NULL AND Out_Time LIKE '[0-2][0-9]:[0-5][0-9]' THEN CAST(CONVERT(varchar(10), Out_Date, 120) + ' ' + Out_Time AS DATETIME) END)";
        $gq = $pdo->prepare("SELECT * FROM (SELECT Company, Truck, Gate_Location AS Loc, Operator, Comment, CONVERT(varchar(19), $in, 120) AS Ti, CONVERT(varchar(19), $out, 120) AS [To] FROM dbo.GateData WHERE LTRIM(RTRIM(Truck)) IN ($inV)) g
            WHERE (g.Ti >= :a AND g.Ti <= :b) OR (g.[To] >= :a2 AND g.[To] <= :b2) ORDER BY ISNULL(g.Ti, g.[To])");
        $gq->execute([':a' => $a, ':b' => $b, ':a2' => $a, ':b2' => $b]);
        foreach ($gq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $stats['gate']++; $side = $r['Ti'] && $r['To'] ? 'in/out' : ($r['Ti'] ? 'in' : 'out');
            $tl[] = ['t' => (string)($r['Ti'] ?: $r['To']), 'e' => $r['Ti'] && $r['To'] ? (string)$r['To'] : null, 'k' => 'gate', 'title' => 'Gate ' . $side . ' · ' . trim((string)$r['Loc']), 'detail' => trim((string)$r['Company'] . ((trim((string)$r['Comment']) !== '') ? ' · ' . trim((string)$r['Comment']) : ''))];
        }
    } catch (Throwable $e) { $notes[] = 'Gate scans are not available.'; }
    // ---- fuel purchases by the truck(s) that day (date only, no time on file)
    $fuel = [];
    try {
        $fq = $pdo->prepare("SELECT fd.Location, ISNULL(NULLIF(LTRIM(RTRIM(flx.StandardName)), ''), fd.Location) AS StdLoc, fd.Litres, LTRIM(RTRIM(fd.VehicleNumber)) AS V
            FROM " . fuel_detail_src() . " fd LEFT JOIN dbo.FuelLocationXref flx ON flx.RawName = fd.Location WHERE LTRIM(RTRIM(fd.VehicleNumber)) IN ($inV) AND fd.PurchaseDate = CAST(:d AS date) ORDER BY fd.id");
        $fq->execute([':d' => $day]);
        foreach ($fq->fetchAll(PDO::FETCH_ASSOC) as $r) { $fuel[] = ['loc' => (string)$r['StdLoc'], 'l' => (float)$r['Litres'], 'v' => (string)$r['V']]; $stats['fuelL'] += (float)$r['Litres']; }
    } catch (Throwable $e) { $notes[] = 'Fuel purchases are not available.'; }
    $tmw = ''; $emp = ''; $nm = '';
    try {
        $xq = $pdo->prepare("SELECT TOP 1 COALESCE(NULLIF(LTRIM(RTRIM(TMWDriverID)), ''), NULLIF(LTRIM(RTRIM(PNetDriverID)), '')) AS T, LTRIM(RTRIM(EmpCode)) AS E, EmployeeName AS N FROM dbo.PayrollEmployeeXref WHERE UPPER(LTRIM(RTRIM(PNetDriverID))) = UPPER(:u) ORDER BY CASE WHEN ISNULL(LTRIM(RTRIM(TMWDriverID)), '') = '' THEN 1 ELSE 0 END");
        $xq->execute([':u' => $u]); if ($x = $xq->fetch(PDO::FETCH_ASSOC)) { $tmw = (string)$x['T']; $emp = (string)$x['E']; $nm = (string)$x['N']; }
    } catch (Throwable $e) { }
    if ($tmw === '') $tmw = (string)$u;   // PNet ID and TMW driver ID are the same code (see sql/162), so the ELD username itself is the TMW ID when nothing is stored
    $inT = $unitList ? implode(',', array_map(function ($x) use ($pdo) { return $pdo->quote(strtoupper(str_replace('T', '', $x))); }, $unitList)) : "''";
    // ---- trailer hooks and drops, loaded and empty (dbo.OrderTrailerEvents, loaded from TMW trips): his driver ID or his truck on that leg
    try {   // SpeedGauge speeding incidents while he was logged in (km/h; loaded hourly, but incidents lag by up to a day)
        $sq = $pdo->prepare("SELECT CONVERT(varchar(19), IncidentTime, 120) AS t, Vehicle AS V, SpeedLimit AS L, Speed AS S, OverLimit AS O, Location AS Loc, Latitude AS La, Longitude AS Lo, MapUrl AS U
                             FROM dbo.vSpeedGaugeIncident WHERE TMWDriverID = :t AND IncidentTime >= :a AND IncidentTime <= :b ORDER BY IncidentTime");
        $sq->execute([':t' => $tmw, ':a' => $a, ':b' => $b]); $stats['spd'] = 0;
        foreach ($sq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $stats['spd']++;
            $tl[] = ['t' => (string)$r['t'], 'e' => null, 'k' => 'spd', 'title' => 'Speeding: ' . (int)round((float)$r['S']) . ' in a ' . (int)round((float)$r['L']) . ' (+' . (int)round((float)$r['O']) . ' km/h)', 'detail' => trim((string)$r['Loc']) . ' · truck ' . trim((string)$r['V']) . ' · SpeedGauge', 'warn' => (float)$r['O'] >= 20 ? 'Over the limit by ' . (int)round((float)$r['O']) . ' km/h' : null,
                    'la' => $r['La'] !== null ? (float)$r['La'] : null, 'lo' => $r['Lo'] !== null ? (float)$r['Lo'] : null, 'url' => trim((string)$r['U'])];
        }
    } catch (Throwable $e) { /* speeding is a bonus box: a missing view or grant must not break the day */ }
    try {   // PeopleNet ignition on / off alarms for his truck(s) while he was logged in (alarms only exist from Nov 17, 2026)
        $iq = $pdo->prepare("SELECT CONVERT(varchar(19), AlarmTimeLocal, 120) AS t, AlarmType AS A, VehicleNumber AS V, Location AS Loc, Latitude AS La, Longitude AS Lo
                             FROM dbo.vPNetAlarm WHERE AlarmType LIKE '%ignition%' AND AlarmTimeLocal >= :a AND AlarmTimeLocal <= :b AND (VehicleNumber IN ($inV) OR DriverID = :t) ORDER BY AlarmTimeLocal");
        $iq->execute([':a' => $a, ':b' => $b, ':t' => $tmw]); $stats['ign'] = 0;
        foreach ($iq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $stats['ign']++; $nm = trim((string)$r['A']); $off = preg_match('/off/i', $nm); $on = preg_match('/\bon\b/i', $nm);
            $tl[] = ['t' => (string)$r['t'], 'e' => null, 'k' => 'ign', 'title' => $off && !$on ? 'Ignition off' : ($on && !$off ? 'Ignition on' : $nm),
                     'detail' => trim((string)$r['Loc']) . ' · truck ' . trim((string)$r['V']) . ' · PeopleNet',
                     'la' => $r['La'] !== null ? (float)$r['La'] : null, 'lo' => $r['Lo'] !== null ? (float)$r['Lo'] : null];
        }
    } catch (Throwable $e) { /* alarms are a bonus: a missing view or grant must not break the day */ }
    try {   // PeopleNet "Speed" alarms from the truck itself (separate from SpeedGauge; the same event can appear in both)
        $pq = $pdo->prepare("SELECT CONVERT(varchar(19), AlarmTimeLocal, 120) AS t, VehicleNumber AS V, Location AS Loc, Latitude AS La, Longitude AS Lo
                             FROM dbo.vPNetAlarm WHERE AlarmType = 'Speed' AND AlarmTimeLocal >= :a AND AlarmTimeLocal <= :b AND (VehicleNumber IN ($inV) OR DriverID = :t) ORDER BY AlarmTimeLocal");
        $pq->execute([':a' => $a, ':b' => $b, ':t' => $tmw]);
        foreach ($pq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $stats['spd'] = (isset($stats['spd']) ? $stats['spd'] : 0) + 1;
            $tl[] = ['t' => (string)$r['t'], 'e' => null, 'k' => 'spd', 'title' => 'Speed alarm', 'detail' => trim((string)$r['Loc']) . ' · truck ' . trim((string)$r['V']) . ' · PeopleNet truck alarm', 'warn' => null,
                     'la' => $r['La'] !== null ? (float)$r['La'] : null, 'lo' => $r['Lo'] !== null ? (float)$r['Lo'] : null];
        }
    } catch (Throwable $e) { /* alarms are a bonus */ }
    try {   // PeopleNet "Sudden stop" / "Sudden start" alarms from the truck (hard braking and hard acceleration)
        $zq = $pdo->prepare("SELECT CONVERT(varchar(19), AlarmTimeLocal, 120) AS t, AlarmType AS A, VehicleNumber AS V, Location AS Loc, Latitude AS La, Longitude AS Lo
                             FROM dbo.vPNetAlarm WHERE AlarmType IN ('Sudden stop', 'Sudden start') AND AlarmTimeLocal >= :a AND AlarmTimeLocal <= :b AND (VehicleNumber IN ($inV) OR DriverID = :t) ORDER BY AlarmTimeLocal");
        $zq->execute([':a' => $a, ':b' => $b, ':t' => $tmw]);
        foreach ($zq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $tl[] = ['t' => (string)$r['t'], 'e' => null, 'k' => 'sud', 'title' => trim((string)$r['A']), 'detail' => trim((string)$r['Loc']) . ' · truck ' . trim((string)$r['V']) . ' · PeopleNet truck alarm', 'warn' => null,
                     'la' => $r['La'] !== null ? (float)$r['La'] : null, 'lo' => $r['Lo'] !== null ? (float)$r['Lo'] : null];
        }
    } catch (Throwable $e) { /* alarms are a bonus */ }
    try {   // PeopleNet trip start / end (the dispatch sent to the truck and closed), only for trips sent through PeopleNet Automated Workflow
        $dq = $pdo->prepare("SELECT CONVERT(varchar(19), EventTimeLocal, 120) AS t, EventType AS Ty, VehicleNumber AS V, [Order Number] AS O, Latitude AS La, Longitude AS Lo
                             FROM dbo.vPNetDispatchEvent WHERE EventType LIKE 'trip%' AND EventTimeLocal >= :a AND EventTimeLocal <= :b AND VehicleNumber IN ($inV) ORDER BY EventTimeLocal");
        $dq->execute([':a' => $a, ':b' => $b]);
        foreach ($dq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $end = stripos((string)$r['Ty'], 'end') !== false;
            $tl[] = ['t' => (string)$r['t'], 'e' => null, 'k' => 'trip', 'title' => $end ? 'Trip ended' : 'Trip started', 'detail' => trim(((string)$r['O'] !== '' ? 'order ' . trim((string)$r['O']) . ' · ' : '') . 'truck ' . trim((string)$r['V']) . ' · PeopleNet'),
                     'la' => $r['La'] !== null && (float)$r['La'] != 0 ? (float)$r['La'] : null, 'lo' => $r['Lo'] !== null && (float)$r['Lo'] != 0 ? (float)$r['Lo'] : null];
        }
    } catch (Throwable $e) { /* dispatch events are a bonus: a missing view or grant must not break the day */ }
    $trlSeen = [];
    try {
        $tq = $pdo->prepare("SELECT [Order Number] AS O, [Event] AS Ev, [Event Name] AS EvN, [Action] AS Ac, [Loaded] AS Ld, [Stop Status] AS SS, CONVERT(varchar(19), [Arrival], 120) AS Arr, CONVERT(varchar(19), [Departure], 120) AS Dep,
                    [Company ID] AS CID, [Company] AS Co, [Province] AS Pv, [Lat] AS La, [Long] AS Lo, [Cooney Yard] AS CY, [Trailer] AS Tr, [Tractor] AS Tc, [Driver ID] AS Dr
                FROM dbo.OrderTrailerEvents
                WHERE [Arrival] >= :a AND [Arrival] <= :b AND (([Driver ID] = :t AND :t2 <> '') OR REPLACE(UPPER(LTRIM(RTRIM([Tractor]))), 'T', '') IN ($inT))
                ORDER BY [Arrival]");
        $tq->execute([':a' => $a, ':b' => $b, ':t' => $tmw, ':t2' => $tmw]); $seenK = [];
        foreach ($tq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $kk3 = $r['Ev'] . '|' . trim((string)$r['Tr']) . '|' . $r['Arr']; if (isset($seenK[$kk3])) { if (trim((string)$r['O']) !== '') $tl[$seenK[$kk3]]['detail'] .= ', ' . trim((string)$r['O']); continue; }
            $tr = trim((string)$r['Tr']); $trlSeen[$tr] = 1; $nmP = trim((string)$r['Co']) . (trim((string)$r['CID']) !== '' ? ' (' . trim((string)$r['CID']) . ')' : '');
            $seenK[$kk3] = count($tl);
            $tl[] = ['t' => (string)$r['Arr'], 'e' => $r['Dep'] ?: null, 'k' => 'trl', 'tr' => strtoupper(preg_replace('/TK$/i', '', $tr)), 'ac' => trim((string)$r['Ac']), 'done' => trim((string)$r['SS']) === 'DNE' ? 1 : 0, 'title' => trim((string)$r['EvN']) . ' · Trailer ' . $tr . (trim((string)$r['SS']) === 'DNE' ? '' : ' (planned)'),
                     'detail' => $nmP . ((int)$r['CY'] === 1 ? ' · Cooney yard' : '') . (trim((string)$r['O']) !== '' ? ' · order ' . trim((string)$r['O']) : ' · no order'), 'la' => $r['La'] === null || (float)$r['La'] == 0 ? null : (float)$r['La'], 'lo' => $r['Lo'] === null || (float)$r['Lo'] == 0 ? null : (float)$r['Lo']];
        }
    } catch (Throwable $e) { $tl[] = ['t' => $a, 'e' => null, 'k' => 'note', 'title' => 'Trailer hooks and drops could not be read', 'detail' => substr(preg_replace('/\s+/', ' ', safe_err($e)), 0, 220)]; }
    // ---- Maintenance: his inspections (PSInspection, same data as Maintenance > Inspections), then PM / annual safety due dates and open defects for his truck and any trailer he inspected
    $maint = [];
    try {
        // who inspected: the names on his own truck's inspections that day; the trailer he hooked is inspected under the same name
        $nmQ = $pdo->prepare("SELECT DISTINCT LTRIM(RTRIM(ISNULL(InspectedByFirstName, ''))) AS F, LTRIM(RTRIM(ISNULL(InspectedByLastName, ''))) AS L FROM dbo.PSInspection WHERE InspectionDate = CAST(:d AS date) AND LTRIM(RTRIM(EquipmentID)) IN ($inV)");
        $nmQ->execute([':d' => $day]); $byName = ''; $nmPar = [];
        foreach ($nmQ->fetchAll(PDO::FETCH_ASSOC) as $k => $x) { if ($x['F'] === '' && $x['L'] === '') continue; $byName .= ' OR (LTRIM(RTRIM(ISNULL(i.InspectedByFirstName, \'\'))) = :f' . $k . ' AND LTRIM(RTRIM(ISNULL(i.InspectedByLastName, \'\'))) = :l' . $k . ')'; $nmPar[':f' . $k] = $x['F']; $nmPar[':l' . $k] = $x['L']; }
        $iq = $pdo->prepare("SELECT i.EquipmentID AS Eq, i.TMTUnitNumber AS Tmt, i.EquipmentType AS Ty, i.InspectionMoment AS Mo, CONVERT(varchar(19), i.InspectionEndLocal, 120) AS Fin, i.DurationSeconds AS Dur, i.IsSafe AS Safe, i.NumberOfDefects AS Nd, i.NumberOfMajorDefects AS Nm
            FROM dbo.PSInspection i WHERE i.InspectionDate = CAST(:d AS date) AND ISNULL(i.UnitMatch, '') <> 'Test' AND i.EquipmentID NOT IN ('Instinct', 'test')
              AND (CAST(i.DriverLoggedIn AS varchar(100)) = :u OR LTRIM(RTRIM(i.EquipmentID)) IN ($inV)" . $byName . ") ORDER BY i.InspectionEndLocal");
        $iq->execute([':d' => $day, ':u' => $u] + $nmPar); $mu = []; $MO = ['preTrip' => 'Pre-trip', 'interTrip' => 'Inter-trip', 'postTrip' => 'Post-trip'];
        foreach ($iq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $eq = trim((string)$r['Eq']); $stats['insp']++; $nd = (int)$r['Nd']; $nm2 = (int)$r['Nm']; $dur = (int)$r['Dur'];
            $mu[strtoupper(preg_replace('/TK$/i', '', $eq))] = ['eq' => $eq, 'tmt' => trim((string)$r['Tmt']), 'trailer' => stripos((string)$r['Ty'], 'trailer') !== false || stripos((string)$r['Ty'], 'tanker') !== false || !isset($units[$eq])];
            $e2 = (string)$r['Fin']; $t2 = $dur > 0 ? date('Y-m-d H:i:s', strtotime($e2) - $dur) : $e2;
            $tl[] = ['t' => $t2, 'e' => $dur > 0 ? $e2 : null, 'k' => 'insp', 'eq' => strtoupper(preg_replace('/TK$/i', '', $eq)), 'mo' => (string)$r['Mo'], 'res' => ($nd > 0 ? $nd . ' defect' . ($nd > 1 ? 's' : '') . ($nm2 > 0 ? ' (' . $nm2 . ' major)' : '') : 'no defects'), 'dur' => $dur, 'truck' => isset($units[$eq]), 'title' => ($MO[(string)$r['Mo']] ?? 'Inspection') . ' Inspection · ' . (isset($units[$eq]) ? 'Truck' : 'Trailer') . ($dur > 0 ? ' · ' . ($dur >= 60 ? intdiv($dur, 60) . ' min ' . ($dur % 60) . ' s' : $dur . ' s') : '') . ' · ' . ($nd > 0 ? $nd . ' defect' . ($nd > 1 ? 's' : '') . ($nm2 > 0 ? ' (' . $nm2 . ' major)' : '') : 'no defects'),
                     'detail' => (isset($units[$eq]) ? 'Truck' : 'Trailer') . ' ' . $eq . ((string)$r['Safe'] === '0' ? ' · marked not safe' : '')];
        }
        // an inspection that falls inside the pre-trip / post-trip On-duty block of his truck is folded into that one event
        foreach (['preTrip' => $preI, 'postTrip' => $postI] as $mo => $bi) {
            if ($bi === null) continue;
            $res = []; $durs = [];
            foreach ($tl as $i => $ev) {
                if (($ev['k'] ?? '') !== 'insp' || ($ev['mo'] ?? '') !== $mo || empty($ev['truck'])) continue;
                if (strtotime($ev['t']) < strtotime($tl[$bi]['t']) - 300 || strtotime($ev['t']) > strtotime($tl[$bi]['e']) + 600) continue;
                $res[] = $ev['res']; $durs[] = $ev['dur'] >= 60 ? intdiv($ev['dur'], 60) . ' min ' . ($ev['dur'] % 60) . ' s' : $ev['dur'] . ' s'; unset($tl[$i]);
            }
            if ($res) { $tl[$bi]['_res'] = implode(', ', array_unique($res)); $tl[$bi]['_dur'] = implode(' + ', $durs); }
        }
        $tl = array_values($tl);
        // one tidy title + one detail line per pre-trip / post-trip event: "Pre-trip · 15 min · no defects" / "Belleville Yard · Truck 2001 · Belleville, CA-ON · inspection 13 s + 34 s"
        foreach ($tl as $i => $ev) {
            if (empty($ev['hl']) || ($ev['k'] ?? '') !== 'eld') continue;
            $base = preg_replace('/\s*·\s*(\d+ h )?\d+ m$/', '', (string)$ev['detail']);
            if (!empty($ev['_res'])) $tl[$i]['title'] = ($ev['_lbl'] ?? 'Pre-trip') . ' Inspection · Truck · ' . trim(preg_replace('/^.*?·\s*/', '', $ev['title'])) . ' · ' . $ev['_res'];
            $tl[$i]['detail'] = implode(' · ', array_filter([$ev['_yard'] ?? '', $base, !empty($ev['_dur']) ? 'inspection ' . $ev['_dur'] : '']));
            unset($tl[$i]['_res'], $tl[$i]['_dur'], $tl[$i]['_yard'], $tl[$i]['_lbl']);
        }
        // inspection cross-checks against the trailer hooks / drops: an inspection on a trailer he did not have hooked at that time, and a trailer he pulled with no inspection logged for it
        $own2 = []; foreach ($tl as $i => $ev) { if (($ev['k'] ?? '') === 'trl' && !empty($ev['done'])) $own2[$ev['tr']][] = $i; }
        $spans = [];   // trailer => [[from, to], ...] when he had it hooked (a first event that is a Drop means it was already hooked at log-in)
        foreach ($own2 as $trN => $idxs) {
            usort($idxs, function ($x, $y) use ($tl) { return strcmp($tl[$x]['t'], $tl[$y]['t']); }); $cur = null; $first = true;
            foreach ($idxs as $i) { $ev = $tl[$i];
                if ($ev['ac'] === 'Hook') { if ($cur === null) $cur = $ev['t']; }
                else { $from = $cur !== null ? $cur : ($first ? $a : null); if ($from !== null) $spans[$trN][] = [$from, $ev['t'], $i]; $cur = null; }
                $first = false;
            }
            if ($cur !== null) $spans[$trN][] = [$cur, $b, null];
        }
        foreach ($tl as $i => $ev) {   // inspection of a trailer not hooked at that moment (only judged for trailers that have hook/drop events today)
            if (($ev['k'] ?? '') !== 'insp' || !empty($ev['truck']) || !isset($spans[$ev['eq'] ?? ''])) continue;
            $ok = false; foreach ($spans[$ev['eq']] as $sp) if (strtotime($ev['t']) >= strtotime($sp[0]) - 900 && strtotime($ev['t']) <= strtotime($sp[1]) + 900) { $ok = true; break; }
            if (!$ok) $tl[$i]['warn'] = 'Trailer ' . $ev['eq'] . ' was not hooked to his truck at this time';
        }
        // a trailer he pulled for 20+ minutes: the hook should have a pre-trip or inter-trip inspection on it, the drop a post-trip or inter-trip one (flag whichever is missing)
        $hasInsp = function ($trN, $moments, $from, $to) use (&$tl) {
            foreach ($tl as $ev) if (($ev['k'] ?? '') === 'insp' && ($ev['eq'] ?? '') === $trN && in_array($ev['mo'] ?? '', $moments, true) && strtotime($ev['t']) >= strtotime($from) && strtotime($ev['t']) <= strtotime($to)) return true;
            return false;
        };
        foreach ($spans as $trK => $sps) foreach ($sps as $sp) {   // (PHP turns a numeric key like '501' into an int, so cast it back before the strict compares below)
            $trN = (string)$trK; if ((strtotime($sp[1]) - strtotime($sp[0])) < 1200) continue;
            foreach ($tl as $i => $ev) {
                if (($ev['k'] ?? '') !== 'trl' || ($ev['tr'] ?? '') !== $trN || empty($ev['done'])) continue;
                if (($ev['ac'] ?? '') === 'Hook' && abs(strtotime($ev['t']) - strtotime($sp[0])) <= 60) {
                    if (!$hasInsp($trN, ['preTrip', 'interTrip'], date('Y-m-d H:i:s', strtotime($ev['t']) - 900), date('Y-m-d H:i:s', max(strtotime((string)($ev['e'] ?: $ev['t'])), strtotime($ev['t'])) + 1800))) $tl[$i]['warn'] = 'No pre-trip or inter-trip inspection logged on this trailer at the hook';
                }
                if (($ev['ac'] ?? '') === 'Drop' && $sp[2] === $i) {
                    if (!$hasInsp($trN, ['postTrip', 'interTrip'], date('Y-m-d H:i:s', strtotime($ev['t']) - 2700), date('Y-m-d H:i:s', strtotime($ev['t']) + 1800))) $tl[$i]['warn'] = 'No post-trip or inter-trip inspection logged on this trailer at the drop';
                }
            }
        }
        foreach (array_keys($trlSeen) as $trU) { $kU = strtoupper(preg_replace('/TK$/i', '', (string)$trU)); if ($trU !== '' && !isset($mu[$kU])) $mu[$kU] = ['eq' => $trU, 'tmt' => '', 'trailer' => true]; }
        foreach ($unitList as $x) { $k = strtoupper($bare($x)); if (!isset($mu[$k]) && !isset($mu[$k . 'T'])) $mu[$k . 'T'] = ['eq' => $bare($x), 'tmt' => '', 'trailer' => false]; }
        foreach ($mu as $m) {
            $cand = array_values(array_unique(array_filter([$m['eq'], $m['tmt'], strtoupper($m['eq']) . 'T', preg_replace('/T$/i', '', $m['eq']), preg_replace('/TK$/i', '', $m['eq']), preg_replace('/TK$/i', '', $m['eq']) . 'TK'])));
            $inU = implode(',', array_map(function ($x) use ($pdo) { return $pdo->quote($x); }, $cand));
            $blk = ['unit' => $m['eq'], 'trailer' => (bool)$m['trailer'], 'pm' => [], 'annual' => null, 'defects' => []];
            try {
                $svc = []; $oth = [];
                foreach ($pdo->query("SELECT [Component Code] AS CC, [Component] AS C, [Activity] AS A, CONVERT(varchar(10), [Last Done], 120) AS L, CONVERT(varchar(10), [Due Date], 120) AS D, [Due %] AS P, [Utilization Balance] AS B, [Meter] AS M
                    FROM dbo.PMDue WHERE LTRIM(RTRIM([Unit])) IN ($inU) ORDER BY [Component]")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $cc = strtoupper(trim((string)$r['CC'])); $cn = strtoupper(trim((string)$r['C']));
                    $isSv = (bool)preg_match($blk['trailer'] ? '/^TRAILER\s+SERVICE$/' : '/^(A|B|DT)\s+SERVICE$/', $cn);   // a truck shows A / B / DT, a trailer shows Trailer Service   // same PM Types as Maintenance > PM Status (Annual Safety comes from dbo.AnnualSafety below)
                    $row = ['c' => trim((string)$r['C']) !== '' ? trim((string)$r['C']) : trim((string)$r['CC']), 'd' => $r['D'], 'l' => $r['L'], 'p' => $r['P'] === null ? null : (float)$r['P'], 'b' => $r['B'] === null ? null : (float)$r['B'], 'm' => trim((string)$r['M']), 'sv' => $isSv ? 1 : 0];
                    if ($isSv) $svc[] = $row;
                }
                $blk['pm'] = array_merge($svc, $oth);
            } catch (Throwable $e) { }
            try {
                $r = $pdo->query("SELECT TOP 1 CONVERT(varchar(10), [Last Safety], 120) AS L, CONVERT(varchar(10), [Due Date], 120) AS D, [Due %] AS P, [Utilization Balance] AS B FROM dbo.AnnualSafety WHERE LTRIM(RTRIM([Unit])) IN ($inU) ORDER BY [Due Date]")->fetch(PDO::FETCH_ASSOC);
                if ($r) $blk['annual'] = ['d' => $r['D'], 'l' => $r['L'], 'p' => $r['P'] === null ? null : (float)$r['P'], 'b' => $r['B'] === null ? null : (float)$r['B']];
            } catch (Throwable $e) { }
            try {
                foreach ($pdo->query("SELECT TOP 6 ComponentName AS C, DefectDescription AS D, IsMajor AS M, CurrentStatus AS S, DaysSinceFirstSeen AS Dy FROM dbo.vPSInspectionDefectStatus WHERE IsOpen = 1 AND LTRIM(RTRIM(EquipmentID)) IN ($inU) ORDER BY IsMajor DESC, FirstSeenLocal")->fetchAll(PDO::FETCH_ASSOC) as $r)
                    $blk['defects'][] = ['c' => trim((string)$r['C']), 'd' => trim((string)$r['D']), 'm' => (int)$r['M'], 's' => (string)$r['S'], 'days' => $r['Dy'] === null ? null : (int)$r['Dy']];
            } catch (Throwable $e) { }
            $maint[] = $blk;
        }
    } catch (Throwable $e) { $notes[] = 'Inspection / maintenance data is not available.'; }
    // ---- who he is in the order and pay data
    $orders = [];
    // ---- pickups / deliveries of orders he ran (stops that arrived that day)
    if (true) {
        try {
            require_once __DIR__ . '/../../customer-summary/lib.php';
            $inT = $unitList ? implode(',', array_map(function ($x) use ($pdo) { return $pdo->quote(strtoupper(str_replace('T', '', $x))); }, $unitList)) : "''";
            [$db, $schema, ] = cs_split_table(cs_orders_table()); $pre = ($db ? "[$db]." : '') . "[$schema].";
            $oq = $pdo->prepare("SELECT LTRIM(RTRIM(s.[Order Number])) AS O, s.[Stop Type] AS ST, s.[Stop Status] AS SS, CONVERT(varchar(19), s.[Arrival], 120) AS Arr, CONVERT(varchar(19), s.[Departure], 120) AS Dep,
                    CONVERT(varchar(16), s.[Appt Earliest], 120) AS AE, CONVERT(varchar(16), s.[Appt Latest], 120) AS AL, s.[Minutes Late] AS ML, s.[Minutes On Site] AS OS,
                    s.[Stop Number] AS SN, o.[Bill To] AS BT, o.Shipper AS Sh, o.[Shipper City] AS ShC, o.Consignee AS Co, o.[Consignee City] AS CoC, o.[Billed Miles] AS BM, s.[Lat] AS SLa, s.[Long] AS SLo,
                    CASE WHEN (s.[Stop Type] = 'DRP' AND ((:t0 <> '' AND LTRIM(RTRIM(o.[Delivery DriverID])) = :t1) OR REPLACE(UPPER(LTRIM(RTRIM(o.[Delivery Tractor]))), 'T', '') IN ($inT)))
                           OR (s.[Stop Type] <> 'DRP' AND ((:t2 <> '' AND LTRIM(RTRIM(o.[Pickup DriverID])) = :t3) OR REPLACE(UPPER(LTRIM(RTRIM(o.[Pickup Tractor]))), 'T', '') IN ($inT))) THEN 1 ELSE 0 END AS Mine
                FROM {$pre}[OrderStops] s JOIN {$pre}[OrdersReporting] o ON o.[Order Number] = s.[Order Number]
                WHERE ((:u0 <> '' AND (LTRIM(RTRIM(o.[Pickup DriverID])) = :u1 OR LTRIM(RTRIM(o.[Delivery DriverID])) = :u2)) OR REPLACE(UPPER(LTRIM(RTRIM(o.[Pickup Tractor]))), 'T', '') IN ($inT) OR REPLACE(UPPER(LTRIM(RTRIM(o.[Delivery Tractor]))), 'T', '') IN ($inT))
                  AND s.[Arrival] >= :d0 AND s.[Arrival] < :d1 ORDER BY s.[Arrival]");
            $oq->execute([':t0' => $tmw, ':t1' => $tmw, ':t2' => $tmw, ':t3' => $tmw, ':u0' => $tmw, ':u1' => $tmw, ':u2' => $tmw, ':d0' => $a, ':d1' => $b]);
            $ordNos = []; $incl = [];
                $hv2 = function ($a1, $o1, $a2, $o2) { $p1 = deg2rad($a1); $p2 = deg2rad($a2); $h = sin(($p2 - $p1) / 2) ** 2 + cos($p1) * cos($p2) * sin(deg2rad($o2 - $o1) / 2) ** 2; return 12742000 * asin(min(1, sqrt($h))); };
                $gpsLive = function ($la, $lo, $arr, $dep, $pings, $pad = 14400) use ($hv2) {   // first stopped ping inside 250 m of the site near the arrival, last ping of that same visit
                    if (empty($pings) || !$la || !$lo || !$arr) return [null, null];
                    $t0 = strtotime($arr) - $pad; $t1 = ($dep ? strtotime($dep) : strtotime($arr)) + $pad; $ga = null; $gd = null; $first = null; $out1 = null;
                    foreach ($pings as $pg) {
                        $t = strtotime($pg['t']); if ($t < $t0 || $t > $t1 || $pg['la'] === null || $pg['lo'] === null) continue;
                        $in = $hv2((float)$la, (float)$lo, $pg['la'], $pg['lo']) <= 250;
                        if ($ga === null) { if ($in && ($pg['sp'] === null || $pg['sp'] <= 3)) $ga = $pg['t']; elseif ($in && $first === null) $first = $pg['t']; }
                        else { if ($in) $gd = $pg['t']; else { $out1 = $pg['t']; break; } }
                    }
                    if ($ga === null && $first !== null) $ga = $first;
                    if ($ga !== null && $out1 !== null && ($gd === null || strtotime($out1) - strtotime($gd) > 600)) $gd = $out1;   // a parked truck pings rarely: when the next ping is far later than the last one on site, the first ping away from the site is when it had left
                    if ($ga !== null && $dep) {   // still nothing: the first ping after TMW's departure (10 min grace) where the truck is moving again
                        $dt = strtotime($dep) - 600;
                        foreach ($pings as $pg) { $t = strtotime($pg['t']); if ($t < $dt || $t <= strtotime($ga)) continue; if ($t > $t1) break; if ($pg['sp'] !== null && $pg['sp'] > 3 && ($gd === null || $t > strtotime($gd))) { if ($gd === null || $t - strtotime($gd) > 600) $gd = $pg['t']; break; } }
                    }
                    return [$ga, $gd];
                };
            foreach ($oq->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (!(int)$r['Mine']) {   // not a leg TMW gives him: it is his only if HIS truck was stopped at that stop's site within an hour of the TMW times (e.g. an intermediate delivery on an order another truck finishes)
                    [$g0, $g1] = $gpsLive(isset($r['SLa']) && (float)$r['SLa'] != 0 ? $r['SLa'] : null, isset($r['SLo']) && (float)$r['SLo'] != 0 ? $r['SLo'] : null, (string)$r['Arr'], (string)$r['Dep'], $pings, 3600);
                    if ($g0 === null) continue;
                }
                $ordNos[trim((string)$r['O'])] = 1; $incl[trim((string)$r['O']) . '|' . substr((string)$r['Arr'], 0, 16)] = 1; $drp = trim((string)$r['ST']) === 'DRP'; $done = trim((string)$r['SS']) === 'DNE'; if ($drp) $stats['deliv']++; else $stats['pickup']++;
                $late = $r['ML'] !== null && $r['AL'] ? ((int)$r['ML'] > 0 ? ', ' . (int)$r['ML'] . ' min late' : ', on time') : '';
                $tl[] = ['t' => (string)$r['Arr'], 'e' => $r['Dep'] ?: null, 'k' => $drp ? 'drop' : 'pick', 'ord' => trim((string)$r['O']), 'sn' => trim((string)$r['SN']), 'late' => $r['ML'] !== null && $r['AL'] && (int)$r['ML'] > 0 ? (int)$r['ML'] : null, 'title' => ($drp ? 'Delivery' : 'Pickup') . ' · order ' . $r['O'] . ($done ? '' : ' (planned)'),
                         'detail' => preg_replace('/^[\s,·]+|[\s,·]+$/u', '', ($drp ? trim((string)$r['Co']) . ', ' . trim((string)$r['CoC']) : trim((string)$r['Sh']) . ', ' . trim((string)$r['ShC'])) . ($r['AL'] ? ' · appt ' . (substr((string)($r['AE'] ?: $r['AL']), 11, 5) === substr((string)$r['AL'], 11, 5) ? substr((string)$r['AL'], 11, 5) : substr((string)($r['AE'] ?: $r['AL']), 11, 5) . '-' . substr((string)$r['AL'], 11, 5)) : '') . $late . ($r['OS'] !== null ? ' · ' . (int)$r['OS'] . ' min on site' : ''))];
            }
            try {   // what the truck itself reported at those stops (PeopleNet dispatch events, dbo.vPNetStopVisit; only trips sent through PeopleNet Automated Workflow have them)
                if ($ordNos) {
                    $inPO = implode(',', array_map(function ($x) use ($pdo) { return $pdo->quote((string)$x); }, array_keys($ordNos)));
                    $how = function ($h) { $h = strtolower(trim((string)$h)); return $h === '' ? '' : ($h === 'manual' ? 'driver pressed' : ($h === 'required-guf-confirmed' ? 'driver confirmed prompt' : 'automatic')); };
                    $hm = function ($x) { return $x ? substr((string)$x, 11, 5) : ''; };
                    $pq = $pdo->query("SELECT LTRIM(RTRIM([Order Number])) AS O, LTRIM(RTRIM(CAST([Stop Number] AS varchar(30)))) AS SN, CONVERT(varchar(19), [PN Approaching], 120) AS PAp, CONVERT(varchar(19), [PN Arrived], 120) AS PA, CONVERT(varchar(19), [PN Departed], 120) AS PD,
                                       [PN Arrived How] AS HA, [PN Departed How] AS HD, [PN Minutes Late] AS ML, [PN Minutes On Site] AS OS, [Arrival Diff Min] AS AD, [Departure Diff Min] AS DD
                                       FROM dbo.vPNetStopVisit WHERE LTRIM(RTRIM([Order Number])) IN ($inPO) AND ([PN Arrived] IS NOT NULL OR [PN Departed] IS NOT NULL OR [PN Approaching] IS NOT NULL)");
                    $pnBy = []; foreach ($pq->fetchAll(PDO::FETCH_ASSOC) as $r) $pnBy[$r['O'] . '|' . $r['SN']] = $r;
                    foreach ($tl as $ti => $ev) {
                        if (!isset($ev['ord']) || !isset($pnBy[$ev['ord'] . '|' . $ev['sn']])) continue;
                        $r = $pnBy[$ev['ord'] . '|' . $ev['sn']]; $bits = [];
                        if ($r['PAp']) $bits[] = 'approaching ' . $hm($r['PAp']);
                        if ($r['PA']) $bits[] = 'arrived ' . $hm($r['PA']) . ($how($r['HA']) !== '' ? ' (' . $how($r['HA']) . ')' : '');
                        if ($r['PD']) $bits[] = 'departed ' . $hm($r['PD']) . ($how($r['HD']) !== '' ? ' (' . $how($r['HD']) . ')' : '');
                        if ($r['OS'] !== null) $bits[] = (int)$r['OS'] . ' min on site';
                        if ($r['ML'] !== null && (int)$r['ML'] > 0) $bits[] = (int)$r['ML'] . ' min late';
                        $tl[$ti]['pn'] = implode(' · ', $bits);
                        $ad = $r['AD'] !== null ? (int)$r['AD'] : null; $dd = $r['DD'] !== null ? (int)$r['DD'] : null;
                        if (($ad !== null && abs($ad) > 30) || ($dd !== null && abs($dd) > 30)) $tl[$ti]['pnw'] = 'TMW and the truck differ by ' . max(abs((int)$ad), abs((int)$dd)) . ' min';
                    }
                }
            } catch (Throwable $e) { /* PeopleNet stop times are a bonus: a missing view or grant must not break the day */ }
            // every TMW field of those orders (OrdersReporting) and each order's stops (OrderStops), for the TMW box
            if ($ordNos) {
                $inO = implode(',', array_map(function ($x) use ($pdo) { return $pdo->quote($x); }, array_keys($ordNos)));
                $fmt = function ($v) { if ($v === null) return ''; $v = trim((string)$v); if (preg_match('/^\d{4}-\d{2}-\d{2} 00:00:00(\.0+)?$/', $v)) return substr($v, 0, 10); if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}):\d{2}(\.\d+)?$/', $v, $mm)) return $mm[1]; return preg_match('/^-?\d+\.\d+$/', $v) ? rtrim(rtrim($v, '0'), '.') : $v; };
                $orows = $pdo->query("SELECT * FROM {$pre}[OrdersReporting] WHERE LTRIM(RTRIM([Order Number])) IN ($inO)")->fetchAll(PDO::FETCH_ASSOC);
                $srows = $pdo->query("SELECT * FROM {$pre}[OrderStops] WHERE LTRIM(RTRIM([Order Number])) IN ($inO) ORDER BY [Order Number], COALESCE([Arrival], [Appt Earliest], [Appt Latest])")->fetchAll(PDO::FETCH_ASSOC);
                $ob = []; foreach ($orows as $or) $ob[trim((string)$or['Order Number'])] = $or;
                $pickKey = function ($row, $cands) { foreach ($cands as $c) foreach ($row as $k => $v) if (strcasecmp(trim($k), $c) === 0 && trim((string)$v) !== '') return trim((string)$v); return ''; };
                $byO = []; $pCache = []; $addrCache = [];
                foreach ($srows as $sr) {
                    $no = trim((string)$sr['Order Number']); $drp = trim((string)$sr['Stop Type']) === 'DRP'; $o2 = $ob[$no] ?? [];
                    $nmx = $pickKey($sr, ['Stop Name', 'Location Name', 'Company Name', 'Company', 'Location', 'Name']); $cty = $pickKey($sr, ['Stop City', 'City']); $prv = $pickKey($sr, ['Stop State', 'State', 'Prov', 'Province']);
                    if ($nmx === '') { $nmx = trim((string)($drp ? ($o2['Consignee'] ?? '') : ($o2['Shipper'] ?? ''))); $cty = trim((string)($drp ? ($o2['Consignee City'] ?? '') : ($o2['Shipper City'] ?? ''))); }
                    // GPS arrive / depart come from the pings of the truck TMW says ran THIS stop (his pings when it is his truck, else that truck's own pings), never from dbo.OrderGpsStops (it keys a whole order to its delivery tractor)
                    $trk = strtoupper(preg_replace('/T$/i', '', $pickKey($sr, ['Tractor', 'Stop Tractor', 'Tractor ID']))); $drv = $pickKey($sr, ['Driver 1', 'Driver', 'Driver ID', 'DriverID']);
                    $arS = substr((string)($sr['Arrival'] ?? ''), 0, 19); $dpS = substr((string)($sr['Departure'] ?? ''), 0, 19); $mine = false;
                    $own = $trk === '' ? false : in_array($trk, array_map(function ($x) use ($bare) { return strtoupper($bare($x)); }, $unitList), true);
                    $mine = $own || isset($incl[$no . '|' . substr($arS, 0, 16)]); $ga = null; $gd = null;   // $mine is settled after the GPS lookup when TMW gives no tractor for the stop
                    $la0 = (isset($sr['Lat']) && (float)$sr['Lat'] != 0) ? $sr['Lat'] : ($drp ? ($o2['Consignee Lat'] ?? null) : ($o2['Shipper Lat'] ?? null)); $lo0 = (isset($sr['Long']) && (float)$sr['Long'] != 0) ? $sr['Long'] : ($drp ? ($o2['Consignee Long'] ?? null) : ($o2['Shipper Long'] ?? null));
                    $pp = $pings;
                    if (!$own && $trk !== '' && $arS !== '') {
                        $kk2 = $trk . '|' . substr($arS, 0, 10);
                        if (!isset($pCache[$kk2])) { $pCache[$kk2] = [];
                            try { $pq = $pdo->prepare("SELECT TOP 3000 CONVERT(varchar(19), GPSDateTime, 120) AS T, GPSSpeed AS Sp, Latitude AS La, Longitude AS Lo FROM dbo.vGPSPosition WHERE VehicleNumber IN (:v1, :v2) AND GPSDateTime >= :a AND GPSDateTime <= :b ORDER BY GPSDateTime");
                                  $pq->execute([':v1' => $trk, ':v2' => $trk . 'T', ':a' => date('Y-m-d H:i:s', strtotime($arS) - 4 * 3600), ':b' => date('Y-m-d H:i:s', strtotime($arS) + 12 * 3600)]);
                                  foreach ($pq->fetchAll(PDO::FETCH_ASSOC) as $r2) $pCache[$kk2][] = ['t' => $r2['T'], 'sp' => $r2['Sp'] === null ? null : (float)$r2['Sp'], 'la' => $r2['La'] === null ? null : (float)$r2['La'], 'lo' => $r2['Lo'] === null ? null : (float)$r2['Lo']];
                            } catch (Throwable $e) { } }
                        $pp = $pCache[$kk2];
                    }
                    // with no tractor on the stop, it is his only if HIS truck was actually stopped at the site within an hour of the TMW times
                    if ($arS !== '') { [$ga, $gd] = $gpsLive($la0, $lo0, $arS, $dpS, $pp, $trk === '' ? 3600 : 14400); if ($trk === '' && $ga !== null) $mine = true; }
                    $evc = ''; foreach ($sr as $k => $v) if (preg_match('/event/i', $k) && trim((string)$v) !== '') { if (preg_match('/code|^event$|id$/i', trim($k))) { $evc = trim((string)$v); break; } if ($evc === '') $evc = trim((string)$v); }
                    $byO[$no][] = ['type' => $drp ? 'Delivery' : 'Pickup', 'name' => $nmx . ($cty !== '' ? ' (' . $cty . ($prv !== '' ? ',' . $prv : '') . ')' : ''), 'arr' => $fmt($sr['Arrival'] ?? null), 'dep' => $fmt($sr['Departure'] ?? null),
                             'appt' => $fmt($sr['Appt Earliest'] ?? null) . (trim((string)($sr['Appt Latest'] ?? '')) !== '' ? ' - ' . substr($fmt($sr['Appt Latest']), 11) : ''), 'f' => (function ($r, $o, $isDrp) use ($fmt, $pdo, $pre, &$addrCache) {   // the stop's address block: company ID, name, address (looked up by company ID, as on Lists > Locations), province, postal, weight
                        $pk = function ($row, $rx, $not = null) use ($fmt) { foreach ($row as $k => $v) { $k = trim($k); if (preg_match($rx, $k) && !($not && preg_match($not, $k)) && $fmt($v) !== '') return $fmt($v); } return ''; };
                        $cid = $pk($r, '/^(company|location|stop|cmp)[ _]?(id|code)$/i') ?: $pk($r, '/(company|location)[ _]?(id|code)/i') ?: trim((string)($o[$isDrp ? 'Consignee ID' : 'Shipper ID'] ?? ''));
                        $nm = $pk($r, '/^(company|location|stop)?[ _]?name$/i') ?: trim((string)($o[$isDrp ? 'Consignee' : 'Shipper'] ?? ''));
                        if ($cid !== '' && !isset($addrCache[$cid])) { $addrCache[$cid] = [];
                            try { $aq = $pdo->prepare("SELECT TOP 1 Street, City, Prov, Postal, Nm FROM (
                                    SELECT LTRIM(RTRIM([Consignee ID])) AS Id, [Consignee Street Address] AS Street, [Consignee City] AS City, [Consignee Province] AS Prov, [Consignee Postal] AS Postal, [Consignee] AS Nm FROM {$pre}[OrdersReporting]
                                    UNION ALL
                                    SELECT LTRIM(RTRIM([Shipper ID])), [Shipper Street Address], [Shipper City], [Shipper Province], [Shipper Postal], [Shipper] FROM {$pre}[OrdersReporting]) a
                                  WHERE Id = :id AND ISNULL(Street, '') <> ''");
                                  $aq->execute([':id' => $cid]); $addrCache[$cid] = $aq->fetch(PDO::FETCH_ASSOC) ?: [];
                            } catch (Throwable $e) { } }
                        $ad = $addrCache[$cid] ?? [];
                        $out = []; foreach ([['Company ID', $cid], ['Name', $nm], ['Address', trim((string)($ad['Street'] ?? '')) . (trim((string)($ad['City'] ?? '')) !== '' ? ', ' . trim((string)$ad['City']) : '')], ['Province', trim((string)($ad['Prov'] ?? ''))], ['Postal', trim((string)($ad['Postal'] ?? ''))],
                                              ['Weight', $pk($r, '/weight/i', '/tare|unit/i') ?: $pk($o, '/^weight$/i')]] as $p2) if (trim((string)$p2[1], ' ,') !== '') $out[] = $p2; return $out; })($sr, $o2, $drp), 'ev' => $evc, 'trk' => $trk, 'drv' => $drv, 'mine' => $mine ? 1 : 0, 'ga' => $ga, 'gd' => $gd, 'late' => isset($sr['Minutes Late']) && $sr['Minutes Late'] !== null ? (int)$sr['Minutes Late'] : null, 'os' => isset($sr['Minutes On Site']) && $sr['Minutes On Site'] !== null ? (int)$sr['Minutes On Site'] : null, 'ss' => trim((string)($sr['Stop Status'] ?? ''))];
                }
                // a GPS stop that lines up with an order stop is that pickup / delivery: fold it into the pickup / delivery event (one event, GPS stop shown in its detail)
                foreach ($byO as $no => $sts) foreach ($sts as $st) {
                    if (empty($st['ga']) || empty($st['mine'])) continue; $g0 = strtotime($st['ga']); $g1 = strtotime($st['gd'] ?: $st['ga']);
                    foreach ($tl as $i => $ev) {
                        if (($ev['k'] ?? '') !== 'gps' || empty($ev['e']) || strtotime($ev['t']) > $g1 + 600 || strtotime($ev['e']) < $g0 - 600) continue;
                        $gm = (int)round((strtotime($ev['e']) - strtotime($ev['t'])) / 60); $hit = null;
                        foreach ($tl as $j => $ev2) {
                            if (!in_array($ev2['k'] ?? '', ['pick', 'drop'], true) || strpos((string)$ev2['title'], 'order ' . $no) === false || ($ev2['k'] === 'drop') !== ($st['type'] === 'Delivery') || !$st['arr'] || abs(strtotime($ev2['t']) - strtotime($st['arr'])) > 120) continue;
                            $hit = $j; break;
                        }
                        if ($hit !== null) {
                            $tl[$hit]['detail'] .= ' · truck stopped ' . ($gm >= 60 ? intdiv($gm, 60) . ' h ' . ($gm % 60) . ' m' : $gm . ' min') . ' (' . substr($ev['t'], 11, 5) . '-' . substr($ev['e'], 11, 5) . ')';
                            if (!isset($tl[$hit]['la']) && isset($ev['la'])) { $tl[$hit]['la'] = $ev['la']; $tl[$hit]['lo'] = $ev['lo']; }
                            unset($tl[$i]);
                        }
                        break;
                    }
                }
                // only what belongs to his day: drop stops another driver ran, and orders with none of his stops
                foreach ($orows as $or) { $no = trim((string)$or['Order Number']); $mineStops = array_values(array_filter($byO[$no] ?? [], function ($st) { return !empty($st['mine']); })); if (!$mineStops) continue; $orders[] = ['no' => $no, 'f' => [], 'stops' => $mineStops]; }
            }
        } catch (Throwable $e) { $notes[] = 'Orders / stops are not available (' . substr(trim(preg_replace('/\s+/', ' ', safe_err($e))), 0, 120) . ').'; }
    }
    if ($tmw === '') $notes[] = 'No TMW driver ID is linked to this ELD username, so orders are matched by his truck and log-in time only.';
    // ---- PNet scorecard (latest period on or before the day)
    $score = null;
    try {
        $sq = $pdo->prepare("SELECT TOP 1 * FROM dbo.PNetDriverData WHERE UPPER(LTRIM(RTRIM(DriverIDAlpha))) = UPPER(:u) AND ReportDate <= CAST(:d AS date) ORDER BY ReportDate DESC");
        $sq->execute([':u' => $u, ':d' => $day]);
        if ($r = $sq->fetch(PDO::FETCH_ASSOC)) {
            $rows = []; $skip = ['id', 'driveridalpha', 'driver', 'drivername', 'terminal', 'reportdate'];
            foreach ($r as $k => $v) { if ($v === null || $v === '' || in_array(strtolower($k), $skip, true) || (is_numeric($v) && (float)$v == 0)) continue; $rows[] = [trim(preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', (string)$k)), is_numeric($v) ? (string)round((float)$v, 2) : trim((string)$v)]; }
            $score = ['date' => substr((string)$r['ReportDate'], 0, 10), 'rows' => array_slice($rows, 0, 30)];
        }
    } catch (Throwable $e) { $notes[] = 'The PNet scorecard is not available.'; }
    // ---- pay for the period (only for people who can open Company Driver Pay)
    $pay = null;
    if ($emp !== '' && user_can_access_page('payroll-driver-pay')) {
        try {
            $pq = $pdo->prepare("SELECT TOP 1 CONVERT(varchar(10), PayPeriodEnd, 23) AS PE, Status, WorkbookTotal AS WT, JournalTotal AS JT, SettlementID AS S, JournalID AS J FROM dbo.vDriverPayCheck WHERE LTRIM(RTRIM(EmpCode)) = :e AND PayPeriodEnd >= CAST(:d AS date) ORDER BY PayPeriodEnd");
            $pq->execute([':e' => $emp, ':d' => $day]);
            if ($r = $pq->fetch(PDO::FETCH_ASSOC)) $pay = ['pe' => $r['PE'], 'status' => trim((string)$r['Status']), 'wt' => $r['WT'] === null ? null : (float)$r['WT'], 'jt' => $r['JT'] === null ? null : (float)$r['JT'], 'href' => BASE_URL . '/payroll/driver-pay/detail.php?' . ($r['S'] ? 's=' . (int)$r['S'] : 'j=' . (int)$r['J'])];
        } catch (Throwable $e) { $notes[] = 'Pay is not available.'; }
    }
    usort($tl, function ($x, $y) { $o = ['login' => 0, 'eld' => 1, 'logout' => 9]; return strcmp($x['t'], $y['t']) ?: (($o[$x['k']] ?? 5) <=> ($o[$y['k']] ?? 5)); });
    echo json_encode(['ok' => true, 'cyc' => ['rule' => $rule], 'avail' => $avail, 'cycle' => $cycle, 'active' => $active, 'win' => [$a, $b], 'units' => $unitList, 'name' => $nm, 'tl' => $tl, 'fuel' => $fuel, 'score' => $score, 'pay' => $pay, 'stats' => $stats, 'maint' => $maint, 'orders' => $orders, 'notes' => $notes], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('telematics/driver-log/day-data.php: ' . $e->getMessage());
    http_response_code(500); echo json_encode(['ok' => false, 'error' => 'The driver day could not be loaded.']);
}
