<?php
/**
 * Scheduled Task Activity Report AJAX data endpoint.
 *
 * dbo.TaskHeader is one row per scheduled task (name, server, schedule, active/disabled).
 * dbo.TaskDetails is one row per logged run-step of a task, written every time it runs --
 * joined back to its TaskHeader row via taskNumber (int on TaskHeader, varchar(3) on
 * TaskDetails; every join here casts the TaskHeader side, see sql/38's header comment for
 * why).
 *
 * The confirmed real data (see sql/38's header comment) logs exactly two steps per run --
 * a "Start Task" row and an "End Task" row, the latter carrying the real Duration -- so the
 * run-history drill-down pairs them into one row per run, the same "two-sided event, needs
 * pairing" shape as dbo.LoginActivity/dbo.GateData, just simpler: runs for one task don't
 * overlap, so ts_pair_task_steps() below just walks the steps in order and matches each
 * "End Task" to the OLDEST still-open "Start Task" (FIFO), rather than needing Login/Gate's
 * depth-tracking (built for a user/machine or company/location that can have several
 * sessions open at once). TaskStep is free text like every other column here, so any value
 * other than "Start Task"/"End Task" is shown as its own unpaired row instead of being
 * silently dropped or guessed at.
 *
 * "Status" is computed here in PHP (not SQL) from the task's own ScheduleFrequency +
 * ScheduleTime text against MAX(TaskDetails.TaskTime): the table is expected to hold at
 * most a few dozen scheduled tasks, so pulling MAX(TaskTime)/COUNT(*) per task and
 * evaluating the schedule in PHP is simpler and easier to get right than parsing free-text
 * schedules in T-SQL, with no real performance cost at this size.
 *
 * ScheduleFrequency is unconstrained free text -- the only confirmed real values are the
 * literal "Daily" and a day-of-week name ("Monday" .. "Sunday", meaning "weekly, on that
 * day"). ScheduleTime is a 24-hour "HH:MM" string. Anything else in either column falls
 * back to ts_expected_last_run() returning null, which this file reports as status
 * 'Unrecognized' -- the raw schedule text is still shown, just with no overdue/on-track
 * judgment attached, rather than guessing at a pattern that was never confirmed.
 *
 * Status values:
 *   - Disabled     : Active = 0 (DisabledDate shown, never judged against the schedule)
 *   - Never Run    : Active = 1 but TaskDetails has no rows at all for this task
 *   - Unrecognized : schedule text doesn't match a known pattern -- shown as-is, no verdict
 *   - Overdue      : last run is older than the most recent expected run time, by more
 *                    than the grace period below
 *   - Due          : last run is older than the most recent expected run time, but still
 *                    within the grace period -- i.e. it's about due, not yet flagged
 *   - OK           : last run is at or after the most recent expected run time
 *
 * Modes:
 *   - lookups: distinct ServerName / Type values (from TaskHeader) for the filter dropdowns
 *   - summary (default): one row per task (Active/server/status/search-filtered), with
 *     LastRunTime/RunCount/Status computed, plus stats describing the server+active+search
 *     filtered set before the status filter narrows it further (same "stats describe the
 *     stable reference set" approach as it/logins/api/data.php)
 *   - detail: one row per RUN (paired Start/End) for one task (by taskNumber), optionally
 *     restricted to a date range, newest first -- see ts_pair_task_steps()
 *   - log: dbo.TaskExecutionLog lines for one task, within a time window around one
 *     specific run (see sql/41's header comment for why this is a time-window match
 *     rather than an exact join -- there's no column linking a log line to one run),
 *     oldest first
 */

define('API_ENDPOINT', true);
require __DIR__ . '/../../../includes/functions.php';
require_page_access_json('it-scheduledtasks');

header('Content-Type: application/json');

const MAX_ROWS = 500;

// dbo.TaskExecutionLog has no column linking a log line to one specific run -- only to the
// task (TaskNumber) and a timestamp -- so the 'log' mode below finds a run's log lines by
// windowing around that run's own Start/End instead. PAD_SECONDS extends a known
// Start-to-End window slightly on both sides (a log line can land a moment before the
// Start Task step or after the End Task step is itself logged). FALLBACK_WINDOW_SECONDS is
// used instead when only one bound is known (a start-only/end-only run) or neither is
// (an 'other' TaskStep row) -- generous enough to still catch the run's own log lines
// without pulling in an unrelated later/earlier run's.
const LOG_WINDOW_PAD_SECONDS = 120;
const LOG_WINDOW_FALLBACK_SECONDS = 1800;

// A task whose last run is older than expected, but not by more than this many hours, is
// "Due" rather than "Overdue" -- IT scheduled tasks routinely finish a little later than
// their nominal start time (queueing behind other jobs, a slow run, scheduler drift), and
// flagging that as overdue the moment the clock ticks past ScheduleTime would just be
// noise. Past this many hours late, it's worth a look.
const OVERDUE_GRACE_HOURS = 3;

const WEEKDAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

function ts_str($v) {
    return is_string($v) ? trim($v) : '';
}
function ts_valid_date($s) {
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}

// Parses "HH:MM" into [hour, minute], or null if it doesn't look like a 24-hour time.
function ts_parse_time(string $timeStr): ?array {
    if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($timeStr), $m)) {
        return null;
    }
    return [(int)$m[1], (int)$m[2]];
}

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
function ts_is_service(array $t): bool {
    return strcasecmp(trim((string)($t['Type'] ?? '')), 'Service') === 0 || stripos((string)($t['ScheduleFrequency'] ?? ''), 'continuous') !== false;
}

// Computes Status (+ the expected-last-run timestamp it was judged against, for display)
// for one TaskHeader row given its RunCount/LastRunTime from TaskDetails.
function ts_compute_status(array $task, DateTime $now): array {
    if (!(int)$task['Active']) {
        return ['Status' => 'Disabled', 'ExpectedLastRun' => null];
    }
    // A continuous service (Type Service, or a Continuous schedule): alive while it keeps logging. Task 19 checks in every 15 minutes, so a
    // TaskHeader update older than 45 minutes means it has stopped.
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

try {
    $pdo = get_pdo();
    $mode = ts_str($_GET['mode'] ?? 'summary');

    if ($mode === 'lookups') {
        $servers = $pdo->query("
            SELECT DISTINCT ServerName FROM dbo.TaskHeader
            WHERE ServerName IS NOT NULL AND ServerName <> '' ORDER BY ServerName
        ")->fetchAll(PDO::FETCH_COLUMN);
        $types = $pdo->query("
            SELECT DISTINCT Type FROM dbo.TaskHeader
            WHERE Type IS NOT NULL AND Type <> '' ORDER BY Type
        ")->fetchAll(PDO::FETCH_COLUMN);
        echo json_encode(['servers' => $servers, 'types' => $types]);
        exit;
    }

    if ($mode === 'detail') {
        $taskNumber = (int)($_GET['taskNumber'] ?? 0);
        if ($taskNumber <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'Missing or invalid taskNumber.']);
            exit;
        }

        $where = 'taskNumber = :taskNumber';
        $params = [':taskNumber' => (string)$taskNumber];

        $startDt = ts_str($_GET['startDt'] ?? '');
        $endDt = ts_str($_GET['endDt'] ?? '');
        if (ts_valid_date($startDt) && ts_valid_date($endDt)) {
            $where .= ' AND (TaskTime IS NULL OR CAST(TaskTime AS DATE) BETWEEN :startDt AND :endDt)';
            $params[':startDt'] = $startDt;
            $params[':endDt'] = $endDt;
        }

        // Fetches raw steps (not runs) newest-first, capped well above MAX_ROWS since
        // pairing collapses roughly two steps into one run -- taskID (an IDENTITY column,
        // reflecting actual logging order) is the tiebreak for two steps that landed on the
        // same TaskTime (e.g. a Start Task and its End Task both rounded to the same
        // minute), then the whole batch is reversed back to chronological order for
        // ts_pair_task_steps() to walk.
        $stmt = $pdo->prepare("
            SELECT TOP (" . (MAX_ROWS * 3) . ")
                taskID, ServerName, ServerIPAddress, TaskStep, TaskTime, Duration, Description
            FROM dbo.TaskDetails
            WHERE $where
            ORDER BY TaskTime DESC, taskID DESC
        ");
        $stmt->execute($params);
        $rawSteps = array_reverse($stmt->fetchAll());
        $runs = array_slice(ts_pair_task_steps($rawSteps), 0, MAX_ROWS);
        echo json_encode(['rows' => $runs]);
        exit;
    }

    if ($mode === 'log') {
        $taskNumber = (int)($_GET['taskNumber'] ?? 0);
        if ($taskNumber <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'Missing or invalid taskNumber.']);
            exit;
        }

        // start/end are the run's own StartTime/EndTime (either may be missing -- a
        // start-only, end-only, or 'other' row) -- see this file's header comment and
        // LOG_WINDOW_* above for how a run's log-line window is derived from them.
        $openEnded = false;
        $start = ts_str($_GET['start'] ?? '');
        $end = ts_str($_GET['end'] ?? '');
        try {
            $startTs = $start !== '' ? new DateTime($start) : null;
        } catch (Throwable $e) {
            $startTs = null;
        }
        try {
            $endTs = $end !== '' ? new DateTime($end) : null;
        } catch (Throwable $e) {
            $endTs = null;
        }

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
                $openEnded = false;
                if ($next) { $hi = (new DateTime((string)$next))->modify('+' . LOG_WINDOW_PAD_SECONDS . ' seconds'); }
                else { $hi = null; $openEnded = true; }
            } catch (Throwable $e) { }
        } elseif ($endTs) {
            $lo = (clone $endTs)->modify('-' . LOG_WINDOW_FALLBACK_SECONDS . ' seconds');
            $hi = clone $endTs;
        } else {
            $lo = $hi = null; // neither bound known -- fall back to unfiltered (capped) by task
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

        // a still-running run can have more lines than the cap: keep the newest, shown oldest first like every other run
        $desc = !empty($openEnded);
        $stmt = $pdo->prepare("
            SELECT TOP (" . MAX_ROWS . ")
                LogDateTime, LogLevel, LogMessage, ServerName, ServerIPAddress
            FROM dbo.TaskExecutionLog
            WHERE $where
            ORDER BY LogDateTime " . ($desc ? 'DESC, LogID DESC' : 'ASC, LogID ASC') . "
        ");
        $stmt->execute($params);
        $logRows = $stmt->fetchAll();
        if ($desc) $logRows = array_reverse($logRows);
        echo json_encode(['rows' => $logRows]);
        exit;
    }

    // ---- summary mode ----
    $server = ts_str($_GET['server'] ?? '');
    $active = ts_str($_GET['active'] ?? 'all');
    if (!in_array($active, ['all', 'active', 'disabled'], true)) $active = 'all';
    $status = ts_str($_GET['status'] ?? 'all');
    $search = ts_str($_GET['search'] ?? '');

    $where = '1=1';
    $params = [];
    if ($server !== '') { $where .= ' AND th.ServerName = :server'; $params[':server'] = $server; }
    if ($active === 'active') $where .= ' AND th.Active = 1';
    elseif ($active === 'disabled') $where .= ' AND th.Active = 0';
    if ($search !== '') {
        $where .= ' AND (th.Name LIKE :search OR th.Description LIKE :search OR th.ServerName LIKE :search)';
        $params[':search'] = '%' . $search . '%';
    }

    $stmt = $pdo->prepare("
        SELECT
            th.taskNumber, th.Name, th.Type, th.Description, th.ServerName,
            th.ScheduleFrequency, th.ScheduleTime, th.Active, th.DisabledDate,
            d.LastRunTime, ISNULL(d.RunCount, 0) AS RunCount
        FROM dbo.TaskHeader th
        OUTER APPLY (
            SELECT MAX(td.TaskTime) AS LastRunTime, COUNT(*) AS RunCount
            FROM dbo.TaskDetails td
            WHERE td.taskNumber = CAST(th.taskNumber AS varchar(3))
        ) d
        WHERE $where
        ORDER BY th.Name
    ");
    $stmt->execute($params);
    $tasks = $stmt->fetchAll();

    $now = new DateTime();
    foreach ($tasks as &$t) {
        if (ts_is_service($t) && ($hb = ts_service_checkin($pdo, (int)$t['taskNumber']))) { $t['HbTime'] = $hb['HbTime']; $t['HbAgeMin'] = $hb['HbAgeMin']; }
        $computed = ts_compute_status($t, $now);
        if (!empty($t['HbTime'])) $t['LastRunTime'] = $t['HbTime'];   // a service's "last run" is its latest check-in
        $t['Status'] = $computed['Status'];
        $t['ExpectedLastRun'] = $computed['ExpectedLastRun'];
    }
    unset($t);

    // Stats describe the server/active/search-filtered set (before the Status filter below
    // narrows the rows further) -- same "stable reference point while tabbing statuses"
    // approach as it/logins/api/data.php's stat bar.
    $stats = ['Total' => 0, 'Overdue' => 0, 'Due' => 0, 'NeverRun' => 0, 'Disabled' => 0];
    foreach ($tasks as $t) {
        $stats['Total']++;
        if ($t['Status'] === 'Overdue') $stats['Overdue']++;
        elseif ($t['Status'] === 'Due') $stats['Due']++;
        elseif ($t['Status'] === 'Never Run') $stats['NeverRun']++;
        elseif ($t['Status'] === 'Disabled') $stats['Disabled']++;
    }

    if ($status !== '' && $status !== 'all') {
        $statusMap = ['overdue' => 'Overdue', 'due' => 'Due', 'ok' => 'OK', 'neverrun' => 'Never Run', 'disabled' => 'Disabled', 'unrecognized' => 'Unrecognized'];
        $wanted = $statusMap[strtolower($status)] ?? null;
        if ($wanted !== null) {
            $tasks = array_values(array_filter($tasks, function ($t) use ($wanted) { return $t['Status'] === $wanted; }));
        }
    }

    echo json_encode(['stats' => $stats, 'rows' => $tasks]);
} catch (Throwable $e) {
    // Logged (not just swallowed into the generic client-facing message) so a first-time
    // failure -- e.g. report_ro not yet granted SELECT on the new tables, or the tables
    // not existing yet on this connection's database -- shows up in the Apache error log
    // instead of requiring a guess.
    error_log('it/scheduledtasks/api/data.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Could not load scheduled task activity.']);
}
