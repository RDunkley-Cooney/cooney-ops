<?php
// JSON POST endpoint for "Reorder cards" on a role page: saves the signed-in user's own order (dbo.UserRolePageOrder, sql/225).
define('API_ENDPOINT', true);
require __DIR__ . '/../includes/functions.php';
header('Content-Type: application/json');
$user = current_user();
if (!$user) { http_response_code(401); echo json_encode(['error' => 'Not logged in']); exit; }
$key = preg_replace('/^role-/', '', trim((string)($_POST['parent_page_key'] ?? '')));
$keys = array_map('strval', (array)($_POST['page_keys'] ?? []));
$role = null;
foreach (user_roles() as $r) { if ($r['RoleKey'] === $key) { $role = $r; break; } }
if (!$role || !$keys) { http_response_code(400); echo json_encode(['error' => 'Nothing to save']); exit; }
try {
    $st = get_pdo()->prepare('SELECT p.PageID, p.PageKey FROM dbo.AppRolePage rp JOIN dbo.AppPages p ON p.PageID = rp.PageID WHERE rp.RoleID = :r');
    $st->execute([':r' => (int)$role['RoleID']]);
    $by = [];
    foreach ($st->fetchAll() as $row) $by[$row['PageKey']] = (int)$row['PageID'];
    $acc = get_pdo_access();
    $del = $acc->prepare('DELETE FROM dbo.UserRolePageOrder WHERE UserID = :u AND RoleID = :r AND PageID = :p');
    $ins = $acc->prepare('INSERT INTO dbo.UserRolePageOrder (UserID, RoleID, PageID, SortOrder) VALUES (:u,:r,:p,:s)');
    $o = 10;
    foreach ($keys as $k) {
        if (!isset($by[$k])) continue;
        $a = [':u' => (int)$user['UserID'], ':r' => (int)$role['RoleID'], ':p' => $by[$k]];
        $del->execute($a);
        $ins->execute($a + [':s' => $o]);
        $o += 10;
    }
    echo json_encode(['ok' => true]);
} catch (Throwable $e) { http_response_code(500); echo json_encode(['error' => safe_err($e)]); }
