<?php
/**
 * Login Activity Report AJAX data endpoint.
 *
 * dbo.LoginActivity is one row per event, not one row per session: a login writes a row
 * with logType='I', and the matching logoff writes a SEPARATE row with logType='O' --
 * exactly the same "two rows, needs pairing" shape as dbo.GateData's in/out scans (see
 * gate/activity/api/data.php). So this reuses that file's depth-based matching: walk
 * each (userName, userMachine)'s events in time order, track how many sessions are
 * open at once (+1 per login, -1 per logoff), and pair a login to the logoff that
 * closes the SAME depth level rather than "whichever logoff comes next", so one
 * stray/missing event only disrupts the one session it's part of instead of permanently
 * offsetting every later pairing for that user+machine.
 *
 * One addition on top of Gate's version: the running depth is CLAMPED at a floor of 0
 * (see the Clamped/ExcessOut CTEs below). A machine's recorded history doesn't always
 * start mid-session-free -- tracking can begin partway through an open session, or a
 * stray/duplicate logoff can show up with nothing open yet -- and an unclamped running
 * balance would go negative right there, which then offsets the Lvl of every later,
 * perfectly normal login/logoff pair on that machine by one level forever (so a login at
 * 8:49am and its own logoff at 12:26pm would show as two broken rows -- "still logged
 * in" and "no matching login" -- instead of one paired session). Clamping means that
 * leading excess closes only breaks itself, not everything that comes after it.
 *
 * logDur (on the logoff row) is carried through as RawLogDur for reference, but this
 * report computes its own DurationMin from LoginTime/LogoutTime instead of relying on
 * it -- logDur's unit was never confirmed, so it's shown as-is, unlabeled, rather than
 * risk mislabeling it as minutes/hours/seconds.
 *
 * A leftover login with no logoff yet (MatchType 'in-only') means that user/machine is
 * still logged in. A leftover logoff with no login on file ('out-only') means we know a
 * session ended but not when it started -- both are flagged via MatchType, same as Gate.
 *
 * "Unusual" is a heuristic, not a definitive fraud/failure signal -- this table has no
 * success/failure flag to key off of, so it flags:
 *   - out-only: a logoff with no matching login
 *   - stuck-open: still logged in (in-only) for longer than STUCK_OPEN_HOURS
 *   - short-session: a completed session under SHORT_SESSION_MINUTES
 *   - new-machine / new-ip: the first time this user has ever been seen on this
 *     machine / from this IP, anywhere in the table's history (not just the selected
 *     date range) -- worth a look, not necessarily a problem.
 *
 * Modes:
 *   - lookups: distinct userName / userMachine values for the filter dropdowns
 *   - summary (default): stats + rows for view=all|current|unusual, optionally grouped
 *     by user (group=user) into a per-user session-count/duration rollup instead of a
 *     flat session list
 *   - chart: one row per calendar day in the selected range (gaps filled with zero/null,
 *     not skipped, so the chart's x-axis is a continuous timeline) with that day's login
 *     count, logout count, and total completed-session duration -- the three series the
 *     chart's metric selector switches between. Respects user/machine but not view/group
 *     (the chart always reflects the full day, not just the active view tab).
 */

define('API_ENDPOINT', true);
require __DIR__ . '/../../../includes/functions.php';
require_page_access_json('it-logins');

header('Content-Type: application/json');

const STUCK_OPEN_HOURS = 18;
const SHORT_SESSION_MINUTES = 1;
const MAX_ROWS = 500;

function li_str($v) {
    return is_string($v) ? trim($v) : '';
}
function li_valid_date($s) {
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}

