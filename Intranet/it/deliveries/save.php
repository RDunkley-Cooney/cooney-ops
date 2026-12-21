<?php
/**
 * IT > Deliveries > Settings: change a feed's name, category, Active flag or note (no add, no schedule fields) through the Data chat's procedure dbo.usp_FeedExpectationSave.
 * POST: the form fields (see $in below). Returns { ok, row } or { ok:false, error } where error is the procedure's own message.
 * Written through get_pdo_fuel() (fuel_editor, granted EXECUTE by sql/239). The procedure writes dbo.FeedExpectationLog itself.
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('it-deliveries-edit');
header('Content-Type: application/json; charset=utf-8');
function dv_bad(string $m, int $code = 400) { http_response_code($code); echo json_encode(['ok' => false, 'error' => $m]); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') dv_bad('POST required', 405);
$user = current_user(); if (!$user) dv_bad('Sign in again', 401);
$who = trim((string)($user['DisplayName'] ?? '')) !== '' ? trim((string)$user['DisplayName']) : trim((string)$user['Username']);

$p = function (string $k) { return trim((string)($_POST[$k] ?? '')); };
$id = $p('expect_id');
if ($id === '' || strlen($id) > 40 || !preg_match('/^[A-Za-z0-9_]+$/', $id)) dv_bad('That feed ID is not valid.');
$name = $p('feed_name'); if ($name === '') dv_bad('Enter a feed name.'); if (mb_strlen($name) > 100) dv_bad('The feed name is 100 characters at most.');
$cat = $p('category'); if (!in_array($cat, ['Import', 'Report', 'Telematics', 'Backup'], true)) dv_bad('Choose a category.');
$note = $p('note'); if (mb_strlen($note) > 300) dv_bad('The note is 300 characters at most.');
$act = !empty($_POST['active']) ? 1 : 0;

try {
    // Only the name, category, Active and Note are edited here. Everything else on the row (task, kind, match and the old schedule fields the procedure still requires)
    // is passed through exactly as it is now, so this page never changes it; the Data chat owns those.
    $cur = get_pdo()->prepare("SELECT * FROM dbo.FeedExpectation WHERE ExpectID = :e"); $cur->execute([':e' => $id]); $c = $cur->fetch(PDO::FETCH_ASSOC);
    if (!$c) dv_bad('That feed is not in the register. New feeds are added by the Data chat.', 404);
    $c = array_change_key_case($c, CASE_LOWER);
    $g = function (string $k) use ($c) { return array_key_exists($k, $c) && $c[$k] !== null && trim((string)$c[$k]) !== '' ? $c[$k] : null; };
    $dt = $g('duetime'); if ($dt !== null) { $dt = substr(trim((string)$dt), 0, 5); }
    $sd = $g('startdate'); if ($sd !== null) { $t = strtotime((string)$sd); $sd = $t ? date('Y-m-d', $t) : null; }
    $pdo = get_pdo_fuel();
    $st = $pdo->prepare("SET NOCOUNT ON; EXEC dbo.usp_FeedExpectationSave @ExpectID = :id, @FeedName = :nm, @Category = :cat, @TaskNumber = :tk, @Kind = :kd, @Match = :mt, @Frequency = :fq,
        @WeekDay = :wd, @IntervalDays = :iv, @DueDays = :dd, @DueTime = :dt, @MinCount = :mc, @AllowEmpty = :ae, @Active = :ac, @StartDate = :sd, @Note = :nt, @UpdatedBy = :ub, @Refresh = 1");
    $S = PDO::PARAM_STR; $I = PDO::PARAM_INT; $N = PDO::PARAM_NULL;
    $v = function ($x, $type) use ($N) { return $x === null ? [null, $N] : [$x, $type]; };
    $bind = [':id' => [$id, $S], ':nm' => [$name, $S], ':cat' => [$cat, $S], ':tk' => $v($g('tasknumber') === null ? null : (int)$g('tasknumber'), $I), ':kd' => $v($g('kind'), $S), ':mt' => $v($g('match') ?? $g('matchpattern') ?? $g('pattern'), $S),
             ':fq' => $v($g('frequency'), $S), ':wd' => $v($g('weekday') === null ? null : (int)$g('weekday'), $I), ':iv' => $v($g('intervaldays') === null ? null : (int)$g('intervaldays'), $I), ':dd' => [(int)($c['duedays'] ?? 0), $I],
             ':dt' => $v($dt, $S), ':mc' => [(int)($c['mincount'] ?? 1), $I], ':ae' => [(int)($c['allowempty'] ?? 0) ? 1 : 0, $I], ':ac' => [$act, $I], ':sd' => $v($sd, $S), ':nt' => $v($note === '' ? null : $note, $S), ':ub' => [$who, $S]];
    foreach ($bind as $k => $x) $st->bindValue($k, $x[0], $x[1]);
    $st->execute();
    $out = ['ExpectID' => $id, 'FeedName' => $name];
    echo json_encode(['ok' => true, 'row' => $out]);
} catch (Throwable $ex) {
    // the procedure's message is the problem to show: drop the driver prefix like [Microsoft][ODBC Driver 17 for SQL Server][SQL Server]
    $m = preg_replace('/^(SQLSTATE\[[^\]]*\]:?\s*)?(\[[^\]]*\])+\s*/', '', preg_replace('/^SQLSTATE\[[^\]]*\]:[^:]*:\s*\d*\s*/', '', safe_err($ex)));
    $m = trim(preg_replace('/\s*\(SQL: .*$/s', '', $m));
    if (stripos($m, 'permission') !== false && stripos($m, 'denied') !== false) $m .= ' (Run sql/239 so the page login can execute dbo.usp_FeedExpectationSave.)';
    error_log('it/deliveries/save.php: ' . $ex->getMessage());
    dv_bad($m !== '' ? $m : 'The save failed.', 422);
}
