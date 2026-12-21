<?php
// JSON endpoint for the Asset Locations 511 map: one active Ontario 511 event and its points (read-only, report_ro).
//   GET id=<EventID>
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('telematics-yard-check');
header('Content-Type: application/json');
function respond(bool $ok, string $err = '', array $extra = []) { echo json_encode($ok ? ['success' => true] + $extra : ['success' => false, 'error' => $err], JSON_INVALID_UTF8_SUBSTITUTE); exit; }

$id = trim((string)($_GET['id'] ?? ''));
if ($id === '' || !preg_match('/^[A-Za-z0-9_.:-]{1,60}$/', $id)) respond(false, 'A valid event is required.');
try {
    $pdo = get_pdo();
    $st = $pdo->prepare("SELECT RoadwayName AS road, DirectionOfTravel AS dir, EventType AS type, Description AS descr, LanesAffected AS lanes, IsFullClosure AS fc,
            CONVERT(varchar(19), PlannedEndAt, 120) AS planned, Latitude AS la, Longitude AS lo, LatitudeSecondary AS la2, LongitudeSecondary AS lo2
        FROM dbo.vOntario511EventActive WHERE CAST(EventID AS varchar(60)) = :i");
    $st->execute([':i' => $id]); $e = $st->fetch(PDO::FETCH_ASSOC);
    if (!$e) respond(false, 'That event is no longer active in the 511 feed.');
    $ps = $pdo->prepare("SELECT Latitude AS la, Longitude AS lo FROM dbo.Ontario511EventPoint WHERE CAST(EventID AS varchar(60)) = :i ORDER BY Seq");
    $ps->execute([':i' => $id]); $pts = [];
    foreach ($ps->fetchAll(PDO::FETCH_ASSOC) as $p) $pts[] = ['la' => (float)$p['la'], 'lo' => (float)$p['lo']];
    if (!$pts && $e['la'] !== null) { $pts[] = ['la' => (float)$e['la'], 'lo' => (float)$e['lo']]; if ($e['la2'] !== null) $pts[] = ['la' => (float)$e['la2'], 'lo' => (float)$e['lo2']]; }
    if (!$pts) respond(false, 'That event has no position.');
    $road = trim((string)$e['road']); if ($road !== '' && ctype_digit($road)) $road = 'HWY ' . $road;
    respond(true, '', ['event' => ['road' => trim($road . ' ' . trim((string)$e['dir'])), 'type' => $e['type'], 'desc' => $e['descr'], 'lanes' => $e['lanes'], 'fc' => (int)$e['fc'], 'planned' => $e['planned']], 'points' => $pts]);
} catch (Throwable $ex) { respond(false, 'Could not read the event: ' . safe_err($ex)); }
