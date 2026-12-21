<?php
// Receives Content-Security-Policy violation reports from browsers and writes one line each to the
// Apache error log (look for "CSP:"). Deliberately standalone: no login, no database, nothing echoed.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $raw = (string)file_get_contents('php://input', false, null, 0, 4000);
    $j = json_decode($raw, true);
    $r = is_array($j) ? ($j['csp-report'] ?? $j) : [];
    $page = substr((string)($r['document-uri'] ?? ''), 0, 200);
    $dir  = substr((string)($r['violated-directive'] ?? $r['effective-directive'] ?? ''), 0, 80);
    $blk  = substr((string)($r['blocked-uri'] ?? ''), 0, 200);
    error_log('CSP: ' . preg_replace('/[\r\n]+/', ' ', $dir . ' blocked=' . $blk . ' page=' . $page));
}
http_response_code(204);
