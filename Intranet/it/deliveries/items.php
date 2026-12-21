<?php
/**
 * IT > Deliveries > click a cell: the actual files / reports / telematics days behind one expected delivery.
 * GET e = ExpectID (text), t = its task number (optional, for the warnings), from / to = Y-m-d (the slot's SlotDate..SlotEnd; an "every n days" feed asks for its last 120 days)
 *  ->  { ok, rows:[ {d, at, name, rows, result, detail} ] }
 * Read only (report_ro): dbo.FeedDeliveryItem, refreshed hourly at :15 by the Data chat.
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('it-deliveries');
header('Content-Type: application/json; charset=utf-8');
$e = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_GET['e'] ?? ''));   // ExpectID is text, like BACKUP_CLARITY_HCL
$a = (string)($_GET['from'] ?? ''); $b = (string)($_GET['to'] ?? '');
$okD = function ($v) { $d = DateTime::createFromFormat('Y-m-d', $v); return $d && $d->format('Y-m-d') === $v; };
if ($e === '' || strlen($e) > 60 || !$okD($a) || !$okD($b) || $a > $b) { http_response_code(400); echo json_encode(['ok' => false, 'error' => 'a feed and a date range are required']); exit; }
try {
    $pdo = get_pdo(); $hasLag = false;
    try { $pdo->query("SELECT TOP 1 LoadLagDays FROM dbo.FeedDeliveryItem")->fetchAll(); $hasLag = true; } catch (Throwable $x) { $hasLag = false; }   // days between the data day and when it loaded
    $st = $pdo->prepare("SELECT TOP 400 CONVERT(varchar(10), ItemDate, 23) AS D, CONVERT(varchar(16), ReceivedAt, 120) AS A, ItemName, ItemRows, Result, Detail, " . ($hasLag ? 'LoadLagDays' : 'CAST(NULL AS int)') . " AS L
                              FROM dbo.FeedDeliveryItem WHERE ExpectID = :e AND ItemDate >= :a AND ItemDate <= :b ORDER BY ItemDate DESC, ReceivedAt DESC");
    $st->execute([':e' => $e, ':a' => $a, ':b' => $b]);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $dt = (string)$r['Detail']; $rows[] = ['d' => (string)$r['D'], 'at' => (string)($r['A'] ?? ''), 'name' => trim((string)$r['ItemName']), 'rows' => $r['ItemRows'] === null ? null : (int)$r['ItemRows'], 'result' => trim((string)$r['Result']), 'detail' => mb_strlen($dt) > 300 ? mb_substr($dt, 0, 300) . '…' : $dt, 'lag' => $r['L'] === null ? null : (int)$r['L']];
    }
    // the real warnings the import logged on the day(s) these loaded (routine ones on the Data chat's ignore list left out)
    $warn = []; $tn = (int)($_GET['t'] ?? 0);
    if ($tn > 0 && $rows) {
        $ds = array_filter(array_map(function ($r) { return substr((string)$r['at'], 0, 10); }, $rows));
        if ($ds) {
            $lo = min($ds); $hi = date('Y-m-d', strtotime(max($ds) . ' +1 day'));
            $base = "SELECT TOP 30 CONVERT(varchar(16), l.LogDateTime, 120) AS T, LEFT(l.LogMessage, 300) AS M FROM dbo.TaskExecutionLog l WHERE l.TaskNumber = :t AND UPPER(LTRIM(RTRIM(l.LogLevel))) IN ('WARN', 'WARNING') AND l.LogDateTime >= :a AND l.LogDateTime < :b";
            $ign = " AND NOT EXISTS (SELECT 1 FROM dbo.DataHealthWarningIgnore g WHERE g.Active = 1 AND (g.TaskNumber IS NULL OR CAST(g.TaskNumber AS varchar(10)) = CAST(l.TaskNumber AS varchar(10))) AND l.LogMessage LIKE g.Pattern) ORDER BY l.LogDateTime DESC";
            try { $w = $pdo->prepare($base . $ign); $w->execute([':t' => $tn, ':a' => $lo, ':b' => $hi]); }
            catch (Throwable $x2) { $w = $pdo->prepare($base . " ORDER BY l.LogDateTime DESC"); $w->execute([':t' => $tn, ':a' => $lo, ':b' => $hi]); }
            foreach ($w->fetchAll(PDO::FETCH_ASSOC) as $r) $warn[] = ['at' => (string)$r['T'], 'msg' => trim((string)$r['M'])];
        }
    }
    // a day with no item rows can still be on file (a multi-day gate file that has no Cooney truck on that day): hand back the day's own status and text
    $slot = null;
    if ($a === $b) { try { $q = $pdo->prepare("SELECT TOP 1 * FROM dbo.vFeedDay WHERE ExpectID = :e AND [Day] = :d"); $q->execute([':e' => $e, ':d' => $a]); $sr = $q->fetch(PDO::FETCH_ASSOC);
        if ($sr) { $sr = array_change_key_case($sr, CASE_LOWER); $slot = ['status' => (int)($sr['complete'] ?? 0) === 1 ? 'received' : ((int)($sr['hasfailed'] ?? 0) === 1 ? 'failed' : ((int)($sr['hasearlydata'] ?? 0) === 1 ? 'early data only' : 'nothing')), 'detail' => trim((string)($sr['detail'] ?? ''))]; } } catch (Throwable $x3) { } }
    echo json_encode(['ok' => true, 'rows' => $rows, 'warn' => $warn, 'slot' => $slot]);
} catch (Throwable $ex) {
    error_log('it/deliveries/items.php: ' . $ex->getMessage());
    http_response_code(500); echo json_encode(['ok' => false, 'error' => 'The deliveries could not be read.']);
}
