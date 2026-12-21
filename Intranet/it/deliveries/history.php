<?php
/** IT > Deliveries > Settings > History: the change log of one expected delivery (dbo.FeedExpectationLog). GET e = ExpectID. Read only (report_ro). */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('it-deliveries');
header('Content-Type: application/json; charset=utf-8');
$e = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_GET['e'] ?? ''));
if ($e === '' || strlen($e) > 60) { http_response_code(400); echo json_encode(['ok' => false, 'error' => 'a feed is required']); exit; }
try {
    $st = get_pdo()->prepare("SELECT TOP 200 CONVERT(varchar(16), ChangedAt, 120) AS A, ChangedBy AS W, Action AS T, [Before] AS B, [After] AS N FROM dbo.FeedExpectationLog WHERE ExpectID = :e ORDER BY ChangedAt DESC");
    $st->execute([':e' => $e]);
    echo json_encode(['ok' => true, 'rows' => array_map(function ($r) { return ['at' => (string)$r['A'], 'by' => trim((string)$r['W']), 'action' => trim((string)$r['T']), 'before' => (string)$r['B'], 'after' => (string)$r['N']]; }, $st->fetchAll(PDO::FETCH_ASSOC))]);
} catch (Throwable $ex) {
    error_log('it/deliveries/history.php: ' . $ex->getMessage());
    http_response_code(500); echo json_encode(['ok' => false, 'error' => 'The history could not be read.']);
}
