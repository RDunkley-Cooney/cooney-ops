<?php
/**
 * Counts of WARNING lines in dbo.TaskExecutionLog over the last N hours, for the IT hub card and the Job Activity tile.
 * 'real' leaves out lines that match the Data chat's ignore list (dbo.DataHealthWarningIgnore: skipped duplicates, the end-of-run status line); 'routine' is those lines.
 * If the ignore list can't be applied, 'ok' is false and every line counts as real. Never throws.
 */
function jw_counts(PDO $pdo, int $hours = 24): array {   // $hours = 0 counts from midnight today, the same window as Exceptions > Today
    $out = ['real' => 0, 'routine' => 0, 'tasks' => 0, 'ok' => true];
    $where = "UPPER(LTRIM(RTRIM(l.LogLevel))) IN ('WARN', 'WARNING') AND l.LogDateTime >= " . ($hours > 0 ? "DATEADD(hour, -" . (int)$hours . ", GETDATE())" : "CAST(CAST(GETDATE() AS date) AS datetime)");
    $flag = "CASE WHEN EXISTS (SELECT 1 FROM dbo.DataHealthWarningIgnore g WHERE g.Active = 1 AND (g.TaskNumber IS NULL OR CAST(g.TaskNumber AS varchar(10)) = CAST(l.TaskNumber AS varchar(10))) AND l.LogMessage LIKE g.Pattern) THEN 1 ELSE 0 END";
    foreach ([true, false] as $useFlag) {
        try {
            $sql = $useFlag
                ? "SELECT SUM(CASE WHEN R = 0 THEN 1 ELSE 0 END) AS RealN, SUM(R) AS RoutineN, COUNT(DISTINCT CASE WHEN R = 0 THEN N END) AS TasksN FROM (SELECT l.TaskNumber AS N, $flag AS R FROM dbo.TaskExecutionLog l WHERE $where) x"
                : "SELECT COUNT(*) AS RealN, 0 AS RoutineN, COUNT(DISTINCT l.TaskNumber) AS TasksN FROM dbo.TaskExecutionLog l WHERE $where";
            $r = $pdo->query($sql)->fetch(PDO::FETCH_ASSOC);
            return ['real' => (int)$r['RealN'], 'routine' => (int)$r['RoutineN'], 'tasks' => (int)$r['TasksN'], 'ok' => $useFlag];
        } catch (Throwable $e) { continue; }
    }
    $out['ok'] = false;
    return $out;
}
