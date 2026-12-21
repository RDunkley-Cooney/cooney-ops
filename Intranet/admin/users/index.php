<?php
// Admin tool: manage AppUsers -- create accounts, reset passwords, activate/deactivate,
// toggle the admin flag. Plain full-page POST/redirect (no fetch/JSON) to keep this
// simple, since it's a low-traffic internal tool.
$pageTitle = 'Manage Users';
require __DIR__ . '/../../includes/functions.php'; // runs require_login() via the hook
require_admin();

$pdo = get_pdo();
$notice = '';
$error = '';

function redirect_with(string $key, string $value): void {
    header('Location: ' . rtrim(BASE_URL, '/') . '/admin/users/?' . $key . '=' . urlencode($value));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $me = current_user();

    try {
        if ($action === 'create') {
            $username = trim((string)($_POST['username'] ?? ''));
            $password = (string)($_POST['password'] ?? '');
            $displayName = trim((string)($_POST['display_name'] ?? ''));
            $isAdmin = !empty($_POST['is_admin']) ? 1 : 0;

            if (!preg_match('/^[A-Za-z0-9._-]{2,50}$/', $username)) {
                $error = 'Username must be 2-50 characters: letters, numbers, dot, dash, underscore only.';
            } elseif (strlen($password) < 8) {
                $error = 'Password must be at least 8 characters.';
            } else {
                $stmt = $pdo->prepare('SELECT UserID FROM dbo.AppUsers WHERE Username = :u');
                $stmt->execute([':u' => $username]);
                if ($stmt->fetch()) {
                    $error = 'That username already exists.';
                } else {
                    $hash = password_hash($password, PASSWORD_BCRYPT);
                    $stmt = get_pdo_access()->prepare(
                        'INSERT INTO dbo.AppUsers (Username, PasswordHash, DisplayName, IsAdmin, IsActive)
                         VALUES (:u, :h, :d, :a, 1)'
                    );
                    $stmt->execute([
                        ':u' => $username,
                        ':h' => $hash,
                        ':d' => $displayName !== '' ? $displayName : null,
                        ':a' => $isAdmin,
                    ]);
                    redirect_with('notice', "Created user \"$username\".");
                }
            }
        } elseif ($action === 'reset_password') {
            $userId = (int)($_POST['user_id'] ?? 0);
            $password = (string)($_POST['password'] ?? '');
            if (strlen($password) < 8) {
                $error = 'Password must be at least 8 characters.';
            } else {
                $hash = password_hash($password, PASSWORD_BCRYPT);
                $stmt = get_pdo_access()->prepare('UPDATE dbo.AppUsers SET PasswordHash = :h WHERE UserID = :id');
                $stmt->execute([':h' => $hash, ':id' => $userId]);
                redirect_with('notice', 'Password updated.');
            }
        } elseif ($action === 'save_roles') {
            $userId = (int)($_POST['user_id'] ?? 0);
            $roleIds = array_map('intval', (array)($_POST['role_ids'] ?? []));
            $acc = get_pdo_access();
            $acc->beginTransaction();
            $acc->prepare('DELETE FROM dbo.UserRole WHERE UserID = :u')->execute([':u' => $userId]);
            $ins = $acc->prepare('INSERT INTO dbo.UserRole (UserID, RoleID) VALUES (:u, :r)');
            foreach ($roleIds as $rid) $ins->execute([':u' => $userId, ':r' => $rid]);
            $acc->commit();
            redirect_with('notice', 'Roles saved.');
        } elseif ($action === 'toggle_active') {
            $userId = (int)($_POST['user_id'] ?? 0);
            if ($me && $userId === (int)$me['UserID']) {
                $error = "You can't deactivate your own account.";
            } else {
                $stmt = get_pdo_access()->prepare(
                    'UPDATE dbo.AppUsers SET IsActive = CASE WHEN IsActive = 1 THEN 0 ELSE 1 END WHERE UserID = :id'
                );
                $stmt->execute([':id' => $userId]);
                redirect_with('notice', 'Updated.');
            }
        } elseif ($action === 'unlock_login') {
            require_once __DIR__ . '/../../includes/throttle.php';
            login_unlock_id((string)($_POST['lock_id'] ?? ''));
            redirect_with('notice', 'Unlocked.');
        } elseif ($action === 'toggle_admin') {
            $userId = (int)($_POST['user_id'] ?? 0);
            if ($me && $userId === (int)$me['UserID']) {
                $error = "You can't remove your own admin access.";
            } else {
                $stmt = get_pdo_access()->prepare(
                    'UPDATE dbo.AppUsers SET IsAdmin = CASE WHEN IsAdmin = 1 THEN 0 ELSE 1 END WHERE UserID = :id'
                );
                $stmt->execute([':id' => $userId]);
                redirect_with('notice', 'Updated.');
            }
        }
    } catch (Throwable $e) {
        $error = 'Save failed: ' . safe_err($e);
    }
}

