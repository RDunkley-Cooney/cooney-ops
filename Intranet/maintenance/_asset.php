<?php
/**
 * Shared asset-info lookup for the Maintenance reports.
 *
 * A unit is either a tractor (dbo.VehicleAssetInfo.Number, e.g. 2003 -- the safety tables
 * write it with a trailing "T", e.g. 2003T) or a trailer (dbo.TrailerAssetInfo.Number).
 * Both tables are looked up for every row (TOP 1, exact match preferred so a "2003" and a
 * "2003T" asset row can never fan a unit out into two rows) and asset_pick() decides which
 * one describes the unit (trailer Unit Types only match TrailerAssetInfo, everything else only VehicleAssetInfo).
 */

/** SQL: the row's Unit Type is a trailer. Tank trailers (units ending TK) have Unit Type TANKER, other trailers TRAILER; both live in dbo.TrailerAssetInfo. */
function asset_is_trailer_sql(string $alias): string {
    return "(ISNULL({$alias}.[Unit Type], '') LIKE '%trailer%' OR ISNULL({$alias}.[Unit Type], '') LIKE '%tanker%')";
}

/** PHP twin of asset_is_trailer_sql() for a Unit Type value. */
function asset_type_is_trailer($type): bool {
    return stripos((string)$type, 'trailer') !== false || stripos((string)$type, 'tanker') !== false;
}

/** SQL fragment: two OUTER APPLYs against the alias of a table with a [Unit] column. */
function asset_apply_sql(string $alias): string {
    return "
        OUTER APPLY (
            SELECT TOP 1 v.Number, v.Make, v.Model, v.[Type], v.[Year], v.EngineMake, v.EngineModel, v.Owned, v.Active
            FROM dbo.VehicleAssetInfo v
            WHERE (v.Number = {$alias}.[Unit] OR v.Number + 'T' = {$alias}.[Unit])
              AND NOT " . asset_is_trailer_sql($alias) . "
            ORDER BY CASE WHEN v.Number = {$alias}.[Unit] THEN 0 ELSE 1 END
        ) va
        OUTER APPLY (
            SELECT TOP 1 t.Number, t.Make, t.Axles, t.[Type], t.[Year], t.Owned, t.Active, t.[Serial Number],
                   CONVERT(varchar(10), t.[In Service], 120) AS InService
            FROM dbo.TrailerAssetInfo t
            WHERE t.Number = {$alias}.[Unit]
              AND " . asset_is_trailer_sql($alias) . "
        ) ta
        OUTER APPLY (
            SELECT TOP 1 x.Decision FROM dbo.AssetExceptions x WHERE x.Unit = {$alias}.[Unit]
        ) ex";
}

/** SQL fragment: the columns asset_pick() reads (append to a SELECT list). */
function asset_select_sql(): string {
    return "va.Number AS V_Number, va.Make AS V_Make, va.Model AS V_Model, va.[Type] AS V_Type, va.[Year] AS V_Year,
            va.EngineMake AS V_EngineMake, va.EngineModel AS V_EngineModel, va.Owned AS V_Owned, va.Active AS V_Active,
            ta.Number AS T_Number, ta.Make AS T_Make, ta.Axles AS T_Axles, ta.[Type] AS T_Type, ta.[Year] AS T_Year,
            ta.Owned AS T_Owned, ta.Active AS T_Active, ta.[Serial Number] AS T_Serial, ta.InService AS T_InService,
            ex.Decision AS X_Decision";
}

