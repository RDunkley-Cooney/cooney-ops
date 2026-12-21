<?php
/**
 * Gate Activity Report AJAX data endpoint.
 *
 * The root problem this file works around: dbo.GateData does not reliably store one
 * row per full gate visit with both an In side and an Out side filled in. A lot of rows
 * only ever get ONE side populated -- an entry scan writes a row with In_* filled and
 * Out_* left null, and (per Rob) the matching exit scan often lands in a SEPARATE row
 * with Out_* filled and In_* left null, rather than updating the original row. So "every
 * event shows On Site" wasn't just the Out_DateTime-vs-Out_Date/Out_Time gap fixed
 * earlier -- for a lot of trucks the "out" information is sitting in a different row
 * entirely.
 *
 * Four view modes, chosen with ?view=:
 *   - in:       every raw row/record that has an In side, exactly as imported. No merging
 *     with any other row -- if that record's own Out_* happens to be filled in too,
 *     it's shown (it's still just that one record), but nothing from a DIFFERENT row
 *     is ever pulled in.
 *   - out:      every raw row/record that has an Out side, exactly as imported. Same
 *     no-merging rule as "in".
 *   - both:     every raw row/record that has an In side, an Out side, or both -- i.e.
 *     the table's rows one-for-one, unfiltered by side and NEVER merged across rows.
 *     This is the "what's actually in GateData" view.
 *   - combined (default): the only view that merges anything -- a best-effort pairing of
 *     in-only rows with out-only rows for the same Truck, so a visit shows both ends and
 *     a real duration when possible. In, Out, and Both never do this pairing.
 *
 * The merge (see gate_combined_cte_defs()) walks each truck's in-only/out-only scans in
 * time order and tracks how many "legs" are open at once (+1 per in, -1 per out) -- a
 * depth. An in-only row is matched to the out-only row that closes the SAME depth level,
 * not to "whichever out is next in line" -- so a single stray or missing scan anywhere in
 * a truck's history only disrupts the one open/close cycle it's part of, instead of
 * permanently shifting every later pairing for that truck (which is what a plain
 * 1st-with-1st, 2nd-with-2nd ordinal pairing does once it's ever knocked out of sync).
 * The running depth is CLAMPED at a floor of 0 (see the Clamped/ExcessOut CTEs below) --
 * a truck's history doesn't always start with a clean IN (tracking can begin mid-leg, or
 * a stray/duplicate OUT scan can show up with nothing open yet), and an unclamped
 * running balance would go negative right there, permanently shifting the depth of every
 * later, perfectly ordinary visit by that truck (the same bug this header used to claim
 * couldn't happen, confirmed against real data on the IT Login Activity report, which
 * shares this exact pairing approach -- see it/logins/api/data.php). Clamping means a
 * leading excess scan only breaks itself, not every visit that comes after it.  Rows
 * that already have BOTH sides on one record pass through unchanged ("native"). A
 * leftover unmatched in (no out yet) is genuinely still on site; a leftover unmatched out
 * (no in on file) means we know a truck left but not when it arrived -- these are flagged
 * via MatchType so the UI can be honest about which is which. This is a heuristic, not a
 * guaranteed-correct pairing -- two visits by the same truck that overlap, or a truck
 * number reused across companies, can pair wrong. Rows with a blank/null Truck are never
 * paired (nothing reliable to key on) and always surface unmatched.
 *
 * Modes:
 *   - lookups: Company / Gate Location dropdown options, scoped to the selected date
 *     range + view and cross-filtered by whichever OTHER Asset Selection is active
 *   - summary (default): stats + either a flat page of events (group=none) or a page of
 *     group-summary rows (group=company|location|day)
 *   - subgroup: a drill-down level below the top-level group -- e.g. expanding a Location
 *     group shows Company sub-groups, expanding one of those shows Truck sub-groups. Takes
 *     a "path" (JSON array of {type, value} ancestor filters already selected on the way
 *     down) and a "levelType" (which field this call groups by). Every hierarchy bottoms
 *     out at Truck: By Company -> Truck; By Location -> Company -> Truck;
 *     By Day -> Location -> Company -> Truck.
 *   - group_detail: the individual events under one fully-drilled-down path (same "path"
 *     shape as subgroup, but naming a Truck -- the last level -- rather than a level to
 *     group by)
 */

// JSON endpoint -- a 401 has to come back as JSON, not an HTML login-page redirect.
define('API_ENDPOINT', true);
require __DIR__ . '/../../../includes/functions.php';
require_page_access_json('gate-activity');   // a user without this page cannot read or save through its endpoint

header('Content-Type: application/json');

function gate_str($v) {
    return is_string($v) ? trim($v) : '';
}

function gate_valid_date($s) {
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}

function gate_run(PDO $pdo, string $sql, array $params) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

// Combine the date+time-of-day columns into a real datetime whenever the "real" combined
// column is null -- on this data, In_DateTime/Out_DateTime are frequently null even
// though In_Date+In_Time / Out_Date+Out_Time got populated. The LIKE guard stands in for
// TRY_CONVERT (not available until SQL Server 2012): it only attempts the combine when
// the time string actually looks like "HH:MM", so a malformed value fails safe to NULL
// instead of erroring the whole query.
const GATE_EFFECTIVE_IN_EXPR = "
    COALESCE(
        In_DateTime,
        CASE WHEN In_Date IS NOT NULL AND In_Time LIKE '[0-2][0-9]:[0-5][0-9]'
            THEN CAST(CONVERT(varchar(10), In_Date, 120) + ' ' + In_Time AS DATETIME)
            ELSE NULL
        END
    )
