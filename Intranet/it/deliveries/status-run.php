<?php
// JSON POST endpoint behind the "Run now" button in the Data Check menu (Overview, Feed status, Import runs, Files received ...).
// Runs dbo.usp_FeedStatusRunNow through get_pdo_fuel() (fuel_editor has EXECUTE), the same way it/data-health/run.php runs usp_DataHealthRunNow.
// The procedure recalculates the feed status the hourly job (:15) writes. It returns result sets; the last one with a row is the summary:
// Status (Done / Busy / Failed), StartedAt, Seconds, FeedsChecked, Message. Busy means a run is already going: the message is shown and nothing is retried.
// Needs the Data side's usp_FeedStatusRunNow (see the handoff for it). Until it exists the page says so.
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('it-deliveries');
header('Content-Type: application/json');
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // a long run must not hold the session lock

function respond(array $d) { echo json_encode($d); exit; }
function bad(string $m, int $c = 400) { http_response_code($c); respond(['success' => false, 'error' => $m]); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
@set_time_limit(330); @ini_set('max_execution_time', '330');

try {
    $pdo = get_pdo_fuel();
    try { $pdo->setAttribute(PDO::ATTR_TIMEOUT, 300); } catch (Throwable $e) { /* the driver keeps its own timeout */ }
    $st = $pdo->query('EXEC dbo.usp_FeedStatusRunNow');
    $last = null;
    do {   // step through every result set and keep the last one that has a row: that is the summary
        try { $rows = $st->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $rows = []; }
        if ($rows) $last = $rows[0];
        try { $more = $st->nextRowset(); } catch (Throwable $e) { $more = false; }
    } while ($more);
    if (!$last || !isset($last['Status'])) respond(['success' => true, 'status' => 'Done', 'message' => 'The run finished.', 'seconds' => null, 'feeds' => null]);
    respond(['success' => true, 'status' => (string)$last['Status'], 'message' => (string)($last['Message'] ?? ''), 'seconds' => isset($last['Seconds']) ? (int)$last['Seconds'] : null,
        'feeds' => isset($last['FeedsChecked']) ? (int)$last['FeedsChecked'] : null]);
} catch (Throwable $e) {
    error_log('it/deliveries/status-run.php: ' . $e->getMessage());
    $m = (string)$e->getMessage();
    bad(stripos($m, 'usp_FeedStatusRunNow') !== false && (stripos($m, 'Could not find') !== false || stripos($m, 'permission') !== false)
        ? 'The Run now procedure is not on the database yet (dbo.usp_FeedStatusRunNow), or fuel_editor cannot run it. The Data side needs to add it. Until then the status refreshes at :15 each hour.'
        : safe_err($e), 500);
}