/** Turn one result row into the asset fields the pages show (all null when no asset row matched). */
function asset_pick(array $r): array {
    // The SQL already looked trailers up only in TrailerAssetInfo and everything else only in
    // VehicleAssetInfo (by Unit Type), so at most one of the two rows is present.
    $useTrailer = $r['T_Number'] !== null;
    $none = ['make' => null, 'model' => null, 'year' => null, 'atype' => null, 'owned' => null, 'active' => null,
             'axles' => null, 'serial' => null, 'inservice' => null, 'engine' => null, 'kind' => null];
    if ($useTrailer) {
        return ['make' => $r['T_Make'], 'model' => null, 'year' => $r['T_Year'] === null ? null : (int)$r['T_Year'],
                'atype' => $r['T_Type'], 'owned' => $r['T_Owned'], 'active' => $r['T_Active'] === null ? null : (int)$r['T_Active'],
                'axles' => $r['T_Axles'] === null ? null : (int)$r['T_Axles'], 'serial' => $r['T_Serial'],
                'inservice' => $r['T_InService'], 'engine' => null, 'kind' => 'Trailer'];
    }
    if ($r['V_Number'] !== null) {
        $engine = trim(trim((string)$r['V_EngineMake']) . ' ' . trim((string)$r['V_EngineModel']));
        return ['make' => $r['V_Make'], 'model' => $r['V_Model'], 'year' => $r['V_Year'] === null ? null : (int)$r['V_Year'],
                'atype' => $r['V_Type'], 'owned' => $r['V_Owned'], 'active' => $r['V_Active'] === null ? null : (int)$r['V_Active'],
                'axles' => null, 'serial' => null, 'inservice' => null, 'engine' => $engine === '' ? null : $engine, 'kind' => 'Tractor'];
    }
    return $none;
}

/**
 * Should this row appear in a report? Yes when the unit is in an asset table, or when it is not
 * but the Missing Assets report has it marked Include. A unit marked Exclude is always left out, and so is
 * anything with no decision yet (Pending) that is not in an asset table. Needs the columns from asset_select_sql().
 */
function asset_keep(array $r): bool {
    // An explicit Exclude on Missing Assets always wins -- even for a unit that is in an asset table.
    if (($r['X_Decision'] ?? null) === 'Exclude') return false;
    $p = asset_pick($r);
    // An INACTIVE asset (Active = 0 in TrailerAssetInfo or VehicleAssetInfo) is treated like a missing one:
    // hidden unless Missing Assets says Include.
    if ($p['kind'] !== null && $p['active'] === 0) return ($r['X_Decision'] ?? null) === 'Include';
    if ($p['kind'] !== null) return true;
    return ($r['X_Decision'] ?? null) === 'Include';
}

/** SQL: units in the safety tables that need a decision -- not in the matching asset table, or inactive there (one row per table row, with a Reason). */
function asset_missing_sql(): string {
    // Trailers are only looked for in TrailerAssetInfo, every other unit only in VehicleAssetInfo.
    $none = fn(string $a) => "((" . asset_is_trailer_sql($a) . "
                AND NOT EXISTS (SELECT 1 FROM dbo.TrailerAssetInfo t WHERE t.Number = {$a}.[Unit]))
               OR (NOT " . asset_is_trailer_sql($a) . "
                AND NOT EXISTS (SELECT 1 FROM dbo.VehicleAssetInfo v WHERE v.Number = {$a}.[Unit] OR v.Number + 'T' = {$a}.[Unit])))";
    $inactive = fn(string $a) => "((" . asset_is_trailer_sql($a) . "
                AND EXISTS (SELECT 1 FROM dbo.TrailerAssetInfo t WHERE t.Number = {$a}.[Unit] AND t.Active = 0))
               OR (NOT " . asset_is_trailer_sql($a) . "
                AND EXISTS (SELECT 1 FROM dbo.VehicleAssetInfo v WHERE (v.Number = {$a}.[Unit] OR v.Number + 'T' = {$a}.[Unit]) AND v.Active = 0)))";
    $nm = 'Not in asset table';
    $in = 'Inactive in asset table';
    $names = ['Unit', 'UnitType', 'StatusRows', 'HistoryRows', 'PMRows', 'DueDate', 'LastCompleted', 'Reason'];
    $nullDate = 'CAST(NULL AS varchar(10))';
    $src = [
        ['dbo.AnnualSafety', ['1', '0', '0'], "CONVERT(varchar(10), a.[Due Date], 120)", $nullDate],
        ['dbo.AnnualSafetyHistory', ['0', '1', '0'], $nullDate, "CONVERT(varchar(10), a.[Completed Date], 120)"],
        ['dbo.PMDue', ['0', '0', '1'], "CONVERT(varchar(10), a.[Due Date], 120)", "CONVERT(varchar(10), a.[Last Done], 120)"],
    ];
    $branches = [];
    foreach ($src as $i => $t) {
        foreach ([[$nm, $none('a')], [$in, $inactive('a')]] as $j => $c) {
            $exprs = array_merge(["LTRIM(RTRIM(a.[Unit]))", "a.[Unit Type]"], $t[1], [$t[2], $t[3], "'{$c[0]}'"]);
            if ($i === 0 && $j === 0) {   // only the first SELECT of a UNION names the columns
                foreach ($exprs as $k => $e) $exprs[$k] = "{$e} AS {$names[$k]}";
            }
            $branches[] = "SELECT " . implode(', ', $exprs) . " FROM {$t[0]} a WHERE {$c[1]}";
        }
    }
    return implode("\nUNION ALL\n", $branches);
}