";
const GATE_EFFECTIVE_OUT_EXPR = "
    COALESCE(
        Out_DateTime,
        CASE WHEN Out_Date IS NOT NULL AND Out_Time LIKE '[0-2][0-9]:[0-5][0-9]'
            THEN CAST(CONVERT(varchar(10), Out_Date, 120) + ' ' + Out_Time AS DATETIME)
            ELSE NULL
        END
    )
";

// The shared "Combined" derived table every query below reads from. Returns just the CTE
// definitions (no leading WITH, no trailing semicolon) so callers can chain their own
// extra CTEs (e.g. an "ordered"/paging one) onto the same WITH clause.
function gate_combined_cte_defs(): string {
    $in = GATE_EFFECTIVE_IN_EXPR;
    $out = GATE_EFFECTIVE_OUT_EXPR;
    $cols = "RowKey, MatchType, InId, OutId, Company, Truck, Trailer, Operator, Comment, IDVerified,
             InLocation, OutLocation, InDateTime, OutDateTime, InDateLog, OutDateLog";
    return "
    EffRows AS (
        -- EffCompany folds spelling variants of the same real company (per
        -- dbo.GateCompanyXref, e.g. '2361830' / '2361830 ONTARIO INC.' -> one standard
        -- name) into one key for the open/close depth tracking below -- used ONLY to
        -- decide which in-only/out-only scans belong together, never to change what
        -- Company actually displays (that stays the raw value, as it's always been).
        -- Without this, a truck number that's genuinely reused by a DIFFERENT company
        -- (confirmed to happen in this data) would have its unrelated scan history
        -- interleaved into the same depth count, corrupting the pairing for both.
        SELECT g.*, $in AS EffIn, $out AS EffOut,
            COALESCE(NULLIF(LTRIM(RTRIM(x.StandardName)), ''), g.Company, '') AS EffCompany
        FROM dbo.GateData g
        LEFT JOIN dbo.GateCompanyXref x ON x.RawName = g.Company
    ),
    RawRows AS ( -- every GateData record exactly as imported, one row per record, NEVER
                 -- merged with any other row. Used by the in/out/both views so 'no merging'
                 -- actually means no merging -- unlike Combined, nothing here is paired
                 -- across rows.
        SELECT
            CASE WHEN EffIn IS NOT NULL AND EffOut IS NOT NULL THEN 'native:' + CAST(id AS varchar(20))
                 WHEN EffIn IS NOT NULL THEN 'in:' + CAST(id AS varchar(20))
                 ELSE 'out:' + CAST(id AS varchar(20)) END AS RowKey,
            CASE WHEN EffIn IS NOT NULL AND EffOut IS NOT NULL THEN 'native'
                 WHEN EffIn IS NOT NULL THEN 'in-only'
                 ELSE 'out-only' END AS MatchType,
            CASE WHEN EffIn IS NOT NULL THEN id END AS InId,
            CASE WHEN EffOut IS NOT NULL THEN id END AS OutId,
            Company, Truck, Trailer, Operator, Comment, IDVerified,
            CASE WHEN EffIn IS NOT NULL THEN Gate_Location END AS InLocation,
            CASE WHEN EffOut IS NOT NULL THEN Gate_Location END AS OutLocation,
            EffIn AS InDateTime, EffOut AS OutDateTime,
            CASE WHEN EffIn IS NOT NULL THEN Date_Log END AS InDateLog,
            CASE WHEN EffOut IS NOT NULL THEN Date_Log END AS OutDateLog,
            EffIn AS SortableIn, EffOut AS SortableOut,
            CASE WHEN EffIn IS NOT NULL AND EffOut IS NOT NULL
                THEN DATEDIFF(minute, EffIn, EffOut)
            END AS DurationMin
        FROM EffRows
        WHERE EffIn IS NOT NULL OR EffOut IS NOT NULL
    ),
    BothRows AS ( -- one row already has both sides -- no merging needed
        SELECT
            'native:' + CAST(id AS varchar(20)) AS RowKey, 'native' AS MatchType,
            id AS InId, id AS OutId,
            Company, Truck, Trailer, Operator, Comment, IDVerified,
            Gate_Location AS InLocation, Gate_Location AS OutLocation,
            EffIn AS InDateTime, EffOut AS OutDateTime,
            Date_Log AS InDateLog, Date_Log AS OutDateLog
        FROM EffRows
        WHERE EffIn IS NOT NULL AND EffOut IS NOT NULL
    ),
    SingleSided AS ( -- every in-only or out-only row for a real truck number, unified into
                      -- one chronological stream per truck (see Balanced below)
        SELECT *, 'IN' AS Side, EffIn AS EvTime
        FROM EffRows
        WHERE EffIn IS NOT NULL AND EffOut IS NULL AND Truck IS NOT NULL AND Truck <> ''
        UNION ALL
        SELECT *, 'OUT' AS Side, EffOut AS EvTime
        FROM EffRows
        WHERE EffOut IS NOT NULL AND EffIn IS NULL AND Truck IS NOT NULL AND Truck <> ''
    ),
    Seq AS ( -- Walk each truck's single-sided events in time order and track how many legs
             -- are open at once (+1 per IN, -1 per OUT) -- the raw (unclamped) depth.
        SELECT *,
            SUM(CASE WHEN Side = 'IN' THEN 1 ELSE -1 END) OVER (
                PARTITION BY Truck, EffCompany
                ORDER BY EvTime, CASE WHEN Side = 'IN' THEN 0 ELSE 1 END, id
                ROWS UNBOUNDED PRECEDING
            ) AS RawBalance
        FROM SingleSided
    ),
    Clamped AS ( -- RawBalance floored at 0 -- the standard 'reflect off zero' trick:
                 -- today's balance minus the lowest the raw balance has ever dipped to
                 -- (floored at 0 itself, for a truck that's never gone into debt at all).
                 -- Written as CASE rather than LEAST()/GREATEST() -- those aren't available
                 -- before SQL Server 2022, and nothing else in this codebase assumes them.
        SELECT *,
            RawBalance - (CASE WHEN MIN(RawBalance) OVER (
                PARTITION BY Truck, EffCompany
                ORDER BY EvTime, CASE WHEN Side = 'IN' THEN 0 ELSE 1 END, id
                ROWS UNBOUNDED PRECEDING
            ) < 0 THEN MIN(RawBalance) OVER (
                PARTITION BY Truck, EffCompany
                ORDER BY EvTime, CASE WHEN Side = 'IN' THEN 0 ELSE 1 END, id
                ROWS UNBOUNDED PRECEDING
            ) ELSE 0 END) AS Balance
        FROM Seq
    ),
    ExcessOut AS ( -- an OUT is 'excess' (nothing open to close) exactly when clamping
                   -- swallowed its -1 -- i.e. the balance didn't move from the row before it
        SELECT *,
            CASE WHEN Side = 'OUT' AND Balance = LAG(Balance, 1, 0) OVER (
                PARTITION BY Truck, EffCompany
                ORDER BY EvTime, CASE WHEN Side = 'IN' THEN 0 ELSE 1 END, id
            ) THEN 1 ELSE 0 END AS IsExcessOut
        FROM Clamped
    ),
    Leveled AS ( -- Pairing an IN to an OUT by matching depth LEVEL (not raw ordinal
                 -- position) is what makes this self-correcting: previously, a single
                 -- stray/missing scan anywhere in a truck's history offset every later
                 -- 1st-in-with-1st-out, 2nd-with-2nd pairing for that truck FOREVER, even
                 -- once things were back to normal. Here, an orphan only disrupts the one
                 -- open/close cycle it's part of at its own depth -- once the depth returns
                 -- to a level, LevelSeq starts a fresh count there, so later, unrelated
                 -- visits pair correctly again instead of staying permanently offset.
        SELECT *,
            -- An excess OUT gets a Lvl keyed off its own (unique) id so it can never
            -- collide with a real IN's Lvl -- it falls out of the join below as its own
            -- out-only row, the same path a genuinely unmatched OUT already took, with no
            -- separate branch or UNION needed.
            CASE WHEN Side = 'OUT' AND IsExcessOut = 1 THEN -id - 1000000000
                 WHEN Side = 'IN' THEN Balance
                 ELSE Balance + 1 END AS Lvl,
            ROW_NUMBER() OVER (
                PARTITION BY Truck, EffCompany, Side,
                    CASE WHEN Side = 'OUT' AND IsExcessOut = 1 THEN -id - 1000000000
                         WHEN Side = 'IN' THEN Balance
                         ELSE Balance + 1 END
                ORDER BY EvTime, id
            ) AS LevelSeq
        FROM ExcessOut
    ),
    InOnly AS ( SELECT * FROM Leveled WHERE Side = 'IN' ),
    OutOnly AS ( SELECT * FROM Leveled WHERE Side = 'OUT' ),
    PairedRows AS ( -- matching depth level + occurrence-at-that-level, per truck; leftovers
                     -- on either side (FULL OUTER JOIN) surface as unmatched
        SELECT
            'pair:' + CAST(ISNULL(i.id, 0) AS varchar(20)) + '-' + CAST(ISNULL(o.id, 0) AS varchar(20)) AS RowKey,
            CASE WHEN i.id IS NOT NULL AND o.id IS NOT NULL THEN 'paired'
                 WHEN i.id IS NOT NULL THEN 'in-only'
                 ELSE 'out-only' END AS MatchType,
            i.id AS InId, o.id AS OutId,
            COALESCE(i.Company, o.Company) AS Company,
            COALESCE(i.Truck, o.Truck) AS Truck,
            COALESCE(i.Trailer, o.Trailer) AS Trailer,
            COALESCE(i.Operator, o.Operator) AS Operator,
            COALESCE(i.Comment, o.Comment) AS Comment,
            COALESCE(i.IDVerified, o.IDVerified) AS IDVerified,
            i.Gate_Location AS InLocation,
            o.Gate_Location AS OutLocation,
            i.EffIn AS InDateTime,
            o.EffOut AS OutDateTime,
            i.Date_Log AS InDateLog,
            o.Date_Log AS OutDateLog
        FROM InOnly i
        FULL OUTER JOIN OutOnly o
            ON i.Truck = o.Truck AND i.EffCompany = o.EffCompany AND i.Lvl = o.Lvl AND i.LevelSeq = o.LevelSeq
            -- Level-matching already guarantees the OUT comes at or after the IN that
            -- opened its level, but keep both guardrails as a safety net against a
            -- clock/data anomaly ever surfacing as a merged event instead of failing safe
            -- back to honest in-only/out-only entries.
            AND o.EffOut >= i.EffIn
            AND o.EffOut <= DATEADD(day, 7, i.EffIn)
    ),
    NoTruckRows AS ( -- no reliable key to pair on -- always unmatched, shown as-is
        SELECT
            CASE WHEN EffIn IS NOT NULL THEN 'in:' ELSE 'out:' END + CAST(id AS varchar(20)) AS RowKey,
            CASE WHEN EffIn IS NOT NULL THEN 'in-only' ELSE 'out-only' END AS MatchType,
            CASE WHEN EffIn IS NOT NULL THEN id END AS InId,
            CASE WHEN EffOut IS NOT NULL THEN id END AS OutId,
            Company, Truck, Trailer, Operator, Comment, IDVerified,
            CASE WHEN EffIn IS NOT NULL THEN Gate_Location END AS InLocation,
            CASE WHEN EffOut IS NOT NULL THEN Gate_Location END AS OutLocation,
            CASE WHEN EffIn IS NOT NULL THEN EffIn END AS InDateTime,
            CASE WHEN EffOut IS NOT NULL THEN EffOut END AS OutDateTime,
            CASE WHEN EffIn IS NOT NULL THEN Date_Log END AS InDateLog,
            CASE WHEN EffOut IS NOT NULL THEN Date_Log END AS OutDateLog
        FROM EffRows
        WHERE (Truck IS NULL OR Truck = '')
          AND (EffIn IS NOT NULL OR EffOut IS NOT NULL)
          AND NOT (EffIn IS NOT NULL AND EffOut IS NOT NULL) -- BothRows already covers this case
    ),
    Combined AS (
        SELECT $cols, InDateTime AS SortableIn, OutDateTime AS SortableOut,
            CASE WHEN InDateTime IS NOT NULL AND OutDateTime IS NOT NULL
                THEN DATEDIFF(minute, InDateTime, OutDateTime)
            END AS DurationMin
        FROM BothRows
        UNION ALL
        SELECT $cols, InDateTime AS SortableIn, OutDateTime AS SortableOut,
            CASE WHEN InDateTime IS NOT NULL AND OutDateTime IS NOT NULL
                THEN DATEDIFF(minute, InDateTime, OutDateTime)
            END AS DurationMin
        FROM PairedRows
        UNION ALL
        SELECT $cols, InDateTime AS SortableIn, OutDateTime AS SortableOut,
            CASE WHEN InDateTime IS NOT NULL AND OutDateTime IS NOT NULL
                THEN DATEDIFF(minute, InDateTime, OutDateTime)
            END AS DurationMin
        FROM NoTruckRows
    )";
}

// ---- View-dependent SQL fragments -----------------------------------------------------
// "view" picks which side(s) of Combined a row must have to count, which date field(s)
// the date-range filter checks, which location field a Location filter/group-by uses,
// and which date drives "group by day". Kept in one place so every query mode agrees.
function gate_view_where(string $view): string {
    if ($view === 'in') return 'InDateTime IS NOT NULL';
    if ($view === 'out') return 'OutDateTime IS NOT NULL';
    return '(InDateTime IS NOT NULL OR OutDateTime IS NOT NULL)'; // combined: always true, kept for clarity
}
function gate_date_condition(string $view): string {
    if ($view === 'in') {
        return '(InDateTime IS NOT NULL AND CAST(InDateTime AS DATE) BETWEEN :startDt AND :endDt)';
    }
    if ($view === 'out') {
        return '(OutDateTime IS NOT NULL AND CAST(OutDateTime AS DATE) BETWEEN :startDt AND :endDt)';
    }
    return '((InDateTime IS NOT NULL AND CAST(InDateTime AS DATE) BETWEEN :startDt AND :endDt)
           OR (OutDateTime IS NOT NULL AND CAST(OutDateTime AS DATE) BETWEEN :startDt AND :endDt))';
}
function gate_location_condition(string $view): string {
    if ($view === 'in') return 'InLocation = :location';
    if ($view === 'out') return 'OutLocation = :location';
    return '(InLocation = :location OR OutLocation = :location)';
}
function gate_location_group_expr(string $view): string {
    if ($view === 'in') return 'InLocation';
    if ($view === 'out') return 'OutLocation';
    return 'COALESCE(InLocation, OutLocation)'; // combined: prefer the entry-side location
}
function gate_day_expr(string $view): string {
    if ($view === 'in') return 'CAST(InDateTime AS DATE)';
    if ($view === 'out') return 'CAST(OutDateTime AS DATE)';
    // both/combined: a visit that legitimately spans midnight (in one day, out the next)
    // can have only one side actually inside the selected date range -- bucket by whichever
    // side matched the filter rather than always preferring In, so a row doesn't surface
    // under a day outside the range the user picked.
    return "CASE
        WHEN InDateTime IS NOT NULL AND CAST(InDateTime AS DATE) BETWEEN :startDt AND :endDt THEN CAST(InDateTime AS DATE)
        WHEN OutDateTime IS NOT NULL AND CAST(OutDateTime AS DATE) BETWEEN :startDt AND :endDt THEN CAST(OutDateTime AS DATE)
        ELSE COALESCE(CAST(InDateTime AS DATE), CAST(OutDateTime AS DATE))
    END";
}

// A drill-down "level" is any field the grouped table can break rows down by, whether it's
// the top-level Group By selection or one of the nested levels underneath it (Company ->
// Truck, Location -> Company -> Truck, Day -> Location -> Company -> Truck). One place to
// map a level name to its SQL expression, used both to GROUP BY a level and to filter down
// to one already-selected ancestor value on the way to a deeper level.
const GATE_LEVEL_TYPES = ['company', 'location', 'day', 'truck'];
function gate_level_expr(string $levelType, string $view): string {
    if ($levelType === 'truck') return 'Truck';
    if ($levelType === 'company') return 'Company';
    if ($levelType === 'location') return gate_location_group_expr($view);
    return gate_day_expr($view); // 'day'
}
function gate_level_condition(string $levelType, string $view, string $param): string {
    return gate_level_expr($levelType, $view) . " = $param";
}
// Narrows a WHERE clause down by a drill-down "path" -- the chain of ancestor levels +
// values already selected on the way down (e.g. [{type:'location', value:'Dock A'},
// {type:'company', value:'ACME'}]). Shared by the subgroup and group_detail modes so both
// apply it identically.
function gate_apply_path(string $where, array $params, array $path, string $view): array {
    foreach ($path as $i => $ancestor) {
        $p = ":anc$i";
        $where .= ' AND ' . gate_level_condition($ancestor['type'], $view, $p);
        $params[$p] = $ancestor['value'];
    }
    return [$where, $params];
}

// ---- Shared row shaping ----
function gate_map_row($r) {
    return [
        'rowKey'      => $r['RowKey'],
        'matchType'   => $r['MatchType'],
        'company'     => $r['Company'],
        'truck'       => $r['Truck'],
        'trailer'     => $r['Trailer'],
        'operator'    => $r['Operator'],
        'driver'      => $r['Driver'] ?? null,
        'comment'     => $r['Comment'],
        'idVerified'  => $r['IDVerified'],
        'inLocation'  => $r['InLocation'],
        'outLocation' => $r['OutLocation'],
        'in'          => $r['InDateTime'],
        'out'         => $r['OutDateTime'],
        'durationMin' => $r['DurationMin'] !== null ? (int) $r['DurationMin'] : null,
        'dateLog'     => $r['InDateLog'] ?? $r['OutDateLog'],
    ];
}

try {
    $start    = gate_str($_GET['start'] ?? '');
    $end      = gate_str($_GET['end'] ?? '');
    $company  = gate_str($_GET['company'] ?? '');
    $location = gate_str($_GET['location'] ?? '');
    $view     = gate_str($_GET['view'] ?? 'combined');
    if (!in_array($view, ['in', 'out', 'both', 'combined'], true)) {
        $view = 'combined';
    }
    $mode     = gate_str($_GET['mode'] ?? 'summary');
    $group    = gate_str($_GET['group'] ?? 'none');
    if (!in_array($group, ['none', 'company', 'location', 'day'], true)) {
        $group = 'none';
    }

    if (!gate_valid_date($start) || !gate_valid_date($end)) {
        $y = (new DateTime('yesterday'))->format('Y-m-d');
        $start = $y;
        $end = $y;
    }
    if ($start > $end) {
        [$start, $end] = [$end, $start];
    }

    $pdo = get_pdo();
    $cte = gate_combined_cte_defs();
    // Only "combined" ever merges rows across a truck's in-only/out-only events. In, Out,
    // and Both all read from RawRows -- one row per GateData record, exactly as imported.
    $sourceTable = ($view === 'combined') ? 'Combined' : 'RawRows';

    $viewWhere = gate_view_where($view);
    $dateCond = gate_date_condition($view);
    $locationCond = gate_location_condition($view);
    $dateParams = [':startDt' => $start, ':endDt' => $end];

    // ---- Date-only WHERE, used by lookups (dropdowns scoped to range + view only,
    // cross-filtered by whichever OTHER Asset Selection is currently active) ----
    $dateWhere = "WHERE $viewWhere AND $dateCond";
    // Driver selection (exact name). Driver is not in GateData: it is looked up from the Drivers
    // list (dbo.DriverAssetInfo) by truck number when the source is materialised below.
    $driverQ = trim(gate_str($_GET['driver'] ?? ''));
    $baseWhere = $dateWhere;      // range + view only, no driver (used for the Driver dropdown itself)
    if ($driverQ !== '' && $driverQ !== 'ALL') {
        $dateWhere .= " AND Driver = :driverQ";
        $dateParams[':driverQ'] = $driverQ;
    }
    // Truck selection (exact truck number), applied the same way.
    $truckQ = trim(gate_str($_GET['truck'] ?? ''));
    $baseWhere2 = $dateWhere;      // range + view + driver, no truck (used for the Truck dropdown itself)
    if ($truckQ !== '' && $truckQ !== 'ALL') {
        $dateWhere .= " AND Truck = :truckQ";
        $dateParams[':truckQ'] = $truckQ;
    }

    // ---- Evaluate the pairing chain ONCE per request ----
    // The CTE chain (windowed running balances over every GateData row, FULL OUTER JOIN
    // pairing) is expensive, and every query below used to re-run it from scratch
    // (stats + count + page = 3+ full evaluations). Materialise the chosen source into a
    // session temp table once, then let every later query read that instead. $cte is
    // swapped for a harmless one-row CTE so the existing ";WITH $cte, ..." text still works.
    $gateT0 = microtime(true);
    $pdo->exec("IF OBJECT_ID('tempdb..#GateSrc') IS NOT NULL DROP TABLE #GateSrc");
    // Driver per truck from the Drivers list: the current (not left) driver if there is one, else any.
    // Written to fail soft (no names) if the list can't be read, so the report still loads.
    $drvSql = "LEFT JOIN (
            SELECT Tk, Drv FROM (
                SELECT LTRIM(RTRIM(Truck)) AS Tk, LTRIM(RTRIM(Driver)) AS Drv,
                    ROW_NUMBER() OVER (PARTITION BY LTRIM(RTRIM(Truck))
                        ORDER BY CASE WHEN LeaveReason IS NULL THEN 0 ELSE 1 END, [Emp #]) AS rn
                FROM dbo.DriverAssetInfo
                WHERE ISNULL(LTRIM(RTRIM(Truck)), '') <> '' AND ISNULL(LTRIM(RTRIM(Driver)), '') <> ''
            ) z WHERE rn = 1
        ) d ON d.Tk = LTRIM(RTRIM(s.Truck))";
    try {
        $pdo->exec(";WITH $cte SELECT s.*, d.Drv AS Driver INTO #GateSrc FROM $sourceTable s $drvSql");
    } catch (Throwable $e) {
        $pdo->exec("IF OBJECT_ID('tempdb..#GateSrc') IS NOT NULL DROP TABLE #GateSrc");
        $pdo->exec(";WITH $cte SELECT s.*, CAST(NULL AS varchar(100)) AS Driver INTO #GateSrc FROM $sourceTable s");
    }
    $gateMatMs = (int) round((microtime(true) - $gateT0) * 1000);
    $cte = 'GateNoop AS (SELECT 1 AS n)';
    $sourceTable = '#GateSrc';
    header('X-Gate-Materialize-Ms: ' . $gateMatMs);

    if ($mode === 'lookups') {
        $companiesWhere = $dateWhere;
        $companiesParams = $dateParams;
        if ($location !== '' && $location !== 'ALL') {
            $companiesWhere .= " AND $locationCond";
            $companiesParams[':location'] = $location;
        }
        $companies = gate_run($pdo, ";WITH $cte
            SELECT DISTINCT Company
            FROM $sourceTable
            $companiesWhere AND Company IS NOT NULL AND Company <> ''
            ORDER BY Company
        ", $companiesParams)->fetchAll(PDO::FETCH_COLUMN);

        $locationsWhere = $dateWhere;
        $locationsParams = $dateParams;
        if ($company !== '' && $company !== 'ALL') {
            $locationsWhere .= ' AND Company = :company';
            $locationsParams[':company'] = $company;
        }
        // "combined" pulls from both In and Out locations (UNION dedups); in/out pull
        // from just their own side.
        $locationBranches = [];
        if ($view !== 'out') $locationBranches[] = "SELECT InLocation AS Location FROM $sourceTable $locationsWhere";
        if ($view !== 'in') $locationBranches[] = "SELECT OutLocation AS Location FROM $sourceTable $locationsWhere";
        $locations = gate_run($pdo, ";WITH $cte
            SELECT DISTINCT Location FROM (" . implode(' UNION ', $locationBranches) . ") u
            WHERE Location IS NOT NULL AND Location <> ''
            ORDER BY Location
        ", $locationsParams)->fetchAll(PDO::FETCH_COLUMN);

        $driversWhere = $baseWhere;
        $driversParams = [':startDt' => $start, ':endDt' => $end];
        if ($truckQ !== '' && $truckQ !== 'ALL') {
            $driversWhere .= ' AND Truck = :truckQ';
            $driversParams[':truckQ'] = $truckQ;
        }
        if ($company !== '' && $company !== 'ALL') {
            $driversWhere .= ' AND Company = :company';
            $driversParams[':company'] = $company;
        }
        if ($location !== '' && $location !== 'ALL') {
            $driversWhere .= " AND $locationCond";
            $driversParams[':location'] = $location;
        }
        $drivers = gate_run($pdo, ";WITH $cte
            SELECT DISTINCT Driver FROM $sourceTable
            $driversWhere AND Driver IS NOT NULL AND Driver <> ''
            ORDER BY Driver
        ", $driversParams)->fetchAll(PDO::FETCH_COLUMN);

        $trucksWhere = $baseWhere2;
        $trucksParams = [':startDt' => $start, ':endDt' => $end];
        if ($driverQ !== '' && $driverQ !== 'ALL') $trucksParams[':driverQ'] = $driverQ;
        if ($company !== '' && $company !== 'ALL') {
            $trucksWhere .= ' AND Company = :company';
            $trucksParams[':company'] = $company;
        }
        if ($location !== '' && $location !== 'ALL') {
            $trucksWhere .= " AND $locationCond";
            $trucksParams[':location'] = $location;
        }
        $trucks = gate_run($pdo, ";WITH $cte
            SELECT DISTINCT Truck FROM $sourceTable
            $trucksWhere AND Truck IS NOT NULL AND Truck <> ''
            ORDER BY Truck
        ", $trucksParams)->fetchAll(PDO::FETCH_COLUMN);

        echo json_encode(['ok' => true, 'companies' => $companies, 'locations' => $locations, 'drivers' => $drivers, 'trucks' => $trucks]);
        exit;
    }

    // ---- Shared WHERE (view + date range + Asset Selections) ----
    $where = $dateWhere;
    $params = $dateParams;
    if ($company !== '' && $company !== 'ALL') {
        $where .= ' AND Company = :company';
        $params[':company'] = $company;
    }
    if ($location !== '' && $location !== 'ALL') {
        $where .= " AND $locationCond";
        $params[':location'] = $location;
    }

    // Decode the drill-down "path" once, shared by the subgroup and group_detail modes.
    $ancestorPath = [];
    if (in_array($mode, ['subgroup', 'group_detail'], true)) {
        $rawPath = json_decode(gate_str($_GET['path'] ?? '[]'), true);
        if (is_array($rawPath)) {
            foreach ($rawPath as $ancestor) {
                $aType = gate_str($ancestor['type'] ?? '');
                if (!in_array($aType, GATE_LEVEL_TYPES, true)) continue;
                $ancestorPath[] = ['type' => $aType, 'value' => (string) ($ancestor['value'] ?? '')];
            }
        }
    }

    // =====================================================================
    // MODE: subgroup — one drill-down level below the top group (or below another
    // subgroup), grouped by :levelType and filtered down by :path. E.g. expanding a
    // Location group (path=[{location, 'Dock A'}]) with levelType=company returns each
    // Company's stats within that Location.
    // =====================================================================
    if ($mode === 'subgroup') {
        $levelType = gate_str($_GET['levelType'] ?? '');
        if (!in_array($levelType, GATE_LEVEL_TYPES, true)) {
            echo json_encode(['ok' => false, 'error' => 'Invalid level type']);
            exit;
        }
        [$subWhere, $subParams] = gate_apply_path($where, $params, $ancestorPath, $view);
        $groupByExpr = gate_level_expr($levelType, $view);

        $CAP = 500;
        $totalSubGroups = (int) gate_run($pdo, ";WITH $cte
            SELECT COUNT(*) FROM (
                SELECT $groupByExpr AS gk FROM $sourceTable $subWhere GROUP BY $groupByExpr
            ) g
        ", $subParams)->fetchColumn();

        $rows = gate_run($pdo, ";WITH $cte
            SELECT TOP ($CAP)
                $groupByExpr AS GroupKey,
                $groupByExpr AS GroupLabel,
                COUNT(*) AS EventCount,
                COUNT(DISTINCT Truck) AS TruckCount,
                AVG(CAST(DurationMin AS FLOAT)) AS AvgDurationMin,
                SUM(CASE WHEN InDateTime IS NOT NULL AND OutDateTime IS NULL THEN 1 ELSE 0 END) AS StillOnSite,
                SUM(CASE WHEN MatchType IN ('in-only', 'out-only') THEN 1 ELSE 0 END) AS UnmatchedCount,
                MIN(COALESCE(InDateTime, OutDateTime)) AS FirstEvent,
                MAX(COALESCE(OutDateTime, InDateTime)) AS LastEvent
            FROM $sourceTable
            $subWhere
            GROUP BY $groupByExpr
            ORDER BY $groupByExpr ASC
        ", $subParams)->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'ok' => true,
            'groups' => array_map(function ($g) {
                return [
                    'key'            => $g['GroupKey'],
                    'label'          => $g['GroupLabel'],
                    'eventCount'     => (int) $g['EventCount'],
                    'truckCount'     => (int) $g['TruckCount'],
                    'avgDurationMin' => $g['AvgDurationMin'] !== null ? round((float) $g['AvgDurationMin'], 1) : null,
                    'stillOnSite'    => (int) $g['StillOnSite'],
                    'unmatched'      => (int) $g['UnmatchedCount'],
                    'firstEvent'     => $g['FirstEvent'],
                    'lastEvent'      => $g['LastEvent'],
                ];
            }, $rows),
            'totalSubGroups' => $totalSubGroups,
            'truncated' => $totalSubGroups > $CAP,
        ]);
        exit;
    }

    // =====================================================================
    // MODE: group_detail — the individual events under one fully-drilled-down path.
    // =====================================================================
    if ($mode === 'group_detail') {
        [$detailWhere, $detailParams] = gate_apply_path($where, $params, $ancestorPath, $view);

        $CAP = 500;
        $totalInGroup = (int) gate_run($pdo, ";WITH $cte SELECT COUNT(*) FROM $sourceTable $detailWhere", $detailParams)->fetchColumn();

        $sortableExpr = $view === 'out' ? 'SortableOut' : 'COALESCE(SortableIn, SortableOut)';
        $rows = gate_run($pdo, ";WITH $cte
            SELECT TOP ($CAP) *
            FROM $sourceTable
            $detailWhere
            ORDER BY $sortableExpr ASC
        ", $detailParams)->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'ok' => true,
            'rows' => array_map('gate_map_row', $rows),
            'totalInGroup' => $totalInGroup,
            'truncated' => $totalInGroup > $CAP,
        ]);
        exit;
    }

    // =====================================================================
    // MODE: summary — stats, and either flat gate-event rows or group summaries
    // =====================================================================
    $statsRow = gate_run($pdo, ";WITH $cte
        SELECT
            COUNT(*) AS EventCount,
            COUNT(DISTINCT Company) AS UniqueCompanies,
            COUNT(DISTINCT Truck) AS UniqueTrucks,
            AVG(CAST(DurationMin AS FLOAT)) AS AvgDurationMin,
            SUM(CASE WHEN InDateTime IS NOT NULL AND OutDateTime IS NULL THEN 1 ELSE 0 END) AS StillOnSite,
            SUM(CASE WHEN MatchType IN ('in-only', 'out-only') THEN 1 ELSE 0 END) AS Unmatched
        FROM $sourceTable
        $where
    ", $params)->fetch(PDO::FETCH_ASSOC);

    $out = [
        'ok' => true,
        'view' => $view,
        'group' => $group,
        'stats' => [
            'eventCount'      => (int) ($statsRow['EventCount'] ?? 0),
            'uniqueCompanies' => (int) ($statsRow['UniqueCompanies'] ?? 0),
            'uniqueTrucks'    => (int) ($statsRow['UniqueTrucks'] ?? 0),
            'avgDurationMin'  => $statsRow['AvgDurationMin'] !== null ? round((float) $statsRow['AvgDurationMin'], 1) : null,
            'stillOnSite'     => (int) ($statsRow['StillOnSite'] ?? 0),
            'unmatched'       => (int) ($statsRow['Unmatched'] ?? 0),
        ],
    ];

    $pageSize = 50;
    $page = max(1, (int) ($_GET['page'] ?? 1));

    if ($group === 'none') {
        $locExpr = gate_location_group_expr($view);
        $sortMap = [
            'company' => 'Company', 'truck' => 'Truck', 'in' => 'InDateTime', 'out' => 'OutDateTime',
            'duration' => 'DurationMin', 'trailer' => 'Trailer', 'operator' => 'Operator', 'driver' => 'Driver',
            'location' => $locExpr, 'idverified' => 'IDVerified', 'comment' => 'Comment',
            'dateLog' => 'COALESCE(InDateLog, OutDateLog)', 'matchType' => 'MatchType',
            'inLocation' => 'InLocation', 'outLocation' => 'OutLocation',
        ];
        $sortKey = gate_str($_GET['sort'] ?? ($view === 'out' ? 'out' : 'in'));
        $sortCol = $sortMap[$sortKey] ?? 'InDateTime';
        $sortDir = (strtoupper(gate_str($_GET['dir'] ?? 'DESC')) === 'ASC') ? 'ASC' : 'DESC';

        $totalRows = (int) gate_run($pdo, ";WITH $cte SELECT COUNT(*) FROM $sourceTable $where", $params)->fetchColumn();
        $totalPages = max(1, (int) ceil($totalRows / $pageSize));
        $page = min($page, $totalPages);
        $startRow = ($page - 1) * $pageSize + 1;
        $endRow   = $startRow + $pageSize - 1;

        $rowParams = $params + [':startRow' => $startRow, ':endRow' => $endRow];
        $rows = gate_run($pdo, ";WITH $cte,
            Ordered AS (
                SELECT *, ROW_NUMBER() OVER (ORDER BY $sortCol $sortDir, RowKey $sortDir) AS RowNum
                FROM $sourceTable
                $where
            )
            SELECT * FROM Ordered
            WHERE RowNum BETWEEN :startRow AND :endRow
            ORDER BY RowNum
        ", $rowParams)->fetchAll(PDO::FETCH_ASSOC);

        $out['rows'] = array_map('gate_map_row', $rows);
        $out['page'] = $page;
        $out['pageSize'] = $pageSize;
        $out['totalRows'] = $totalRows;
        $out['totalPages'] = $totalPages;
    } else {
        if ($group === 'company') {
            $groupByExpr    = 'Company';
            $groupKeyExpr   = 'Company';
            $groupLabelExpr = 'Company';
        } elseif ($group === 'location') {
            $groupByExpr    = gate_location_group_expr($view);
            $groupKeyExpr   = gate_location_group_expr($view);
            $groupLabelExpr = gate_location_group_expr($view);
        } else { // day
            $groupByExpr    = gate_day_expr($view);
            $groupKeyExpr   = "CONVERT(varchar(10), " . gate_day_expr($view) . ", 120)";
            $groupLabelExpr = "CONVERT(varchar(10), " . gate_day_expr($view) . ", 120)";
        }

        $groupSortMap = [
            'label' => 'GroupLabel', 'events' => 'EventCount', 'trucks' => 'TruckCount',
            'duration' => 'AvgDurationMin', 'onsite' => 'StillOnSite', 'unmatched' => 'UnmatchedCount',
            'first' => 'FirstEvent', 'last' => 'LastEvent',
        ];
        $groupSortKey = gate_str($_GET['sort'] ?? 'label');
        $groupSortCol = $groupSortMap[$groupSortKey] ?? 'GroupLabel';
        $groupSortDir = (strtoupper(gate_str($_GET['dir'] ?? 'ASC')) === 'DESC') ? 'DESC' : 'ASC';

        $totalGroups = (int) gate_run($pdo, ";WITH $cte
            SELECT COUNT(*) FROM (
                SELECT $groupByExpr AS gk FROM $sourceTable $where GROUP BY $groupByExpr
            ) g
        ", $params)->fetchColumn();
        $totalPages = max(1, (int) ceil($totalGroups / $pageSize));
        $page = min($page, $totalPages);
        $startRow = ($page - 1) * $pageSize + 1;
        $endRow   = $startRow + $pageSize - 1;

        $groupParams = $params + [':startRow' => $startRow, ':endRow' => $endRow];
        $groups = gate_run($pdo, ";WITH $cte,
            agg AS (
                SELECT
                    $groupKeyExpr AS GroupKey,
                    $groupLabelExpr AS GroupLabel,
                    COUNT(*) AS EventCount,
                    COUNT(DISTINCT Truck) AS TruckCount,
                    AVG(CAST(DurationMin AS FLOAT)) AS AvgDurationMin,
                    SUM(CASE WHEN InDateTime IS NOT NULL AND OutDateTime IS NULL THEN 1 ELSE 0 END) AS StillOnSite,
                    SUM(CASE WHEN MatchType IN ('in-only', 'out-only') THEN 1 ELSE 0 END) AS UnmatchedCount,
                    MIN(COALESCE(InDateTime, OutDateTime)) AS FirstEvent,
                    MAX(COALESCE(OutDateTime, InDateTime)) AS LastEvent
                FROM $sourceTable
                $where
                GROUP BY $groupByExpr
            ),
            combined_paged AS (
                SELECT *, ROW_NUMBER() OVER (ORDER BY $groupSortCol $groupSortDir) AS RowNum
                FROM agg
            )
            SELECT * FROM combined_paged WHERE RowNum BETWEEN :startRow AND :endRow ORDER BY RowNum
        ", $groupParams)->fetchAll(PDO::FETCH_ASSOC);

        $out['groups'] = array_map(function ($g) {
            return [
                'key'            => $g['GroupKey'],
                'label'          => $g['GroupLabel'],
                'eventCount'     => (int) $g['EventCount'],
                'truckCount'     => (int) $g['TruckCount'],
                'avgDurationMin' => $g['AvgDurationMin'] !== null ? round((float) $g['AvgDurationMin'], 1) : null,
                'stillOnSite'    => (int) $g['StillOnSite'],
                'unmatched'      => (int) $g['UnmatchedCount'],
                'firstEvent'     => $g['FirstEvent'],
                'lastEvent'      => $g['LastEvent'],
            ];
        }, $groups);
        $out['page'] = $page;
        $out['pageSize'] = $pageSize;
        $out['totalGroups'] = $totalGroups;
        $out['totalPages'] = $totalPages;
    }

    echo json_encode($out);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => safe_err($e)]);
}
