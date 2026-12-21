<?php
// Lets any logged-in user change their own password (the seeded admin account needs
// this immediately -- see sql/28_Seed-Admin-User.sql).
$pageTitle = 'My Account';
require __DIR__ . '/includes/functions.php'; // require_login() runs via the hook

$user = current_user();
$notice = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $current = (string)($_POST['current_password'] ?? '');
    $new = (string)($_POST['new_password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');

    try {
        $stmt = get_pdo()->prepare('SELECT PasswordHash FROM dbo.AppUsers WHERE UserID = :id');
        $stmt->execute([':id' => (int)$user['UserID']]);
        $row = $stmt->fetch();
    } catch (Throwable $e) {
        $row = null;
        $error = 'Could not verify your current password right now.';
    }

    if ($error === '') {
        if (!$row || !password_verify($current, $row['PasswordHash'])) {
            $error = 'Current password is incorrect.';
        } elseif (strlen($new) < 8) {
            $error = 'New password must be at least 8 characters.';
        } elseif ($new !== $confirm) {
            $error = 'New password and confirmation do not match.';
        } else {
            try {
                $hash = password_hash($new, PASSWORD_BCRYPT);
                $stmt = get_pdo_access()->prepare('UPDATE dbo.AppUsers SET PasswordHash = :h WHERE UserID = :id');
                $stmt->execute([':h' => $hash, ':id' => (int)$user['UserID']]);
                $notice = 'Password updated.';
            } catch (Throwable $e) {
                $error = 'Could not save the new password: ' . safe_err($e);
            }
        }
    }
}

require __DIR__ . '/includes/header.php';
?>
<style>
.account-wrap { max-width: 420px; }
.account-form { background: var(--panel); border: 1px solid var(--line); border-radius: 8px; padding: 20px; margin-top: 20px; }
.account-form label { display: block; font-size: 13px; color: var(--ink-soft); margin: 12px 0 4px; }
.account-form label:first-child { margin-top: 0; }
.account-form input[type=password] { width: 100%; padding: 8px 10px; border: 1px solid var(--line); border-radius: 6px; font-size: 14px; font-family: var(--font-ui); }
.account-btn { margin-top: 16px; padding: 9px 18px; border: none; border-radius: 6px; background: var(--accent); color: #fff; font-size: 14px; font-weight: 600; cursor: pointer; }
.account-btn:hover { background: #234a6c; }
.account-notice { background: var(--success-soft); color: var(--success); border-radius: 6px; padding: 10px 12px; margin-bottom: 16px; font-size: 14px; }
.account-error { background: var(--fail-soft); color: var(--fail); border-radius: 6px; padding: 10px 12px; margin-bottom: 16px; font-size: 14px; }
</style>

<section class="account-wrap">
    <h1>My Account</h1>
    <p class="subtitle">Signed in as <?= h($user['Username']) ?><?= !empty($user['IsAdmin']) ? ' (admin)' : '' ?>.</p>

    <?php if ($notice !== ''): ?><div class="account-notice"><?= h($notice) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="account-error"><?= h($error) ?></div><?php endif; ?>

    <form class="account-form" method="post" action="">
        <label for="current_password">Current password</label>
        <input type="password" id="current_password" name="current_password" autocomplete="current-password" required>
        <label for="new_password">New password</label>
        <input type="password" id="new_password" name="new_password" autocomplete="new-password" minlength="8" required>
        <label for="confirm_password">Confirm new password</label>
        <input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password" minlength="8" required>
        <button type="submit" class="account-btn">Change password</button>
    </form>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
