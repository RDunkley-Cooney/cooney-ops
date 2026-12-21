<?php
// Settings live outside the web folder when /etc/intranet/config.php exists, else in config/config.php.
require_once is_file('/etc/intranet/config.php') ? '/etc/intranet/config.php' : __DIR__ . '/../config/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/errors.php';

// ---- Centralized login enforcement ----
//
// Virtually every page in this app already does `require_once .../functions.php`, so
// this is the one place that guarantees nobody reaches a page without logging in first,
// without having to remember to edit every individual file.
//
// A page opts out with one of two defines, set BEFORE its require of this file:
//   define('SKIP_AUTH', true);     -- login.php itself: it has to be reachable while
//                                       logged out, or nobody could ever log in.
//   define('API_ENDPOINT', true);  -- AJAX/JSON endpoints (save.php, api/data.php, ...).
//                                       These get a JSON 401 instead of an HTML redirect,
//                                       since the calling JS expects to parse JSON either way.
if (!defined('SKIP_AUTH')) {
    if (defined('API_ENDPOINT') && API_ENDPOINT) {
        require_login_json();
    } else {
        require_login();
    }
}

// Token check on every post, and the token script added to every HTML page (see includes/csrf.php).
require_once __DIR__ . '/csrf.php';
csrf_boot();

function get_pdo(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(DB_DSN, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
    return $pdo;
}

// A second, separate connection using the gate_editor login (see
// sql/07_Create-GateEditor-Login.sql) -- same server/database as get_pdo(), but the only
// credential in this app that can write anything. Used exclusively by
// gate/company-xref-save.php; every other page keeps using get_pdo() (report_ro).
function get_pdo_gate(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(DB_DSN, GATE_DB_USER, GATE_DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
    return $pdo;
}

// A third, separate connection using the fuel_editor login (see
// sql/23_Create-FuelEditor-Login.sql) -- same server/database as get_pdo(), but scoped
// to write only dbo.FuelPrice. Used exclusively by fuel/pricing/save.php; every other
// page keeps using get_pdo() (report_ro).
function get_pdo_fuel(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(DB_DSN, FUEL_DB_USER, FUEL_DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
    return $pdo;
}

// A fourth, separate connection using the access_editor login (see
// sql/26_Create-AccessEditor-Login.sql) -- scoped to write only the four access-control
// tables (AppUsers, AppPages, UserPagePermission, UserPageOrder). Used by login.php
// (stamping LastLoginDate), the admin tool, and card-reorder saves; every read (the
// login check itself, permission lookups, sort order) goes through get_pdo() (report_ro).
function get_pdo_access(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(DB_DSN, ACCESS_DB_USER, ACCESS_DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
    return $pdo;
}

function h($value): string {
    if ($value === null) return '';
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function format_dt($value): string {
    if ($value === null || $value === '') return '—';
    $ts = is_numeric($value) ? (int)$value : strtotime((string)$value);
    return $ts ? date('Y-m-d H:i', $ts) : h($value);
}

function format_bytes($bytes): string {
    if ($bytes === null || $bytes === '' || !is_numeric($bytes)) return '—';
    $bytes = (float)$bytes;
    if ($bytes <= 0) return '0 B';
    // Plain repeated division instead of log()/** -- avoids any base-arg or
    // exponent-operator quirks across PHP versions.
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $value = $bytes;
    $i = 0;
    while ($value >= 1024 && $i < count($units) - 1) {
        $value = $value / 1024;
        $i++;
    }
    return ($i === 0 ? (string)(int)$value : number_format($value, 1)) . ' ' . $units[$i];
}

function status_pill(?string $status): string {
    if ($status === null || $status === '') {
        return '<span class="pill pill-unknown"><span class="pill-dot" aria-hidden="true"></span>—</span>';
    }
    $map = [
        'Success' => ['label' => 'Success', 'class' => 'pill-success'],
        'Failed'  => ['label' => 'Failed',  'class' => 'pill-failed'],
        'NoData'  => ['label' => 'No data', 'class' => 'pill-nodata'],
    ];
    $info = $map[$status] ?? ['label' => $status, 'class' => 'pill-unknown'];
    return '<span class="pill ' . $info['class'] . '"><span class="pill-dot" aria-hidden="true"></span>' . h($info['label']) . '</span>';
}

require_once __DIR__ . '/fuel-net.php';
