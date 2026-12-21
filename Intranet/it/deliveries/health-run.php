<?php
// JSON endpoint behind the "Run now" button on it/deliveries/health.php.
// This page runs no commands: the button only leaves a request file in /var/lib/intranet-health/request/ (group www-data, mode 770).
// A root systemd path unit (tools/health-run/) notices the file, runs /usr/local/sbin/intranet-health.php and removes the file, which rewrites status.json.
//   POST            leave the request (one per 2 minutes)
//   GET ?status=1   when status.json was last written, and whether a request is waiting, so the page can reload when the new results are in
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('it-deliveries');
header('Content-Type: application/json');
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

const HEALTH_DIR = '/var/lib/intranet-health';
const HEALTH_FILE = HEALTH_DIR . '/status.json';
const REQ_FILE = HEALTH_DIR . '/request/run';
function respond(array $d, int $c = 200) { http_response_code($c); echo json_encode($d); exit; }

$gen = ''; if (is_readable(HEALTH_FILE)) { $j = json_decode((string)file_get_contents(HEALTH_FILE), true); if (is_array($j)) $gen = (string)($j['generated'] ?? ''); }
$waiting = is_file(REQ_FILE);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') respond(['success' => true, 'generated' => $gen, 'waiting' => $waiting]);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') respond(['success' => false, 'error' => 'POST required'], 405);

if (!is_dir(dirname(REQ_FILE)) || !is_writable(dirname(REQ_FILE)))
    respond(['success' => false, 'error' => 'The Run now button is not set up on this server yet. See tools/health-run/README.md (a folder and a systemd path unit are needed). Until then the scan runs hourly.'], 503);
if ($waiting && time() - (int)@filemtime(REQ_FILE) < 120) respond(['success' => true, 'generated' => $gen, 'waiting' => true, 'note' => 'A run was already asked for a moment ago.']);
$me = function_exists('current_user') ? current_user() : null;
$by = $me ? (string)($me['Username'] ?? '') : '';
if (@file_put_contents(REQ_FILE, date('c') . ' ' . preg_replace('/[^A-Za-z0-9_.@-]/', '', $by) . "\n") === false)
    respond(['success' => false, 'error' => 'The request could not be written. Check that /var/lib/intranet-health/request is writable by the web server (see tools/health-run/README.md).'], 500);
respond(['success' => true, 'generated' => $gen, 'waiting' => true]);
