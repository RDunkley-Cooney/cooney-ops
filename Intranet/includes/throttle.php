<?php
// Login throttling. 5 failed logins for one username from one address, or 20 from one address
// for any usernames, lock that combination out for 15 minutes from the last failure.
// Kept in small files in the server's temp folder: no SQL needed. A server restart that clears
// the temp folder simply unlocks everyone.
const LOGIN_MAX_PAIR = 5;
const LOGIN_MAX_IP   = 20;
const LOGIN_LOCK_SEC = 900;

function login_throttle_file(string $key): string {
    $dir = rtrim(sys_get_temp_dir(), '/\\') . '/intranet-login-throttle';
    if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
    return $dir . '/' . hash('sha256', $key) . '.json';
}
function login_throttle_read(string $key): array {
    $f = login_throttle_file($key);
    $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    if (!is_array($d) || (time() - (int)($d['last'] ?? 0)) > LOGIN_LOCK_SEC) return ['n' => 0, 'last' => 0];
    return ['n' => (int)$d['n'], 'last' => (int)$d['last']];
}
function login_throttle_keys(string $username): array {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    return ['pair' => 'u|' . strtolower(trim($username)) . '|' . $ip, 'ip' => 'ip|' . $ip];
}
// Seconds left on a lockout, 0 when not locked.
function login_locked_seconds(string $username): int {
    $k = login_throttle_keys($username);
    $left = 0;
    foreach ([[$k['pair'], LOGIN_MAX_PAIR], [$k['ip'], LOGIN_MAX_IP]] as [$key, $max]) {
        $d = login_throttle_read($key);
        if ($d['n'] >= $max) $left = max($left, LOGIN_LOCK_SEC - (time() - $d['last']));
    }
    return max(0, $left);
}
function login_throttle_fail(string $username): void {
    $k = login_throttle_keys($username);
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    foreach ([['pair', $k['pair']], ['ip', $k['ip']]] as [$kind, $key]) {
        $d = login_throttle_read($key);
        @file_put_contents(login_throttle_file($key), json_encode([
            'n' => $d['n'] + 1, 'last' => time(), 'kind' => $kind, 'u' => substr(trim($username), 0, 60), 'ip' => $ip,
        ]), LOCK_EX);
    }
    error_log('Login failed for "' . substr(trim($username), 0, 60) . '" from ' . ($_SERVER['REMOTE_ADDR'] ?? ''));
}
function login_throttle_clear(string $username): void {
    $k = login_throttle_keys($username);
    @unlink(login_throttle_file($k['pair']));
}

// Current lockouts, for the Manage Users page: [id, kind, username, ip, minutes left].
function login_locked_list(): array {
    $out = [];
    $dir = rtrim(sys_get_temp_dir(), '/\\') . '/intranet-login-throttle';
    foreach (@glob($dir . '/*.json') ?: [] as $f) {
        $d = json_decode((string)@file_get_contents($f), true);
        if (!is_array($d)) continue;
        $max = (($d['kind'] ?? '') === 'ip') ? LOGIN_MAX_IP : LOGIN_MAX_PAIR;
        $left = LOGIN_LOCK_SEC - (time() - (int)($d['last'] ?? 0));
        if ((int)($d['n'] ?? 0) >= $max && $left > 0) {
            $out[] = ['id' => basename($f, '.json'), 'kind' => $d['kind'] ?? 'pair', 'u' => (string)($d['u'] ?? ''), 'ip' => (string)($d['ip'] ?? ''), 'min' => (int)ceil($left / 60)];
        }
    }
    return $out;
}
function login_unlock_id(string $id): bool {
    if (!preg_match('/^[0-9a-f]{64}$/', $id)) return false;
    $f = rtrim(sys_get_temp_dir(), '/\\') . '/intranet-login-throttle/' . $id . '.json';
    return is_file($f) && @unlink($f);
}