if (isset($_GET['notice'])) {
    $notice = (string)$_GET['notice'];
}

$users = [];
try {
    $users = $pdo->query(
        'SELECT UserID, Username, DisplayName, IsAdmin, IsActive, CreatedDate, LastLoginDate
         FROM dbo.AppUsers ORDER BY Username ASC'
    )->fetchAll();
} catch (Throwable $e) {
    $error = $error !== '' ? $error : ('Could not load users: ' . safe_err($e));
}

require_once __DIR__ . '/../../includes/throttle.php';
$locks = login_locked_list();

$roleList = []; $userRoles = [];
try {
    $roleList = $pdo->query('SELECT RoleID, DisplayName FROM dbo.AppRole WHERE IsActive = 1 ORDER BY SortOrder, DisplayName')->fetchAll();
    foreach ($pdo->query('SELECT UserID, RoleID FROM dbo.UserRole')->fetchAll() as $ur) $userRoles[(int)$ur['UserID']][(int)$ur['RoleID']] = true;
} catch (Throwable $e) { /* roles not installed yet (sql/223) */ }

$breadcrumb = '<a href="' . h(BASE_URL) . '/">Home</a> &rsaquo; Manage Users';
require __DIR__ . '/../../includes/header.php';
?>
<style>
.admin-wrap { max-width: 1100px; }
.rolecell { display: flex; flex-wrap: wrap; gap: 2px 12px; align-items: center; max-width: 340px; font-size: 13px; }
.rolecell label { white-space: nowrap; }
.admin-table { width: 100%; border-collapse: collapse; margin-top: 20px; }
.admin-table th, .admin-table td { text-align: left; padding: 8px 10px; border-bottom: 1px solid var(--line); font-size: 14px; vertical-align: middle; }
.admin-table th { color: var(--ink-soft); font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: 0.03em; }
.admin-form { background: var(--panel); border: 1px solid var(--line); border-radius: 8px; padding: 18px 20px; margin-top: 24px; max-width: 480px; }
.admin-form h2 { margin-top: 0; font-size: 16px; }
.admin-form label { display: block; font-size: 13px; color: var(--ink-soft); margin: 10px 0 4px; }
.admin-form input[type=text], .admin-form input[type=password] { width: 100%; padding: 7px 9px; border: 1px solid var(--line); border-radius: 6px; font-size: 14px; font-family: var(--font-ui); }
.admin-form .checkline { display: flex; align-items: center; gap: 8px; margin-top: 12px; }
.admin-form .checkline label { margin: 0; }
.admin-btn { margin-top: 14px; padding: 8px 16px; border: none; border-radius: 6px; background: var(--accent); color: #fff; font-size: 14px; font-weight: 600; cursor: pointer; }
.admin-btn:hover { background: #234a6c; }
.admin-btn.small { padding: 4px 10px; font-size: 12px; margin-top: 0; }
.admin-btn.ghost { background: transparent; color: var(--accent); border: 1px solid var(--line); }
.admin-notice { background: var(--success-soft); color: var(--success); border-radius: 6px; padding: 10px 12px; margin: 16px 0; font-size: 14px; }
.admin-error { background: var(--fail-soft); color: var(--fail); border-radius: 6px; padding: 10px 12px; margin: 16px 0; font-size: 14px; }
.inline-form { display: inline-flex; gap: 6px; align-items: center; }
.reset-form { display: inline-flex; gap: 4px; align-items: center; }
.reset-form input[type=password] { width: 130px; padding: 4px 6px; font-size: 12px; border: 1px solid var(--line); border-radius: 4px; }
</style>

<section class="admin-wrap">
    <h1>Manage Users</h1>
    <p class="subtitle">Create accounts, reset passwords, and control admin access and login for this site. To control which pages a user can see, go to <a href="<?= h(BASE_URL) ?>/admin/permissions/">Manage Permissions</a>; for the role cards on Home, see <a href="<?= h(BASE_URL) ?>/admin/roles/">Manage Roles</a>.</p>

    <?php if ($notice !== ''): ?><div class="admin-notice"><?= h($notice) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="admin-error"><?= h($error) ?></div><?php endif; ?>

    <?php if ($locks): ?>
    <div class="admin-error" style="margin-bottom:14px;">
        <b>Locked out after too many failed logins</b> (clears by itself after 15 minutes)
        <?php foreach ($locks as $lk): ?>
        <form method="post" action="" style="margin:6px 0 0;display:flex;gap:10px;align-items:center;">
            <input type="hidden" name="action" value="unlock_login">
            <input type="hidden" name="lock_id" value="<?= h($lk['id']) ?>">
            <span><?= ($lk['u'] === '' && $lk['ip'] === '') ? '(older lockout, details not recorded)' : ($lk['kind'] === 'ip' ? 'Computer ' . h($lk['ip']) . ' (any username)' : h($lk['u']) . ' from ' . h($lk['ip'])) ?> &middot; <?= (int)$lk['min'] ?> min left</span>
            <button type="submit" class="admin-btn small ghost">Unlock</button>
        </form>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <table class="admin-table">
        <thead>
            <tr>
                <th>Username</th>
                <th>Display name</th>
                <th>Admin</th>
                <th>Roles</th>
                <th>Status</th>
                <th>Last login</th>
                <th>Reset password</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($users as $u): ?>
            <tr>
                <td><?= h($u['Username']) ?></td>
                <td><?= h($u['DisplayName'] ?: '—') ?></td>
                <td><?= ((int)$u['IsAdmin']) ? 'Yes' : 'No' ?></td>
                <td>
                    <?php if ($roleList): ?>
                    <form class="rolecell" method="post" action="">
                        <input type="hidden" name="action" value="save_roles">
                        <input type="hidden" name="user_id" value="<?= (int)$u['UserID'] ?>">
                        <?php foreach ($roleList as $r): ?>
                        <label><input type="checkbox" name="role_ids[]" value="<?= (int)$r['RoleID'] ?>" <?= !empty($userRoles[(int)$u['UserID']][(int)$r['RoleID']]) ? 'checked' : '' ?>> <?= h($r['DisplayName']) ?></label>
                        <?php endforeach; ?>
                        <button type="submit" class="admin-btn small ghost">Save</button>
                    </form>
                    <?php else: ?>&mdash;<?php endif; ?>
                </td>
                <td><?= ((int)$u['IsActive']) ? 'Active' : 'Deactivated' ?></td>
                <td><?= h(format_dt($u['LastLoginDate'])) ?></td>
                <td>
                    <form class="reset-form" method="post" action="">
                        <input type="hidden" name="action" value="reset_password">
                        <input type="hidden" name="user_id" value="<?= (int)$u['UserID'] ?>">
                        <input type="password" name="password" placeholder="New password" minlength="8" required>
                        <button type="submit" class="admin-btn small ghost">Set</button>
                    </form>
                </td>
                <td>
                    <form class="inline-form" method="post" action="" onsubmit="return confirm('Are you sure?');">
                        <input type="hidden" name="user_id" value="<?= (int)$u['UserID'] ?>">
                        <button type="submit" name="action" value="toggle_admin" class="admin-btn small ghost"><?= ((int)$u['IsAdmin']) ? 'Remove admin' : 'Make admin' ?></button>
                        <button type="submit" name="action" value="toggle_active" class="admin-btn small ghost"><?= ((int)$u['IsActive']) ? 'Deactivate' : 'Reactivate' ?></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$users): ?>
            <tr><td colspan="8" class="empty">No users yet.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>

    <form class="admin-form" method="post" action="">
        <h2>Add a new user</h2>
        <input type="hidden" name="action" value="create">
        <label for="new_username">Username</label>
        <input type="text" id="new_username" name="username" required>
        <label for="new_password">Password</label>
        <input type="password" id="new_password" name="password" minlength="8" required>
        <label for="new_display_name">Display name (optional)</label>
        <input type="text" id="new_display_name" name="display_name">
        <div class="checkline">
            <input type="checkbox" id="new_is_admin" name="is_admin" value="1">
            <label for="new_is_admin">Grant admin access</label>
        </div>
        <button type="submit" class="admin-btn">Create user</button>
    </form>
</section>

<?php require __DIR__ . '/../../includes/footer.php'; ?>