// The shared "Combined" derived table every query below reads from -- one row per
// session (paired, still-open, or orphaned logoff), with the "unusual" flags already
// computed. Returns just the CTE definitions (no leading WITH, no trailing semicolon).
function li_combined_cte_defs(): string {
    return "
    Base AS (
        SELECT logID, userName, userMachine, userIP, logDate, logType, logDur
        FROM dbo.LoginActivity
        WHERE userName IS NOT NULL AND userName <> ''
          AND logType IN ('I', 'O')
    ),
    Seq AS ( -- raw (unclamped) running open/close depth per (user, machine)
        SELECT *,
            SUM(CASE WHEN logType = 'I' THEN 1 ELSE -1 END) OVER (
                PARTITION BY userName, userMachine
                ORDER BY logDate, CASE WHEN logType = 'I' THEN 0 ELSE 1 END, logID
                ROWS UNBOUNDED PRECEDING
            ) AS RawBalance
        FROM Base
    ),
    Clamped AS ( -- RawBalance floored at 0 -- the standard 'reflect off zero' trick:
                 -- today's balance minus the lowest the raw balance has ever dipped to
                 -- (floored at 0 itself, for a machine that's never gone into debt at all).
                 -- Written as CASE rather than LEAST()/GREATEST() -- those aren't available
                 -- before SQL Server 2022, and nothing else in this codebase assumes them.
        SELECT *,
            RawBalance - (CASE WHEN MIN(RawBalance) OVER (
                PARTITION BY userName, userMachine
                ORDER BY logDate, CASE WHEN logType = 'I' THEN 0 ELSE 1 END, logID
                ROWS UNBOUNDED PRECEDING
            ) < 0 THEN MIN(RawBalance) OVER (
                PARTITION BY userName, userMachine
                ORDER BY logDate, CASE WHEN logType = 'I' THEN 0 ELSE 1 END, logID
                ROWS UNBOUNDED PRECEDING
            ) ELSE 0 END) AS Balance
        FROM Seq
    ),
    ExcessOut AS ( -- a logoff is 'excess' (nothing open to close) exactly when clamping
                   -- swallowed its -1 -- i.e. the balance didn't move from the row before it
        SELECT *,
            CASE WHEN logType = 'O' AND Balance = LAG(Balance, 1, 0) OVER (
                PARTITION BY userName, userMachine
                ORDER BY logDate, CASE WHEN logType = 'I' THEN 0 ELSE 1 END, logID
            ) THEN 1 ELSE 0 END AS IsExcessOut
        FROM Clamped
    ),
    Leveled AS (
        SELECT *,
            -- An excess logoff gets a Lvl keyed off its own (unique) logID so it can never
            -- collide with a real login's Lvl -- it falls out of the join below as its own
            -- out-only row, the same path a genuinely unmatched logoff already took, with
            -- no separate branch or UNION needed.
            CASE WHEN logType = 'O' AND IsExcessOut = 1 THEN -logID - 1000000000
                 WHEN logType = 'I' THEN Balance
                 ELSE Balance + 1 END AS Lvl,
            ROW_NUMBER() OVER (
                PARTITION BY userName, userMachine, logType,
                    CASE WHEN logType = 'O' AND IsExcessOut = 1 THEN -logID - 1000000000
                         WHEN logType = 'I' THEN Balance
                         ELSE Balance + 1 END
                ORDER BY logDate, logID
            ) AS LevelSeq
        FROM ExcessOut
    ),
    InOnly AS ( SELECT * FROM Leveled WHERE logType = 'I' ),
    OutOnly AS ( SELECT * FROM Leveled WHERE logType = 'O' ),
    Paired AS (
        SELECT
            'pair:' + CAST(ISNULL(i.logID, 0) AS varchar(20)) + '-' + CAST(ISNULL(o.logID, 0) AS varchar(20)) AS RowKey,
            CASE WHEN i.logID IS NOT NULL AND o.logID IS NOT NULL THEN 'paired'
                 WHEN i.logID IS NOT NULL THEN 'in-only'
                 ELSE 'out-only' END AS MatchType,
            i.logID AS LoginID, o.logID AS LogoutID,
            COALESCE(i.userName, o.userName) AS UserName,
            COALESCE(i.userMachine, o.userMachine) AS UserMachine,
            i.userIP AS LoginIP,
            o.userIP AS LogoutIP,
            i.logDate AS LoginTime,
            o.logDate AS LogoutTime,
            o.logDur AS RawLogDur,
            CASE WHEN i.logDate IS NOT NULL AND o.logDate IS NOT NULL
                THEN DATEDIFF(minute, i.logDate, o.logDate)
            END AS DurationMin
        FROM InOnly i
        FULL OUTER JOIN OutOnly o
            ON i.userName = o.userName AND i.userMachine = o.userMachine
            AND i.Lvl = o.Lvl AND i.LevelSeq = o.LevelSeq
            -- Same guardrails as Gate's: level-matching already guarantees the logoff
            -- comes at or after its login, and a 2-day cap (a login session is measured
            -- in hours, not days) keeps a stuck/never-closed login from ever merging with
            -- a much later, unrelated logoff instead of failing safe to in-only/out-only.
            AND o.logDate >= i.logDate
            AND o.logDate <= DATEADD(day, 2, i.logDate)
    ),
    Combined AS (
        SELECT p.*,
            CASE WHEN p.LoginTime IS NOT NULL
                      AND p.LoginTime = MIN(p.LoginTime) OVER (PARTITION BY p.UserName, p.UserMachine)
                 THEN 1 ELSE 0 END AS IsFirstOnMachine,
            CASE WHEN p.LoginTime IS NOT NULL AND p.LoginIP IS NOT NULL AND p.LoginIP <> ''
                      AND p.LoginTime = MIN(p.LoginTime) OVER (PARTITION BY p.UserName, p.LoginIP)
                 THEN 1 ELSE 0 END AS IsFirstOnIP
        FROM Paired p
    ),
    Flagged AS (
        SELECT c.*,
            STUFF(
                CASE WHEN c.MatchType = 'out-only' THEN ',out-only' ELSE '' END +
                CASE WHEN c.MatchType = 'in-only' AND DATEDIFF(hour, c.LoginTime, GETDATE()) > " . STUCK_OPEN_HOURS . "
                     THEN ',stuck-open' ELSE '' END +
                CASE WHEN c.MatchType = 'paired' AND c.DurationMin IS NOT NULL AND c.DurationMin < " . SHORT_SESSION_MINUTES . "
                     THEN ',short-session' ELSE '' END +
                CASE WHEN c.IsFirstOnMachine = 1 AND c.MatchType IN ('paired', 'in-only') THEN ',new-machine' ELSE '' END +
                CASE WHEN c.IsFirstOnIP = 1 AND c.MatchType IN ('paired', 'in-only') THEN ',new-ip' ELSE '' END,
                1, 1, ''
            ) AS Flags
        FROM Combined c
    )";
}

function li_date_condition(): string {
    return '((LoginTime IS NOT NULL AND CAST(LoginTime AS DATE) BETWEEN :startDt AND :endDt)
           OR (LogoutTime IS NOT NULL AND CAST(LogoutTime AS DATE) BETWEEN :startDt AND :endDt))';
}

