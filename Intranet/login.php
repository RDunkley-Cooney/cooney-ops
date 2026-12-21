<?php
// Login page -- has to be reachable while logged out, so SKIP_AUTH must be defined
// BEFORE requiring functions.php (which otherwise redirects every page back here).
define('SKIP_AUTH', true);

$pageTitle = 'Log in';
require __DIR__ . '/includes/functions.php';

// Where to send the user after a successful login. Only accept a same-site,
// site-relative path (starts with a single '/', not '//') to avoid being used as an
// open redirect.
$next = (string)($_POST['next'] ?? $_GET['next'] ?? '');
if ($next === '' || $next === '/' || $next[0] !== '/' || (strlen($next) > 1 && $next[1] === '/')) {   // a bare '/' is the server root, not the Intranet
    $next = rtrim(BASE_URL, '/') . '/';
}

$error = '';
require_once __DIR__ . '/includes/throttle.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error = 'Enter a username and password.';
    } elseif (($lockLeft = login_locked_seconds($username)) > 0) {
        $error = 'Too many failed logins. Please wait ' . max(1, (int)ceil($lockLeft / 60)) . ' minute(s) and try again.';
    } elseif (login_user($username, $password)) {
        header('Location: ' . $next);
        exit;
    } else {
        $error = 'Incorrect username or password.';
    }
}

// If already logged in, don't show the form again -- just go where they were headed.
if (current_user() !== null) {
    header('Location: ' . $next);
    exit;
}

require __DIR__ . '/includes/header.php';
?>

<style>
.login-wrap {
    max-width: 360px;
    margin: 60px auto 0;
}
.login-wrap h1 {
    margin: 0 0 6px;
}
.login-form {
    background: var(--panel);
    border: 1px solid var(--line);
    border-radius: 8px;
    padding: 24px;
    margin-top: 20px;
}
.login-field {
    margin-bottom: 16px;
}
.login-field label {
    display: block;
    font-size: 13px;
    color: var(--ink-soft);
    margin-bottom: 4px;
}
.login-field input {
    width: 100%;
    padding: 9px 10px;
    border: 1px solid var(--line);
    border-radius: 6px;
    font-size: 15px;
    font-family: var(--font-ui);
}
.login-field input:focus-visible {
    outline: 2px solid var(--accent);
    outline-offset: 1px;
}
.login-submit {
    width: 100%;
    padding: 10px;
    border: none;
    border-radius: 6px;
    background: var(--accent);
    color: #fff;
    font-size: 15px;
    font-weight: 600;
    cursor: pointer;
}
.login-submit:hover { background: #234a6c; }
.login-error {
    background: var(--fail-soft);
    color: var(--fail);
    border-radius: 6px;
    padding: 10px 12px;
    margin-bottom: 16px;
    font-size: 14px;
}
</style>

<section class="login-wrap">
    <h1>Intranet</h1>
    <p class="subtitle">Sign in to continue.</p>

    <form class="login-form" method="post" action="<?= BASE_URL ?>/login.php">
        <input type="hidden" name="next" value="<?= h($next) ?>">

        <?php if ($error !== ''): ?>
            <div class="login-error"><?= h($error) ?></div>
        <?php endif; ?>

        <div class="login-field">
            <label for="username">Username</label>
            <input type="text" id="username" name="username" autocomplete="username" autofocus required>
        </div>
        <div class="login-field">
            <label for="password">Password</label>
            <input type="password" id="password" name="password" autocomplete="current-password" required>
        </div>
        <button type="submit" class="login-submit">Log in</button>
    </form>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
