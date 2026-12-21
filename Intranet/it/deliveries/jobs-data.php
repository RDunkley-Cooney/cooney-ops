<?php
/**
 * Job Activity Report AJAX data endpoint. Reads ONLY the task tables:
 *   dbo.TaskHeader (one row per job), dbo.TaskDetails (Start/End steps per run),
 *   dbo.TaskExecutionLog (log lines per run).
 * Imports and exports are logged to these same tables, so every job is a "task" here.
 * Status is judged against each task's own schedule (ts_compute_status below).
 *
 * Modes: lookups (server names), summary (one row per task + stats),
 *        detail (paired Start/End runs for one task), log (TaskExecutionLog lines for one run).
 */

if (!defined('JOBS_DATA_LIB')) {   // the Overview includes this file only for ts_summary(), without answering a request
    define('API_ENDPOINT', true);
    require __DIR__ . '/../../includes/functions.php';
    require_page_access_json('it-deliveries');

    header('Content-Type: application/json');
}

const LOG_WINDOW_PAD_SECONDS = 120;
// Tasks that are SQL Agent jobs and write no TaskDetails rows: their run history is read from msdb.dbo.sysjobhistory (step_id = 0 is the job's overall
// outcome; SELECT on msdb.dbo.sysjobs / sysjobhistory is granted to report_ro and reporting_svc; msdb keeps about the last 12 hours). taskNumber => job name.
const SQL_AGENT_JOBS = [26 => 'OrdersReporting Quick Refresh'];
const LOG_WINDOW_FALLBACK_SECONDS = 1800;
const OVERDUE_GRACE_HOURS = 3;
const WEEKDAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

function ts_str($v) {
    return is_string($v) ? trim($v) : '';
}
function ts_valid_date($s) {
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}
function ts_parse_time(string $timeStr): ?array {
    if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($timeStr), $m)) {
        return null;
    }
    return [(int)$m[1], (int)$m[2]];
}

const MAX_ROWS = 500;

// The most recent point in time (at or before $now) that this task's schedule text says
// it should have run -- or null if ScheduleFrequency/ScheduleTime don't match a
// recognized pattern. See this file's header comment for the two confirmed patterns.
function ts_expected_last_run(string $frequency, string $timeStr, DateTime $now): ?DateTime {
    $time = ts_parse_time($timeStr);
    if ($time === null) return null;
    [$hour, $min] = $time;

    $freq = strtolower(trim($frequency));

    if ($freq === 'daily') {
        $candidate = (clone $now)->setTime($hour, $min, 0);
        if ($candidate > $now) {
            $candidate->modify('-1 day');
        }
        return $candidate;
    }

    $weekdayIdx = array_search($freq, WEEKDAYS, true);
    if ($weekdayIdx !== false) {
        $todayIdx = (int)$now->format('w'); // 0=Sunday .. 6=Saturday, matches WEEKDAYS order
        $daysAgo = ($todayIdx - $weekdayIdx + 7) % 7;
        $candidate = (clone $now)->modify("-$daysAgo days")->setTime($hour, $min, 0);
        if ($candidate > $now) {
            $candidate->modify('-7 days');
        }
        return $candidate;
    }

    return null; // unrecognized ScheduleFrequency text
}

// Interval schedules, e.g. ScheduleFrequency "Hourly" + ScheduleTime "Every 3 Hours" (or
// "Every 30 Minutes", "Every Hour"). Returns the interval in seconds, or null if the text
// isn't an interval schedule. Plain "Hourly" with no number means every 1 hour.
function ts_parse_interval(string $frequency, string $timeStr): ?int {
    $text = strtolower(trim($frequency . ' ' . $timeStr));
    if (preg_match('/every\s*(\d+)?\s*(hour|hr|minute|min)/', $text, $m)) {
        $n = ($m[1] !== '') ? (int)$m[1] : 1;
        if ($n <= 0) return null;
        return $n * (in_array($m[2], ['hour', 'hr'], true) ? 3600 : 60);
    }
    if (strtolower(trim($frequency)) === 'hourly') return 3600;
    return null;
}