/**
 * Open work orders per unit from dbo.OpenWorkOrders (loaded by the outside job; sql/62 grants SELECT):
 * [ 'unit' => ['n' => open count, 'latest' => most recently opened WO number, 'since' => oldest opened date] ].
 * Returns null when the table can't be read, so the page just leaves the open-WO columns out.
 */
function open_wo_by_unit(PDO $pdo) {
    try {
        $st = $pdo->query("
            SELECT x.[Unit], x.n, x.latest, CONVERT(varchar(10), x.since, 120) AS since
            FROM (SELECT [Unit], [Work Order] AS latest,
                         COUNT(*) OVER (PARTITION BY [Unit]) AS n,
                         MIN([Opened Date]) OVER (PARTITION BY [Unit]) AS since,
                         ROW_NUMBER() OVER (PARTITION BY [Unit] ORDER BY [Opened Date] DESC, [Work Order] DESC) AS rn
                  FROM dbo.OpenWorkOrders) x
            WHERE x.rn = 1");
        $map = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $map[trim((string)$r['Unit'])] = ['n' => (int)$r['n'], 'latest' => trim((string)$r['latest']), 'since' => $r['since']];
        }
        return $map;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Every open work order per unit, newest opened first: [ 'unit' => [ ['wo' => 'BEL-0004', 'opened' => '2026-09-01'], ... ] ].
 * Null when the table can't be read. PM History uses it to show a unit's OTHER open work orders (its own excluded).
 */
function open_wo_list(PDO $pdo) {
    try {
        $st = $pdo->query("SELECT [Unit], [Work Order] AS wo, CONVERT(varchar(10), [Opened Date], 120) AS opened
                           FROM dbo.OpenWorkOrders ORDER BY [Opened Date] DESC, [Work Order] DESC");
        $map = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $map[trim((string)$r['Unit'])][] = ['wo' => trim((string)$r['wo']), 'opened' => $r['opened']];
        return $map;
    } catch (Throwable $e) {
        return null;
    }
}

/** Fill openWO / latestWO / openSince on every row from open_wo_by_unit() (null on all rows when unavailable). */
function open_wo_apply(array &$rows, $map, string $unitKey = 'unit') {
    foreach ($rows as &$r) {
        $u = $r[$unitKey];
        if ($map === null) { $r['openWO'] = null; $r['latestWO'] = null; $r['openSince'] = null; continue; }
        $m = $map[$u] ?? null;
        $r['openWO'] = $m ? $m['n'] : 0;
        $r['latestWO'] = $m ? $m['latest'] : null;
        $r['openSince'] = $m ? $m['since'] : null;
    }
    unset($r);
}