function li_view_condition(string $view): string {
    if ($view === 'current') return "MatchType = 'in-only'";
    if ($view === 'unusual') return "Flags <> ''";
    return '1=1'; // all
}

try {
    $pdo = get_pdo();
    $mode = li_str($_GET['mode'] ?? 'summary');

    if ($mode === 'lookups') {
        $users = $pdo->query("
            SELECT DISTINCT userName FROM dbo.LoginActivity
            WHERE userName IS NOT NULL AND userName <> '' ORDER BY userName
        ")->fetchAll(PDO::FETCH_COLUMN);
        $machines = $pdo->query("
            SELECT DISTINCT userMachine FROM dbo.LoginActivity
            WHERE userMachine IS NOT NULL AND userMachine <> '' ORDER BY userMachine
        ")->fetchAll(PDO::FETCH_COLUMN);
        echo json_encode(['users' => $users, 'machines' => $machines]);
        exit;
    }

    if ($mode === 'chart') {
        $user = li_str($_GET['user'] ?? '');
        $machine = li_str($_GET['machine'] ?? '');

        $endDt = li_str($_GET['endDt'] ?? '');
        $startDt = li_str($_GET['startDt'] ?? '');
        if (!li_valid_date($endDt)) $endDt = date('Y-m-d');
        if (!li_valid_date($startDt)) $startDt = date('Y-m-d', strtotime('-6 days', strtotime($endDt)));
        // The day-series CTE below is a bounded recursive CTE (one row per calendar day),
        // so a huge/garbled manual range can't be allowed to blow past its MAXRECURSION cap.
        $maxSpanDays = 400;
        if ((strtotime($endDt) - strtotime($startDt)) / 86400 > $maxSpanDays) {
            $startDt = date('Y-m-d', strtotime("-$maxSpanDays days", strtotime($endDt)));
        }

        // Base has userName/userMachine directly; the derived Flagged rows carry them
        // under UserName/UserMachine (see li_combined_cte_defs()'s Paired CTE) -- same
        // filter, two spellings depending which CTE it's applied to.
        $baseFilter = '';
        $flagFilter = '';
        $params = [':startDt' => $startDt, ':endDt' => $endDt];
        if ($user !== '') {
            $baseFilter .= ' AND userName = :user';
            $flagFilter .= ' AND UserName = :user';
            $params[':user'] = $user;
        }
        if ($machine !== '') {
            $baseFilter .= ' AND userMachine = :machine';
            $flagFilter .= ' AND UserMachine = :machine';
            $params[':machine'] = $machine;
        }

        $cte = li_combined_cte_defs();
        $stmt = $pdo->prepare("
            WITH $cte,
            DateSeries AS ( -- one row per calendar day in range, so empty days still plot as zero
                SELECT CAST(:startDt AS date) AS Day
                UNION ALL
                SELECT DATEADD(day, 1, Day) FROM DateSeries WHERE Day < CAST(:endDt AS date)
            ),
            LoginCounts AS (
                SELECT CAST(logDate AS date) AS Day, COUNT(*) AS Cnt
                FROM Base
                WHERE logType = 'I' AND CAST(logDate AS date) BETWEEN :startDt AND :endDt $baseFilter
                GROUP BY CAST(logDate AS date)
            ),
            LogoutCounts AS (
                SELECT CAST(logDate AS date) AS Day, COUNT(*) AS Cnt
                FROM Base
                WHERE logType = 'O' AND CAST(logDate AS date) BETWEEN :startDt AND :endDt $baseFilter
                GROUP BY CAST(logDate AS date)
            ),
            DurationByDay AS ( -- completed sessions only, bucketed by the day they logged in
                SELECT CAST(LoginTime AS date) AS Day,
                    SUM(CAST(DurationMin AS float)) AS TotalDur,
                    COUNT(*) AS SessCnt
                FROM Flagged
                WHERE MatchType = 'paired' AND LoginTime IS NOT NULL
                  AND CAST(LoginTime AS date) BETWEEN :startDt AND :endDt $flagFilter
                GROUP BY CAST(LoginTime AS date)
            )
            SELECT
                CONVERT(varchar(10), ds.Day, 120) AS Day,
                ISNULL(lc.Cnt, 0) AS LoginCount,
                ISNULL(oc.Cnt, 0) AS LogoutCount,
                db.TotalDur AS TotalDurationMin,
                ISNULL(db.SessCnt, 0) AS SessionCount
            FROM DateSeries ds
            LEFT JOIN LoginCounts lc ON lc.Day = ds.Day
            LEFT JOIN LogoutCounts oc ON oc.Day = ds.Day
            LEFT JOIN DurationByDay db ON db.Day = ds.Day
            ORDER BY ds.Day
            OPTION (MAXRECURSION 400)
        ");
        $stmt->execute($params);
        echo json_encode(['days' => $stmt->fetchAll()]);
        exit;
    }

    // ---- summary mode ----
    $view = li_str($_GET['view'] ?? 'all');
    if (!in_array($view, ['all', 'current', 'unusual'], true)) $view = 'all';
    $group = li_str($_GET['group'] ?? 'none');
    if (!in_array($group, ['none', 'user'], true)) $group = 'none';
    $user = li_str($_GET['user'] ?? '');
    $machine = li_str($_GET['machine'] ?? '');

    $endDt = li_str($_GET['endDt'] ?? '');
    $startDt = li_str($_GET['startDt'] ?? '');
    if (!li_valid_date($endDt)) $endDt = date('Y-m-d');
    if (!li_valid_date($startDt)) $startDt = date('Y-m-d', strtotime('-6 days', strtotime($endDt)));

    $where = li_date_condition() . ' AND (' . li_view_condition($view) . ')';
    $params = [':startDt' => $startDt, ':endDt' => $endDt];
    if ($user !== '') { $where .= ' AND UserName = :user'; $params[':user'] = $user; }
    if ($machine !== '') { $where .= ' AND UserMachine = :machine'; $params[':machine'] = $machine; }

    $cte = li_combined_cte_defs();

    // Stats always describe the full "all" set for the selected date range/filters
    // (regardless of which view tab is active), so the strip stays a stable point of
    // reference while someone tabs between All / Currently Logged In / Unusual.
    $statsWhere = li_date_condition();
    $statsParams = [':startDt' => $startDt, ':endDt' => $endDt];
    if ($user !== '') { $statsWhere .= ' AND UserName = :user'; $statsParams[':user'] = $user; }
    if ($machine !== '') { $statsWhere .= ' AND UserMachine = :machine'; $statsParams[':machine'] = $machine; }
    $statsStmt = $pdo->prepare("
        WITH $cte
        SELECT
            COUNT(*) AS TotalSessions,
            SUM(CASE WHEN MatchType = 'in-only' THEN 1 ELSE 0 END) AS CurrentlyLoggedIn,
            SUM(CASE WHEN Flags <> '' THEN 1 ELSE 0 END) AS UnusualCount,
            AVG(CASE WHEN MatchType = 'paired' THEN CAST(DurationMin AS float) END) AS AvgDurationMin,
            SUM(CASE WHEN MatchType = 'paired' THEN CAST(DurationMin AS float) END) AS TotalDurationMin,
            COUNT(DISTINCT CASE WHEN MatchType = 'paired' THEN CAST(LoginTime AS date) END) AS DurationDays
        FROM Flagged
        WHERE $statsWhere
    ");
    $statsStmt->execute($statsParams);
    $stats = $statsStmt->fetch() ?: ['TotalSessions' => 0, 'CurrentlyLoggedIn' => 0, 'UnusualCount' => 0, 'AvgDurationMin' => null];
    // Avg of the per-day totals (the same daily totals the chart's Total Duration plots): total
    // completed-session time / days that had a completed session.
    $stats['AvgDailyDurationMin'] = !empty($stats['DurationDays']) ? (float)$stats['TotalDurationMin'] / (int)$stats['DurationDays'] : null;

    if ($group === 'user') {
        // Duration summary: only completed (paired) sessions have a real duration, so
        // still-open and orphaned-logoff rows are counted toward SessionCount but don't
        // pull the average down/undefined.
        $stmt = $pdo->prepare("
            WITH $cte
            SELECT TOP (" . MAX_ROWS . ")
                UserName,
                COUNT(*) AS SessionCount,
                SUM(CASE WHEN MatchType = 'paired' THEN 1 ELSE 0 END) AS CompletedCount,
                SUM(CASE WHEN MatchType = 'in-only' THEN 1 ELSE 0 END) AS StillOpenCount,
                SUM(CASE WHEN Flags <> '' THEN 1 ELSE 0 END) AS UnusualCount,
                SUM(CASE WHEN MatchType = 'paired' THEN DurationMin ELSE 0 END) AS TotalDurationMin,
                AVG(CASE WHEN MatchType = 'paired' THEN CAST(DurationMin AS float) END) AS AvgDurationMin
            FROM Flagged
            WHERE $where
            GROUP BY UserName
            ORDER BY SessionCount DESC
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
    } else {
        $stmt = $pdo->prepare("
            WITH $cte
            SELECT TOP (" . MAX_ROWS . ")
                RowKey, MatchType, UserName, UserMachine, LoginIP, LogoutIP,
                LoginTime, LogoutTime, DurationMin, RawLogDur, Flags
            FROM Flagged
            WHERE $where
            ORDER BY COALESCE(LoginTime, LogoutTime) DESC
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
    }

    echo json_encode(['stats' => $stats, 'rows' => $rows, 'group' => $group, 'view' => $view]);
} catch (Throwable $e) {
    // Logged (not just swallowed into the generic client-facing message) so a first-time
    // failure -- e.g. report_ro not yet granted SELECT on dbo.LoginActivity, or the table
    // not existing on this connection's database -- shows up in the Apache error log
    // instead of requiring a guess.
    error_log('it/logins/api/data.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Could not load login activity.']);
}