// A continuously running service (Type Service, or a Continuous schedule) never "finishes" a run, so its last START says nothing about whether it
// is alive. Task 19 (Platform Science consumer) updates its own TaskHeader row every 15 minutes (its log is quieter: one line an hour, and only when
// something happened), so the age of that update is the check-in. Returns [HbTime, HbAgeMin] or null. The column holding the update time is not named
// in the notes, so it is found by name (updated / last run / last time); the age is worked out in SQL, so the web server's clock and time zone do not matter.
function ts_service_checkin(PDO $pdo, int $taskNumber): ?array {
    try {
        $st = $pdo->prepare('SELECT TOP 1 * FROM dbo.TaskHeader WHERE taskNumber = :n');
        $st->execute([':n' => $taskNumber]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        $best = null; $bestT = 0;   // the check-in is the newest time on the row (LastChecked, every 15 minutes); LastRunTime-type columns hold only the start of the day, and FileDate is when the last message came
        foreach ($r as $k => $v) { if ($v && preg_match('/^[A-Za-z0-9_]+$/', (string)$k) && preg_match('/updat|check|last|run|time|date/i', (string)$k) && !preg_match('/file|next|expect|creat/i', (string)$k) && ($t = strtotime((string)$v)) && $t > $bestT) { $best = $k; $bestT = $t; } }
        if ($best !== null) {
            $q = $pdo->query("SELECT CONVERT(varchar(19), [$best], 120) AS T, DATEDIFF(MINUTE, [$best], GETDATE()) AS A FROM dbo.TaskHeader WHERE taskNumber = " . (int)$taskNumber)->fetch(PDO::FETCH_ASSOC);
            return $q ? ['HbTime' => $q['T'], 'HbAgeMin' => (int)$q['A']] : null;
        }
    } catch (Throwable $e) { }
    return null;
}
// Every TaskHeader row's LastChecked is a heartbeat: a task that logs only a daily Start/End and summary (Task 28 Ontario511Loader every 5 min, Task 19
// Platform Science) still updates LastChecked on every pass. Returns [taskNumber => [time, age in minutes]]; empty when the column is not there.
function ts_checkins_all(PDO $pdo): array {
    $out = [];
    try {
        foreach ($pdo->query("SELECT taskNumber, CONVERT(varchar(19), LastChecked, 120) AS T, DATEDIFF(MINUTE, LastChecked, GETDATE()) AS A FROM dbo.TaskHeader WHERE LastChecked IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['taskNumber']] = ['T' => $r['T'], 'A' => (int)$r['A']];
        }
    } catch (Throwable $e) { }
    return $out;
}
function ts_is_service(array $t): bool {
    return strcasecmp(trim((string)($t['Type'] ?? '')), 'Service') === 0 || stripos((string)($t['ScheduleFrequency'] ?? ''), 'continuous') !== false;
}

// Computes Status (+ the expected-last-run timestamp it was judged against, for display)
// for one TaskHeader row given its RunCount/LastRunTime from TaskDetails.
function ts_compute_status(array $task, DateTime $now): array {
    if (!(int)$task['Active']) {
        return ['Status' => 'Disabled', 'ExpectedLastRun' => null];
    }
    // The task's own last result (TaskHeader.LastStatus, written by the task at the end of a run): a run that finished FAILED shows as
    // Failed, even though it ran on time. It clears itself when the next run finishes OK.
    if (stripos(trim((string)($task['LastStatus'] ?? '')), 'FAIL') === 0) {
        return ['Status' => 'Failed', 'ExpectedLastRun' => null];
    }
    // A continuous service (Type Service, or a Continuous schedule): alive while it keeps logging. Task 19 checks in every 15 minutes, so a
    // TaskHeader update older than 45 minutes means it has stopped. (Age is worked out in SQL, so the web server's clock does not matter.)
    if (($task['HbAgeMin'] ?? null) !== null && $task['HbAgeMin'] !== '') {
        $expectedStr = (clone $now)->modify('-45 minutes')->format('Y-m-d H:i:s');
        return ['Status' => ((int)$task['HbAgeMin'] > 45) ? 'Overdue' : 'OK', 'ExpectedLastRun' => $expectedStr];
    }

    if ((int)$task['RunCount'] === 0) {
        return ['Status' => 'Never Run', 'ExpectedLastRun' => null];
    }


    // Interval schedules: judged by the age of the last run against the interval itself
    // (OK within one interval; Due within one more interval, capped at the grace period;
    // Overdue beyond that) -- there is no fixed clock time to compare against.
    $interval = ts_parse_interval((string)$task['ScheduleFrequency'], (string)$task['ScheduleTime']);
    if ($interval !== null) {
        $expectedAt = (clone $now)->modify('-' . $interval . ' seconds');
        $expectedStr = $expectedAt->format('Y-m-d H:i:s');
        // A heartbeat (TaskHeader.LastChecked) newer than the last logged run is the proof the task is alive: OK within 2 intervals, Overdue after 3
        $hbMin = ($task['ChkAgeMin'] ?? null) !== null && $task['ChkAgeMin'] !== '' ? (int)$task['ChkAgeMin'] : null;
        $logMin = !empty($task['LastRunTime']) ? (int)floor(($now->getTimestamp() - strtotime((string)$task['LastRunTime'])) / 60) : null;
        if ($hbMin !== null && ($logMin === null || $hbMin < $logMin)) {
            $iv = max(1, (int)round($interval / 60));
            return ['Status' => $hbMin > 3 * $iv ? 'Overdue' : ($hbMin > 2 * $iv ? 'Due' : 'OK'), 'ExpectedLastRun' => $expectedStr];
        }
        $lastRun = $task['LastRunTime'] ? new DateTime((string)$task['LastRunTime']) : null;
        if ($lastRun !== null && $lastRun >= $expectedAt) {
            return ['Status' => 'OK', 'ExpectedLastRun' => $expectedStr];
        }
        $graceSecs = min($interval, OVERDUE_GRACE_HOURS * 3600);
        $ageSecs = $lastRun !== null ? $now->getTimestamp() - $lastRun->getTimestamp() : PHP_INT_MAX;
        return ['Status' => ($ageSecs > $interval + $graceSecs) ? 'Overdue' : 'Due', 'ExpectedLastRun' => $expectedStr];
    }

    $expected = ts_expected_last_run((string)$task['ScheduleFrequency'], (string)$task['ScheduleTime'], $now);
    if ($expected === null) {
        return ['Status' => 'Unrecognized', 'ExpectedLastRun' => null];
    }

    $lastRun = $task['LastRunTime'] ? new DateTime((string)$task['LastRunTime']) : null;
    if (!empty($task['ChkTime']) && ($lastRun === null || strtotime((string)$task['ChkTime']) > $lastRun->getTimestamp())) $lastRun = new DateTime((string)$task['ChkTime']);   // the later of the heartbeat and the last logged run
    $expectedStr = $expected->format('Y-m-d H:i:s');

    if ($lastRun !== null && $lastRun >= $expected) {
        return ['Status' => 'OK', 'ExpectedLastRun' => $expectedStr];
    }

    $hoursLate = ($now->getTimestamp() - $expected->getTimestamp()) / 3600;
    if ($hoursLate > OVERDUE_GRACE_HOURS) {
        return ['Status' => 'Overdue', 'ExpectedLastRun' => $expectedStr];
    }
    return ['Status' => 'Due', 'ExpectedLastRun' => $expectedStr];
}

// Pairs one task's raw TaskDetails step rows into one row per run. $rows must already be
// in chronological order (oldest first). Each End Task pairs with the NEAREST still-open
// Start Task (LIFO -- last opened, first closed), not the oldest: a task that once crashed
// or was killed between its Start Task and End Task steps leaves that Start permanently
// unmatched, and FIFO (oldest-first) would let that one stale Start silently steal every
// later run's End Task from then on -- pairing each new End with an ever-older, wrong
// Start, and leaving the most recent (actually completed) run's own Start stuck showing as
// "still running" forever. LIFO instead keeps matching adjacent runs correctly and leaves
// only the genuinely orphaned old Start flagged on its own, which is what really happened.
//
// Returns rows shaped { MatchType, StartTime, EndTime, ServerName, ServerIPAddress,
// Duration, Description, TaskStep, TieID }, newest first. MatchType is one of:
//   'paired'    - a Start Task and its End Task, both found
//   'start-only'- a Start Task with no End Task yet (the run is presumably still going, or
//                 never logged one)
//   'end-only'  - an End Task with no Start Task found (e.g. the Start fell outside the
//                 selected date range, or was never logged)
//   'other'     - TaskStep text that isn't "Start Task" or "End Task" -- shown as its own
//                 row rather than guessed into either side of a pair
// TieID carries the row's own taskID (End Task's if paired) so the UI can break ties
// between runs that landed on the same displayed time, in actual logged order.
function ts_pair_task_steps(array $rows): array {
    $openStarts = [];
    $out = [];

    foreach ($rows as $r) {
        $step = strtolower(trim((string)$r['TaskStep']));
        if ($step === 'start task') {
            $openStarts[] = $r;
        } elseif ($step === 'end task') {
            $start = array_pop($openStarts); // nearest still-open Start Task, if any
            $out[] = [
                'MatchType' => $start ? 'paired' : 'end-only',
                'StartTime' => $start ? $start['TaskTime'] : null,
                'EndTime' => $r['TaskTime'],
                'ServerName' => $r['ServerName'],
                'ServerIPAddress' => $r['ServerIPAddress'],
                'Duration' => $r['Duration'],
                'Description' => $r['Description'],
                'TaskStep' => null,
                'TieID' => (int)$r['taskID'],
            ];
        } else {
            $out[] = [
                'MatchType' => 'other',
                'StartTime' => $r['TaskTime'],
                'EndTime' => null,
                'ServerName' => $r['ServerName'],
                'ServerIPAddress' => $r['ServerIPAddress'],
                'Duration' => $r['Duration'],
                'Description' => $r['Description'],
                'TaskStep' => $r['TaskStep'],
                'TieID' => (int)$r['taskID'],
            ];
        }
    }
    // Any Start Task left open never got a matching End Task in this fetch.
    foreach ($openStarts as $start) {
        $out[] = [
            'MatchType' => 'start-only',
            'StartTime' => $start['TaskTime'],
            'EndTime' => null,
            'ServerName' => $start['ServerName'],
            'ServerIPAddress' => $start['ServerIPAddress'],
            'Duration' => null,
            'Description' => $start['Description'],
            'TaskStep' => null,
            'TieID' => (int)$start['taskID'],
        ];
    }

    // Newest first, same convention as every other report's default table sort; TieID
    // breaks ties between runs that land on the same displayed timestamp.
    usort($out, function ($a, $b) {
        $at = $a['EndTime'] ?? $a['StartTime'];
        $bt = $b['EndTime'] ?? $b['StartTime'];
        $cmp = strcmp((string)$bt, (string)$at);
        return $cmp !== 0 ? $cmp : ($b['TieID'] <=> $a['TieID']);
    });
    return $out;
}


function ts_summary(PDO $pdo, string $server = '', string $active = 'all'): array {
    $jobs = [];
    $now = new DateTime();

    {
        $where = '1=1';
        $params = [];
        if ($server !== '') { $where .= ' AND th.ServerName = :server'; $params[':server'] = $server; }
        if ($active === 'active') $where .= ' AND th.Active = 1';
        elseif ($active === 'disabled') $where .= ' AND th.Active = 0';
        $stmt = $pdo->prepare("
            SELECT
                th.taskNumber, th.Name, th.Type, th.Description, th.ServerName,
                th.ScheduleFrequency, th.ScheduleTime, th.Active, th.DisabledDate, th.LastStatus, th.LastMessage,
                d.LastRunTime, ISNULL(d.RunCount, 0) AS RunCount
            FROM dbo.TaskHeader th
            OUTER APPLY (
                SELECT MAX(td.TaskTime) AS LastRunTime, COUNT(*) AS RunCount
                FROM dbo.TaskDetails td
                WHERE td.taskNumber = CAST(th.taskNumber AS varchar(3))
            ) d
            WHERE $where
        ");
        $stmt->execute($params);
        $taskRows = $stmt->fetchAll();   // read this result set fully before running another query on the connection
        $chk = ts_checkins_all($pdo);
        foreach ($taskRows as $t) {
            if (ts_is_service($t) && ($hb = ts_service_checkin($pdo, (int)$t['taskNumber']))) { $t['HbTime'] = $hb['HbTime']; $t['HbAgeMin'] = $hb['HbAgeMin']; }
            elseif (isset($chk[(int)$t['taskNumber']])) { $t['ChkTime'] = $chk[(int)$t['taskNumber']]['T']; $t['ChkAgeMin'] = $chk[(int)$t['taskNumber']]['A']; }
            $c = ts_compute_status($t, $now);
            $sched = trim((string)$t['ScheduleFrequency']);
            $tm = trim((string)$t['ScheduleTime']);
            if ($tm !== '') $sched .= (ts_parse_time($tm) !== null ? ' @ ' : ' - ') . $tm;
            $jobs[] = [
                'Kind' => 'Task', 'JobID' => (string)(int)$t['taskNumber'],
                'TaskNumber' => (int)$t['taskNumber'],
                'Name' => $t['Name'], 'SubType' => $t['Type'],
                'Description' => $t['Description'], 'ServerName' => $t['ServerName'],
                'Schedule' => $sched, 'LastRunTime' => !empty($t['HbTime']) ? $t['HbTime'] : (!empty($t['ChkTime']) && (empty($t['LastRunTime']) || strtotime((string)$t['ChkTime']) > strtotime((string)$t['LastRunTime'])) ? $t['ChkTime'] : $t['LastRunTime']),   // a service's "last run" is its latest check-in; any other task shows the later of its heartbeat and its last logged run
                'Status' => $c['Status'], 'ExpectedLastRun' => $c['ExpectedLastRun'],
                'DisabledDate' => $t['DisabledDate'], 'LastMessage' => $c['Status'] === 'Failed' ? trim((string)$t['LastMessage']) : '',
            ];
        }
    }
    return $jobs;
}

if (defined('JOBS_DATA_LIB')) return;

try {
    $pdo = get_pdo();
    $mode = ts_str($_GET['mode'] ?? 'summary');

    if ($mode === 'lookups') {
        $servers = $pdo->query("
            SELECT DISTINCT ServerName FROM dbo.TaskHeader
            WHERE ServerName IS NOT NULL AND ServerName <> '' ORDER BY ServerName
        ")->fetchAll(PDO::FETCH_COLUMN);
        echo json_encode(['servers' => $servers]);
        exit;
    }

    if ($mode === 'detail') {
        $kind = ts_str($_GET['kind'] ?? '');
        $id = ts_str($_GET['id'] ?? '');
        if ($id === '' || $kind !== 'Task') {
            http_response_code(400);
            echo json_encode(['error' => 'Missing or invalid job.']);
            exit;
        }
        $startDt = ts_str($_GET['startDt'] ?? '');
        $endDt = ts_str($_GET['endDt'] ?? '');
        $ranged = ts_valid_date($startDt) && ts_valid_date($endDt);

        if ($kind === 'Task') {
            $taskNumber = (int)$id;
            if ($taskNumber <= 0) {
                http_response_code(400);
                echo json_encode(['error' => 'Missing or invalid job.']);
                exit;
            }
            $where = 'taskNumber = :taskNumber';
            $params = [':taskNumber' => (string)$taskNumber];
            if ($ranged) {
                $where .= ' AND (TaskTime IS NULL OR CAST(TaskTime AS DATE) BETWEEN :startDt AND :endDt)';
                $params[':startDt'] = $startDt;
                $params[':endDt'] = $endDt;
            }
            if (isset(SQL_AGENT_JOBS[$taskNumber])) {
                try {
                    $aw = ''; $ap = [':j' => SQL_AGENT_JOBS[$taskNumber]];
                    if ($ranged) { $aw = ' AND CAST(msdb.dbo.agent_datetime(h.run_date, h.run_time) AS date) BETWEEN :s AND :e'; $ap[':s'] = $startDt; $ap[':e'] = $endDt; }
                    $aq = $pdo->prepare("SELECT TOP (" . MAX_ROWS . ") h.instance_id AS id, h.run_status AS st, h.run_duration AS dur, h.server AS srv, h.message AS msg,
                            CONVERT(varchar(19), msdb.dbo.agent_datetime(h.run_date, h.run_time), 120) AS startT
                        FROM msdb.dbo.sysjobhistory h JOIN msdb.dbo.sysjobs j ON j.job_id = h.job_id
                        WHERE j.name = :j AND h.step_id = 0$aw ORDER BY h.instance_id DESC");
                    $aq->execute($ap); $ar = [];
                    foreach ($aq->fetchAll() as $a) {
                        $d = (int)$a['dur']; $secs = intdiv($d, 10000) * 3600 + intdiv($d % 10000, 100) * 60 + $d % 100;
                        $ar[] = ['MatchType' => 'paired', 'StartTime' => $a['startT'], 'EndTime' => date('Y-m-d H:i:s', strtotime((string)$a['startT']) + $secs),
                                 'ServerName' => trim((string)$a['srv']), 'ServerIPAddress' => '', 'Duration' => sprintf('%02d:%02d:%02d', intdiv($secs, 3600), intdiv($secs % 3600, 60), $secs % 60),
                                 'Description' => trim((string)$a['msg']), 'TaskStep' => null, 'TieID' => (int)$a['id'], 'RunStatus' => ((int)$a['st'] === 1) ? 'OK' : (((int)$a['st'] === 0) ? 'Failed' : 'Warning'), 'Agent' => true];
                    }
                    if ($ar) { echo json_encode(['rows' => $ar, 'header' => null]); exit; }
                } catch (Throwable $e) { error_log('it/deliveries/jobs-data.php agent history: ' . $e->getMessage()); }
            }
            // One row per run from the Data chat's dbo.vTaskRun. Status (Running / OK / Warning / Failed / Stopped) and Reason are passed through exactly as given:
            // nothing is worked out here from Start / End rows. A run with no end that a later run replaced already arrives as Failed or Stopped, past days included.
            $runs = [];
            try {
                $rw = 'TaskNumber = :t'; $rp = [':t' => $taskNumber];
                if ($ranged) { $rw .= ' AND CAST(StartedAt AS date) BETWEEN :s AND :e'; $rp[':s'] = $startDt; $rp[':e'] = $endDt; }
                $stmt = $pdo->prepare("SELECT TOP (" . MAX_ROWS . ") RunID, TaskNumber, TaskName, ServerName, CONVERT(varchar(19), StartedAt, 120) AS StartedAt, CONVERT(varchar(19), EndedAt, 120) AS EndedAt, Seconds, Status, Reason, Errors, Warnings,
                        CONVERT(varchar(19), LastLogAt, 120) AS LastLogAt, LastMessage, CONVERT(varchar(19), NextStartAt, 120) AS NextStartAt
                    FROM dbo.vTaskRun WHERE $rw ORDER BY StartedAt DESC, RunID DESC");
                $stmt->execute($rp);
                foreach ($stmt->fetchAll() as $q) {
                    $runs[] = ['TieID' => (int)$q['RunID'], 'RunID' => (int)$q['RunID'], 'StartTime' => $q['StartedAt'], 'EndTime' => $q['EndedAt'], 'ServerName' => trim((string)$q['ServerName']),
                               'Seconds' => $q['Seconds'] === null ? null : (int)$q['Seconds'], 'RunStatus' => trim((string)$q['Status']), 'Reason' => trim((string)$q['Reason']),
                               'Errors' => $q['Errors'] === null ? null : (int)$q['Errors'], 'Warnings' => $q['Warnings'] === null ? null : (int)$q['Warnings'],
                               'LastLogAt' => $q['LastLogAt'], 'LastMessage' => trim((string)$q['LastMessage']), 'NextStartAt' => $q['NextStartAt']];
                }
            } catch (Throwable $e) {
                error_log('it/deliveries/jobs-data.php vTaskRun: ' . $e->getMessage());
                http_response_code(500); echo json_encode(['error' => 'The task runs could not be read (dbo.vTaskRun).']); exit;
            }
            $hdr = null;
            if (!$runs) {   // a task that only checks in (no Start / End Task rows): show what its TaskHeader says instead of an empty list
                try {
                    $hq = $pdo->prepare("SELECT CONVERT(varchar(19), LastChecked, 120) AS C, LastStatus AS S, LastMessage AS M FROM dbo.TaskHeader WHERE taskNumber = :t");
                    $hq->execute([':t' => $taskNumber]); $hr = $hq->fetch();
                    if ($hr) $hdr = ['LastChecked' => $hr['C'], 'LastStatus' => trim((string)$hr['S']), 'LastMessage' => trim((string)$hr['M'])];
                } catch (Throwable $e) { $hdr = null; }
            }
            echo json_encode(['rows' => $runs, 'header' => $hdr]);
            exit;
        }
    }

    if ($mode === 'log') {
        $taskNumber = (int)($_GET['taskNumber'] ?? 0);
        if ($taskNumber <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'Missing or invalid taskNumber.']);
            exit;
        }
        $openEnded = false;
        $start = ts_str($_GET['start'] ?? '');
        $end = ts_str($_GET['end'] ?? '');
        try { $startTs = $start !== '' ? new DateTime($start) : null; } catch (Throwable $e) { $startTs = null; }
        try { $endTs = $end !== '' ? new DateTime($end) : null; } catch (Throwable $e) { $endTs = null; }

        if ($startTs && $endTs) {
            $lo = (clone $startTs)->modify('-' . LOG_WINDOW_PAD_SECONDS . ' seconds');
            $hi = (clone $endTs)->modify('+' . LOG_WINDOW_PAD_SECONDS . ' seconds');
        } elseif ($startTs) {
            // A start with no end is either a run that crashed or one that is still going (a continuous service such as Task 19 starts once and then
            // logs a status line every 15 minutes). Its log runs until the task's next logged step; if there is none it is still running, so no upper bound.
            $lo = clone $startTs;
            $hi = (clone $startTs)->modify('+' . LOG_WINDOW_FALLBACK_SECONDS . ' seconds');
            try {
                $nx = $pdo->prepare("SELECT CONVERT(varchar(19), MIN(TaskTime), 120) FROM dbo.TaskDetails WHERE taskNumber = CAST(:t AS varchar(3)) AND TaskTime > :s");
                $nx->execute([':t' => $taskNumber, ':s' => $startTs->format('Y-m-d H:i:s')]);
                $next = $nx->fetchColumn();
                if ($next) { $hi = (new DateTime((string)$next))->modify('+' . LOG_WINDOW_PAD_SECONDS . ' seconds'); }
                else { $hi = null; $openEnded = true; }
            } catch (Throwable $e) { }
        } elseif ($endTs) {
            $lo = (clone $endTs)->modify('-' . LOG_WINDOW_FALLBACK_SECONDS . ' seconds');
            $hi = clone $endTs;
        } else {
            $lo = $hi = null;
        }
        $where = 'TaskNumber = :taskNumber';
        $params = [':taskNumber' => $taskNumber];
        if ($lo && !$hi) {   // still running: everything since the start
            $where .= ' AND LogDateTime >= :lo';
            $params[':lo'] = $lo->format('Y-m-d H:i:s');
        } elseif ($lo && $hi) {
            $where .= ' AND LogDateTime BETWEEN :lo AND :hi';
            $params[':lo'] = $lo->format('Y-m-d H:i:s');
            $params[':hi'] = $hi->format('Y-m-d H:i:s');
        }
        $stmt = $pdo->prepare("
            SELECT TOP (" . MAX_ROWS . ")
                LogDateTime, LogLevel, LogMessage, ServerName, ServerIPAddress
            FROM dbo.TaskExecutionLog
            WHERE $where
            ORDER BY LogDateTime " . ($openEnded ? 'DESC, LogID DESC' : 'ASC, LogID ASC') . "
        ");
        $stmt->execute($params);
        $logRows = $stmt->fetchAll();
        if ($openEnded) $logRows = array_reverse($logRows);   // a still-running run can pass the row cap: keep the newest, oldest first
        echo json_encode(['rows' => $logRows]);
        exit;
    }

    // ---- summary mode ----
    $server = ts_str($_GET['server'] ?? '');
    $active = ts_str($_GET['active'] ?? 'all');
    if (!in_array($active, ['all', 'active', 'disabled'], true)) $active = 'all';
    $status = ts_str($_GET['status'] ?? 'all');
    $search = mb_strtolower(ts_str($_GET['search'] ?? ''));

    $jobs = ts_summary($pdo, $server, $active);
    // the selected dates: runs, failed runs and warnings per task in that window (dbo.vTaskRun and the task log, the same sources as Exceptions)
    $pd1 = ts_str($_GET['startDt'] ?? ''); $pd2 = ts_str($_GET['endDt'] ?? '');
    if (!ts_valid_date($pd1)) $pd1 = date('Y-m-d'); if (!ts_valid_date($pd2)) $pd2 = date('Y-m-d'); if ($pd1 > $pd2) $pd1 = $pd2;
    $pa = $pd1 . ' 00:00:00'; $pb = date('Y-m-d', strtotime($pd2 . ' +1 day')) . ' 00:00:00';
    $pStat = []; $warnN = 0;
    try { $q = $pdo->prepare("SELECT TaskNumber, COUNT(*) AS N, SUM(CASE WHEN Status = 'Failed' THEN 1 ELSE 0 END) AS B, SUM(CASE WHEN Status = 'Warning' THEN 1 ELSE 0 END) AS W FROM dbo.vTaskRun WHERE StartedAt >= :a AND StartedAt < :b GROUP BY TaskNumber"); $q->execute([':a' => $pa, ':b' => $pb]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $pStat[(int)$r['TaskNumber']] = [(int)$r['N'], (int)$r['B'], (int)$r['W']]; } catch (Throwable $e) { }
    try { $wq = "SELECT COUNT(*) FROM dbo.TaskExecutionLog l WHERE UPPER(LTRIM(RTRIM(l.LogLevel))) IN ('WARN', 'WARNING') AND l.LogDateTime >= :a AND l.LogDateTime < :b AND l.TaskNumber IS NOT NULL";
        try { $q = $pdo->prepare($wq . " AND NOT EXISTS (SELECT 1 FROM dbo.DataHealthWarningIgnore g WHERE g.Active = 1 AND (g.TaskNumber IS NULL OR CAST(g.TaskNumber AS varchar(10)) = CAST(l.TaskNumber AS varchar(10))) AND l.LogMessage LIKE g.Pattern)"); $q->execute([':a' => $pa, ':b' => $pb]); }
        catch (Throwable $e) { $q = $pdo->prepare($wq); $q->execute([':a' => $pa, ':b' => $pb]); }
        $warnN = (int)$q->fetchColumn(); } catch (Throwable $e) { }
    foreach ($jobs as $i => $j) { $ps = $pStat[(int)($j['TaskNumber'] ?? 0)] ?? [0, 0, 0]; $jobs[$i]['PRuns'] = $ps[0]; $jobs[$i]['PFailed'] = $ps[1]; $jobs[$i]['PWarn'] = $ps[2]; }

    if ($search !== '') {
        $jobs = array_values(array_filter($jobs, function ($j) use ($search) {
            foreach (['TaskNumber', 'Name', 'SubType', 'Description', 'ServerName'] as $f) {
                if (mb_stripos((string)$j[$f], $search) !== false) return true;
            }
            return false;
        }));
    }

    usort($jobs, function ($a, $b) { return strcasecmp((string)$a['Name'], (string)$b['Name']); });

    $stats = ['Total' => 0, 'Overdue' => 0, 'Due' => 0, 'NeverRun' => 0, 'Disabled' => 0, 'Failed' => 0];
    foreach ($jobs as $j) {
        $stats['Total']++;
        if ($j['Status'] === 'Overdue') $stats['Overdue']++;
        elseif ($j['Status'] === 'Due') $stats['Due']++;
        elseif ($j['Status'] === 'Never Run') $stats['NeverRun']++;
        elseif ($j['Status'] === 'Disabled') $stats['Disabled']++;
        elseif ($j['Status'] === 'Failed') $stats['Failed']++;
    }

    if ($status !== '' && $status !== 'all') {
        $statusMap = ['overdue' => 'Overdue', 'due' => 'Due', 'ok' => 'OK',
                      'neverrun' => 'Never Run', 'failed' => 'Failed', 'disabled' => 'Disabled', 'unrecognized' => 'Unrecognized'];
        $wanted = $statusMap[strtolower($status)] ?? null;
        if ($wanted !== null) {
            $jobs = array_values(array_filter($jobs, function ($j) use ($wanted) { return $j['Status'] === $wanted; }));
        }
    }

    echo json_encode(['stats' => $stats, 'rows' => $jobs, 'warnings' => $warnN, 'from' => $pd1, 'to' => $pd2]);
} catch (Throwable $e) {
    error_log('it/deliveries/jobs-data.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Could not load job activity.']);
}
