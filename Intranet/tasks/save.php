<?php
// JSON POST endpoint for tasks/index.php: add a report to the current user's checklist, remove it, or tick / untick it by hand.
// Only ever touches the logged-in user's own dbo.UserReportTask rows (sql/129). Writes through get_pdo_access() (access_editor).
define('API_ENDPOINT', true);
require __DIR__ . '/../includes/functions.php';
header('Content-Type: application/json');

function out(bool $ok, string $err = '', int $code = 200) { if ($code !== 200) http_response_code($code); echo json_encode($ok ? ['success' => true] : ['success' => false, 'error' => $err]); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(false, 'POST required', 405);
$user = current_user(); if (!$user) out(false, 'Not logged in', 401);
$uid = (int)$user['UserID'];
$action = (string)($_POST['action'] ?? ''); $key = trim((string)($_POST['page'] ?? '')); $freq = trim((string)($_POST['freq'] ?? ''));
if (!in_array($action, ['add', 'remove', 'toggle', 'setday'], true)) out(false, 'Unknown action', 400);
if ($key === '' || strlen($key) > 100) out(false, 'Choose a report', 400);
if (!in_array($freq, TASK_FREQS, true)) out(false, 'Choose Daily, Weekly or Monthly', 400);
$due = null;   // Weekly: 1 (Monday) to 7 (Sunday); Monthly: day of the month 1-31
if ($freq !== 'Daily' && ($_POST['due'] ?? '') !== '') {
    $due = (int)$_POST['due']; $max = $freq === 'Weekly' ? 7 : 31;
    if ($due < 1 || $due > $max) out(false, 'Choose a valid day', 400);
}
try {
    $pdo = get_pdo_access();
    if ($action === 'add') {
        $ck = get_pdo()->prepare('SELECT 1 AS ok FROM dbo.AppPages WHERE PageKey = :k AND IsActive = 1 AND RelativePath IS NOT NULL');
        $ck->execute([':k' => $key]); if (!$ck->fetch()) out(false, 'That report was not found', 404);
        if (!user_can_access_page($key)) out(false, 'You do not have access to that report', 403);
        $st = $pdo->prepare('IF NOT EXISTS (SELECT 1 FROM dbo.UserReportTask WHERE UserID = :u AND PageKey = :k AND Frequency = :f)
                             INSERT INTO dbo.UserReportTask (UserID, PageKey, Frequency, DueDay, SortOrder) VALUES (:u2, :k2, :f2, :d2, ISNULL((SELECT MAX(SortOrder) FROM dbo.UserReportTask WHERE UserID = :u3), 0) + 10)');
        $st->execute([':u' => $uid, ':k' => $key, ':f' => $freq, ':u2' => $uid, ':k2' => $key, ':f2' => $freq, ':d2' => $due, ':u3' => $uid]);
    } elseif ($action === 'setday') {
        $st = $pdo->prepare('UPDATE dbo.UserReportTask SET DueDay = :d WHERE UserID = :u AND PageKey = :k AND Frequency = :f');
        $st->execute([':d' => $due, ':u' => $uid, ':k' => $key, ':f' => $freq]);
    } elseif ($action === 'remove') {
        $st = $pdo->prepare('DELETE FROM dbo.UserReportTask WHERE UserID = :u AND PageKey = :k AND Frequency = :f');
        $st->execute([':u' => $uid, ':k' => $key, ':f' => $freq]);
    } else {   // tick by hand (viewed now) or untick (never viewed)
        $on = (string)($_POST['on'] ?? '') === '1';
        $st = $pdo->prepare('UPDATE dbo.UserReportTask SET LastViewedOn = ' . ($on ? 'GETDATE()' : 'NULL') . ' WHERE UserID = :u AND PageKey = :k AND Frequency = :f');
        $st->execute([':u' => $uid, ':k' => $key, ':f' => $freq]);
    }
    ensure_session_started(); unset($_SESSION['task_keys']);
    out(true);
} catch (Throwable $e) {
    error_log('tasks/save.php: ' . $e->getMessage());
    out(false, 'Could not save (have sql/129 and sql/130 been run?)', 500);
}
