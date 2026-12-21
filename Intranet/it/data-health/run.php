<?php
// JSON POST endpoint behind the "Run checks now" button and each check's "Re-check" link on it/data-health/index.php.
// Runs dbo.usp_DataHealthRunNow (all checks, or one check with @CheckID) through get_pdo_fuel() (fuel_editor has EXECUTE), like note.php.
// The procedure returns several result sets; the last one is the summary row: Status (Done / Busy / Failed), StartedAt, Seconds, ChecksRun, OpenProblems, Message.
// Needs checks/data-health/sql/05_DataHealth_RunNow.sql run on the Data side. Busy means a run is already going: the message is shown and nothing is retried.
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('it-data-health');
header('Content-Type: application/json');
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // a long run must not hold the session lock, or every other page waits

function respond(array $d) { echo json_encode($d); exit; }
function bad(string $m, int $c = 400) { http_response_code($c); respond(['success' => false, 'error' => $m]); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$chk = trim((string)($_POST['checkid'] ?? ''));
if ($chk !== '' && !preg_match('/^[A-Za-z0-9_]{1,40}$/', $chk)) bad('invalid check');
@set_time_limit(330); @ini_set('max_execution_time', '330');

try {
    $pdo = get_pdo_fuel();
    try { $pdo->setAttribute(PDO::ATTR_TIMEOUT, 300); } catch (Throwable $e) { /* the driver keeps its own timeout */ }
    $st = $pdo->query('EXEC dbo.usp_DataHealthRunNow' . ($chk !== '' ? ' @CheckID = ' . $pdo->quote($chk) : ''));
    $last = null;
    do {   // step through every result set and keep the last one that has a row: that is the summary
        try { $rows = $st->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $rows = []; }
        if ($rows) $last = $rows[0];
        try { $more = $st->nextRowset(); } catch (Throwable $e) { $more = false; }
    } while ($more);
    if (!$last || !isset($last['Status'])) respond(['success' => true, 'status' => 'Done', 'message' => 'The run finished.', 'seconds' => null, 'checks' => null, 'open' => null]);
    respond(['success' => true, 'status' => (string)$last['Status'], 'message' => (string)($last['Message'] ?? ''), 'seconds' => isset($last['Seconds']) ? (int)$last['Seconds'] : null,
        'checks' => isset($last['ChecksRun']) ? (int)$last['ChecksRun'] : null, 'open' => isset($last['OpenProblems']) ? (int)$last['OpenProblems'] : null]);
} catch (Throwable $e) {
    error_log('it/data-health/run.php: ' . $e->getMessage());
    bad(safe_err($e) . ' (has checks/data-health/sql/05_DataHealth_RunNow.sql been run?)', 500);
}
