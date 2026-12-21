<?php
// Has to be reachable regardless of login state (logging out IS the action), so this
// also opts out of the functions.php auth hook.
define('SKIP_AUTH', true);
require __DIR__ . '/includes/functions.php';

logout_user();

header('Location: ' . rtrim(BASE_URL, '/') . '/login.php');
exit;
