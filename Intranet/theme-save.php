<?php
// JSON POST endpoint: save the signed-in user's colour theme (default, a, b or d) to dbo.UserTheme (sql/143), written with get_pdo_access() (access_editor).
define('API_ENDPOINT', true);
require __DIR__ . '/includes/functions.php';
require_login_json();
header('Content-Type: application/json');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); echo json_encode(['success' => false, 'error' => 'POST required']); exit; }
$t = (string)($_POST['theme'] ?? '');
if (!isset(THEME_NAMES[$t])) { http_response_code(400); echo json_encode(['success' => false, 'error' => 'Unknown theme']); exit; }
try {
    $u = current_user();
    $pdo = get_pdo_access();
    $pdo->prepare("UPDATE dbo.UserTheme SET Theme = :t, UpdatedAt = GETDATE() WHERE UserID = :u; IF @@ROWCOUNT = 0 INSERT INTO dbo.UserTheme (UserID, Theme, UpdatedAt) VALUES (:u2, :t2, GETDATE());")
        ->execute([':t' => $t, ':u' => (int)$u['UserID'], ':u2' => (int)$u['UserID'], ':t2' => $t]);
    ensure_session_started(); $_SESSION['theme'] = $t;
    echo json_encode(['success' => true]);
} catch (Throwable $e) {
    error_log('theme-save.php: ' . $e->getMessage());
    // Still apply it for this session so the picker works until the table is created
    ensure_session_started(); $_SESSION['theme'] = $t;
    echo json_encode(['success' => true, 'saved' => false]);
}
