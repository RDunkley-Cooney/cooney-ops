<?php
/**
 * Keeps database and server error text off the screen for ordinary users.
 *
 * safe_err($e) is what pages print where they used to print $e->getMessage().
 *  - The full error always goes to the Apache/PHP error log with a short reference (ref) so it can be found.
 *  - Administrators still see the full text (plus the ref), because they need it to fix things.
 *  - Everyone else sees a plain message with the ref. A database error leaks table, view and login names, so it is never shown to them.
 *  - An error that is not a database error (for example a message the code itself threw such as "Amount is required") is shown as it is.
 * PHP warnings and notices are logged, not printed on the page.
 */
@ini_set('display_errors', '0');
@ini_set('display_startup_errors', '0');
@ini_set('log_errors', '1');

function safe_err($e): string {
    $msg = ($e instanceof Throwable) ? $e->getMessage() : (string)$e;
    $isDb = ($e instanceof PDOException) || (bool)preg_match('/SQLSTATE|ODBC|\[SQL Server\]|Invalid object name|Invalid column name|permission was denied|Login failed|Could not find stored procedure|Cannot open database/i', $msg);
    if (!$isDb) return $msg;
    $ref = strtoupper(substr(md5($msg . microtime(true)), 0, 6));
    $where = ($e instanceof Throwable) ? basename($e->getFile()) . ':' . $e->getLine() : '';
    error_log('[ref ' . $ref . '] ' . $where . ' ' . preg_replace('/\s+/', ' ', $msg));
    $admin = false;
    try { if (function_exists('current_user')) { $u = current_user(); $admin = $u && (int)($u['IsAdmin'] ?? 0) === 1; } } catch (Throwable $x) { $admin = false; }
    return $admin ? $msg . ' [ref ' . $ref . ']' : 'Something went wrong reading or saving the data (ref ' . $ref . '). Please tell IT and quote that reference.';
}
